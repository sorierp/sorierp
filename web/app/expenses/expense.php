<?php
// SORI writes: daily expenses. A cause (T125, T126) records what is owed to a third party and posts document 21;
// a payment (T129, T130, T131) pays a cause or a direct expense and posts document 22.
// The accounts of each concept are the setup rows of T128 (group 1): moment 1 is the cause, moment 2 is the payment.
// A cause can add deductible VAT and withholdings (T124, percentages of the value). Their accounts are T128 rows of group 2: concept 0 is the VAT account, RIVA the withheld VAT account, other concepts are the T124 codes. An assumed withholding is booked as a debt to the tax office and an extra expense; the supplier is paid in full.
// FILE: app/expenses/expense.php
declare(strict_types=1);

const EXPENSE_CAUSE_DOC = '21';
const EXPENSE_PAY_DOC = '22';
const EXPENSE_PREFIX = '1';
const EXPENSE_GROUP = '1';
const EXPENSE_TAX_GROUP = '2';

function expense_one(PDO $bd, string $sql, array $args = []): mixed
{
    $st = $bd->prepare($sql);
    $st->execute($args);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

// A date typed as dd/mm/yyyy, or null
function expense_date(string $text): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $text);
    return $d !== false && $d->format('d/m/Y') === $text ? $d : null;
}

// Expense concepts of a year with their cause mark and whether their accounts are set
function expense_concepts(PDO $bd, string $year): array
{
    $st = $bd->prepare('SELECT T123Codigo AS codigo, TRIM(T123Nombre) AS nombre, T123Causacion AS causa FROM T123CONCEPTO
        WHERE T123CodEmpresa = ? AND T123Agno = ? ORDER BY CAST(T123Codigo AS UNSIGNED)');
    $st->execute([company_code($bd), $year]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['cuentas'] = expense_accounts($bd, $year, $r['codigo']);
    }
    return $rows;
}

// Accounts of a concept: ['expense' => ..., 'payable' => ... (cause only), 'bank' => ...], or null if the setup is missing or unusual
function expense_accounts(PDO $bd, string $year, string $concept): ?array
{
    $st = $bd->prepare('SELECT T128CodTipo AS tipo, T128CodCta AS cta, T128ValorDebito AS d, T128ValorCredito AS c FROM T128PARAMETRIZACION
        WHERE T128CodEmpresa = ? AND T128Agno = ? AND T128CodGrupo = ? AND T128CodConcepto = ? ORDER BY CAST(T128CodTipo AS UNSIGNED), CAST(T128Consecutivo AS UNSIGNED)');
    $st->execute([company_code($bd), $year, EXPENSE_GROUP, $concept]);
    $by = ['1' => ['d' => null, 'c' => null], '2' => ['d' => null, 'c' => null]];
    foreach ($st->fetchAll() as $r) {
        $type = trim((string) $r['tipo']);
        if (!isset($by[$type])) {
            return null;
        }
        $side = trim((string) $r['d']) === 'VALOR_TOTAL' ? 'd' : (trim((string) $r['c']) === 'VALOR_TOTAL' ? 'c' : null);
        if ($side === null || $by[$type][$side] !== null) {
            return null;
        }
        $by[$type][$side] = trim((string) $r['cta']);
    }
    if ($by['2']['d'] === null || $by['2']['c'] === null) {
        return null;
    }
    $has_cause = $by['1']['d'] !== null || $by['1']['c'] !== null;
    if ($has_cause && ($by['1']['d'] === null || $by['1']['c'] === null || $by['1']['c'] !== $by['2']['d'])) {
        return null;
    }
    return ['expense' => $has_cause ? $by['1']['d'] : $by['2']['d'], 'payable' => $has_cause ? $by['1']['c'] : null, 'bank' => $by['2']['c'], 'cause' => $has_cause];
}

function expense_account_ok(PDO $bd, string $year, string $account): bool
{
    return $account !== '' && expense_one($bd, "SELECT 1 FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ? AND T100Movimiento = 'S'",
        [company_code($bd), $year, $account]) !== null;
}

// Create or change a concept and its accounts. With a cause: expense, payable and bank. Without: expense and bank.
function expense_saveconcept(PDO $bd, string $user, string $year, array $e): array
{
    $company = company_code($bd);
    if (!preg_match('/^20\d\d$/D', $year)) {
        return ['error' => 'Año no válido.'];
    }
    $code = field($e['codigo'] ?? '');
    $name = field($e['nombre'] ?? '');
    $cause = ($e['causa'] ?? 'S') === 'S';
    $expense = field($e['gasto'] ?? '');
    $payable = $cause ? field($e['por_pagar'] ?? '') : '';
    $bank = field($e['banco'] ?? '');
    if ($name === '' || text_len($name) > 50) {
        return ['error' => 'Indique el nombre del concepto (hasta 50 caracteres).'];
    }
    foreach ([$expense, $bank] + ($cause ? [2 => $payable] : []) as $account) {
        if (!expense_account_ok($bd, $year, $account)) {
            return ['error' => 'La cuenta «' . $account . '» no existe en ' . $year . ' o no recibe movimiento.'];
        }
    }
    if ($code !== '' && !preg_match('/^[0-9]{1,5}$/D', $code)) {
        return ['error' => 'El código debe ser un número.'];
    }
    $bd->beginTransaction();
    try {
        periods_lock($bd, $company);
        if ($code === '') {
            $code = (string) (((int) expense_one($bd, 'SELECT COALESCE(MAX(CAST(T123Codigo AS UNSIGNED)), 0) FROM T123CONCEPTO WHERE T123CodEmpresa = ? AND T123Agno = ?', [$company, $year])) + 1);
            if (strlen($code) > 5) {
                $bd->rollBack();
                return ['error' => 'El consecutivo alcanzó 99999. Indique un código disponible de hasta cinco dígitos.'];
            }
        }
        $exists = expense_one($bd, 'SELECT 1 FROM T123CONCEPTO WHERE T123CodEmpresa = ? AND T123Agno = ? AND T123Codigo = ?', [$company, $year, $code]) !== null;
        if ($exists) {
            $current = expense_accounts($bd, $year, $code);
            if ($current !== null && $current['cause'] && (!$cause || $current['payable'] !== $payable)
                && expense_one($bd, 'SELECT 1 FROM T126CAUSACIONCONCEPTO WHERE T126CodEmpresa = ? AND T126Agno = ? AND T126CodCpto = ? LIMIT 1',
                    [$company, $year, $code]) !== null) {
                $bd->rollBack();
                return ['error' => 'El concepto ya tiene causaciones. Cree otro concepto para cambiar la cuenta por pagar o el tipo de pago.'];
            }
            $bd->prepare('UPDATE T123CONCEPTO SET T123Nombre = ?, T123Causacion = ? WHERE T123CodEmpresa = ? AND T123Agno = ? AND T123Codigo = ?')
                ->execute([$name, $cause ? 'S' : 'N', $company, $year, $code]);
        } else {
            $bd->prepare("INSERT INTO T123CONCEPTO (T123CodEmpresa, T123Agno, T123Codigo, T123Nombre, T123Causacion, T123Recaudo) VALUES (?, ?, ?, ?, ?, 'N')")
                ->execute([$company, $year, $code, $name, $cause ? 'S' : 'N']);
        }
        $bd->prepare('DELETE FROM T128PARAMETRIZACION WHERE T128CodEmpresa = ? AND T128Agno = ? AND T128CodGrupo = ? AND T128CodConcepto = ?')
            ->execute([$company, $year, EXPENSE_GROUP, $code]);
        $ins = $bd->prepare("INSERT INTO T128PARAMETRIZACION (T128CodEmpresa, T128Agno, T128CodGrupo, T128CodTipo, T128CodConcepto, T128SubCodConcepto, T128Consecutivo,
            T128CodCta, T128CodCentro, T128Nit, T128Detalle, T128ValorDebito, T128ValorCredito, T128NomCta, T128NomCentro, T128NomNit, T128CruceDescuento, T128CruceIVA)
            VALUES (?, ?, ?, ?, ?, ' ', ?, ?, '00', ' ', ' ', ?, ?, ' ', ' ', ' ', 'N', 'N')");
        $rows = $cause
            ? [['1', '1', $expense, 'VALOR_TOTAL', ' '], ['1', '2', $payable, ' ', 'VALOR_TOTAL'], ['2', '1', $payable, 'VALOR_TOTAL', ' '], ['2', '2', $bank, ' ', 'VALOR_TOTAL']]
            : [['2', '1', $expense, 'VALOR_TOTAL', ' '], ['2', '2', $bank, ' ', 'VALOR_TOTAL']];
        foreach ($rows as [$type, $order, $account, $debit, $credit]) {
            $ins->execute([$company, $year, EXPENSE_GROUP, $type, $code, $order, $account, $debit, $credit]);
        }
        audit($bd, $user, 'CONCEPTO GASTO ' . $year . '-' . $code);
        $bd->commit();
    } catch (Throwable $ex) {
        $bd->rollBack();
        error_log('ERROR: [1/2] expense concept not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el concepto.'];
    }
    return ['ok' => 'El concepto ' . $code . ' quedó guardado.'];
}

// Deductible VAT account and the withholdings that can be applied: only T124 formulas VALOR_NETO*factor with an account set
function expense_taxes(PDO $bd, string $year): array
{
    $company = company_code($bd);
    $st = $bd->prepare('SELECT T128CodConcepto AS codigo, T128CodCta AS cta FROM T128PARAMETRIZACION WHERE T128CodEmpresa = ? AND T128Agno = ? AND T128CodGrupo = ? AND T128Consecutivo = ?');
    $st->execute([$company, $year, EXPENSE_TAX_GROUP, '1']);
    $accounts = [];
    foreach ($st->fetchAll() as $r) {
        $accounts[trim((string) $r['codigo'])] = trim((string) $r['cta']);
    }
    $st = $bd->prepare("SELECT T124Codigo AS codigo, TRIM(T124Nombre) AS nombre, TRIM(T124Valor) AS formula, T124DescAsumido AS asumido FROM T124DESCUENTO WHERE T124CodEmpresa = ? AND T124Agno = ? ORDER BY CAST(T124Codigo AS UNSIGNED)");
    $st->execute([$company, $year]);
    $withholdings = [];
    foreach ($st->fetchAll() as $r) {
        if (preg_match('/^VALOR_NETO\*(0(\.\d{1,4})?)$/D', $r['formula'], $m) && (float) $m[1] > 0) {
            $withholdings[] = ['codigo' => trim((string) $r['codigo']), 'nombre' => $r['nombre'], 'factor' => (float) $m[1], 'asumido' => $r['asumido'] === 'S', 'cuenta' => $accounts[trim((string) $r['codigo'])] ?? ''];
        }
    }
    return ['iva' => $accounts['0'] ?? '', 'reteiva' => $accounts['RIVA'] ?? '', 'retenciones' => $withholdings];
}

// Set the account of deductible VAT (code 0), of withheld VAT (RIVA) or of a withholding (a T124 code)
function expense_savetax(PDO $bd, string $user, string $year, array $e): array
{
    $company = company_code($bd);
    $code = field($e['codigo'] ?? '');
    $account = field($e['cuenta'] ?? '');
    if (!preg_match('/^20\d\d$/D', $year) || ($code !== 'RIVA' && !preg_match('/^[0-9]{1,5}$/D', $code))) {
        return ['error' => 'Impuesto no válido.'];
    }
    if ($code !== '0' && $code !== 'RIVA' && expense_one($bd, 'SELECT 1 FROM T124DESCUENTO WHERE T124CodEmpresa = ? AND T124Agno = ? AND T124Codigo = ?', [$company, $year, $code]) === null) {
        return ['error' => 'La retención no existe en ' . $year . '.'];
    }
    if (!expense_account_ok($bd, $year, $account)) {
        return ['error' => 'La cuenta «' . $account . '» no existe en ' . $year . ' o no recibe movimiento.'];
    }
    return in_transaction($bd, function () use ($bd, $company, $year, $code, $account, $user) {
        $key = [$company, $year, EXPENSE_TAX_GROUP, $code];
        $bd->prepare('DELETE FROM T128PARAMETRIZACION WHERE T128CodEmpresa = ? AND T128Agno = ? AND T128CodGrupo = ? AND T128CodConcepto = ?')->execute($key);
        $debit = $code === '0' ? 'VALOR_TOTAL' : ' ';
        $credit = $code === '0' ? ' ' : 'VALOR_TOTAL';
        $bd->prepare("INSERT INTO T128PARAMETRIZACION (T128CodEmpresa, T128Agno, T128CodGrupo, T128CodTipo, T128CodConcepto, T128SubCodConcepto, T128Consecutivo,
            T128CodCta, T128CodCentro, T128Nit, T128Detalle, T128ValorDebito, T128ValorCredito, T128NomCta, T128NomCentro, T128NomNit, T128CruceDescuento, T128CruceIVA)
            VALUES (?, ?, ?, '1', ?, ' ', '1', ?, '00', ' ', ' ', ?, ?, ' ', ' ', ' ', 'N', 'N')")->execute([$company, $year, EXPENSE_TAX_GROUP, $code, $account, $debit, $credit]);
        audit($bd, $user, 'CUENTA IMPUESTO GASTO ' . $year . '-' . $code);
        return ['ok' => 'La cuenta quedó guardada.'];
    }, 'No se pudo guardar la cuenta.');
}

// Next number of a document: after the last cause or payment of the prefix and after the last accounting document of the type
function expense_next(PDO $bd, string $company, string $year, string $table, string $col, string $doc_type): int
{
    $n = (int) expense_one($bd, "SELECT COALESCE(MAX(CAST({$col}Numero AS UNSIGNED)), 0) FROM $table WHERE {$col}CodEmpresa = ? AND {$col}Agno = ?", [$company, $year]);
    $d = (int) expense_one($bd, 'SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?', [$company, $year, $doc_type]);
    return max($n, $d) + 1;
}

// Accounting document. Lines: [account, debit, credit, third party, center]. Debits and credits must be equal.
function expense_post(PDO $bd, string $company, string $year, string $type, string $number, string $date, string $detail, array $lines): void
{
    $debit = 0.0;
    $credit = 0.0;
    foreach ($lines as $l) {
        $debit += $l[1];
        $credit += $l[2];
    }
    if ($lines === [] || abs($debit - $credit) > 0.001) {
        throw new DocError('El documento contable no cuadra.');
    }
    if (expense_one($bd, 'SELECT 1 FROM T26TIPODOCUMENTOCIA WHERE T26CodEmpresa = ? AND T26Codigo = ?', [$company, $type]) === null) {
        throw new DocError('Falta crear el tipo de documento contable ' . $type . '.');
    }
    $rows = [];
    foreach ($lines as [$account, $d, $c, $tax_id, $center]) {
        $rows[] = ['cta' => $account, 'debit' => num_legacy($d, 2), 'credit' => num_legacy($c, 2), 'nit' => $tax_id === '' ? ' ' : $tax_id, 'center' => $center,
            'detail' => $detail === '' ? ' ' : text_cut($detail, 100)];
    }
    post_document($bd, $company, $year, $type, $number, $date, 'CONTABILID', $detail === '' ? ' ' : text_cut($detail, 100), num_legacy($debit, 2), $rows);
}

function expense_unpost(PDO $bd, string $company, string $year, string $type, string $number): void
{
    money_reconciled_stop($bd, $company, $year, $type, $number);
    $key = [$company, $year, $type, $number];
    $bd->prepare('DELETE FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ?')->execute($key);
    $bd->prepare('DELETE FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?')->execute($key);
}

// Common checks of a date and a third party. Returns [date object, error]
function expense_checkbase(PDO $bd, string $company, array $e, bool $needs_third): array
{
    $d = expense_date(field($e['fecha'] ?? ''));
    if ($d === null) {
        return [null, 'Fecha no válida: use dd/mm/aaaa.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return [null, 'La fecha no puede ser futura.'];
    }
    $tax_id = field($e['tercero'] ?? '');
    if ($needs_third && ($tax_id === '' || expense_one($bd, 'SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company, $tax_id]) === null)) {
        return [null, 'Tercero no encontrado.'];
    }
    if ($needs_third && text_len($tax_id) > 15) {
        return [null, 'El documento del tercero supera los 15 caracteres admitidos en Gastos.'];
    }
    $detail = field($e['observacion'] ?? '');
    if (text_len($detail) > 255) {
        return [null, 'La observación supera los 255 caracteres.'];
    }
    return [$d, null];
}

function expense_value(array $e): ?float
{
    $raw = field($e['valor'] ?? '');
    $v = preg_match('/^\d{1,12}(\.\d+)?$/D', $raw) && !thousands_point($raw) ? round((float) $raw, 2) : 0.0;
    return $v < 0.01 ? null : $v;
}

function expense_center(PDO $bd, string $company, array $e): ?string
{
    $center = field($e['centro'] ?? '');
    $center = $center === '' ? '00' : $center;
    return expense_one($bd, 'SELECT 1 FROM T24CENTROCOSTO WHERE T24CodEmpresa = ? AND T24CodCentro = ?', [$company, $center]) !== null ? $center : null;
}

// Record a cause: what is owed to a third party for an expense concept
function expense_cause(PDO $bd, string $user, array $e): array
{
    $company = company_code($bd);
    [$d, $error] = expense_checkbase($bd, $company, $e, true);
    if ($error !== null) {
        return ['error' => $error];
    }
    $year = $d->format('Y');
    $concept = field($e['concepto'] ?? '');
    $value = expense_value($e);
    $center = expense_center($bd, $company, $e);
    if ($value === null || $value <= 0) {
        return ['error' => 'Indique un valor mayor que cero.'];
    }
    if ($center === null) {
        return ['error' => 'Centro de costo no válido.'];
    }
    $lock = number_lock($bd, 'gto', $company, EXPENSE_PREFIX);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $locked = period_locked($bd, $company, $d);
        if ($locked !== null) {
            throw new DocError($locked);
        }
        $c = expense_one($bd, "SELECT T123Causacion FROM T123CONCEPTO WHERE T123CodEmpresa = ? AND T123Agno = ? AND T123Codigo = ?", [$company, $year, $concept]);
        $accounts = $c === 'S' ? expense_accounts($bd, $year, $concept) : null;
        if ($accounts === null || !$accounts['cause']) {
            throw new DocError('El concepto no existe en ' . $year . ', no se causa o no tiene las cuentas configuradas.');
        }
        $taxes = expense_taxes($bd, $year);
        $iva_pct = field($e['iva'] ?? '') ?: '0';
        if (!preg_match('/^(0|[1-9][0-9]?|100)$/D', $iva_pct)) {
            throw new DocError('El IVA debe ser un porcentaje entero entre 0 y 100.');
        }
        $iva = round($value * (int) $iva_pct / 100, 2);
        if (round($value + $iva, 2) > MONEY_MAX) {
            throw new DocError('El total del documento supera ' . MONEY_LIMIT . '.');
        }
        if ($iva > 0 && $taxes['iva'] === '') {
            throw new DocError('Falta la cuenta del IVA descontable. Configúrela en Conceptos.');
        }
        $withheld = [];
        foreach (array_unique(array_map('strval', (array) ($e['ret'] ?? []))) as $code) {
            $w = current(array_filter($taxes['retenciones'], static fn($x) => $x['codigo'] === $code));
            if ($w === false || $w['cuenta'] === '') {
                throw new DocError('La retención ' . $code . ' no existe o no tiene cuenta configurada.');
            }
            $withheld[] = $w + ['valor' => round($value * $w['factor'], 2)];
        }
        $discount = array_sum(array_column(array_filter($withheld, static fn($w) => !$w['asumido']), 'valor'));
        $reteiva = 0.0;
        if (($e['reteiva'] ?? '') === '1') {
            if ($iva <= 0 || $taxes['reteiva'] === '') {
                throw new DocError('El reteIVA necesita IVA y la cuenta del reteIVA configurada en Conceptos.');
            }
            $reteiva = round($iva * 0.15, 2);
        }
        $net = $value + $iva - $discount - $reteiva;
        if ($net <= 0) {
            throw new DocError('El neto a pagar debe ser mayor que cero.');
        }
        charge_request_once($bd, field($e['solicitud'] ?? ''));
        $number = (string) expense_next($bd, $company, $year, 'T125CAUSACION', 'T125', EXPENSE_CAUSE_DOC);
        $tax_id = field($e['tercero']);
        $detail = field($e['observacion'] ?? '');
        $bd->prepare("INSERT INTO T125CAUSACION (T125CodEmpresa, T125Agno, T125Numero, T125Nit, T125Observacion, T125Fecha, T125Valor, T125Prefijo, T125PorcIva, T125IVA,
            T125ValorNeto, T125IvaDescontable, T125ReteIVARegSimpl, T125TipoCausacion) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '1')")
            ->execute([$company, $year, $number, $tax_id, $detail === '' ? ' ' : $detail, $d->format('d/m/Y'), num_legacy($value, 2), EXPENSE_PREFIX, $iva_pct, num_legacy($iva, 2),
                num_legacy($net, 2), $iva > 0 ? 'S' : 'N', $reteiva > 0 ? 'S' : 'N']);
        $bd->prepare("INSERT INTO T126CAUSACIONCONCEPTO (T126CodEmpresa, T126Agno, T126Numero, T126CodCpto, T126Valor, T126Prefijo, T126ValorDescuento, T126TipoCausacion, T126CodCentro)
            VALUES (?, ?, ?, ?, ?, ?, ?, '1', ?)")->execute([$company, $year, $number, $concept, num_legacy($value, 2), EXPENSE_PREFIX, num_legacy($discount + $reteiva, 2), $center]);
        $lines = [[$accounts['expense'], $value, 0.0, $tax_id, $center]];
        if ($iva > 0) {
            $lines[] = [$taxes['iva'], $iva, 0.0, $tax_id, $center];
        }
        foreach ($withheld as $w) {
            $bd->prepare("INSERT INTO T127CAUSACIONDESCUENTO (T127CodEmpresa, T127Agno, T127Numero, T127CodDescuento, T127Valor, T127Prefijo, T127TipoCausacion, T127ValorAsumido)
                VALUES (?, ?, ?, ?, ?, ?, '1', ?)")->execute([$company, $year, $number, $w['codigo'], num_legacy($w['valor'], 2), EXPENSE_PREFIX, $w['asumido'] ? num_legacy($w['valor'], 2) : '0']);
            if ($w['asumido']) {
                $lines[] = [$accounts['expense'], $w['valor'], 0.0, $tax_id, $center];
            }
            $lines[] = [$w['cuenta'], 0.0, $w['valor'], $tax_id, $center];
        }
        if ($reteiva > 0) {
            $lines[] = [$taxes['reteiva'], 0.0, $reteiva, $tax_id, $center];
        }
        $lines[] = [$accounts['payable'], 0.0, $net, $tax_id, $center];
        expense_post($bd, $company, $year, EXPENSE_CAUSE_DOC, $number, $d->format('d/m/Y'), $detail, $lines);
        audit($bd, $user, 'CAUSACION ' . $year . '-' . $number);
        $bd->commit();
    } catch (DocError $ex) {
        $bd->inTransaction() && $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        $bd->inTransaction() && $bd->rollBack();
        error_log('ERROR: [1/2] expense cause not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la causación.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['ok' => 'La causación ' . $year . '-' . $number . ' quedó guardada.', 'year' => $year, 'number' => $number];
}

// A cause with its lines and payment state
function expense_read(PDO $bd, string $year, string $number, bool $lock = false): ?array
{
    $company = company_code($bd);
    $suffix = $lock ? ' FOR UPDATE' : '';
    $st = $bd->prepare('SELECT c.*, ' . contact_name('t') . ' AS tercero_nombre FROM T125CAUSACION c
        LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = c.T125CodEmpresa AND t.T12Nit = c.T125Nit
        WHERE c.T125CodEmpresa = ? AND c.T125Agno = ? AND c.T125Numero = ?' . $suffix);
    $st->execute([$company, $year, $number]);
    $causes = $st->fetchAll();
    if (!$causes) {
        return null;
    }
    if (count($causes) !== 1) {
        throw new DocError('Hay más de una causación con ese año y número. Se requiere una referencia única.');
    }
    $r = $causes[0];
    $key = [$company, $year, $number, $r['T125Prefijo'], $r['T125TipoCausacion']];
    $st = $bd->prepare('SELECT l.*, (SELECT TRIM(T123Nombre) FROM T123CONCEPTO k WHERE k.T123CodEmpresa = l.T126CodEmpresa AND k.T123Agno = l.T126Agno AND k.T123Codigo = l.T126CodCpto) AS nombre
        FROM T126CAUSACIONCONCEPTO l WHERE l.T126CodEmpresa = ? AND l.T126Agno = ? AND l.T126Numero = ? AND l.T126Prefijo = ? AND l.T126TipoCausacion = ?');
    $st->execute($key);
    $r['lineas'] = $st->fetchAll();
    $st = $bd->prepare('SELECT d.T127Valor AS valor, d.T127ValorAsumido AS asumido, (SELECT TRIM(T124Nombre) FROM T124DESCUENTO k WHERE k.T124CodEmpresa = d.T127CodEmpresa AND k.T124Agno = d.T127Agno AND k.T124Codigo = d.T127CodDescuento) AS nombre
        FROM T127CAUSACIONDESCUENTO d WHERE d.T127CodEmpresa = ? AND d.T127Agno = ? AND d.T127Numero = ? AND d.T127Prefijo = ? AND d.T127TipoCausacion = ?');
    $st->execute($key);
    $r['retenciones'] = $st->fetchAll();
    $r['pago'] = expense_one($bd, "SELECT CONCAT_WS('-', p.T130Agno, NULLIF(TRIM(p.T130Prefijo), ''), p.T130Numero) FROM T130PAGOCAUSACION p JOIN T129PAGO g ON g.T129CodEmpresa = p.T130CodEmpresa AND g.T129Agno = p.T130Agno AND g.T129Numero = p.T130Numero AND g.T129TipoDoc = p.T130Prefijo
        WHERE p.T130CodEmpresa = ? AND p.T130AgnoCausacion = ? AND p.T130NumCausacion = ? AND p.T130PrefijoCausa = ? AND COALESCE(g.T129Anulado, 'N') <> 'S' LIMIT 1", [$company, $year, $number, $r['T125Prefijo']]);
    return $r;
}

// Pay a cause in full (k year and number) or an expense without cause (concept and third party)
function expense_pay(PDO $bd, string $user, array $e): array
{
    $company = company_code($bd);
    $audit_user = $user;
    $user = substr($user, 0, 20);
    $cause_year = field($e['anio'] ?? '');
    $cause_number = field($e['numero'] ?? '');
    $direct = $cause_number === '';
    [$d, $error] = expense_checkbase($bd, $company, $e, $direct);
    if ($error !== null) {
        return ['error' => $error];
    }
    $year = $d->format('Y');
    $bank = field($e['banco'] ?? '');
    $center = expense_center($bd, $company, $e);
    $check = field($e['cheque'] ?? '') ?: '0';
    if ($center === null) {
        return ['error' => 'Centro de costo no válido.'];
    }
    if (!preg_match('/^[0-9]{1,10}$/D', $check)) {
        return ['error' => 'El número de cheque debe tener hasta 10 dígitos.'];
    }
    $lock = number_lock($bd, 'pgo', $company, EXPENSE_PREFIX);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $locked = period_locked($bd, $company, $d);
        if ($locked !== null) {
            throw new DocError($locked);
        }
        if (!expense_account_ok($bd, $year, $bank) || !str_starts_with($bank, '11')) {
            throw new DocError('Elija una cuenta de banco o caja que reciba movimiento.');
        }
        $detail = field($e['observacion'] ?? '');
        $cause_prefix = ' ';
        if ($direct) {
            $concept = field($e['concepto'] ?? '');
            $value = expense_value($e);
            if ($value === null || $value <= 0) {
                throw new DocError('Indique un valor mayor que cero.');
            }
            if ($value > MONEY_MAX) {
                throw new DocError('El total del documento supera ' . MONEY_LIMIT . '.');
            }
            $accounts = expense_accounts($bd, $year, $concept);
            if ($accounts === null || expense_one($bd, 'SELECT 1 FROM T123CONCEPTO WHERE T123CodEmpresa = ? AND T123Agno = ? AND T123Codigo = ?', [$company, $year, $concept]) === null) {
                throw new DocError('El concepto no existe en ' . $year . ' o no tiene las cuentas configuradas.');
            }
            if ($accounts['cause']) {
                throw new DocError('Este concepto se causa primero: pague desde la causación.');
            }
            $tax_id = field($e['tercero']);
            $debit_account = $accounts['expense'];
        } else {
            $cause = expense_read($bd, $cause_year, $cause_number, true);
            if ($cause === null) {
                throw new DocError('La causación no existe.');
            }
            if ($cause['pago'] !== null) {
                throw new DocError('La causación ya está pagada.');
            }
            $cause_date = expense_date(trim((string) $cause['T125Fecha']));
            if ($cause_date === null) {
                throw new DocError('La causación tiene una fecha no válida.');
            }
            if ($d < $cause_date) {
                throw new DocError('La fecha del pago es anterior a la de la causación.');
            }
            if (!$cause['lineas']) {
                throw new DocError('La causación no tiene conceptos vinculados.');
            }
            $concept = trim((string) $cause['lineas'][0]['T126CodCpto']);
            $accounts = expense_accounts($bd, $cause_year, $concept);
            if ($accounts === null || !$accounts['cause']) {
                throw new DocError('El concepto de la causación ya no tiene las cuentas configuradas.');
            }
            $cause_prefix = $cause['T125Prefijo'];
            $value = round((float) $cause['T125ValorNeto'], 2);
            if ($value < 0.01) {
                throw new DocError('El neto de la causación debe ser mayor que cero para registrar el pago.');
            }
            if ($value > MONEY_MAX) {
                throw new DocError('El total del documento supera ' . MONEY_LIMIT . '.');
            }
            $tax_id = trim((string) $cause['T125Nit']);
            if ($tax_id === '') {
                throw new DocError('La causación no tiene un tercero identificado.');
            }
            $debit_account = $accounts['payable'];
            if (!expense_account_ok($bd, $year, $debit_account)) {
                throw new DocError('La cuenta por pagar «' . $debit_account . '» no existe en ' . $year . ' o no recibe movimiento.');
            }
            $cause_center = trim((string) $cause['lineas'][0]['T126CodCentro']);
            if ($cause_center !== '') {
                $center = expense_center($bd, $company, ['centro' => $cause_center]);
                if ($center === null) {
                    throw new DocError('El centro de costo de la causación no es válido.');
                }
            }
        }
        charge_request_once($bd, field($e['solicitud'] ?? ''));
        $number = (string) expense_next($bd, $company, $year, 'T129PAGO', 'T129', EXPENSE_PAY_DOC);
        $bd->prepare("INSERT INTO T129PAGO (T129CodEmpresa, T129Agno, T129Numero, T129Nit, T129Observacion, T129Fecha, T129Valor, T129ValorDescuento, T129ValorNeto,
            T129CuentaBanco, T129Prefijo, T129Digita, T129TipoDoc, T129Anulado, T129Impresa, T129Hora) VALUES (?, ?, ?, ?, ?, ?, ?, '0', ?, ?, ?, ?, ?, 'N', 'N', ?)")
            ->execute([$company, $year, $number, $tax_id, $detail === '' ? ' ' : $detail, $d->format('d/m/Y'), num_legacy($value, 2), num_legacy($value, 2), $bank,
                EXPENSE_PREFIX, $user, EXPENSE_PAY_DOC, date('H:i')]);
        $bd->prepare("INSERT INTO T131PAGOCONCEPTO (T131CodEmpresa, T131Agno, T131Numero, T131AgnoCausacion, T131NumCausacion, T131CodCpto, T131Valor, T131Prefijo,
            T131ValorDescuento, T131TipoDoc, T131CodCentro, T131Nit, T131Cheque, T131Plazo, T131Observacion, T131PrefijoCausa) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '0', ?, ?, ?, ?, '0', ' ', ?)")
            ->execute([$company, $year, $number, $direct ? $year : $cause_year, $direct ? '0' : $cause_number, $concept, num_legacy($value, 2), EXPENSE_PREFIX,
                EXPENSE_PAY_DOC, $center, $tax_id === '' ? ' ' : $tax_id, $check, $cause_prefix]);
        if (!$direct) {
            $bd->prepare("INSERT INTO T130PAGOCAUSACION (T130CodEmpresa, T130Agno, T130Numero, T130AgnoCausacion, T130NumCausacion, T130Prefijo, T130ValorDescuento, T130PrefijoCausa)
                VALUES (?, ?, ?, ?, ?, ?, ' ', ?)")->execute([$company, $year, $number, $cause_year, $cause_number, EXPENSE_PAY_DOC, $cause_prefix]);
        }
        expense_post($bd, $company, $year, EXPENSE_PAY_DOC, $number, $d->format('d/m/Y'), $detail,
            [[$debit_account, $value, 0.0, $tax_id, $center], [$bank, 0.0, $value, $tax_id, $center]]);
        audit($bd, $audit_user, 'PAGO GASTO ' . $year . '-' . $number);
        $bd->commit();
    } catch (DocError $ex) {
        $bd->inTransaction() && $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        $bd->inTransaction() && $bd->rollBack();
        error_log('ERROR: [1/2] expense payment not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el pago.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['ok' => 'El pago ' . $year . '-' . $number . ' quedó guardado.', 'year' => $year, 'number' => $number];
}

// Cancel a cause that has no payment: its rows and its accounting document are removed
function expense_cancel_cause(PDO $bd, string $user, string $year, string $number): array
{
    $company = company_code($bd);
    return in_transaction($bd, function () use ($bd, $company, $year, $number, $user) {
        periods_lock($bd, $company);
        $c = expense_read($bd, $year, $number, true);
        if ($c === null) {
            throw new DocError('La causación no existe.');
        }
        if ($c['pago'] !== null) {
            throw new DocError('La causación tiene un pago. Anule primero el pago ' . $c['pago'] . '.');
        }
        $d = expense_date(trim((string) $c['T125Fecha']));
        $locked = $d === null ? 'La causación tiene una fecha no válida.' : period_locked($bd, $company, $d);
        if ($locked !== null) {
            throw new DocError($locked);
        }
        $key = [$company, $year, $number, $c['T125Prefijo'], $c['T125TipoCausacion']];
        $bd->prepare('DELETE FROM T127CAUSACIONDESCUENTO WHERE T127CodEmpresa = ? AND T127Agno = ? AND T127Numero = ? AND T127Prefijo = ? AND T127TipoCausacion = ?')->execute($key);
        $bd->prepare('DELETE FROM T126CAUSACIONCONCEPTO WHERE T126CodEmpresa = ? AND T126Agno = ? AND T126Numero = ? AND T126Prefijo = ? AND T126TipoCausacion = ?')->execute($key);
        $bd->prepare('DELETE FROM T125CAUSACION WHERE T125CodEmpresa = ? AND T125Agno = ? AND T125Numero = ? AND T125Prefijo = ? AND T125TipoCausacion = ?')->execute($key);
        expense_unpost($bd, $company, $year, EXPENSE_CAUSE_DOC, $number);
        audit($bd, $user, 'ANULACION CAUSACION ' . $year . '-' . $number, '3');
        return ['ok' => 'La causación quedó anulada.'];
    }, 'No se pudo anular la causación.');
}

// Cancel a payment: it stays marked as cancelled, the cause is open again and its accounting document is removed
function expense_cancel_payment(PDO $bd, string $user, string $year, string $number): array
{
    $company = company_code($bd);
    return in_transaction($bd, function () use ($bd, $company, $year, $number, $user) {
        periods_lock($bd, $company);
        $st = $bd->prepare('SELECT T129Fecha, T129Anulado, T129TipoDoc FROM T129PAGO WHERE T129CodEmpresa = ? AND T129Agno = ? AND T129Numero = ? FOR UPDATE');
        $st->execute([$company, $year, $number]);
        $payments = $st->fetchAll();
        if (!$payments) {
            throw new DocError('El pago no existe.');
        }
        if (count($payments) !== 1) {
            throw new DocError('Hay más de un pago con ese año y número. La anulación requiere una referencia única.');
        }
        $p = $payments[0];
        if ($p['T129Anulado'] === 'S') {
            throw new DocError('El pago ya está anulado.');
        }
        $d = expense_date(trim((string) $p['T129Fecha']));
        $locked = $d === null ? 'El pago tiene una fecha no válida.' : period_locked($bd, $company, $d);
        if ($locked !== null) {
            throw new DocError($locked);
        }
        $type = trim((string) $p['T129TipoDoc']);
        if ($type === '') {
            throw new DocError('El pago no tiene un tipo de documento contable identificado.');
        }
        $key = [$company, $year, $number];
        $bd->prepare("UPDATE T129PAGO SET T129Anulado = 'S' WHERE T129CodEmpresa = ? AND T129Agno = ? AND T129Numero = ?")->execute($key);
        $bd->prepare('DELETE FROM T130PAGOCAUSACION WHERE T130CodEmpresa = ? AND T130Agno = ? AND T130Numero = ? AND T130Prefijo = ?')
            ->execute([...$key, $type]);
        expense_unpost($bd, $company, $year, $type, $number);
        audit($bd, $user, 'ANULACION PAGO GASTO ' . $year . '-' . $number, '3');
        return ['ok' => 'El pago quedó anulado.'];
    }, 'No se pudo anular el pago.');
}

// Causes of a year with their payment state, newest first, plus direct payments
function expense_list(PDO $bd, string $year, string $filter = ''): array
{
    $company = company_code($bd);
    $st = $bd->prepare('SELECT c.T125Numero AS numero, c.T125Fecha AS fecha, c.T125Nit AS nit, ' . contact_name('t') . ' AS tercero, c.T125Observacion AS observacion,
            ' . num_sql('c.T125ValorNeto') . " AS valor,
            (SELECT CONCAT_WS('-', p.T130Agno, NULLIF(TRIM(p.T130Prefijo), ''), p.T130Numero) FROM T130PAGOCAUSACION p JOIN T129PAGO g ON g.T129CodEmpresa = p.T130CodEmpresa AND g.T129Agno = p.T130Agno AND g.T129Numero = p.T130Numero AND g.T129TipoDoc = p.T130Prefijo
              WHERE p.T130CodEmpresa = c.T125CodEmpresa AND p.T130AgnoCausacion = c.T125Agno AND p.T130NumCausacion = c.T125Numero AND p.T130PrefijoCausa = c.T125Prefijo AND COALESCE(g.T129Anulado, 'N') <> 'S' LIMIT 1) AS pago
        FROM T125CAUSACION c LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = c.T125CodEmpresa AND t.T12Nit = c.T125Nit
        WHERE c.T125CodEmpresa = ? AND c.T125Agno = ?" . ($filter === 'pendientes' ? ' HAVING pago IS NULL' : '') . ' ORDER BY CAST(c.T125Numero AS UNSIGNED) DESC' . ($filter === 'pendientes' ? '' : ' LIMIT 300'));
    $st->execute([$company, $year]);
    return $st->fetchAll();
}

function expense_payments(PDO $bd, string $year): array
{
    $st = $bd->prepare('SELECT g.T129Numero AS numero,
            COUNT(*) OVER (PARTITION BY g.T129Numero) AS pagos_mismo_numero,
            TRIM(g.T129TipoDoc) AS tipo_documento,
            CONCAT_WS(\'-\', g.T129Agno, NULLIF(TRIM(g.T129TipoDoc), \'\'), g.T129Numero) AS referencia,
            g.T129Fecha AS fecha, ' . expense_payment_nit_sql() . ' AS nit, g.T129CuentaBanco AS banco, ' . num_sql('g.T129ValorNeto') . " AS valor, g.T129Anulado AS anulado,
            COALESCE(NULLIF(TRIM(g.T129Observacion), ''), '') AS observacion,
            COALESCE(
                (SELECT GROUP_CONCAT(CONCAT(p.T130AgnoCausacion, '-', p.T130NumCausacion)
                        ORDER BY p.T130AgnoCausacion, CAST(p.T130NumCausacion AS UNSIGNED), p.T130NumCausacion SEPARATOR ', ')
                     FROM T130PAGOCAUSACION p WHERE p.T130CodEmpresa = g.T129CodEmpresa AND p.T130Agno = g.T129Agno
                       AND p.T130Numero = g.T129Numero AND p.T130Prefijo = g.T129TipoDoc),
                (SELECT GROUP_CONCAT(DISTINCT CONCAT(l.T131AgnoCausacion, '-', l.T131NumCausacion)
                        ORDER BY l.T131AgnoCausacion, CAST(l.T131NumCausacion AS UNSIGNED), l.T131NumCausacion SEPARATOR ', ')
                 FROM T131PAGOCONCEPTO l
                 WHERE g.T129Anulado = 'S' AND l.T131CodEmpresa = g.T129CodEmpresa AND l.T131Agno = g.T129Agno
                   AND l.T131Numero = g.T129Numero AND l.T131TipoDoc = g.T129TipoDoc
                   AND TRIM(l.T131NumCausacion) NOT IN ('', '0'))
            ) AS causacion
        FROM T129PAGO g WHERE g.T129CodEmpresa = ? AND g.T129Agno = ? ORDER BY CAST(g.T129Numero AS UNSIGNED) DESC LIMIT 300");
    $st->execute([company_code($bd), $year]);
    return $st->fetchAll();
}

// Bank and cash accounts that receive movement
function expense_banks(PDO $bd, string $year): array
{
    $st = $bd->prepare("SELECT T100CodCta AS codigo, TRIM(T100Nombre) AS nombre FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100Movimiento = 'S' AND T100CodCta LIKE '11%' ORDER BY T100CodCta");
    $st->execute([company_code($bd), $year]);
    return $st->fetchAll();
}

// An entry already reconciled with the bank cannot be removed
function money_reconciled_stop(PDO $bd, string $company, string $year, string $type, string $number): void
{
    $key = [$company, $year, $type, $number];
    $st = $bd->prepare('SELECT 1 FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ? AND '
        . reconciled_date_sql('T106FechaConciliado', 'T106Fecha') . " >= '1900-01-02' LIMIT 1 FOR UPDATE");
    $st->execute($key);
    if ($st->fetchColumn()) {
        throw new DocError('El movimiento ya está conciliado con el banco. Quite la conciliación primero.');
    }
}

// Remove the entry of a cancelled money document. The header stays, marked as cancelled, so its number is not used again.
function money_entry_void(PDO $bd, string $company, string $year, string $type, string $number): void
{
    money_reconciled_stop($bd, $company, $year, $type, $number);
    $key = [$company, $year, $type, $number];
    $bd->prepare('DELETE FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ?')->execute($key);
    $bd->prepare("UPDATE T104DOCUMENTO SET T104Anulado = 'S' WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?")->execute($key);
}

// The observation of a cancelled money document
function cancelled_note(string $note): string
{
    return mb_substr(trim('ANULADO ' . trim($note)), 0, 255);
}
