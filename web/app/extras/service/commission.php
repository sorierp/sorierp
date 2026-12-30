<?php
// Commission snapshots and settlement movements for workshop technicians.
// FILE: app/extras/service/commission.php
declare(strict_types=1);

function svctech_invoice_snapshot(PDO $bd, string $company, string $order, string $prefix, string $invoice, string $date, array $lines): void
{
    $technician = svctech_order($bd, $order);
    if ($technician === null) {
        return;
    }
    $st = $bd->prepare('INSERT INTO SORI_TEC_FACTURA
        (Empresa, Prefijo, Factura, Linea, Nit, Fecha, Base, Cantidad, Porcentaje, Descuenta)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($lines as $index => $line) {
        if ($line['tipo'] !== '2') {
            continue;
        }
        $base = $line['cantidad'] * $line['base'];
        if ($base > 0) {
            $st->execute([$company, $prefix, $invoice, (string) ($index + 1), $technician['nit'],
                $date, round($base - $line['desc'], 4), $line['cantidad'],
                $technician['porcentaje'], $technician['descuenta']]);
        }
    }
}

function svctech_credit_adjustments(PDO $bd, string $company, string $prefix, string $invoice, string $year, string $note, string $date, array $lines): void
{
    $find = $bd->prepare("SELECT Nit, Base, Cantidad, Porcentaje, Participacion FROM SORI_TEC_FACTURA
        WHERE Empresa = ? AND Prefijo = ? AND Factura = ? AND Linea = ? AND Descuenta = 'S'");
    $totals = [];
    foreach ($lines as $line) {
        $find->execute([$company, $prefix, $invoice, $line['linea_no']]);
        foreach ($find->fetchAll() as $row) {
            $nit = $row['Nit'];
            $base = (float) $row['Base'] * $line['cantidad'] / (float) $row['Cantidad'] * (float) $row['Participacion'] / 100;
            $totals[$nit] ??= ['base' => 0.0, 'value' => 0.0, 'rate' => $row['Porcentaje']];
            $totals[$nit]['base'] += $base;
            $totals[$nit]['value'] += $base * (float) $row['Porcentaje'] / 100;
        }
    }
    $insert = $bd->prepare("INSERT INTO SORI_TEC_AJUSTE
        (Empresa, Prefijo, Factura, Agno, Nota, Nit, Fecha, Base, Porcentaje, ComisionExacta, Valor, Estado, Sentido, LiquidacionOrigen)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pendiente', 'D',
            (SELECT Liquidacion FROM SORI_TEC_LIQ_LINEA WHERE Empresa = ? AND Nit = ? AND Prefijo = ? AND Factura = ?))");
    // Each return rounds the running total, so returning everything takes back exactly the commission
    $prior = $bd->prepare("SELECT COALESCE(SUM(COALESCE(ComisionExacta, Base * Porcentaje / 100)), 0) AS exacto, COALESCE(-SUM(Valor), 0) AS ajustado
        FROM SORI_TEC_AJUSTE WHERE Empresa = ? AND Nit = ? AND Prefijo = ? AND Factura = ? AND Sentido = 'D'");
    foreach ($totals as $nit => $amount) {
        $prior->execute([$company, $nit, $prefix, $invoice]);
        $done = $prior->fetch();
        $exact = round((float) $done['exacto'] + $amount['value'], 9);
        $value = max(0.0, round(round($exact, 2) - (float) $done['ajustado'], 2));
        // Keep the base even when this return contributes no rounded cents yet.
        if ($amount['base'] > 0) {
            $insert->execute([$company, $prefix, $invoice, $year, $note, $nit, $date, $amount['base'], $amount['rate'], number_format($amount['value'], 12, '.', ''), -$value,
                $company, $nit, $prefix, $invoice]);
        }
    }
}

function svctech_adjustment_action(PDO $bd, string $user, string $id, string $action, string $reason): array
{
    if (!in_array($action, ['aprobar', 'condonar', 'revertir'], true) || !ctype_digit($id)
        || text_len($reason) > 200 || ($action !== 'aprobar' && $reason === '')) {
        return ['error' => 'Revise la acción y escriba el motivo o la referencia.'];
    }
    return in_transaction($bd, static function () use ($bd, $user, $id, $action, $reason): array {
        $company = company_code($bd);
        $st = $bd->prepare("SELECT * FROM SORI_TEC_AJUSTE WHERE Empresa = ? AND Id = ? AND Sentido = 'D' AND Valor < 0 FOR UPDATE");
        $st->execute([$company, $id]);
        $adjustment = $st->fetch();
        if (!$adjustment || $adjustment['Estado'] === 'revertido' || ($action !== 'revertir' && $adjustment['Estado'] !== 'pendiente')) {
            return ['error' => 'El ajuste no admite esta acción.'];
        }
        $state = ['aprobar' => 'aprobado', 'condonar' => 'condonado', 'revertir' => 'revertido'][$action];
        if ($action === 'revertir') {
            $applications = $bd->prepare('SELECT l.Liquidacion, l.Valor, s.Pago
                FROM SORI_TEC_LIQ_LINEA l JOIN SORI_TEC_LIQUIDACION s ON s.Id = l.Liquidacion
                WHERE l.Ajuste = ? ORDER BY l.Liquidacion FOR UPDATE');
            $applications->execute([$id]);
            $lines = $applications->fetchAll();
            $applied = -array_sum(array_column($lines, 'Valor'));
            $bd->prepare("INSERT INTO SORI_TEC_AJUSTE
                (Empresa, Prefijo, Factura, Agno, Nota, Nit, Fecha, Base, Porcentaje, Valor, Estado, Sentido, Original, LiquidacionOrigen, Motivo)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 'aprobado', 'R', ?, ?, ?)")
                ->execute([$company, $adjustment['Prefijo'], $adjustment['Factura'], $adjustment['Agno'], $adjustment['Nota'], $adjustment['Nit'],
                    date('Y-m-d'), $adjustment['Porcentaje'], $applied, $id, $adjustment['LiquidacionOrigen'], $reason]);
            $reversal = $bd->lastInsertId();
            $apply = $bd->prepare('INSERT INTO SORI_TEC_LIQ_LINEA (Liquidacion, Empresa, Nit, Ajuste, Valor, Posterior)
                VALUES (?, ?, ?, ?, ?, 1)');
            // One settlement can hold the same adjustment twice: when it was made and compensated later
            $unpaid = [];
            foreach ($lines as $line) {
                if ($line['Pago'] === null) {
                    $unpaid[$line['Liquidacion']] = ($unpaid[$line['Liquidacion']] ?? 0.0) - (float) $line['Valor'];
                }
            }
            foreach ($unpaid as $settlement => $value) {
                $apply->execute([$settlement, $company, $adjustment['Nit'], $reversal, round($value, 2)]);
            }
        }
        $bd->prepare('UPDATE SORI_TEC_AJUSTE SET Estado = ?, Motivo = ? WHERE Id = ?')
            ->execute([$state, $action === 'revertir' ? $adjustment['Motivo'] : $reason, $id]);
        audit($bd, $user, 'TALLER AJUSTE ' . $id . ' ' . strtoupper($action));
        return ['ok' => 'La decisión quedó registrada.'];
    }, 'No se pudo guardar la decisión del ajuste.');
}

function svctech_settle(PDO $bd, string $user, string $nit, string $from, string $to): array
{
    if ($nit === '' || !report_date($from) || !report_date($to) || $from > $to) {
        return ['error' => 'Revise el técnico y el período.'];
    }
    $company = company_code($bd);
    $lock = number_lock($bd, 'tallerliquidacion', $company, 'N');
    if ($lock === null) {
        return ['error' => 'Intente guardar la liquidación de nuevo.'];
    }
    try {
        return in_transaction($bd, static function () use ($bd, $user, $company, $nit, $from, $to): array {
            periods_lock($bd, $company);
            $st = $bd->prepare("SELECT Id, Valor FROM SORI_TEC_AJUSTE WHERE Empresa = ? AND Nit = ? AND Fecha <= ?
                AND Estado = 'aprobado' AND Valor <> 0 ORDER BY Id FOR UPDATE");
            $st->execute([$company, $nit, $to]);
            $adjustments = $st->fetchAll();
            $st = $bd->prepare("SELECT s.Prefijo, s.Factura, s.Base, s.Porcentaje, s.Participacion
                FROM SORI_TEC_FACTURA s
                JOIN T604FACTURA f ON f.T604CodEmpresa = s.Empresa AND f.T604Prefijo = s.Prefijo AND f.T604NumFactura = s.Factura
                LEFT JOIN SORI_TEC_LIQ_LINEA l ON l.Empresa = s.Empresa AND l.Nit = s.Nit AND l.Prefijo = s.Prefijo AND l.Factura = s.Factura
                WHERE s.Empresa = ? AND s.Nit = ? AND s.Fecha BETWEEN ? AND ?
                AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND l.Id IS NULL FOR UPDATE");
            $st->execute([$company, $nit, $from, $to]);
            $invoices = [];
            foreach ($st->fetchAll() as $row) {
                $key = json_encode([$row['Prefijo'], $row['Factura']]);
                $invoices[$key] = ($invoices[$key] ?? 0.0) + (float) $row['Base'] * (float) $row['Porcentaje'] * (float) $row['Participacion'] / 10000;
            }
            $total = 0;
            $lines = [];
            foreach ($invoices as $key => $value) {
                [$prefix, $invoice] = json_decode($key, true);
                $cents = (int) round($value * 100);
                $total += $cents;
                $lines[] = [$prefix, $invoice, null, $cents];
            }
            $remaining = $bd->prepare('SELECT COALESCE(SUM(Valor), 0) FROM SORI_TEC_LIQ_LINEA WHERE Ajuste = ?');
            // Credits add to the available amount before applying deductions.
            usort($adjustments, static fn($a, $b) => ($b['Valor'] > 0) <=> ($a['Valor'] > 0));
            foreach ($adjustments as $adjustment) {
                $remaining->execute([$adjustment['Id']]);
                $cents = (int) round(((float) $adjustment['Valor'] - (float) $remaining->fetchColumn()) * 100);
                $applied = max(-$total, $cents);
                if ($applied !== 0) {
                    $lines[] = [null, null, $adjustment['Id'], $applied];
                    $total += $applied;
                }
            }
            if (!$lines) {
                return ['error' => 'No hay comisiones ni ajustes aplicables para liquidar.'];
            }
            $bd->prepare('INSERT INTO SORI_TEC_LIQUIDACION (Empresa, Nit, Desde, Hasta, Total) VALUES (?, ?, ?, ?, ?)')
                ->execute([$company, $nit, $from, $to, $total / 100]);
            $id = $bd->lastInsertId();
            $insert = $bd->prepare('INSERT INTO SORI_TEC_LIQ_LINEA (Liquidacion, Empresa, Nit, Prefijo, Factura, Ajuste, Valor)
                VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($lines as [$prefix, $invoice, $adjustment, $amount]) {
                $insert->execute([$id, $company, $nit, $prefix, $invoice, $adjustment, $amount / 100]);
                if ($invoice !== null) {
                    $bd->prepare('UPDATE SORI_TEC_AJUSTE SET LiquidacionOrigen = ?
                        WHERE Empresa = ? AND Nit = ? AND Prefijo = ? AND Factura = ? AND LiquidacionOrigen IS NULL')
                        ->execute([$id, $company, $nit, $prefix, $invoice]);
                }
            }
            audit($bd, $user, 'TALLER LIQUIDACION ' . $id);
            return ['ok' => 'La liquidación quedó guardada.', 'id' => $id];
        }, 'No se pudo guardar la liquidación.');
    } finally {
        number_unlock($bd, $lock);
    }
}

function svctech_record_payment(PDO $bd, string $user, string $id, string $reference): array
{
    if (!ctype_digit($id) || $reference === '' || text_len($reference) > 100) {
        return ['error' => 'Indique la referencia del pago.'];
    }
    return in_transaction($bd, static function () use ($bd, $user, $id, $reference): array {
        $st = $bd->prepare('UPDATE SORI_TEC_LIQUIDACION SET Pago = ?, FechaPago = ?
            WHERE Empresa = ? AND Id = ? AND Pago IS NULL');
        $st->execute([$reference, date('Y-m-d'), company_code($bd), $id]);
        if ($st->rowCount() !== 1) {
            return ['error' => 'La liquidación no existe o ya tiene pago registrado.'];
        }
        audit($bd, $user, 'TALLER PAGO LIQUIDACION ' . $id);
        return ['ok' => 'Se registró la referencia del pago.'];
    }, 'No se pudo registrar el pago.');
}

function svctech_commission_records(PDO $bd): array
{
    $company = company_code($bd);
    $adjustments = $bd->prepare("SELECT a.*, COALESCE((SELECT SUM(l.Valor) FROM SORI_TEC_LIQ_LINEA l WHERE l.Ajuste = a.Id), 0) AS Aplicado
        FROM SORI_TEC_AJUSTE a WHERE a.Empresa = ? AND (a.Sentido <> 'D' OR a.Valor <> 0) ORDER BY a.Id DESC");
    $adjustments->execute([$company]);
    $settlements = $bd->prepare('SELECT s.*, s.Total + COALESCE((SELECT SUM(l.Valor) FROM SORI_TEC_LIQ_LINEA l
        WHERE l.Liquidacion = s.Id AND l.Posterior = 1), 0) AS Neto FROM SORI_TEC_LIQUIDACION s WHERE s.Empresa = ? ORDER BY s.Id DESC');
    $settlements->execute([$company]);
    $lines = $bd->prepare('SELECT Liquidacion, Prefijo, Factura, Ajuste, Valor FROM SORI_TEC_LIQ_LINEA WHERE Empresa = ? ORDER BY Id');
    $lines->execute([$company]);
    $by_settlement = [];
    foreach ($lines->fetchAll() as $line) {
        $by_settlement[$line['Liquidacion']][] = $line;
    }
    return ['adjustments' => $adjustments->fetchAll(), 'settlements' => $settlements->fetchAll(), 'settlement_lines' => $by_settlement];
}

// Apply an approved deduction to its original settlement while payment is still pending.
function svctech_compensate(PDO $bd, string $user, string $id): array
{
    if (!ctype_digit($id)) {
        return ['error' => 'Ajuste no válido.'];
    }
    $company = company_code($bd);
    return in_transaction($bd, static function () use ($bd, $user, $company, $id): array {
        // Locked before the first plain read, so the totals below see what is committed now
        $st = $bd->prepare("SELECT Nit, Valor, LiquidacionOrigen FROM SORI_TEC_AJUSTE
            WHERE Empresa = ? AND Id = ? AND Estado = 'aprobado' AND Sentido = 'D' FOR UPDATE");
        $st->execute([$company, $id]);
        $adjustment = $st->fetch();
        if (!$adjustment || $adjustment['LiquidacionOrigen'] === null) {
            return ['error' => 'El ajuste no tiene una liquidación original disponible.'];
        }
        $settlement = $adjustment['LiquidacionOrigen'];
        $st = $bd->prepare('SELECT Total FROM SORI_TEC_LIQUIDACION WHERE Empresa = ? AND Nit = ?
            AND Id = ? AND Pago IS NULL FOR UPDATE');
        $st->execute([$company, $adjustment['Nit'], $settlement]);
        $total = $st->fetchColumn();
        if ($total === false) {
            return ['error' => 'La liquidación original ya tiene pago registrado.'];
        }
        $st = $bd->prepare('SELECT COALESCE(SUM(Valor), 0) FROM SORI_TEC_LIQ_LINEA WHERE Liquidacion = ? AND Ajuste IS NOT NULL AND Posterior = 1');
        $st->execute([$settlement]);
        $due = (float) $total + (float) $st->fetchColumn();
        $st = $bd->prepare('SELECT COALESCE(SUM(Valor), 0) FROM SORI_TEC_LIQ_LINEA WHERE Ajuste = ?');
        $st->execute([$id]);
        $remaining = (float) $adjustment['Valor'] - (float) $st->fetchColumn();
        $applied = round(max(-$due, $remaining), 2);
        if ($applied >= 0) {
            return ['error' => 'No queda saldo disponible para compensar.'];
        }
        $bd->prepare('INSERT INTO SORI_TEC_LIQ_LINEA (Liquidacion, Empresa, Nit, Ajuste, Valor, Posterior)
            VALUES (?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE Valor = Valor + VALUES(Valor)')->execute([$settlement, $company, $adjustment['Nit'], $id, $applied]);
        audit($bd, $user, 'TALLER COMPENSACION ' . $id . ' LIQUIDACION ' . $settlement);
        return ['ok' => 'Se aplicó la compensación a la liquidación pendiente de pago.'];
    }, 'No se pudo aplicar la compensación.');
}
