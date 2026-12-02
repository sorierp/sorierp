<?php
// Informes de solo lectura de ventas, cartera, inventario y proveedores.
// FILE: aplicacion/informes.php
declare(strict_types=1);

const INFORME_FILAS_LIMITE = 30000;

function informe_opciones(): array
{
    return [
        'ventas' => 'Ventas por período',
        'clientes' => 'Ventas por cliente',
        'articulos' => 'Ventas por producto',
        'recaudos' => 'Recaudos',
        'cobros' => 'Cartera de clientes',
        'inventario' => 'Existencias',
        'movimientos' => 'Kardex por producto',
        'pagos' => 'Cuentas por pagar',
        'bonos_saldos' => 'Bonos con saldo',
        'banco_revision' => 'Movimientos para conciliación',
        'libro' => 'Libro auxiliar',
        'prueba' => 'Balance de prueba',
        'balance' => 'Balance general',
        'ventas_vendedor' => 'Ventas por vendedor',
        'ventas_tipo' => 'Ventas por tipo de producto',
        'ventas_vendedor_tipo' => 'Ventas por vendedor y tipo de producto',
        'facturas_resumen' => 'Resumen de ventas por factura',
        'impacto' => 'Impacto por producto',
        'cargue' => 'Cargue de facturas',
        'rotacion' => 'Rotación de productos',
        'iva_ventas' => 'Total de ventas con IVA',
        'cierre_caja' => 'Cierre de caja',
        'diario' => 'Informe diario',
        'devoluciones_clientes' => 'Devoluciones de clientes',
        'comision_contado' => 'Comisión por ventas de contado',
        'comision_credito' => 'Comisión por ventas a crédito',
        'comision_recaudo' => 'Comisión por recaudo',
        'comision_articulo' => 'Comisión por producto',
        'compras_fecha' => 'Relación de compras por fecha',
    ];
}

// Condición opcional por vendedor: agrega el parámetro y devuelve el fragmento SQL
function informe_vendedor(string $columna, array $filtros, array &$parametros): string
{
    return informe_condicion($columna, 'vendedor', $filtros, $parametros);
}

function informe_condicion(string $columna, string $clave, array $filtros, array &$parametros): string
{
    if (($filtros[$clave] ?? '') === '') {
        return '';
    }
    $parametros[] = $filtros[$clave];
    return " AND $columna = ?";
}

function informe_fecha(string $s): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $s)) {
        return false;
    }
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $fecha !== false && $fecha->format('Y-m-d') === $s;
}

function informe_datos(PDO $bd, string $clase, string $desde, string $hasta, string $codigo, array $filtros = []): array
{
    $empresa = empresa_codigo($bd);
    $origen = '';
    $parametros = [$empresa, $desde, $hasta, $codigo];
    $factura_fecha = fecha_sql('f.T604Fecha');
    $compra_fecha = fecha_sql('h.T611Fecha');
    $diario_fecha = fecha_sql('h.T104Fecha');
    $factura_total = num_sql('f.T604Total');
    $producto_nombre = "(SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1)";
    $hoy = (new DateTimeImmutable('today'))->format('Y-m-d');
    $nota = '';
    switch ($clase) {
        case 'ventas':
        case 'clientes':
            $grupo = $clase === 'ventas' ? $factura_fecha : 'f.T604CodTercero, nombre';
            $etiqueta = $clase === 'ventas' ? 'Fecha' : 'Cliente';
            $select = $clase === 'ventas' ? $factura_fecha : "CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . tercero_nombre('t') . ", ''))";
            $columnas = [[$etiqueta], ['Facturas', 'numero'], ['Total facturado', 'numero']];
            $origen = "SELECT $select AS nombre, COUNT(*), SUM($factura_total)
                FROM T604FACTURA f CROSS JOIN c
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo)
                GROUP BY $grupo ORDER BY 1";
            break;
        case 'articulos':
            $cantidad = num_sql('l.T605Cantidad');
            $base = num_sql('l.T605Valor');
            $iva = num_sql('l.T605ValorIVA');
            $descuento = num_sql('l.T605Descuento');
            $columnas = [['Código'], ['Producto'], ['Cantidad', 'numero'], ['Total de líneas', 'numero']];
            $nota = 'Los totales por producto incluyen el IVA y el descuento de cada línea.';
            $origen = "SELECT l.T605CodConcepto, $producto_nombre, SUM($cantidad), SUM($cantidad * $base + $iva - $descuento)
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                  AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR l.T605CodConcepto = c.codigo)
                GROUP BY c.empresa, l.T605CodConcepto ORDER BY 2, 1";
            break;
        case 'recaudos':
            $fecha = fecha_sql('a.T626Fecha');
            $valor = num_sql('a.T626Valor');
            $retencion = num_sql('a.T626Retencion');
            $columnas = [['Fecha'], ['Abono'], ['Factura'], ['Cliente'], ['Vendedor'],
                ['Valor', 'numero'], ['Retención', 'numero'], ['Observación']];
            $origen = "SELECT $fecha, CONCAT_WS('-', a.T626PrefijoAbono, a.T626NumAbono),
                    CONCAT_WS('-', a.T626Prefijo, a.T626NumFactura),
                    CONCAT_WS(' · ', a.T626CodTercero, NULLIF(" . tercero_nombre('t') . ", '')),
                    f.T604Vendedor, $valor, $retencion, a.T626Observacion
                FROM T626ABONO a CROSS JOIN c
                JOIN T604FACTURA f ON f.T604CodEmpresa = a.T626CodEmpresa
                  AND f.T604Prefijo = a.T626Prefijo AND f.T604NumFactura = a.T626NumFactura
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = a.T626CodEmpresa AND t.T12Nit = a.T626CodTercero
                WHERE a.T626CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR a.T626CodTercero = c.codigo)";
            foreach (['vendedor' => 'f.T604Vendedor', 'departamento' => 't.T12CodDpto', 'ciudad' => 't.T12CodCiudad'] as $clave => $columna) {
                if (($filtros[$clave] ?? '') !== '') {
                    $origen .= " AND $columna = ?";
                    $parametros[] = $filtros[$clave];
                }
            }
            $origen .= ' ORDER BY 1, 2, 3';
            break;
        case 'cobros':
            $pagado = num_sql('f.T604ValorPagado');
            $devuelto = devuelto_sql('f');
            $vencimiento = fecha_sql('f.T604FechaVence');
            $columnas = [['Factura'], ['Cliente'], ['Fecha'], ['Vence'], ['Total', 'numero'], ['Pagado', 'numero'],
                ['Devuelto', 'numero'], ['Saldo', 'numero'], ['Estado']];
            $origen = "SELECT CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura),
                    CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . tercero_nombre('t') . ", '')),
                    f.T604Fecha, f.T604FechaVence, $factura_total, $pagado, $devuelto AS devuelto,
                    ($factura_total - $pagado - $devuelto) AS balance,
                    CASE WHEN $vencimiento < '$hoy' THEN 'Vencida' ELSE 'Abierta' END
                FROM T604FACTURA f CROSS JOIN c
                JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo)
                HAVING balance > 0 ORDER BY 2, $vencimiento, 1";
            break;
        case 'inventario':
            $cantidad_en = num_sql('s.T637CantEntrada');
            $cantidad_salida = num_sql('s.T637CantSalida');
            $columnas = [['Código'], ['Producto'], ['Bodega'], ['Entradas', 'numero'], ['Salidas', 'numero'], ['Existencias', 'numero']];
            $origen = "SELECT s.T637CodConcepto,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = s.T637CodEmpresa
                      AND p.T603Codigo = s.T637CodConcepto ORDER BY p.T603CodTemporada LIMIT 1),
                    s.T637CodCentro, $cantidad_en, $cantidad_salida, $cantidad_en - $cantidad_salida
                FROM T637TOTALES s CROSS JOIN c WHERE s.T637CodEmpresa = c.empresa
                  AND (c.codigo = '' OR s.T637CodConcepto = c.codigo)
                ORDER BY 1, 3";
            break;
        case 'movimientos':
            $venta_cantidad = num_sql('l.T605Cantidad');
            $existencias_cantidad = num_sql('m.T612Cantidad');
            $columnas = [['Fecha'], ['Documento'], ['Movimiento'], ['Bodega'], ['Entradas', 'numero'], ['Salidas', 'numero']];
            $nota = 'El kardex muestra los movimientos disponibles para el producto en el período.';
            $origen = "SELECT $factura_fecha, CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura), 'Factura de venta', l.T605CodCentro, 0, $venta_cantidad
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                  AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura CROSS JOIN c
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta AND l.T605CodConcepto = c.codigo
                UNION ALL
                SELECT $compra_fecha, CONCAT_WS('-', h.T611TipoTransaccion, h.T611NumeroDoc), x.T617Nombre,
                    m.T612CodCentro, IF(x.T617Tipo IN ('E','D'), $existencias_cantidad, 0), IF(x.T617Tipo IN ('S','B'), $existencias_cantidad, 0)
                FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa
                  AND m.T612Agno = h.T611Agno AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo IN ('E','D','S','B')
                CROSS JOIN c
                WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S'
                  AND $compra_fecha BETWEEN c.fecha_desde AND c.fecha_hasta AND m.T612CodArticulo = c.codigo
                ORDER BY 1, 2, 4";
            break;
        case 'pagos':
            $suma_neto = static fn(string $a): string => implode(' - ', array_map(
                static fn(string $f): string => num_sql($a . '.T611' . $f),
                ['ValorTtFactura', 'ValorReteRenta', 'ValorReteIVA', 'ValorReteICA']
            ));
            $neto = $suma_neto('h');
            $ret = $suma_neto('r');
            $pagado = num_sql('a.T628Valor') . ' + ' . num_sql('a.T628TotalDescuentos');
            $rdate = fecha_sql('r.T611Fecha');
            $anterior_fecha = fecha_sql('other.T611Fecha');
            $columnas = [['Compra'], ['Proveedor'], ['Fecha'], ['Vence'], ['Valor neto', 'numero'], ['Pagado', 'numero'],
                ['Devuelto', 'numero'], ['Saldo', 'numero'], ['Devoluciones por conciliar', 'numero']];
            $nota = 'Las devoluciones con más de una compra posible se muestran por conciliar.';
            $origen = ", purchases AS (
                    SELECT h.*, $compra_fecha AS documento_fecha, $neto AS neto
                    FROM T611DOCUMENTO h JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion
                       AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S'
                ), devolucion_coincidencias AS (
                    SELECT r.T611Agno, r.T611NumeroDoc, $ret AS valor,
                        COUNT(*) AS candidatos, MIN(other.T611Agno) AS compra_anio,
                        r.T611Prefijo, r.T611NumFactura, r.T611CodProveedor
                    FROM T611DOCUMENTO r JOIN purchases other ON other.T611CodEmpresa = r.T611CodEmpresa
                      AND other.T611TipoTransaccion = r.T611Prefijo AND other.T611NumeroDoc = r.T611NumFactura
                      AND other.T611CodProveedor = r.T611CodProveedor AND $anterior_fecha <= $rdate
                    WHERE r.T611TipoTransaccion = '3' AND COALESCE(r.T611Anular, 'N') <> 'S'
                    GROUP BY r.T611Agno, r.T611NumeroDoc, valor, r.T611Prefijo, r.T611NumFactura, r.T611CodProveedor
                ), paid AS (
                    SELECT a.T628TipoTransaccion AS tipo, a.T628NumEntrada AS compra, a.T628AgnoFactura AS compra_anio,
                           SUM($pagado) AS valor
                    FROM T628ABONOCOMPRA a CROSS JOIN c
                    WHERE a.T628CodEmpresa = c.empresa AND a.T628TipoAbono = '0'
                    GROUP BY tipo, compra, compra_anio
                ), amounts AS (
                    SELECT h.*, COALESCE(p.valor, 0) AS pagado_monto,
                      COALESCE((SELECT SUM(r.valor) FROM devolucion_coincidencias r
                        WHERE r.candidatos = 1 AND r.compra_anio = h.T611Agno
                          AND r.T611Prefijo = h.T611TipoTransaccion AND r.T611NumFactura = h.T611NumeroDoc
                          AND r.T611CodProveedor = h.T611CodProveedor), 0) AS devuelto_monto,
                      (SELECT COUNT(*) FROM devolucion_coincidencias r WHERE r.candidatos > 1
                        AND r.T611Prefijo = h.T611TipoTransaccion AND r.T611NumFactura = h.T611NumeroDoc
                        AND r.T611CodProveedor = h.T611CodProveedor) AS uncertain
                    FROM purchases h CROSS JOIN c
                    JOIN T616TIPOFORMAPAGO f ON f.T616Codigo = h.T611FormaPago AND f.T616Cartera = 'S'
                    LEFT JOIN paid p ON p.tipo = h.T611TipoTransaccion AND p.compra = h.T611NumeroDoc AND p.compra_anio = h.T611Agno
                    WHERE c.codigo = '' OR h.T611CodProveedor = c.codigo
                )
                SELECT CONCAT_WS('-', h.T611Agno, h.T611TipoTransaccion, h.T611NumeroDoc),
                    CONCAT_WS(' · ', h.T611CodProveedor, NULLIF(" . tercero_nombre('t') . ", '')),
                    h.T611Fecha, h.T611FechaVence, h.neto, h.pagado_monto, h.devuelto_monto,
                    IF(h.uncertain > 0, NULL, h.neto - h.pagado_monto - h.devuelto_monto) AS balance, h.uncertain
                FROM amounts h LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
                HAVING balance > 0 OR h.uncertain > 0 ORDER BY 2, h.documento_fecha, 1";
            break;
        case 'bonos_saldos':
            $valor = num_sql('b.T709Valor');
            $pagado = "(SELECT COALESCE(SUM(CASE WHEN f.T604NumAbono1 = b.T709Numero THEN " . num_sql('f.T604TotalFormaPago1') . " ELSE 0 END
                + CASE WHEN f.T604NumAbono2 = b.T709Numero THEN " . num_sql('f.T604TotalFormaPago2') . " ELSE 0 END), 0)
                FROM T604FACTURA f WHERE f.T604CodEmpresa = b.T709CodEmpresa AND f.T604Cancelado = 'N'
                AND (f.T604NumAbono1 = b.T709Numero OR f.T604NumAbono2 = b.T709Numero))";
            $columnas = [['Número'], ['Fecha'], ['Tipo'], ['Cliente'], ['Valor', 'numero'], ['Aplicado', 'numero'], ['Saldo', 'numero']];
            $origen = "SELECT b.T709Numero, b.T709Fecha, b.T709Tipo,
                    CONCAT_WS(' · ', b.T709CodCliente, NULLIF(" . tercero_nombre('t') . ", '')),
                    $valor, $pagado AS pagado, $valor - $pagado AS balance
                FROM T709BONO b CROSS JOIN c
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = b.T709CodEmpresa AND t.T12Nit = b.T709CodCliente
                WHERE b.T709CodEmpresa = c.empresa AND (c.codigo = '' OR b.T709CodCliente = c.codigo)
                HAVING balance <> 0 ORDER BY " . fecha_sql('b.T709Fecha') . ", CAST(b.T709Numero AS UNSIGNED)";
            break;
        case 'banco_revision':
            $fecha = fecha_sql('m.T106Fecha');
            $conciliado = fecha_sql('m.T106FechaConciliado');
            $debito = num_sql('m.T106ValorDebito');
            $credito = num_sql('m.T106ValorCredito');
            $columnas = [['Fecha'], ['Comprobante'], ['Referencia'], ['Detalle'], ['Débito', 'numero'],
                ['Crédito', 'numero'], ['Fecha de conciliación']];
            $origen = "SELECT $fecha, CONCAT_WS('-', m.T106Agno, m.T106CodTipoDoc, m.T106NumeroDoc),
                    m.T106Referencia, m.T106Detalle, $debito, $credito,
                    CASE WHEN $conciliado BETWEEN '1900-01-02' AND c.fecha_hasta THEN $conciliado ELSE NULL END
                FROM T106MOVIMIENTO m CROSS JOIN c
                WHERE m.T106CodEmpresa = c.empresa AND m.T106CodCta = c.codigo
                  AND $fecha BETWEEN c.fecha_desde AND c.fecha_hasta";
            if (($filtros['estado'] ?? '') === 'conciliado') {
                $origen .= " AND $conciliado BETWEEN '1900-01-02' AND c.fecha_hasta";
            } elseif (($filtros['estado'] ?? '') === 'pendiente') {
                $origen .= " AND ($conciliado IS NULL OR $conciliado <= '1900-01-01' OR $conciliado > c.fecha_hasta)";
            }
            $origen .= ' ORDER BY 1, 2, CAST(m.T106ConsecCta AS UNSIGNED)';
            break;
        case 'libro':
        case 'prueba':
        case 'balance':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $join = "FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa
                        AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                     CROSS JOIN c
                     LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno
                        AND a.T100CodCta = m.T106CodCta
                     WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S'
                        AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)";
            if ($clase === 'libro') {
                $columnas = [['Fecha'], ['Documento'], ['Cuenta'], ['Nombre de la cuenta'], ['Tercero'], ['Detalle'],
                    ['Débito', 'numero'], ['Crédito', 'numero']];
                $origen = "SELECT h.T104Fecha, CONCAT_WS('-', h.T104CodTipoDoc, h.T104NumeroDoc), m.T106CodCta, a.T100Nombre,
                              m.T106Nit, m.T106Detalle, $deb, $cre $join
                           AND $diario_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                           ORDER BY m.T106CodCta, $diario_fecha, m.T106CodTipoDoc, m.T106NumeroDoc, m.T106ConsecCta";
            } elseif ($clase === 'prueba') {
                $columnas = [['Cuenta'], ['Nombre de la cuenta'], ['Saldo inicial', 'numero'], ['Débito', 'numero'],
                    ['Crédito', 'numero'], ['Saldo final', 'numero']];
                $origen = "SELECT m.T106CodCta, MAX(a.T100Nombre),
                           SUM(IF($diario_fecha < c.fecha_desde, $deb - $cre, 0)),
                           SUM(IF($diario_fecha >= c.fecha_desde, $deb, 0)), SUM(IF($diario_fecha >= c.fecha_desde, $cre, 0)),
                           SUM($deb - $cre)
                           $join AND $diario_fecha <= c.fecha_hasta AND m.T106Agno = YEAR(c.fecha_hasta)
                           GROUP BY m.T106CodCta ORDER BY 1";
            } else {
                $columnas = [['Cuenta'], ['Nombre de la cuenta'], ['Saldo', 'numero']];
                $nota = 'Saldos de activos, pasivos y patrimonio del ejercicio seleccionado.';
                $resultado_etiqueta = 'Resultado del ejercicio';
                $origen = "SELECT m.T106CodCta, MAX(a.T100Nombre),
                           SUM(IF(LEFT(m.T106CodCta, 1) = '1', $deb - $cre, $cre - $deb))
                           $join AND $diario_fecha <= c.fecha_hasta AND m.T106Agno = YEAR(c.fecha_hasta)
                           AND LEFT(m.T106CodCta, 1) IN ('1','2','3')
                           GROUP BY m.T106CodCta
                           UNION ALL
                           SELECT '3-RESULT', ?, SUM($cre - $deb) $join
                           AND $diario_fecha <= c.fecha_hasta AND m.T106Agno = YEAR(c.fecha_hasta)
                           AND LEFT(m.T106CodCta, 1) IN ('4','5','6','7')
                           HAVING COUNT(*) > 0 ORDER BY 1";
                $parametros[] = $resultado_etiqueta;
            }
            break;
        // ---- Informes de PuntoFactura (F6). El vendedor es un filtro opcional; las ventas excluyen facturas anuladas.
        case 'ventas_vendedor':
            $columnas = [['Vendedor'], ['Facturas', 'numero'], ['Total facturado', 'numero']];
            $origen = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), COUNT(*), SUM($factura_total)
                FROM T604FACTURA f CROSS JOIN c LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . '
                GROUP BY f.T604Vendedor, v.T625Nombre ORDER BY 1';
            break;
        case 'ventas_tipo':
        case 'ventas_vendedor_tipo':
            $linea_cantidad = num_sql('l.T605Cantidad');
            $linea_base = num_sql('l.T605Valor');
            $linea_iva = num_sql('l.T605ValorIVA');
            $linea_descuento = num_sql('l.T605Descuento');
            $tipo_producto = "(SELECT TRIM(p.T603Tipo) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = l.T605CodEmpresa AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1)";
            $tipo_nombre = "CASE $tipo_producto WHEN '1' THEN 'Artículo de bodega' WHEN '2' THEN 'Servicio' ELSE 'Sin tipo' END";
            $por_vendedor = $clase === 'ventas_vendedor_tipo';
            $columnas = array_merge($por_vendedor ? [['Vendedor']] : [], [['Tipo de producto'], ['Ventas sin IVA', 'numero'], ['IVA', 'numero'], ['Descuentos', 'numero'], ['Total', 'numero']]);
            $nota = 'Ventas sin IVA es cantidad por valor base. El descuento de cada línea incluye IVA y se resta del total.';
            $origen = 'SELECT ' . ($por_vendedor ? "CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), " : '')
                . "$tipo_nombre, SUM($linea_cantidad * $linea_base), SUM($linea_iva), SUM($linea_descuento), SUM($linea_cantidad * $linea_base + $linea_iva - $linea_descuento)
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros)
                . ($por_vendedor ? ' GROUP BY f.T604Vendedor, v.T625Nombre, 2 ORDER BY 1, 2' : ' GROUP BY 1 ORDER BY 1');
            break;
        case 'facturas_resumen':
            $factura_iva = num_sql('f.T604TotalIVA');
            $factura_descuento = num_sql('f.T604TotalDescuento');
            $columnas = [['Forma de pago'], ['Factura'], ['Fecha'], ['Cliente'], ['Valor sin IVA', 'numero'], ['Descuentos', 'numero'],
                ['Sin IVA menos descuentos', 'numero'], ['IVA', 'numero'], ['Total', 'numero'], ['Estado']];
            $nota = 'Incluye las facturas anuladas, marcadas en la columna Estado.';
            $origen = "SELECT TRIM(p.T616Nombre), CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura), f.T604Fecha,
                    CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . tercero_nombre('t') . ", '')),
                    $factura_total - $factura_iva + $factura_descuento, $factura_descuento, $factura_total - $factura_iva, $factura_iva, $factura_total,
                    IF(COALESCE(f.T604Cancelado, 'N') = 'S', 'Anulada', 'Activa')
                FROM T604FACTURA f CROSS JOIN c
                LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.empresa AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo)" . informe_condicion('f.T604CodFormaPago', 'forma', $filtros, $parametros)
                . ' ORDER BY 1, ' . $factura_fecha . ', CAST(f.T604NumFactura AS UNSIGNED)';
            break;
        case 'impacto':
            $linea_cantidad = num_sql('l.T605Cantidad');
            $columnas = [['Cliente'], ['Veces que compró', 'numero'], ['Cantidad', 'numero'], ['Primera compra'], ['Última compra']];
            $nota = 'Cuenta las facturas activas del período en las que cada cliente compró el producto.';
            $origen = "SELECT CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . tercero_nombre('t') . ", '')), COUNT(DISTINCT f.T604Prefijo, f.T604NumFactura),
                    SUM($linea_cantidad), DATE_FORMAT(MIN($factura_fecha), '%d/%m/%Y'), DATE_FORMAT(MAX($factura_fecha), '%d/%m/%Y')
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND l.T605CodConcepto = c.codigo
                  AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . '
                GROUP BY f.T604CodTercero, t.T12RazonSocial, t.T12Nombre, t.T12Nombre2, t.T12Apellido, t.T12Apellido2 ORDER BY 2 DESC, 1';
            break;
        case 'rotacion':
            $linea_cantidad = num_sql('l.T605Cantidad');
            $devuelta = num_sql('m.T612Cantidad');
            $columnas = [['Código'], ['Producto'], ['Vendido', 'numero'], ['Devuelto', 'numero'], ['Neto', 'numero']];
            $nota = 'Vendido: facturas activas. Devuelto: devoluciones de clientes del período. Sin código se listan todos los productos con movimiento.';
            $nombre_x = '(SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = x.empresa AND p.T603Codigo = x.codigo ORDER BY p.T603CodTemporada LIMIT 1)';
            $origen = "SELECT x.codigo, $nombre_x, SUM(x.vendido), SUM(x.devuelto), SUM(x.vendido) - SUM(x.devuelto)
                FROM (
                    SELECT l.T605CodConcepto AS codigo, $linea_cantidad AS vendido, 0 AS devuelto, c.empresa AS empresa
                    FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                      AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR l.T605CodConcepto = c.codigo)
                    UNION ALL
                    SELECT m.T612CodArticulo, 0, $devuelta, c.empresa
                    FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno
                      AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                      AND $compra_fecha BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR m.T612CodArticulo = c.codigo)
                ) x GROUP BY x.empresa, x.codigo ORDER BY 2, 1";
            break;
        case 'iva_ventas':
            $columnas = [['Prefijo'], ['% IVA', 'numero'], ['Base ventas', 'numero'], ['IVA ventas', 'numero'], ['Base devoluciones', 'numero'],
                ['IVA devoluciones', 'numero'], ['Base neta', 'numero'], ['Total neto con IVA', 'numero']];
            $nota = 'Agrupa por prefijo de la factura y porcentaje de IVA. Las devoluciones se asignan al prefijo de su factura.';
            $origen = "SELECT x.prefijo, x.porc, SUM(x.base_v), SUM(x.iva_v), SUM(x.base_d), SUM(x.iva_d), SUM(x.base_v) - SUM(x.base_d), SUM(x.base_v + x.iva_v - x.base_d - x.iva_d)
                FROM (
                    SELECT f.T604Prefijo AS prefijo, " . num_sql('l.T605PorcIVA') . " AS porc, " . num_sql('l.T605Cantidad') . ' * ' . num_sql('l.T605Valor') . " AS base_v,
                        " . num_sql('l.T605ValorIVA') . " AS iva_v, 0 AS base_d, 0 AS iva_d
                    FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                    UNION ALL
                    SELECT h.T611Prefijo, " . num_sql('m.T612PorcIVA') . ", 0, 0, " . num_sql('m.T612Cantidad') . ' * ' . num_sql('m.T612ValorArticulo') . ", " . num_sql('m.T612ValorIVA') . "
                    FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno
                      AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                      AND $compra_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                ) x GROUP BY x.prefijo, x.porc ORDER BY 1, 2";
            break;
        case 'cierre_caja':
            $columnas = [['Vendedor'], ['Efectivo', 'numero'], ['Otros medios de pago', 'numero'], ['Crédito', 'numero'], ['Total ventas', 'numero'], ['Abonos recibidos', 'numero']];
            $nota = 'Efectivo es la forma de pago 1. Otros medios son las formas sin cartera distintas de efectivo. Los gastos del día no se incluyen.';
            $abono_fecha = fecha_sql('a.T626Fecha');
            $origen = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(x.vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), SUM(x.efectivo), SUM(x.otros), SUM(x.credito), SUM(x.efectivo + x.otros + x.credito), SUM(x.abonos)
                FROM (
                    SELECT f.T604Vendedor AS vendedor, IF(p.T616Cartera <> 'S' AND f.T604CodFormaPago = '1', $factura_total, 0) AS efectivo,
                        IF(p.T616Cartera <> 'S' AND f.T604CodFormaPago <> '1', $factura_total, 0) AS otros, IF(p.T616Cartera = 'S', $factura_total, 0) AS credito, 0 AS abonos
                    FROM T604FACTURA f CROSS JOIN c LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago
                    WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . "
                    UNION ALL
                    SELECT f.T604Vendedor, 0, 0, 0, " . num_sql('a.T626Valor') . "
                    FROM T626ABONO a JOIN T604FACTURA f ON f.T604CodEmpresa = a.T626CodEmpresa AND f.T604Prefijo = a.T626Prefijo AND f.T604NumFactura = a.T626NumFactura
                    CROSS JOIN c WHERE a.T626CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $abono_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . "
                ) x LEFT JOIN T625VENDEDOR v ON v.T625Codigo = x.vendedor GROUP BY x.vendedor, v.T625Nombre ORDER BY 1";
            break;
        case 'diario':
            $linea_cantidad = num_sql('l.T605Cantidad');
            $linea_base = num_sql('l.T605Valor');
            $linea_iva = num_sql('l.T605ValorIVA');
            $columnas = [['Fecha'], ['Prefijo'], ['Factura inicial'], ['Factura final'], ['Facturas', 'numero'], ['Ventas gravadas', 'numero'], ['Ventas sin IVA', 'numero'], ['IVA', 'numero'], ['Total', 'numero']];
            $nota = 'Informe diario por prefijo. Gravadas son las líneas con IVA; sin IVA son las exentas o excluidas.';
            $origen = "SELECT DATE_FORMAT($factura_fecha, '%d/%m/%Y'), f.T604Prefijo, MIN(CAST(f.T604NumFactura AS UNSIGNED)), MAX(CAST(f.T604NumFactura AS UNSIGNED)), COUNT(DISTINCT f.T604NumFactura),
                    SUM(IF($linea_iva > 0, $linea_cantidad * $linea_base, 0)), SUM(IF($linea_iva > 0, 0, $linea_cantidad * $linea_base)), SUM($linea_iva),
                    SUM($linea_cantidad * $linea_base + $linea_iva - " . num_sql('l.T605Descuento') . ")
                FROM T604FACTURA f LEFT JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . "
                GROUP BY $factura_fecha, f.T604Prefijo ORDER BY $factura_fecha, 2";
            break;
        case 'devoluciones_clientes':
            $columnas = [['Fecha'], ['Devolución'], ['Código'], ['Producto'], ['Cantidad', 'numero'], ['Valor unitario sin IVA', 'numero'], ['IVA', 'numero'], ['Total con IVA', 'numero']];
            $origen = "SELECT h.T611Fecha, CONCAT_WS('-', h.T611TipoTransaccion, h.T611NumeroDoc), m.T612CodArticulo,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = h.T611CodEmpresa AND p.T603Codigo = m.T612CodArticulo ORDER BY p.T603CodTemporada LIMIT 1),
                    " . num_sql('m.T612Cantidad') . ", " . num_sql('m.T612ValorArticulo') . ", " . num_sql('m.T612ValorIVA') . ",
                    " . num_sql('m.T612Cantidad') . ' * ' . num_sql('m.T612ValorArticulo') . ' + ' . num_sql('m.T612ValorIVA') . "
                FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno
                  AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                  AND $compra_fecha BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR m.T612CodArticulo = c.codigo)
                ORDER BY $compra_fecha, 2, m.T612Consecutivo";
            break;
        case 'comision_contado':
        case 'comision_credito':
            $credito = $clase === 'comision_credito';
            $factura_iva = num_sql('f.T604TotalIVA');
            $factura_descuento = num_sql('f.T604TotalDescuento');
            $devolucion_base = '(SELECT COALESCE(SUM(' . num_sql('d.T611ValorBase') . "), 0) FROM T611DOCUMENTO d WHERE d.T611CodEmpresa = f.T604CodEmpresa AND d.T611TipoTransaccion = '6'
                AND COALESCE(d.T611Anular, 'N') <> 'S' AND d.T611Prefijo = f.T604Prefijo AND d.T611NumFactura = f.T604NumFactura)";
            $porcentaje = '(SELECT ' . num_sql($credito ? 'e.T10ComisionCredito' : 'e.T10ComisionContado') . ' FROM T10EMPRESA e WHERE e.T10CodEmpresa = c.empresa)';
            $columnas = [['Vendedor'], ['Factura'], ['Fecha'], ['Total', 'numero'], ['IVA', 'numero'], ['Descuento', 'numero'], ['Devoluciones sin IVA', 'numero'], ['Base', 'numero'], ['% comisión', 'numero'], ['Comisión', 'numero']];
            $nota = 'Base: total de la factura menos IVA y menos devoluciones sin IVA; el total ya descuenta el descuento. El porcentaje sale de la empresa.';
            $origen = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura), f.T604Fecha,
                    $factura_total, $factura_iva, $factura_descuento, $devolucion_base, $factura_total - $factura_iva - $devolucion_base, $porcentaje,
                    ROUND(($factura_total - $factura_iva - $devolucion_base) * $porcentaje / 100, 2)
                FROM T604FACTURA f CROSS JOIN c JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = '" . ($credito ? 'S' : 'N') . "'
                LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . "
                ORDER BY 1, $factura_fecha, CAST(f.T604NumFactura AS UNSIGNED)";
            break;
        case 'comision_recaudo':
            $abono_fecha = fecha_sql('a.T626Fecha');
            $valor = num_sql('a.T626Valor');
            $factura_iva = num_sql('f.T604TotalIVA');
            $iva_abono = "IF($factura_total > 0, $valor * $factura_iva / $factura_total, 0)";
            $porcentaje = '(SELECT ' . num_sql('e.T10ComisionRecaudo') . ' FROM T10EMPRESA e WHERE e.T10CodEmpresa = c.empresa)';
            $columnas = [['Vendedor'], ['Factura'], ['Abono'], ['Fecha'], ['Recaudo', 'numero'], ['IVA del recaudo', 'numero'], ['Base', 'numero'], ['% comisión', 'numero'], ['Comisión', 'numero']];
            $nota = 'El IVA del recaudo es proporcional al IVA de la factura. Base: recaudo menos su IVA.';
            $origen = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura),
                    CONCAT_WS('-', a.T626PrefijoAbono, a.T626NumAbono), a.T626Fecha, $valor, $iva_abono, $valor - $iva_abono, $porcentaje, ROUND(($valor - $iva_abono) * $porcentaje / 100, 2)
                FROM T626ABONO a JOIN T604FACTURA f ON f.T604CodEmpresa = a.T626CodEmpresa AND f.T604Prefijo = a.T626Prefijo AND f.T604NumFactura = a.T626NumFactura
                CROSS JOIN c LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE a.T626CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $abono_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . "
                ORDER BY 1, $abono_fecha, 3";
            break;
        case 'comision_articulo':
            $linea_cantidad = num_sql('l.T605Cantidad');
            $linea_base = num_sql('l.T605Valor');
            $linea_iva = num_sql('l.T605ValorIVA');
            $linea_descuento = num_sql('l.T605Descuento');
            $columnas = [['Vendedor'], ['Código'], ['Producto'], ['Cantidad', 'numero'], ['Ventas sin IVA', 'numero'], ['IVA', 'numero'], ['Descuento', 'numero'], ['Devoluciones sin IVA', 'numero'], ['% comisión', 'numero'], ['Base', 'numero'], ['Comisión', 'numero']];
            $nota = 'Base: ventas sin IVA menos descuento menos devoluciones sin IVA. El porcentaje sale de cada producto.';
            $origen = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(z.vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), z.codigo,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = z.empresa AND p.T603Codigo = z.codigo ORDER BY p.T603CodTemporada LIMIT 1),
                    SUM(z.cantidad), SUM(z.base), SUM(z.iva), SUM(z.descuento), SUM(z.devolucion), z.porc,
                    SUM(z.base - z.descuento - z.devolucion), ROUND(SUM(z.base - z.descuento - z.devolucion) * z.porc / 100, 2)
                FROM (
                    SELECT f.T604Vendedor AS vendedor, l.T605CodConcepto AS codigo, c.empresa AS empresa, $linea_cantidad AS cantidad, $linea_cantidad * $linea_base AS base,
                        $linea_iva AS iva, $linea_descuento AS descuento, 0 AS devolucion,
                        (SELECT " . num_sql('p.T603PorcComision') . " FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1) AS porc
                    FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $factura_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . "
                    UNION ALL
                    SELECT f.T604Vendedor, m.T612CodArticulo, c.empresa, 0, 0, 0, 0, " . num_sql('m.T612Cantidad') . ' * ' . num_sql('m.T612ValorArticulo') . ",
                        (SELECT " . num_sql('p.T603PorcComision') . " FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = m.T612CodArticulo ORDER BY p.T603CodTemporada LIMIT 1)
                    FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                    JOIN T604FACTURA f ON f.T604CodEmpresa = h.T611CodEmpresa AND f.T604Prefijo = h.T611Prefijo AND f.T604NumFactura = h.T611NumFactura
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S' AND $compra_fecha BETWEEN c.fecha_desde AND c.fecha_hasta" . informe_vendedor('f.T604Vendedor', $filtros, $parametros) . "
                ) z LEFT JOIN T625VENDEDOR v ON v.T625Codigo = z.vendedor GROUP BY z.vendedor, v.T625Nombre, z.codigo, z.empresa, z.porc ORDER BY 1, 3";
            break;
        case 'compras_fecha':
            $columnas = [['Documento'], ['Fecha'], ['Factura del proveedor'], ['Proveedor'], ['Subtotal', 'numero'], ['IVA', 'numero'], ['Total', 'numero']];
            $origen = "SELECT CONCAT_WS('-', h.T611TipoTransaccion, h.T611NumeroDoc), h.T611Fecha, h.T611NumFactura,
                    CONCAT_WS(' · ', h.T611CodProveedor, NULLIF(" . tercero_nombre('t') . ", '')), " . num_sql('h.T611ValorBase') . ', ' . num_sql('h.T611ValorIVA') . ', ' . num_sql('h.T611ValorTtFactura') . "
                FROM T611DOCUMENTO h JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
                CROSS JOIN c LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
                WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S' AND $compra_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR h.T611CodProveedor = c.codigo)
                ORDER BY $compra_fecha, CAST(h.T611NumeroDoc AS UNSIGNED)";
            break;
        case 'cargue':
            if (!preg_match('/^([A-Za-z0-9]{1,5})-(\d{1,10})-(\d{1,10})$/', $codigo, $m)) {
                throw new InvalidArgumentException('Use prefijo-factura inicial-factura final, por ejemplo 1-100-120.');
            }
            $linea_cantidad = num_sql('l.T605Cantidad');
            $columnas = [['Código'], ['Producto'], ['Cantidad', 'numero']];
            $nota = 'Suma de los productos de las facturas activas del prefijo, de la factura inicial a la final.';
            $parametros = [$empresa, $desde, $hasta, '', $m[1], (int) $m[2], (int) $m[3]];
            $origen = "SELECT l.T605CodConcepto, (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1),
                    SUM($linea_cantidad)
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND f.T604Prefijo = ?
                  AND CAST(f.T604NumFactura AS UNSIGNED) BETWEEN ? AND ?
                GROUP BY c.empresa, l.T605CodConcepto ORDER BY 2, 1";
            break;
        // ---- Informes contables de PuntoCont (F9): plan de cuentas, libro mayor, estados financieros y certificados de retención.
        case 'plan_cuentas':
            $columnas = [['Cuenta'], ['Nombre'], ['Nivel', 'numero'], ['Naturaleza'], ['Movimiento']];
            $nota = 'Plan de cuentas del ejercicio de la fecha final. Sin prefijo se listan todas las cuentas.';
            $origen = "SELECT a.T100CodCta, TRIM(a.T100Nombre), " . num_sql('a.T100Nivel') . ", IF(TRIM(a.T100Naturaleza) = '1', 'Débito', 'Crédito'), IF(a.T100Movimiento = 'S', 'Sí', 'No')
                FROM T100CUENTA a CROSS JOIN c
                WHERE a.T100CodEmpresa = c.empresa AND a.T100Agno = YEAR(c.fecha_hasta) AND (c.codigo = '' OR LEFT(a.T100CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                ORDER BY a.T100CodCta";
            break;
        case 'mayor':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columnas = [['Mes'], ['Cuenta'], ['Nombre de la cuenta'], ['Débito', 'numero'], ['Crédito', 'numero'], ['Saldo del mes', 'numero']];
            $nota = 'Libro diario mayor: movimiento de cada mes por cuenta de cuatro dígitos. El saldo es débito menos crédito.';
            $origen = "SELECT DATE_FORMAT($diario_fecha, '%Y-%m'), LEFT(m.T106CodCta, 4),
                    (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = LEFT(m.T106CodCta, 4) LIMIT 1),
                    SUM($deb), SUM($cre), SUM($deb - $cre)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $diario_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                GROUP BY 1, 2, m.T106CodEmpresa, m.T106Agno, LEFT(m.T106CodCta, 4) ORDER BY 1, 2";
            break;
        case 'resultados':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columnas = [['Cuenta'], ['Nombre'], ['Valor', 'numero']];
            $nota = 'Estado de ganancias y pérdidas del período. Ingresos (4) menos gastos (5), costos de ventas (6) y costos de producción (7).';
            $detalle = "FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = m.T106CodCta
                WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $diario_fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7') AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)";
            $valor_cuenta = "IF(LEFT(m.T106CodCta, 1) = '4', $cre - $deb, $deb - $cre)";
            $origen = "SELECT m.T106CodCta, MAX(TRIM(a.T100Nombre)), SUM($valor_cuenta) $detalle GROUP BY m.T106CodCta
                UNION ALL
                SELECT LEFT(m.T106CodCta, 1), CASE LEFT(m.T106CodCta, 1) WHEN '4' THEN 'TOTAL INGRESOS' WHEN '5' THEN 'TOTAL GASTOS' WHEN '6' THEN 'TOTAL COSTOS DE VENTAS' ELSE 'TOTAL COSTOS DE PRODUCCIÓN' END, SUM($valor_cuenta) $detalle GROUP BY LEFT(m.T106CodCta, 1)
                UNION ALL
                SELECT '9', 'UTILIDAD (PÉRDIDA) DEL PERÍODO', SUM($cre - $deb) $detalle HAVING COUNT(*) > 0
                ORDER BY 1";
            // El detalle va dos veces más: cada UNION lleva sus propios parámetros
            break;
        case 'patrimonio':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columnas = [['Cuenta'], ['Nombre'], ['Saldo inicial', 'numero'], ['Aumentos', 'numero'], ['Disminuciones', 'numero'], ['Saldo final', 'numero']];
            $nota = 'Cambios en el patrimonio (clase 3) por cuenta de dos dígitos, dentro del ejercicio de la fecha final. El resultado del período no se incluye hasta el cierre.';
            $origen = "SELECT LEFT(m.T106CodCta, 2),
                    (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = LEFT(m.T106CodCta, 2) LIMIT 1),
                    SUM(IF($diario_fecha < c.fecha_desde, $cre - $deb, 0)), SUM(IF($diario_fecha >= c.fecha_desde, $cre, 0)), SUM(IF($diario_fecha >= c.fecha_desde, $deb, 0)), SUM($cre - $deb)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND m.T106Agno = YEAR(c.fecha_hasta) AND $diario_fecha <= c.fecha_hasta
                  AND LEFT(m.T106CodCta, 1) = '3' AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                GROUP BY m.T106CodEmpresa, m.T106Agno, LEFT(m.T106CodCta, 2) ORDER BY 1";
            break;
        case 'situacion':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columnas = [['Cuenta'], ['Nombre'], ['Saldo inicial', 'numero'], ['Saldo final', 'numero'], ['Variación', 'numero'], ['Origen de fondos', 'numero'], ['Aplicación de fondos', 'numero']];
            $nota = 'Cambios en la situación financiera: variación de activos, pasivos y patrimonio por cuenta de dos dígitos. El aumento de un activo aplica fondos; el aumento de un pasivo o del patrimonio los origina. La última fila es el resultado del período.';
            $saldo = "IF(LEFT(m.T106CodCta, 1) = '1', $deb - $cre, $cre - $deb)";
            $origen = "SELECT x.cuenta, x.nombre, x.inicial, x.final, x.final - x.inicial,
                    IF(x.clase = '1', IF(x.final - x.inicial < 0, x.inicial - x.final, 0), IF(x.final - x.inicial > 0, x.final - x.inicial, 0)),
                    IF(x.clase = '1', IF(x.final - x.inicial > 0, x.final - x.inicial, 0), IF(x.final - x.inicial < 0, x.inicial - x.final, 0))
                FROM (
                    SELECT LEFT(m.T106CodCta, 2) AS cuenta, LEFT(m.T106CodCta, 1) AS clase,
                        (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = LEFT(m.T106CodCta, 2) LIMIT 1) AS nombre,
                        SUM(IF($diario_fecha < c.fecha_desde, $saldo, 0)) AS inicial, SUM($saldo) AS final
                    FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                    CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND m.T106Agno = YEAR(c.fecha_hasta) AND $diario_fecha <= c.fecha_hasta
                      AND LEFT(m.T106CodCta, 1) IN ('1', '2', '3') AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                    GROUP BY m.T106CodEmpresa, m.T106Agno, LEFT(m.T106CodCta, 2), LEFT(m.T106CodCta, 1)
                ) x
                UNION ALL
                SELECT '9', 'RESULTADO DEL PERÍODO', 0, SUM($cre - $deb), SUM($cre - $deb), IF(SUM($cre - $deb) > 0, SUM($cre - $deb), 0), IF(SUM($cre - $deb) < 0, -SUM($cre - $deb), 0)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND m.T106Agno = YEAR(c.fecha_hasta) AND $diario_fecha <= c.fecha_hasta
                  AND $diario_fecha >= c.fecha_desde AND LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7') HAVING COUNT(*) > 0
                ORDER BY 1";
            break;
        case 'relacion_terceros':
            $columnas = [['Documento'], ['Nombre'], ['Dirección'], ['Ciudad'], ['Teléfono'], ['Tipos']];
            $nota = 'Terceros del cliente con sus tipos: cliente (1), proveedor (2) y empleado (3). Sin documento se listan todos.';
            $origen = "SELECT t.T12Nit, " . tercero_nombre('t') . ", TRIM(t.T12Direccion),
                    (SELECT TRIM(y.T20Nombre) FROM T20CIUDAD y WHERE y.T20CodDpto = t.T12CodDpto AND y.T20Codigo = t.T12CodCiudad LIMIT 1), TRIM(t.T12Telefono),
                    (SELECT GROUP_CONCAT(CASE TRIM(p.T13CodTipoTer) WHEN '1' THEN 'Cliente' WHEN '2' THEN 'Proveedor' WHEN '3' THEN 'Empleado' ELSE TRIM(p.T13CodTipoTer) END ORDER BY p.T13CodTipoTer SEPARATOR ', ')
                       FROM T13TERCEROPORTIPO p WHERE p.T13CodEmpresa = t.T12CodEmpresa AND p.T13Nit = t.T12Nit)
                FROM T12TERCERO t CROSS JOIN c WHERE t.T12CodEmpresa = c.empresa AND (c.codigo = '' OR t.T12Nit = c.codigo) ORDER BY 2, 1";
            break;
        case 'retencion_fuente':
        case 'retencion_iva':
        case 'retencion_ica':
            $prefijo_cuenta = ['retencion_fuente' => '2365', 'retencion_iva' => '2367', 'retencion_ica' => '2368'][$clase];
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $porcentaje = num_sql('a.T100PorcRetencion');
            $columnas = [['Tercero'], ['Cuenta'], ['Concepto'], ['% retención', 'numero'], ['Base estimada', 'numero'], ['Valor retenido', 'numero']];
            $nota = "Certificado de retenciones practicadas, cuentas $prefijo_cuenta, en el período. La base se estima con el porcentaje de la cuenta; sin porcentaje queda vacía.";
            $origen = "SELECT CONCAT_WS(' · ', m.T106Nit, NULLIF(" . tercero_nombre('t') . ", '')), m.T106CodCta, TRIM(a.T100Nombre), $porcentaje,
                    IF($porcentaje > 0, ROUND(SUM($cre - $deb) * 100 / $porcentaje, 2), NULL), SUM($cre - $deb)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = m.T106CodCta
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = m.T106CodEmpresa AND t.T12Nit = m.T106Nit
                WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND LEFT(m.T106CodCta, 4) = '$prefijo_cuenta'
                  AND $diario_fecha BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR m.T106Nit = c.codigo)
                GROUP BY m.T106Nit, m.T106CodCta, a.T100Nombre, a.T100PorcRetencion, t.T12RazonSocial, t.T12Nombre, t.T12Nombre2, t.T12Apellido, t.T12Apellido2
                HAVING SUM($cre - $deb) <> 0 ORDER BY 1, 2";
            break;
    }

    $con = 'WITH c AS (SELECT ? AS empresa, CAST(? AS DATE) AS fecha_desde, CAST(? AS DATE) AS fecha_hasta, ? AS codigo)';
    $st = $bd->prepare("$con $origen LIMIT " . (INFORME_FILAS_LIMITE + 1));
    $st->execute($parametros);
    return ['columnas' => $columnas, 'filas' => $st->fetchAll(PDO::FETCH_NUM), 'nota' => $nota];
}
