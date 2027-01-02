<?php
// Module views: which table each one lists, how it is searched and what it shows.
// FILE: app/core/screens.php
//
// alias   alias of the main table in 'tablas'
// pk      columns of the main table that identify a record; null if it has none
// cols    [label, SQL expression, type]; the type is texto (default) or dinero
// busqueda SQL expressions the search box looks in
// hijos   child rows shown in the detail; 'donde' relates a child column to a parent column

// Same shape for accounting and NIIF documents, which differ only in table names
function accounting_screen(string $suffix): array
{
    return [
        'alias' => 'd',
        'tablas' => "T104DOCUMENTO$suffix d LEFT JOIN T26TIPODOCUMENTOCIA k ON k.T26CodEmpresa = d.T104CodEmpresa AND k.T26Codigo = d.T104CodTipoDoc",
        'pk' => ['T104CodEmpresa', 'T104Agno', 'T104CodTipoDoc', 'T104NumeroDoc'],
        'cols' => [
            ['Año', 'd.T104Agno'],
            ['Tipo de comprobante', 'k.T26Nombre'],
            ['Número', 'd.T104NumeroDoc'],
            ['Fecha', 'd.T104Fecha'],
            ['Concepto', 'd.T104Concepto'],
            ['Valor total', 'd.T104ValorTotal', 'dinero'],
            ['Anulado', 'd.T104Anulado'],
        ],
        'busqueda' => ['d.T104NumeroDoc', 'd.T104Concepto', 'k.T26Nombre'],
        'orden' => date_sql('d.T104Fecha') . ' DESC, CAST(d.T104NumeroDoc AS UNSIGNED) DESC',
        'titulo' => 'Documento {T104NumeroDoc}',
        'hijos' => [[
            'titulo' => 'Movimientos',
            'tablas' => "T106MOVIMIENTO$suffix m LEFT JOIN T100CUENTA$suffix c ON c.T100CodEmpresa = m.T106CodEmpresa AND c.T100Agno = m.T106Agno AND c.T100CodCta = m.T106CodCta",
            'donde' => [
                'm.T106CodEmpresa' => 'T104CodEmpresa', 'm.T106Agno' => 'T104Agno',
                'm.T106CodTipoDoc' => 'T104CodTipoDoc', 'm.T106NumeroDoc' => 'T104NumeroDoc',
            ],
            'cols' => [
                ['Cuenta', 'm.T106CodCta'],
                ['Nombre de la cuenta', 'c.T100Nombre'],
                ['Tercero', 'm.T106Nit'],
                ['Detalle', 'm.T106Detalle'],
                ['Débito', 'm.T106ValorDebito', 'dinero'],
                ['Crédito', 'm.T106ValorCredito', 'dinero'],
            ],
            'orden' => 'CAST(m.T106ConsecCta AS UNSIGNED), m.T106CodCta',
        ]],
    ];
}

// Stock of an inventory row, computed with exact decimals and shown without trailing zeros
$stock = '(' . num_sql('s.T637CantEntrada') . ' - ' . num_sql('s.T637CantSalida') . ') + 0e0';

// Condition: the third party 't' has the given type (1 customer, 2 supplier, 3 employee)
$of_type = static fn(string $type) =>
    "EXISTS (SELECT 1 FROM T13TERCEROPORTIPO y WHERE y.T13CodEmpresa = t.T12CodEmpresa AND y.T13Nit = t.T12Nit AND y.T13CodTipoTer = '$type')";

// Some legacy format names contain UTF-8 accents decoded as Windows-1252.
$format_name = 'x.T53Nombre';
foreach (['Ã©' => 'é', "Ã\u{00AD}" => 'í', 'Ã³' => 'ó', 'Ãš' => 'Ú'] as $legacy => $accent) {
    $format_name = "REPLACE($format_name, '$legacy', '$accent')";
}

// Column of the latest numbering resolution of the prefix of row 'x' in the DIAN view
$last_resolution = static fn(string $col) =>
    "(SELECT r.$col FROM T704RANGOFACTURA r WHERE r.T704CodPrefijo = x.T629Codigo ORDER BY "
    . date_sql('r.T704FechaIni') . ' DESC LIMIT 1)';

// Relation that gives the concept name of an item row; $p is the column prefix, such as T605
$item_line = static fn(string $d, string $p) =>
    "LEFT JOIN T603CONCEPTO c ON c.T603CodEmpresa = $d.{$p}CodEmpresa AND c.T603Codigo = $d.{$p}CodConcepto";

return [
    'terceros' => [
        'nuevo' => ['/modulo/terceros/nuevo', 'Nuevo tercero'],
        'editar_cfg' => ['ruta' => '/modulo/terceros/editar', 'texto' => 'Editar tercero'],
        'alias' => 't',
        'tablas' => 'T12TERCERO t',
        'pk' => ['T12CodEmpresa', 'T12Nit'],
        'nota' => 'Las personas y empresas con las que se relaciona el negocio. Cada factura, abono y compra apunta a una de ellas.',
        'filtro' => [
            'opciones_lista' => [
                '1' => ['Clientes', $of_type('1')],
                '2' => ['Proveedores', $of_type('2')],
                '3' => ['Empleados', $of_type('3')],
                'n' => ['Sin clasificar', 'NOT EXISTS (SELECT 1 FROM T13TERCEROPORTIPO y WHERE y.T13CodEmpresa = t.T12CodEmpresa AND y.T13Nit = t.T12Nit)'],
            ],
        ],
        'cols' => [
            ['NIT', "CONCAT(t.T12Nit, IF(TRIM(t.T12Dv) <> '', CONCAT('-', TRIM(t.T12Dv)), ''))"],
            ['Nombre', contact_name('t')],
            ['Tipo', "(SELECT GROUP_CONCAT(DISTINCT k.T14Nombre ORDER BY k.T14Codigo SEPARATOR ', ') FROM T13TERCEROPORTIPO y "
                . 'JOIN T14TIPOTERCERO k ON k.T14Codigo = y.T13CodTipoTer '
                . 'WHERE y.T13CodEmpresa = t.T12CodEmpresa AND y.T13Nit = t.T12Nit)'],
            ['Teléfono', 't.T12Telefono'],
            ['Celular', 't.T12Celular1'],
            ['Correo', 't.T12EMail'],
        ],
        'busqueda' => ['t.T12Nit', contact_name('t')],
        'orden' => contact_name('t'),
        'titulo' => 'Tercero {T12Nit}',
        'hijos' => [[
            'titulo' => 'Facturas del tercero',
            'tablas' => 'T604FACTURA f',
            'donde' => ['f.T604CodEmpresa' => 'T12CodEmpresa', 'f.T604CodTercero' => 'T12Nit'],
            'cols' => [
                ['Prefijo', 'f.T604Prefijo'],
                ['Número', 'f.T604NumFactura'],
                ['Fecha', 'f.T604Fecha'],
                ['Total', 'f.T604Total', 'dinero'],
            ],
            'orden' => date_sql('f.T604Fecha') . ' DESC, CAST(f.T604NumFactura AS UNSIGNED) DESC',
        ]],
    ],

    'facturas' => [
        'alias' => 'f',
        'tablas' => 'T604FACTURA f '
            . 'LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero '
            . 'LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago',
        'pk' => ['T604CodEmpresa', 'T604Prefijo', 'T604NumFactura'],
        'nuevo' => ['/modulo/facturas/nuevo', 'Nueva factura'],
        'imprimir' => ['ruta' => '/modulo/facturas/imprimir', 'texto' => 'Imprimir factura'],
        'enviar_cfg' => ['ruta' => '/modulo/facturas/enviar', 'texto' => 'Enviar factura electrónica'],
        'anular_cfg' => [
            'ruta' => '/modulo/facturas/anular', 'campo' => 'T604Cancelado', 'texto' => 'Anular factura',
            'confirmar' => '¿Anular esta factura? Se devuelven las existencias y se borra su asiento contable.',
            'anulado' => 'Esta factura está anulada.',
            'recibir' => ['ruta' => '/modulo/cobros/nuevo', 'texto' => 'Registrar abono'],
            'devolucion_cfg' => ['ruta' => '/modulo/facturas/devolucion', 'texto' => 'Devolución de cliente'],
        ],
        'cols' => [
            ['Prefijo', 'f.T604Prefijo'],
            ['Número', 'f.T604NumFactura'],
            ['Fecha', 'f.T604Fecha'],
            ['Tercero', contact_name('t')],
            ['Forma de pago', 'p.T616Nombre'],
            ['Total', 'f.T604Total', 'dinero'],
            ['IVA', 'f.T604TotalIVA', 'dinero'],
            ['CUFE', "CASE WHEN TRIM(f.T604CUFE) <> '' THEN 'Sí'
                WHEN TRIM(f.T604Digita) = 'AGIL' THEN 'Importada sin CUFE'
                WHEN TRIM(f.T604Cancelado) = 'S' THEN 'Anulada sin CUFE'
                ELSE 'Sin CUFE registrado' END"],
            ['Vendedor', '(SELECT v.T625Nombre FROM T625VENDEDOR v WHERE v.T625Codigo = f.T604Vendedor LIMIT 1)'],
            ['Saldo', "CASE WHEN COALESCE(f.T604Cancelado, 'N') <> 'S' AND p.T616Cartera = 'S' THEN "
                . num_sql('f.T604Total') . ' - ' . customer_paid_sql('f') . ' - ' . returned_sql('f') . ' ELSE 0 END', 'dinero'],
        ],
        'busqueda' => ['f.T604NumFactura', 'f.T604Prefijo', 'f.T604CodTercero', contact_name('t')],
        'orden' => date_sql('f.T604Fecha') . ' DESC, CAST(f.T604NumFactura AS UNSIGNED) DESC',
        'filtro' => ['opciones_lista' => [
            'activas' => ['Activas', "COALESCE(f.T604Cancelado, 'N') <> 'S'"],
            'anuladas' => ['Anuladas', "f.T604Cancelado = 'S'"],
        ]],
        'titulo' => 'Factura {T604Prefijo}-{T604NumFactura}',
        'otros_campos' => [
            'T604CodEmpresa' => 'Código de empresa',
            'T604CodTercero' => 'Documento del tercero',
            'T604TotalDescuento' => 'Descuento total',
            'T604CodFormaPago' => 'Código de forma de pago',
            'T604Cancelado' => 'Anulada',
            'T604FechaIni' => 'Fecha de inicio',
            'T604HoraIni' => 'Hora de inicio',
            'T604FechaFin' => 'Fecha de fin',
            'T604HoraFin' => 'Hora de fin',
            'T604TiempoFactura' => 'Duración de la facturación',
            'T604FechaVence' => 'Fecha de vencimiento',
            'T604Vendedor' => 'Código de vendedor',
            'T604Digita' => 'Usuario que registró la factura',
            'T604PorcRetencion' => 'Porcentaje de retención en la fuente',
            'T604Retencion' => 'Retención en la fuente',
            'T604Impresa' => 'Impresa',
            'T604PorcReteIVA' => 'Porcentaje de retención de IVA',
            'T604ReteIVA' => 'Retención de IVA',
            'T604PorcReteICA' => 'Porcentaje de retención de ICA',
            'T604ReteICA' => 'Retención de ICA',
            'T604PorcAUIAdmon' => 'Porcentaje de administración (AIU)',
            'T604AUIAdmon' => 'Administración (AIU)',
            'T604PorcAUIImprevisto' => 'Porcentaje de imprevistos (AIU)',
            'T604AUIImprevisto' => 'Imprevistos (AIU)',
            'T604PorcAUIUtilidad' => 'Porcentaje de utilidad (AIU)',
            'T604AUIUtilidad' => 'Utilidad (AIU)',
            'T604PorcAUIIVA' => 'Porcentaje de IVA sobre AIU',
            'T604AUIIVA' => 'IVA sobre AIU',
            'T604ValorPagado' => 'Valor pagado',
            'T604DetalleLargo' => 'Detalle ampliado',
            'T604PorcOtrosDesc' => 'Porcentaje de otros descuentos',
            'T604OtroDescuento' => 'Otros descuentos',
            'T604CodFormaPago2' => 'Código de segunda forma de pago',
            'T604TotalFormaPago1' => 'Total de la primera forma de pago',
            'T604TotalFormaPago2' => 'Total de la segunda forma de pago',
            'T604OtroTercero' => 'Documento del tercero adicional',
            'T604NomOtroTercero' => 'Nombre del tercero adicional',
            'T604ObservaOtroTercero' => 'Observación del tercero adicional',
            'T604NumAbono1' => 'Número del primer abono',
            'T604NumAbono2' => 'Número del segundo abono',
            'T604CUFE' => 'CUFE',
            'T604DesComercial' => 'Descuento comercial',
            'T604CodFormaPagoFE' => 'Código de forma de pago electrónica',
            'T604MedioPagoFE' => 'Medio de pago electrónico',
        ],
        'estados_si_no' => ['T604Cancelado', 'T604Impresa'],
        'hijos' => [[
            'titulo' => 'Ítems de la factura',
            'tablas' => 'T605FACTURADETALLE d ' . $item_line('d', 'T605'),
            'donde' => ['d.T605CodEmpresa' => 'T604CodEmpresa', 'd.T605Prefijo' => 'T604Prefijo', 'd.T605NumFactura' => 'T604NumFactura'],
            'cols' => [
                ['Ítem', 'd.T605Consecutivo'],
                ['Código', 'd.T605CodConcepto'],
                ['Concepto', 'c.T603Nombre'],
                ['Cantidad', 'd.T605Cantidad'],
                ['Valor sin IVA', 'd.T605Valor', 'dinero'],
                ['IVA', 'd.T605ValorIVA', 'dinero'],
                ['Descuento', 'd.T605Descuento', 'dinero'],
            ],
            'orden' => 'CAST(d.T605Consecutivo AS UNSIGNED)',
        ]],
    ],

    'vendedores' => [
        'alias' => 'x',
        'tablas' => 'T625VENDEDOR x',
        'pk' => ['T625Codigo'],
        'cols' => [
            ['Código', 'x.T625Codigo'],
            ['Nombre', 'x.T625Nombre'],
            ['Documento', 'x.T625Documento'],
            ['Activo', "IF(x.T625Activo = 'S', 'Sí', 'No')"],
        ],
        'busqueda' => ['x.T625Codigo', 'x.T625Nombre', 'x.T625Documento'],
        'orden' => 'x.T625Nombre, x.T625Codigo',
        'titulo' => 'Vendedor {T625Codigo} {T625Nombre}',
        'nuevo' => ['/modulo/vendedores/nuevo', 'Nuevo vendedor'],
        'editar_cfg' => ['ruta' => '/modulo/vendedores/editar', 'texto' => 'Editar vendedor'],
    ],

    'empresa' => [
        'editar_cfg' => ['ruta' => '/modulo/empresa/editar', 'texto' => 'Editar datos de la empresa'],
        'alias' => 'x',
        'tablas' => 'T10EMPRESA x',
        'pk' => ['T10CodEmpresa'],
        'nota' => 'Los datos de la empresa que se imprimen en el encabezado y el pie de las facturas.',
        'cols' => [
            ['Código', 'x.T10CodEmpresa'],
            ['Nombre', 'x.T10Nombre'],
            ['NIT', 'x.T10Nit'],
            ['Dirección', 'x.T10Direccion'],
            ['Teléfono', 'x.T10Telefono'],
            ['Correo', 'x.T10EMail'],
            ['Sitio web', 'x.T10WebSite'],
            ['Resolución impresa', 'x.T10Resolucion'],
            ['Pie de factura 1', 'x.T10ObservacionFact1'],
            ['Pie de factura 2', 'x.T10ObservacionFact2'],
        ],
        'busqueda' => ['x.T10Nombre', 'x.T10Nit'],
        'orden' => 'x.T10CodEmpresa',
        'titulo' => '{T10Nombre}',
    ],

    'resoluciones' => [
        'alias' => 'x',
        'tablas' => 'T629PREFIJO x',
        'pk' => ['T629Codigo'],
        'nota' => 'Series de numeración con su última resolución de la DIAN. «Con CUFE» cuenta las facturas que ya tienen '
            . 'código único de factura electrónica. El envío a la DIAN usa el proveedor configurado.',
        'cols' => [
            ['Prefijo', 'x.T629Codigo'],
            ['Nombre', 'x.T629Nombre'],
            ['Activo', "IF(x.T629Activo = 'S', 'Sí', 'No')"],
            ['Factura electrónica', "IF(x.T629FactElectro = 'S', 'Sí', 'No')"],
            ['POS electrónico', "IF(x.T629PosElectro = 'S', 'Sí', 'No')"],
            ['Resolución', $last_resolution('T704Resolucion')],
            ['Vigente hasta', $last_resolution('T704FechaFin')],
            ['Rango autorizado', "CONCAT_WS(' - ', " . $last_resolution('T704NumeroIni') . ', ' . $last_resolution('T704NumeroFin') . ')'],
            ['Facturas', '(SELECT COUNT(*) FROM T604FACTURA f WHERE f.T604Prefijo = x.T629Codigo)'],
            ['Con CUFE', "(SELECT COUNT(*) FROM T604FACTURA f WHERE f.T604Prefijo = x.T629Codigo AND TRIM(f.T604CUFE) <> '')"],
        ],
        'busqueda' => ['x.T629Codigo', 'x.T629Nombre'],
        'orden' => 'CAST(x.T629Codigo AS UNSIGNED), x.T629Codigo',
        'titulo' => 'Prefijo {T629Codigo} {T629Nombre}',
        'hijos' => [[
            'titulo' => 'Resoluciones de numeración',
            'tablas' => 'T704RANGOFACTURA r',
            'donde' => ['r.T704CodPrefijo' => 'T629Codigo'],
            'cols' => [
                ['Resolución', 'r.T704Resolucion'],
                ['Desde', 'r.T704FechaIni'],
                ['Hasta', 'r.T704FechaFin'],
                ['Número inicial', 'r.T704NumeroIni'],
                ['Número final', 'r.T704NumeroFin'],
                ['Observación', 'r.T704Observacion'],
            ],
            'orden' => date_sql('r.T704FechaIni') . ' DESC',
        ]],
    ],

    'productos' => [
        'nuevo' => ['/modulo/productos/nuevo', 'Nuevo producto'],
        'extra' => [['/modulo/productos/precios', 'Cambiar precios de una lista'], ['/modulo/productos/etiquetas', 'Etiquetas de código de barras']],
        'editar_cfg' => ['ruta' => '/modulo/productos/editar', 'texto' => 'Editar producto'],
        'receta_cfg' => ['ruta' => '/modulo/productos/receta', 'texto' => 'Receta'],
        'alias' => 'c',
        'tablas' => 'T603CONCEPTO c',
        'pk' => ['T603CodEmpresa', 'T603Codigo', 'T603CodTemporada'],
        'cols' => [
            ['Código', 'c.T603Codigo'],
            ['Nombre', 'c.T603Nombre'],
            ['Tipo', 'c.T603Tipo', 'tipo_producto'],
            ['Unidad de medida', 'c.T603UnidadMedida', 'unidad'],
            ['Costo promedio', 'c.T603CostoPromedio', 'dinero'],
            ['Última compra', 'c.T603UltValorCompra', 'dinero'],
        ],
        'busqueda' => ['c.T603Codigo', 'c.T603Nombre'],
        'orden' => 'c.T603Nombre',
        'titulo' => 'Concepto {T603Codigo}',
        'hijos' => [[
            'titulo' => 'Existencias por centro',
            'tablas' => 'T637TOTALES s',
            'donde' => ['s.T637CodEmpresa' => 'T603CodEmpresa', 's.T637CodConcepto' => 'T603Codigo'],
            'cols' => [
                ['Centro', 's.T637CodCentro'],
                ['Entradas', 's.T637CantEntrada'],
                ['Salidas', 's.T637CantSalida'],
                ['Saldo', $stock],
            ],
            'orden' => 's.T637CodCentro',
        ], [
            'titulo' => 'Receta (insumos)',
            'tablas' => 'T655CONCEPTORECETA r',
            'donde' => ['r.T655CodEmpresa' => 'T603CodEmpresa', 'r.T655CodConcepto' => 'T603Codigo'],
            'cols' => [
                ['Insumo', 'r.T655ConceptoReceta'],
                ['Cantidad', 'r.T655Cantidad'],
                ['Observación', 'r.T655Observacion'],
            ],
            'orden' => 'r.T655ConceptoReceta',
        ]],
    ],

    'remisiones' => [
        'alias' => 'r',
        'tablas' => 'SORI_REMISION r LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = r.Empresa AND t.T12Nit = r.Tercero',
        'pk' => ['Empresa', 'Numero'],
        'cols' => [
            ['Número', 'r.Numero'],
            ['Fecha', 'r.Fecha'],
            ['Tercero', contact_name('t')],
            ['Estado', "CASE WHEN r.Anulada = 'S' THEN 'Anulada'
                WHEN (SELECT COALESCE(SUM(" . num_sql('d.Cantidad') . ' - ' . num_sql('d.Facturado') . ' - ' . num_sql('d.Devuelto') . "), 0) FROM SORI_REMISIONDET d WHERE d.Empresa = r.Empresa AND d.Numero = r.Numero) <= 0 THEN 'Cerrada'
                WHEN (SELECT COALESCE(SUM(" . num_sql('d.Facturado') . "), 0) FROM SORI_REMISIONDET d WHERE d.Empresa = r.Empresa AND d.Numero = r.Numero) > 0 THEN 'Facturada en parte'
                WHEN (SELECT COALESCE(SUM(" . num_sql('d.Devuelto') . "), 0) FROM SORI_REMISIONDET d WHERE d.Empresa = r.Empresa AND d.Numero = r.Numero) > 0 THEN 'Devuelta en parte'
                ELSE 'Pendiente' END"],
            ['Total', '(SELECT COALESCE(SUM(' . num_sql('d.Cantidad') . ' * ' . num_sql('d.Valor') . ' + ' . num_sql('d.ValorIVA') . ' - ' . num_sql('d.Descuento') . '), 0) FROM SORI_REMISIONDET d WHERE d.Empresa = r.Empresa AND d.Numero = r.Numero)', 'dinero'],
        ],
        'busqueda' => ['r.Numero', 'r.Tercero', contact_name('t')],
        'orden' => date_sql('r.Fecha') . ' DESC, CAST(r.Numero AS UNSIGNED) DESC',
        'titulo' => 'Remisión {Numero}',
        'nuevo' => ['/modulo/remisiones/nuevo', 'Nueva remisión'],
        'informe' => ['/informes?informe=remisiones_pendientes', 'Remisiones pendientes'],
        'anular_cfg' => [
            'ruta' => '/modulo/remisiones/anular', 'campo' => 'Anulada', 'texto' => 'Anular remisión',
            'confirmar' => '¿Anular esta remisión? Las existencias vuelven a la bodega.',
            'anulado' => 'Esta remisión está anulada.',
        ],
        'remision_acciones' => true,
        'hijos' => [[
            'titulo' => 'Ítems de la remisión',
            'tablas' => 'SORI_REMISIONDET d',
            'donde' => ['d.Empresa' => 'Empresa', 'd.Numero' => 'Numero'],
            'cols' => [
                ['Ítem', 'd.Consecutivo'],
                ['Código', 'd.Concepto'],
                ['Concepto', '(SELECT TRIM(c.T603Nombre) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.Empresa AND c.T603Codigo = d.Concepto ORDER BY c.T603CodTemporada LIMIT 1)'],
                ['Bodega', 'd.Bodega'],
                ['Cantidad', 'd.Cantidad'],
                ['Facturado', 'd.Facturado'],
                ['Devuelto', 'd.Devuelto'],
                ['Valor', 'd.Valor', 'dinero'],
                ['IVA', 'd.ValorIVA', 'dinero'],
                ['Descuento', 'd.Descuento', 'dinero'],
            ],
            'orden' => 'CAST(d.Consecutivo AS UNSIGNED)',
        ]],
    ],
    'cotizaciones' => [
        'alias' => 'q',
        'tablas' => 'T638COTIZACION q '
            . 'LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = q.T638CodEmpresa AND t.T12Nit = q.T638CodTercero',
        'pk' => ['T638CodEmpresa', 'T638Prefijo', 'T638NumFactura', 'T638Digita'],
        'cols' => [
            ['Prefijo', 'q.T638Prefijo'],
            ['Número', 'q.T638NumFactura'],
            ['Fecha', 'q.T638Fecha'],
            ['Tercero', contact_name('t')],
            ['Total', 'q.T638Total', 'dinero'],
            ['IVA', 'q.T638TotalIVA', 'dinero'],
        ],
        'busqueda' => ['q.T638NumFactura', 'q.T638CodTercero', contact_name('t')],
        'orden' => date_sql('q.T638Fecha') . ' DESC, CAST(q.T638NumFactura AS UNSIGNED) DESC',
        'titulo' => 'Cotización {T638Prefijo}-{T638NumFactura}',
        'nuevo' => ['/modulo/cotizaciones/nuevo', 'Nueva cotización'],
        'anular_cfg' => [
            'ruta' => '/modulo/cotizaciones/anular', 'campo' => 'T638Cancelado', 'texto' => 'Anular cotización',
            'confirmar' => '¿Anular esta cotización?',
            'anulado' => 'Esta cotización está anulada.',
        ],
        'hijos' => [[
            'titulo' => 'Ítems de la cotización',
            'tablas' => 'T639CONTIZADETALLE d ' . $item_line('d', 'T639'),
            'donde' => [
                'd.T639CodEmpresa' => 'T638CodEmpresa', 'd.T639Prefijo' => 'T638Prefijo',
                'd.T639NumFactura' => 'T638NumFactura', 'd.T639Digita' => 'T638Digita',
            ],
            'cols' => [
                ['Ítem', 'd.T639Consecutivo'],
                ['Código', 'd.T639CodConcepto'],
                ['Concepto', 'c.T603Nombre'],
                ['Cantidad', 'd.T639Cantidad'],
                ['Valor', 'd.T639Valor', 'dinero'],
                ['IVA', 'd.T639ValorIVA', 'dinero'],
                ['Descuento', 'd.T639Descuento', 'dinero'],
            ],
            'orden' => 'CAST(d.T639Consecutivo AS UNSIGNED)',
        ]],
    ],

    'cobros' => [
        'alias' => 'a',
        'tablas' => 'T626ABONO a '
            . 'LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = a.T626CodEmpresa AND t.T12Nit = a.T626CodTercero',
        'pk' => ['T626CodEmpresa', 'T626NumAbono', 'T626Prefijo', 'T626NumFactura', 'T626PrefijoAbono'],
        'cols' => [
            ['Abono', "CONCAT_WS('-', NULLIF(TRIM(a.T626PrefijoAbono), ''), a.T626NumAbono)"],
            ['Fecha', 'a.T626Fecha'],
            ['Factura', "CONCAT_WS('-', NULLIF(TRIM(a.T626Prefijo), ''), a.T626NumFactura)"],
            ['Tercero', contact_name('t')],
            ['Forma de pago', 'a.T626FormaPago'],
            ['Valor', 'a.T626Valor', 'dinero'],
            ['Observación', 'a.T626Observacion'],
        ],
        'busqueda' => ['a.T626NumAbono', 'a.T626NumFactura', 'a.T626CodTercero', contact_name('t')],
        'orden' => date_sql('a.T626Fecha') . ' DESC, CAST(a.T626NumAbono AS UNSIGNED) DESC',
        'titulo' => 'Abono {T626PrefijoAbono}-{T626NumAbono}',
        'anular_cfg' => [
            'ruta' => '/modulo/cobros/anular', 'campo' => 'T626Valor', 'valor' => '0', 'texto' => 'Anular abono',
            'confirmar' => '¿Anular este abono? La factura vuelve a deberlo y se borra su asiento contable.',
            'anulado' => 'Este abono está anulado.',
        ],
        'nuevo' => ['/modulo/cobros/nuevo', 'Nuevo abono'],
    ],

    'pagos' => [
        'nuevo' => ['/modulo/pagos/nuevo', 'Nuevo pago a proveedor'],
        'alias' => 'a',
        'tablas' => 'T628ABONOCOMPRA a '
            . 'LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = a.T628CodEmpresa AND t.T12Nit = a.T628CodTercero '
            . 'LEFT JOIN T617TIPOTRANSACCION x ON x.T617Codigo = a.T628TipoTransaccion',
        'pk' => ['T628CodEmpresa', 'T628NumAbono', 'T628NumEntrada', 'T628TipoTransaccion', 'T628PrefijoAbono'],
        'cols' => [
            ['Abono', "CONCAT_WS('-', NULLIF(TRIM(a.T628PrefijoAbono), ''), a.T628NumAbono)"],
            ['Fecha', 'a.T628Fecha'],
            ['Entrada', 'a.T628NumEntrada'],
            ['Tipo de transacción', "COALESCE(NULLIF(x.T617Nombre, ''), a.T628TipoTransaccion)"],
            ['Proveedor', contact_name('t')],
            ['Forma de pago', 'a.T628FormaPago'],
            ['Valor', 'a.T628Valor', 'dinero'],
        ],
        'busqueda' => ['a.T628NumAbono', 'a.T628NumEntrada', 'a.T628CodTercero', contact_name('t')],
        'orden' => date_sql('a.T628Fecha') . ' DESC, CAST(a.T628NumAbono AS UNSIGNED) DESC',
        'titulo' => 'Abono de compra {T628PrefijoAbono}-{T628NumAbono}',
        'anular_cfg' => [
            'ruta' => '/modulo/pagos/anular', 'campo' => 'T628Valor', 'valor' => '0', 'texto' => 'Anular pago',
            'confirmar' => '¿Anular este pago? La compra vuelve a deberlo y se borra su asiento contable.',
            'anulado' => 'Este pago está anulado.',
        ],
    ],

    'inventario' => [
        'alias' => 's',
        'tablas' => 'T637TOTALES s '
            . 'LEFT JOIN T603CONCEPTO c ON c.T603CodEmpresa = s.T637CodEmpresa AND c.T603Codigo = s.T637CodConcepto '
            . 'LEFT JOIN T24CENTROCOSTO z ON z.T24CodEmpresa = s.T637CodEmpresa AND z.T24CodCentro = s.T637CodCentro',
        'pk' => ['T637CodEmpresa', 'T637CodConcepto', 'T637CodCentro'],
        'extra' => [['/modulo/inventario/entrada', 'Nueva entrada de inventario'], ['/modulo/inventario/salida', 'Nueva salida de inventario'], ['/modulo/inventario/conteo', 'Conteo físico']],
        'nota' => 'Entradas y salidas acumuladas por artículo y bodega, como las guarda el programa anterior. '
            . 'El saldo es entradas menos salidas.',
        'filtro' => [
            'opciones_lista' => [
                'm' => ['Con movimiento', '((s.T637CantEntrada + 0) <> 0 OR (s.T637CantSalida + 0) <> 0)'],
                's' => ['Con saldo', "$stock <> 0"],
            ],
        ],
        'cols' => [
            ['Código', 's.T637CodConcepto'],
            ['Artículo', 'c.T603Nombre'],
            ['Bodega', 'z.T24Nombre'],
            ['Entradas', 's.T637CantEntrada'],
            ['Salidas', 's.T637CantSalida'],
            ['Saldo', $stock],
            ['Valor entradas', 's.T637TotalEntrada', 'dinero'],
            ['Valor salidas', 's.T637TotalSalida', 'dinero'],
        ],
        'busqueda' => ['s.T637CodConcepto', 'c.T603Nombre', 'z.T24Nombre'],
        'orden' => 'c.T603Nombre, s.T637CodCentro',
        'titulo' => 'Inventario {T637CodConcepto} bodega {T637CodCentro}',
    ],

    'compras' => [
        'nuevo' => ['/modulo/compras/nuevo', 'Nueva compra'],
        'anular_cfg' => [
            'ruta' => '/modulo/compras/anular', 'campo' => 'T611Anular', 'texto' => 'Anular compra',
            'confirmar' => '¿Anular esta compra? Salen las existencias que ingresó y se borra su asiento contable.',
            'anulado' => 'Esta compra está anulada.',
        ],
        'devolucion_cfg' => ['ruta' => '/modulo/compras/devolucion', 'texto' => 'Devolución a proveedor'],
        'pago' => ['ruta' => '/modulo/pagos/nuevo', 'texto' => 'Registrar pago'],
        'alias' => 'd',
        'tablas' => 'T611DOCUMENTO d '
            . 'LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = d.T611CodEmpresa AND t.T12Nit = d.T611CodProveedor '
            . 'LEFT JOIN T617TIPOTRANSACCION x ON x.T617Codigo = d.T611TipoTransaccion '
            . 'LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = d.T611FormaPago',
        'pk' => ['T611CodEmpresa', 'T611Agno', 'T611TipoTransaccion', 'T611NumeroDoc'],
        'cols' => [
            ['Año', 'd.T611Agno'],
            ['Tipo', 'x.T617Nombre'],
            ['Número', 'd.T611NumeroDoc'],
            ['Fecha', 'd.T611Fecha'],
            ['Tercero', contact_name('t')],
            ['Forma de pago', 'p.T616Nombre'],
            ['Base', 'd.T611ValorBase', 'dinero'],
            ['IVA', 'd.T611ValorIVA', 'dinero'],
            ['Total', 'd.T611ValorTtFactura', 'dinero'],
            ['Anulado', 'd.T611Anular'],
        ],
        'busqueda' => ['d.T611NumeroDoc', 'd.T611NumFactura', 'd.T611CodProveedor', contact_name('t'), 'x.T617Nombre'],
        'orden' => date_sql('d.T611Fecha') . ' DESC, CAST(d.T611NumeroDoc AS UNSIGNED) DESC',
        'titulo' => 'Documento de almacén {T611NumeroDoc}',
        'hijos' => [[
            'titulo' => 'Movimientos del documento',
            'tablas' => 'T612MOVIMIENTO m LEFT JOIN T603CONCEPTO c ON c.T603CodEmpresa = m.T612CodEmpresa AND c.T603Codigo = m.T612CodArticulo',
            'donde' => [
                'm.T612CodEmpresa' => 'T611CodEmpresa', 'm.T612Agno' => 'T611Agno',
                'm.T612TipoTransaccion' => 'T611TipoTransaccion', 'm.T612NumeroDoc' => 'T611NumeroDoc',
            ],
            'cols' => [
                ['Ítem', 'm.T612Consecutivo'],
                ['Código', 'm.T612CodArticulo'],
                ['Artículo', 'c.T603Nombre'],
                ['Cantidad', 'm.T612Cantidad'],
                ['Valor', 'm.T612ValorArticulo', 'dinero'],
                ['Descuento', 'm.T612ValorDescuento', 'dinero'],
                ['IVA', 'm.T612ValorIVA', 'dinero'],
            ],
            'orden' => 'CAST(m.T612Consecutivo AS UNSIGNED)',
        ]],
    ],

    'traslados' => [
        'alias' => 'r',
        'tablas' => 'T633TRASLADO r',
        'nuevo' => ['/modulo/traslados/nuevo', 'Nuevo traslado'],
        'pk' => ['T633CodEmpresa', 'T633Agno', 'T633Numero'],
        'cols' => [
            ['Año', 'r.T633Agno'],
            ['Número', 'r.T633Numero'],
            ['Fecha', 'r.T633Fecha'],
            ['Valor total', 'r.T633ValorTotal', 'dinero'],
            ['Concepto', 'r.T633Concepto'],
            ['Anulado', 'r.T633Anular'],
        ],
        'busqueda' => ['r.T633Numero', 'r.T633Concepto'],
        'orden' => date_sql('r.T633Fecha') . ' DESC, CAST(r.T633Numero AS UNSIGNED) DESC',
        'titulo' => 'Traslado {T633Numero}',
        'hijos' => [[
            'titulo' => 'Artículos trasladados',
            'tablas' => 'T634TRASLADOMOV m '
                . 'LEFT JOIN T603CONCEPTO ce ON ce.T603CodEmpresa = m.T634CodEmpresa AND ce.T603Codigo = m.T634CodArticuloE '
                . 'LEFT JOIN T603CONCEPTO cs ON cs.T603CodEmpresa = m.T634CodEmpresa AND cs.T603Codigo = m.T634CodArticuloS',
            'donde' => ['m.T634CodEmpresa' => 'T633CodEmpresa', 'm.T634Agno' => 'T633Agno', 'm.T634NumeroDoc' => 'T633Numero'],
            'cols' => [
                ['Ítem', 'm.T634Consecutivo'],
                ['Entra', 'ce.T603Nombre'],
                ['Cantidad entra', 'm.T634CantidadE'],
                ['Sale', 'cs.T603Nombre'],
                ['Cantidad sale', 'm.T634CantidadS'],
                ['Valor', 'm.T634ValorArticuloE', 'dinero'],
            ],
            'orden' => 'CAST(m.T634Consecutivo AS UNSIGNED)',
        ]],
    ],

    'contabilidad' => accounting_screen('') + [
        'nuevo' => ['/modulo/contabilidad/nuevo', 'Nuevo comprobante manual'],
        'periodos' => ['/modulo/contabilidad/periodos', 'Períodos contables'],
        'extra' => [['/modulo/contabilidad/cierre', 'Cierre del ejercicio']],
    ],
    'niif' => accounting_screen('NIIF'),

    'exogena' => [
        'alias' => 'x',
        'tablas' => 'T53FORMATOEXOGENA x',
        'pk' => ['T53Agno', 'T53Codigo'],
        'cols' => [
            ['Año', 'x.T53Agno'],
            ['Código', 'x.T53Codigo'],
            ['Nombre', $format_name],
            ['Columnas', "IF(TRIM(x.T53Detalle) = '', 0, LENGTH(x.T53Detalle) - LENGTH(REPLACE(x.T53Detalle, ';', '')) + 1)"],
        ],
        'nota' => 'Formatos de información exógena de la DIAN, con las columnas del archivo que cada uno genera.',
        // The field stores the codes of the file columns, separated by semicolons
        'lista_precios' => [
            'titulo' => 'Columnas del archivo',
            'campo' => 'T53Detalle',
            'separator' => ';',
            'nota' => 'Descripciones según el formato de la DIAN. Los códigos sin descripción no se han identificado.',
            'nombres' => [
                'cpt' => 'Concepto',
                'tdoc' => 'Tipo de documento',
                'nid' => 'Número de identificación',
                'dv' => 'Dígito de verificación',
                'apl1' => 'Primer apellido',
                'apl2' => 'Segundo apellido',
                'nom1' => 'Primer nombre',
                'nom2' => 'Otros nombres',
                'raz' => 'Razón social',
                'dir' => 'Dirección',
                'dpto' => 'Departamento',
                'mun' => 'Municipio',
                'pais' => 'País',
                'pago' => 'Pago o abono en cuenta',
                'pnded' => 'Pago no deducible',
                'ided' => 'IVA deducible',
                'inded' => 'IVA no deducible',
                'retp' => 'Retención practicada',
                'reta' => 'Retención asumida',
                'comun' => 'Retención de IVA, régimen común',
                'simp' => 'Retención de IVA, régimen simplificado',
                'ndom' => 'Retención a no domiciliados',
            ],
        ],
        'busqueda' => ['x.T53Codigo', $format_name],
        'orden' => 'x.T53Agno DESC, x.T53Codigo',
        'titulo' => 'Formato {T53Codigo} {T53Agno}',
    ],

    'nomina' => [
        'enlaces' => [['/nomina/periodos', 'Períodos'], ['/nomina/conceptos', 'Conceptos'], ['/nomina/funcionarios', 'Funcionarios'], ['/nomina/novedades', 'Novedades'], ['/nomina/vales', 'Vales de anticipo'], ['/nomina/liquidar', 'Liquidación periódica'], ['/nomina/contable', 'Parametrización contable']],
        'alias' => 'l',
        'tablas' => 'T140LIQUIDACION l '
            . 'LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = l.T140CodEmpresa AND t.T12Nit = l.T140Nit '
            . 'LEFT JOIN T138PERIODO p ON p.T138CodEmpresa = l.T140CodEmpresa AND p.T138Codigo = l.T140CodPeriodo '
            . 'LEFT JOIN T137CONCEPTONOMINA c ON c.T137CodEmpresa = l.T140CodEmpresa AND c.T137Codigo = l.T140CodConcepto',
        'pk' => ['T140CodEmpresa', 'T140Nit', 'T140CodPeriodo', 'T140CodConcepto'],
        'cols' => [
            ['Empleado', contact_name('t')],
            ['NIT', 'l.T140Nit'],
            ['Período', 'p.T138Nombre'],
            ['Concepto', 'c.T137Nombre'],
            ['Devengado', 'l.T140ValorDevengado', 'dinero'],
            ['Deducido', 'l.T140ValorDeducido', 'dinero'],
        ],
        'busqueda' => ['l.T140Nit', contact_name('t'), 'p.T138Nombre', 'c.T137Nombre'],
        'orden' => 'CAST(l.T140CodPeriodo AS UNSIGNED) DESC, ' . contact_name('t'),
        'titulo' => 'Liquidación {T140Nit} período {T140CodPeriodo}',
    ],

    'certificados' => [
        'alias' => 'x',
        'tablas' => 'T664CERTIFICADOS x '
            . 'LEFT JOIN T12TERCERO t ON t.T12Nit = x.T664Infractor '
            . 'LEFT JOIN T20CIUDAD c ON c.T20CodDpto = x.T664CodDpto AND c.T20Codigo = x.T664CodCiudad',
        'pk' => ['T664NumeroCertificado'],
        'nota' => 'Certificados de curso para infractores: comparendo, sanción y curso. '
            . 'Las columnas sin datos en esta base (comparendo, valores) están en el detalle.',
        'cols' => [
            ['Número', 'x.T664NumeroCertificado'],
            ['Infractor', "COALESCE(NULLIF(" . contact_name('t') . ", ''), NULLIF(TRIM(x.T664Infractor), ''))"],
            ['Documento', 'x.T664Infractor'],
            ['Recibo de pago', 'x.T664ReciboPago'],
            ['Fecha del comparendo', 'x.T664FechaComparendo'],
            ['Curso programado', "CONCAT_WS(' ', x.T664FechaProgCurso, x.T664HoraProgCurso)"],
            ['Curso realizado', "CONCAT_WS(' ', x.T664FechaRealizacurso, x.T664HoraRealizaCurso)"],
            ['Sanción', 'x.T664TipoSancion'],
            ['Ciudad', 'c.T20Nombre'],
        ],
        'busqueda' => ['x.T664NumeroCertificado', 'x.T664Infractor', 'x.T664ReciboPago', contact_name('t')],
        'orden' => 'CAST(x.T664NumeroCertificado AS UNSIGNED) DESC',
        'titulo' => 'Certificado {T664NumeroCertificado}',
    ],

    'depreciacion' => [
        'alias' => 'x',
        'tablas' => 'T121DEPRECIACION x '
            . 'LEFT JOIN T100CUENTA c ON c.T100CodEmpresa = x.T121CodEmpresa AND c.T100Agno = x.T121Agno AND c.T100CodCta = x.T121CodCta',
        'pk' => null,
        'cols' => [
            ['Año', 'x.T121Agno'],
            ['Cuenta', 'x.T121CodCta'],
            ['Nombre de la cuenta', 'c.T100Nombre'],
            ['Cuenta cruce', 'x.T121CodCtaCruce'],
            ['Cuenta de aplicación', 'x.T121CodCtaAplication'],
            ['Fecha', 'x.T121Fecha'],
            ['Vida útil', 'x.T121VidaUtil'],
            ['Centro de costo', 'x.T121CodCentro'],
        ],
        'busqueda' => ['x.T121CodCta', 'c.T100Nombre'],
        'orden' => 'x.T121Agno DESC, x.T121CodCta',
        'titulo' => 'Depreciación {T121CodCta}',
    ],

    'calendario' => [
        'alias' => 'x',
        'tablas' => 'T49CALENDARIOTRIBUTARIO x '
            . 'LEFT JOIN T50TIPOCALENDARIO k ON k.T50Codigo = x.T49TipoCalendario '
            . 'LEFT JOIN T51PERIODOTRIBUTARIO p ON p.T51TipoCalendario = x.T49TipoCalendario AND p.T51Codigo = x.T49Periodo '
            . 'LEFT JOIN T52TIPODIGITOS g ON g.T52Codigo = x.T49TipoDigitos',
        'pk' => ['T49Agno', 'T49TipoCalendario', 'T49TipoDigitos', 'T49Digito', 'T49Periodo'],
        'nota' => 'Fechas de vencimiento por año, tipo de calendario, dígito del NIT y período. '
            . 'Los tipos y períodos son un catálogo que trae el programa.',
        'cols' => [
            ['Año', 'x.T49Agno'],
            ['Tipo de calendario', 'k.T50Nombre'],
            ['Dígitos', 'g.T52Nombre'],
            ['Dígito', 'x.T49Digito'],
            ['Período', 'p.T51Nombre'],
            ['Fecha de vencimiento', 'x.T49Fecha'],
        ],
        'busqueda' => ['k.T50Nombre', 'p.T51Nombre', 'x.T49Agno'],
        'orden' => 'x.T49Agno DESC, CAST(x.T49TipoCalendario AS UNSIGNED), CAST(x.T49Periodo AS UNSIGNED), CAST(x.T49Digito AS UNSIGNED)',
        'titulo' => 'Vencimiento {T49Agno} dígito {T49Digito}',
    ],
] + (require __DIR__ . '/module_queries.php');
