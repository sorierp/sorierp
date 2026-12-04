<?php
// SORI writes: a payment received on a credit invoice. It follows the previous program, checked against real data:
// the paid amount of the invoice grows with the payment, the payment number is the next of its payment prefix and,
// when the company posts online and the prefix has setup, the accounting document carries the payment number.
// FILE: app/payments/payment.php
declare(strict_types=1);

// The invoice a payment would go to, with what was paid and what is left. Null if it does not exist.
function payment_invoice(PDO $bd, string $company_id, string $doc_prefix, string $num): ?array
{
    $bonus_payments = bonus_payment_codes_sql();
    $st = $bd->prepare(
        'SELECT f.T604Prefijo AS prefijo, f.T604NumFactura AS numero, f.T604Fecha AS fecha, f.T604FechaVence AS vencimiento,
                f.T604Total AS total, f.T604ValorPagado AS pagado, f.T604Cancelado AS anulado_flag, f.T604CodTercero AS tercero,
                f.T604CodFormaPago AS pago_codigo, (f.T604CodFormaPago IN ' . $bonus_payments . '
                    OR f.T604CodFormaPago2 IN ' . $bonus_payments . ') AS paga_bono,
                p.T616Cartera AS credito, p.T616Nombre AS pago, ' . contact_name('t') . ' AS nombre
         FROM T604FACTURA f
         LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago
         LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
         WHERE f.T604CodEmpresa = ? AND f.T604Prefijo = ? AND f.T604NumFactura = ?'
    );
    $st->execute([$company_id, $doc_prefix, $num]);
    $f = $st->fetch();
    if (!$f) {
        return null;
    }
    $st = $bd->prepare("SELECT COALESCE(SUM(" . num_sql('T611ValorTtFactura') . "), 0) FROM T611DOCUMENTO
        WHERE T611CodEmpresa = ? AND T611TipoTransaccion = '6' AND T611Anular <> 'S' AND T611Prefijo = ? AND T611NumFactura = ?");
    $st->execute([$company_id, $doc_prefix, $num]);
    $f['devuelto'] = (float) $st->fetchColumn();
    $f['balance'] = (float) $f['total'] - (float) trim((string) $f['pagado']) - $f['devuelto'];
    return $f;
}

// Payment method options
function payment_options(PDO $bd): array
{
    return [
        'accounts' => $bd->query("SELECT T627Codigo AS codigo, T627Nombre AS nombre FROM T627BANCO WHERE T627Activo = 'S' ORDER BY T627Nombre")->fetchAll(),
        'prefijos' => $bd->query('SELECT T629Codigo AS codigo, T629Nombre AS nombre FROM T629PREFIJO ORDER BY CAST(T629Codigo AS UNSIGNED)')->fetchAll(),
        'ultimo_prefijo' => (string) $bd->query('SELECT T626PrefijoAbono FROM T626ABONO ORDER BY CAST(T626NumAbono AS UNSIGNED) DESC LIMIT 1')->fetchColumn(),
    ];
}

// The accounting document of a payment: credit to accounts receivable, debit to cash or bank.
// The setup row is chosen by year, accounting group of the invoice and payment prefix (process 4).
// Returns a notice when the prefix has no setup; the payment is saved without a document, as the previous program does.
function payment_post(PDO $bd, string $company_id, string $tax_id, array $f, string $num, string $payment_prefix, string $account, DateTimeImmutable $d, float $value): ?string
{
    $year = $d->format('Y');
    $st = $bd->prepare(
        'SELECT g.T623CodGrupo FROM T605FACTURADETALLE l JOIN T623CONCEPTOxGRUPO g ON g.T623CodEmpresa = l.T605CodEmpresa AND g.T623CodConcepto = l.T605CodConcepto
         WHERE l.T605CodEmpresa = ? AND l.T605Prefijo = ? AND l.T605NumFactura = ? ORDER BY l.T605Consecutivo LIMIT 1'
    );
    $st->execute([$company_id, $f['prefijo'], $f['numero']]);
    $group = $st->fetchColumn();
    $st = $bd->prepare("SELECT T620CodTipoDocContab, T620Caja, T620Banco, T620Cuenta1 FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '4' AND T620TipoTransaccion = ? LIMIT 1");
    $st->execute([$company_id, $year, $group === false ? '1' : $group, $payment_prefix]);
    $c = $st->fetch();
    if (!$c || trim((string) $c['T620CodTipoDocContab']) === '' || trim((string) $c['T620Cuenta1']) === '') {
        return 'El abono se guardó sin asiento: el prefijo de abono no tiene configuración contable.';
    }
    $type = trim((string) $c['T620CodTipoDocContab']);
    // Paid in the cash account: cash. Any other account: the bank account of the setup.
    $debit_account = $account === trim((string) $c['T620Caja']) ? trim((string) $c['T620Caja']) : trim((string) $c['T620Banco']);
    if ($debit_account === '') {
        throw new DocError('El abono no tiene una cuenta contable de caja o banco configurada.');
    }
    $date = $d->format('d/m/Y');
    $v = num_legacy($value, 0);
    post_document($bd, $company_id, $year, $type, $num, $date, 'FACTURACIO', ' ', ' ', [
        ['cta' => trim((string) $c['T620Cuenta1']), 'debit' => '0', 'credit' => $v, 'nit' => $tax_id, 'ref' => '0', 'sub' => $f['numero']],
        ['cta' => $debit_account, 'debit' => $v, 'credit' => '0', 'nit' => $tax_id],
    ]);
    return null;
}

// Save a payment on a credit invoice. One transaction: if anything fails, nothing is saved.
// Returns ['claves' => [...], 'aviso' => text]
function payment_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $typed_by = substr($typed_by, 0, 20);
    $doc_prefix = field($input['prefijo'] ?? '');
    $invoice_num = field($input['numero'] ?? '');
    $payment_prefix = field($input['abono_prefijo'] ?? '');
    $account = field($input['cuenta'] ?? '');
    $remark_text = field($input['observacion'] ?? '');

    $st = $bd->prepare('SELECT COUNT(*) FROM T629PREFIJO WHERE T629Codigo = ?');
    $st->execute([$payment_prefix]);
    if ($payment_prefix === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Prefijo no válido.'];
    }
    $st = $bd->prepare("SELECT COUNT(*) FROM T627BANCO WHERE T627Codigo = ? AND T627Activo = 'S'");
    $st->execute([$account]);
    if ($account === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Cuenta de pago no válida.'];
    }
    if (text_len($remark_text) > 255) {
        return ['error' => 'La observación es muy larga.'];
    }
    $date = field($input['fecha'] ?? '');
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $date);
    if ($d === false || $d->format('d/m/Y') !== $date) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    $value = decimal_pos(field($input['valor'] ?? ''));
    if ($value === null || ($value = round($value, 2)) <= 0) {
        return ['error' => 'Valor no válido.'];
    }
    if (round($value, 0) < 1) {
        return ['error' => 'El abono debe ser de al menos $1.'];
    }

    $st = $bd->prepare('SELECT T10ContabilidadAbono FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $online = ($st->fetchColumn() ?: 'N') !== 'S';

    $lock = number_lock($bd, 'abo', $company_id, $payment_prefix);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        // The invoice is read with a lock, so two payments cannot both fit in the same balance
        $st = $bd->prepare('SELECT T604NumFactura FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? FOR UPDATE');
        $st->execute([$company_id, $doc_prefix, $invoice_num]);
        $f = $st->fetchColumn() === false ? null : payment_invoice($bd, $company_id, $doc_prefix, $invoice_num);
        if ($f === null) {
            $bd->rollBack();
            return ['error' => 'Factura no encontrada.'];
        }
        if ($f['anulado_flag'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La factura está anulada.'];
        }
        if ($f['credito'] !== 'S') {
            $bd->rollBack();
            return ['error' => 'La factura no es de crédito: no recibe abonos.'];
        }
        $document_date = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $f['fecha']));
        if ($document_date !== false && $d < $document_date) {
            $bd->rollBack();
            return ['error' => 'La fecha del abono es anterior a la de la factura.'];
        }
        if (round($value, 2) > round($f['balance'], 2)) {
            $bd->rollBack();
            return ['error' => 'El abono supera el saldo de la factura.'];
        }
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }

        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T626NumAbono AS UNSIGNED)), 0) + 1 FROM T626ABONO WHERE T626CodEmpresa = ? AND T626PrefijoAbono = ?');
        $st->execute([$company_id, $payment_prefix]);
        $num = (string) $st->fetchColumn();

        // Days late if positive, days early if negative: payment date minus the invoice due date
        $due_date = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $f['vencimiento']));
        $days = $due_date === false ? 0 : (int) round(($d->getTimestamp() - $due_date->getTimestamp()) / 86400);
        $row = [
            'T626CodEmpresa' => $company_id, 'T626NumAbono' => $num, 'T626Prefijo' => $doc_prefix, 'T626NumFactura' => $invoice_num,
            'T626Fecha' => $date, 'T626Valor' => num_legacy($value, 2), 'T626CodBanco' => $account, 'T626NumDoc' => ' ',
            'T626CodTercero' => $f['tercero'], 'T626Observacion' => $remark_text === '' ? ' ' : $remark_text, 'T626TotalDescuentos' => '0',
            'T626AgnoFactura' => $document_date === false ? ' ' : $document_date->format('Y'), 'T626ValorDeudaAnt' => num_legacy((float) $f['total'], 2),
            'T626ValorPagadoAnt' => num_legacy((float) trim((string) $f['pagado']), 2), 'T626ValorSaloAnt' => num_legacy($f['balance'], 2),
            'T626Digita' => $typed_by, 'T626FechaVence' => (string) $days,
            'T626Vendedor' => ' ', 'T626FormaPago' => substr(trim((string) $f['pago']), 0, 30), 'T626Retencion' => '0', 'T626Multa' => '0',
            'T626TipoAbono' => '0', 'T626Folio' => ' ', 'T626RetencionICA' => '0', 'T626RetencionIVA' => '0', 'T626PrefijoAbono' => $payment_prefix,
            'T626Cobrador' => ' ', 'T626Hora' => date('H:i'), 'T626RetencionOtro' => '0', 'T626PorcRetencion' => '0', 'T626Referencia' => ' ',
        ];
        $bd->prepare('INSERT INTO T626ABONO (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
        $bd->prepare('UPDATE T604FACTURA SET T604ValorPagado = ? WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?')
            ->execute([num_legacy((float) trim((string) $f['pagado']) + $value, 2), $company_id, $doc_prefix, $invoice_num]);

        $notice = $online ? payment_post($bd, $company_id, $f['tercero'], $f, $num, $payment_prefix, $account, $d, $value) : null;
        audit($bd, $typed_by, 'ABONO ' . $payment_prefix . '-' . $num . ' FACTURA ' . $doc_prefix . '-' . $invoice_num);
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
        error_log('sori: payment not saved: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar el abono.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $num, 'k2' => $doc_prefix, 'k3' => $invoice_num, 'k4' => $payment_prefix], 'aviso' => $notice];
}
