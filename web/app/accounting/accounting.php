<?php
// Manual accounting vouchers and month locks in the company accounting tables.
// FILE: app/accounting/accounting.php
declare(strict_types=1);

function accounting_manualtypes(PDO $bd, string $company, string $year): array
{
    $st = $bd->prepare(
        "SELECT d.T26Codigo AS codigo, d.T26Nombre AS nombre FROM T26TIPODOCUMENTOCIA d
         WHERE d.T26CodEmpresa = ? AND d.T26Activo = 'S' AND d.T26Codigo <> ?
           AND NOT EXISTS (SELECT 1 FROM T620CONCEPTOCONTAB c WHERE c.T620CodEmpresa = d.T26CodEmpresa
                           AND c.T620Agno = ? AND c.T620CodTipoDocContab = d.T26Codigo)
           AND NOT (d.T26Codigo = '16' AND EXISTS (SELECT 1 FROM T138PERIODO WHERE T138CodEmpresa = d.T26CodEmpresa))
         ORDER BY d.T26Nombre, d.T26Codigo"
    );
    // Types 99 and 16 are reserved: a manual voucher would pass as the year-end close, or as the payroll of the period with its number
    $st->execute([$company, CLOSE_DOCTYPE, $year]);
    return $st->fetchAll();
}

function accounting_cents(string $value): ?int
{
    if ($value === '') {
        return 0;
    }
    if (!preg_match('/^\d{1,12}(?:\.\d+)?$/D', $value) || thousands_point($value)) {
        return null;
    }
    [$whole, $fraccion] = array_pad(explode('.', $value, 2), 2, '');
    $fraccion = str_pad($fraccion, 3, '0');
    return (int) $whole * 100 + (int) substr($fraccion, 0, 2) + ((int) $fraccion[2] >= 5 ? 1 : 0);
}

function accounting_savemanual(PDO $bd, string $user, array $input, string $request = ''): array
{
    $company = company_code($bd);
    $date = field($input['fecha'] ?? '');
    $type = field($input['tipo'] ?? '');
    $description = field($input['descripcion'] ?? '');
    if (!report_date($date)) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($description === '' || text_len($description) > 255) {
        return ['error' => 'Indique un concepto de hasta 255 caracteres.'];
    }
    $d = new DateTimeImmutable($date);
    $year = $d->format('Y');
    $legacy_date = $d->format('d/m/Y');
    $journal = $input['lineas'] ?? [];
    if (!is_array($journal) || count($journal) > 100) {
        return ['error' => 'Indique los movimientos del comprobante.'];
    }

    try {
        $bd->beginTransaction();
        $locked = period_locked($bd, $company, $d);
        if ($locked !== null) {
            throw new DocError($locked);
        }
        if (!in_array($type, array_map('strval', array_column(accounting_manualtypes($bd, $company, $year), 'codigo')), true)) {
            throw new DocError('Tipo de comprobante manual no válido.');
        }
        $account = $bd->prepare("SELECT T100Tercero, T100CentroCosto FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ? AND T100Movimiento = 'S'");
        $tercero = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
        $center_exists = $bd->prepare('SELECT 1 FROM T24CENTROCOSTO WHERE T24CodEmpresa = ? AND T24CodCentro = ?');
        $debit_sum = 0;
        $credit_sum = 0;
        $rows = [];
        foreach ($journal as $i => $line) {
            $code = field($line['cuenta'] ?? '');
            $tax_id = field($line['tercero'] ?? '');
            $cost_center = field($line['centro'] ?? '');
            $detail = field($line['detalle'] ?? '');
            $debit = accounting_cents(field($line['debito'] ?? ''));
            $credit = accounting_cents(field($line['credito'] ?? ''));
            if ($code === '' && $tax_id === '' && $cost_center === '' && $detail === '' && $debit === 0 && $credit === 0) {
                continue;
            }
            $problem = str_replace('{n}', (string) ((int) $i + 1), 'Revise la cuenta, el tercero, el centro o el valor de la línea {n}.');
            if ($code === '' || text_len($tax_id) > 15 || text_len($detail) > 100
                || $debit === null || $credit === null || ($debit > 0) === ($credit > 0)) {
                throw new DocError($problem);
            }
            $account->execute([$company, $year, $code]);
            $flags = $account->fetch();
            if (!$flags || ($flags['T100Tercero'] === 'S' && $tax_id === '') || ($flags['T100CentroCosto'] === 'S' && $cost_center === '')) {
                throw new DocError($problem);
            }
            if ($tax_id !== '') {
                $tercero->execute([$company, $tax_id]);
                if (!$tercero->fetchColumn()) {
                    throw new DocError($problem);
                }
            }
            if ($cost_center !== '') {
                $center_exists->execute([$company, $cost_center]);
                if (!$center_exists->fetchColumn()) {
                    throw new DocError($problem);
                }
            }
            $debit_sum += $debit;
            $credit_sum += $credit;
            $rows[] = [$code, $tax_id, $cost_center, $detail, $debit, $credit];
        }
        if ($debit_sum > MONEY_MAX * 100 || $credit_sum > MONEY_MAX * 100) {
            throw new DocError('El total del comprobante supera ' . MONEY_LIMIT . '.');
        }
        if ($debit_sum === 0 || $debit_sum !== $credit_sum) {
            throw new DocError('Los débitos y créditos deben ser iguales y mayores que cero.');
        }
        charge_request_once($bd, $request);
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) + 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?');
        $st->execute([$company, $year, $type]);
        $number = (string) $st->fetchColumn();
        $lines = [];
        foreach ($rows as [$code, $tax_id, $cost_center, $detail, $debit, $credit]) {
            $lines[] = ['cta' => $code, 'debit' => num_legacy($debit / 100, 2), 'credit' => num_legacy($credit / 100, 2), 'nit' => $tax_id === '' ? ' ' : $tax_id,
                'center' => $cost_center === '' ? ' ' : $cost_center, 'detail' => $detail === '' ? ' ' : $detail];
        }
        post_document($bd, $company, $year, $type, $number, $legacy_date, 'CONTABILID', $description, num_legacy($debit_sum / 100, 2), $lines, 1);
        audit($bd, $user, "COMPROBANTE $year-$type-$number");
        $bd->commit();
        return ['claves' => ['k0' => $company, 'k1' => $year, 'k2' => $type, 'k3' => $number]];
    } catch (DocError $e) {
        $bd->rollBack();
        return ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] manual voucher not saved');
        error_log('ERROR: [2/2] ' . $e->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el comprobante.'];
    }
}

function accounting_months(PDO $bd, string $company): array
{
    $st = $bd->prepare('SELECT DISTINCT T118Agno AS anio, CAST(T118Mes AS UNSIGNED) AS mes FROM T118MESBLOQUEADO WHERE T118CodEmpresa = ? ORDER BY 1 DESC, 2 DESC');
    $st->execute([$company]);
    return $st->fetchAll();
}

function accounting_days(PDO $bd, string $company): array
{
    $st = $bd->prepare('SELECT T154Fecha FROM T154BLOQUEAFECHA WHERE T154CodEmpresa = ? ORDER BY '
        . date_sql('T154Fecha') . ' DESC');
    $st->execute([$company]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function accounting_setperiod(PDO $bd, string $user, string $period, string $scope, string $action): ?string
{
    $day = $scope === 'dia';
    if (!in_array($scope, ['mes', 'dia'], true) || !in_array($action, ['cerrar', 'abrir'], true)
        || ($day ? !report_date($period) : !preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $period))) {
        return 'Período no válido.';
    }
    $company = company_code($bd);
    $year = substr($period, 0, 4);
    $value = $day ? (new DateTimeImmutable($period))->format('d/m/Y') : (int) substr($period, 5);
    $clave = [$company, $year, $value];
    $table = $day ? 'T154BLOQUEAFECHA' : 'T118MESBLOQUEADO';
    $cols = $day ? 'T154CodEmpresa, T154Agno, T154Fecha' : 'T118CodEmpresa, T118Agno, T118Mes';
    $where = $day ? 'T154CodEmpresa = ? AND T154Agno = ? AND T154Fecha = ?'
        : 'T118CodEmpresa = ? AND T118Agno = ? AND CAST(T118Mes AS UNSIGNED) = ?';
    try {
        $bd->beginTransaction();
        periods_lock($bd, $company);
        $verify = $bd->prepare("SELECT 1 FROM $table WHERE $where LIMIT 1 FOR UPDATE");
        $verify->execute($clave);
        $closed = (bool) $verify->fetchColumn();
        if ($action === 'cerrar' && !$closed) {
            $bd->prepare("INSERT INTO $table ($cols) VALUES (?, ?, ?)")->execute($clave);
            audit($bd, $user, "CIERRE CONTABLE $period");
        }
        if ($action === 'abrir' && $closed) {
            $bd->prepare("DELETE FROM $table WHERE $where")->execute($clave);
            audit($bd, $user, "REAPERTURA CONTABLE $period");
        }
        $bd->commit();
        return null;
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] accounting period not saved');
        error_log('ERROR: [2/2] ' . $e->getMessage() . ' -abort');
        return 'No se pudo actualizar el período.';
    }
}

// ---------------------------------------------------------------- bank reconciliation

const RECONCILE_NONE = '01/01/1900';

// First year with pending movements of the account: the year of its first reconciliation. Before it, the balance counts as reconciled.
function reconcile_start(PDO $bd, string $company_id, string $account, string $year): string
{
    $st = $bd->prepare('SELECT MIN(T106Agno) FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106CodCta = ? AND T106Agno <= ? AND '
        . reconciled_date_sql('T106FechaConciliado', 'T106Fecha') . " >= '1900-01-02'");
    $st->execute([$company_id, $account, $year]);
    return max((string) ($st->fetchColumn() ?: $year), ledger_start($bd, $company_id, $year));
}

// Movements of a bank or cash account up to a date: the ones not reconciled yet and the ones reconciled in this same cut.
function reconcile_list(PDO $bd, string $year, string $account, DateTimeImmutable $to, bool $pending_only = false, bool $later_only = false): array
{
    $cleared = reconciled_date_sql('m.T106FechaConciliado', 'm.T106Fecha');
    $cut_filter = $pending_only || $later_only ? "$cleared > ?" : "$cleared = ?";
    $status_filter = $later_only ? $cut_filter : "($cleared IS NULL OR $cleared <= '1900-01-01' OR $cut_filter)";
    $company_id = company_code($bd);
    $st = $bd->prepare('SELECT m.T106Agno AS anio, m.T106CodTipoDoc AS tipo, m.T106NumeroDoc AS numero, m.T106ConsecCta AS consec, m.T106Fecha AS fecha, TRIM(m.T106Nit) AS nit, TRIM(m.T106Detalle) AS detalle,
            ' . num_sql('m.T106ValorDebito') . ' AS debito, ' . num_sql('m.T106ValorCredito') . " AS credito,
            CASE WHEN $cleared >= '1900-01-02' THEN TRIM(m.T106FechaConciliado) ELSE '' END AS conciliado
        FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
        WHERE m.T106CodEmpresa = ? AND m.T106Agno BETWEEN ? AND ? AND m.T106CodCta = ? AND COALESCE(h.T104Anulado, 'N') <> 'S' AND " . date_sql('m.T106Fecha') . " <= ?
          AND $status_filter
        ORDER BY " . date_sql('m.T106Fecha') . ', m.T106CodTipoDoc, CAST(m.T106NumeroDoc AS UNSIGNED), CAST(m.T106ConsecCta AS UNSIGNED)');
    $st->execute([$company_id, reconcile_start($bd, $company_id, $account, $year), $year, $account, $to->format('Y-m-d'), $to->format('Y-m-d')]);
    return $st->fetchAll();
}

// Balances at the cut include movements reconciled in earlier cuts.
function reconcile_totals(PDO $bd, string $account, DateTimeImmutable $to): array
{
    $net = num_sql('m.T106ValorDebito') . ' - ' . num_sql('m.T106ValorCredito');
    $date = date_sql('m.T106Fecha');
    $cleared = reconciled_date_sql('m.T106FechaConciliado', 'm.T106Fecha');
    $st = $bd->prepare("SELECT COALESCE(SUM($net), 0) AS book,
            COALESCE(SUM(CASE WHEN m.T106Agno < ? OR $cleared BETWEEN '1900-01-02' AND ? THEN 0 ELSE $net END), 0) AS pending
        FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa
            AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
        WHERE m.T106CodEmpresa = ? AND m.T106Agno BETWEEN ? AND ? AND m.T106CodCta = ?
            AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $date <= ?");
    $date_to = $to->format('Y-m-d');
    $company_id = company_code($bd);
    $year = $to->format('Y');
    $st->execute([reconcile_start($bd, $company_id, $account, $year), $date_to, $company_id, ledger_start($bd, $company_id, $year), $year, $account, $date_to]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

function reconcile_pdf(PDO $bd, string $account, DateTimeImmutable $to): string
{
    $owns_transaction = !$bd->inTransaction();
    if ($owns_transaction) {
        $bd->beginTransaction();
    }
    try {
        $totals = reconcile_totals($bd, $account, $to);
        $pending = reconcile_list($bd, $to->format('Y'), $account, $to, true);
    } finally {
        if ($owns_transaction) {
            $bd->rollBack();
        }
    }
    $money = static fn($value): string => number_format((float) $value, 2, ',', '.');
    $context = $account . ' al ' . $to->format('d/m/Y') . ' | Libros ' . $money($totals['book'])
        . ' | Pendiente ' . $money($totals['pending']) . ' | Extracto esperado ' . $money($totals['book'] - $totals['pending']);
    $rows = array_map(static fn(array $row): array => [
        $row['tipo'] . '-' . $row['numero'], $row['fecha'], $row['detalle'], $money($row['debito']), $money($row['credito']),
    ], $pending);
    return report_pdf('Conciliación bancaria · Movimientos pendientes', $context,
        ['Documento', 'Fecha', 'Detalle', 'Débito', 'Crédito'], $rows);
}

function reconcile_archive_lookup(PDO $bd, string $account, DateTimeImmutable $to, bool $pdf = false): string|false
{
    $column = $pdf ? 'PDF' : 'Corte';
    $st = $bd->prepare("SELECT $column FROM SORI_CONCILIACION WHERE Empresa = ? AND Cuenta = ? AND Corte = ?");
    $st->execute([company_code($bd), $account, $to->format('Y-m-d')]);
    return $st->fetchColumn();
}

function reconcile_archive_save(PDO $bd, string $user, string $account, DateTimeImmutable $to): array
{
    $company = company_code($bd);
    return in_transaction($bd, function () use ($bd, $company, $user, $account, $to) {
        periods_lock($bd, $company);
        if (reconcile_archive_lookup($bd, $account, $to) !== false) {
            return ['error' => 'Ya existe una copia archivada para esta cuenta y corte.'];
        }
        $st = $bd->prepare('INSERT INTO SORI_CONCILIACION (Empresa, Cuenta, Corte, PDF) VALUES (?, ?, ?, ?)');
        $st->bindValue(1, $company);
        $st->bindValue(2, $account);
        $st->bindValue(3, $to->format('Y-m-d'));
        $st->bindValue(4, reconcile_pdf($bd, $account, $to), PDO::PARAM_LOB);
        $st->execute();
        audit($bd, $user, 'ARCHIVO CONCILIACION ' . $account . ' ' . $to->format('d/m/Y'));
        return ['ok' => 'Copia del corte archivada.'];
    }, 'No se pudo archivar la conciliación.');
}

function reconcile_archive_delete(PDO $bd, string $user, string $account, DateTimeImmutable $to): array
{
    $company = company_code($bd);
    return in_transaction($bd, function () use ($bd, $company, $user, $account, $to) {
        periods_lock($bd, $company);
        $st = $bd->prepare('DELETE FROM SORI_CONCILIACION WHERE Empresa = ? AND Cuenta = ? AND Corte = ?');
        $st->execute([$company, $account, $to->format('Y-m-d')]);
        if ($st->rowCount() !== 1) {
            return ['error' => 'No hay una copia archivada para esta cuenta y corte.'];
        }
        audit($bd, $user, 'BORRA ARCHIVO CONCILIACION ' . $account . ' ' . $to->format('d/m/Y'));
        return ['ok' => 'Copia archivada eliminada.'];
    }, 'No se pudo eliminar la copia de la conciliación.');
}

// A browser sends a single JSON field. The marker also protects the fallback form from PHP's input limit.
function reconcile_selection(array $input): ?array
{
    if (($input['marcas_completas'] ?? '') !== '1') {
        return null;
    }
    if (array_key_exists('marcas_json', $input)) {
        $value = is_string($input['marcas_json']) ? json_decode($input['marcas_json'], true) : null;
        $marks = $value;
    } else {
        $marks = $input['marcar'] ?? [];
    }
    return is_array($marks) && array_is_list($marks) && count(array_filter($marks, 'is_string')) === count($marks) ? $marks : null;
}

function reconcile_revision(array $rows): string
{
    $records = array_map(static fn(array $row): string => serialize($row), $rows);
    sort($records, SORT_STRING);
    return hash('sha256', implode("\n", $records));
}

// Mark as reconciled (with the cut date) the movements chosen and unmark the others shown. Input: cuenta, hasta (dd/mm/yyyy), marcar[] = "anio|tipo|numero|consec".
function reconcile_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $account = field($input['cuenta'] ?? '');
    $to = DateTimeImmutable::createFromFormat('!d/m/Y', field($input['hasta'] ?? ''));
    if ($to === false || $to->format('d/m/Y') !== field($input['hasta'])) {
        return ['error' => 'Fecha del corte no válida: use dd/mm/aaaa.'];
    }
    if ($account === '' || !str_starts_with($account, '11')) {
        return ['error' => 'Elija una cuenta de banco o caja (empieza por 11).'];
    }
    $chosen = array_flip(array_map('strval', (array) ($input['marcar'] ?? [])));
    $year = $to->format('Y');
    return in_transaction($bd, function () use ($bd, $company_id, $account, $to, $year, $chosen, $typed_by, $input) {
        $locked = period_locked($bd, $company_id, $to);
        if ($locked !== null) {
            throw new DocError($locked);
        }
        $upd = $bd->prepare('UPDATE T106MOVIMIENTO SET T106FechaConciliado = ? WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ? AND T106ConsecCta = ? AND T106CodCta = ?');
        $rows = reconcile_list($bd, $year, $account, $to);
        if (array_key_exists('revision', $input) && field($input['revision']) !== reconcile_revision($rows)) {
            return ['error' => 'Los movimientos de este corte cambiaron. Revise la lista actual antes de guardar.'];
        }
        $marked = 0;
        foreach ($rows as $m) {
            $key = $m['anio'] . '|' . $m['tipo'] . '|' . $m['numero'] . '|' . $m['consec'];
            $checked = isset($chosen[$key]);
            $marked += $checked ? 1 : 0;
            if ($checked === ($m['conciliado'] !== '')) {
                continue;
            }
            $value = $checked ? $to->format('d/m/Y') : RECONCILE_NONE;
            $upd->execute([$value, $company_id, $m['anio'], $m['tipo'], $m['numero'], $m['consec'], $account]);
        }
        audit($bd, $typed_by, 'CONCILIACION ' . $account . ' ' . $to->format('d/m/Y'));
        return ['ok' => 'Conciliación guardada: ' . $marked . ' movimientos conciliados al ' . $to->format('d/m/Y') . '.'];
    }, 'No se pudo guardar la conciliación.');
}

// ---------------------------------------------------------------- year-end close

const CLOSE_DOCTYPE = '99';

// What the close of a year would do: the net of every result account (4 to 7), the profit or loss and whether it is already done.
function close_preview(PDO $bd, string $year): array
{
    $company_id = company_code($bd);
    $st = $bd->prepare('SELECT m.T106CodCta AS cta, ' . num_sql('m.T106ValorDebito') . ' - ' . num_sql('m.T106ValorCredito') . ' AS net
        FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
        WHERE m.T106CodEmpresa = ? AND m.T106Agno = ? AND (h.T104CodTipoDoc <> ? OR h.T104Aplicacion IN (\'RECAUDO\', \'BONO\')) AND COALESCE(h.T104Anulado, \'N\') <> \'S\' AND LEFT(m.T106CodCta, 1) IN (\'4\', \'5\', \'6\', \'7\')');
    $st->execute([$company_id, $year, CLOSE_DOCTYPE]);
    $by_account = [];
    foreach ($st->fetchAll() as $r) {
        $by_account[$r['cta']] = ($by_account[$r['cta']] ?? 0.0) + (float) $r['net'];
    }
    $accounts = [];
    $result = 0.0;
    foreach ($by_account as $cta => $net) {
        $net = round($net, 2);
        if ($net != 0) {
            $accounts[$cta] = $net;
            $result = round($result + $net, 2);
        }
    }
    ksort($accounts);
    $done = expense_one($bd, 'SELECT T104NumeroDoc FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND COALESCE(T104Aplicacion, \'\') NOT IN (\'RECAUDO\', \'BONO\') AND COALESCE(T104Anulado, \'N\') <> \'S\' LIMIT 1', [$company_id, $year, CLOSE_DOCTYPE]);
    return ['accounts' => $accounts, 'result' => -$result, 'done' => $done];
}

// Close the year: one document that cancels every result account and takes the profit to 3605 or the loss to 3610.
function close_year(PDO $bd, string $typed_by, string $year, string $tax_id, string $center): array
{
    $company_id = company_code($bd);
    if (!preg_match('/^20\d\d$/D', $year)) {
        return ['error' => 'Año no válido.'];
    }
    $date = DateTimeImmutable::createFromFormat('!d/m/Y', '31/12/' . $year);
    if ($date > new DateTimeImmutable('today')) {
        return ['error' => 'El cierre se hace desde el 31 de diciembre del año.'];
    }
    return in_transaction($bd, function () use ($bd, $company_id, $year, $tax_id, $center, $date, $typed_by) {
        $locked = period_locked($bd, $company_id, $date);
        if ($locked !== null) {
            throw new DocError($locked);
        }
        if (expense_one($bd, 'SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company_id, $tax_id]) === null) {
            throw new DocError('El tercero del cierre (el NIT de la empresa) no existe: créelo en Terceros.');
        }
        if (expense_one($bd, 'SELECT 1 FROM T24CENTROCOSTO WHERE T24CodEmpresa = ? AND T24CodCentro = ?', [$company_id, $center]) === null) {
            throw new DocError('Centro de costo no válido.');
        }
        $preview = close_preview($bd, $year);
        if ($preview['done'] !== null) {
            throw new DocError('El año ya tiene el documento de cierre ' . CLOSE_DOCTYPE . '-' . $preview['done'] . '. Bórrelo para volver a cerrar.');
        }
        if (!$preview['accounts']) {
            throw new DocError('No hay movimiento en cuentas de resultados para cerrar en ' . $year . '.');
        }
        $balance = expense_one($bd, "SELECT ROUND(COALESCE(SUM(" . num_sql('m.T106ValorDebito') . " - " . num_sql('m.T106ValorCredito') . "), 0), 2)
            FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno
                AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
            WHERE m.T106CodEmpresa = ? AND m.T106Agno = ? AND COALESCE(h.T104Anulado, 'N') <> 'S'
                AND " . date_sql('h.T104Fecha') . " <= ?", [$company_id, $year, $date->format('Y-m-d')]);
        if ((float) $balance != 0.0) {
            throw new DocError('El balance de prueba del ejercicio no cuadra. Diferencia: ' . num_format((float) $balance, 2) . '.');
        }
        $pick = static fn(string $prefix): ?string => expense_one($bd, "SELECT T100CodCta FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100Movimiento = 'S' AND T100CodCta LIKE ? ORDER BY T100CodCta LIMIT 1", [$company_id, $year, $prefix . '%']);
        // The standard chart lists 360505 and 361005 as headings: with no auxiliary under 3605 or 3610, they receive the entry
        $result_account = static function (string $prefix, string $default) use ($bd, $company_id, $year, $pick): ?string {
            $account = $pick($prefix);
            if ($account === null) {
                if (!account_ensure($bd, $company_id, $year, $default)) {
                    return null;
                }
                $account = $default;
            }
            // The years already open need the account too, to move the result to prior years
            $source = $bd->prepare('SELECT * FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ?');
            $source->execute([$company_id, $year, $account]);
            $row = $source->fetch();
            $row['T100Presupuesto'] = '0';
            $later = $bd->prepare('SELECT DISTINCT T100Agno FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno > ?');
            $later->execute([$company_id, $year]);
            $copy = $bd->prepare('INSERT IGNORE INTO T100CUENTA (`' . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')');
            foreach ($later->fetchAll(PDO::FETCH_COLUMN) as $open_year) {
                $row['T100Agno'] = $open_year;
                $copy->execute(array_values($row));
            }
            $bd->prepare("UPDATE T100CUENTA SET T100Movimiento = 'S' WHERE T100CodEmpresa = ? AND T100Agno >= ? AND T100CodCta = ?")->execute([$company_id, $year, $account]);
            return $account;
        };
        $profit_account = $result_account('3605', '360505');
        $loss_account = $result_account('3610', '361005');
        if ($profit_account === null || $loss_account === null) {
            throw new DocError('Faltan las cuentas auxiliares de utilidad (3605) y de pérdida (3610) en el plan de cuentas.');
        }
        $lines = [];
        foreach ($preview['accounts'] as $cta => $net) {
            $lines[] = ['cta' => $cta, 'debit' => num_legacy(max(0.0, -$net), 2), 'credit' => num_legacy(max(0.0, $net), 2), 'nit' => $tax_id, 'center' => $center];
        }
        $result = $preview['result'];
        $lines[] = $result >= 0
            ? ['cta' => $profit_account, 'debit' => '0', 'credit' => num_legacy($result, 2), 'nit' => $tax_id, 'center' => $center]
            : ['cta' => $loss_account, 'debit' => num_legacy(-$result, 2), 'credit' => '0', 'nit' => $tax_id, 'center' => $center];
        $number = (string) (1 + (int) expense_one($bd, 'SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?', [$company_id, $year, CLOSE_DOCTYPE]));
        $total = array_sum(array_map(static fn($l) => (float) $l['debit'], $lines));
        post_document($bd, $company_id, $year, CLOSE_DOCTYPE, $number, $date->format('d/m/Y'), 'CONTABILID', 'Cierre del ejercicio ' . $year, num_legacy($total, 2), $lines);
        audit($bd, $typed_by, 'CIERRE EJERCICIO ' . $year);
        return ['ok' => 'Cierre de ' . $year . ' guardado en el documento ' . CLOSE_DOCTYPE . '-' . $number . ($result >= 0 ? ': utilidad ' : ': pérdida ') . number_format(abs($result), 2, ',', '.') . '.'];
    }, 'No se pudo guardar el cierre.');
}

// Delete the close document of a year, to correct the books and close again
function close_undo(PDO $bd, string $typed_by, string $year): array
{
    $company_id = company_code($bd);
    return in_transaction($bd, function () use ($bd, $company_id, $year, $typed_by) {
        periods_lock($bd, $company_id);
        $number = expense_one($bd, 'SELECT T104NumeroDoc FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND COALESCE(T104Aplicacion, \'\') NOT IN (\'RECAUDO\', \'BONO\') AND COALESCE(T104Anulado, \'N\') <> \'S\' LIMIT 1 FOR UPDATE', [$company_id, $year, CLOSE_DOCTYPE]);
        if ($number === null) {
            throw new DocError('El año no tiene documento de cierre.');
        }
        $locked = period_locked($bd, $company_id, DateTimeImmutable::createFromFormat('!d/m/Y', '31/12/' . $year));
        if ($locked !== null) {
            throw new DocError($locked);
        }
        expense_unpost($bd, $company_id, $year, CLOSE_DOCTYPE, (string) $number);
        audit($bd, $typed_by, 'BORRADO CIERRE EJERCICIO ' . $year, '3');
        return ['ok' => 'Se borró el documento de cierre de ' . $year . '. Puede volver a cerrar.'];
    }, 'No se pudo borrar el cierre.');
}

// ---------------------------------------------------------------- treasury

// Move money between two bank or cash accounts (deposit, withdrawal, petty cash refill): debit the destination, credit the origin.
// A thin form over the manual voucher, so it has the same checks and the same document.
function treasury_transfer(PDO $bd, string $typed_by, array $input): array
{
    $from = field($input['origen'] ?? '');
    $to = field($input['destino'] ?? '');
    $value = money_pos(field($input['valor'] ?? ''));
    $date = DateTimeImmutable::createFromFormat('!d/m/Y', field($input['fecha'] ?? ''));
    if ($date === false || $date->format('d/m/Y') !== field($input['fecha'])) {
        return ['error' => 'Fecha no válida: use dd/mm/aaaa.'];
    }
    if (!str_starts_with($from, '11') || !str_starts_with($to, '11') || $from === $to) {
        return ['error' => 'Elija dos cuentas distintas de banco o caja (empiezan por 11).'];
    }
    if ($value === null) {
        return ['error' => 'Indique un valor mayor que cero.'];
    }
    $tax_id = field($input['tercero'] ?? '');
    $center = field($input['centro'] ?? '');
    $center = $center === '' ? '00' : $center;
    $description = field($input['concepto'] ?? '');
    $line = static fn(string $account, string $side) => ['cuenta' => $account, 'tercero' => $tax_id, 'centro' => $center, 'detalle' => '', $side => (string) $value];
    $r = accounting_savemanual($bd, $typed_by, ['tipo' => field($input['tipo'] ?? ''), 'fecha' => $date->format('Y-m-d'),
        'descripcion' => $description === '' ? 'Traslado entre cuentas de tesorería' : $description, 'lineas' => [$line($to, 'debito'), $line($from, 'credito')]], field($input['solicitud'] ?? ''));
    return isset($r['claves']) ? ['ok' => 'Traslado guardado en el documento ' . $r['claves']['k2'] . '-' . $r['claves']['k3'] . '.'] : $r;
}
