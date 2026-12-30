<?php
// SORI writes: a payment made to a supplier on a credit purchase. It follows the previous program, checked against real data:
// the payment is a T628 row that points to the purchase by its type and number, is numbered within its payment prefix
// (the purchase type), keeps the debt, the paid amount and the previous balance and, when the company posts online,
// the accounting document debits the supplier account and credits the bank account.
// FILE: app/purchases/provider_payment.php
declare(strict_types=1);

// What is owed on a purchase: total minus withholdings, minus payments, minus returns to the supplier (also minus their withholdings)
function purchase_balance(PDO $bd, string $company_id, array $purchase): array
{
    $debt = round(round((float) $purchase['total'], 2) - (float) trim((string) $purchase['retencion_renta']) - (float) trim((string) $purchase['retencion_iva']) - (float) trim((string) $purchase['retencion_ica']), 2);
    $st = $bd->prepare(
        "SELECT COALESCE(SUM(" . num_sql('T628Valor') . ' + ' . num_sql('T628TotalDescuentos') . "), 0) FROM T628ABONOCOMPRA
         WHERE T628CodEmpresa = ? AND T628TipoTransaccion = ? AND T628NumEntrada = ? AND T628AgnoFactura = ? AND T628TipoAbono = '0'"
    );
    $st->execute([$company_id, $purchase['tipo'], $purchase['numero'], $purchase['documento_anio']]);
    $paid = (float) $st->fetchColumn();
    $return_date = date_sql('h.T611Fecha');
    $other_date = date_sql('other.T611Fecha');
    $legacy = 'NOT EXISTS (SELECT 1 FROM SORI_DEVCOMPRADET ref WHERE ref.Empresa = h.T611CodEmpresa
        AND ref.AgnoDevolucion = h.T611Agno AND ref.Devolucion = h.T611NumeroDoc)';
    $st = $bd->prepare(
        "SELECT COALESCE(SUM(ROUND(" . num_sql('T611ValorTtFactura') . ", 2) - " . num_sql('T611ValorReteRenta') . ' - ' . num_sql('T611ValorReteIVA') . ' - ' . num_sql('T611ValorReteICA') . " - COALESCE(sf.Importe, 0)), 0) AS valor,
            COALESCE(SUM(sf.Importe), 0) AS a_favor,
            COALESCE(SUM(ROUND(" . num_sql('h.T611ValorTtFactura') . ", 2)), 0) AS total_devuelto,
            COALESCE(SUM(" . num_sql('h.T611ValorReteRenta') . "), 0) AS retencion_devuelta,
            COALESCE(SUM($legacy AND EXISTS (
                SELECT 1 FROM T611DOCUMENTO other WHERE other.T611CodEmpresa = h.T611CodEmpresa
                  AND other.T611TipoTransaccion = h.T611Prefijo AND other.T611NumeroDoc = h.T611NumFactura
                  AND other.T611CodProveedor = h.T611CodProveedor AND other.T611Agno <> ?
                  AND COALESCE(other.T611Anular, 'N') <> 'S'
                  AND COALESCE(NULLIF($return_date, '0000-00-00') >= NULLIF($other_date, '0000-00-00'), 1)
            )), 0) AS ambiguas
         FROM T611DOCUMENTO h
         LEFT JOIN SORI_DEVCOMPRAFAVOR sf ON sf.Empresa = h.T611CodEmpresa
            AND sf.Agno = h.T611Agno AND sf.Devolucion = h.T611NumeroDoc
         WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = '3' AND COALESCE(h.T611Anular, 'N') <> 'S'
           AND h.T611Prefijo = ? AND h.T611NumFactura = ? AND h.T611CodProveedor = ?
           AND ((COALESCE(NULLIF($return_date, '0000-00-00') >= NULLIF(" . date_sql('?') . ", '0000-00-00'), 1)
                AND $legacy)
            OR EXISTS (SELECT 1 FROM SORI_DEVCOMPRADET ref WHERE ref.Empresa = h.T611CodEmpresa
                AND ref.AgnoDevolucion = h.T611Agno AND ref.Devolucion = h.T611NumeroDoc AND ref.AgnoCompra = ?))"
    );
    $st->execute([$purchase['documento_anio'], $company_id, $purchase['tipo'], $purchase['numero'], $purchase['proveedor'], $purchase['fecha'],
        $purchase['documento_anio']]);
    $returns = $st->fetch();
    if ((int) $returns['ambiguas'] > 0) {
        return ['deuda' => $debt, 'pagado' => $paid, 'devuelto' => null, 'balance' => null,
            'error' => 'La compra tiene devoluciones por conciliar.'];
    }
    $returned_amount = round((float) $returns['valor'], 2);
    return ['deuda' => $debt, 'pagado' => $paid, 'devuelto' => $returned_amount, 'balance' => round($debt - $paid - $returned_amount, 2),
        'a_favor' => round((float) $returns['a_favor'], 2), 'total_devuelto' => (float) $returns['total_devuelto'], 'retencion_devuelta' => (float) $returns['retencion_devuelta']];
}

// Take the refunded money out of the credit left by the returns of a purchase, the oldest return first
function provpay_use_credit(PDO $bd, string $company_id, array $purchase, float $value): void
{
    $st = $bd->prepare("SELECT s.Agno, s.Devolucion, s.Importe FROM SORI_DEVCOMPRAFAVOR s
        JOIN T611DOCUMENTO h ON h.T611CodEmpresa = s.Empresa AND h.T611Agno = s.Agno AND h.T611TipoTransaccion = '3' AND h.T611NumeroDoc = s.Devolucion
        WHERE s.Empresa = ? AND h.T611Prefijo = ? AND h.T611NumFactura = ? AND h.T611CodProveedor = ? AND COALESCE(h.T611Anular, 'N') <> 'S'
          AND EXISTS (SELECT 1 FROM SORI_DEVCOMPRADET ref WHERE ref.Empresa = s.Empresa AND ref.AgnoDevolucion = s.Agno
            AND ref.Devolucion = s.Devolucion AND ref.AgnoCompra = ?)
        ORDER BY s.Agno, CAST(s.Devolucion AS UNSIGNED) FOR UPDATE");
    $st->execute([$company_id, $purchase['tipo'], $purchase['numero'], $purchase['proveedor'], $purchase['documento_anio']]);
    $update = $bd->prepare('UPDATE SORI_DEVCOMPRAFAVOR SET Importe = ? WHERE Empresa = ? AND Agno = ? AND Devolucion = ?');
    foreach ($st->fetchAll() as $row) {
        $used = min($value, (float) $row['Importe']);
        $update->execute([num_legacy((float) $row['Importe'] - $used, 2), $company_id, $row['Agno'], $row['Devolucion']]);
        $value = round($value - $used, 2);
    }
    if ($value > 0) {
        throw new DocError('El valor supera el saldo a favor con el proveedor.');
    }
}

// The accounting document of a payment: debit to the supplier account, credit to the bank account of the setup.
// The row is chosen by year, accounting group of the first item and payment prefix, which is the purchase type (process 3).
// Returns a notice when there is no setup; the payment is saved without a document, as the previous program does.
function provpay_post(PDO $bd, string $company_id, array $purchase, string $num, string $account, DateTimeImmutable $d, float $value): ?string
{
    // A negative value is money received back from the supplier: the same accounts, the other way round
    $refund = $value < 0;
    $year = $d->format('Y');
    $st = $bd->prepare(
        'SELECT g.T623CodGrupo FROM T612MOVIMIENTO l JOIN T623CONCEPTOxGRUPO g ON g.T623CodEmpresa = l.T612CodEmpresa AND g.T623CodConcepto = l.T612CodArticulo
         WHERE l.T612CodEmpresa = ? AND l.T612Agno = ? AND l.T612TipoTransaccion = ? AND l.T612NumeroDoc = ? ORDER BY CAST(l.T612Consecutivo AS UNSIGNED) LIMIT 1'
    );
    $st->execute([$company_id, $purchase['documento_anio'], $purchase['tipo'], $purchase['numero']]);
    $group = $st->fetchColumn();
    $st = $bd->prepare("SELECT T620CodTipoDocContab, T620Caja, T620Banco, T620Cuenta1 FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '3' AND T620TipoTransaccion = ? LIMIT 1");
    $st->execute([$company_id, $year, $group === false ? '1' : $group, $purchase['tipo']]);
    $c = $st->fetch();
    if (!$c || trim((string) $c['T620CodTipoDocContab']) === '' || trim((string) $c['T620Cuenta1']) === '') {
        return 'El pago se guardó sin asiento: no hay configuración contable para los pagos a proveedores.';
    }
    $type = trim((string) $c['T620CodTipoDocContab']);
    // Paid from the cash account: cash. Any other account: the bank account of the setup.
    $credit_account = $account === trim((string) $c['T620Caja']) ? trim((string) $c['T620Caja']) : trim((string) $c['T620Banco']);
    if ($credit_account === '') {
        throw new DocError('El pago no tiene una cuenta contable de caja o banco configurada.');
    }
    $date = $d->format('d/m/Y');
    $v = num_legacy(abs($value), 2);
    post_document($bd, $company_id, $year, $type, $num, $date, 'FACTURACIO', ' ', ' ', [
        ['cta' => trim((string) $c['T620Cuenta1']), 'debit' => $refund ? '0' : $v, 'credit' => $refund ? $v : '0', 'nit' => $purchase['proveedor'], 'ref' => '0', 'sub' => $purchase['numero']],
        ['cta' => $credit_account, 'debit' => $refund ? $v : '0', 'credit' => $refund ? '0' : $v, 'nit' => $purchase['proveedor']],
    ]);
    return null;
}

// Save a payment on a credit purchase, or with 'reintegro' the money the supplier gives back from the credit of its returns.
// The refund is a payment with a negative value. One transaction: if anything fails, nothing is saved.
// Returns ['claves' => [...], 'aviso' => text]
function provpay_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $audit_user = $typed_by;
    $typed_by = substr($typed_by, 0, 20);
    $purchase_type = field($input['tipo'] ?? '');
    $purchase_number = field($input['numero'] ?? '');
    $purchase_year = field($input['anio'] ?? '');
    if (!preg_match('/^[0-9]{4}$/D', $purchase_year)) {
        return ['error' => 'Compra no encontrada.'];
    }
    $account = field($input['cuenta'] ?? '');
    $document = field($input['documento'] ?? '');
    $remark_text = field($input['observacion'] ?? '');

    $st = $bd->prepare("SELECT COUNT(*) FROM T627BANCO WHERE T627Codigo = ? AND T627Activo = 'S'");
    $st->execute([$account]);
    if ($account === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Cuenta de pago no válida.'];
    }
    if (text_len($remark_text) > 255) {
        return ['error' => 'La observación es muy larga.'];
    }
    if (text_len($document) > 5) {
        return ['error' => 'El número de documento es muy largo.'];
    }
    $date = field($input['fecha'] ?? '');
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $date);
    if ($d === false || $d->format('d/m/Y') !== $date) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    $value = money_pos(field($input['valor'] ?? ''));
    if ($value === null) {
        return ['error' => 'Valor no válido.'];
    }
    $refund = field($input['reintegro'] ?? '') === '1';
    $st = $bd->prepare('SELECT T10ContabilidadAbono FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $online = ($st->fetchColumn() ?: 'N') !== 'S';

    $lock = number_lock($bd, 'pagoc', $company_id, $purchase_type);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo; si sigue igual, avise al administrador.'];
    }
    try {
        $bd->beginTransaction();
        periods_lock($bd, $company_id);
        // Locked before the first plain read, so the reads below see what is committed now
        $bd->prepare("SELECT 1 FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = ? AND T611NumeroDoc = ? AND (? = '' OR T611Agno = ?) FOR UPDATE")
            ->execute([$company_id, $purchase_type, $purchase_number, $purchase_year, $purchase_year]);
        $purchase = purchase_doc($bd, $company_id, $purchase_type, $purchase_number, $purchase_year);
        if ($purchase === null) {
            $bd->rollBack();
            return ['error' => 'Compra no encontrada.'];
        }
        if ($purchase['anulado'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La compra está anulada.'];
        }
        if ($purchase['credito'] !== 'S') {
            $bd->rollBack();
            return ['error' => 'La compra no es a crédito: no recibe pagos.'];
        }
        $document_date = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $purchase['fecha']));
        if ($document_date !== false && $d < $document_date) {
            $bd->rollBack();
            return ['error' => 'La fecha del pago es anterior a la de la compra.'];
        }
        $s = purchase_balance($bd, $company_id, $purchase);
        if (isset($s['error'])) {
            $bd->rollBack();
            return ['error' => $s['error']];
        }
        if (round($value, 2) > round($refund ? $s['a_favor'] : $s['balance'], 2)) {
            $bd->rollBack();
            return ['error' => $refund ? 'El valor supera el saldo a favor con el proveedor.' : 'El pago supera el saldo de la compra.'];
        }
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }

        charge_request_once($bd, field($input['solicitud'] ?? ''));
        if ($refund) {
            provpay_use_credit($bd, $company_id, $purchase, $value);
            $value = -$value;
        }
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T628NumAbono AS UNSIGNED)), 0) + 1 FROM T628ABONOCOMPRA WHERE T628CodEmpresa = ? AND T628PrefijoAbono = ?');
        $st->execute([$company_id, $purchase['tipo']]);
        $num = (string) max((int) $st->fetchColumn(), payment_entry_last($bd, $company_id, $d->format('Y'), '3', $purchase['tipo']) + 1);

        $row = [
            'T628CodEmpresa' => $company_id, 'T628NumAbono' => $num, 'T628NumEntrada' => $purchase['numero'], 'T628TipoTransaccion' => $purchase['tipo'],
            'T628Fecha' => $date, 'T628Valor' => num_legacy($value, 2), 'T628CodBanco' => $account, 'T628NumDoc' => $document === '' ? ' ' : $document,
            'T628CodTercero' => $purchase['proveedor'], 'T628Observacion' => $remark_text === '' ? ' ' : $remark_text, 'T628TotalDescuentos' => '0',
            'T628AgnoFactura' => $purchase['documento_anio'], 'T628ValorDeudaAnt' => num_legacy($s['deuda'], 2), 'T628ValorPagadoAnt' => num_legacy($s['pagado'], 2),
            'T628ValorSaloAnt' => num_legacy($s['balance'], 2), 'T628Digita' => $typed_by, 'T628FechaVence' => '0', 'T628Vendedor' => $typed_by,
            'T628FormaPago' => substr(trim((string) $purchase['pago_nombre']), 0, 30), 'T628NumFactura' => $purchase['factura'], 'T628Retencion' => '0',
            'T628TipoAbono' => '0', 'T628RetencionICA' => '0', 'T628RetencionIVA' => '0', 'T628PrefijoAbono' => $purchase['tipo'],
            'T628PorcRetencion' => ' ', 'T628Referencia' => ' ',
        ];
        $bd->prepare('INSERT INTO T628ABONOCOMPRA (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));

        $notice = $online ? provpay_post($bd, $company_id, $purchase, $num, $account, $d, $value) : null;
        audit($bd, $audit_user, ($refund ? 'REINTEGRO ' : 'PAGO ') . $purchase['tipo'] . '-' . $num . ' COMPRA ' . $purchase['tipo'] . '-' . $purchase['numero']);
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
        error_log('ERROR: [1/2] supplier payment not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el pago.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $num, 'k2' => $purchase['numero'], 'k3' => $purchase['tipo'], 'k4' => $purchase['tipo']], 'aviso' => $notice ?? ($refund ? 'El dinero devuelto por el proveedor quedó registrado.' : null)];
}

// Cancel a payment to a supplier: the record keeps its number with value zero, the purchase owes it again and the entry is removed
function provpay_cancel(PDO $bd, string $user, array $input): array
{
    $company = company_code($bd);
    $key = [$company, field($input['k1'] ?? ''), field($input['k2'] ?? ''), field($input['k3'] ?? ''), field($input['k4'] ?? '')];
    $where = 'T628CodEmpresa = ? AND T628NumAbono = ? AND T628NumEntrada = ? AND T628TipoTransaccion = ? AND T628PrefijoAbono = ?';
    return in_transaction($bd, static function () use ($bd, $user, $company, $key, $where): array {
        periods_lock($bd, $company);
        [, $num, $purchase_number, $type, $payment_prefix] = $key;
        // Same lock order as saving a payment
        $bd->prepare('SELECT 1 FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = ? AND T611NumeroDoc = ? FOR UPDATE')
            ->execute([$company, $type, $purchase_number]);
        $st = $bd->prepare("SELECT * FROM T628ABONOCOMPRA WHERE $where FOR UPDATE");
        $st->execute($key);
        $a = $st->fetch();
        if (!$a) {
            return ['error' => 'El pago no existe.'];
        }
        $value = round((float) $a['T628Valor'], 2);
        if ($value == 0.0) {
            return ['error' => 'El pago ya está anulado.'];
        }
        if ($value < 0) {
            return ['error' => 'El dinero devuelto por el proveedor no se anula. Regístrelo con un comprobante contable.'];
        }
        $st = $bd->prepare('SELECT 1 FROM T628ABONOCOMPRA WHERE T628CodEmpresa = ? AND T628TipoTransaccion = ? AND T628NumEntrada = ? AND T628AgnoFactura = ? AND ' . num_sql('T628Valor') . ' < 0 LIMIT 1');
        $st->execute([$company, $type, $purchase_number, $a['T628AgnoFactura']]);
        $refunded = (bool) $st->fetchColumn();
        $st = $bd->prepare("SELECT 1 FROM SORI_DEVCOMPRAFAVOR s JOIN T611DOCUMENTO h ON h.T611CodEmpresa = s.Empresa AND h.T611Agno = s.Agno
                AND h.T611TipoTransaccion = '3' AND h.T611NumeroDoc = s.Devolucion
            WHERE s.Empresa = ? AND h.T611Prefijo = ? AND h.T611NumFactura = ? AND h.T611CodProveedor = ? AND COALESCE(h.T611Anular, 'N') <> 'S'
                AND " . num_sql('s.Importe') . ' > 0 LIMIT 1');
        $st->execute([$company, $type, $purchase_number, $a['T628CodTercero']]);
        if ($refunded || $st->fetchColumn()) {
            return ['error' => 'La compra tiene saldo a favor por una devolución. Ese pago no se puede anular.'];
        }
        $date = expense_date(trim((string) $a['T628Fecha']));
        if ($date === null) {
            return ['error' => 'La fecha del pago no es válida.'];
        }
        $locked = period_locked($bd, $company, $date);
        if ($locked !== null) {
            return ['error' => $locked];
        }
        $st = $bd->prepare("SELECT DISTINCT h.T104CodTipoDoc FROM T104DOCUMENTO h JOIN T106MOVIMIENTO m
                ON m.T106CodEmpresa = h.T104CodEmpresa AND m.T106Agno = h.T104Agno AND m.T106CodTipoDoc = h.T104CodTipoDoc AND m.T106NumeroDoc = h.T104NumeroDoc
            WHERE h.T104CodEmpresa = ? AND h.T104Agno = ? AND h.T104NumeroDoc = ? AND h.T104Aplicacion = 'FACTURACIO' AND h.T104Fecha = ?
                AND COALESCE(h.T104Anulado, 'N') <> 'S' AND TRIM(m.T106Nit) = ? AND TRIM(m.T106CodSubTipoDoc) = ?
                AND " . num_sql('m.T106ValorDebito') . " = ?
                AND h.T104CodTipoDoc IN (SELECT TRIM(T620CodTipoDocContab) FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620CodProceso = '3' AND T620TipoTransaccion = ?)");
        $st->execute([$company, $date->format('Y'), $num, $date->format('d/m/Y'), trim((string) $a['T628CodTercero']), $purchase_number,
            num_legacy($value, 2), $company, $type]);
        $types = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($types) > 1) {
            return ['error' => 'No se pudo identificar el asiento del pago.'];
        }
        if ($types) {
            money_entry_void($bd, $company, $date->format('Y'), $types[0], $num);
        }
        $bd->prepare("UPDATE T628ABONOCOMPRA SET T628Valor = '0', T628TotalDescuentos = '0', T628Observacion = ? WHERE $where")
            ->execute([cancelled_note((string) $a['T628Observacion']), ...$key]);
        audit($bd, $user, "ANULADO PAGO $payment_prefix-$num COMPRA $type-$purchase_number");
        return ['aviso' => 'El pago quedó anulado.' . ($types ? '' : ' No se encontró su asiento: revise Contabilidad.')];
    }, 'No se pudo anular el pago.');
}
