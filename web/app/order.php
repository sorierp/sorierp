<?php
// Supplier orders retain the requested items without posting stock or accounting.
// FILE: app/order.php
declare(strict_types=1);

function order_search(PDO $db, array $filters): array
{
    $where = ['T635CodEmpresa = ?'];
    $args = [company_code($db)];
    foreach (['number' => 'T635NumeroDoc', 'supplier' => 'T635CodProveedor',
        'date' => 'T635Fecha', 'concept' => 'T635Concepto'] as $key => $column) {
        if ($filters[$key] !== '') {
            $where[] = $key === 'concept' ? "LOCATE(?, $column) > 0" : "$column = ?";
            $args[] = $filters[$key];
        }
    }
    $st = $db->prepare('SELECT T635Agno AS year, T635NumeroDoc AS number, T635Fecha AS date,
        T635CodProveedor AS supplier, T635Concepto AS concept FROM T635ORDENPEDIDO
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY T635Agno DESC, CAST(T635NumeroDoc AS UNSIGNED) DESC LIMIT 101');
    $st->execute($args);
    return $st->fetchAll();
}

function order_purchase_defaults(PDO $db, string $year, string $number): ?array
{
    $company = company_code($db);
    $keys = [$company, $year, $number];
    $st = $db->prepare('SELECT TRIM(T635CodProveedor) AS supplier, TRIM(T635TipoTransaccion) AS type,
        TRIM(T635FormaPago) AS payment, TRIM(T635PorcRenta) AS withholding_percent FROM T635ORDENPEDIDO
        WHERE T635CodEmpresa = ? AND T635Agno = ? AND T635NumeroDoc = ?');
    $st->execute($keys);
    $purchase = $st->fetch();
    if (!$purchase) {
        return null;
    }
    $st = $db->prepare('SELECT TRIM(T636CodArticulo), TRIM(T636Cantidad), TRIM(T636ValorArticulo), TRIM(T636PorcIVA)
        FROM T636ORDENPEDIDOMOV WHERE T636CodEmpresa = ? AND T636Agno = ? AND T636NumeroDoc = ?
        ORDER BY CAST(T636Consecutivo AS UNSIGNED)');
    $st->execute($keys);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$code, $quantity, $value, $vat]) {
        $purchase['item'][] = $code;
        $purchase['quantity'][] = str_replace(',', '.', $quantity ?? '');
        $purchase['value'][] = str_replace(',', '.', $value ?? '');
        $purchase['vat'][] = str_replace(',', '.', $vat ?? '0');
    }
    return $purchase;
}

function order_save(PDO $db, string $username, array $in): array
{
    $company = company_code($db);
    $supplier = field($in['supplier'] ?? '');
    $payment = field($in['payment'] ?? '');
    $type = field($in['type'] ?? '');
    $date = field($in['date'] ?? '');
    $concept = field($in['concept'] ?? '');
    $d = preg_match('/^\d{2}\/\d{2}\/\d{4}$/D', $date) ? DateTimeImmutable::createFromFormat('!d/m/Y', $date) : false;
    if ($d === false || $d->format('d/m/Y') !== $date || $d > new DateTimeImmutable('today')) {
        return ['error' => t('Fecha no válida.')];
    }
    if (text_length($concept) > 255) {
        return ['error' => t('El detalle es muy largo.')];
    }
    $options = purchase_options($db);
    if (!in_array($type, array_column($options['types'], 'code'), true)) {
        return ['error' => t('Tipo de compra no válido.')];
    }
    if (!in_array($payment, array_column($options['payments'], 'code'), true)) {
        return ['error' => t('Forma de pago no válida.')];
    }
    $st = $db->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company, $supplier]);
    if ($supplier === '' || text_length($supplier) > 15 || !$st->fetchColumn()) {
        return ['error' => t('Proveedor no válido.')];
    }
    $items = purchase_lines($db, $company, $in);
    if (isset($items['error'])) {
        return $items;
    }
    foreach ($items['lines'] as $line) {
        if ($line['type'] !== '1') {
            return ['error' => str_replace('{c}', $line['item_code'], t('El pedido solo admite artículos de almacén. Revise {c}.'))];
        }
    }
    $base = array_sum(array_map(static fn($row) => $row['qty'] * $row['cost'], $items['lines']));
    $tax = array_sum(array_column($items['lines'], 'vat'));
    $totals = [legacy_num($base, 4), legacy_num($tax, 2), legacy_num($base + $tax, 4)];
    if (max(array_map('strlen', $totals)) > 15) {
        return ['error' => t('El valor total del pedido supera el límite.')];
    }
    $year = $d->format('Y');
    $lock = number_lock($db, 'order', $company, $year);
    if ($lock === null) {
        return ['error' => t('No se pudo asignar el número. Intente de nuevo.')];
    }
    try {
        $db->beginTransaction();
        $st = $db->prepare('SELECT COALESCE(MAX(CAST(T635NumeroDoc AS UNSIGNED)), 0) + 1 FROM T635ORDENPEDIDO WHERE T635CodEmpresa = ? AND T635Agno = ?');
        $st->execute([$company, $year]);
        $number = (string) $st->fetchColumn();
        if (strlen($number) > 5) {
            throw new DocumentError(t('Se agotó la numeración de pedidos para el año.'));
        }
        $db->prepare("INSERT INTO T635ORDENPEDIDO
            (T635CodEmpresa,T635Agno,T635NumeroDoc,T635Fecha,T635CodProveedor,T635ValorBase,T635ValorIVA,T635ValorDescuento,
             T635ValorTtFactura,T635FormaPago,T635Concepto,T635TipoTransaccion,T635NumEntrada,T635PorcRenta,T635ReteRenta,
             T635PorcICA,T635ReteICA,T635PorcIVA,T635ReteIVA,T635PorcOtrosDesc,T635OtroDescuento)
            VALUES (?,?,?,?,?,?,?,'0',?,?,?,?,' ','0','0','0','0','0','0','0','0')")
            ->execute([$company, $year, $number, $date, $supplier, $totals[0], $totals[1], $totals[2], $payment, $concept ?: ' ', $type]);
        $st = $db->prepare("INSERT INTO T636ORDENPEDIDOMOV
            (T636CodEmpresa,T636Agno,T636NumeroDoc,T636CodArticulo,T636Consecutivo,T636Cantidad,T636ValorArticulo,
             T636ValorDescuento,T636ValorIVA,T636SubCodConcepto,T636CodCentro,T636PorcIVA,T636FechaIni,T636FechaFin,T636CodMetro2,T636NumMetro2)
            VALUES (?,?,?,?,?,?,?,'0',?,' ',?,?,' ',' ',' ',' ')");
        foreach ($items['lines'] as $i => $line) {
            $st->execute([$company, $year, $number, $line['item_code'], (string) ($i + 1), legacy_num($line['qty'], 4),
                legacy_num($line['cost'], 4), legacy_num($line['vat'], 2), $line['center'], legacy_num($line['rate'], 2)]);
        }
        audit($db, substr($username, 0, 20), "PEDIDO $year-$number");
        $db->commit();
        return ['keys' => ['k0' => $company, 'k1' => $year, 'k2' => $number]];
    } catch (DocumentError $e) {
        $db->rollBack();
        return ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('sori: order not saved: ' . $e->getMessage());
        return ['error' => t('No se pudo guardar el pedido.')];
    } finally {
        number_unlock($db, $lock);
    }
}
