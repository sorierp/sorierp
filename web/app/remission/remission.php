<?php
// SORI writes: the delivery note (remision). Goods leave the warehouse now and are invoiced later, in full or in parts.
// It moves stock like an invoice and posts no accounting; the invoice that takes it posts the sale.
// FILE: app/remission/remission.php
declare(strict_types=1);

// Quantity of a line still waiting for an invoice or a return
function remission_open_qty(array $line): float
{
    return round((float) $line['Cantidad'] - (float) $line['Facturado'] - (float) $line['Devuelto'], 2);
}

// Header and lines of a delivery note, or null
function remission_read(PDO $bd, string $company_id, string $number, bool $lock = false): ?array
{
    $suffix = $lock ? ' FOR UPDATE' : '';
    $st = $bd->prepare('SELECT * FROM SORI_REMISION WHERE Empresa = ? AND Numero = ?' . $suffix);
    $st->execute([$company_id, $number]);
    $head = $st->fetch();
    if (!$head) {
        return null;
    }
    $st = $bd->prepare('SELECT d.*, (SELECT TRIM(c.T603Nombre) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.Empresa AND c.T603Codigo = d.Concepto
                ORDER BY c.T603CodTemporada LIMIT 1) AS Nombre,
                (SELECT c.T603Tipo FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.Empresa AND c.T603Codigo = d.Concepto LIMIT 1) AS Tipo
            FROM SORI_REMISIONDET d WHERE d.Empresa = ? AND d.Numero = ? ORDER BY CAST(d.Consecutivo AS UNSIGNED)' . $suffix);
    $st->execute([$company_id, $number]);
    $head['lineas'] = $st->fetchAll();
    return $head;
}

// Save a delivery note: header, lines, stock out and audit, in one transaction.
// Returns ['claves' => [...]] to open it, or ['error' => message].
function remission_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    // The common line checks are shared with the invoice; a delivery note has no prefix or payment method of its own
    $input['prefijo'] = (string) $bd->query('SELECT T629Codigo FROM T629PREFIJO ORDER BY CAST(T629Codigo AS UNSIGNED) LIMIT 1')->fetchColumn();
    $input['pago'] = (string) $bd->query('SELECT T616Codigo FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED) LIMIT 1')->fetchColumn();
    $v = doc_validate($bd, $input, $company_id, 'remisiones');
    if (isset($v['error'])) {
        return $v;
    }
    $v['credito'] = false;
    $st = $bd->prepare('SELECT T10ValidarCosto FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $cfg = $st->fetch() ?: [];

    $lock = number_lock($bd, 'rem', $company_id, '');
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo; si sigue igual, avise al administrador.'];
    }
    try {
        $bd->beginTransaction();
        $error = invoice_verify($bd, $v, $cfg);
        if ($error !== null) {
            $bd->rollBack();
            return ['error' => $error];
        }
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Numero AS UNSIGNED)), 0) + 1 FROM SORI_REMISION WHERE Empresa = ?');
        $st->execute([$company_id]);
        $num = (string) (int) $st->fetchColumn();
        $bd->prepare('INSERT INTO SORI_REMISION (Empresa, Numero, Fecha, Tercero, Detalle, Anulada, Digita, Hora) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$company_id, $num, $v['fecha'], $v['nit'], $v['detalle'] === '' ? ' ' : $v['detalle'], 'N', $typed_by, date('H:i')]);
        $ins = $bd->prepare('INSERT INTO SORI_REMISIONDET (Empresa, Numero, Consecutivo, Concepto, Cantidad, Valor, ValorIVA, PorcIVA, Descuento, Bodega, Costo)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($v['articulos'] as $i => $it) {
            $ins->execute([$company_id, $num, (string) ($i + 1), $it['codigo_articulo'], num_legacy($it['cantidad'], 2), num_legacy($it['base'], 4),
                num_legacy($it['iva'], 6), num_legacy($it['tarifa'], 2), num_legacy($it['desc'], 4), $it['bodega'], num_legacy($it['costo'], 4)]);
        }
        stock_out($bd, $company_id, $v['articulos']);
        audit($bd, $typed_by, 'REMISION ' . $num);
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] delivery note not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la remisión. Revise los datos e intente de nuevo; si sigue igual, avise al administrador.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $num]];
}

// Lines of the delivery note as stock items, for the quantity given per line (consecutive => quantity)
function remission_items(array $lines, array $quantities): array
{
    $items = [];
    foreach ($lines as $l) {
        $q = $quantities[$l['Consecutivo']] ?? 0.0;
        if ($q > 0) {
            $items[] = ['codigo_articulo' => $l['Concepto'], 'cantidad' => $q, 'costo' => (float) $l['Costo'], 'bodega' => trim((string) $l['Bodega']),
                'tipo' => trim((string) $l['Tipo'])];
        }
    }
    return $items;
}

// Cancel a delivery note that nothing has taken yet: stock goes back
function remission_cancel(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $num = field($input['k1'] ?? '');
    try {
        $bd->beginTransaction();
        periods_lock($bd, $company_id);
        $r = remission_read($bd, $company_id, $num, true);
        if ($r === null) {
            $bd->rollBack();
            return ['error' => 'Remisión no encontrada.'];
        }
        if ($r['Anulada'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La remisión ya está anulada.'];
        }
        $d = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $r['Fecha']));
        $lock_message = $d === false ? 'La remisión tiene una fecha no válida.' : period_locked($bd, $company_id, $d);
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }
        foreach ($r['lineas'] as $l) {
            if ((float) $l['Facturado'] > 0 || (float) $l['Devuelto'] > 0) {
                $bd->rollBack();
                return ['error' => 'La remisión ya tiene facturas o devoluciones y no se puede anular.'];
            }
        }
        $quantities = [];
        foreach ($r['lineas'] as $l) {
            $quantities[$l['Consecutivo']] = (float) $l['Cantidad'];
        }
        stock_restore($bd, $company_id, remission_items($r['lineas'], $quantities));
        $bd->prepare("UPDATE SORI_REMISION SET Anulada = 'S' WHERE Empresa = ? AND Numero = ?")->execute([$company_id, $num]);
        audit($bd, $typed_by, 'ANULACION REMISION ' . $num, '3');
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] delivery note not cancelled');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo anular la remisión.'];
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $num], 'aviso' => 'La remisión quedó anulada.'];
}

// Return goods of a delivery note (not yet invoiced): input 'devolver' is consecutive => quantity
function remission_return(PDO $bd, string $typed_by, string $num, array $input): array
{
    $company_id = company_code($bd);
    $asked = [];
    foreach ((array) ($input['devolver'] ?? []) as $consec => $q) {
        $q = return_quantity(field($q));
        if ($q === null) {
            return ['error' => 'Cantidad no válida. Use hasta dos decimales.'];
        }
        if ($q > 0) {
            $asked[field((string) $consec)] = $q;
        }
    }
    if (!$asked) {
        return ['error' => 'Indique la cantidad que devuelve.'];
    }
    try {
        $bd->beginTransaction();
        periods_lock($bd, $company_id);
        $r = remission_read($bd, $company_id, $num, true);
        if ($r === null || $r['Anulada'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La remisión no existe o está anulada.'];
        }
        $lock_message = period_locked($bd, $company_id, new DateTimeImmutable('today'));
        if ($lock_message !== null) {
            $bd->rollBack();
            return ['error' => $lock_message];
        }
        $by_line = array_column($r['lineas'], null, 'Consecutivo');
        foreach ($asked as $consec => $q) {
            if (!isset($by_line[$consec])) {
                $bd->rollBack();
                return ['error' => 'Línea no encontrada.'];
            }
            if ($q > remission_open_qty($by_line[$consec])) {
                $bd->rollBack();
                return ['error' => 'La cantidad supera lo que falta por facturar de la línea ' . $consec . '.'];
            }
        }
        $items = remission_items($r['lineas'], $asked);
        stock_restore($bd, $company_id, $items);
        $date = date('Y-m-d');
        $entry = $bd->prepare('INSERT INTO SORI_REMISIONDEV (Empresa, Numero, Fecha, Concepto, Bodega, Cantidad)
            VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($items as $item) {
            if ($item['tipo'] === '1') {
                $entry->execute([$company_id, $num, $date, $item['codigo_articulo'], $item['bodega'], num_legacy($item['cantidad'], 2)]);
            }
        }
        $upd = $bd->prepare('UPDATE SORI_REMISIONDET SET Devuelto = ? WHERE Empresa = ? AND Numero = ? AND Consecutivo = ?');
        foreach ($asked as $consec => $q) {
            $upd->execute([num_legacy((float) $by_line[$consec]['Devuelto'] + $q, 2), $company_id, $num, $consec]);
        }
        audit($bd, $typed_by, 'DEVOLUCION REMISION ' . $num, '3');
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] delivery note return not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la devolución.'];
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $num], 'aviso' => 'La devolución quedó registrada.'];
}

// A selection comes from the invoice page or from an existing single-remission link.
function remission_numbers(string|array $selection): array
{
    $numbers = is_array($selection) ? $selection : explode(',', $selection);
    if (count($numbers) > 200) {
        return [];
    }
    $unique = [];
    foreach ($numbers as $raw) {
        $number = field($raw);
        if (!preg_match('/^[0-9]{1,10}$/D', $number)) {
            return [];
        }
        $unique[] = $number;
    }
    return array_values(array_unique($unique));
}

// Pending delivery notes available for the customer of the current selection.
function remission_choices(PDO $bd, string $company, string $tax_id): array
{
    $open = num_sql('d.Cantidad') . ' - ' . num_sql('d.Facturado') . ' - ' . num_sql('d.Devuelto');
    $st = $bd->prepare("SELECT r.Numero, r.Fecha FROM SORI_REMISION r
        WHERE r.Empresa = ? AND r.Tercero = ? AND r.Anulada <> 'S'
        AND EXISTS (SELECT 1 FROM SORI_REMISIONDET d WHERE d.Empresa = r.Empresa AND d.Numero = r.Numero AND $open > 0)
        ORDER BY CAST(r.Numero AS UNSIGNED) DESC");
    $st->execute([$company, $tax_id]);
    return $st->fetchAll();
}

// Data to fill the invoice form from the selected delivery notes.
function remission_forinvoice(PDO $bd, string|array $selection): array
{
    $numbers = remission_numbers($selection);
    if (!$numbers) {
        return ['error' => 'Seleccione al menos una remisión válida.'];
    }
    $company = company_code($bd);
    $tax_id = null;
    $form = ['remision' => implode(',', $numbers), 'detalle' => count($numbers) === 1 ? 'Remisión ' . $numbers[0] : 'Remisiones de cliente',
        'articulo' => [], 'cantidad' => [], 'valor' => [], 'descuento' => [], 'bodega' => [], 'remision_linea' => [],
        'remision_iva' => [], 'remision_nombre' => [], 'remision_base' => [], 'remision_iva_unitario' => [], 'remision_descuento_unitario' => []];
    foreach ($numbers as $number) {
        $r = remission_read($bd, $company, $number);
        if ($r === null || $r['Anulada'] === 'S') {
            return ['error' => 'La remisión ' . $number . ' no existe o está anulada.'];
        }
        $tax_id ??= $r['Tercero'];
        if ($r['Tercero'] !== $tax_id) {
            return ['error' => 'Seleccione remisiones del mismo tercero.'];
        }
        $pending = false;
        foreach ($r['lineas'] as $l) {
            $open = remission_open_qty($l);
            if ($open <= 0) {
                continue;
            }
            $pending = true;
            $rate = (float) $l['PorcIVA'];
            $form['articulo'][] = $l['Concepto'];
            $form['cantidad'][] = num_legacy($open, 2);
            $base = (float) $l['Valor'];
            $form['valor'][] = $rate === 0.0 ? num_legacy($base, 4) : num_legacy(round($base * (1 + $rate / 100), 2), 2);
            $form['descuento'][] = num_legacy(discount_with_vat($open, (float) $l['Valor'], $rate, (float) $l['ValorIVA'] * $open / (float) $l['Cantidad'], (float) $l['Descuento'] * $open / (float) $l['Cantidad']), 2);
            $form['bodega'][] = trim((string) $l['Bodega']);
            $form['remision_linea'][] = $number . ':' . $l['Consecutivo'];
            $form['remision_iva'][] = num_legacy($rate, 2);
            $form['remision_base'][] = (string) $l['Valor'];
            $form['remision_iva_unitario'][] = (string) ((float) $l['ValorIVA'] / (float) $l['Cantidad']);
            $form['remision_descuento_unitario'][] = (string) ((float) $l['Descuento'] / (float) $l['Cantidad']);
            $form['remision_nombre'][] = (string) $l['Nombre'];
        }
        if (!$pending) {
            return ['error' => 'La remisión ' . $number . ' no tiene nada pendiente por facturar.'];
        }
    }
    $form['tercero'] = $tax_id;
    $form['remision_opciones'] = remission_choices($bd, $company, $tax_id);
    return ['anterior' => $form];
}

// Inside the invoice transaction: replace the checked lines by the delivery note ones.
// The invoice then takes price, discount, cost and warehouse from the delivery note; stock is not moved again.
// Returns an error message, or null. $v is changed in place.
function remission_apply(PDO $bd, array &$v, array $input): ?string
{
    $numbers = remission_numbers(field($input['remision'] ?? ''));
    $links = array_values((array) ($input['remision_linea'] ?? []));
    if (!$numbers || count($links) !== count($v['articulos'])) {
        return 'Los ítems de la factura no coinciden con las remisiones.';
    }
    $sources = [];
    foreach ($links as $i => $link) {
        $parts = explode(':', field($link), 2);
        if (count($parts) === 1 && count($numbers) === 1) {
            $parts = [$numbers[0], $parts[0]];
        }
        if (count($parts) !== 2 || !in_array($parts[0], $numbers, true) || !preg_match('/^[0-9]{1,5}$/D', $parts[1])) {
            return 'Los ítems de la factura no coinciden con las remisiones.';
        }
        $sources[$i] = $parts;
    }

    // Lock in one order even when two invoices select the same notes in a different order.
    $selected = array_unique(array_column($sources, 0));
    sort($selected, SORT_STRING);
    $by_line = [];
    foreach ($selected as $number) {
        $r = remission_read($bd, $v['empresa_id'], $number, true);
        if ($r === null || $r['Anulada'] === 'S') {
            return 'La remisión ' . $number . ' no existe o está anulada.';
        }
        if ($r['Tercero'] !== $v['nit']) {
            return 'La factura debe ser del mismo tercero de las remisiones.';
        }
        // Both dates are dd/mm/yyyy
        $day = static fn(string $date): string => implode('', array_reverse(explode('/', trim($date))));
        if ($day((string) $v['fecha']) < $day((string) $r['Fecha'])) {
            return 'La fecha de la factura es anterior a la de la remisión ' . $number . '.';
        }
        $by_line[$number] = array_column($r['lineas'], null, 'Consecutivo');
    }
    $taken = [];
    $prices = [];
    $total = 0.0;
    $total_vat = 0.0;
    $total_discount = 0.0;
    foreach ($v['articulos'] as $i => $it) {
        [$number, $consec] = $sources[$i];
        $l = $by_line[$number][$consec] ?? null;
        if ($l === null || $l['Concepto'] !== $it['codigo_articulo']) {
            return 'Los ítems de la factura no coinciden con la remisión.';
        }
        $taken[$number][$consec] = ($taken[$number][$consec] ?? 0.0) + $it['cantidad'];
        if ($taken[$number][$consec] > remission_open_qty($l) + 0.0001) {
            return str_replace('{n}', (string) ($i + 1), 'La cantidad del ítem {n} supera lo que falta por facturar de la remisión.');
        }
        $base = (float) $l['Valor'];
        $price = number_format($base, 4, '.', '');
        if (($prices[$it['codigo_articulo']] ??= $price) !== $price) {
            return 'El producto ' . $it['codigo_articulo'] . ' tiene precios distintos en las remisiones. Factúrelas por separado.';
        }
        $vat = round((float) $l['ValorIVA'] * $it['cantidad'] / (float) $l['Cantidad'], 6);
        $desc = round((float) $l['Descuento'] * $it['cantidad'] / (float) $l['Cantidad'], 4);
        $v['articulos'][$i] = [...$it, 'base' => $base, 'iva' => $vat, 'desc' => $desc, 'tarifa' => (float) $l['PorcIVA'],
            'costo' => (float) $l['Costo'], 'bodega' => trim((string) $l['Bodega']), 'remision_numero' => $number, 'remision_linea' => $consec, 'tipo' => trim((string) $l['Tipo'])];
        $total += $it['cantidad'] * $base + $vat - $desc;
        $total_vat += $vat;
        $total_discount += $desc;
    }
    if (round($total, 2) > MONEY_MAX || round($total + $total_discount, 2) > MONEY_MAX) {
        return 'El total del documento supera ' . MONEY_LIMIT . '.';
    }
    $v['total'] = round($total + HALF_CENT, 2);
    $v['total_iva'] = $total_vat;
    $v['total_descuento'] = $total_discount;
    return null;
}

// Inside the invoice transaction: record what the invoice took from the delivery note
function remission_link(PDO $bd, string $company_id, array $items, string $doc_prefix, string $invoice_number): void
{
    $sel = $bd->prepare('SELECT Facturado FROM SORI_REMISIONDET WHERE Empresa = ? AND Numero = ? AND Consecutivo = ? FOR UPDATE');
    $upd = $bd->prepare('UPDATE SORI_REMISIONDET SET Facturado = ? WHERE Empresa = ? AND Numero = ? AND Consecutivo = ?');
    $ins = $bd->prepare('INSERT INTO SORI_REMISIONFAC (Empresa, Numero, Consecutivo, Prefijo, NumFactura, Cantidad) VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE Cantidad = VALUES(Cantidad) + Cantidad');
    foreach ($items as $it) {
        $number = $it['remision_numero'];
        $consec = $it['remision_linea'];
        $sel->execute([$company_id, $number, $consec]);
        $done = (float) $sel->fetchColumn();
        $upd->execute([num_legacy($done + $it['cantidad'], 2), $company_id, $number, $consec]);
        $ins->execute([$company_id, $number, $consec, $doc_prefix, $invoice_number, num_legacy($it['cantidad'], 2)]);
    }
}

// Inside the invoice cancellation: give back to the delivery notes what this invoice took.
// Returns the quantity of each product that left with the delivery notes: the invoice did not take that stock.
function remission_unlink(PDO $bd, string $company_id, string $doc_prefix, string $invoice_number): array
{
    $st = $bd->prepare('SELECT Numero, Consecutivo, Cantidad FROM SORI_REMISIONFAC WHERE Empresa = ? AND Prefijo = ? AND NumFactura = ? FOR UPDATE');
    $st->execute([$company_id, $doc_prefix, $invoice_number]);
    $rows = $st->fetchAll();
    $delivered = [];
    $sel = $bd->prepare('SELECT Facturado, Concepto FROM SORI_REMISIONDET WHERE Empresa = ? AND Numero = ? AND Consecutivo = ? FOR UPDATE');
    $upd = $bd->prepare('UPDATE SORI_REMISIONDET SET Facturado = ? WHERE Empresa = ? AND Numero = ? AND Consecutivo = ?');
    foreach ($rows as $row) {
        $sel->execute([$company_id, $row['Numero'], $row['Consecutivo']]);
        $line = $sel->fetch();
        if (!$line) {
            continue;
        }
        $upd->execute([num_legacy(max(0.0, (float) $line['Facturado'] - (float) $row['Cantidad']), 2), $company_id, $row['Numero'], $row['Consecutivo']]);
        $delivered[$line['Concepto']] = ($delivered[$line['Concepto']] ?? 0.0) + (float) $row['Cantidad'];
    }
    $bd->prepare('DELETE FROM SORI_REMISIONFAC WHERE Empresa = ? AND Prefijo = ? AND NumFactura = ?')->execute([$company_id, $doc_prefix, $invoice_number]);
    return $delivered;
}
