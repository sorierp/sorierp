<?php
// SORI writes: the sales invoice. It follows the rules of the previous program, checked against real data:
// numbering by prefix and resolution range, locked months and days, credit limit, overdue invoices, cost,
// stock, stock totals and, when the company posts online, the accounting document.
// FILE: app/invoices/invoice.php
declare(strict_types=1);

require_once __DIR__ . '/../bonos/bono.php';

// Payment methods with a checked account: cash and card. A credit method (Cartera = S) uses the credit account.
const PAY_CASH = '1';
const PAY_BANK = '5';

// An error meant for the user: the message already comes in Spanish
class DocError extends RuntimeException
{
}

function periods_lock(PDO $bd, string $company_id): void
{
    $st = $bd->prepare('SELECT T10CodEmpresa FROM T10EMPRESA WHERE T10CodEmpresa = ? FOR UPDATE');
    $st->execute([$company_id]);
    $st->fetchAll(PDO::FETCH_COLUMN);
}

// Message if the month or the day of a date is locked in accounting, or null
function period_locked(PDO $bd, string $company_id, DateTimeImmutable $d): ?string
{
    periods_lock($bd, $company_id);
    $year = $d->format('Y');
    $st = $bd->prepare('SELECT 1 FROM T118MESBLOQUEADO WHERE T118CodEmpresa = ? AND T118Agno = ? AND CAST(T118Mes AS UNSIGNED) = ? LIMIT 1 FOR UPDATE');
    $st->execute([$company_id, $year, (int) $d->format('n')]);
    if ((int) $st->fetchColumn()) {
        return 'El mes se encuentra bloqueado en contabilidad.';
    }
    $st = $bd->prepare('SELECT 1 FROM T154BLOQUEAFECHA WHERE T154CodEmpresa = ? AND T154Agno = ? AND T154Fecha = ? LIMIT 1 FOR UPDATE');
    $st->execute([$company_id, $year, $d->format('d/m/Y')]);
    if ((int) $st->fetchColumn()) {
        return 'El día se encuentra bloqueado en contabilidad.';
    }
    return null;
}

// Quantity set aside by active POS layaways. A locking read, so a layaway saved just now counts.
function layaway_reserved(PDO $bd, string $company_id, string $item, string $center, string $except = ''): float
{
    if (!extra_enabled('pos')) {
        return 0.0;
    }
    $st = $bd->prepare("SELECT l.Cantidad FROM SORI_POS_APARTADO a JOIN SORI_POS_APARTADO_LINEA l ON l.Empresa = a.Empresa AND l.Numero = a.Numero
        WHERE a.Empresa = ? AND a.Estado = 'A' AND l.Concepto = ? AND l.Bodega = ? AND a.Numero <> ? FOR UPDATE");
    $st->execute([$company_id, $item, $center, $except]);
    return round(array_sum(array_map('floatval', $st->fetchAll(PDO::FETCH_COLUMN))), 2);
}

// Checks that write nothing. Returns a message, or null if the invoice can be saved.
function invoice_verify(PDO $bd, array $v, array $cfg, ?callable $unlock = null): ?string
{
    $company_id = $v['empresa_id'];

    $lock_message = period_locked($bd, $company_id, $v['d']);
    if ($lock_message !== null) {
        return $lock_message;
    }

    // Credit: the open invoices of the customer, only on credit payment methods
    if ($v['credito']) {
        $open_filter = 'FROM T604FACTURA f JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago '
            . "WHERE f.T604CodEmpresa = ? AND f.T604CodTercero = ? AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND p.T616Cartera = 'S'";
        $balance_sql = '(' . num_sql('f.T604Total') . ' - ' . customer_paid_sql('f') . ' - ' . returned_sql('f') . ')';
        if (($cfg['T10ValidarCupo'] ?? 'N') === 'S') {
            $st = $bd->prepare('SELECT ' . num_sql('T12Cupo') . ' FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
            $st->execute([$company_id, $v['nit']]);
            $credit_limit = (float) $st->fetchColumn();
            $st = $bd->prepare("SELECT COALESCE(SUM($balance_sql), 0) $open_filter");
            $st->execute([$company_id, $v['nit']]);
            if (round((float) $st->fetchColumn() + $v['total'], 4) > $credit_limit) {
                return 'El crédito del cliente no alcanza para pagar la factura.';
            }
        }
        if (($cfg['T10ValidarTiempo'] ?? 'N') === 'S') {
            $st = $bd->prepare("SELECT COUNT(*) $open_filter AND $balance_sql > 0 AND STR_TO_DATE(f.T604FechaVence, '%d/%m/%Y') < ?");
            $st->execute([$company_id, $v['nit'], date('Y-m-d')]);
            // A user's password allows invoicing a customer with overdue invoices anyway
            if ((int) $st->fetchColumn() && !($unlock !== null && $unlock())) {
                return $unlock !== null && field($v['clave_desbloqueo'] ?? '') !== ''
                    ? 'El cliente tiene facturas vencidas y la clave no es válida.'
                    : 'El cliente tiene facturas vencidas.';
            }
        }
    }

    // Cost and stock, item by item
    $requested = [];
    foreach ($v['articulos'] as $i => $it) {
        $n = (string) ($i + 1);
        if (($cfg['T10ValidarCosto'] ?? 'N') === 'S' && $it['costo'] > 0
            && ($it['cantidad'] * $it['base'] - $it['desc']) / $it['cantidad'] < $it['costo']) {
            return str_replace('{n}', $n, 'El valor del ítem {n} es menor al costo.');
        }
        // Lines taken from a delivery note already left the warehouse
        if ($it['tipo'] === '1' && !isset($it['remision_linea'])) {
            $stock_key = $it['codigo_articulo'] . '|' . $it['bodega'];
            $requested[$stock_key] = ($requested[$stock_key] ?? 0.0) + $it['cantidad'];
            $st = $bd->prepare('SELECT ' . num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida')
                . " FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE");
            $st->execute([$company_id, $it['codigo_articulo'], $it['bodega']]);
            $on_hand = (float) $st->fetchColumn();
            $reserved = layaway_reserved($bd, $company_id, $it['codigo_articulo'], $it['bodega'], (string) ($v['apartado'] ?? ''));
            if (round($on_hand - $reserved - $requested[$stock_key], 4) < 0) {
                return str_replace('{n}', $n, 'No hay existencias suficientes para el ítem {n}.')
                    . ($reserved > 0 ? ' Hay ' . num_format($reserved, 2) . ' apartadas.' : '');
            }
        }
    }
    return null;
}

// Next number of the prefix. If the prefix has resolution ranges, the number must fall inside a valid one.
// Returns [number, notice or null].
function invoice_number(PDO $bd, string $company_id, string $doc_prefix, DateTimeImmutable $d): array
{
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T604NumFactura AS UNSIGNED)), 0) FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ?');
    $st->execute([$company_id, $doc_prefix]);
    $next_number = (int) $st->fetchColumn() + 1;

    $st = $bd->prepare('SELECT T704FechaIni, T704FechaFin, T704NumeroIni, T704NumeroFin, T704Avisar FROM T704RANGOFACTURA WHERE T704CodEmpresa = ? AND T704CodPrefijo = ? ORDER BY GREATEST(CAST(T704NumeroIni AS UNSIGNED), ?), T704Resolucion');
    $st->execute([$company_id, $doc_prefix, $next_number]);
    $ranges = $st->fetchAll();
    if (!$ranges) {
        return [(string) $next_number, null];
    }
    foreach ($ranges as $r) {
        $start = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $r['T704FechaIni']));
        if (!$start || !empty(DateTimeImmutable::getLastErrors()['warning_count'])) {
            continue;
        }
        $end_date = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $r['T704FechaFin']));
        if (!$end_date || !empty(DateTimeImmutable::getLastErrors()['warning_count']) || $d < $start || $d > $end_date) {
            continue;
        }
        $n = max($next_number, (int) $r['T704NumeroIni']);
        $to = (int) $r['T704NumeroFin'];
        if ($n > $to) {
            continue;
        }
        $remaining = $to - $n;
        $notice = $remaining <= (int) trim((string) $r['T704Avisar'])
            ? str_replace('{n}', (string) $remaining, 'Quedan {n} números en el rango del prefijo.')
            : null;
        return [(string) $n, $notice];
    }
    throw new DocError('No hay un rango de numeración vigente para el prefijo. Registre o renueve la resolución en Ventas > Resoluciones.');
}

// Accounting document of a sale. The setup row is chosen by the year, the accounting group of
// the item and the prefix. The document number is the invoice number.
function invoice_post(PDO $bd, array $v, string $num): void
{
    $company_id = $v['empresa_id'];
    $year = $v['d']->format('Y');
    $center = '00';
    $group = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $registry_row = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '0' AND T620TipoTransaccion = ? LIMIT 1");

    $credits = [];   // account => amount, in the order they appear
    $costs = [];     // [debit account, credit account] => amount
    $document_type = null;
    $debit_account = null;
    foreach ($v['articulos'] as $i => $it) {
        $n = (string) ($i + 1);
        $group->execute([$company_id, $it['codigo_articulo']]);
        $g = $group->fetchColumn();
        if ($g === false) {
            throw new DocError(str_replace('{n}', $n, 'El ítem {n} no tiene grupo contable.'));
        }
        $registry_row->execute([$company_id, $year, $g, $v['prefijo_documento']]);
        $c = $registry_row->fetch();
        if (!$c) {
            throw new DocError(str_replace('{n}', $n, 'No hay configuración contable para el prefijo y el grupo del ítem {n}.'));
        }
        $td = trim((string) $c['T620CodTipoDocContab']);
        if ($td === '' || ($document_type !== null && $document_type !== $td)) {
            throw new DocError('Los ítems usan tipos de documento contable distintos.');
        }
        $document_type = $td;

        // The tax rate of the item chooses the income, tax and cost accounts: rates 1 to 4 of the row
        [$idx, $rate_account] = vat_slot($bd, $company_id, $year, $c, (float) $it['tarifa']) ?? [null, ''];
        if ($idx === null) {
            throw new DocError(str_replace('{n}', $n, 'No hay cuenta contable para el IVA del ítem {n}.'));
        }
        $net = $it['cantidad'] * $it['base'] - $it['desc'];
        $credits[trim((string) $c["T620Cuenta$idx"])] = ($credits[trim((string) $c["T620Cuenta$idx"])] ?? 0.0) + $net;
        if ($it['iva'] > 0) {
            $tax_account = $rate_account;
            if ($tax_account === '') {
                throw new DocError(str_replace('{n}', $n, 'No hay cuenta contable para el IVA del ítem {n}.'));
            }
            $credits[$tax_account] = ($credits[$tax_account] ?? 0.0) + $it['iva'];
            $tax_accounts[$tax_account] = true;
        }
        $cost = $it['cantidad'] * $it['costo'];
        if ($cost > 0) {
            $suffix = $idx === 1 ? '' : (string) ($idx - 1);
            $debit_cost_account = trim((string) $c["T620CostoDeb$suffix"]);
            $credit_cost_account = trim((string) $c["T620CostoCred$suffix"]);
            if ($debit_cost_account === '' || $credit_cost_account === '') {
                throw new DocError(str_replace('{n}', $n, 'No hay cuenta de costo para el ítem {n}.'));
            }
            $costs[$debit_cost_account . '|' . $credit_cost_account] = ($costs[$debit_cost_account . '|' . $credit_cost_account] ?? 0.0) + $cost;
        }

        // The account that receives the payment: credit, card or cash
        $col = $v['credito'] ? 'T620Credito' : ($v['pago'] === PAY_BANK ? 'T620Banco' : ($v['pago'] === PAY_CASH ? 'T620Caja' : null));
        $acct = $col === null ? '' : trim((string) $c[$col]);
        if (!isset($v['advance']) && ($v['bono']['restante'] ?? 1) > 0 && ($acct === '' || ($debit_account !== null && $debit_account !== $acct))) {
            throw new DocError('La forma de pago no tiene una cuenta contable verificada.');
        }
        $debit_account = $acct;
        $cash_account = trim((string) $c['T620Caja']);
        $bank_account = trim((string) $c['T620Banco']);
    }

    // Lines. Credits are rounded to cents on the running sum, so they add up to the invoice total and the document balances.
    $lines = [];
    // Taxes are rounded first, so the ledger carries the tax printed on the invoice and the income takes the loose cent
    $total = 0.0;
    $running = 0.0;
    $cents = [];
    foreach (array_intersect_key($credits, $tax_accounts ?? []) + $credits as $acct => $value) {
        $running += $value;
        $cents[$acct] = round(round($running + HALF_CENT, 2) - $total, 2);
        $total = round($running + HALF_CENT, 2);
    }
    foreach ($credits as $acct => $value) {
        $r = $cents[$acct];
        if ($r != 0) {
            $lines[] = [$acct, 0.0, $r, '0'];
        }
    }
    foreach ($costs as $pair => $value) {
        [$debit_cost_account, $credit_cost_account] = explode('|', $pair);
        $r = round($value, 2);
        if ($r != 0) {
            $lines[] = [$debit_cost_account, $r, 0.0, ' '];
            $lines[] = [$credit_cost_account, 0.0, $r, ' '];
        }
    }
    if (!$lines) {
        if (isset($v['bono'])) {
            throw new DocError('No se pudo generar el asiento de la factura con bono.');
        }
        return;
    }
    $retention = (float) ($v['retencion'] ?? 0);
    $retention_lines = [];
    foreach ($v['retenciones'] ?? [] as $r) {
        if ($r['amount'] > 0) {
            $retention_account = trim((string) ($c[$r['column']] ?? ''));
            if ($retention_account === '') {
                throw new DocError('No hay cuenta de retención configurada para el prefijo.');
            }
            $retention_lines[] = [$retention_account, $r['amount'], 0.0, ' '];
        }
    }
    if (isset($v['bono'])) {
        $bonus = $v['bono'];
        if ($total !== (float) $v['total']) {
            throw new DocError('El redondeo del asiento difiere del total de la factura con bono.');
        }
        $lines[] = [$bonus['cuenta'], $bonus['importe'], 0.0, $bonus['numero'], $num];
        if ($bonus['restante'] > 0) {
            $lines[] = [$debit_account, $bonus['restante'], 0.0, ' ', $num];
        }
    } elseif (isset($v['advance'])) {
        // A layaway was paid before: the advance account is debited instead of cash
        $lines[] = [$v['advance']['cuenta'], $total - $retention, 0.0, $v['advance']['apartado'], $num];
    } elseif (isset($v['pos_split'])) {
        // POS sale paid with several sources: one debit line per source, cash to the cash account and the rest to the bank account
        foreach ($v['pos_split'] as [$kind, $label, $amount]) {
            $split_account = $kind === 'cash' ? $cash_account : $bank_account;
            if ($split_account === '') {
                throw new DocError('La forma de pago no tiene una cuenta contable verificada.');
            }
            $lines[] = [$split_account, $amount, 0.0, mb_substr($label, 0, 20), $num];
        }
    } else {
        $lines[] = [$debit_account, $total - $retention, 0.0, ' ', $num];
    }
    array_push($lines, ...$retention_lines);

    $rows = [];
    foreach ($lines as $l) {
        $rows[] = ['cta' => $l[0], 'debit' => num_legacy((float) $l[1], 2), 'credit' => num_legacy((float) $l[2], 2), 'nit' => $v['nit'], 'center' => $center,
            'ref' => $l[3], 'sub' => $l[4] ?? ' ', 'subnum' => isset($l[4]) ? 'SORI:SALE:' . $v['prefijo_documento'] : ' '];
    }
    post_document($bd, $company_id, $year, $document_type, $num, $v['fecha'], 'FACTURACIO', ' ', ' ', $rows);
}

// An item without units is worth zero, and its value is never negative.
// When goods leave, the difference passes to the warehouse of the item with the highest value: the average cost is one for all of them.
// If units remain in a warehouse that had value, both warehouses share the value by units.
function stock_settle(PDO $bd, string $company_id, string $item, string $center, bool $leaving = false): void
{
    if ($leaving) {
        $amount = num_sql('T637TotalEntrada') . ' - ' . num_sql('T637TotalSalida');
        $units = num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida');
        $st = $bd->prepare("SELECT $units AS units, $amount AS amount, T637TotalEntrada FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE");
        $st->execute([$company_id, $item, $center]);
        $row = $st->fetch();
        $difference = $row ? round((float) $row['amount'], 4) : 0.0;
        $left = $row ? max(0.0, round((float) $row['units'], 4)) : 0.0;
        $share = $left > 0 && $difference <= 0 && (float) $row['T637TotalEntrada'] > 0;
        if ($difference < 0 || $share || ($difference > 0 && $left <= 0)) {
            $st = $bd->prepare("SELECT T637CodCentro, T637TotalEntrada, $units AS units, $amount AS amount FROM T637TOTALES
                WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro <> ? AND $units > 0 ORDER BY amount DESC LIMIT 1 FOR UPDATE");
            $st->execute([$company_id, $item, $center]);
            $other = $st->fetch();
            if ($other && (float) $other['amount'] > 0 && (float) $other['amount'] + $difference >= 0) {
                $kept = $share ? round(((float) $other['amount'] + $difference) * $left / ($left + (float) $other['units']), 4) : 0.0;
                $upd = $bd->prepare('UPDATE T637TOTALES SET T637TotalEntrada = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?');
                $upd->execute([num_legacy((float) $other['T637TotalEntrada'] + $difference - $kept, 4), $company_id, $item, $other['T637CodCentro']]);
                if ($share) {
                    $upd->execute([num_legacy((float) $row['T637TotalEntrada'] - $difference + $kept, 4), $company_id, $item, $center]);
                }
            }
        }
    }
    $bd->prepare('UPDATE T637TOTALES SET T637TotalEntrada = IF(' . num_sql('T637TotalEntrada') . " < 0, '0', T637TotalEntrada), T637TotalSalida = T637TotalEntrada" . ' WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?
        AND ((' . num_sql('T637CantEntrada') . ' <= ' . num_sql('T637CantSalida') . ' AND ' . num_sql('T637TotalEntrada') . ' <> ' . num_sql('T637TotalSalida') . ')
          OR ' . num_sql('T637TotalEntrada') . ' < ' . num_sql('T637TotalSalida') . ')')
        ->execute([$company_id, $item, $center]);
}

// Move the stock totals (T637) of each warehouse item. $side is 'out' or 'in'; $sign +1 adds, -1 takes back (never below zero, and a missing row is left alone).
// The value that no longer fits in its column goes to the other one, so the stock gets back all its value.
// Lines taken from a delivery note already left the warehouse and are skipped.
function stock_move(PDO $bd, string $company_id, array $items, string $side, int $sign = 1): void
{
    [$col, $opposite] = $side === 'in' ? ['Entrada', 'Salida'] : ['Salida', 'Entrada'];
    $sel = $bd->prepare("SELECT T637Cant$col, T637Total$col, T637Total$opposite FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE");
    $upd = $bd->prepare("UPDATE T637TOTALES SET T637Cant$col = ?, T637Total$col = ?, T637Total$opposite = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?");
    $ins = $bd->prepare('INSERT INTO T637TOTALES (T637CodEmpresa, T637CodConcepto, T637CodCentro, T637CantEntrada, T637TotalEntrada, T637CantSalida, T637TotalSalida) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($items as $it) {
        if (trim((string) $it['tipo']) !== '1' || isset($it['remision_linea'])) {
            continue;
        }
        $quantity = (float) $it['cantidad'];
        $value = $it['base_neta'] ?? $quantity * (float) $it['costo'];
        $sel->execute([$company_id, $it['codigo_articulo'], $it['bodega']]);
        $r = $sel->fetch();
        if ($r) {
            $units = round((float) $r["T637Cant$col"] + $sign * $quantity, 4);
            $amount = (float) $r["T637Total$col"] + $sign * $value;
            $upd->execute([num_legacy(max(0.0, $units), 4), num_legacy(max(0.0, $amount), 4),
                num_legacy((float) $r["T637Total$opposite"] + ($units >= 0 ? max(0.0, -$amount) : 0.0), 4),
                $company_id, $it['codigo_articulo'], $it['bodega']]);
        } elseif ($sign > 0) {
            $ins->execute($side === 'in'
                ? [$company_id, $it['codigo_articulo'], $it['bodega'], num_legacy($quantity, 4), num_legacy($value, 4), '0', '0']
                : [$company_id, $it['codigo_articulo'], $it['bodega'], '0', '0', num_legacy($quantity, 4), num_legacy($value, 4)]);
        }
        stock_settle($bd, $company_id, (string) $it['codigo_articulo'], (string) $it['bodega'], $side === 'out' && $sign > 0);
    }
}

function stock_out(PDO $bd, string $company_id, array $items): void
{
    stock_move($bd, $company_id, $items, 'out');
}

// Save a sales invoice: header, items, stock totals, accounting document when the company posts online, and audit line.
// One transaction: if anything fails, nothing is saved. Returns ['claves' => [...], 'aviso' => text]
function invoice_save(PDO $bd, string $typed_by, array $input, ?array $pos = null): array
{
    $company_id = company_code($bd);
    $sori_user = $typed_by;
    $typed_by = substr($typed_by, 0, 20);
    $from_remission = field($input['remision'] ?? '') !== '';
    if (!$from_remission && isset($input['remision_linea'])) {
        return ['error' => 'Indique las remisiones de los ítems de la factura.'];
    }
    if ($from_remission && (field($input['orden_trabajo'] ?? '') !== '' || field($input['folio_hotel'] ?? '') !== '')) {
        return ['error' => 'La factura de remisiones no puede combinarse con una orden de trabajo o un folio.'];
    }
    if ($from_remission && !perm('remisiones')) {
        return ['error' => 'El usuario no puede consultar remisiones.'];
    }
    if (field($input['orden_trabajo'] ?? '') !== '' && !perm('ordenes_trabajo')) {
        return ['error' => 'El usuario no puede consultar órdenes de trabajo.'];
    }
    if (field($input['folio_hotel'] ?? '') !== '' && !perm('hotel', 'grabar')) {
        return ['error' => 'El usuario no puede facturar folios del hotel.'];
    }
    $own_lists = !empty($pos['lists']);
    // Who may not choose the list invoices a quote with the lists it was made with
    if (!$own_lists && field($input['cotizacion'] ?? '') !== '' && !perm('facturas', 'lista') && is_array($input['articulo'] ?? null)) {
        $quote_lists = quote_lists($bd, field($input['cotizacion']));
        $input['lista'] = array_map(static fn($code) => $quote_lists[field($code)] ?? '', array_values($input['articulo']));
        $own_lists = true;
    }
    $v = doc_validate($bd, $input, $company_id, 'facturas', $from_remission, !empty($pos['agreed']), agreed_prices($bd, $input), $own_lists);
    if (isset($v['error'])) {
        return $v;
    }
    if ($v['pago_es_bono']) {
        return ['error' => 'Registre el bono en los campos de bono prepagado.'];
    }
    $bonus_number = field($input['bono'] ?? '');
    $bonus_amount = field($input['valor_bono'] ?? '');
    $use_bonus = $bonus_number !== '' || $bonus_amount !== '';
    if ($use_bonus && !perm('bonos')) {
        return ['error' => 'El usuario no puede consultar bonos.'];
    }
    if ($use_bonus && field($input['folio_hotel'] ?? '') !== '') {
        return ['error' => 'El bono prepagado solo se aplica desde la factura.'];
    }
    $unlock_pass = field($input['clave_desbloqueo'] ?? '');
    $v['clave_desbloqueo'] = $unlock_pass;
    $st = $bd->prepare('SELECT T10ValidarCupo, T10ValidarCosto, T10ValidarTiempo, T10ContabilidadBloque FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $cfg = $st->fetch() ?: [];

    $lock = number_lock($bd, 'fac', $company_id, $v['prefijo_documento']);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo; si sigue igual, avise al administrador.'];
    }
    try {
        // Checks run inside the lock and the transaction, so stock and credit are read when used
        $bd->beginTransaction();
        if ($from_remission) {
            periods_lock($bd, $company_id);
            $error = remission_apply($bd, $v, $input);
            if ($error !== null) {
                $bd->rollBack();
                return ['error' => $error];
            }
        }
        // Withholdings the customer keeps: income tax and ICA on the value without VAT, VAT on the VAT of the invoice.
        // The customer pays the invoice less these amounts.
        $net_base = 0.0;
        $vat_total = 0.0;
        foreach ($v['articulos'] as $it) {
            $net_base += $it['cantidad'] * $it['base'] - $it['desc'];
            $vat_total += $it['iva'];
        }
        $v['retenciones'] = [];
        $v['retencion'] = 0.0;
        foreach (['renta' => ['retencion_porcentaje', $net_base, 'T620ReteRenta'], 'iva' => ['retencion_iva_porcentaje', $vat_total, 'T620ReteIVA'],
                'ica' => ['retencion_ica_porcentaje', $net_base, 'T620ReteICA']] as $kind => [$field_name, $base_amount, $account_column]) {
            $percent = decimal_pos(field($input[$field_name] ?? '') === '' ? '0' : field($input[$field_name]), true, decimals: 4, exact: true);
            if ($percent === null || $percent > 100) {
                $bd->rollBack();
                return ['error' => 'La retención no es válida: use un porcentaje entre 0 y 100, con hasta 4 decimales.'];
            }
            $amount = round($base_amount * $percent / 100, 2);
            $v['retenciones'][$kind] = ['percent' => $percent, 'amount' => $amount, 'column' => $account_column];
            $v['retencion'] += $amount;
        }
        if (round($v['retencion'], 2) > $v['total']) {
            $bd->rollBack();
            return ['error' => 'La suma de las retenciones supera el total de la factura.'];
        }
        if (isset($pos['advance'])) {
            $v['advance'] = $pos['advance'];
            $v['apartado'] = $pos['advance']['apartado'];
            if (($cfg['T10ContabilidadBloque'] ?? 'N') === 'S' || abs($v['total'] - $pos['advance']['importe']) > 0.005) {
                $bd->rollBack();
                return ['error' => ($cfg['T10ContabilidadBloque'] ?? 'N') === 'S' ? 'Los apartados requieren contabilización en línea.'
                    : 'El total de la factura cambió frente al apartado: revise el IVA de sus productos.'];
            }
        }
        $error = invoice_verify($bd, $v, $cfg, static fn(): bool => userpass_valid($sori_user, $unlock_pass));
        if ($error !== null) {
            $bd->rollBack();
            return ['error' => $error];
        }
        $v['pos_split'] = $pos['split'] ?? null;
        if ($use_bonus) {
            if (($cfg['T10ContabilidadBloque'] ?? 'N') === 'S') {
                throw new DocError('El bono requiere contabilización al guardar la factura.');
            }
            $v['bono'] = bonus_for_invoice($bd, $v, $bonus_number, $bonus_amount);
        }
        charge_request_once($bd, field($input['solicitud'] ?? ''));
        [$num, $notice] = invoice_number($bd, $company_id, $v['prefijo_documento'], $v['d']);
        $total = num_legacy($v['total'], 2);
        $credit = $v['credito'];

        $header_row = [
            'T604CodEmpresa' => $company_id, 'T604Prefijo' => $v['prefijo_documento'], 'T604NumFactura' => $num, 'T604Fecha' => $v['fecha'],
            'T604CodTercero' => $v['nit'], 'T604Total' => $total, 'T604TotalIVA' => num_legacy($v['total_iva'], 2),
            'T604TotalDescuento' => num_legacy($v['total_descuento'], 2), 'T604CodFormaPago' => $v['pago'],
            'T604Detalle' => $v['detalle'] === '' ? ' ' : $v['detalle'], 'T604Cancelado' => 'N', 'T604FechaIni' => ' ',
            'T604HoraIni' => date('H:i'), 'T604FechaFin' => ' ', 'T604HoraFin' => ' ', 'T604TiempoFactura' => ' ', 'T604Piso' => ' ',
            'T604Area' => ' ', 'T604Habitacion' => ' ', 'T604FechaVence' => $v['vencimiento'],
            'T604Vendedor' => $v['vendedor'] === '' ? ' ' : $v['vendedor'], 'T604Digita' => $typed_by, 'T604PorcRetencion' => num_legacy($v['retenciones']['renta']['percent'], 4),
            'T604Retencion' => num_legacy($v['retenciones']['renta']['amount'], 2), 'T604Impresa' => 'N', 'T604PorcReteIVA' => num_legacy($v['retenciones']['iva']['percent'], 4), 'T604ReteIVA' => num_legacy($v['retenciones']['iva']['amount'], 2), 'T604PorcReteICA' => num_legacy($v['retenciones']['ica']['percent'], 4),
            'T604ReteICA' => num_legacy($v['retenciones']['ica']['amount'], 2), 'T604PorcAUIAdmon' => '0', 'T604AUIAdmon' => '0', 'T604PorcAUIImprevisto' => '0',
            'T604AUIImprevisto' => '0', 'T604PorcAUIUtilidad' => '0', 'T604AUIUtilidad' => '0', 'T604PorcAUIIVA' => '0',
            'T604AUIIVA' => '0', 'T604ValorPagado' => num_legacy($v['retencion'], 2), 'T604DetalleLargo' => ' ', 'T604PorcOtrosDesc' => '0',
            'T604OtroDescuento' => '0', 'T604CodFormaPago2' => ' ', 'T604TotalFormaPago1' => $total, 'T604TotalFormaPago2' => '0',
            'T604OtroTercero' => ' ', 'T604NomOtroTercero' => ' ', 'T604ObservaOtroTercero' => ' ', 'T604NumAbono1' => '0',
            'T604NumAbono2' => '0', 'T604CUFE' => ' ', 'T604DesComercial' => '0', 'T604Placa' => ' ', 'T604Moneda' => 'COP',
            'T604CodFormaPagoFE' => $credit ? '1' : '0', 'T604MedioPagoFE' => '10',
        ];
        if (isset($v['bono'])) {
            $bonus = $v['bono'];
            if ($bonus['restante'] > 0) {
                $header_row['T604CodFormaPago2'] = $bonus['forma'];
                $header_row['T604TotalFormaPago1'] = num_legacy($bonus['restante'], 2);
                $header_row['T604TotalFormaPago2'] = num_legacy($bonus['importe'], 2);
                $header_row['T604NumAbono2'] = $bonus['numero'];
            } else {
                $header_row['T604CodFormaPago'] = $bonus['forma'];
                $header_row['T604NumAbono1'] = $bonus['numero'];
            }
        }
        $bd->prepare('INSERT INTO T604FACTURA (' . implode(', ', array_keys($header_row)) . ') VALUES (' . implode(', ', array_fill(0, count($header_row), '?')) . ')')
            ->execute(array_values($header_row));

        foreach ($v['articulos'] as $i => $it) {
            $line_row = [
                'T605CodEmpresa' => $company_id, 'T605Prefijo' => $v['prefijo_documento'], 'T605NumFactura' => $num, 'T605Consecutivo' => (string) ($i + 1),
                'T605Cantidad' => num_legacy($it['cantidad'], 2), 'T605CodConcepto' => $it['codigo_articulo'], 'T605Valor' => num_legacy($it['base'], 4),
                'T605ValorIVA' => num_legacy($it['iva'], 6), 'T605SubCodConcepto' => ' ', 'T605Descuento' => num_legacy($it['desc'], 4),
                'T605CodCentro' => $it['bodega'], 'T605Digita' => $typed_by, 'T605PorcIVA' => num_legacy($it['tarifa'], 2),
                'T605ValorCosto' => num_legacy($it['costo'], 4), 'T605ValorPagado' => '0', 'T605Observacion' => ' ',
                'T605Fecha' => ' ', 'T605Tercero' => ' ', 'T605FechaVence' => '01/01/1900', 'T605Lote' => ' ', 'T605PorcIVA2' => '0',
                'T605ValorIVA2' => '0', 'T605BaseImpAdic' => '0', 'T605ImpuestoAdic' => '-1', 'T605PorcImpAdic' => '0',
                'T605ValorImpAdic' => '0', 'T605TerceroAdic' => ' ',
            ];
            $bd->prepare('INSERT INTO T605FACTURADETALLE (' . implode(', ', array_keys($line_row)) . ') VALUES (' . implode(', ', array_fill(0, count($line_row), '?')) . ')')
                ->execute(array_values($line_row));
        }

        stock_out($bd, $company_id, $v['articulos']);
        if ($from_remission) {
            remission_link($bd, $company_id, $v['articulos'], $v['prefijo_documento'], $num);
        }
        // 'S' means the company posts in a batch process of the previous program; any other value posts with each invoice
        if (($cfg['T10ContabilidadBloque'] ?? 'N') !== 'S') {
            // A voucher, a layaway or a hotel prepayment already has its own entry, so the invoice always needs one
            if (isset($v['bono']) || isset($v['advance']) || field($input['folio_hotel'] ?? '') !== '' || posting_setup($bd, $company_id, $v['d']->format('Y'), '0', $v['prefijo_documento'], array_column($v['articulos'], 'codigo_articulo'))) {
                invoice_post($bd, $v, $num);
            } else {
                $notice = trim('La factura se guardó sin asiento: el prefijo no tiene configuración contable para estos artículos. ' . $notice);
            }
        }
        audit($bd, $sori_user, 'FACTURA ' . $v['prefijo_documento'] . '-' . $num);
        if (isset($pos['after'])) {
            $pos['after']($bd, $num);
        }
        if (field($input['cotizacion'] ?? '') !== '') {
            quote_link($bd, field($input['cotizacion']), $v['prefijo_documento'], (string) $num);
        }
        if (extra_enabled('taller') && field($input['orden_trabajo'] ?? '') !== '') {
            svcorder_invoice($bd, $company_id, field($input['orden_trabajo']), $v['prefijo_documento'] . '-' . $num, $v['fecha'], $v['nit']);
            svctech_invoice_snapshot($bd, $company_id, field($input['orden_trabajo']), $v['prefijo_documento'], (string) $num,
                DateTimeImmutable::createFromFormat('!d/m/Y', $v['fecha'])->format('Y-m-d'), $v['articulos']);
        }
        if (extra_enabled('hotel') && field($input['folio_hotel'] ?? '') !== '') {
            hotel_invoice($bd, $company_id, field($input['folio_hotel']), $v['prefijo_documento'], $num, $v['pago'], (float) $v['total'], (float) $v['total_iva'], $credit);
        }
        $bd->commit();
    } catch (DocError $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] invoice not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la factura. Revise los datos e intente de nuevo; si sigue igual, avise al administrador.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $v['prefijo_documento'], 'k2' => $num], 'aviso' => $notice];
}

// Give back to the stock totals what an invoice took out. The cost is the one saved in the line, so the average changes.
function stock_restore(PDO $bd, string $company_id, array $lines): void
{
    stock_move($bd, $company_id, $lines, 'out', -1);
    exit_average($bd, $company_id, array_filter($lines, static fn(array $l): bool => trim((string) $l['tipo']) === '1'));
}

// Cancel a sales invoice, like the previous program: the invoice keeps its lines and total,
// marked as cancelled; stock goes back and the accounting document of the sale is deleted.
// Not allowed if the invoice was sent electronically, has payments, or its month or day is locked.
// Returns ['claves' => [...], 'aviso' => text] or ['error' => message].
function invoice_cancel(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $doc_prefix = field($input['k1'] ?? '');
    $num = field($input['k2'] ?? '');
    $send_error = invoice_send_check($bd, $company_id, $doc_prefix, $num);
    if ($send_error !== null) {
        return ['error' => $send_error];
    }
    try {
        // Drawer totals must include movements committed before we locked the shift.
        $bd->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $bd->beginTransaction();
        periods_lock($bd, $company_id);
        $st = $bd->prepare('SELECT T604Fecha, T604Cancelado, T604CUFE, T604ValorPagado, T604Retencion, T604ReteIVA, T604ReteICA, T604CodTercero FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? FOR UPDATE');
        $st->execute([$company_id, $doc_prefix, $num]);
        $f = $st->fetch();
        if (!$f) {
            $bd->rollBack();
            return ['error' => 'Factura no encontrada.'];
        }
        if ($f['T604Cancelado'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La factura ya está anulada.'];
        }
        if (trim((string) $f['T604CUFE']) !== '') {
            $bd->rollBack();
            return ['error' => 'Una factura electrónica enviada no se anula: se corrige con una nota crédito.'];
        }
        $st = $bd->prepare('SELECT COUNT(*) FROM T626ABONO WHERE T626CodEmpresa = ? AND T626Prefijo = ? AND T626NumFactura = ? AND ' . num_sql('T626Valor') . ' <> 0');
        $st->execute([$company_id, $doc_prefix, $num]);
        // Paid starts as the sum of the withholdings; rounded, so cents do not look like a payment
        $withheld = (float) trim((string) $f['T604Retencion']) + (float) trim((string) $f['T604ReteIVA']) + (float) trim((string) $f['T604ReteICA']);
        if ((int) $st->fetchColumn() || round((float) trim((string) $f['T604ValorPagado']), 2) > round($withheld, 2)) {
            $bd->rollBack();
            return ['error' => 'La factura tiene abonos y no se puede anular.'];
        }
        $st = $bd->prepare("SELECT COUNT(*) FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = '6' AND COALESCE(T611Anular, 'N') <> 'S' AND T611Prefijo = ? AND T611NumFactura = ?");
        $st->execute([$company_id, $doc_prefix, $num]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'La factura tiene devoluciones y no se puede anular.'];
        }
        // What the workshop, the hotel and the POS did stands with their module off, which only hides its pages
        $st = $bd->prepare('SELECT Id FROM SORI_TEC_LIQ_LINEA WHERE Empresa = ? AND Prefijo = ? AND Factura = ? LIMIT 1 FOR UPDATE');
        $st->execute([$company_id, $doc_prefix, $num]);
        if ($st->fetchColumn() !== false) {
            throw new DocError('La factura tiene una comisión liquidada: registre una devolución.');
        }
        // A closed hotel folio is not reopened: its room may already have another guest
        $st = $bd->prepare('SELECT COUNT(*) FROM T824FOLIO WHERE T824NumFactura = ?');
        $st->execute([$doc_prefix . '-' . $num]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'La factura cerró un folio de hotel y no se puede anular: registre una devolución.'];
        }
        // Take the accounting period lock before the shift, as customer returns do.
        $d = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $f['T604Fecha']));
        if ($d === false) {
            $bd->rollBack();
            return ['error' => 'La factura tiene una fecha no válida.'];
        }
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }

        // The closing report of a POS shift is not rewritten: a sale of a closed shift is returned, not annulled
        $st = $bd->prepare('SELECT Numero FROM SORI_POS_APARTADO WHERE Empresa = ? AND Prefijo = ? AND Factura = ?');
        $st->execute([$company_id, $doc_prefix, $num]);
        if ($st->fetchColumn() !== false) {
            $bd->rollBack();
            return ['error' => 'La factura salió de un apartado y no se puede anular: registre una devolución.'];
        }
        $st = $bd->prepare("SELECT t.Estado, t.Numero, t.Base FROM SORI_POS_PAGO p JOIN SORI_POS_TURNO t ON t.Empresa = p.Empresa AND t.Numero = p.Turno
            WHERE p.Empresa = ? AND p.Prefijo = ? AND p.Factura = ? LIMIT 1 FOR UPDATE");
        $st->execute([$company_id, $doc_prefix, $num]);
        $shift = $st->fetch();
        if ($shift && $shift['Estado'] === 'C') {
            $bd->rollBack();
            return ['error' => 'La venta es de un turno cerrado y no se puede anular: registre una devolución.'];
        }
        require_once __DIR__ . '/../extras/pos/logic.php';
        if ($shift) {
            $cash = 0.0;
            foreach (pos_payments($bd, $doc_prefix, $num) as $payment) {
                if ($payment['Fuente'] === 'contado') {
                    $cash += (float) $payment['Valor'];
                }
            }
            $tip = pos_tip_of($bd, $doc_prefix, $num);
            if (($tip['Fuente'] ?? '') === 'contado') {
                $cash += (float) $tip['Valor'];
            }
            if ($cash > 0) {
                $expected = pos_shift_expected($bd, $shift);
                if ($cash > $expected + 0.005) {
                    throw new DocError('La anulación supera el efectivo del cajón: ' . num_format($expected, 2) . '.');
                }
            }
        }
        pos_tip_cancel($bd, $doc_prefix, $num);

        // Stock: the invoice lines, with the cost saved in each one
        $st = $bd->prepare(
            'SELECT d.T605CodConcepto AS codigo_articulo, d.T605Cantidad AS cantidad, d.T605ValorCosto AS costo, TRIM(d.T605CodCentro) AS bodega,
                    (SELECT c.T603Tipo FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.T605CodEmpresa AND c.T603Codigo = d.T605CodConcepto LIMIT 1) AS tipo
             FROM T605FACTURADETALLE d WHERE d.T605CodEmpresa = ? AND d.T605Prefijo = ? AND d.T605NumFactura = ?
             ORDER BY CAST(d.T605Consecutivo AS UNSIGNED), d.T605Digita'
        );
        $st->execute([$company_id, $doc_prefix, $num]);
        // What came from delivery notes did not take the stock: the delivery notes get their quantity back instead
        $lines_to_restore = $st->fetchAll();
        $delivered = remission_unlink($bd, $company_id, $doc_prefix, $num);
        foreach ($lines_to_restore as $i => $line) {
            $from_note = min((float) $line['cantidad'], $delivered[$line['codigo_articulo']] ?? 0.0);
            if ($from_note > 0) {
                $delivered[$line['codigo_articulo']] -= $from_note;
                $lines_to_restore[$i]['cantidad'] = round((float) $line['cantidad'] - $from_note, 4);
                if ($lines_to_restore[$i]['cantidad'] <= 0) {
                    unset($lines_to_restore[$i]);
                }
            }
        }
        stock_restore($bd, $company_id, $lines_to_restore);

        $year = $d->format('Y');
        $st = $bd->prepare(
            "SELECT DISTINCT m.T106CodTipoDoc, m.T106SubNumeroDoc,
                    EXISTS (
                        SELECT 1 FROM T620CONCEPTOCONTAB c
                        WHERE c.T620CodEmpresa = m.T106CodEmpresa AND c.T620Agno = m.T106Agno
                          AND c.T620CodProceso = '0' AND c.T620TipoTransaccion = ?
                          AND c.T620CodTipoDocContab = m.T106CodTipoDoc
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM T620CONCEPTOCONTAB c
                        WHERE c.T620CodEmpresa = m.T106CodEmpresa AND c.T620Agno = m.T106Agno
                          AND c.T620CodTipoDocContab = m.T106CodTipoDoc AND c.T620CodProceso <> '0'
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM T604FACTURA f
                        JOIN T620CONCEPTOCONTAB c ON c.T620CodEmpresa = f.T604CodEmpresa
                          AND c.T620Agno = m.T106Agno AND c.T620CodProceso = '0'
                          AND c.T620TipoTransaccion = f.T604Prefijo AND c.T620CodTipoDocContab = m.T106CodTipoDoc
                        WHERE f.T604CodEmpresa = m.T106CodEmpresa AND f.T604NumFactura = m.T106NumeroDoc
                          AND f.T604Fecha = m.T106Fecha AND f.T604CodTercero = m.T106Nit AND f.T604Prefijo <> ?
                    ) AS configurado
             FROM T106MOVIMIENTO m
             JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno
                  AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
             WHERE m.T106CodEmpresa = ? AND m.T106Agno = ? AND m.T106NumeroDoc = ? AND m.T106CodSubTipoDoc = ?
                  AND m.T106Fecha = ? AND (m.T106SubNumeroDoc LIKE 'SORI:SALE:%' OR m.T106Nit = ?)
                  AND h.T104Aplicacion = 'FACTURACIO'"
        );
        $st->execute([$doc_prefix, $doc_prefix, $company_id, $year, $num, $num, $d->format('d/m/Y'), $f['T604CodTercero']]);
        $posted_done = [];
        $legacy = [];
        $has_legacy = false;
        $source = 'SORI:SALE:' . $doc_prefix;
        foreach ($st->fetchAll() as $entry) {
            $marker = trim((string) $entry['T106SubNumeroDoc']);
            $type = $entry['T106CodTipoDoc'];
            if (str_starts_with($marker, 'SORI:SALE:') || str_starts_with($marker, 'SORI:BUY:')) {
                if ($marker === $source) {
                    $posted_done[$type] = $type;
                }
                continue;
            }
            $has_legacy = true;
            if ((int) $entry['configurado']) {
                $legacy[$type] = $type;
            }
        }
        $matches = $posted_done ?: $legacy;
        if (count($matches) > 1 || (!$matches && $has_legacy)) {
            throw new DocError('No se pudo identificar el asiento de la factura. La factura sigue activa.');
        }
        if ($matches) {
            money_reconciled_stop($bd, $company_id, $year, (string) reset($matches), $num);
            $clave = [$company_id, $year, reset($matches), $num];
            $bd->prepare('DELETE FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ?')->execute($clave);
            $bd->prepare('DELETE FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?')->execute($clave);
        }

        $bd->prepare("UPDATE T604FACTURA SET T604Cancelado = 'S' WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?")
            ->execute([$company_id, $doc_prefix, $num]);
        $bd->prepare("UPDATE T646ORDENTRABAJO SET T646NumFactura = ' ' WHERE T646CodEmpresa = ? AND T646NumFactura = ?")
            ->execute([$company_id, $doc_prefix . '-' . $num]);
        audit($bd, $typed_by, 'ANULACION FACTURA ' . $doc_prefix . '-' . $num, '3');
        $bd->commit();
    } catch (DocError $ex) {
        $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] invoice not cancelled');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo anular la factura.'];
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $doc_prefix, 'k2' => $num], 'aviso' => 'La factura quedó anulada.'];
}
