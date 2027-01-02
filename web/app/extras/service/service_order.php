<?php
// Workshop work orders: header (T646) and lines (T647). An invoiced or cancelled order is not edited.
// FILE: app/extras/service/service_order.php

// Order and lines, or null if it does not exist
function svcorder_read(PDO $bd, string $company_id, string $number, bool $lock = false): ?array
{
    $st = $bd->prepare('SELECT * FROM T646ORDENTRABAJO WHERE T646CodEmpresa = ? AND T646OrdenTrabajo = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$company_id, $number]);
    $order = $st->fetch();
    if (!$order) {
        return null;
    }
    $st = $bd->prepare('SELECT * FROM T647ORDENDETALLE WHERE T647CodEmpresa = ? AND T647OrdenTrabajo = ? ORDER BY CAST(T647Consecutivo AS UNSIGNED)');
    $st->execute([$company_id, $number]);
    $order['lineas'] = $st->fetchAll();
    return $order;
}

// An order with an invoice or cancelled no longer changes
function svcorder_closed(array $order): bool
{
    return trim((string) $order['T646Anular']) === 'S' || trim((string) $order['T646NumFactura']) !== '';
}

// Save a new order ($numero null) or change an existing one. Returns ['claves' => ...] or ['error' => ...]
function svcorder_save(PDO $bd, string $user, array $input, ?string $number): array
{
    $company_id = company_code($bd);
    $fresh = $number === null;
    $c = static fn(string $k): string => field($input[$k] ?? '');
    $una = static function (string $sql, array $p) use ($bd): bool {
        $st = $bd->prepare($sql);
        $st->execute($p);
        return (bool) $st->fetchColumn();
    };
    $date = DateTime::createFromFormat('d/m/Y', $c('fecha'));
    if (!$date || $date->format('d/m/Y') !== $c('fecha')) {
        return ['error' => 'Fecha no válida: use dd/mm/aaaa.'];
    }
    if (!$una('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company_id, $c('tercero')])) {
        return ['error' => 'No existe un tercero con ese documento.'];
    }
    if (!$una('SELECT 1 FROM T625VENDEDOR WHERE T625Codigo = ?', [$c('vendedor')])) {
        return ['error' => 'Vendedor no válido.'];
    }
    $texts = ['responsable' => 255, 'proyecto' => 255, 'detalle' => 255, 'placa' => 10, 'marca' => 100, 'modelo' => 5];
    foreach ($texts as $k => $max) {
        if (text_len($c($k)) > $max) {
            return ['error' => "El texto $k supera los $max caracteres."];
        }
    }
    $invoice_flag = ($input['facturar'] ?? '') === 'S' ? 'S' : 'N';
    $lines = [];
    $prices = [];
    $quantities = [];
    $total = 0.0;
    foreach ((array) ($input['concepto'] ?? []) as $i => $concept) {
        $concept = field($concept);
        if ($concept === '') {
            // The page leaves the quantity of a line whose concept was cleared, but not its value or discount
            if (field($input['valor'][$i] ?? '') !== '' || !in_array(field($input['descuento'][$i] ?? ''), ['', '0'], true)) {
                return ['error' => 'Indique el concepto del renglón ' . ((int) $i + 1) . ', o borre su valor y su descuento.'];
            }
            continue;
        }
        if ($invoice_flag === 'S' && count($lines) >= DOCUMENT_MAX_LINES) {
            return ['error' => 'La factura admite hasta ' . DOCUMENT_MAX_LINES . ' ítems.'];
        }
        $quantity = decimal_pos($input['cantidad'][$i] ?? '', exact: true);
        $typed = field($input['valor'][$i] ?? '');
        $value = money_pos($typed, true);
        $discount = money_pos($input['descuento'][$i] ?? '0', true);
        if ($quantity === null || ($value === null && !is_numeric($typed)) || $discount === null) {
            return ['error' => "Revise cantidad, valor y descuento del concepto $concept."];
        }
        if (strlen(num_legacy($quantity, 2)) > 5) {
            return ['error' => "La cantidad del concepto $concept admite hasta 5 caracteres, por ejemplo 99.99 o 12345."];
        }
        // The invoice takes the list price of an item that does not allow changing it
        $st = $bd->prepare("SELECT c.T603Codigo AS codigo, c.T603ActivaValor AS libre, c.T603ActivaDescuento AS descuento_libre,
                c.T603Imprimir <> 'N' AS activo, l.T630Valor AS valor FROM T603CONCEPTO c
            LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = ?
            WHERE c.T603CodEmpresa = ? AND c.T603Codigo = ? LIMIT 1");
        $st->execute([doc_line_options($bd)['lista_predeterminada'], $company_id, $concept]);
        $item = $st->fetch();
        if (!$item) {
            return ['error' => "El concepto $concept no existe."];
        }
        $concept = $item['codigo'];
        // The list price sent back unchanged is not typed text, even with 3 decimals
        $list_price = round((float) $item['valor'], 4);
        if (is_numeric($typed) && round((float) $typed, 4) === $list_price) {
            $value = $list_price;
        } elseif ($value === null) {
            return ['error' => "Revise cantidad, valor y descuento del concepto $concept."];
        }
        $value = round($value, 2);
        if ($item['libre'] !== 'S' && $value !== round($list_price, 2)) {
            return ['error' => "El concepto $concept no permite cambiar el valor: su precio es " . num_format((float) $item['valor'], 2) . '.'];
        }
        if ($invoice_flag === 'S') {
            if (!(int) $item['activo']) {
                return ['error' => "El concepto $concept está inactivo y no se puede facturar."];
            }
            if ($item['libre'] !== 'S' && $value === 0.0) {
                return ['error' => "El concepto $concept necesita un precio mayor que cero para facturar."];
            }
            if ($discount > 0.0 && $item['descuento_libre'] !== 'S') {
                return ['error' => "El concepto $concept no permite descuento."];
            }
            if (isset($prices[$concept]) && $prices[$concept] !== $value) {
                return ['error' => "El concepto $concept está repetido con precios distintos y no se puede facturar."];
            }
            $prices[$concept] = $value;
            $quantities[$concept] = round(($quantities[$concept] ?? 0.0) + $quantity, 2);
            if (strlen(num_legacy($quantities[$concept], 2)) > 5) {
                return ['error' => "La cantidad acumulada del concepto $concept supera los 5 caracteres de la factura."];
            }
        }
        $gross = round($quantity * $value, 4);
        if ($discount > $gross) {
            return ['error' => "El descuento del concepto $concept supera su valor."];
        }
        $remark = field($input['observacion'][$i] ?? '');
        if (text_len($remark) > 250) {
            return ['error' => 'Una observación supera los 250 caracteres.'];
        }
        $total += $gross - $discount;
        $lines[] = [$concept, $quantity, $value, $discount, $remark];
    }
    if (!$lines) {
        return ['error' => 'Agregue al menos un concepto.'];
    }
    $total = round($total + HALF_CENT, 2);
    if ($total > MONEY_MAX) {
        return ['error' => 'El total del documento supera ' . MONEY_LIMIT . '.'];
    }
    $technician = svctech_choose($bd, $number, $c('tecnico'), $c('porcentaje_tecnico'));
    if (is_string($technician)) {
        return ['error' => $technician];
    }
    $delivered = ($input['entregado'] ?? '') === 'S' ? 'S' : 'N';

    $answer = in_transaction($bd, static function () use ($bd, $user, $company_id, $number, $fresh, $c, $lines, $total, $invoice_flag, $delivered, $technician): array {
        $kept = [];
        if ($number === null) {
            if ((int) $bd->query("SELECT GET_LOCK('sori_orden_trabajo', 5)")->fetchColumn() !== 1) {
                return ['error' => 'No se pudo asignar el número de orden. Intente de nuevo.'];
            }
            $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T646OrdenTrabajo AS UNSIGNED)), 0) + 1 FROM T646ORDENTRABAJO WHERE T646CodEmpresa = ?');
            $st->execute([$company_id]);
            $number = (string) $st->fetchColumn();
            $bd->prepare("INSERT INTO T646ORDENTRABAJO (T646CodEmpresa, T646OrdenTrabajo, T646Anular, T646Cancelado, T646NumFactura, T646Impresa) VALUES (?, ?, 'N', 'N', ' ', 'N')")
                ->execute([$company_id, $number]);
        } else {
            $current = svcorder_read($bd, $company_id, $number, true);
            if ($current === null) {
                return ['error' => 'La orden no existe.'];
            }
            if (svcorder_closed($current)) {
                return ['error' => 'La orden está facturada o anulada y no se puede cambiar.'];
            }
            $bd->prepare('DELETE FROM T647ORDENDETALLE WHERE T647CodEmpresa = ? AND T647OrdenTrabajo = ?')->execute([$company_id, $number]);
            // The columns this screen does not edit stay with the line of the same item
            foreach ($current['lineas'] as $old) {
                $kept[trim((string) $old['T647CodConcepto'])][] = $old;
            }
        }
        $bd->prepare('UPDATE T646ORDENTRABAJO SET T646Fecha = ?, T646CodTercero = ?, T646Elaboro = ?, T646Responsable = ?, T646Proyecto = ?, T646Detalle = ?,'
            . ' T646Placa = ?, T646Marca = ?, T646Modelo = ?, T646Facturar = ?, T646InformeEntregado = ?, T646Total = ?, T646Saldo = ?'
            . ' WHERE T646CodEmpresa = ? AND T646OrdenTrabajo = ?')
            ->execute([$c('fecha'), $c('tercero'), $c('vendedor'), $c('responsable'), $c('proyecto'), $c('detalle'),
                $c('placa'), $c('marca'), $c('modelo'), $invoice_flag, $delivered, num_legacy($total, 2), num_legacy($total, 2), $company_id, $number]);
        foreach ($lines as $i => [$concept, $quantity, $value, $discount, $remark]) {
            $old = isset($kept[$concept]) ? array_shift($kept[$concept]) : null;
            $row = array_merge($old ?? ['T647ListaValor' => '1'], [
                'T647CodEmpresa' => $company_id, 'T647OrdenTrabajo' => $number, 'T647Consecutivo' => (string) ($i + 1), 'T647CodConcepto' => $concept,
                'T647Cantidad' => num_legacy($quantity, 2), 'T647Valor' => num_legacy($value, 2), 'T647Descuento' => num_legacy($discount, 2), 'T647Observacion' => $remark,
            ]);
            $bd->prepare('INSERT INTO T647ORDENDETALLE (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
                ->execute(array_values($row));
        }
        svctech_assign($bd, $number, ...$technician);
        audit($bd, $user, 'MODULO T646ORDENTRABAJO', $fresh ? '1' : '2');
        return ['claves' => ['k0' => $company_id, 'k1' => $number]];
    }, 'No se pudo guardar la orden. Intente de nuevo.');
    $bd->query("SELECT RELEASE_LOCK('sori_orden_trabajo')")->fetchColumn();
    return $answer;
}

// Cancel an order without invoice. Returns ['claves' => ..., 'aviso' => ...] or ['error' => ...]
function svcorder_cancel(PDO $bd, string $user, array $input): array
{
    $company_id = company_code($bd);
    $number = field($input['k1'] ?? '');
    $order = svcorder_read($bd, $company_id, $number);
    if ($order === null) {
        return ['error' => 'La orden no existe.', 'falta' => true];
    }
    $keys = ['k0' => $company_id, 'k1' => $number];
    if (svcorder_closed($order)) {
        return ['error' => 'La orden ya está anulada o tiene factura.', 'claves' => $keys];
    }
    return in_transaction($bd, static function () use ($bd, $user, $company_id, $number, $keys): array {
        $st = $bd->prepare("UPDATE T646ORDENTRABAJO SET T646Anular = 'S' WHERE T646CodEmpresa = ? AND T646OrdenTrabajo = ? AND COALESCE(T646Anular, 'N') <> 'S' AND TRIM(COALESCE(T646NumFactura, '')) = ''");
        $st->execute([$company_id, $number]);
        if ($st->rowCount() !== 1) {
            return ['error' => 'La orden ya está anulada o tiene factura.', 'claves' => $keys];
        }
        audit($bd, $user, 'MODULO T646ORDENTRABAJO', '3');
        return ['claves' => $keys, 'aviso' => 'La orden quedó anulada.'];
    }, 'No se pudo anular la orden. Intente de nuevo.');
}

// Data to preload a new invoice from an order: only an order with delivered work, marked to invoice and without invoice
function svcorder_forinvoice(PDO $bd, string $number): array
{
    $order = svcorder_read($bd, company_code($bd), $number);
    if ($order === null || svcorder_closed($order) || $order['T646Facturar'] !== 'S' || $order['T646InformeEntregado'] !== 'S') {
        return ['error' => 'La orden no existe, está anulada, ya tiene factura, no está entregada o no se marcó para facturar.'];
    }
    return ['anterior' => [
        'orden_trabajo' => $number, 'tercero' => $order['T646CodTercero'], 'vendedor' => $order['T646Elaboro'],
        'detalle' => 'Orden de trabajo ' . $number,
        'articulo' => array_map('trim', array_column($order['lineas'], 'T647CodConcepto')),
        'cantidad' => array_column($order['lineas'], 'T647Cantidad'),
        'valor' => array_column($order['lineas'], 'T647Valor'),
        'descuento' => array_column($order['lineas'], 'T647Descuento'),
    ]];
}

// Mark the order with its invoice number, inside the invoice transaction
function svcorder_invoice(PDO $bd, string $company_id, string $number, string $invoice, string $date, string $customer): void
{
    $order = svcorder_read($bd, $company_id, $number, true);
    if ($order !== null && field($order['T646CodTercero']) !== $customer) {
        throw new DocError('La factura debe tener el mismo tercero de la orden de trabajo ' . $number . '.');
    }
    // Both dates are dd/mm/yyyy
    $day = static fn(string $d): string => implode('', array_reverse(explode('/', trim($d))));
    if ($order !== null && $day($date) < $day((string) $order['T646Fecha'])) {
        throw new DocError('La fecha de la factura es anterior a la de la orden de trabajo ' . $number . '.');
    }
    $st = $bd->prepare("UPDATE T646ORDENTRABAJO SET T646NumFactura = ? WHERE T646CodEmpresa = ? AND T646OrdenTrabajo = ? AND COALESCE(T646Anular, 'N') <> 'S' AND T646Facturar = 'S' AND T646InformeEntregado = 'S' AND TRIM(COALESCE(T646NumFactura, '')) = ''");
    $st->execute([$invoice, $company_id, $number]);
    if ($st->rowCount() !== 1) {
        throw new DocError('La orden de trabajo no existe, está anulada, ya tiene factura, no está entregada o no se marcó para facturar.');
    }
}
