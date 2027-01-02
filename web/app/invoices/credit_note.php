<?php
// SORI writes: a customer return on a sales invoice. It follows the previous program, checked against real data:
// the return is a type 6 document (T611 with lines in T612) that points to the invoice, the returned
// quantities go back to the stock totals and, when the company posts online, the accounting document
// debits the sales returns accounts and the tax, and credits the payment method.
// FILE: app/invoices/credit_note.php
declare(strict_types=1);

// SQL: what a return gives back to the customer: its total less the withholdings it undoes. $alias is the alias of the document table.
function return_net_sql(string $alias): string
{
    return '(ROUND(' . num_sql("$alias.T611ValorTtFactura") . ', 2) - ' . num_sql("$alias.T611ValorReteRenta") . ' - '
        . num_sql("$alias.T611ValorReteIVA") . ' - ' . num_sql("$alias.T611ValorReteICA") . ')';
}

// SQL: what has been returned of an invoice, as an amount. $alias is the alias of the invoice table.
function returned_sql(string $alias): string
{
    return '(SELECT ROUND(COALESCE(SUM(' . return_net_sql('h') . "), 0), 2) FROM T611DOCUMENTO h
             WHERE h.T611CodEmpresa = $alias.T604CodEmpresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
               AND h.T611Prefijo = $alias.T604Prefijo AND h.T611NumFactura = $alias.T604NumFactura)";
}

// The lines of an invoice with what is left to return of each item. Items are counted by code:
// the same item on two lines shares what was sold and returned.
function creditnote_lines(PDO $bd, string $company_id, string $doc_prefix, string $num): array
{
    $st = $bd->prepare(
        'SELECT d.T605Consecutivo AS linea_no, d.T605CodConcepto AS codigo_articulo, d.T605Cantidad AS cantidad, d.T605Valor AS valor, d.T605ValorIVA AS iva,
                d.T605PorcIVA AS tarifa, d.T605Descuento AS descuento, d.T605ValorCosto AS costo, TRIM(d.T605CodCentro) AS bodega,
                (SELECT c.T603Nombre FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.T605CodEmpresa AND c.T603Codigo = d.T605CodConcepto LIMIT 1) AS nombre,
                (SELECT c.T603Tipo FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.T605CodEmpresa AND c.T603Codigo = d.T605CodConcepto LIMIT 1) AS tipo,
                (SELECT COALESCE(SUM(' . num_sql('m.T612Cantidad') . "), 0) FROM T612MOVIMIENTO m
                   JOIN T611DOCUMENTO h ON h.T611CodEmpresa = m.T612CodEmpresa AND h.T611Agno = m.T612Agno
                        AND h.T611TipoTransaccion = m.T612TipoTransaccion AND h.T611NumeroDoc = m.T612NumeroDoc
                  WHERE h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S' AND h.T611CodEmpresa = d.T605CodEmpresa
                    AND h.T611Prefijo = d.T605Prefijo AND h.T611NumFactura = d.T605NumFactura AND m.T612CodArticulo = d.T605CodConcepto) AS devuelto,
                (SELECT COALESCE(SUM(" . num_sql('m.T612Cantidad') . "), 0) FROM T612MOVIMIENTO m
                   JOIN T611DOCUMENTO h ON h.T611CodEmpresa = m.T612CodEmpresa AND h.T611Agno = m.T612Agno
                        AND h.T611TipoTransaccion = m.T612TipoTransaccion AND h.T611NumeroDoc = m.T612NumeroDoc
                  WHERE h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S' AND h.T611CodEmpresa = d.T605CodEmpresa
                    AND h.T611Prefijo = d.T605Prefijo AND h.T611NumFactura = d.T605NumFactura AND m.T612CodArticulo = d.T605CodConcepto
                    AND " . num_sql('m.T612ValorVenta') . " = " . num_sql('d.T605Valor') . "
                    AND COALESCE(NULLIF(TRIM(m.T612CodCentro), ''), '00') = COALESCE(NULLIF(TRIM(d.T605CodCentro), ''), '00')) AS devuelto_grupo
         FROM T605FACTURADETALLE d WHERE d.T605CodEmpresa = ? AND d.T605Prefijo = ? AND d.T605NumFactura = ?
         ORDER BY CAST(d.T605Consecutivo AS UNSIGNED)"
    );
    $st->execute([$company_id, $doc_prefix, $num]);
    return $st->fetchAll();
}

// Accounting document of a return. The setup row is chosen by year, accounting group and the return
// prefix (process 1, transaction 6). The debit side is the sales returns account and the tax of each rate;
// the credit side is the payment method, with the return number on the line. The cost of the returned
// units goes back from the cost account to inventory, with the accounts the sale of that prefix used.
// $withheld maps the withholding column of the setup row to the amount the return undoes.
function creditnote_post(PDO $bd, string $company_id, string $doc_prefix, array $f, array $lines, string $num, string $payment, bool $credit, DateTimeImmutable $d, float $return_total, ?array $bonus_refund = null, ?array $balance = null, array $withheld = []): void
{
    $year = $d->format('Y');
    $date = $d->format('d/m/Y');
    $group = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $registry_row = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '1' AND T620TipoTransaccion = '6' LIMIT 1");
    $sale_row = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '0' AND T620TipoTransaccion = ? LIMIT 1");
    $costs = [];     // [debit account of the sale, credit account of the sale] => amount
    $debits = [];
    $base_accounts = [];
    $document_type = null;
    $credit_account = null;
    $withheld = array_filter($withheld);
    $withholding_row = [];
    foreach ($lines as $n => $l) {
        $group->execute([$company_id, $l['codigo_articulo']]);
        $g = $group->fetchColumn();
        if ($g === false) {
            throw new DocError(str_replace('{n}', (string) ($n + 1), 'El ítem {n} no tiene grupo contable.'));
        }
        $registry_row->execute([$company_id, $year, $g]);
        $c = $registry_row->fetch();
        if (!$c) {
            throw new DocError('No hay configuración contable para la devolución de este grupo.');
        }
        $td = trim((string) $c['T620CodTipoDocContab']);
        if ($td === '' || ($document_type !== null && $document_type !== $td)) {
            throw new DocError('Los ítems usan tipos de documento contable distintos.');
        }
        $document_type = $td;
        $idx = null;
        for ($k = 1; $k <= 4; $k++) {
            if (trim((string) $c["T620Cuenta$k"]) !== '' && abs((float) $c["T620PorcIVA$k"] - $l['tarifa']) < 0.01) {
                $idx = $k;
                break;
            }
        }
        // A rate the return setup lacks: the usual returns account, and the tax account the sale used
        $return_account = $idx === null ? '' : trim((string) $c["T620Cuenta$idx"]);
        $tax_account = $idx === null ? '' : trim((string) $c["T620CuentaImp$idx"]);
        if ($idx === null) {
            $sale_row->execute([$company_id, $year, $g, $doc_prefix]);
            $sold_row = $sale_row->fetch() ?: [];
            [$idx, $tax_account] = ($sold_row ? vat_slot($bd, $company_id, $year, $sold_row, (float) $l['tarifa']) : null) ?? [null, ''];
            $top_rate = -1.0;
            for ($k = 1; $k <= 4; $k++) {
                if (trim((string) $c["T620Cuenta$k"]) !== '' && (float) $c["T620PorcIVA$k"] > $top_rate) {
                    $top_rate = (float) $c["T620PorcIVA$k"];
                    $return_account = trim((string) $c["T620Cuenta$k"]);
                }
            }
        }
        if ($idx === null || $return_account === '') {
            throw new DocError(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
        }
        $cost = $l['cantidad'] * $l['costo'];
        if ($cost > 0 || $withheld) {
            $sale_row->execute([$company_id, $year, $g, $doc_prefix]);
            $s = $sale_row->fetch();
            $withholding_row = $s ?: [];
        }
        if ($cost > 0) {
            $pair = null;
            $sold_slot = $s ? vat_slot($bd, $company_id, $year, $s, (float) $l['tarifa']) : null;
            if ($sold_slot !== null) {
                $suffix = $sold_slot[0] === 1 ? '' : (string) ($sold_slot[0] - 1);
                $pair = [trim((string) $s["T620CostoDeb$suffix"]), trim((string) $s["T620CostoCred$suffix"])];
            }
            if ($pair === null || $pair[0] === '' || $pair[1] === '') {
                throw new DocError(str_replace('{n}', (string) ($n + 1), 'No hay cuenta de costo para el ítem {n}.'));
            }
            $costs[$pair[0] . '|' . $pair[1]] = ($costs[$pair[0] . '|' . $pair[1]] ?? 0.0) + $cost;
        }
        $acct = $return_account;
        $debits[$acct] = ($debits[$acct] ?? 0.0) + $l['cantidad'] * $l['base'] - $l['desc'];
        $base_accounts[$acct] = true;
        if ($l['iva_asiento'] > 0) {
            if ($tax_account === '') {
                throw new DocError(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
            }
            $debits[$tax_account] = ($debits[$tax_account] ?? 0.0) + $l['iva_asiento'];
        }
        // The account that returns the money: credit, card or cash
        $col = $credit ? 'T620Credito' : ($payment === PAY_BANK ? 'T620Banco' : ($payment === PAY_CASH ? 'T620Caja' : null));
        $account = $col === null ? '' : trim((string) $c[$col]);
        if ($bonus_refund === null && $balance === null && ($account === '' || ($credit_account !== null && $credit_account !== $account))) {
            throw new DocError('La forma de pago no tiene una cuenta contable verificada.');
        }
        $credit_account = $account;
    }
    $entry_lines = [];
    $total = 0.0;
    foreach ($debits as $acct => $value) {
        $r = round($value, 2);
        if ($r != 0) {
            $entry_lines[] = [$acct, $r, 0.0, ' ', ' '];
            $total += $r;
        }
    }
    $expected = $return_total;
    if (!$entry_lines && $expected > 0) {
        if ($expected > 1.00) {
            throw new DocError('El asiento de devolución difiere del valor pagado en la factura.');
        }
        // A fractional last return may need to post the residual cent even if every account rounded to zero.
        $entry_lines[] = [array_key_first($base_accounts), $expected, 0.0, ' ', ' '];
        $total = $expected;
    }
    if ($entry_lines) {
        $adjustment = round($expected - $total, 2);
        if ($adjustment !== 0.0) {
            // Settle rounding on a return base account, preserving the VAT lines.
            $adjusted = false;
            foreach ($entry_lines as &$entry) {
                if (isset($base_accounts[$entry[0]]) && $entry[1] + $adjustment >= 0 && abs($adjustment) <= 1.00) {
                    $entry[1] = round($entry[1] + $adjustment, 2);
                    $adjusted = true;
                    break;
                }
            }
            unset($entry);
            if (!$adjusted) {
                throw new DocError('El asiento de devolución difiere del valor pagado en la factura.');
            }
            $total = round($total + $adjustment, 2);
        }
    }
    $withheld_total = 0.0;
    foreach ($entry_lines ? $withheld : [] as $column => $value) {
        $withholding_account = trim((string) ($withholding_row[$column] ?? ''));
        if ($withholding_account === '') {
            throw new DocError('No hay cuenta de retención configurada para el prefijo.');
        }
        $withholding_lines[] = [$withholding_account, 0.0, $value, ' ', ' '];
        $withheld_total += $value;
    }
    $given_back = round($total - $withheld_total, 2);
    if ($bonus_refund !== null) {
        if ($bonus_refund['importe'] > 0) {
            $entry_lines[] = [$bonus_refund['cuentas']['bono'], 0.0, $bonus_refund['importe'], $bonus_refund['numero'], $num];
        }
        if ($bonus_refund['restante'] > 0) {
            $entry_lines[] = [$bonus_refund['cuentas']['dinero'], 0.0, $bonus_refund['restante'], ' ', $num];
        }
    } elseif ($entry_lines && $balance !== null) {
        // The money stays with the business, owed to the customer
        $entry_lines[] = [$balance['cuenta'], 0.0, $given_back, $balance['bono'], $num];
    } elseif ($entry_lines && $given_back > 0) {
        $entry_lines[] = [$credit_account, 0.0, $given_back, ' ', $num];
    }
    array_push($entry_lines, ...($withholding_lines ?? []));
    foreach ($costs as $pair => $value) {
        [$cost_account, $inventory_account] = explode('|', $pair);
        $r = round($value, 2);
        if ($r != 0) {
            $entry_lines[] = [$inventory_account, $r, 0.0, ' ', ' '];
            $entry_lines[] = [$cost_account, 0.0, $r, ' ', ' '];
        }
    }
    if (!$entry_lines) {
        return;
    }

    $rows = [];
    foreach ($entry_lines as $l) {
        $rows[] = ['cta' => $l[0], 'debit' => num_legacy((float) $l[1], 2), 'credit' => num_legacy((float) $l[2], 2), 'nit' => $f['tercero'], 'ref' => $l[3], 'sub' => $l[4]];
    }
    post_document($bd, $company_id, $year, $document_type, $num, $date, 'FACTURACIO', ' ', ' ', $rows);
}

// Payment code of the vouchers when a return can stay as a balance for this customer, else null.
// It takes a registered customer other than the walk-in one of the point of sale.
function creditnote_balance_code(PDO $bd, string $company_id, string $customer): ?string
{
    // It creates a voucher, so it takes the same permission as issuing one, and the generic final consumer has no balance
    if (!perm('bonos', 'grabar') || $customer === '222222222222' || expense_one($bd, "SELECT 1 FROM T13TERCEROPORTIPO WHERE T13CodEmpresa = ? AND T13Nit = ? AND T13CodTipoTer = '1'",
        [$company_id, $customer]) === null) {
        return null;
    }
    if (extra_enabled('pos') && expense_one($bd, 'SELECT 1 FROM SORI_POS_CONFIG WHERE Empresa = ? AND Tercero = ?', [$company_id, $customer]) !== null) {
        return null;
    }
    $codes = $bd->query('SELECT T616Codigo FROM T616TIPOFORMAPAGO WHERE T616Codigo IN ' . bonus_payment_codes_sql()
        . " AND T616Cartera = 'N' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    return count($codes) === 1 ? (string) $codes[0] : null;
}

// Save a customer return. One transaction: if anything fails, nothing is saved.
// $entrada['cantidad'] maps the invoice line number to the returned quantity.
// Returns ['claves' => [...], 'aviso' => text]
function creditnote_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $audit_user = $typed_by;
    $typed_by = substr($typed_by, 0, 20);
    $doc_prefix = field($input['prefijo'] ?? '');
    $invoice_num = field($input['numero'] ?? '');
    $payment = field($input['pago'] ?? '');
    $date = field($input['fecha'] ?? '');
    $quantities = $input['cantidad'] ?? null;
    if (!is_array($quantities)) {
        return ['error' => 'Indique la cantidad de al menos un ítem.'];
    }
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $date);
    if ($d === false || $d->format('d/m/Y') !== $date) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    // 'saldo' keeps the value as a voucher for the customer instead of giving money back
    $keep_balance = $payment === 'saldo';
    if ($keep_balance) {
        $payment = (string) $bd->query('SELECT T616Codigo FROM T616TIPOFORMAPAGO WHERE T616Codigo IN ' . bonus_payment_codes_sql()
            . " AND T616Cartera = 'N' LIMIT 1")->fetchColumn();
    }
    $st = $bd->prepare('SELECT T616DiasInc, T616Cartera FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?');
    $st->execute([$payment]);
    $payment_row = $st->fetch();
    if ($payment === '' || !$payment_row) {
        return ['error' => 'Forma de pago no válida.'];
    }
    $st = $bd->prepare('SELECT T10ContabilidadBloque FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $online = ($st->fetchColumn() ?: 'N') !== 'S';

    $send_error = invoice_send_check($bd, $company_id, $doc_prefix, $invoice_num);
    if ($send_error !== null) {
        return ['error' => $send_error];
    }
    $lock = number_lock($bd, 'devolucion_enlace', $company_id, '6');
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo; si sigue igual, avise al administrador.'];
    }
    try {
        $pos_enabled = extra_enabled('pos');
        if ($pos_enabled) {
            // Drawer totals must see writes committed before we acquired the shift lock.
            $bd->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        $bd->beginTransaction();
        periods_lock($bd, $company_id);
        $bonus_payments = bonus_payment_codes_sql();
        $st = $bd->prepare("SELECT T604CUFE, T604Vendedor, T604Retencion, T604ReteIVA, T604ReteICA, T604Total, T604Fecha,
            T604CodTercero, T604CodFormaPago, T604TotalFormaPago1, T604TotalFormaPago2, T604NumAbono1, T604NumAbono2,
            T604CodFormaPago IN $bonus_payments AS bono_primario,
            (T604CodFormaPago IN $bonus_payments OR T604CodFormaPago2 IN $bonus_payments) AS paga_bono
            FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? FOR UPDATE");
        $st->execute([$company_id, $doc_prefix, $invoice_num]);
        $header_row = $st->fetch();
        $f = $header_row ? payment_invoice($bd, $company_id, $doc_prefix, $invoice_num) : null;
        if ($f === null) {
            $bd->rollBack();
            return ['error' => 'Factura no encontrada.'];
        }
        if ($f['anulado_flag'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La factura está anulada.'];
        }
        $account = $keep_balance ? customer_balance_account($bd, $company_id, $d->format('Y')) : null;
        if ($keep_balance && ($f['credito'] === 'S' || !empty($header_row['paga_bono']) || !$online
            || creditnote_balance_code($bd, $company_id, (string) $header_row['T604CodTercero']) === null
            || $account === null)) {
            $bd->rollBack();
            return ['error' => 'No se puede dejar saldo a favor: se necesita un cliente registrado, una venta pagada, '
                . 'contabilización en línea, permiso para crear bonos y una subcuenta de ' . CUSTOMER_BALANCE_ACCOUNT . '.'];
        }
        // A return of a credit invoice lowers the debt, whatever the form sent
        if ($f['credito'] === 'S') {
            $payment = $f['pago_codigo'];
            $st = $bd->prepare('SELECT T616DiasInc, T616Cartera FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?');
            $st->execute([$payment]);
            $payment_row = $st->fetch();
        } elseif ($payment_row['T616Cartera'] === 'S' && empty($header_row['paga_bono'])) {
            $bd->rollBack();
            return ['error' => 'La factura ya está pagada: elija el medio con el que devuelve el dinero, o deje saldo a favor.'];
        }
        if (trim((string) $header_row['T604CUFE']) !== '') {
            $bd->rollBack();
            return ['error' => 'La factura se envió electrónicamente: su devolución es una nota crédito electrónica, que Sori aún no genera.'];
        }
        $document_date = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $f['fecha']));
        if ($document_date !== false && $d < $document_date) {
            $bd->rollBack();
            return ['error' => 'La fecha de la devolución es anterior a la de la factura.'];
        }
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }

        // What was returned, line by line. An item cannot be returned beyond what was sold and not yet returned.
        $remaining = [];
        $invoice_lines = creditnote_lines($bd, $company_id, $doc_prefix, $invoice_num);
        foreach ($invoice_lines as $l) {
            $remaining[$l['codigo_articulo']] = ($remaining[$l['codigo_articulo']] ?? 0.0) + (float) $l['cantidad'];
        }
        foreach ($invoice_lines as $l) {
            if (isset($remaining[$l['codigo_articulo'] . '#dev'])) {
                continue;
            }
            $remaining[$l['codigo_articulo'] . '#dev'] = (float) $l['devuelto'];
            $remaining[$l['codigo_articulo']] -= (float) $l['devuelto'];
        }
        // Older invoices can carry one item at two prices: what is left is also counted at each price and warehouse
        $price_key = static fn($code, $price, $warehouse): string => trim((string) $code) . '|' . number_format((float) $price, 4, '.', '')
            . '|' . (trim((string) $warehouse) === '' ? '00' : trim((string) $warehouse));
        $at_price = [];
        // Sold quantity, VAT and discount of each price group: a discounted group is returned at its average
        $sold = [];
        $invoice_base = 0.0;
        $invoice_vat = 0.0;
        foreach ($invoice_lines as $l) {
            $k = $price_key($l['codigo_articulo'], $l['valor'], $l['bodega']);
            $at_price[$k] = ($at_price[$k] ?? 0.0) + (float) $l['cantidad'];
            $sold[$k] ??= ['cantidad' => 0.0, 'iva' => 0.0, 'desc' => 0.0];
            $sold[$k]['cantidad'] += (float) $l['cantidad'];
            $sold[$k]['iva'] += (float) $l['iva'];
            $sold[$k]['desc'] += max(0.0, (float) $l['descuento']);
            $invoice_base += (float) $l['cantidad'] * (float) $l['valor'] - (float) $l['descuento'];
            $invoice_vat += (float) $l['iva'];
        }
        $returned_vat = [];
        $st = $bd->prepare("SELECT m.T612CodArticulo AS codigo_articulo, m.T612ValorVenta AS valor, m.T612Cantidad AS cantidad, m.T612CodCentro AS bodega,
                m.T612ValorIVA AS iva, m.T612PorcIVA AS tarifa FROM T612MOVIMIENTO m
            JOIN T611DOCUMENTO h ON h.T611CodEmpresa = m.T612CodEmpresa AND h.T611Agno = m.T612Agno
                 AND h.T611TipoTransaccion = m.T612TipoTransaccion AND h.T611NumeroDoc = m.T612NumeroDoc
            WHERE h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S' AND h.T611CodEmpresa = ? AND h.T611Prefijo = ? AND h.T611NumFactura = ?");
        $st->execute([$company_id, $doc_prefix, $invoice_num]);
        foreach ($st->fetchAll() as $r) {
            $k = $price_key($r['codigo_articulo'], $r['valor'], $r['bodega']);
            $tax_rate = (string) (float) $r['tarifa'];
            $returned_vat[$tax_rate] = ($returned_vat[$tax_rate] ?? 0.0) + (float) $r['iva'];
            if (isset($at_price[$k])) {
                $at_price[$k] -= (float) $r['cantidad'];
            }
        }
        $lines = [];
        foreach ($invoice_lines as $n => $l) {
            $c = field($quantities[trim((string) $l['linea_no'])] ?? '');
            $quantity = return_quantity($c);
            if ($quantity === 0.0) {
                continue;
            }
            if ($quantity === null || $quantity > 99999) {
                $bd->rollBack();
                return ['error' => str_replace('{n}', (string) ($n + 1), 'Cantidad no válida en el ítem {n}.')];
            }
            $remaining[$l['codigo_articulo']] -= $quantity;
            $k = $price_key($l['codigo_articulo'], $l['valor'], $l['bodega']);
            $at_price[$k] -= $quantity;
            if ($remaining[$l['codigo_articulo']] < -0.0001 || $at_price[$k] < -0.0001) {
                $bd->rollBack();
                return ['error' => str_replace('{n}', (string) ($n + 1), 'La cantidad del ítem {n} supera lo que se vendió y no se ha devuelto.')];
            }
            $base = (float) $l['valor'];
            $rate = (float) $l['tarifa'];
            $lines[] = [
                'linea_no' => trim((string) $l['linea_no']), 'codigo_articulo' => $l['codigo_articulo'], 'cantidad' => $quantity, 'base' => $base, 'tarifa' => $rate,
                'iva' => round($sold[$k]['desc'] > 0 ? $sold[$k]['iva'] * $quantity / $sold[$k]['cantidad'] : (float) $l['iva'] * $quantity / (float) $l['cantidad'], 6),
                'desc' => round($sold[$k]['desc'] * $quantity / $sold[$k]['cantidad'], 4),
                'costo' => max(0.0, (float) $l['costo']), 'bodega' => $l['bodega'] === '' ? '00' : $l['bodega'], 'tipo' => trim((string) $l['tipo']),
            ];
        }
        if (!$lines) {
            $bd->rollBack();
            return ['error' => 'Indique la cantidad de al menos un ítem.'];
        }
        $base_total = 0.0;
        $vat_total = 0.0;
        $discount_total = 0.0;
        // The tax booked by each return rounds the running total, so returning everything takes back the invoice's tax
        $vat_booked = 0.0;
        foreach ($lines as $i => $l) {
            $base_total += $l['cantidad'] * $l['base'];
            $discount_total += $l['desc'];
            $vat_total += $l['iva'];
            $tax_rate = (string) (float) $l['tarifa'];
            $before = $returned_vat[$tax_rate] ?? 0.0;
            $returned_vat[$tax_rate] = $before + $l['iva'];
            $lines[$i]['iva_asiento'] = round(round($returned_vat[$tax_rate], 2) - round($before, 2), 2);
            $vat_booked += $lines[$i]['iva_asiento'];
        }

        // Each return is paid to cents. The last one reconciles the invoice's remaining value.
        $fully_returned = true;
        foreach ($invoice_lines as $item) {
            if ($remaining[$item['codigo_articulo']] > 0.0001) {
                $fully_returned = false;
                break;
            }
        }
        $sum = static fn(string $column): string => 'COALESCE(SUM(' . num_sql($column) . '), 0)';
        $st = $bd->prepare('SELECT COALESCE(SUM(ROUND(' . num_sql('T611ValorTtFactura') . ', 2)), 0) AS total, ' . $sum('T611ValorReteRenta') . ' AS renta, '
            . $sum('T611ValorReteIVA') . ' AS iva, ' . $sum('T611ValorReteICA') . " AS ica
            FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = '6'
            AND COALESCE(T611Anular, 'N') <> 'S' AND T611Prefijo = ? AND T611NumFactura = ?");
        $st->execute([$company_id, $doc_prefix, $invoice_num]);
        $returned = $st->fetch();
        $remaining_value = max(0.0, round((float) $f['total'] - (float) $returned['total'], 2));
        $return_total = $fully_returned ? $remaining_value : min($remaining_value, round($base_total + $vat_total - $discount_total + HALF_CENT, 2));

        // The return undoes the same share of each withholding, up to what is left of it
        $withheld = [];
        $withheld_left = $return_total;
        foreach (['renta' => ['T604Retencion', $base_total - $discount_total, $invoice_base], 'iva' => ['T604ReteIVA', $vat_total, $invoice_vat],
            'ica' => ['T604ReteICA', $base_total - $discount_total, $invoice_base]] as $kind => [$column, $part, $whole]) {
            $amount = (float) trim((string) $header_row[$column]);
            $left = max(0.0, round($amount - (float) $returned[$kind], 2));
            $withheld[$kind] = min($withheld_left, $fully_returned ? $left : min($left, $whole > 0 ? round($amount * $part / $whole, 2) : 0.0));
            $withheld_left = round($withheld_left - $withheld[$kind], 2);
        }

        $bonus_refund = null;
        if (!empty($header_row['paga_bono'])) {
            if (!perm('bonos') || !$online) {
                throw new DocError('El reintegro exige acceso a bonos y contabilización en línea.');
            }
            $bonus_refund = bonus_invoice_refund($bd, $company_id, $doc_prefix, $invoice_num, $header_row, $d, $return_total);
            $payment = $bonus_refund['pago'];
            $return_total = $bonus_refund['total'];
        }

        // Number: the next of the type, after the type counter and the highest document
        charge_request_once($bd, field($input['solicitud'] ?? ''));
        $num = number_bytype($bd, $company_id, '6');
        $year = $d->format('Y');
        $due = $bonus_refund === null ? $d->modify('+' . (int) $payment_row['T616DiasInc'] . ' days')->format('d/m/Y') : $date;

        $header = [
            'T611CodEmpresa' => $company_id, 'T611Agno' => $year, 'T611TipoTransaccion' => '6', 'T611NumeroDoc' => $num, 'T611Fecha' => $date,
            'T611CodProveedor' => $f['tercero'], 'T611ValorBase' => num_legacy($base_total, 4), 'T611ValorIVA' => num_legacy($vat_booked, 2),
            'T611ValorDescuento' => num_legacy($discount_total, 2), 'T611ValorTtFactura' => num_legacy($return_total, 2), 'T611FormaPago' => $payment,
            'T611FechaVence' => $due, 'T611Concepto' => ' ', 'T611Prefijo' => $doc_prefix, 'T611NumFactura' => $invoice_num, 'T611Anular' => 'N',
            'T611FechaPago' => ' ', 'T611ValorReteRenta' => num_legacy($withheld['renta'], 2), 'T611ValorReteIVA' => num_legacy($withheld['iva'], 2), 'T611ValorReteICA' => num_legacy($withheld['ica'], 2), 'T611PorcRenta' => '0',
            'T611PorcIVA' => '0', 'T611PorcICA' => '0', 'T611Consecutivo' => ' ', 'T611Digita' => $typed_by, 'T611Impresa' => 'N',
            'T611OtroDescuento' => '0', 'T611Hora' => date('H:i'), 'T611FechaDevol' => ' ', 'T611Obra' => ' ',
            'T611Vendedor' => trim((string) $header_row['T604Vendedor']) === '' ? ' ' : trim((string) $header_row['T604Vendedor']), 'T611Conductor' => ' ',
            'T611PorcOtro' => '0', 'T611CUFE' => ' ', 'T611PdfCufe' => ' ', 'T611PorcAUIAdmon' => '0', 'T611AUIAdmon' => '0',
            'T611PorcAUIImprevisto' => '0', 'T611AUIImprevisto' => '0', 'T611PorcAUIUtilidad' => '0', 'T611AUIUtilidad' => '0',
            'T611PorcAUIIVA' => '0', 'T611AUIIVA' => '0', 'T611DescuentoCom' => '0', 'T611Moneda' => 'COP',
        ];
        // Cash given back for a POS sale leaves the drawer of the open shift of whoever registers it
        $pos_shift = null;
        $cash = round((float) $header['T611ValorTtFactura'] - (float) ($bonus_refund['importe'] ?? 0), 2);
        if ($pos_enabled && $payment === PAY_CASH && $cash > 0) {
            $st = $bd->prepare('SELECT COUNT(*) FROM SORI_POS_PAGO WHERE Empresa = ? AND Prefijo = ? AND Factura = ?');
            $st->execute([$company_id, $doc_prefix, $invoice_num]);
            if ((int) $st->fetchColumn() > 0) {
                $st = $bd->prepare("SELECT Numero, Base FROM SORI_POS_TURNO WHERE Empresa = ? AND Cajero = ? AND Estado = 'A' LIMIT 1 FOR UPDATE");
                $st->execute([$company_id, $typed_by]);
                $shift = $st->fetch();
                if (!$shift) {
                    throw new DocError('La devolución en efectivo de una venta del POS exige un turno abierto.');
                }
                $expected = pos_shift_expected($bd, $shift);
                if ($cash > $expected + 0.005) {
                    throw new DocError('La devolución supera el efectivo del cajón: ' . num_format($expected, 2) . '.');
                }
                $pos_shift = $shift['Numero'];
            }
        }
        $bd->prepare('INSERT INTO T611DOCUMENTO (' . implode(', ', array_keys($header)) . ') VALUES (' . implode(', ', array_fill(0, count($header), '?')) . ')')
            ->execute(array_values($header));
        if ($pos_shift !== null) {
            $bd->prepare('INSERT INTO SORI_POS_DEVOLUCION (Empresa, Agno, Numero, Turno) VALUES (?, ?, ?, ?)')->execute([$company_id, $year, $num, $pos_shift]);
        }

        foreach ($lines as $i => $l) {
            $mov = [
                'T612CodEmpresa' => $company_id, 'T612Agno' => $year, 'T612TipoTransaccion' => '6', 'T612NumeroDoc' => $num, 'T612CodArticulo' => $l['codigo_articulo'],
                'T612Cantidad' => num_legacy($l['cantidad'], 4), 'T612ValorArticulo' => num_legacy($l['costo'], 4), 'T612ValorDescuento' => num_legacy($l['desc'], 4),
                'T612ValorIVA' => num_legacy($l['iva'], 6), 'T612SubCodConcepto' => ' ', 'T612Consecutivo' => (string) ($i + 1),
                'T612CodCentro' => $l['bodega'], 'T612PorcIVA' => num_legacy($l['tarifa'], 2), 'T612Digita' => $typed_by,
                'T612ValorVenta' => num_legacy($l['base'], 4), 'T612CodMetro2' => ' ', 'T612NumMetro2' => ' ', 'T612ValorFlete' => '0',
                'T612ValorVentaAct' => '0', 'T612FechaVence' => '01/01/1900', 'T612Lote' => ' ', 'T612ValorBaseCafe' => '0',
                'T612BonificaCafe' => '0', 'T612PorcTara' => '0', 'T612PorcFR' => '0', 'T612PorcHumedad' => '0', 'T612PorcKgBruto' => '0',
                'T612BrocaBase' => '0', 'T612Broca' => '0', 'T612HumedBase' => '0', 'T612BaseFR' => '0', 'T612PorcIVA2' => '0', 'T612ValorIVA2' => '0',
            ];
            $bd->prepare('INSERT INTO T612MOVIMIENTO (' . implode(', ', array_keys($mov)) . ') VALUES (' . implode(', ', array_fill(0, count($mov), '?')) . ')')
                ->execute(array_values($mov));
        }

        stock_in($bd, $company_id, $lines);
        exit_average($bd, $company_id, array_filter($lines, static fn(array $l): bool => trim((string) $l['tipo']) === '1'));
        $notice = null;
        $balance = null;
        if ($keep_balance) {
            // A locking read: the company lock is held, but this transaction may have an older snapshot
            $balance_bonus = (string) (1 + (int) expense_one($bd, 'SELECT MAX(CAST(T709Numero AS UNSIGNED)) FROM T709BONO WHERE T709CodEmpresa = ? FOR UPDATE', [$company_id]));
            if (strlen($balance_bonus) > 5) {
                throw new DocError('Se agotó la numeración de bonos.');
            }
            $value = round($return_total - array_sum($withheld), 2);
            $bd->prepare("INSERT INTO T709BONO (T709CodEmpresa,T709Numero,T709Fecha,T709Hora,T709Tipo,T709Valor,T709Usuario,T709CodCliente)
                VALUES (?,?,?,?,'PREPAGADO',?,?,?)")->execute([$company_id, $balance_bonus, $date, date('H:i:s'), num_legacy($value, 2), $typed_by, $f['tercero']]);
            $bd->prepare('INSERT INTO SORI_BONOSALDO (Empresa, Bono, Agno, Devolucion, Cuenta) VALUES (?,?,?,?,?)')
                ->execute([$company_id, $balance_bonus, $year, $num, $account]);
            $balance = ['bono' => $balance_bonus, 'cuenta' => $account];
            $notice = 'La devolución quedó registrada. Se creó el bono ' . $balance_bonus . ' por ' . num_format($value, 2) . ' a favor de ' . $f['nombre'] . '.';
        }
        // A sale saved with no entry is returned with no entry
        if ($online && $bonus_refund === null && $balance === null
            && !posting_setup($bd, $company_id, $document_date === false ? $year : $document_date->format('Y'), '0', $doc_prefix, array_column($lines, 'codigo_articulo'))) {
            $notice = 'La devolución se guardó sin asiento: el prefijo de la factura no tiene configuración contable para estos artículos.';
        } elseif ($online) {
            creditnote_post($bd, $company_id, $doc_prefix, $f, $lines, $num, $payment, $payment_row['T616Cartera'] === 'S', $d, $return_total, $bonus_refund, $balance,
                ['T620ReteRenta' => $withheld['renta'], 'T620ReteIVA' => $withheld['iva'], 'T620ReteICA' => $withheld['ica']]);
        }
        if ($bonus_refund !== null) {
            $bd->prepare('INSERT INTO SORI_BONOREINTEGRO (Empresa, Agno, Numero, Bono, Importe) VALUES (?,?,?,?,?)')
                ->execute([$company_id, $year, $num, $bonus_refund['numero'], num_legacy($bonus_refund['importe'], 2)]);
        }
        require_once __DIR__ . '/../extras/service/commission.php';
        svctech_credit_adjustments($bd, $company_id, $doc_prefix, $invoice_num, $year, $num, $d->format('Y-m-d'), $lines);
        audit($bd, $audit_user, 'DEVOLUCION CLIENTE ' . $num . ' FACTURA ' . $doc_prefix . '-' . $invoice_num);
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
        error_log('ERROR: [1/2] return not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la devolución.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $year, 'k2' => '6', 'k3' => $num], 'aviso' => $notice];
}

// Add the returned quantity to the stock entries of each warehouse item
function stock_in(PDO $bd, string $company_id, array $lines): void
{
    stock_move($bd, $company_id, $lines, 'in');
}

// Units and value of an item in the other warehouses. A warehouse without units or without value does not count.
function stock_elsewhere(PDO $bd, string $company_id, string $item, string $center): array
{
    $st = $bd->prepare('SELECT ' . num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida') . ' AS quantity, '
        . num_sql('T637TotalEntrada') . ' - ' . num_sql('T637TotalSalida') . ' AS amount
        FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro <> ? FOR UPDATE');
    $st->execute([$company_id, $item, $center]);
    $rows = array_filter($st->fetchAll(), static fn(array $r): bool => round((float) $r['quantity'], 4) > 0 && (float) $r['amount'] > 0);
    return ['quantity' => (float) array_sum(array_column($rows, 'quantity')), 'amount' => (float) array_sum(array_column($rows, 'amount'))];
}

// After goods leave by undoing a purchase or come back from a sale: the average is what the remaining stock of all warehouses is worth, per unit.
// With no stock or no value left, the previous average stays.
function exit_average(PDO $bd, string $company_id, array $lines): void
{
    $totals = $bd->prepare('SELECT ' . num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida') . ' AS quantity, '
        . num_sql('T637TotalEntrada') . ' - ' . num_sql('T637TotalSalida') . ' AS amount
        FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
    $save = $bd->prepare('UPDATE T603CONCEPTO SET T603CostoPromedio = ? WHERE T603CodEmpresa = ? AND T603Codigo = ?');
    foreach ($lines as $l) {
        $center = $l['bodega'] === '' ? '00' : $l['bodega'];
        $totals->execute([$company_id, $l['codigo_articulo'], $center]);
        $r = $totals->fetch();
        $others = stock_elsewhere($bd, $company_id, $l['codigo_articulo'], $center);
        $quantity = max(0.0, (float) ($r['quantity'] ?? 0)) + $others['quantity'];
        $amount = max(0.0, (float) ($r['amount'] ?? 0)) + $others['amount'];
        if (round($quantity, 4) > 0 && $amount > 0) {
            $save->execute([num_legacy(round($amount / $quantity, 2), 2), $company_id, $l['codigo_articulo']]);
        }
    }
}

// Average cost of an item in all its warehouses after its entry is in the totals; null keeps the current one.
// With no stock in the warehouse before the entry, the entry sets the value of what is left there.
function entry_average(PDO $bd, string $company_id, array $lines, array $line): ?float
{
    $entered = 0.0;
    $entered_value = 0.0;
    foreach ($lines as $l) {
        if (trim((string) $l['tipo']) === '1' && $l['codigo_articulo'] === $line['codigo_articulo'] && $l['bodega'] === $line['bodega']) {
            $entered += (float) $l['cantidad'];
            $entered_value += (float) ($l['base_neta'] ?? (float) $l['cantidad'] * (float) $l['costo']);
        }
    }
    $key = [$company_id, $line['codigo_articulo'], $line['bodega']];
    $st = $bd->prepare('SELECT ' . num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida') . ' AS quantity, '
        . num_sql('T637TotalEntrada') . ' - ' . num_sql('T637TotalSalida') . ' AS amount, ' . num_sql('T637TotalSalida') . ' AS out_amount
        FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
    $st->execute($key);
    $totals = $st->fetch();
    if (!$totals || $entered <= 0) {
        return null;
    }
    $quantity = (float) $totals['quantity'];
    $others = stock_elsewhere($bd, $company_id, $line['codigo_articulo'], $line['bodega']);
    if (round($quantity - $entered, 4) > 0) {
        return round(((float) $totals['amount'] + $others['amount']) / ($quantity + $others['quantity']), 2);
    }
    $cost = $entered_value / $entered;
    if (round($quantity, 4) > 0) {
        $bd->prepare('UPDATE T637TOTALES SET T637TotalEntrada = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?')
            ->execute([num_legacy((float) $totals['out_amount'] + $quantity * $cost, 4), ...$key]);
        return round(($quantity * $cost + $others['amount']) / ($quantity + $others['quantity']), 2);
    }
    return $others['quantity'] > 0 ? null : round($cost, 2);
}
