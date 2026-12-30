<?php
// Salary advances: one voucher posts the money delivered and adds the amount to the deduction of a period.
// The debit account is the credit account of the deduction concept, so posting the payroll cancels the advance.
// FILE: app/extras/payroll/advance.php
declare(strict_types=1);

function payroll_advance_config(PDO $bd): array
{
    $st = $bd->prepare('SELECT TipoDoc, Cuenta, Concepto FROM SORI_NOMINA_VALE_CONFIG WHERE Empresa = ?');
    $st->execute([company_code($bd)]);
    return $st->fetch() ?: ['TipoDoc' => '', 'Cuenta' => '', 'Concepto' => ''];
}

// What the configuration screen offers: document types, cash and bank accounts, deduction concepts without their own value
function payroll_advance_options(PDO $bd): array
{
    $company = company_code($bd);
    $st = $bd->prepare("SELECT TRIM(T26Codigo) AS codigo, TRIM(T26Nombre) AS nombre FROM T26TIPODOCUMENTOCIA
        WHERE T26CodEmpresa = ? AND T26Activo = 'S' AND T26Codigo <> ? AND T26Codigo <> ? ORDER BY CAST(T26Codigo AS UNSIGNED)");
    $st->execute([$company, PAYROLL_DOCTYPE, '99']);
    $types = $st->fetchAll();
    $st = $bd->prepare("SELECT TRIM(T100CodCta) AS codigo, TRIM(T100Nombre) AS nombre FROM T100CUENTA
        WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100Movimiento = 'S' AND T100CodCta LIKE '11%' ORDER BY T100CodCta");
    $st->execute([$company, date('Y')]);
    $concepts = array_filter(payroll_items($bd), 'payroll_advance_concept_ok');
    return ['types' => $types, 'accounts' => $st->fetchAll(), 'concepts' => array_values($concepts)];
}

// A novelty replaces the value of the concept, so only a plain deduction of zero can collect advances
function payroll_advance_concept_ok(array $c): bool
{
    return payroll_nature($c) === 'X' && trim((string) $c['T137Tipo']) !== '1' && payroll_num($c['T137Valor']) == 0.0;
}

function payroll_advance_config_save(PDO $bd, string $user, string $type, string $account, string $concept): array
{
    $o = payroll_advance_options($bd);
    if (!in_array($type, array_column($o['types'], 'codigo'), true) || !in_array($account, array_column($o['accounts'], 'codigo'), true)
        || !in_array($concept, array_map(static fn($c) => trim((string) $c['T137Codigo']), $o['concepts']), true)) {
        return ['error' => 'Elija el tipo de documento, la cuenta de salida y el concepto.'];
    }
    $bd->prepare('REPLACE INTO SORI_NOMINA_VALE_CONFIG (Empresa, TipoDoc, Cuenta, Concepto) VALUES (?, ?, ?, ?)')
        ->execute([company_code($bd), $type, $account, $concept]);
    audit($bd, $user, 'NOMINA VALE CONFIGURACION');
    return ['ok' => 'La configuración de los vales quedó guardada.'];
}

// The only credit account of the concept in the accounting setup of the year
function payroll_advance_account(PDO $bd, string $year, string $concept): string
{
    $setup = payroll_readaccounts($bd, $year, $concept);
    $credit = array_values(array_filter($setup['rows'], static fn(array $r): bool => $r['side'] === 'credito'));
    if ($setup['protected'] || count($credit) !== 1 || $credit[0]['points'] !== 10000) {
        throw new PayrollError('Parametrice el concepto ' . $concept . ' en ' . $year . ' con una sola cuenta crédito (anticipos a trabajadores).');
    }
    return $credit[0]['account'];
}

// A period that still takes changes, or PayrollError
function payroll_advance_period(PDO $bd, string $code): array
{
    $p = payroll_readperiod($bd, $code);
    if ($p === null) {
        throw new PayrollError('El período no existe.');
    }
    if (trim((string) $p['T138Bloqueado']) === 'S' || payroll_posted($bd, $p)) {
        throw new PayrollError('El período está bloqueado o contabilizado; no admite vales.');
    }
    return $p;
}

function payroll_advance_novelty(PDO $bd, string $period, string $tax_id, string $concept): float
{
    return payroll_num((string) payroll_one($bd, 'SELECT T139Valor FROM T139NOVEDAD WHERE T139CodEmpresa = ? AND T139CodPeriodo = ? AND T139Nit = ? AND T139CodConcepto = ? FOR UPDATE',
        [company_code($bd), $period, $tax_id, $concept]));
}

// The novelty of the key becomes $value; zero removes it
function payroll_advance_set_novelty(PDO $bd, string $period, string $tax_id, string $concept, float $value): void
{
    $company = company_code($bd);
    $bd->prepare('DELETE FROM T139NOVEDAD WHERE T139CodEmpresa = ? AND T139CodPeriodo = ? AND T139Nit = ? AND T139CodConcepto = ?')
        ->execute([$company, $period, $tax_id, $concept]);
    if ($value > 0.005) {
        $bd->prepare('INSERT INTO T139NOVEDAD (T139CodEmpresa, T139Nit, T139CodPeriodo, T139CodConcepto, T139Valor, T139Observacion) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$company, $tax_id, $period, $concept, num_legacy($value, 2), 'Vales de anticipo']);
    }
}

// Money delivered, voucher and deduction in one transaction
function payroll_advance_create(PDO $bd, string $user, array $e): array
{
    $company = company_code($bd);
    $tax_id = field($e['nit'] ?? '');
    $code = field($e['p'] ?? '');
    $reason = field($e['motivo'] ?? '');
    // At most two decimals, so a thousands separator (200.000) is refused instead of read as 200
    $typed = str_replace(',', '.', field($e['valor'] ?? ''));
    $value = preg_match('/^\d+(\.\d{1,2})?$/D', $typed) ? decimal_pos($typed) : null;
    if ($value === null) {
        return ['error' => 'Escriba el valor sin puntos de miles, por ejemplo 200000.'];
    }
    if ($reason === '' || text_len($reason) > 200) {
        return ['error' => 'Escriba el motivo, hasta 200 caracteres.'];
    }
    if (!payroll_lock($bd)) {
        return ['error' => 'El sistema está ocupado. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        // Locked before the first plain read, so the document number below sees what is committed now
        periods_lock($bd, $company);
        $p = payroll_advance_period($bd, $code);
        $today = new DateTimeImmutable('today');
        $year = $today->format('Y');
        $locked = period_locked($bd, $company, $today);
        if ($locked !== null) {
            throw new PayrollError($locked);
        }
        $config = payroll_advance_config($bd);
        $concept = payroll_items($bd)[payroll_code($config['Concepto'])] ?? null;
        if ($config['Cuenta'] === '' || $concept === null) {
            throw new PayrollError('Configure primero la cuenta de salida y el concepto de los vales.');
        }
        if (!payroll_advance_concept_ok($concept)) {
            throw new PayrollError('El concepto de los vales debe ser un deducido de valor cero, sin fórmula.');
        }
        $start = payroll_date(trim((string) $p['T138FechaIni']));
        $finish = payroll_date(trim((string) $p['T138FechaFin']));
        if ($start === null || $finish === null || !payroll_itemapplies($concept, $p, $start, $finish)) {
            throw new PayrollError('El concepto de los vales no se liquida en ese período.');
        }
        $staff = payroll_staff($bd, $tax_id)[0] ?? null;
        if ($tax_id === '' || $staff === null || !payroll_inperiod($staff, $start, $finish) || payroll_payee($concept, $staff) === null) {
            throw new PayrollError('El funcionario no se liquida en ese período.');
        }
        $concept_code = (string) $concept['T137Codigo'];
        foreach (payroll_fixed($bd, $tax_id) as $f) {
            if (payroll_code($f['codigo']) === payroll_code($concept_code)) {
                throw new PayrollError('El funcionario tiene un valor fijo en el concepto de los vales; quítelo primero.');
            }
        }
        $debit = payroll_advance_account($bd, $finish->format('Y'), $concept_code);
        foreach ([$debit, $config['Cuenta']] as $account) {
            if (payroll_one($bd, "SELECT 1 FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ? AND T100Movimiento = 'S'", [$company, $year, $account]) === null) {
                throw new PayrollError('La cuenta ' . $account . ' no existe en ' . $year . ' o no recibe movimiento.');
            }
        }
        $type = $config['TipoDoc'];
        if (payroll_one($bd, "SELECT 1 FROM T26TIPODOCUMENTOCIA WHERE T26CodEmpresa = ? AND T26Codigo = ? AND T26Activo = 'S'", [$company, $type]) === null) {
            throw new PayrollError('El tipo de documento de los vales no está activo.');
        }
        charge_request_once($bd, field($e['solicitud'] ?? ''));
        $number = payroll_next($bd, 'SORI_NOMINA_VALE', 'Empresa', 'Numero', $company);
        $document = (string) payroll_one($bd, 'SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) + 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?',
            [$company, $year, $type]);
        $date = $today->format('d/m/Y');
        $text = num_legacy($value, 2);
        $detail = text_cut('Vale de anticipo ' . $number . ': ' . $reason, 100);
        post_document($bd, $company, $year, $type, $document, $date, 'VALE', $detail, $text, [
            ['cta' => $debit, 'debit' => $text, 'credit' => '0', 'nit' => $tax_id, 'center' => ' ', 'detail' => $detail],
            ['cta' => $config['Cuenta'], 'debit' => '0', 'credit' => $text, 'nit' => $tax_id, 'center' => ' ', 'detail' => $detail],
        ], 1);
        $bd->prepare("INSERT INTO SORI_NOMINA_VALE (Empresa, Numero, Fecha, Nit, Periodo, Concepto, Valor, Motivo, Agno, TipoDoc, Documento, Anulado, Usuario)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'N', ?)")
            ->execute([$company, $number, $date, $tax_id, $p['T138Codigo'], $concept_code, $text, $reason, $year, $type, $document, $user]);
        $total = payroll_advance_novelty($bd, $p['T138Codigo'], $tax_id, $concept_code) + $value;
        payroll_advance_set_novelty($bd, $p['T138Codigo'], $tax_id, $concept_code, $total);
        audit($bd, $user, 'NOMINA VALE ' . $number);
        $bd->commit();
        return ['ok' => 'Vale ' . $number . ' guardado. Descuento del período: ' . number_format($total, 2, ',', '.') . '. Vuelva a liquidar para aplicarlo.', 'numero' => $number];
    } catch (PayrollError | DocError $ex) {
        $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] payroll advance not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el vale.'];
    } finally {
        payroll_unlock($bd);
    }
}

// The money entry is removed and the amount leaves the deduction of the period
function payroll_advance_annul(PDO $bd, string $user, string $number): array
{
    $company = company_code($bd);
    if (!payroll_lock($bd)) {
        return ['error' => 'El sistema está ocupado. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        periods_lock($bd, $company);
        $st = $bd->prepare("SELECT * FROM SORI_NOMINA_VALE WHERE Empresa = ? AND Numero = ? AND Anulado = 'N' FOR UPDATE");
        $st->execute([$company, $number]);
        $v = $st->fetch() ?: throw new PayrollError('El vale no existe o ya está anulado.');
        $p = payroll_advance_period($bd, $v['Periodo']);
        $locked = period_locked($bd, $company, payroll_date($v['Fecha']));
        if ($locked !== null) {
            throw new PayrollError($locked);
        }
        money_reconciled_stop($bd, $company, (string) $v['Agno'], (string) $v['TipoDoc'], (string) $v['Documento']);
        $key = [$company, $v['Agno'], $v['TipoDoc'], $v['Documento']];
        $bd->prepare('DELETE FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ?')->execute($key);
        $bd->prepare("DELETE FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ? AND T104Aplicacion = 'VALE'")->execute($key);
        $bd->prepare("UPDATE SORI_NOMINA_VALE SET Anulado = 'S' WHERE Empresa = ? AND Numero = ?")->execute([$company, $number]);
        $total = payroll_advance_novelty($bd, $p['T138Codigo'], $v['Nit'], $v['Concepto']) - (float) $v['Valor'];
        payroll_advance_set_novelty($bd, $p['T138Codigo'], $v['Nit'], $v['Concepto'], $total);
        audit($bd, $user, 'ANULACION NOMINA VALE ' . $number, '3');
        $bd->commit();
        return ['ok' => 'El vale ' . $number . ' quedó anulado. Vuelva a liquidar el período.'];
    } catch (PayrollError | DocError $ex) {
        $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] payroll advance not annulled');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo anular el vale.'];
    } finally {
        payroll_unlock($bd);
    }
}

function payroll_advance_list(PDO $bd, string $number = ''): array
{
    $st = $bd->prepare('SELECT v.*, ' . contact_name('t') . ' AS nombre, TRIM(p.T138Nombre) AS periodo_nombre FROM SORI_NOMINA_VALE v
        LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = v.Empresa AND t.T12Nit = v.Nit
        LEFT JOIN T138PERIODO p ON p.T138CodEmpresa = v.Empresa AND p.T138Codigo = v.Periodo
        WHERE v.Empresa = ?' . ($number === '' ? '' : ' AND v.Numero = ?') . ' ORDER BY CAST(v.Numero AS UNSIGNED) DESC LIMIT 200');
    $st->execute($number === '' ? [company_code($bd)] : [company_code($bd), $number]);
    return $st->fetchAll();
}

// Was this novelty built by vouchers? Then it only changes through them.
function payroll_advance_holds(PDO $bd, string $period, string $tax_id, string $concept): bool
{
    return payroll_one($bd, "SELECT 1 FROM SORI_NOMINA_VALE WHERE Empresa = ? AND Periodo = ? AND Nit = ? AND Concepto = ? AND Anulado = 'N'",
        [company_code($bd), $period, $tax_id, $concept]) !== null;
}

// Vouchers added or annulled after the settlement: posting it would deduct the wrong amount
function payroll_advance_pending(PDO $bd, string $period): bool
{
    $company = company_code($bd);
    $p = payroll_readperiod($bd, $period);
    $start = $p ? payroll_date(trim((string) $p['T138FechaIni'])) : null;
    $finish = $p ? payroll_date(trim((string) $p['T138FechaFin'])) : null;
    $st = $bd->prepare('SELECT DISTINCT Nit, Concepto FROM SORI_NOMINA_VALE WHERE Empresa = ? AND Periodo = ?');
    $st->execute([$company, $period]);
    foreach ($st->fetchAll() as $v) {
        $f = payroll_staff($bd, $v['Nit'])[0] ?? null;
        // Someone the settlement leaves out cannot have a pending voucher
        if ($f === null || ($start !== null && $finish !== null && !payroll_inperiod($f, $start, $finish))) {
            continue;
        }
        // Same order as the settlement: the novelty, then the fixed value, then the value of the concept
        $expected = payroll_num((string) (payroll_one($bd, 'SELECT T139Valor FROM T139NOVEDAD WHERE T139CodEmpresa = ? AND T139CodPeriodo = ? AND T139Nit = ? AND T139CodConcepto = ?',
            [$company, $period, $v['Nit'], $v['Concepto']])
            ?? payroll_one($bd, 'SELECT T143Valor FROM T143CONFIGURAFUNCIONARIO WHERE T143CodEmpresa = ? AND T143Nit = ? AND T143CodConcepto = ?', [$company, $v['Nit'], $v['Concepto']])
            ?? payroll_one($bd, 'SELECT T137Valor FROM T137CONCEPTONOMINA WHERE T137CodEmpresa = ? AND T137Codigo = ?', [$company, $v['Concepto']])));
        $settled = payroll_num((string) payroll_one($bd, 'SELECT SUM(' . num_sql('T140ValorDeducido') . ') FROM T140LIQUIDACION WHERE T140CodEmpresa = ? AND T140CodPeriodo = ? AND T140Nit = ? AND T140CodConcepto = ?',
            [$company, $period, $v['Nit'], $v['Concepto']]));
        if (abs($expected - $settled) > 0.005) {
            return true;
        }
    }
    return false;
}
