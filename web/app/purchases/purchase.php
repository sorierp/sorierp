<?php
// SORI writes: a purchase from a supplier. It follows the previous program, checked against real data:
// the purchase is a document of an entry type (T611 with lines in T612), the quantities enter the
// stock totals and, when the company posts online, the accounting document debits the stock accounts by rate
// and the tax, and credits the payment method minus the income tax withholding.
// Freight and the other withholdings are not supported: the form does not offer them.
// FILE: app/purchases/purchase.php
declare(strict_types=1);

// Purchase types the form offers: entry types with a purchase name
function purchase_options(PDO $bd): array
{
    $warehouses = $bd->prepare("SELECT T24CodCentro AS codigo, T24Nombre AS nombre FROM T24CENTROCOSTO
        WHERE T24CodEmpresa = ? AND T24EsBodega = 'S' ORDER BY T24CodCentro");
    $company_id = company_code($bd);
    $warehouses->execute([$company_id]);
    $lists = $bd->prepare('SELECT DISTINCT T630Codigo AS codigo FROM T630LISTAVALORES
        WHERE T630CodEmpresa = ? ORDER BY CAST(T630Codigo AS UNSIGNED), T630Codigo');
    $lists->execute([$company_id]);
    return [
        'tipos' => $bd->query("SELECT T617Codigo AS codigo, T617Nombre AS nombre FROM T617TIPOTRANSACCION WHERE T617Tipo = 'E' AND T617Nombre LIKE 'COMPRA%' ORDER BY CAST(T617Codigo AS UNSIGNED)")->fetchAll(),
        'pagos' => $bd->query('SELECT T616Codigo AS codigo, T616Nombre AS nombre FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED)')->fetchAll(),
        'listas' => $lists->fetchAll(),
        'bodegas' => $warehouses->fetchAll(),
    ];
}

// Next number of a document type: after the type counter and the highest document of the type
function number_bytype(PDO $bd, string $company_id, string $type): string
{
    $st = $bd->prepare('SELECT T617Consecutivo FROM T617TIPOTRANSACCION WHERE T617Codigo = ? FOR UPDATE');
    $st->execute([$type]);
    $seq = $st->fetchColumn();
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T611NumeroDoc AS UNSIGNED)), 0) FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = ?');
    $st->execute([$company_id, $type]);
    $num = (string) (max((int) ($seq === false ? 0 : $seq), (int) $st->fetchColumn()) + 1);
    if ($seq !== false) {
        $bd->prepare('UPDATE T617TIPOTRANSACCION SET T617Consecutivo = ? WHERE T617Codigo = ?')->execute([$num, $type]);
    }
    return $num;
}

// Round the cumulative base across accounts and add the already rounded taxes.
function purchase_rounded_accounts(array $bases, array $taxes): array
{
    $raw_base = 0.0;
    $rounded_base = 0.0;
    $rounded_debits = [];
    foreach ($bases as $acct => $value) {
        $raw_base += $value;
        $next = round($raw_base + HALF_CENT, 2);
        $rounded_debits[$acct] = round($next - $rounded_base, 2);
        $rounded_base = $next;
    }
    foreach ($taxes as $acct => $value) {
        $rounded_debits[$acct] = round(($rounded_debits[$acct] ?? 0.0) + $value, 2);
    }
    return $rounded_debits;
}

// Accounting document of a purchase. The setup row is chosen by year, accounting group and type (process 1).
function purchase_post(PDO $bd, string $company_id, string $type, string $supplier, array $lines, string $num, string $payment, bool $credit, float $withholding_amount, DateTimeImmutable $d): void
{
    $year = $d->format('Y');
    $date = $d->format('d/m/Y');
    $group = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $registry_row = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '1' AND T620TipoTransaccion = ? LIMIT 1");
    $debits = [];
    $taxes = [];
    $document_type = null;
    $credit_account = null;
    $withholding_account = '';
    foreach ($lines as $n => $l) {
        $group->execute([$company_id, $l['codigo_articulo']]);
        $g = $group->fetchColumn();
        if ($g === false) {
            throw new DocError(str_replace('{n}', (string) ($n + 1), 'El ítem {n} no tiene grupo contable.'));
        }
        $registry_row->execute([$company_id, $year, $g, $type]);
        $c = $registry_row->fetch();
        if (!$c) {
            throw new DocError('No hay configuración contable para la compra de este grupo.');
        }
        $td = trim((string) $c['T620CodTipoDocContab']);
        if ($td === '' || ($document_type !== null && $document_type !== $td)) {
            throw new DocError('Los ítems usan tipos de documento contable distintos.');
        }
        $document_type = $td;
        [$idx, $rate_account] = vat_slot($bd, $company_id, $year, $c, (float) $l['tarifa']) ?? [null, ''];
        if ($idx === null) {
            throw new DocError(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
        }
        $acct = trim((string) $c["T620Cuenta$idx"]);
        $debits[$acct] = ($debits[$acct] ?? 0.0) + ($l['base_neta'] ?? $l['cantidad'] * $l['costo']);
        if ($l['iva'] > 0) {
            $tax_account = $rate_account;
            if ($tax_account === '') {
                throw new DocError(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
            }
            $taxes[$tax_account] = ($taxes[$tax_account] ?? 0.0) + $l['iva'];
        }
        $col = $credit ? 'T620Credito' : ($payment === PAY_BANK ? 'T620Banco' : ($payment === PAY_CASH ? 'T620Caja' : null));
        $account = $col === null ? '' : trim((string) $c[$col]);
        if ($account === '' || ($credit_account !== null && $credit_account !== $account)) {
            throw new DocError('La forma de pago no tiene una cuenta contable verificada.');
        }
        $credit_account = $account;
        $withholding_account = trim((string) $c['T620ReteRenta']);
    }
    $rounded_debits = purchase_rounded_accounts($debits, $taxes);
    $entry_lines = [];
    $total = 0.0;
    foreach ($rounded_debits as $acct => $value) {
        if ($value != 0.0) {
            $entry_lines[] = [$acct, $value, 0.0, ' '];
            $total += $value;
        }
    }
    $total = round($total, 2);
    if (!$entry_lines) {
        return;
    }
    $withholding_rounded = round($withholding_amount, 2);
    if ($withholding_rounded > 0 && $withholding_account === '') {
        throw new DocError('No hay cuenta contable para la retención en la fuente.');
    }
    $entry_lines[] = [$credit_account, 0.0, $total - $withholding_rounded, $num];
    if ($withholding_rounded > 0) {
        $entry_lines[] = [$withholding_account, 0.0, $withholding_rounded, ' '];
    }

    $rows = [];
    foreach ($entry_lines as $l) {
        $rows[] = ['cta' => $l[0], 'debit' => num_legacy((float) $l[1], 2), 'credit' => num_legacy((float) $l[2], 2), 'nit' => $supplier,
            'center' => $lines[0]['bodega'], 'sub' => $l[3], 'subnum' => $l[3] === $num ? 'SORI:BUY:' . $type : ' '];
    }
    post_document($bd, $company_id, $year, $document_type, $num, $date, 'FACTURACIO', ' ', ' ', $rows);
}

function purchase_lines(PDO $bd, string $company_id, array $input, bool $allow_discount = false): array
{
    foreach (['articulo', 'cantidad', 'valor', 'iva'] as $clave) {
        if (!isset($input[$clave]) || !is_array($input[$clave])) {
            return ['error' => 'Agregue al menos un ítem.'];
        }
    }
    $discounts = $allow_discount ? ($input['descuento'] ?? []) : [];
    if (!is_array($discounts)) {
        return ['error' => 'Descuento de compra no válido.'];
    }
    // The whole purchase enters one warehouse: the one chosen, or the general warehouse 00
    $warehouse = field($input['bodega'] ?? '');
    $warehouse = $warehouse === '' ? '00' : $warehouse;
    $warehouse_exists = $bd->prepare("SELECT 1 FROM T24CENTROCOSTO WHERE T24CodEmpresa = ? AND TRIM(T24CodCentro) = ? AND T24EsBodega = 'S'");
    $warehouse_exists->execute([$company_id, $warehouse]);
    if (!$warehouse_exists->fetchColumn()) {
        return ['error' => 'Bodega no válida.'];
    }
    $lines = [];
    $item_codes = array_values($input['articulo']);
    if (count($item_codes) > DOCUMENT_MAX_LINES) {
        return ['error' => 'El documento supera el máximo de ' . DOCUMENT_MAX_LINES . ' ítems.'];
    }
    if (!$item_codes) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    $sel = $bd->prepare('SELECT T603Codigo AS codigo, TRIM(T603Tipo) AS tipo FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ?');
    $list_exists = $bd->prepare('SELECT 1 FROM T630LISTAVALORES l JOIN T603CONCEPTO c ON c.T603CodEmpresa = l.T630CodEmpresa AND c.T603CodTemporada = l.T630CodTemporada AND c.T603Codigo = l.T630CodConcepto WHERE l.T630CodEmpresa = ? AND l.T630CodConcepto = ? AND l.T630Codigo = ? LIMIT 1');
    foreach ($item_codes as $i => $item_code) {
        $n = $i + 1;
        $item_code = field($item_code);
        $discount_input = $discounts[$i] ?? '';
        if ($item_code === '' && field($input['cantidad'][$i] ?? '') === '' && field($input['valor'][$i] ?? '') === ''
            && $discount_input === '') {
            continue;
        }
        $sel->execute([$company_id, $item_code]);
        $c = $sel->fetch();
        if ($item_code === '' || !$c) {
            return ['error' => str_replace('{c}', $item_code, 'Concepto no encontrado: {c}')];
        }
        $item_code = trim((string) $c['codigo']);
        $t = $c['tipo'];
        $quantity = decimal_pos($input['cantidad'][$i] ?? null, exact: true);
        $cost = money_pos($input['valor'][$i] ?? null, exact: true);
        $rate = decimal_pos($input['iva'][$i] ?? '0', true, exact: true);
        if ($quantity === null || $quantity > 99999 || $cost === null || $rate === null || $rate > 100) {
            return ['error' => str_replace('{n}', (string) $n, 'Cantidad, valor o IVA no válido en el ítem {n}.')];
        }
        $gross = round($quantity * $cost, 4);
        $discount = $discount_input === '' ? 0.0 : (is_scalar($discount_input) ? money_pos($discount_input, true) : null);
        if ($discount === null || $discount > $gross) {
            return ['error' => str_replace('{n}', (string) $n, 'Descuento no válido en el ítem {n}.')];
        }
        $net = $gross - $discount;
        // Optional sale price: updates the value of an item list (VAT included), without changing its tax
        $sale_list = field($input['lista_venta'][$i] ?? '');
        $sale_price = null;
        if ($sale_list !== '' || field($input['precio_venta'][$i] ?? '') !== '') {
            $sale_price = money_pos($input['precio_venta'][$i] ?? null);
            if ($sale_list === '' || $sale_price === null) {
                return ['error' => str_replace('{n}', (string) $n, 'Indique la lista y un precio de venta válido en el ítem {n}.')];
            }
            $list_exists->execute([$company_id, $item_code, $sale_list]);
            if (!$list_exists->fetchColumn()) {
                return ['error' => str_replace('{n}', (string) $n, 'El artículo del ítem {n} no tiene esa lista de precios.')];
            }
        }
        $lines[] = [
            'codigo_articulo' => $item_code, 'cantidad' => $quantity, 'costo' => $cost, 'tarifa' => $rate, 'iva' => round($net * $rate / 100, 2),
            'descuento' => $discount, 'base_neta' => $net,
            'bodega' => $warehouse, 'tipo' => (string) $t, 'lista_venta' => $sale_list, 'precio_venta' => $sale_price,
        ];
    }
    if (!$lines) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    if (round(array_sum(array_map(static fn(array $l): float => $l['cantidad'] * $l['costo'] + $l['iva'], $lines)), 2) > MONEY_MAX) {
        return ['error' => 'El total del documento supera ' . MONEY_LIMIT . '.'];
    }
    return ['lineas' => $lines];
}

// Save a purchase. One transaction: if anything fails, nothing is saved.
// Returns ['claves' => [...], 'aviso' => text]
function purchase_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $audit_user = $typed_by;
    $typed_by = substr($typed_by, 0, 20);
    $type = field($input['tipo'] ?? '');
    $tax_id = field($input['proveedor'] ?? '');
    $invoice = field($input['factura'] ?? '');
    $payment = field($input['pago'] ?? '');
    $date = field($input['fecha'] ?? '');
    $withholding_percent = field($input['retencion_porcentaje'] ?? '');
    foreach (['articulo', 'cantidad', 'valor', 'iva'] as $k) {
        if (!isset($input[$k]) || !is_array($input[$k])) {
            return ['error' => 'Agregue al menos un ítem.'];
        }
    }
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $date);
    if ($d === false || $d->format('d/m/Y') !== $date) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    if ($invoice === '' || text_len($invoice) > 15) {
        return ['error' => 'Indique el número de la factura del proveedor.'];
    }
    $withholding = 0.0;
    if ($withholding_percent !== '') {
        $withholding = decimal_pos($withholding_percent, true, decimals: 4, exact: true) ?? -1.0;
        if ($withholding < 0 || $withholding > 100) {
            return ['error' => 'La retención no es válida: use un porcentaje entre 0 y 100, con hasta 4 decimales.'];
        }
    }
    $st = $bd->prepare("SELECT 1 FROM T617TIPOTRANSACCION WHERE T617Codigo = ? AND T617Tipo = 'E' AND T617Nombre LIKE 'COMPRA%'");
    $st->execute([$type]);
    if (!$st->fetchColumn()) {
        return ['error' => 'Tipo de compra no válido.'];
    }
    $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $tax_id]);
    $found = $st->fetchColumn();
    if (!$found && preg_match('/^([0-9]{3,15})-([0-9])$/D', $tax_id, $parts)) {
        $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ? AND TRIM(T12Dv) = ?');
        $st->execute([$company_id, $parts[1], $parts[2]]);
        $found = $st->fetchColumn();
        $tax_id = $parts[1];
    }
    if ($tax_id === '' || !$found) {
        return ['error' => 'Proveedor no válido.'];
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

    $items = purchase_lines($bd, $company_id, $input, true);
    if (isset($items['error'])) {
        return $items;
    }
    $lines = $items['lineas'];
    $base_total = 0.0;
    $vat_total = 0.0;
    $discount_total = 0.0;
    foreach ($lines as $l) {
        $base_total += $l['cantidad'] * $l['costo'];
        $vat_total += $l['iva'];
        $discount_total += $l['descuento'];
    }
    $net_total = $base_total - $discount_total;
    $purchase_total = round($net_total + $vat_total + HALF_CENT, 2);
    $withholding_amount = min($purchase_total, round($net_total * $withholding / 100, 2));

    $lock = number_lock($bd, 'compra', $company_id, $type);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo; si sigue igual, avise al administrador.'];
    }
    try {
        $bd->beginTransaction();
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }
        $request_number = field($input['solicitud'] ?? '');
        $request_year = field($input['solicitud_anio'] ?? '');
        if ($request_number !== '') {
            $request = price_request_header($bd, $company_id, $request_year, $request_number, true);
            if ($request === null || price_request_linked($bd, $request)) {
                throw new DocError('La solicitud no existe o ya está vinculada a una compra.');
            }
            $slot = field($input['solicitud_proveedor'] ?? '');
            if ((price_request_suppliers($request)[$slot] ?? null) !== $tax_id) {
                throw new DocError('El proveedor debe coincidir con la alternativa elegida.');
            }
        }
        // The same supplier invoice is not recorded twice
        $st = $bd->prepare("SELECT 1 FROM T611DOCUMENTO h
            JOIN T617TIPOTRANSACCION t ON t.T617Codigo = h.T611TipoTransaccion
              AND t.T617Tipo = 'E' AND t.T617Nombre LIKE 'COMPRA%'
            WHERE h.T611CodEmpresa = ? AND h.T611CodProveedor = ? AND h.T611NumFactura = ?
              AND COALESCE(h.T611Anular, 'N') <> 'S' LIMIT 1");
        $st->execute([$company_id, $tax_id, $invoice]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'Esa factura del proveedor ya está registrada.'];
        }
        $num = number_bytype($bd, $company_id, $type);
        $year = $d->format('Y');
        $due = $d->modify('+' . (int) $payment_row['T616DiasInc'] . ' days')->format('d/m/Y');
        $header = [
            'T611CodEmpresa' => $company_id, 'T611Agno' => $year, 'T611TipoTransaccion' => $type, 'T611NumeroDoc' => $num, 'T611Fecha' => $date,
            'T611CodProveedor' => $tax_id, 'T611ValorBase' => num_legacy($base_total, 4), 'T611ValorIVA' => num_legacy($vat_total, 2),
            'T611ValorDescuento' => num_legacy($discount_total, 2), 'T611ValorTtFactura' => num_legacy($purchase_total, 2), 'T611FormaPago' => $payment,
            'T611FechaVence' => $due, 'T611Concepto' => ' ', 'T611Prefijo' => ' ', 'T611NumFactura' => $invoice, 'T611Anular' => 'N',
            'T611FechaPago' => ' ', 'T611ValorReteRenta' => num_legacy($withholding_amount, 2), 'T611ValorReteIVA' => '0', 'T611ValorReteICA' => '0',
            'T611PorcRenta' => num_legacy($withholding, 4), 'T611PorcIVA' => '0', 'T611PorcICA' => '0', 'T611Consecutivo' => ' ', 'T611Digita' => $typed_by,
            'T611Impresa' => 'N', 'T611OtroDescuento' => '0', 'T611Hora' => date('H:i'), 'T611FechaDevol' => ' ', 'T611Obra' => ' ',
            'T611Vendedor' => ' ', 'T611Conductor' => ' ', 'T611PorcOtro' => '0', 'T611CUFE' => ' ', 'T611PdfCufe' => ' ', 'T611PorcAUIAdmon' => '0',
            'T611AUIAdmon' => '0', 'T611PorcAUIImprevisto' => '0', 'T611AUIImprevisto' => '0', 'T611PorcAUIUtilidad' => '0', 'T611AUIUtilidad' => '0',
            'T611PorcAUIIVA' => '0', 'T611AUIIVA' => '0', 'T611DescuentoCom' => '0', 'T611Moneda' => 'COP',
        ];
        $bd->prepare('INSERT INTO T611DOCUMENTO (' . implode(', ', array_keys($header)) . ') VALUES (' . implode(', ', array_fill(0, count($header), '?')) . ')')
            ->execute(array_values($header));
        $last_cost = $bd->prepare('UPDATE T603CONCEPTO SET T603UltValorCompra = ? WHERE T603CodEmpresa = ? AND T603Codigo = ?');
        foreach ($lines as $i => $l) {
            $mov = [
                'T612CodEmpresa' => $company_id, 'T612Agno' => $year, 'T612TipoTransaccion' => $type, 'T612NumeroDoc' => $num, 'T612CodArticulo' => $l['codigo_articulo'],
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
            if ($l['tipo'] === '1') {
                $last_cost->execute([num_legacy($l['base_neta'] / $l['cantidad'], 4), $company_id, $l['codigo_articulo']]);
            }
        }
        stock_in($bd, $company_id, $lines);
        $save_cost = $bd->prepare('UPDATE T603CONCEPTO SET T603CostoPromedio = ? WHERE T603CodEmpresa = ? AND T603Codigo = ?');
        foreach ($lines as $l) {
            if ($l['tipo'] !== '1') {
                continue;
            }
            $cost = entry_average($bd, $company_id, $lines, $l);
            if ($cost !== null) {
                $save_cost->execute([num_legacy($cost, 2), $company_id, $l['codigo_articulo']]);
            }
        }
        $update_price = $bd->prepare('UPDATE T630LISTAVALORES l JOIN T603CONCEPTO c ON c.T603CodEmpresa = l.T630CodEmpresa AND c.T603CodTemporada = l.T630CodTemporada AND c.T603Codigo = l.T630CodConcepto
            SET l.T630Valor = ? WHERE l.T630CodEmpresa = ? AND l.T630CodConcepto = ? AND l.T630Codigo = ?');
        foreach ($lines as $l) {
            if ($l['precio_venta'] !== null) {
                $update_price->execute([num_legacy($l['precio_venta'], 4), $company_id, $l['codigo_articulo'], $l['lista_venta']]);
            }
        }
        $notice = null;
        if ($online && !posting_setup($bd, $company_id, $year, '1', $type, array_column($lines, 'codigo_articulo'))) {
            $notice = 'La compra se guardó sin asiento: el tipo de compra no tiene configuración contable para estos artículos.';
        } elseif ($online) {
            purchase_post($bd, $company_id, $type, $tax_id, $lines, $num, $payment, $payment_row['T616Cartera'] === 'S', $withholding_amount, $d);
        }
        if ($request_number !== '') {
            $bd->prepare('UPDATE T693SOLICITACOSTO SET T693TipoTransaccion = ?, T693NumEntrada = ?
                WHERE T693CodEmpresa = ? AND T693Agno = ? AND T693NumeroDoc = ?')
                ->execute([$type, $num, $company_id, $request_year, $request_number]);
            audit($bd, $audit_user, 'SOLICITUD ' . $request_year . '-' . $request_number . ' A COMPRA ' . $type . '-' . $num);
        }
        audit($bd, $audit_user, 'COMPRA ' . $type . '-' . $num . ' FACTURA ' . $invoice);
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
        error_log('ERROR: [1/2] purchase not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la compra.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $year, 'k2' => $type, 'k3' => $num], 'aviso' => $notice];
}

// Cancel a purchase, like the previous program: the purchase keeps its lines and total, marked as cancelled,
// and its entry leaves the stock totals (checked against real data: stock entries equal the sum of non-cancelled purchases).
// The accounting document is deleted only when it can be attributed to the purchase.
// Not allowed with payments, returns, stock already sold or a locked period.
// Returns ['claves' => [...], 'aviso' => text] or ['error' => message, 'falta' => true when the purchase does not exist].
function purchase_cancel(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $year = field($input['k1'] ?? '');
    $type = field($input['k2'] ?? '');
    $num = field($input['k3'] ?? '');
    try {
        $bd->beginTransaction();
        periods_lock($bd, $company_id);
        $st = $bd->prepare(
            "SELECT h.T611Fecha, h.T611Anular, h.T611CodProveedor FROM T611DOCUMENTO h
             JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
             WHERE h.T611CodEmpresa = ? AND h.T611Agno = ? AND h.T611TipoTransaccion = ? AND h.T611NumeroDoc = ? FOR UPDATE"
        );
        $st->execute([$company_id, $year, $type, $num]);
        $p = $st->fetch();
        if (!$p) {
            $bd->rollBack();
            return ['error' => 'Compra no encontrada.', 'falta' => true];
        }
        if ($p['T611Anular'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La compra ya está anulada.'];
        }
        $st = $bd->prepare("SELECT COUNT(*) FROM T628ABONOCOMPRA WHERE T628CodEmpresa = ? AND T628TipoTransaccion = ? AND T628NumEntrada = ? AND T628AgnoFactura = ? AND " . num_sql('T628Valor') . ' <> 0');
        $st->execute([$company_id, $type, $num, $year]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'La compra tiene pagos y no se puede anular.'];
        }
        $st = $bd->prepare("SELECT 1 FROM T611DOCUMENTO h
            LEFT JOIN SORI_DEVCOMPRADET ref ON ref.Empresa = h.T611CodEmpresa AND ref.AgnoDevolucion = h.T611Agno
                AND ref.Devolucion = h.T611NumeroDoc
            WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = '3' AND COALESCE(h.T611Anular, 'N') <> 'S'
              AND h.T611Prefijo = ? AND h.T611NumFactura = ? AND h.T611CodProveedor = ?
              AND (ref.AgnoCompra = ? OR (ref.AgnoCompra IS NULL
                AND COALESCE(NULLIF(" . date_sql('h.T611Fecha') . ", '0000-00-00') >= NULLIF(" . date_sql('?') . ", '0000-00-00'), 1))) LIMIT 1");
        $st->execute([$company_id, $type, $num, $p['T611CodProveedor'], $year, $p['T611Fecha']]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'La compra tiene devoluciones y no se puede anular.'];
        }
        $d = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $p['T611Fecha']));
        if ($d === false) {
            $bd->rollBack();
            return ['error' => 'La compra tiene una fecha no válida.'];
        }
        $lock_message = period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }

        // Stock: what the purchase brought must still be there
        $st = $bd->prepare(
            'SELECT m.T612CodArticulo AS codigo_articulo, m.T612Cantidad AS cantidad, m.T612ValorArticulo AS costo, m.T612ValorDescuento AS descuento,
                    TRIM(m.T612CodCentro) AS bodega, m.T612PorcIVA AS tarifa,
                    (SELECT TRIM(c.T603Tipo) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = m.T612CodEmpresa AND c.T603Codigo = m.T612CodArticulo LIMIT 1) AS articulo_tipo
             FROM T612MOVIMIENTO m WHERE m.T612CodEmpresa = ? AND m.T612Agno = ? AND m.T612TipoTransaccion = ? AND m.T612NumeroDoc = ?
             ORDER BY CAST(m.T612Consecutivo AS UNSIGNED)'
        );
        $st->execute([$company_id, $year, $type, $num]);
        $lines = $st->fetchAll();
        $needs = [];
        foreach ($lines as $l) {
            if ($l['articulo_tipo'] === '1') {
                $k = $l['codigo_articulo'] . '|' . ($l['bodega'] === '' ? '00' : $l['bodega']);
                $needs[$k] = ($needs[$k] ?? 0.0) + (float) $l['cantidad'];
            }
        }
        $sel = $bd->prepare('SELECT T637CantEntrada, T637TotalEntrada, T637CantSalida FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
        $upd = $bd->prepare('UPDATE T637TOTALES SET T637CantEntrada = ?, T637TotalEntrada = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?');
        foreach ($needs as $k => $quantity) {
            [$item, $center] = explode('|', (string) $k);
            $sel->execute([$company_id, $item, $center]);
            $r = $sel->fetch();
            // Goods set aside by POS layaways stay
            $reserved = layaway_reserved($bd, $company_id, $item, $center);
            if (!$r || round((float) $r['T637CantEntrada'] - (float) $r['T637CantSalida'] - $reserved - $quantity, 4) < 0) {
                throw new DocError(str_replace('{c}', $item, 'No se puede anular: las existencias de {c} ya salieron')
                    . ($reserved > 0 ? ' o están apartadas. Hay ' . num_format($reserved, 2) . ' apartadas.' : '.'));
            }
        }
        foreach ($lines as $l) {
            if ($l['articulo_tipo'] !== '1') {
                continue;
            }
            $center = $l['bodega'] === '' ? '00' : $l['bodega'];
            $sel->execute([$company_id, $l['codigo_articulo'], $center]);
            $r = $sel->fetch();
            $upd->execute([
                num_legacy(max(0.0, (float) $r['T637CantEntrada'] - (float) $l['cantidad']), 4),
                num_legacy((float) $r['T637TotalEntrada'] - ((float) $l['cantidad'] * (float) $l['costo'] - (float) $l['descuento']), 4),
                $company_id, $l['codigo_articulo'], $center,
            ]);
            stock_settle($bd, $company_id, (string) $l['codigo_articulo'], (string) $center, true);
        }
        exit_average($bd, $company_id, array_filter($lines, fn(array $l): bool => $l['articulo_tipo'] === '1'));

        $st = $bd->prepare(
            "SELECT DISTINCT m.T106CodTipoDoc, m.T106SubNumeroDoc,
                    EXISTS (
                        SELECT 1 FROM T620CONCEPTOCONTAB c
                        WHERE c.T620CodEmpresa = m.T106CodEmpresa AND c.T620Agno = m.T106Agno
                          AND c.T620CodTipoDocContab = m.T106CodTipoDoc
                          AND c.T620CodProceso = '1' AND c.T620TipoTransaccion = ?
                    ) AND NOT EXISTS (
                        SELECT 1 FROM T620CONCEPTOCONTAB c
                        WHERE c.T620CodEmpresa = m.T106CodEmpresa AND c.T620Agno = m.T106Agno
                          AND c.T620CodTipoDocContab = m.T106CodTipoDoc
                          AND (c.T620CodProceso <> '1' OR c.T620TipoTransaccion <> ?)
                    ) AS configurado
             FROM T106MOVIMIENTO m
             JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno
               AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
             WHERE m.T106CodEmpresa = ? AND m.T106Agno = ? AND m.T106NumeroDoc = ? AND m.T106CodSubTipoDoc = ?
               AND m.T106Fecha = ? AND (m.T106SubNumeroDoc LIKE 'SORI:%' OR m.T106Nit = ?)
               AND h.T104Aplicacion = 'FACTURACIO'"
        );
        $st->execute([$type, $type, $company_id, $year, $num, $num, $d->format('d/m/Y'), $p['T611CodProveedor']]);
        $posted_done = [];
        $legacy = [];
        $has_legacy = false;
        $source = 'SORI:BUY:' . $type;
        foreach ($st->fetchAll() as $entry) {
            $marker = trim((string) $entry['T106SubNumeroDoc']);
            $entry_type = $entry['T106CodTipoDoc'];
            if (str_starts_with($marker, 'SORI:BUY:') || str_starts_with($marker, 'SORI:SALE:')) {
                if ($marker === $source) {
                    $posted_done[$entry_type] = $entry_type;
                }
                continue;
            }
            $has_legacy = true;
            if ((int) $entry['configurado']) {
                $legacy[$entry_type] = $entry_type;
            }
        }
        $matches = $posted_done ?: $legacy;
        if (count($matches) > 1 || (!$matches && $has_legacy)) {
            throw new DocError('No se pudo identificar el asiento de la compra. La compra sigue activa.');
        }
        if ($matches) {
            money_reconciled_stop($bd, $company_id, $year, (string) reset($matches), $num);
            $clave = [$company_id, $year, reset($matches), $num];
            $bd->prepare('DELETE FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ?')->execute($clave);
            $bd->prepare('DELETE FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?')->execute($clave);
        }

        $bd->prepare("UPDATE T611DOCUMENTO SET T611Anular = 'S' WHERE T611CodEmpresa = ? AND T611Agno = ? AND T611TipoTransaccion = ? AND T611NumeroDoc = ?")
            ->execute([$company_id, $year, $type, $num]);
        audit($bd, $typed_by, 'ANULACION COMPRA ' . $type . '-' . $num, '3');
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
        error_log('ERROR: [1/2] purchase not cancelled');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo anular la compra.'];
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $year, 'k2' => $type, 'k3' => $num], 'aviso' => 'La compra quedó anulada.'];
}
