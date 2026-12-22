<?php
// Supplier orders keep the ordered items without posting stock or accounting.
// FILE: app/orders/order.php
declare(strict_types=1);

function order_search(PDO $bd, array $filters): array
{
    $where = ['T635CodEmpresa = ?'];
    $args = [company_code($bd)];
    foreach (['numero' => 'T635NumeroDoc', 'proveedor' => 'T635CodProveedor',
        'fecha' => 'T635Fecha', 'concepto' => 'T635Concepto'] as $clave => $column) {
        if ($filters[$clave] !== '') {
            $where[] = $clave === 'concepto' ? "LOCATE(?, $column) > 0" : "$column = ?";
            $args[] = $filters[$clave];
        }
    }
    $st = $bd->prepare('SELECT T635Agno AS anio, T635NumeroDoc AS numero, T635Fecha AS fecha,
        T635CodProveedor AS proveedor, T635Concepto AS concepto FROM T635ORDENPEDIDO
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY T635Agno DESC, CAST(T635NumeroDoc AS UNSIGNED) DESC LIMIT 101');
    $st->execute($args);
    return $st->fetchAll();
}

function order_purchasevalues(PDO $bd, string $year, string $number): ?array
{
    $company = company_code($bd);
    $keys = [$company, $year, $number];
    $st = $bd->prepare('SELECT TRIM(T635CodProveedor) AS proveedor, TRIM(T635TipoTransaccion) AS tipo,
        TRIM(T635FormaPago) AS pago, TRIM(T635PorcRenta) AS retencion_porcentaje FROM T635ORDENPEDIDO
        WHERE T635CodEmpresa = ? AND T635Agno = ? AND T635NumeroDoc = ?');
    $st->execute($keys);
    $purchase = $st->fetch();
    if (!$purchase) {
        return null;
    }
    $purchase['retencion_porcentaje'] = str_replace(',', '.', $purchase['retencion_porcentaje'] ?? '');
    $st = $bd->prepare('SELECT TRIM(T636CodArticulo), TRIM(T636Cantidad), TRIM(T636ValorArticulo), TRIM(T636PorcIVA), TRIM(T636ValorDescuento), TRIM(T636CodCentro)
        FROM T636ORDENPEDIDOMOV WHERE T636CodEmpresa = ? AND T636Agno = ? AND T636NumeroDoc = ?
        ORDER BY CAST(T636Consecutivo AS UNSIGNED)');
    $st->execute($keys);
    $warehouses = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$code, $quantity, $value, $vat, $discount, $warehouse]) {
        $warehouses[] = $warehouse ?? '';
        $purchase['articulo'][] = $code;
        $purchase['cantidad'][] = str_replace(',', '.', $quantity ?? '');
        $purchase['valor'][] = str_replace(',', '.', $value ?? '');
        $purchase['iva'][] = str_replace(',', '.', $vat ?? '0');
        $purchase['descuento'][] = str_replace(',', '.', $discount ?? '');
    }
    $warehouses = array_values(array_unique($warehouses));
    if (count($warehouses) === 1 && $warehouses[0] !== '') {
        $purchase['bodega'] = $warehouses[0];
    }
    return $purchase;
}

function order_save(PDO $bd, string $user, array $input): array
{
    $company = company_code($bd);
    $supplier = field($input['proveedor'] ?? '');
    $payment = field($input['pago'] ?? '');
    $type = field($input['tipo'] ?? '');
    $date = field($input['fecha'] ?? '');
    $concept = field($input['concepto'] ?? '');
    $d = preg_match('/^\d{2}\/\d{2}\/\d{4}$/D', $date) ? DateTimeImmutable::createFromFormat('!d/m/Y', $date) : false;
    if ($d === false || $d->format('d/m/Y') !== $date || $d > new DateTimeImmutable('today')) {
        return ['error' => 'Fecha no válida.'];
    }
    if (text_len($concept) > 255) {
        return ['error' => 'El detalle es muy largo.'];
    }
    $options = purchase_options($bd);
    if (!in_array($type, array_column($options['tipos'], 'codigo'), true)) {
        return ['error' => 'Tipo de compra no válido.'];
    }
    if (!in_array($payment, array_column($options['pagos'], 'codigo'), true)) {
        return ['error' => 'Forma de pago no válida.'];
    }
    $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company, $supplier]);
    if ($supplier === '' || text_len($supplier) > 15 || !$st->fetchColumn()) {
        return ['error' => 'Proveedor no válido.'];
    }
    $items = purchase_lines($bd, $company, $input);
    if (isset($items['error'])) {
        return $items;
    }
    foreach ($items['lineas'] as $line) {
        if ($line['tipo'] !== '1') {
            return ['error' => str_replace('{c}', $line['codigo_articulo'], 'El pedido solo admite artículos de almacén. Revise {c}.')];
        }
    }
    $base = array_sum(array_map(static fn($row) => $row['cantidad'] * $row['costo'], $items['lineas']));
    $tax = array_sum(array_column($items['lineas'], 'iva'));
    $totals = [num_legacy($base, 4), num_legacy($tax, 2), num_legacy($base + $tax, 4)];
    if (max(array_map('strlen', $totals)) > 15) {
        return ['error' => 'El valor total del pedido supera el límite.'];
    }
    $year = $d->format('Y');
    $lock = number_lock($bd, 'pedido', $company, $year);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Espere unos segundos e intente de nuevo; si sigue igual, avise al administrador.'];
    }
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T635NumeroDoc AS UNSIGNED)), 0) + 1 FROM T635ORDENPEDIDO WHERE T635CodEmpresa = ? AND T635Agno = ?');
        $st->execute([$company, $year]);
        $number = (string) $st->fetchColumn();
        if (strlen($number) > 5) {
            throw new DocError('Se agotó la numeración de pedidos para el año.');
        }
        $bd->prepare("INSERT INTO T635ORDENPEDIDO
            (T635CodEmpresa,T635Agno,T635NumeroDoc,T635Fecha,T635CodProveedor,T635ValorBase,T635ValorIVA,T635ValorDescuento,
             T635ValorTtFactura,T635FormaPago,T635Concepto,T635TipoTransaccion,T635NumEntrada,T635PorcRenta,T635ReteRenta,
             T635PorcICA,T635ReteICA,T635PorcIVA,T635ReteIVA,T635PorcOtrosDesc,T635OtroDescuento)
            VALUES (?,?,?,?,?,?,?,'0',?,?,?,?,' ','0','0','0','0','0','0','0','0')")
            ->execute([$company, $year, $number, $date, $supplier, $totals[0], $totals[1], $totals[2], $payment, $concept === '' ? ' ' : $concept, $type]);
        $st = $bd->prepare("INSERT INTO T636ORDENPEDIDOMOV
            (T636CodEmpresa,T636Agno,T636NumeroDoc,T636CodArticulo,T636Consecutivo,T636Cantidad,T636ValorArticulo,
             T636ValorDescuento,T636ValorIVA,T636SubCodConcepto,T636CodCentro,T636PorcIVA,T636FechaIni,T636FechaFin,T636CodMetro2,T636NumMetro2)
            VALUES (?,?,?,?,?,?,?,'0',?,' ',?,?,' ',' ',' ',' ')");
        foreach ($items['lineas'] as $i => $line) {
            $st->execute([$company, $year, $number, $line['codigo_articulo'], (string) ($i + 1), num_legacy($line['cantidad'], 4),
                num_legacy($line['costo'], 4), num_legacy($line['iva'], 2), $line['bodega'], num_legacy($line['tarifa'], 2)]);
        }
        audit($bd, $user, "PEDIDO $year-$number");
        $bd->commit();
        return ['claves' => ['k0' => $company, 'k1' => $year, 'k2' => $number]];
    } catch (DocError $e) {
        $bd->rollBack();
        return ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] order not saved');
        error_log('ERROR: [2/2] ' . $e->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el pedido.'];
    } finally {
        number_unlock($bd, $lock);
    }
}
