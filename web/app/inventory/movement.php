<?php
// SORI writes: inventory movements without accounting. They follow the previous program, checked against real data:
// the entry (opening balances, adjustment) and the exit (write-off) are a T611 document with lines in T612 that moves the warehouse totals T637;
// the transfer is two documents with the same number (exit type and entry type) and one T633 row. None of these types has accounting setup.
// FILE: app/inventory/movement.php
declare(strict_types=1);

// Document types each class offers: entry or exit types that are not purchase, transfer or package, and without their own prefix
function movement_types(PDO $bd, string $kind): array
{
    $st = $bd->prepare("SELECT T617Codigo AS codigo, T617Nombre AS nombre FROM T617TIPOTRANSACCION
        WHERE T617Tipo = ? AND T617Activo = 'S' AND TRIM(T617Prefijo) = '' AND T617Nombre NOT LIKE 'COMPRA%'
          AND T617Nombre NOT LIKE '%TRASLADO%' AND T617Nombre NOT LIKE '%PAQUETE%' ORDER BY CAST(T617Codigo AS UNSIGNED)");
    $st->execute([$kind === 'entrada' ? 'E' : 'S']);
    return $st->fetchAll();
}

function movement_warehouses(PDO $bd, string $company_id): array
{
    $st = $bd->prepare("SELECT TRIM(T24CodCentro) AS codigo, T24Nombre AS nombre FROM T24CENTROCOSTO
        WHERE T24CodEmpresa = ? AND T24EsBodega = 'S' ORDER BY T24CodCentro");
    $st->execute([$company_id]);
    return $st->fetchAll();
}

function movement_options(PDO $bd): array
{
    return [
        'tipos_entrada' => movement_types($bd, 'entrada'),
        'tipos_salida' => movement_types($bd, 'salida'),
        'bodegas' => movement_warehouses($bd, company_code($bd)),
    ];
}

// Read and validate the lines. Entry: typed cost. Exit and transfer: average cost of the item.
// Only warehouse items (type 1) move. Returns ['lineas' => [...]] or ['error' => message].
function movement_lines(PDO $bd, string $company_id, array $input, string $kind, ?string $fixed_warehouse = null, int $max_lines = 200, int $quantity_decimals = 2): array
{
    foreach (['articulo', 'cantidad'] as $k) {
        if (!isset($input[$k]) || !is_array($input[$k])) {
            return ['error' => 'Agregue al menos un ítem.'];
        }
    }
    $codes = array_values($input['articulo']);
    if (!$codes || count($codes) > $max_lines) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    $warehouses = array_column(movement_warehouses($bd, $company_id), 'codigo');
    $sel = $bd->prepare("SELECT c.T603Codigo AS codigo, TRIM(c.T603Tipo) AS tipo, c.T603CostoPromedio AS costo_promedio, v.T630CodTipoIVA AS iva_tipo, v.T630ValorIVA AS iva
        FROM T603CONCEPTO c LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada
             AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = '1'" . ITEM_VAT_JOIN . "
        WHERE c.T603CodEmpresa = ? AND c.T603Codigo = ? LIMIT 1");
    $lines = [];
    foreach ($codes as $i => $item_code) {
        $n = $i + 1;
        $item_code = field($item_code);
        if ($item_code === '' && field($input['cantidad'][$i] ?? '') === '') {
            continue;
        }
        $sel->execute([$company_id, $item_code]);
        $c = $sel->fetch();
        if (!$c) {
            return ['error' => str_replace('{c}', $item_code, 'Concepto no encontrado: {c}')];
        }
        $item_code = trim((string) $c['codigo']);
        if ($c['tipo'] !== '1') {
            return ['error' => str_replace('{n}', (string) $n, 'El ítem {n} no es un artículo de bodega.')];
        }
        $quantity = decimal_pos($input['cantidad'][$i] ?? null, decimals: $quantity_decimals, exact: true);
        if ($quantity === null || $quantity > 99999) {
            return ['error' => str_replace('{n}', (string) $n, 'Cantidad no válida en el ítem {n}.')];
        }
        $warehouse = $fixed_warehouse ?? field($input['bodega'][$i] ?? '');
        $warehouse = $warehouse === '' ? '00' : $warehouse;
        if (!in_array($warehouse, $warehouses, true)) {
            return ['error' => str_replace('{n}', (string) $n, 'Bodega no válida en el ítem {n}.')];
        }
        if ($kind === 'entrada') {
            $cost = money_pos($input['valor'][$i] ?? '', true);
            if ($cost === null) {
                return ['error' => str_replace('{n}', (string) $n, 'Valor no válido en el ítem {n}.')];
            }
        } else {
            $cost = max(0.0, (float) $c['costo_promedio']);
        }
        // The transfer carries no tax; entry and exit compute it with the item rate
        $rate = $kind === 'traslado' ? 0.0 : vat_rate($c['iva_tipo'], $c['iva']);
        $lines[] = [
            'codigo_articulo' => $item_code, 'cantidad' => $quantity, 'costo' => $cost, 'tarifa' => $rate,
            'iva' => round($quantity * $cost * $rate / 100, 2), 'bodega' => $warehouse, 'tipo' => '1',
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

// Message if any warehouse lacks stock for the exits, or null. Two lines of the same item and warehouse add up.
// Goods set aside by POS layaways stay, unless the exit records what a physical count did not find.
function movement_stock(PDO $bd, string $company_id, array $lines, bool $keep_reserved = true): ?string
{
    $st = $bd->prepare('SELECT ' . num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida')
        . ' FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
    $order_doc = [];
    foreach ($lines as $i => $l) {
        $k = $l['codigo_articulo'] . '|' . $l['bodega'];
        $order_doc[$k] = ($order_doc[$k] ?? 0.0) + $l['cantidad'];
        $st->execute([$company_id, $l['codigo_articulo'], $l['bodega']]);
        $on_hand = (float) $st->fetchColumn();
        $reserved = $keep_reserved ? layaway_reserved($bd, $company_id, $l['codigo_articulo'], $l['bodega']) : 0.0;
        if (round($on_hand - $reserved - $order_doc[$k], 4) < 0) {
            return str_replace('{n}', (string) ($i + 1), 'No hay existencias suficientes para el ítem {n}.')
                . ($reserved > 0 ? ' Hay ' . num_format($reserved, 2) . ' apartadas.' : '');
        }
    }
    return null;
}

// T611 header of a movement: no due date, withholding or payment. $num_factura is the transfer number or '0'.
function movement_doc(PDO $bd, string $company_id, string $type, string $num, string $date, string $tax_id, array $lines, string $concept, string $invoice_number, string $typed_by): float
{
    $base = 0.0;
    $vat = 0.0;
    foreach ($lines as $l) {
        $base += $l['cantidad'] * $l['costo'];
        $vat += $l['iva'];
    }
    $header = [
        'T611CodEmpresa' => $company_id, 'T611Agno' => substr($date, 6, 4), 'T611TipoTransaccion' => $type, 'T611NumeroDoc' => $num, 'T611Fecha' => $date,
        'T611CodProveedor' => $tax_id, 'T611ValorBase' => num_legacy($base, 4), 'T611ValorIVA' => num_legacy($vat, 2), 'T611ValorDescuento' => '0',
        'T611ValorTtFactura' => num_legacy($base + $vat, 4), 'T611FormaPago' => '1', 'T611FechaVence' => $date, 'T611Concepto' => $concept === '' ? ' ' : $concept,
        'T611Prefijo' => ' ', 'T611NumFactura' => $invoice_number, 'T611Anular' => 'N', 'T611FechaPago' => ' ', 'T611ValorReteRenta' => '0',
        'T611ValorReteIVA' => '0', 'T611ValorReteICA' => '0', 'T611PorcRenta' => '0', 'T611PorcIVA' => '0', 'T611PorcICA' => '0', 'T611Consecutivo' => ' ',
        'T611Digita' => $typed_by, 'T611Impresa' => 'N', 'T611OtroDescuento' => '0', 'T611Hora' => date('H:i'), 'T611FechaDevol' => ' ', 'T611Obra' => ' ',
        'T611Vendedor' => ' ', 'T611Conductor' => ' ', 'T611PorcOtro' => '0', 'T611CUFE' => ' ', 'T611PdfCufe' => ' ', 'T611PorcAUIAdmon' => '0',
        'T611AUIAdmon' => '0', 'T611PorcAUIImprevisto' => '0', 'T611AUIImprevisto' => '0', 'T611PorcAUIUtilidad' => '0', 'T611AUIUtilidad' => '0',
        'T611PorcAUIIVA' => '0', 'T611AUIIVA' => '0', 'T611DescuentoCom' => '0', 'T611Moneda' => 'COP',
    ];
    $bd->prepare('INSERT INTO T611DOCUMENTO (' . implode(', ', array_keys($header)) . ') VALUES (' . implode(', ', array_fill(0, count($header), '?')) . ')')
        ->execute(array_values($header));
    $ins = $bd->prepare("INSERT INTO T612MOVIMIENTO (T612CodEmpresa, T612Agno, T612TipoTransaccion, T612NumeroDoc, T612CodArticulo, T612Cantidad, T612ValorArticulo,
            T612ValorDescuento, T612ValorIVA, T612SubCodConcepto, T612Consecutivo, T612CodCentro, T612PorcIVA, T612Digita, T612ValorVenta, T612CodMetro2, T612NumMetro2,
            T612ValorFlete, T612ValorVentaAct, T612FechaVence, T612Lote, T612ValorBaseCafe, T612BonificaCafe, T612PorcTara, T612PorcFR, T612PorcHumedad, T612PorcKgBruto,
            T612BrocaBase, T612Broca, T612HumedBase, T612BaseFR, T612PorcIVA2, T612ValorIVA2)
        VALUES (?, ?, ?, ?, ?, ?, ?, '0', ?, ' ', ?, ?, ?, ?, ?, ' ', ' ', '0', '0', '01/01/1900', ' ', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0')");
    foreach ($lines as $i => $l) {
        $ins->execute([
            $company_id, substr($date, 6, 4), $type, $num, $l['codigo_articulo'], num_legacy($l['cantidad'], 4), num_legacy($l['costo'], 4),
            num_legacy($l['iva'], 2), (string) ($i + 1), $l['bodega'], num_legacy($l['tarifa'], 2), $typed_by, num_legacy($l['costo'], 4),
        ]);
    }
    return $base + $vat;
}

// Valid, non-future dd/mm/yyyy date, or an error message
function movement_date(string $date): DateTimeImmutable|string
{
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $date);
    if ($d === false || $d->format('d/m/Y') !== $date) {
        return 'Fecha no válida.';
    }
    return $d > new DateTimeImmutable('today') ? 'La fecha no puede ser futura.' : $d;
}

// Save an inventory entry or exit. One transaction: if anything fails, nothing is saved.
// Returns ['claves' => ['tipo' => ..., 'numero' => ...], 'aviso' => text] or ['error' => message].
function movement_save(PDO $bd, string $typed_by, array $input, string $kind, int $max_lines = 200, bool $purchase = true, int $quantity_decimals = 2, bool $counted = false): array
{
    $company_id = company_code($bd);
    $audit_user = $typed_by;
    $typed_by = substr($typed_by, 0, 20);
    $type = field($input['tipo'] ?? '');
    if (!in_array($type, array_column(movement_types($bd, $kind), 'codigo'), true)) {
        return ['error' => 'Tipo de movimiento no válido.'];
    }
    $tax_id = field($input['tercero'] ?? '');
    $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $tax_id]);
    if ($tax_id === '' || !$st->fetchColumn()) {
        return ['error' => 'Tercero no encontrado.'];
    }
    $d = movement_date(field($input['fecha'] ?? ''));
    if (is_string($d)) {
        return ['error' => $d];
    }
    $concept = field($input['concepto'] ?? '');
    if (text_len($concept) > 255) {
        return ['error' => 'La observación es muy larga.'];
    }
    $r = movement_lines($bd, $company_id, $input, $kind, max_lines: $max_lines, quantity_decimals: $quantity_decimals);
    if (isset($r['error'])) {
        return $r;
    }
    $lines = $r['lineas'];

    $lock = number_lock($bd, 'mov', $company_id, $type);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $message = period_locked($bd, $company_id, $d);
        if ($message === null && $kind === 'salida') {
            $message = movement_stock($bd, $company_id, $lines, !$counted);
        }
        if ($message !== null) {
            $bd->rollBack();
            return ['error' => $message];
        }
        $num = number_bytype($bd, $company_id, $type);
        movement_doc($bd, $company_id, $type, $num, $d->format('d/m/Y'), $tax_id, $lines, $concept, '0', $typed_by);
        if ($kind === 'entrada') {
            stock_in($bd, $company_id, $lines);
            // As in the purchase: the average cost comes from the warehouse totals and the last cost is the line cost.
            // A count adjustment is not a purchase and keeps the last cost.
            $save_cost = $bd->prepare('UPDATE T603CONCEPTO SET T603UltValorCompra = COALESCE(?, T603UltValorCompra), T603CostoPromedio = COALESCE(?, T603CostoPromedio) WHERE T603CodEmpresa = ? AND T603Codigo = ?');
            foreach ($lines as $l) {
                $cost = entry_average($bd, $company_id, $lines, $l);
                $save_cost->execute([
                    $purchase ? num_legacy($l['costo'], 4) : null, $cost === null ? null : num_legacy($cost, 2), $company_id, $l['codigo_articulo'],
                ]);
            }
        } else {
            stock_out($bd, $company_id, $lines);
        }
        audit($bd, $audit_user, 'MOVIMIENTO ' . $type . '-' . $num);
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] movement not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el movimiento.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['tipo' => $type, 'numero' => $num], 'aviso' => str_replace('{n}', $num, 'Movimiento {n} guardado.')];
}

// Save a transfer between warehouses: exit and entry documents with the same number, and the T633 row. One transaction.
// Returns ['claves' => ['k0' => ..., 'k1' => year, 'k2' => number], 'aviso' => text] or ['error' => message].
function transfer_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $audit_user = $typed_by;
    $typed_by = substr($typed_by, 0, 20);
    $st = $bd->query("SELECT T617Codigo, T617Tipo FROM T617TIPOTRANSACCION WHERE T617Nombre LIKE '%TRASLADO%' AND T617Activo = 'S'");
    $types = ['E' => null, 'S' => null];
    foreach ($st->fetchAll() as $t) {
        $types[$t['T617Tipo']] ??= $t['T617Codigo'];
    }
    if ($types['E'] === null || $types['S'] === null) {
        return ['error' => 'La empresa no tiene los tipos de entrada y salida por traslado.'];
    }
    $tax_id = field($input['tercero'] ?? '');
    $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $tax_id]);
    if ($tax_id === '' || !$st->fetchColumn()) {
        return ['error' => 'Tercero no encontrado.'];
    }
    $d = movement_date(field($input['fecha'] ?? ''));
    if (is_string($d)) {
        return ['error' => $d];
    }
    $concept = field($input['concepto'] ?? '');
    if (text_len($concept) > 255) {
        return ['error' => 'La observación es muy larga.'];
    }
    $source = field($input['origen'] ?? '');
    $target = field($input['destino'] ?? '');
    $warehouses = array_column(movement_warehouses($bd, $company_id), 'codigo');
    if (!in_array($source, $warehouses, true) || !in_array($target, $warehouses, true) || $source === $target) {
        return ['error' => 'Elija dos bodegas distintas.'];
    }
    $r = movement_lines($bd, $company_id, $input, 'traslado', $source);
    if (isset($r['error'])) {
        return $r;
    }
    $output = $r['lineas'];
    $inputs = array_map(static fn(array $l): array => ['bodega' => $target] + $l, $output);

    $lock = number_lock($bd, 'tras', $company_id, $types['S']);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $message = period_locked($bd, $company_id, $d) ?? movement_stock($bd, $company_id, $output);
        if ($message !== null) {
            $bd->rollBack();
            return ['error' => $message];
        }
        // Both types share the number: the next of the two counters and of the documents already saved
        $ledger = 0;
        foreach ($types as $type) {
            $st = $bd->prepare('SELECT T617Consecutivo FROM T617TIPOTRANSACCION WHERE T617Codigo = ? FOR UPDATE');
            $st->execute([$type]);
            $ledger = max($ledger, (int) $st->fetchColumn());
            $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T611NumeroDoc AS UNSIGNED)), 0) FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = ?');
            $st->execute([$company_id, $type]);
            $ledger = max($ledger, (int) $st->fetchColumn());
        }
        $num = (string) ($ledger + 1);
        foreach ($types as $type) {
            $bd->prepare('UPDATE T617TIPOTRANSACCION SET T617Consecutivo = ? WHERE T617Codigo = ?')->execute([$num, $type]);
        }
        $year = $d->format('Y');
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T633Numero AS UNSIGNED)), 0) + 1 FROM T633TRASLADO WHERE T633CodEmpresa = ? AND T633Agno = ? FOR UPDATE');
        $st->execute([$company_id, $year]);
        $transfer_number = (string) (int) $st->fetchColumn();
        $date = $d->format('d/m/Y');
        movement_doc($bd, $company_id, $types['S'], $num, $date, $tax_id, $output, $concept, $transfer_number, $typed_by);
        stock_out($bd, $company_id, $output);
        $total = movement_doc($bd, $company_id, $types['E'], $num, $date, $tax_id, $inputs, $concept, $transfer_number, $typed_by);
        stock_in($bd, $company_id, $inputs);
        $bd->prepare("INSERT INTO T633TRASLADO (T633CodEmpresa, T633Agno, T633Numero, T633Fecha, T633ValorTotal, T633Anular, T633Concepto, T633NumEntrada, T633NumSalida,
                T633Digita, T634NumEnvio, T634NumConfirmacion, T633CodTercero) VALUES (?, ?, ?, ?, ?, 'N', ?, ?, ?, ?, ' ', ' ', ?)")
            ->execute([$company_id, $year, $transfer_number, $date, num_legacy($total, 2), $concept === '' ? ' ' : $concept, $num, $num, $typed_by, $tax_id]);
        audit($bd, $audit_user, 'TRASLADO ' . $year . '-' . $transfer_number);
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] transfer not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el traslado.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $year, 'k2' => $transfer_number], 'aviso' => str_replace('{n}', $transfer_number, 'Traslado {n} guardado.')];
}

// Items of a warehouse with their stock, for a physical count. Optional filter: codes that start with $prefix.
function count_items(PDO $bd, string $warehouse, string $prefix): array
{
    $st = $bd->prepare('SELECT s.T637CodConcepto AS code, (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = s.T637CodEmpresa AND p.T603Codigo = s.T637CodConcepto
            ORDER BY p.T603CodTemporada LIMIT 1) AS name, ' . num_sql('s.T637CantEntrada') . ' - ' . num_sql('s.T637CantSalida') . ' AS stock
        FROM T637TOTALES s WHERE s.T637CodEmpresa = ? AND s.T637CodCentro = ? AND s.T637CodConcepto LIKE ? ESCAPE \'!\' ORDER BY s.T637CodConcepto LIMIT 300');
    $pattern = strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $st->execute([company_code($bd), $warehouse, $pattern]);
    return $st->fetchAll();
}

// Apply a physical count: what was counted above the stock enters as an adjustment (at the average cost) and what was counted below leaves as a write-off.
// Input: bodega, tercero, fecha, conteo[code] = counted quantity (empty = not counted) and sistema[code] = stock shown. Returns ['ok' => text] or ['error' => text].
function count_apply(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $warehouse = field($input['bodega'] ?? '');
    $entry_types = movement_types($bd, 'entrada');
    $exit_types = movement_types($bd, 'salida');
    $pick = static function (array $types, string $word): ?string {
        foreach ($types as $t) {
            if (stripos((string) $t['nombre'], $word) !== false) {
                return (string) $t['codigo'];
            }
        }
        return null;
    };
    $entry_type = $pick($entry_types, 'AJUSTE');
    $exit_type = $pick($exit_types, 'BAJA');
    if ($entry_type === null || $exit_type === null) {
        return ['error' => 'Faltan los tipos de movimiento de ajuste o de baja en la configuración.'];
    }
    $stock = $bd->prepare('SELECT ' . num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida') . ' FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?');
    $cost = $bd->prepare('SELECT T603CostoPromedio FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? LIMIT 1');
    $in = ['articulo' => [], 'cantidad' => [], 'valor' => [], 'bodega' => []];
    $out = ['articulo' => [], 'cantidad' => [], 'bodega' => []];
    foreach ((array) ($input['conteo'] ?? []) as $code => $text) {
        $text = field($text);
        if ($text === '') {
            continue;
        }
        $counted = decimal_pos($text, true, decimals: 4, exact: true);
        if ($counted === null || $counted > 99999) {
            return ['error' => 'Conteo no válido en el código ' . field((string) $code) . '.'];
        }
        $stock->execute([$company_id, (string) $code, $warehouse]);
        $system = $stock->fetchColumn();
        if ($system === false) {
            return ['error' => 'El código ' . field((string) $code) . ' no tiene existencias registradas en la bodega.'];
        }
        // The count is of the stock on screen: with a sale or an entry in between, the difference would be wrong
        $shown = field($input['sistema'][$code] ?? '');
        if ($shown !== '' && round((float) $shown - (float) $system, 4) != 0.0) {
            return ['error' => 'Las existencias del código ' . field((string) $code) . ' cambiaron de ' . $shown . ' a ' . num_legacy((float) $system, 4)
                . ' mientras contaba. No se aplicó nada. Revise su conteo y aplique de nuevo.'];
        }
        $difference = round($counted - (float) $system, 4);
        if ($difference > 0) {
            $cost->execute([$company_id, (string) $code]);
            $in['articulo'][] = (string) $code;
            $in['cantidad'][] = num_legacy($difference, 4);
            $in['valor'][] = num_legacy(max(0.0, (float) $cost->fetchColumn()), 2);
            $in['bodega'][] = $warehouse;
        } elseif ($difference < 0) {
            $out['articulo'][] = (string) $code;
            $out['cantidad'][] = num_legacy(-$difference, 4);
            $out['bodega'][] = $warehouse;
        }
    }
    if (!$in['articulo'] && !$out['articulo']) {
        return ['error' => 'No hay diferencias que ajustar.'];
    }
    $base = ['tercero' => $input['tercero'] ?? '', 'fecha' => $input['fecha'] ?? '', 'concepto' => 'Ajuste por conteo físico'];
    $done = [];
    if ($in['articulo']) {
        $r = movement_save($bd, $typed_by, $base + ['tipo' => $entry_type] + $in, 'entrada', 300, false, quantity_decimals: 4);
        if (isset($r['error'])) {
            return $r;
        }
        $done[] = count($in['articulo']) . ' con entrada por ajuste';
    }
    if ($out['articulo']) {
        $r = movement_save($bd, $typed_by, $base + ['tipo' => $exit_type] + $out, 'salida', 300, quantity_decimals: 4, counted: true);
        if (isset($r['error'])) {
            return ['error' => ($done ? 'La entrada por ajuste ya se guardó. ' : '') . $r['error']];
        }
        $done[] = count($out['articulo']) . ' con baja';
    }
    return ['ok' => 'Conteo aplicado: ' . implode(' y ', $done) . '.'];
}
