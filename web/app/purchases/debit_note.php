<?php
// SORI writes: a return of goods to a supplier. It follows the previous program, checked against real data:
// the return is a type 3 document (T611 with lines in T612) that points to the purchase by its type and number,
// the returned quantities leave the stock totals and, when the company posts online, the accounting document
// credits the stock accounts and the tax, and debits the payment method, minus the returned withholding.
// FILE: app/purchases/debit_note.php
declare(strict_types=1);

const TYPE_DEBITNOTE = '3';

// A purchase with its supplier and what was already returned. Null if it does not exist.
function purchase_doc(PDO $bd, string $company_id, string $type, string $num, string $year = ''): ?array
{
    $st = $bd->prepare(
        "SELECT h.T611Agno AS documento_anio, h.T611TipoTransaccion AS tipo, h.T611NumeroDoc AS numero, h.T611Fecha AS fecha, h.T611CodProveedor AS proveedor,
                h.T611NumFactura AS factura, h.T611Anular AS anulado, h.T611PorcRenta AS retencion_porcentaje, h.T611ValorTtFactura AS total,
                h.T611ValorReteRenta AS retencion_renta, h.T611ValorReteIVA AS retencion_iva, h.T611ValorReteICA AS retencion_ica, h.T611FechaVence AS vencimiento,
                p.T616Cartera AS credito, h.T611FormaPago AS pago, p.T616DiasInc AS dias, p.T616Nombre AS pago_nombre, " . contact_name('t') . " AS nombre
         FROM T611DOCUMENTO h
         LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = h.T611FormaPago
         JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
         LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
         WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = ? AND h.T611NumeroDoc = ?
           AND (? = '' OR h.T611Agno = ?)
         ORDER BY h.T611Agno DESC LIMIT 1"
    );
    $st->execute([$company_id, $type, $num, $year, $year]);
    $c = $st->fetch();
    return $c ?: null;
}

// The lines of a purchase with what is left to return of each one
function debitnote_lines(PDO $bd, string $company_id, array $purchase): array
{
    $st = $bd->prepare(
        'SELECT TRIM(m.T612Consecutivo) AS linea_no, m.T612CodArticulo AS codigo_articulo, m.T612Cantidad AS cantidad,
                m.T612ValorArticulo AS costo, m.T612PorcIVA AS tarifa, m.T612ValorIVA AS iva_original,
                m.T612ValorDescuento AS descuento, TRIM(m.T612CodCentro) AS bodega,
                (SELECT c.T603Nombre FROM T603CONCEPTO c WHERE c.T603CodEmpresa = m.T612CodEmpresa AND c.T603Codigo = m.T612CodArticulo LIMIT 1) AS nombre,
                (SELECT TRIM(c.T603Tipo) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = m.T612CodEmpresa AND c.T603Codigo = m.T612CodArticulo LIMIT 1) AS articulo_tipo
         FROM T612MOVIMIENTO m WHERE m.T612CodEmpresa = ? AND m.T612Agno = ? AND m.T612TipoTransaccion = ? AND m.T612NumeroDoc = ?
         ORDER BY CAST(m.T612Consecutivo AS UNSIGNED)'
    );
    $st->execute([$company_id, $purchase['documento_anio'], $purchase['tipo'], $purchase['numero']]);
    $lines = $st->fetchAll();
    $counts = array_count_values(array_column($lines, 'codigo_articulo'));
    if (!$lines) {
        return [];
    }

    $st = $bd->prepare(
        "SELECT r.T612CodArticulo AS articulo, ref.LineaCompra AS linea, SUM(" . num_sql('r.T612Cantidad') . ") AS cantidad,
                SUM(" . num_sql('r.T612ValorDescuento') . ") AS descuento, SUM(" . num_sql('r.T612ValorIVA') . ") AS iva
         FROM T611DOCUMENTO h
         JOIN T612MOVIMIENTO r ON r.T612CodEmpresa = h.T611CodEmpresa AND r.T612Agno = h.T611Agno
            AND r.T612TipoTransaccion = h.T611TipoTransaccion AND r.T612NumeroDoc = h.T611NumeroDoc
         LEFT JOIN SORI_DEVCOMPRADET ref ON ref.Empresa = r.T612CodEmpresa AND ref.AgnoDevolucion = r.T612Agno
            AND ref.Devolucion = r.T612NumeroDoc AND ref.LineaDevolucion = r.T612Consecutivo
         WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = '3' AND COALESCE(h.T611Anular, 'N') <> 'S'
           AND h.T611Prefijo = ? AND h.T611NumFactura = ? AND h.T611CodProveedor = ?
           AND (ref.AgnoCompra = ? OR (ref.AgnoCompra IS NULL
                AND COALESCE(NULLIF(" . date_sql('h.T611Fecha') . ", '0000-00-00') >= NULLIF(" . date_sql('?') . ", '0000-00-00'), 1)))
         GROUP BY r.T612CodArticulo, ref.LineaCompra"
    );
    $st->execute([$company_id, $purchase['tipo'], $purchase['numero'], $purchase['proveedor'], $purchase['documento_anio'], $purchase['fecha']]);
    $returned = [];
    $totals = [];
    foreach ($st->fetchAll() as $r) {
        $returned[$r['articulo']][$r['linea'] ?? ''] = $r;
        $totals[$r['articulo']] = ($totals[$r['articulo']] ?? 0.0) + (float) $r['cantidad'];
    }
    foreach ($lines as &$line) {
        $item = $line['codigo_articulo'];
        $linked = $returned[$item][$line['linea_no']] ?? [];
        $legacy = $returned[$item][''] ?? [];
        $line['sin_vinculo'] = $counts[$item] > 1 && (float) ($legacy['cantidad'] ?? 0) > 0;
        if ($line['sin_vinculo']) {
            $legacy = [];
        }
        foreach (['cantidad' => 'devuelto', 'descuento' => 'descuento_devuelto', 'iva' => 'iva_devuelto'] as $key => $name) {
            $line[$name] = (float) ($linked[$key] ?? 0) + (float) ($legacy[$key] ?? 0);
        }
        $line['devuelto_producto'] = $totals[$item] ?? 0.0;
    }
    unset($line);
    return $lines;
}

// Accounting document of a supplier return: the mirror of the purchase, with its own setup row (process 2, type 3)
function debitnote_post(PDO $bd, string $company_id, array $purchase, array $lines, string $num, string $payment, bool $credit, float $withholding_amount, DateTimeImmutable $d, float $return_total): void
{
    $year = $d->format('Y');
    $date = $d->format('d/m/Y');
    $group = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $registry_row = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '2' AND T620TipoTransaccion = '3' LIMIT 1");
    $purchase_row = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '1' AND T620TipoTransaccion = ? LIMIT 1");
    $credits = [];
    $taxes = [];
    $base_accounts = [];
    $document_type = null;
    $debit_account = null;
    $withholding_account = '';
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
        // The return setup books its own rates; any other goes back to the accounts the purchase used
        $source = $c;
        $slot = null;
        for ($k = 1; $k <= 4; $k++) {
            if (trim((string) $c["T620Cuenta$k"]) !== '' && abs((float) $c["T620PorcIVA$k"] - $l['tarifa']) < 0.01) {
                $slot = [$k, trim((string) $c["T620CuentaImp$k"])];
                break;
            }
        }
        if ($slot === null) {
            $purchase_row->execute([$company_id, $year, $g, $purchase['tipo']]);
            $source = $purchase_row->fetch() ?: [];
            $slot = $source ? vat_slot($bd, $company_id, $year, $source, (float) $l['tarifa']) : null;
        }
        if ($slot === null) {
            throw new DocError(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
        }
        [$idx, $rate_account] = $slot;
        $acct = trim((string) $source["T620Cuenta$idx"]);
        $credits[$acct] = ($credits[$acct] ?? 0.0) + ($l['base_neta'] ?? $l['cantidad'] * $l['costo']);
        $base_accounts[$acct] = true;
        if ($l['iva'] > 0) {
            $tax_account = $rate_account;
            if ($tax_account === '') {
                throw new DocError(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
            }
            $taxes[$tax_account] = ($taxes[$tax_account] ?? 0.0) + $l['iva'];
        }
        $col = $credit ? 'T620Credito' : ($payment === PAY_BANK ? 'T620Banco' : ($payment === PAY_CASH ? 'T620Caja' : null));
        $account = $col === null ? '' : trim((string) $c[$col]);
        if ($account === '' || ($debit_account !== null && $debit_account !== $account)) {
            throw new DocError('La forma de pago no tiene una cuenta contable verificada.');
        }
        $debit_account = $account;
        $withholding_account = trim((string) $c['T620ReteRenta']);
    }
    $entry_lines = [];
    $total = 0.0;
    foreach (purchase_rounded_accounts($credits, $taxes) as $acct => $value) {
        if ($value != 0.0) {
            $entry_lines[] = [$acct, 0.0, $value, ' '];
            $total += $value;
        }
    }
    $total = round($total, 2);
    $adjustment = round($return_total - $total, 2);
    if ($adjustment !== 0.0) {
        $adjusted = false;
        if (abs($adjustment) <= 1.00) {
            foreach ($entry_lines as &$entry) {
                if (isset($base_accounts[$entry[0]]) && $entry[2] + $adjustment >= 0) {
                    $entry[2] = round($entry[2] + $adjustment, 2);
                    $adjusted = true;
                    break;
                }
            }
            unset($entry);
            if (!$entry_lines && $adjustment > 0) {
                $entry_lines[] = [array_key_first($base_accounts), 0.0, $adjustment, ' '];
                $adjusted = true;
            }
        }
        if (!$adjusted) {
            throw new DocError('El asiento de devolución difiere del valor de la compra.');
        }
    }
    $total = $return_total;
    if (!$entry_lines) {
        return;
    }
    $withholding_rounded = round($withholding_amount, 2);
    if ($withholding_rounded > 0 && $withholding_account === '') {
        throw new DocError('No hay cuenta contable para la retención en la fuente.');
    }
    array_unshift($entry_lines, [$debit_account, $total - $withholding_rounded, 0.0, $num]);
    if ($withholding_rounded > 0) {
        array_splice($entry_lines, 1, 0, [[$withholding_account, $withholding_rounded, 0.0, ' ']]);
    }

    $rows = [];
    foreach ($entry_lines as $l) {
        $rows[] = ['cta' => $l[0], 'debit' => num_legacy((float) $l[1], 2), 'credit' => num_legacy((float) $l[2], 2), 'nit' => $purchase['proveedor'],
            'center' => $lines[0]['bodega'], 'sub' => $l[3]];
    }
    post_document($bd, $company_id, $year, $document_type, $num, $date, 'FACTURACIO', ' ', ' ', $rows);
}

// Take the returned quantities out of the stock totals of each warehouse item
function stock_outreturn(PDO $bd, string $company_id, array $lines): void
{
    $sel = $bd->prepare('SELECT T637CantEntrada, T637CantSalida FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
    // The quantity per item first: two lines of the same item take from the same stock
    $requested = [];
    foreach ($lines as $l) {
        if ($l['tipo'] === '1') {
            $k = $l['codigo_articulo'] . '|' . $l['bodega'];
            $requested[$k] = ($requested[$k] ?? 0.0) + $l['cantidad'];
        }
    }
    foreach ($requested as $k => $quantity) {
        [$item, $center] = explode('|', $k);
        $sel->execute([$company_id, $item, $center]);
        $r = $sel->fetch();
        // Goods set aside by POS layaways stay
        $reserved = layaway_reserved($bd, $company_id, $item, $center);
        if (round((float) ($r['T637CantEntrada'] ?? 0) - (float) ($r['T637CantSalida'] ?? 0) - $reserved - $quantity, 4) < 0) {
            throw new DocError(str_replace('{c}', $item, 'No hay existencias suficientes de {c} para devolver.')
                . ($reserved > 0 ? ' Hay ' . num_format($reserved, 2) . ' apartadas.' : ''));
        }
    }
    stock_move($bd, $company_id, $lines, 'out');
}

// Save a supplier return. One transaction: if anything fails, nothing is saved.
// $entrada['cantidad'] maps the purchase line number to the returned quantity.
function debitnote_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $audit_user = $typed_by;
    $typed_by = substr($typed_by, 0, 20);
    $purchase_type = field($input['tipo'] ?? '');
    $purchase_number = field($input['numero'] ?? '');
    $purchase_year = field($input['anio'] ?? '');
    $payment = field($input['pago'] ?? '');
    $date = field($input['fecha'] ?? '');
    $concept = field($input['concepto'] ?? '');
    if (text_len($concept) > 255) {
        return ['error' => 'El motivo es muy largo.'];
    }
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
    $st = $bd->prepare('SELECT T616DiasInc, T616Cartera FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?');
    $st->execute([$payment]);
    $payment_row = $st->fetch();
    if ($payment === '' || !$payment_row) {
        return ['error' => 'Forma de pago no válida.'];
    }
    $st = $bd->prepare('SELECT T10ContabilidadBloque FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $online = ($st->fetchColumn() ?: 'N') !== 'S';

    $lock = number_lock($bd, 'devprov', $company_id, TYPE_DEBITNOTE);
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
        // A return of a credit purchase lowers the debt, whatever the form sent
        if ($purchase['credito'] === 'S') {
            $payment = $purchase['pago'];
            $payment_row = ['T616DiasInc' => $purchase['dias'], 'T616Cartera' => 'S'];
        }
        $document_date = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $purchase['fecha']));
        if ($document_date !== false && $d < $document_date) {
            $bd->rollBack();
            return ['error' => 'La fecha de la devolución es anterior a la de la compra.'];
        }
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }

        $purchase_lines = debitnote_lines($bd, $company_id, $purchase);
        // What is left of each item: bought minus returned (the returned amount is per item, the same on each of its lines)
        $remaining = [];
        $returned_amount = [];
        foreach ($purchase_lines as $l) {
            $remaining[$l['codigo_articulo']] = ($remaining[$l['codigo_articulo']] ?? 0.0) + (float) $l['cantidad'];
            $returned_amount[$l['codigo_articulo']] = $l['devuelto_producto'];
        }
        foreach ($returned_amount as $item_code => $v) {
            $remaining[$item_code] -= $v;
        }
        $lines = [];
        foreach ($purchase_lines as $n => $l) {
            $c = field($quantities[trim((string) $l['linea_no'])] ?? '');
            $quantity = return_quantity($c);
            if ($quantity === 0.0) {
                continue;
            }
            if ($quantity === null || $quantity > 99999) {
                $bd->rollBack();
                return ['error' => str_replace('{n}', (string) ($n + 1), 'Cantidad no válida en el ítem {n}.')];
            }
            $original_quantity = (float) $l['cantidad'];
            $returned_quantity = round($l['devuelto'] + $quantity, 4);
            $original_discount = (float) $l['descuento'];
            if ($original_discount > 0 && $l['sin_vinculo']) {
                throw new DocError(str_replace('{n}', (string) ($n + 1), 'El ítem {n} tiene devoluciones anteriores sin vínculo a su línea.'));
            }
            $remaining[$l['codigo_articulo']] -= $quantity;
            if ($remaining[$l['codigo_articulo']] < -0.0000001 || $returned_quantity > $original_quantity) {
                $bd->rollBack();
                return ['error' => str_replace('{n}', (string) ($n + 1), 'La cantidad del ítem {n} supera lo que se compró y no se ha devuelto.')];
            }
            $cost = (float) $l['costo'];
            $rate = (float) $l['tarifa'];
            $gross = $quantity * $cost;
            $discount = 0.0;
            $vat = round($gross * $rate / 100, 2);
            if (!$l['sin_vinculo'] && ($original_discount > 0 || trim((string) $l['iva_original']) !== '')) {
                $portion = $returned_quantity / $original_quantity;
                $original_vat = (float) $l['iva_original'];
                $vat = round(round($original_vat * $portion, 2) - $l['iva_devuelto'], 2);
                if ($original_discount > 0) {
                    $discount = round(round($original_discount * $portion, 2) - $l['descuento_devuelto'], 2);
                    if ($discount < 0 || $discount > $gross + 0.0000001 || $vat < 0) {
                        throw new DocError(str_replace('{n}', (string) ($n + 1), 'No se pudo conciliar el descuento o IVA devuelto del ítem {n}.'));
                    }
                } else {
                    // Earlier returns may already have used the rounded tax for this portion.
                    $vat = max(0.0, $vat);
                }
            }
            $lines[] = [
                'linea_compra' => $l['linea_no'], 'codigo_articulo' => $l['codigo_articulo'], 'cantidad' => $quantity,
                'costo' => $cost, 'tarifa' => $rate, 'iva' => $vat, 'descuento' => $discount, 'base_neta' => max(0.0, $gross - $discount),
                'bodega' => $l['bodega'] === '' ? '00' : $l['bodega'], 'tipo' => (string) $l['articulo_tipo'],
            ];
        }
        if (!$lines) {
            $bd->rollBack();
            return ['error' => 'Indique la cantidad de al menos un ítem.'];
        }
        $base_total = 0.0;
        $vat_total = 0.0;
        $discount_total = 0.0;
        foreach ($lines as $l) {
            $base_total += $l['cantidad'] * $l['costo'];
            $vat_total += $l['iva'];
            $discount_total += $l['descuento'];
        }
        $net_total = $base_total - $discount_total;
        $withholding_percent = (float) trim((string) $purchase['retencion_porcentaje']);
        $balance = purchase_balance($bd, $company_id, $purchase);
        if (isset($balance['error'])) {
            throw new DocError($balance['error']);
        }
        $fully_returned = true;
        foreach ($remaining as $quantity) {
            if ($quantity > 0.0001) {
                $fully_returned = false;
                break;
            }
        }
        $remaining_value = max(0.0, round((float) $purchase['total'] - $balance['total_devuelto'], 2));
        $return_total = $fully_returned ? $remaining_value : min($remaining_value, round($net_total + $vat_total, 2));
        $remaining_withholding = max(0.0, round((float) $purchase['retencion_renta'] - $balance['retencion_devuelta'], 2));
        $withholding_amount = $fully_returned ? $remaining_withholding : min($remaining_withholding, round($net_total * $withholding_percent / 100, 2));
        $withholding_amount = min($withholding_amount, $return_total);

        $supplier_credit = 0.0;
        // What the return leaves over the debt. A purchase already paid has no debt: returned on credit, the supplier owes it all
        if ($payment_row['T616Cartera'] === 'S') {
            $net_return = round($return_total - $withholding_amount, 2);
            $supplier_credit = round(max(0.0, $net_return - max(0.0, round($balance['balance'], 2))), 2);
        }

        charge_request_once($bd, field($input['solicitud'] ?? ''));
        $num = number_bytype($bd, $company_id, TYPE_DEBITNOTE);
        $year = $d->format('Y');
        $due = $d->modify('+' . (int) $payment_row['T616DiasInc'] . ' days')->format('d/m/Y');
        $header = [
            'T611CodEmpresa' => $company_id, 'T611Agno' => $year, 'T611TipoTransaccion' => TYPE_DEBITNOTE, 'T611NumeroDoc' => $num, 'T611Fecha' => $date,
            'T611CodProveedor' => $purchase['proveedor'], 'T611ValorBase' => num_legacy($base_total, 4), 'T611ValorIVA' => num_legacy($vat_total, 2),
            'T611ValorDescuento' => num_legacy($discount_total, 2), 'T611ValorTtFactura' => num_legacy($return_total, 2), 'T611FormaPago' => $payment,
            'T611FechaVence' => $due, 'T611Concepto' => $concept === '' ? ' ' : $concept, 'T611Prefijo' => $purchase['tipo'], 'T611NumFactura' => $purchase['numero'], 'T611Anular' => 'N',
            'T611FechaPago' => ' ', 'T611ValorReteRenta' => num_legacy($withholding_amount, 2), 'T611ValorReteIVA' => '0', 'T611ValorReteICA' => '0',
            'T611PorcRenta' => num_legacy($withholding_percent, 4), 'T611PorcIVA' => '0', 'T611PorcICA' => '0', 'T611Consecutivo' => ' ', 'T611Digita' => $typed_by,
            'T611Impresa' => 'N', 'T611OtroDescuento' => '0', 'T611Hora' => date('H:i'), 'T611FechaDevol' => $date, 'T611Obra' => ' ',
            'T611Vendedor' => ' ', 'T611Conductor' => ' ', 'T611PorcOtro' => '0', 'T611CUFE' => ' ', 'T611PdfCufe' => ' ', 'T611PorcAUIAdmon' => '0',
            'T611AUIAdmon' => '0', 'T611PorcAUIImprevisto' => '0', 'T611AUIImprevisto' => '0', 'T611PorcAUIUtilidad' => '0', 'T611AUIUtilidad' => '0',
            'T611PorcAUIIVA' => '0', 'T611AUIIVA' => '0', 'T611DescuentoCom' => '0', 'T611Moneda' => 'COP',
        ];
        $bd->prepare('INSERT INTO T611DOCUMENTO (' . implode(', ', array_keys($header)) . ') VALUES (' . implode(', ', array_fill(0, count($header), '?')) . ')')
            ->execute(array_values($header));
        $link = $bd->prepare('INSERT INTO SORI_DEVCOMPRADET (Empresa, AgnoDevolucion, Devolucion, LineaDevolucion, AgnoCompra, LineaCompra)
            VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($lines as $i => $l) {
            $mov = [
                'T612CodEmpresa' => $company_id, 'T612Agno' => $year, 'T612TipoTransaccion' => TYPE_DEBITNOTE, 'T612NumeroDoc' => $num, 'T612CodArticulo' => $l['codigo_articulo'],
                'T612Cantidad' => num_legacy($l['cantidad'], 4), 'T612ValorArticulo' => num_legacy($l['costo'], 4), 'T612ValorDescuento' => num_legacy($l['descuento'], 2),
                'T612ValorIVA' => num_legacy($l['iva'], 2), 'T612SubCodConcepto' => ' ', 'T612Consecutivo' => (string) ($i + 1),
                'T612CodCentro' => $l['bodega'], 'T612PorcIVA' => num_legacy($l['tarifa'], 2), 'T612Digita' => $typed_by,
                'T612ValorVenta' => num_legacy($l['costo'], 4), 'T612CodMetro2' => ' ', 'T612NumMetro2' => ' ', 'T612ValorFlete' => '0',
                'T612ValorVentaAct' => '0', 'T612FechaVence' => '01/01/1900', 'T612Lote' => ' ', 'T612ValorBaseCafe' => '0',
                'T612BonificaCafe' => '0', 'T612PorcTara' => '0', 'T612PorcFR' => '0', 'T612PorcHumedad' => '0', 'T612PorcKgBruto' => '0',
                'T612BrocaBase' => '0', 'T612Broca' => '0', 'T612HumedBase' => '0', 'T612BaseFR' => '0', 'T612PorcIVA2' => '0', 'T612ValorIVA2' => '0',
            ];
            $bd->prepare('INSERT INTO T612MOVIMIENTO (' . implode(', ', array_keys($mov)) . ') VALUES (' . implode(', ', array_fill(0, count($mov), '?')) . ')')
                ->execute(array_values($mov));
            $link->execute([$company_id, $year, $num, $mov['T612Consecutivo'], $purchase['documento_anio'], $l['linea_compra']]);
        }
        if ($supplier_credit > 0) {
            $bd->prepare('INSERT INTO SORI_DEVCOMPRAFAVOR (Empresa, Agno, Devolucion, Importe) VALUES (?, ?, ?, ?)')
                ->execute([$company_id, $year, $num, num_legacy($supplier_credit, 2)]);
        }
        stock_outreturn($bd, $company_id, $lines);
        exit_average($bd, $company_id, array_filter($lines, fn(array $l): bool => $l['tipo'] === '1'));
        // A purchase saved with no entry is returned with no entry
        $posted = !$online || posting_setup($bd, $company_id, $document_date === false ? $year : $document_date->format('Y'), '1', $purchase['tipo'],
            array_column($lines, 'codigo_articulo'));
        if ($online && $posted) {
            debitnote_post($bd, $company_id, $purchase, $lines, $num, $payment, $payment_row['T616Cartera'] === 'S', $withholding_amount, $d, $return_total);
        }
        audit($bd, $audit_user, 'DEVOLUCION PROVEEDOR ' . $num . ' COMPRA ' . $purchase['tipo'] . '-' . $purchase['numero']);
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
        error_log('ERROR: [1/2] supplier return not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la devolución.'];
    } finally {
        number_unlock($bd, $lock);
    }
    $notice = $supplier_credit > 0 ? 'La devolución quedó registrada con ' . num_format($supplier_credit, 2) . ' de saldo a favor con el proveedor.' : null;
    if (!$posted) {
        $notice = trim($notice . ' La devolución se guardó sin asiento: el tipo de compra no tiene configuración contable para estos artículos.');
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $year, 'k2' => TYPE_DEBITNOTE, 'k3' => $num], 'aviso' => $notice];
}
