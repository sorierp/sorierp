<?php
// Direct treasury collections and their accounting documents.
// FILE: app/recaudos/recaudo.php
declare(strict_types=1);

function recaudo_types(PDO $bd, string $company): array
{
    $st = $bd->prepare("SELECT T26Codigo AS codigo, T26Nombre AS nombre FROM T26TIPODOCUMENTOCIA
        WHERE T26CodEmpresa = ? AND T26Codigo <> ? AND T26Activo = 'S' AND (T26Nombre LIKE '%RECIBO%CAJA%' OR T26Nombre LIKE '%RECAUDO%')
        ORDER BY CAST(T26Codigo AS UNSIGNED), T26Codigo");
    $st->execute([$company, CLOSE_DOCTYPE]);
    return $st->fetchAll();
}

function recaudo_concepts(PDO $bd, string $company, string $year): array
{
    $st = $bd->prepare("SELECT T123Codigo AS codigo, T123Nombre AS nombre FROM T123CONCEPTO
        WHERE T123CodEmpresa = ? AND T123Agno = ? AND T123Recaudo = 'S' ORDER BY T123Nombre");
    $st->execute([$company, $year]);
    return $st->fetchAll();
}

function recaudo_save(PDO $bd, string $user, array $input): array
{
    $company = company_code($bd);
    [$date, $error] = expense_checkbase($bd, $company, $input, true);
    if ($error !== null) {
        return ['error' => $error];
    }
    $year = $date->format('Y');
    $day = $date->format('d/m/Y');
    $type = field($input['tipo'] ?? '');
    $third = field($input['tercero'] ?? '');
    $bank = field($input['cuenta'] ?? '');
    $center = field($input['centro'] ?? '');
    $center = $center === '' ? '00' : $center;
    $note = field($input['observacion'] ?? '');
    if (!in_array($type, array_column(recaudo_types($bd, $company), 'codigo'), true)) {
        return ['error' => 'Elija un tipo activo de recibo de caja o recaudo.'];
    }
    if (text_len($third) > 15 || text_len($center) > 6
        || expense_one($bd, 'SELECT 1 FROM T24CENTROCOSTO WHERE T24CodEmpresa = ? AND T24CodCentro = ?', [$company, $center]) === null) {
        return ['error' => 'Revise el tercero y el centro de costo.'];
    }
    if (!str_starts_with($bank, '11') || !expense_account_ok($bd, $year, $bank)) {
        return ['error' => 'Indique una cuenta de movimiento de caja o banco.'];
    }

    $items = $input['items'] ?? null;
    if (!is_array($items) || count($items) > 50) {
        return ['error' => 'Ingrese entre 1 y 50 conceptos.'];
    }
    $eligible = array_column(recaudo_concepts($bd, $company, $year), 'nombre', 'codigo');
    $concepts = [];
    $lines = [];
    $total = 0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            return ['error' => 'Concepto no válido.'];
        }
        $concept = field($item['concepto'] ?? '');
        $account = field($item['credito'] ?? '');
        $amount = field($item['valor'] ?? '');
        if ($concept === '' && $account === '' && $amount === '') {
            continue;
        }
        $cents = accounting_cents($amount);
        if (!isset($eligible[$concept]) || isset($concepts[$concept]) || $cents === null || $cents <= 0
            || $account === $bank || !expense_account_ok($bd, $year, $account)) {
            return ['error' => 'Revise el concepto habilitado, la cuenta de crédito y el valor. Cada concepto se registra una vez.'];
        }
        $value = num_legacy($cents / 100, 2);
        $concepts[$concept] = $value;
        $lines[] = ['cta' => $account, 'debit' => '0', 'credit' => $value, 'nit' => $third, 'center' => $center];
        $total += $cents;
    }
    if (!$lines) {
        return ['error' => 'Ingrese al menos un concepto con valor.'];
    }
    if ($total > MONEY_MAX * 100) {
        return ['error' => 'El total del recaudo supera ' . MONEY_LIMIT . '.'];
    }
    $total_value = num_legacy($total / 100, 2);
    array_unshift($lines, ['cta' => $bank, 'debit' => $total_value, 'credit' => '0', 'nit' => $third, 'center' => $center]);

    return in_transaction($bd, function () use ($bd, $company, $year, $day, $date, $type, $third, $bank, $note, $total_value, $concepts, $lines, $user, $input): array {
        $closed = period_locked($bd, $company, $date);
        if ($closed !== null) {
            return ['error' => $closed];
        }
        charge_request_once($bd, field($input['solicitud'] ?? ''));
        $previous_receipt = expense_one($bd, 'SELECT MAX(CAST(T132Numero AS UNSIGNED)) FROM T132RECAUDO
            WHERE T132CodEmpresa = ? AND T132Agno = ? AND T132Prefijo = ?', [$company, $year, $type]);
        $previous_entry = expense_one($bd, 'SELECT MAX(CAST(T104NumeroDoc AS UNSIGNED)) FROM T104DOCUMENTO
            WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?', [$company, $year, $type]);
        $number = (string) (max((int) $previous_receipt, (int) $previous_entry) + 1);
        if (strlen($number) > 10) {
            return ['error' => 'Se agotó la numeración del recaudo.'];
        }
        $bd->prepare('INSERT INTO T132RECAUDO
            (T132CodEmpresa,T132Agno,T132Prefijo,T132Numero,T132Nit,T132Observacion,T132Fecha,T132Valor,T132CuentaBanco)
            VALUES (?,?,?,?,?,?,?,?,?)')->execute([$company,$year,$type,$number,$third,$note,$day,$total_value,$bank]);
        $line = $bd->prepare('INSERT INTO T133RECAUDOCONCEPTO
            (T133CodEmpresa,T133Agno,T133Prefijo,T133Numero,T133CodCpto,T133Valor) VALUES (?,?,?,?,?,?)');
        foreach ($concepts as $code => $value) {
            $line->execute([$company,$year,$type,$number,$code,$value]);
        }
        post_document($bd, $company, $year, $type, $number, $day, 'RECAUDO', $note === '' ? 'Recaudo directo' : $note, $total_value, $lines);
        audit($bd, $user, "RECAUDO $year-$type-$number");
        return ['claves' => ['k0' => $company, 'k1' => $year, 'k2' => $type, 'k3' => $number]];
    }, 'No se pudo guardar el recaudo.');
}

// Cancel a direct collection: the record keeps its number with value zero and the entry is removed
function recaudo_cancel(PDO $bd, string $user, array $input): array
{
    $company = company_code($bd);
    $key = [$company, field($input['k1'] ?? ''), field($input['k2'] ?? ''), field($input['k3'] ?? '')];
    return in_transaction($bd, static function () use ($bd, $user, $company, $key): array {
        periods_lock($bd, $company);
        [, $year, $type, $number] = $key;
        $st = $bd->prepare('SELECT * FROM T132RECAUDO WHERE T132CodEmpresa = ? AND T132Agno = ? AND T132Prefijo = ? AND T132Numero = ? FOR UPDATE');
        $st->execute($key);
        $r = $st->fetch();
        if (!$r) {
            return ['error' => 'El recaudo no existe.'];
        }
        if ((float) $r['T132Valor'] == 0.0) {
            return ['error' => 'El recaudo ya está anulado.'];
        }
        $date = expense_date(trim((string) $r['T132Fecha']));
        if ($date === null) {
            return ['error' => 'La fecha del recaudo no es válida.'];
        }
        $locked = period_locked($bd, $company, $date);
        if ($locked !== null) {
            return ['error' => $locked];
        }
        money_entry_void($bd, $company, $year, $type, $number);
        $bd->prepare("UPDATE T132RECAUDO SET T132Valor = '0', T132Observacion = ? WHERE T132CodEmpresa = ? AND T132Agno = ? AND T132Prefijo = ? AND T132Numero = ?")
            ->execute([cancelled_note((string) $r['T132Observacion']), ...$key]);
        $bd->prepare("UPDATE T133RECAUDOCONCEPTO SET T133Valor = '0' WHERE T133CodEmpresa = ? AND T133Agno = ? AND T133Prefijo = ? AND T133Numero = ?")->execute($key);
        audit($bd, $user, "ANULADO RECAUDO $year-$type-$number");
        return ['aviso' => 'El recaudo quedó anulado.'];
    }, 'No se pudo anular el recaudo.');
}
