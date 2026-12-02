<?php
// Los pedidos a proveedores conservan los artículos pedidos sin contabilizar existencias ni contabilidad.
// FILE: aplicacion/pedido.php
declare(strict_types=1);

function pedido_busqueda(PDO $bd, array $filtros): array
{
    $donde = ['T635CodEmpresa = ?'];
    $argumentos = [empresa_codigo($bd)];
    foreach (['numero' => 'T635NumeroDoc', 'proveedor' => 'T635CodProveedor',
        'fecha' => 'T635Fecha', 'concepto' => 'T635Concepto'] as $clave => $columna) {
        if ($filtros[$clave] !== '') {
            $donde[] = $clave === 'concepto' ? "LOCATE(?, $columna) > 0" : "$columna = ?";
            $argumentos[] = $filtros[$clave];
        }
    }
    $st = $bd->prepare('SELECT T635Agno AS anio, T635NumeroDoc AS numero, T635Fecha AS fecha,
        T635CodProveedor AS proveedor, T635Concepto AS concepto FROM T635ORDENPEDIDO
        WHERE ' . implode(' AND ', $donde) . '
        ORDER BY T635Agno DESC, CAST(T635NumeroDoc AS UNSIGNED) DESC LIMIT 101');
    $st->execute($argumentos);
    return $st->fetchAll();
}

function pedido_compra_valores(PDO $bd, string $anio, string $numero): ?array
{
    $empresa = empresa_codigo($bd);
    $claves = [$empresa, $anio, $numero];
    $st = $bd->prepare('SELECT TRIM(T635CodProveedor) AS proveedor, TRIM(T635TipoTransaccion) AS tipo,
        TRIM(T635FormaPago) AS pago, TRIM(T635PorcRenta) AS retencion_porcentaje FROM T635ORDENPEDIDO
        WHERE T635CodEmpresa = ? AND T635Agno = ? AND T635NumeroDoc = ?');
    $st->execute($claves);
    $compra = $st->fetch();
    if (!$compra) {
        return null;
    }
    $st = $bd->prepare('SELECT TRIM(T636CodArticulo), TRIM(T636Cantidad), TRIM(T636ValorArticulo), TRIM(T636PorcIVA)
        FROM T636ORDENPEDIDOMOV WHERE T636CodEmpresa = ? AND T636Agno = ? AND T636NumeroDoc = ?
        ORDER BY CAST(T636Consecutivo AS UNSIGNED)');
    $st->execute($claves);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$codigo, $cantidad, $valor, $iva]) {
        $compra['articulo'][] = $codigo;
        $compra['cantidad'][] = str_replace(',', '.', $cantidad ?? '');
        $compra['valor'][] = str_replace(',', '.', $valor ?? '');
        $compra['iva'][] = str_replace(',', '.', $iva ?? '0');
    }
    return $compra;
}

function pedido_guardar(PDO $bd, string $usuario, array $entrada): array
{
    $empresa = empresa_codigo($bd);
    $proveedor = campo($entrada['proveedor'] ?? '');
    $pago = campo($entrada['pago'] ?? '');
    $tipo = campo($entrada['tipo'] ?? '');
    $fecha = campo($entrada['fecha'] ?? '');
    $concepto = campo($entrada['concepto'] ?? '');
    $d = preg_match('/^\d{2}\/\d{2}\/\d{4}$/D', $fecha) ? DateTimeImmutable::createFromFormat('!d/m/Y', $fecha) : false;
    if ($d === false || $d->format('d/m/Y') !== $fecha || $d > new DateTimeImmutable('today')) {
        return ['error' => 'Fecha no válida.'];
    }
    if (largo_texto($concepto) > 255) {
        return ['error' => 'El detalle es muy largo.'];
    }
    $opciones = compra_opciones($bd);
    if (!in_array($tipo, array_column($opciones['tipos'], 'codigo'), true)) {
        return ['error' => 'Tipo de compra no válido.'];
    }
    if (!in_array($pago, array_column($opciones['pagos'], 'codigo'), true)) {
        return ['error' => 'Forma de pago no válida.'];
    }
    $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$empresa, $proveedor]);
    if ($proveedor === '' || largo_texto($proveedor) > 15 || !$st->fetchColumn()) {
        return ['error' => 'Proveedor no válido.'];
    }
    $articulos = compra_lineas($bd, $empresa, $entrada);
    if (isset($articulos['error'])) {
        return $articulos;
    }
    foreach ($articulos['lineas'] as $linea) {
        if ($linea['tipo'] !== '1') {
            return ['error' => str_replace('{c}', $linea['codigo_articulo'], 'El pedido solo admite artículos de almacén. Revise {c}.')];
        }
    }
    $base = array_sum(array_map(static fn($fila) => $fila['cantidad'] * $fila['costo'], $articulos['lineas']));
    $impuesto = array_sum(array_column($articulos['lineas'], 'iva'));
    $totales = [num_heredado($base, 4), num_heredado($impuesto, 2), num_heredado($base + $impuesto, 4)];
    if (max(array_map('strlen', $totales)) > 15) {
        return ['error' => 'El valor total del pedido supera el límite.'];
    }
    $anio = $d->format('Y');
    $bloqueo = numero_bloquear($bd, 'pedido', $empresa, $anio);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T635NumeroDoc AS UNSIGNED)), 0) + 1 FROM T635ORDENPEDIDO WHERE T635CodEmpresa = ? AND T635Agno = ?');
        $st->execute([$empresa, $anio]);
        $numero = (string) $st->fetchColumn();
        if (strlen($numero) > 5) {
            throw new ErrorDocumento('Se agotó la numeración de pedidos para el año.');
        }
        $bd->prepare("INSERT INTO T635ORDENPEDIDO
            (T635CodEmpresa,T635Agno,T635NumeroDoc,T635Fecha,T635CodProveedor,T635ValorBase,T635ValorIVA,T635ValorDescuento,
             T635ValorTtFactura,T635FormaPago,T635Concepto,T635TipoTransaccion,T635NumEntrada,T635PorcRenta,T635ReteRenta,
             T635PorcICA,T635ReteICA,T635PorcIVA,T635ReteIVA,T635PorcOtrosDesc,T635OtroDescuento)
            VALUES (?,?,?,?,?,?,?,'0',?,?,?,?,' ','0','0','0','0','0','0','0','0')")
            ->execute([$empresa, $anio, $numero, $fecha, $proveedor, $totales[0], $totales[1], $totales[2], $pago, $concepto ?: ' ', $tipo]);
        $st = $bd->prepare("INSERT INTO T636ORDENPEDIDOMOV
            (T636CodEmpresa,T636Agno,T636NumeroDoc,T636CodArticulo,T636Consecutivo,T636Cantidad,T636ValorArticulo,
             T636ValorDescuento,T636ValorIVA,T636SubCodConcepto,T636CodCentro,T636PorcIVA,T636FechaIni,T636FechaFin,T636CodMetro2,T636NumMetro2)
            VALUES (?,?,?,?,?,?,?,'0',?,' ',?,?,' ',' ',' ',' ')");
        foreach ($articulos['lineas'] as $i => $linea) {
            $st->execute([$empresa, $anio, $numero, $linea['codigo_articulo'], (string) ($i + 1), num_heredado($linea['cantidad'], 4),
                num_heredado($linea['costo'], 4), num_heredado($linea['iva'], 2), $linea['bodega'], num_heredado($linea['tarifa'], 2)]);
        }
        auditoria($bd, substr($usuario, 0, 20), "PEDIDO $anio-$numero");
        $bd->commit();
        return ['claves' => ['k0' => $empresa, 'k1' => $anio, 'k2' => $numero]];
    } catch (ErrorDocumento $e) {
        $bd->rollBack();
        return ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: pedido no guardado: ' . $e->getMessage());
        return ['error' => 'No se pudo guardar el pedido.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
}
