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
    $debt = (float) $purchase['total'] - (float) trim((string) $purchase['retencion_renta']) - (float) trim((string) $purchase['retencion_iva']) - (float) trim((string) $purchase['retencion_ica']);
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
        "SELECT COALESCE(SUM(" . num_sql('T611ValorTtFactura') . ' - ' . num_sql('T611ValorReteRenta') . ' - ' . num_sql('T611ValorReteIVA') . ' - ' . num_sql('T611ValorReteICA') . " - COALESCE(sf.Importe, 0)), 0) AS valor,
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
    $returned_amount = (float) $returns['valor'];
    return ['deuda' => $debt, 'pagado' => $paid, 'devuelto' => $returned_amount, 'balance' => $debt - $paid - $returned_amount];
}

// The accounting document of a payment: debit to the supplier account, credit to the bank account of the setup.
// The row is chosen by year, accounting group of the first item and payment prefix, which is the purchase type (process 3).
// Returns a notice when there is no setup; the payment is saved without a document, as the previous program does.
function provpay_post(PDO $bd, string $company_id, array $purchase, string $num, string $account, DateTimeImmutable $d, float $value): ?string
{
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
    $v = num_legacy($value, 2);
    post_document($bd, $company_id, $year, $type, $num, $date, 'FACTURACIO', ' ', ' ', [
        ['cta' => trim((string) $c['T620Cuenta1']), 'debit' => $v, 'credit' => '0', 'nit' => $purchase['proveedor'], 'ref' => '0', 'sub' => $purchase['numero']],
        ['cta' => $credit_account, 'debit' => '0', 'credit' => $v, 'nit' => $purchase['proveedor']],
    ]);
    return null;
}

// Save a payment on a credit purchase. One transaction: if anything fails, nothing is saved.
// Returns ['claves' => [...], 'aviso' => text]
function provpay_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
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
    $raw_value = field($input['valor'] ?? '');
    $value = preg_match('/^\d{1,12}(\.\d+)?$/D', $raw_value) ? round((float) $raw_value, 2) : 0.0;
    if ($value < 0.01) {
        return ['error' => 'Valor no válido.'];
    }
    $st = $bd->prepare('SELECT T10ContabilidadAbono FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $online = ($st->fetchColumn() ?: 'N') !== 'S';

    $lock = number_lock($bd, 'pagoc', $company_id, $purchase_type);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo; si sigue igual, avise al administrador.'];
    }
    try {
        $bd->beginTransaction();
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
        if (round($value, 2) > round($s['balance'], 2)) {
            $bd->rollBack();
            return ['error' => 'El pago supera el saldo de la compra.'];
        }
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }

        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T628NumAbono AS UNSIGNED)), 0) + 1 FROM T628ABONOCOMPRA WHERE T628CodEmpresa = ? AND T628PrefijoAbono = ?');
        $st->execute([$company_id, $purchase['tipo']]);
        $num = (string) $st->fetchColumn();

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
        audit($bd, $typed_by, 'PAGO ' . $purchase['tipo'] . '-' . $num . ' COMPRA ' . $purchase['tipo'] . '-' . $purchase['numero']);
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
        error_log('sori: supplier payment not saved: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar el pago.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $num, 'k2' => $purchase['numero'], 'k3' => $purchase['tipo'], 'k4' => $purchase['tipo']], 'aviso' => $notice];
}
