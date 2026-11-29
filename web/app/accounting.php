<?php
// Manual journal entries and month locks in the company accounting tables.
// FILE: app/accounting.php
declare(strict_types=1);

function manual_accounting_types(PDO $db, string $company, string $year): array
{
    $st = $db->prepare(
        "SELECT d.T26Codigo AS code, d.T26Nombre AS name FROM T26TIPODOCUMENTOCIA d
         WHERE d.T26CodEmpresa = ? AND d.T26Activo = 'S'
           AND NOT EXISTS (SELECT 1 FROM T620CONCEPTOCONTAB c WHERE c.T620CodEmpresa = d.T26CodEmpresa
                           AND c.T620Agno = ? AND c.T620CodTipoDocContab = d.T26Codigo)
         ORDER BY d.T26Nombre, d.T26Codigo"
    );
    $st->execute([$company, $year]);
    return $st->fetchAll();
}

function accounting_cents(string $value): ?int
{
    if ($value === '') {
        return 0;
    }
    if (!preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $value)) {
        return null;
    }
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
}

function manual_accounting_save(PDO $db, string $username, array $in): array
{
    $company = company_code($db);
    $date = field($in['date'] ?? '');
    $type = field($in['type'] ?? '');
    $description = field($in['description'] ?? '');
    if (!report_date($date)) {
        return ['error' => t('Fecha no válida.')];
    }
    if ($description === '' || text_length($description) > 255) {
        return ['error' => t('Indique un concepto de hasta 255 caracteres.')];
    }
    $d = new DateTimeImmutable($date);
    $year = $d->format('Y');
    $legacy_date = $d->format('d/m/Y');
    $journal = $in['lines'] ?? [];
    if (!is_array($journal) || count($journal) > 100) {
        return ['error' => t('Indique los movimientos del comprobante.')];
    }

    try {
        $db->beginTransaction();
        $locked = period_locked($db, $company, $d);
        if ($locked !== null) {
            throw new DocumentError($locked);
        }
        if (!in_array($type, array_map('strval', array_column(manual_accounting_types($db, $company, $year), 'code')), true)) {
            throw new DocumentError(t('Tipo de comprobante manual no válido.'));
        }
        $account = $db->prepare("SELECT T100Tercero, T100CentroCosto FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ? AND T100Movimiento = 'S'");
        $party = $db->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
        $center = $db->prepare('SELECT 1 FROM T24CENTROCOSTO WHERE T24CodEmpresa = ? AND T24CodCentro = ?');
        $debit_sum = 0;
        $credit_sum = 0;
        $rows = [];
        foreach ($journal as $i => $line) {
            $code = field($line['account'] ?? '');
            $nit = field($line['party'] ?? '');
            $cost_center = field($line['center'] ?? '');
            $detail = field($line['detail'] ?? '');
            $debit = accounting_cents(field($line['debit'] ?? ''));
            $credit = accounting_cents(field($line['credit'] ?? ''));
            if ($code === '' && $nit === '' && $cost_center === '' && $detail === '' && $debit === 0 && $credit === 0) {
                continue;
            }
            $problem = str_replace('{n}', (string) ((int) $i + 1), t('Revise la cuenta, el tercero, el centro o el valor de la línea {n}.'));
            if ($code === '' || text_length($nit) > 15 || text_length($detail) > 100
                || $debit === null || $credit === null || ($debit > 0) === ($credit > 0)) {
                throw new DocumentError($problem);
            }
            $account->execute([$company, $year, $code]);
            $flags = $account->fetch();
            if (!$flags || ($flags['T100Tercero'] === 'S' && $nit === '') || ($flags['T100CentroCosto'] === 'S' && $cost_center === '')) {
                throw new DocumentError($problem);
            }
            if ($nit !== '') {
                $party->execute([$company, $nit]);
                if (!$party->fetchColumn()) {
                    throw new DocumentError($problem);
                }
            }
            if ($cost_center !== '') {
                $center->execute([$company, $cost_center]);
                if (!$center->fetchColumn()) {
                    throw new DocumentError($problem);
                }
            }
            $debit_sum += $debit;
            $credit_sum += $credit;
            $rows[] = [$code, $nit, $cost_center, $detail, $debit, $credit];
        }
        if ($debit_sum === 0 || $debit_sum !== $credit_sum) {
            throw new DocumentError(t('Los débitos y créditos deben ser iguales y mayores que cero.'));
        }
        $st = $db->prepare('SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) + 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?');
        $st->execute([$company, $year, $type]);
        $number = (string) $st->fetchColumn();
        $db->prepare("INSERT INTO T104DOCUMENTO
            (T104CodEmpresa,T104Agno,T104CodTipoDoc,T104NumeroDoc,T104Fecha,T104Concepto,T104Anulado,T104Aplicacion,T104ValorTotal,T104Bloqueado)
            VALUES (?, ?, ?, ?, ?, ?, 'N', 'CONTABILID', ?, 'N')")
            ->execute([$company, $year, $type, $number, $legacy_date, $description, legacy_num($debit_sum / 100, 2)]);
        $st = $db->prepare("INSERT INTO T106MOVIMIENTO
            (T106CodEmpresa,T106Agno,T106CodTipoDoc,T106NumeroDoc,T106CodCta,T106ConsecCta,T106Fecha,T106CodCentro,T106Nit,
             T106Referencia,T106Detalle,T106ValorDebito,T106ValorCredito,T106CodSubTipoDoc,T106SubNumeroDoc,T106FechaConciliado,Anterior,Nuevo)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ' ', ?, ?, ?, ' ', ' ', '01/01/1900', '', '')");
        foreach ($rows as $i => [$code, $nit, $cost_center, $detail, $debit, $credit]) {
            $st->execute([$company, $year, $type, $number, $code, (string) ($i + 1), $legacy_date,
                $cost_center ?: ' ', $nit ?: ' ', $detail ?: ' ', legacy_num($debit / 100, 2), legacy_num($credit / 100, 2)]);
        }
        audit($db, substr($username, 0, 20), "COMPROBANTE $year-$type-$number");
        $db->commit();
        return ['keys' => ['k0' => $company, 'k1' => $year, 'k2' => $type, 'k3' => $number]];
    } catch (DocumentError $e) {
        $db->rollBack();
        return ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('sori: manual journal not saved: ' . $e->getMessage());
        return ['error' => t('No se pudo guardar el comprobante.')];
    }
}

function accounting_months(PDO $db, string $company): array
{
    $st = $db->prepare('SELECT DISTINCT T118Agno AS year, CAST(T118Mes AS UNSIGNED) AS month FROM T118MESBLOQUEADO WHERE T118CodEmpresa = ? ORDER BY 1 DESC, 2 DESC');
    $st->execute([$company]);
    return $st->fetchAll();
}

function accounting_days(PDO $db, string $company): array
{
    $st = $db->prepare('SELECT T154Fecha FROM T154BLOQUEAFECHA WHERE T154CodEmpresa = ? ORDER BY '
        . date_sql('T154Fecha') . ' DESC');
    $st->execute([$company]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function accounting_period_set(PDO $db, string $username, string $period, string $scope, string $action): ?string
{
    $day = $scope === 'day';
    if (!in_array($scope, ['month', 'day'], true) || !in_array($action, ['close', 'open'], true)
        || ($day ? !report_date($period) : !preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $period))) {
        return t('Período no válido.');
    }
    $company = company_code($db);
    $year = substr($period, 0, 4);
    $value = $day ? (new DateTimeImmutable($period))->format('d/m/Y') : (int) substr($period, 5);
    $key = [$company, $year, $value];
    $table = $day ? 'T154BLOQUEAFECHA' : 'T118MESBLOQUEADO';
    $cols = $day ? 'T154CodEmpresa, T154Agno, T154Fecha' : 'T118CodEmpresa, T118Agno, T118Mes';
    $where = $day ? 'T154CodEmpresa = ? AND T154Agno = ? AND T154Fecha = ?'
        : 'T118CodEmpresa = ? AND T118Agno = ? AND CAST(T118Mes AS UNSIGNED) = ?';
    try {
        $db->beginTransaction();
        lock_accounting_periods($db, $company);
        $check = $db->prepare("SELECT 1 FROM $table WHERE $where LIMIT 1 FOR UPDATE");
        $check->execute($key);
        $closed = (bool) $check->fetchColumn();
        if ($action === 'close' && !$closed) {
            $db->prepare("INSERT INTO $table ($cols) VALUES (?, ?, ?)")->execute($key);
            audit($db, substr($username, 0, 20), "CIERRE CONTABLE $period");
        }
        if ($action === 'open' && $closed) {
            $db->prepare("DELETE FROM $table WHERE $where")->execute($key);
            audit($db, substr($username, 0, 20), "REAPERTURA CONTABLE $period");
        }
        $db->commit();
        return null;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('sori: accounting period not saved: ' . $e->getMessage());
        return t('No se pudo actualizar el período.');
    }
}
