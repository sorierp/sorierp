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
                f.T604Total AS total, f.T604ValorPagado AS pagado, ' . customer_paid_sql('f') . ' AS pagado_cartera,
                f.T604Cancelado AS anulado_flag, f.T604CodTercero AS tercero,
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
    $st = $bd->prepare("SELECT COALESCE(SUM(" . return_net_sql('T611DOCUMENTO') . "), 0) FROM T611DOCUMENTO
        WHERE T611CodEmpresa = ? AND T611TipoTransaccion = '6' AND COALESCE(T611Anular, 'N') <> 'S' AND T611Prefijo = ? AND T611NumFactura = ?");
    $st->execute([$company_id, $doc_prefix, $num]);
    $f['devuelto'] = round((float) $st->fetchColumn(), 2);
    $f['balance'] = (float) $f['total'] - (float) $f['pagado_cartera'] - $f['devuelto'];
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

// The last number used by the entries of a payment process (3 suppliers, 4 customers) in the year.
// The accounting type is shared with other documents, so a new payment number must also be above this one.
function payment_entry_last(PDO $bd, string $company_id, string $year, string $process, string $prefix): int
{
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ?
        AND T104CodTipoDoc IN (SELECT TRIM(T620CodTipoDocContab) FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodProceso = ? AND T620TipoTransaccion = ?)');
    $st->execute([$company_id, $year, $company_id, $year, $process, $prefix]);
    return (int) $st->fetchColumn();
}

// The account where the money moves: the chosen one when it is a cash or bank account of that year, or the bank account of the setup
function payment_money_account(PDO $bd, string $year, string $account, array $setup): string
{
    $known = $account === trim((string) $setup['T620Caja']) || (str_starts_with($account, '11') && expense_account_ok($bd, $year, $account));
    return $known ? $account : trim((string) $setup['T620Banco']);
}

// The accounting document of a payment: credit to accounts receivable, debit to cash or bank.
// The setup row is chosen by year, accounting group of the invoice and payment prefix (process 4).
// Returns a notice when the prefix has no setup; the payment is saved without a document, as the previous program does.
function payment_post(PDO $bd, string $company_id, string $tax_id, array $f, string $num, string $payment_prefix, string $account, DateTimeImmutable $d, float $value): ?string
{
    // A negative value is money given back to the customer: the same accounts, the other way round
    $refund = $value < 0;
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
    $debit_account = payment_money_account($bd, $year, $account, $c);
    if ($debit_account === '') {
        throw new DocError('El abono no tiene una cuenta contable de caja o banco configurada.');
    }
    $date = $d->format('d/m/Y');
    $v = num_legacy(abs($value), 2);
    post_document($bd, $company_id, $year, $type, $num, $date, 'FACTURACIO', ' ', ' ', [
        ['cta' => trim((string) $c['T620Cuenta1']), 'debit' => $refund ? $v : '0', 'credit' => $refund ? '0' : $v, 'nit' => $tax_id, 'ref' => '0', 'sub' => $f['numero']],
        ['cta' => $debit_account, 'debit' => $refund ? '0' : $v, 'credit' => $refund ? $v : '0', 'nit' => $tax_id],
    ]);
    return null;
}

// Save a payment on a credit invoice, or with 'devolver' the money given back when the invoice was paid beyond its balance.
// The refund is a payment with a negative value. One transaction: if anything fails, nothing is saved.
// Returns ['claves' => [...], 'aviso' => text]
function payment_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $audit_user = $typed_by;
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
    $value = money_pos(field($input['valor'] ?? ''));
    if ($value === null) {
        return ['error' => 'Valor no válido.'];
    }
    $refund = field($input['devolver'] ?? '') === '1';

    $st = $bd->prepare('SELECT T10ContabilidadAbono FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $online = ($st->fetchColumn() ?: 'N') !== 'S';

    $lock = number_lock($bd, 'abo', $company_id, $payment_prefix);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        periods_lock($bd, $company_id);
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
        if (round($value, 2) > round($refund ? -$f['balance'] : $f['balance'], 2)) {
            $bd->rollBack();
            return ['error' => $refund ? 'El valor supera el saldo a favor del cliente.' : 'El abono supera el saldo de la factura.'];
        }
        if ($refund) {
            $value = -$value;
        }
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }

        charge_request_once($bd, field($input['solicitud'] ?? ''));
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T626NumAbono AS UNSIGNED)), 0) + 1 FROM T626ABONO WHERE T626CodEmpresa = ? AND T626PrefijoAbono = ?');
        $st->execute([$company_id, $payment_prefix]);
        $num = (string) max((int) $st->fetchColumn(), payment_entry_last($bd, $company_id, $d->format('Y'), '4', $payment_prefix) + 1);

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
            'T626Vendedor' => ' ', 'T626FormaPago' => text_cut(trim((string) $f['pago']), 30), 'T626Retencion' => '0', 'T626Multa' => '0',
            'T626TipoAbono' => '0', 'T626Folio' => ' ', 'T626RetencionICA' => '0', 'T626RetencionIVA' => '0', 'T626PrefijoAbono' => $payment_prefix,
            'T626Cobrador' => ' ', 'T626Hora' => date('H:i'), 'T626RetencionOtro' => '0', 'T626PorcRetencion' => '0', 'T626Referencia' => ' ',
        ];
        $bd->prepare('INSERT INTO T626ABONO (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
        $bd->prepare('UPDATE T604FACTURA SET T604ValorPagado = ? WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?')
            ->execute([num_legacy((float) trim((string) $f['pagado']) + $value, 2), $company_id, $doc_prefix, $invoice_num]);

        $notice = $online ? payment_post($bd, $company_id, $f['tercero'], $f, $num, $payment_prefix, $account, $d, $value) : null;
        audit($bd, $audit_user, ($refund ? 'REINTEGRO ' : 'ABONO ') . $payment_prefix . '-' . $num . ' FACTURA ' . $doc_prefix . '-' . $invoice_num);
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
        error_log('ERROR: [1/2] payment not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el abono.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $num, 'k2' => $doc_prefix, 'k3' => $invoice_num, 'k4' => $payment_prefix], 'aviso' => $notice ?? ($refund ? 'El dinero devuelto al cliente quedó registrado.' : null)];
}

// Cancel a payment received: the record keeps its number with value zero, the invoice owes it again and the entry is removed
function payment_cancel(PDO $bd, string $user, array $input): array
{
    $company = company_code($bd);
    $key = [$company, field($input['k1'] ?? ''), field($input['k2'] ?? ''), field($input['k3'] ?? ''), field($input['k4'] ?? '')];
    $where = 'T626CodEmpresa = ? AND T626NumAbono = ? AND T626Prefijo = ? AND T626NumFactura = ? AND T626PrefijoAbono = ?';
    $r = in_transaction($bd, static function () use ($bd, $user, $company, $key, $where): array {
        periods_lock($bd, $company);
        [, $num, $prefix, $invoice, $payment_prefix] = $key;
        // Same lock order as saving a payment
        $st = $bd->prepare('SELECT T604ValorPagado, T604CodTercero FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? FOR UPDATE');
        $st->execute([$company, $prefix, $invoice]);
        $f = $st->fetch();
        $st = $bd->prepare("SELECT * FROM T626ABONO WHERE $where FOR UPDATE");
        $st->execute($key);
        $a = $st->fetch();
        if (!$a || !$f) {
            return ['error' => 'El abono no existe.'];
        }
        $value = round((float) $a['T626Valor'], 2);
        if ($value == 0.0) {
            return ['error' => 'El abono ya está anulado.'];
        }
        if (trim((string) $a['T626Folio']) !== '') {
            return ['error' => 'El abono es un anticipo de hotel y no se anula desde aquí.'];
        }
        $st = $bd->prepare('SELECT 1 FROM T626ABONO WHERE T626CodEmpresa = ? AND T626Prefijo = ? AND T626NumFactura = ? AND ' . num_sql('T626Valor') . ' < 0 LIMIT 1');
        $st->execute([$company, $prefix, $invoice]);
        if ($value > 0 && $st->fetchColumn()) {
            return ['error' => 'Esta factura tiene dinero devuelto al cliente. Anule primero la devolución de dinero.'];
        }
        // Legacy receipts can coexist with a copy under an empty or different customer.
        $receipt_customer = trim((string) $a['T626CodTercero']);
        $invoice_customer = trim((string) $f['T604CodTercero']);
        if ($value > 0 && $invoice_customer !== '' && $receipt_customer !== $invoice_customer) {
            $amount_sql = num_sql('T626Valor');
            $st = $bd->prepare("SELECT 1 FROM T626ABONO WHERE T626CodEmpresa = ? AND T626Prefijo = ? AND T626NumFactura = ?
                AND T626CodTercero = ? AND T626AgnoFactura = ? AND T626TipoAbono = ?
                AND (($amount_sql = CAST(? AS DECIMAL(20,4))
                    AND " . num_sql('T626TotalDescuentos') . " = CAST(? AS DECIMAL(20,4)))
                    OR ($amount_sql = 0 AND (T626Observacion = 'ANULADO' OR T626Observacion LIKE 'ANULADO %')))
                AND ((? = '' AND $amount_sql > 0)
                    OR (" . num_sql('T626ValorDeudaAnt') . " > 0
                        AND " . num_sql('T626ValorDeudaAnt') . " = CAST(? AS DECIMAL(20,4))
                        AND " . num_sql('T626ValorPagadoAnt') . " = CAST(? AS DECIMAL(20,4))
                        AND " . num_sql('T626ValorSaloAnt') . " = CAST(? AS DECIMAL(20,4)))) LIMIT 1");
            $st->execute([$company, $prefix, $invoice, $f['T604CodTercero'], $a['T626AgnoFactura'], $a['T626TipoAbono'],
                $a['T626Valor'], num_legacy((float) $a['T626TotalDescuentos'], 4), $receipt_customer,
                (float) $a['T626ValorDeudaAnt'], (float) $a['T626ValorPagadoAnt'], (float) $a['T626ValorSaloAnt']]);
            if ($st->fetchColumn()) {
                return ['error' => 'El abono coincide con otro registrado a nombre del cliente. Revise el abono original antes de anular.'];
            }
        }
        $date = expense_date(trim((string) $a['T626Fecha']));
        if ($date === null) {
            return ['error' => 'La fecha del abono no es válida.'];
        }
        $locked = period_locked($bd, $company, $date);
        if ($locked !== null) {
            return ['error' => $locked];
        }
        $st = $bd->prepare("SELECT DISTINCT h.T104CodTipoDoc FROM T104DOCUMENTO h JOIN T106MOVIMIENTO m
                ON m.T106CodEmpresa = h.T104CodEmpresa AND m.T106Agno = h.T104Agno AND m.T106CodTipoDoc = h.T104CodTipoDoc AND m.T106NumeroDoc = h.T104NumeroDoc
            WHERE h.T104CodEmpresa = ? AND h.T104Agno = ? AND h.T104NumeroDoc = ? AND h.T104Aplicacion = 'FACTURACIO' AND h.T104Fecha = ?
                AND COALESCE(h.T104Anulado, 'N') <> 'S' AND TRIM(m.T106Nit) = ? AND TRIM(m.T106CodSubTipoDoc) = ?
                AND ? IN (" . num_sql('m.T106ValorDebito') . ', ' . num_sql('m.T106ValorCredito') . ")
                AND h.T104CodTipoDoc IN (SELECT TRIM(T620CodTipoDocContab) FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620CodProceso = '4' AND T620TipoTransaccion = ?)");
        $st->execute([$company, $date->format('Y'), $num, $date->format('d/m/Y'), trim((string) $a['T626CodTercero']), $invoice,
            num_legacy(abs($value), 2), $company, $payment_prefix]);
        $types = $st->fetchAll(PDO::FETCH_COLUMN);
        $discount = (float) $a['T626TotalDescuentos'];
        if (!$types && $value > 0) {
            // Older entries omit the invoice number on the receivable line. Require a single receipt
            // and a single receivable line, backed by the cash movement for the same customer.
            $st = $bd->prepare("SELECT DISTINCT h.T104CodTipoDoc
                FROM T104DOCUMENTO h
                JOIN T620CONCEPTOCONTAB c ON c.T620CodEmpresa = h.T104CodEmpresa AND c.T620Agno = h.T104Agno
                    AND c.T620CodProceso = '4' AND c.T620TipoTransaccion = ? AND TRIM(c.T620CodTipoDocContab) = h.T104CodTipoDoc
                WHERE h.T104CodEmpresa = ? AND h.T104Agno = ? AND h.T104NumeroDoc = ? AND h.T104Fecha = ?
                    AND h.T104Aplicacion = 'FACTURACIO' AND COALESCE(h.T104Anulado, 'N') <> 'S'
                    AND (SELECT COUNT(*) FROM T626ABONO other
                        WHERE other.T626CodEmpresa = h.T104CodEmpresa AND other.T626NumAbono = h.T104NumeroDoc
                            AND other.T626Fecha = h.T104Fecha AND " . num_sql('other.T626Valor') . " <> 0
                            AND EXISTS (SELECT 1 FROM T620CONCEPTOCONTAB oc WHERE oc.T620CodEmpresa = h.T104CodEmpresa
                                AND oc.T620Agno = h.T104Agno AND oc.T620CodProceso = '4'
                                AND oc.T620TipoTransaccion = other.T626PrefijoAbono
                                AND TRIM(oc.T620CodTipoDocContab) = h.T104CodTipoDoc)) = 1
                    AND (SELECT COUNT(*) FROM T106MOVIMIENTO m WHERE m.T106CodEmpresa = h.T104CodEmpresa
                        AND m.T106Agno = h.T104Agno AND m.T106CodTipoDoc = h.T104CodTipoDoc
                        AND m.T106NumeroDoc = h.T104NumeroDoc AND TRIM(m.T106CodCta) = TRIM(c.T620Cuenta1)) = 1
                    AND EXISTS (SELECT 1 FROM T106MOVIMIENTO m WHERE m.T106CodEmpresa = h.T104CodEmpresa
                        AND m.T106Agno = h.T104Agno AND m.T106CodTipoDoc = h.T104CodTipoDoc AND m.T106NumeroDoc = h.T104NumeroDoc
                        AND TRIM(m.T106CodCta) = TRIM(c.T620Cuenta1) AND TRIM(m.T106Nit) = ?
                        AND TRIM(COALESCE(m.T106CodSubTipoDoc, '')) = '' AND "
                        . num_sql('m.T106ValorCredito') . " = CAST(? AS DECIMAL(20,4)))
                    AND EXISTS (SELECT 1 FROM T106MOVIMIENTO b WHERE b.T106CodEmpresa = h.T104CodEmpresa
                        AND b.T106Agno = h.T104Agno AND b.T106CodTipoDoc = h.T104CodTipoDoc AND b.T106NumeroDoc = h.T104NumeroDoc
                        AND TRIM(b.T106CodCta) IN (TRIM(c.T620Caja), TRIM(c.T620Banco)) AND TRIM(b.T106Nit) = ?
                        AND " . num_sql('b.T106ValorDebito') . " = CAST(? AS DECIMAL(20,4)))");
            $tax_id = trim((string) $a['T626CodTercero']);
            $st->execute([$payment_prefix, $company, $date->format('Y'), $num, $date->format('d/m/Y'),
                $tax_id, num_legacy($value + $discount, 2), $tax_id, num_legacy($value, 2)]);
            $types = $st->fetchAll(PDO::FETCH_COLUMN);
        }
        if (count($types) > 1) {
            return ['error' => 'No se pudo identificar el asiento del abono.'];
        }
        if ($types) {
            money_entry_void($bd, $company, $date->format('Y'), $types[0], $num);
        }
        $bd->prepare("UPDATE T626ABONO SET T626Valor = '0', T626TotalDescuentos = '0', T626Observacion = ? WHERE $where")
            ->execute([cancelled_note((string) $a['T626Observacion']), ...$key]);
        $bd->prepare('UPDATE T604FACTURA SET T604ValorPagado = ? WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?')
            ->execute([num_legacy(round((float) trim((string) $f['T604ValorPagado']) - $value - $discount, 2), 2), $company, $prefix, $invoice]);
        audit($bd, $user, "ANULADO ABONO $payment_prefix-$num FACTURA $prefix-$invoice");
        return ['aviso' => 'El abono quedó anulado.' . ($types ? '' : ' No se encontró su asiento: revise Contabilidad.')];
    }, 'No se pudo anular el abono.');
    return $r;
}
