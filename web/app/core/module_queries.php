<?php
// Read-only screens for the other modules of the previous program.
// FILE: app/core/module_queries.php

$legacy_queries = [
    'pedidos' => ['T635ORDENPEDIDO', ['T635CodEmpresa', 'T635Agno', 'T635NumeroDoc'], 'Pedido', [
        ['Número', 'T635NumeroDoc'], ['Fecha', 'T635Fecha'], ['Proveedor', 'T635CodProveedor'], ['Total', 'T635ValorTtFactura', 'dinero'],
    ]],
    'creditos' => ['T678CREDITO', ['T678CodEmpresa', 'T678TipoLinea', 'T678Codigo'], 'Crédito', [
        ['Código', 'T678Codigo'], ['Tercero', 'T678CodTercero'], ['Fecha', 'T678Fecha'], ['Capital inicial', 'T678CapitalIni', 'dinero'],
    ]],
    'recaudos' => ['T132RECAUDO', ['T132CodEmpresa', 'T132Agno', 'T132Prefijo', 'T132Numero'], 'Recaudo', [
        ['Número', 'T132Numero'], ['Fecha', 'T132Fecha'], ['Tercero', 'T132Nit'], ['Valor', 'T132Valor', 'dinero'],
    ]],
    'conciliacion' => ['T115CONCILIACIONBANCARIA', [], 'Conciliación bancaria', [
        ['Cuenta', 'T115CodCuenta'], ['Número', 'T115Numero'], ['Fecha', 'T115Fecha'], ['Detalle', 'T115Detalle'],
        ['Débito', 'T115Debito', 'dinero'], ['Crédito', 'T115Credito', 'dinero'], ['Saldo', 'T115Saldo', 'dinero'],
    ]],
    'solicitudes' => ['T693SOLICITACOSTO', ['T693CodEmpresa', 'T693Agno', 'T693NumeroDoc'], 'Solicitud', [
        ['Número', 'T693NumeroDoc'], ['Fecha', 'T693Fecha'], ['Proveedor', 'T693CodProveedor'],
        ['Concepto', 'T693Concepto'], ['Total', 'T693ValorTtFactura', 'dinero'],
    ]],
    'bonos' => ['T709BONO', ['T709CodEmpresa', 'T709Numero'], 'Bono', [
        ['Número', 'T709Numero'], ['Fecha', 'T709Fecha'], ['Cliente', 'T709CodCliente'], ['Valor', 'T709Valor', 'dinero'],
    ]],
    'presupuesto' => ['T36TIPOPLANPPTO', [], 'Presupuesto', [
        ['Código', 'T36Codigo'], ['Nombre', 'T36Nombre'],
    ]],
    'tablas' => ['T817MESA', ['T817CodAmbiente', 'T817CodZona', 'T817Codigo'], 'Mesa', [
        ['Código', 'T817Codigo'], ['Nombre', 'T817Nombre'], ['Zona', 'T817CodZona'],
    ]],
    'ordenes_trabajo' => ['T646ORDENTRABAJO', ['T646CodEmpresa', 'T646OrdenTrabajo'], 'Orden de trabajo', [
        ['Número', 'T646OrdenTrabajo'], ['Fecha', 'T646Fecha'], ['Tercero', 'T646CodTercero'],
        ['Proyecto', 'T646Proyecto'], ['Total', 'T646Total', 'dinero'], ['Saldo', 'T646Saldo', 'dinero'],
    ]],
    'mantenimiento' => ['T683ORDENMANTENIM', ['T683CodEmpresa', 'T683Numero'], 'Orden de mantenimiento', [
        ['Número', 'T683Numero'], ['Fecha', 'T683Fecha'], ['Área', 'T683CodArea'], ['Centro', 'T683CodCentro'], ['Estado', 'T683Estado'],
    ]],
    'horarios' => ['T640CONTROLHORARIO', ['T640CodEmpresa', 'T640Nit', 'T640Fecha', 'T640Hora'], 'Horario', [
        ['Tercero', 'T640Nit'], ['Fecha', 'T640Fecha'], ['Hora', 'T640Hora'], ['Evento', 'T640Evento'],
    ]],
];

$legacy_screens = [];
foreach ($legacy_queries as $id => [$table, $keys, $title, $columns]) {
    $cols = array_map(static fn($c): array => [$c[0], 'd.' . $c[1], $c[2] ?? 'texto'], $columns);
    // The first column sorts as a number when it holds one: 2 before 10
    $order_columns = array_column($cols, 1);
    $order_columns[0] = "LPAD(TRIM({$order_columns[0]}), 20, '0')";
    $legacy_screens[$id] = [
        'alias' => 'd', 'tablas' => $table . ' d', 'titulo' => "$title {" . $columns[0][1] . '}',
        'cols' => $cols, 'busqueda' => array_column($cols, 1),
        'orden' => implode(', ', array_unique([...$order_columns, ...array_map(static fn($clave) => "d.$clave", $keys)])),
    ];
    if ($keys) {
        $legacy_screens[$id]['pk'] = $keys;
    }
}
$legacy_screens['pedidos']['nuevo'] = ['/modulo/pedidos/nuevo', 'Nuevo pedido'];
$legacy_screens['pedidos']['hijos'] = [[
    'titulo' => 'Ítems del pedido',
    'tablas' => 'T636ORDENPEDIDOMOV m',
    'donde' => ['m.T636CodEmpresa' => 'T635CodEmpresa', 'm.T636Agno' => 'T635Agno', 'm.T636NumeroDoc' => 'T635NumeroDoc'],
    'cols' => [['Código', 'm.T636CodArticulo'], ['Cantidad', 'm.T636Cantidad', 'dinero'],
        ['Costo unitario (sin IVA)', 'm.T636ValorArticulo', 'dinero'], ['IVA', 'm.T636ValorIVA', 'dinero']],
    'orden' => 'CAST(m.T636Consecutivo AS UNSIGNED)',
]];
$legacy_screens['solicitudes']['nuevo'] = ['/modulo/solicitudes/nuevo', 'Nueva solicitud de precio'];
$legacy_screens['solicitudes']['hijos'] = [[
    'titulo' => 'Ítems de la solicitud',
    'tablas' => 'T694SOLICITACOSTOMOV m',
    'donde' => ['m.T694CodEmpresa' => 'T693CodEmpresa', 'm.T694Agno' => 'T693Agno', 'm.T694NumeroDoc' => 'T693NumeroDoc'],
    'cols' => [['Código', 'm.T694CodArticulo'], ['Cantidad', 'm.T694Cantidad', 'dinero'],
        ['Valor unitario', 'm.T694ValorArticulo', 'dinero'], ['Descuento', 'm.T694ValorDescuento', 'dinero'],
        ['IVA', 'm.T694ValorIVA', 'dinero']],
    'orden' => 'CAST(m.T694Consecutivo AS UNSIGNED)',
]];
$alternative_supplier = 'ELT(o.posicion, s.T693CodProveedor1, s.T693CodProveedor2, s.T693CodProveedor3, s.T693CodProveedor4)';
$legacy_screens['solicitudes']['hijos'][] = [
    'titulo' => 'Precios alternativos por proveedor',
    'tablas' => 'T694SOLICITACOSTOMOV m JOIN T693SOLICITACOSTO s
        ON s.T693CodEmpresa = m.T694CodEmpresa AND s.T693Agno = m.T694Agno AND s.T693NumeroDoc = m.T694NumeroDoc
        JOIN (SELECT 1 AS posicion UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4) o
        ON TRIM(' . $alternative_supplier . ") <> ''",
    'donde' => ['m.T694CodEmpresa' => 'T693CodEmpresa', 'm.T694Agno' => 'T693Agno', 'm.T694NumeroDoc' => 'T693NumeroDoc'],
    'cols' => [['Proveedor', $alternative_supplier], ['Código de artículo', 'm.T694CodArticulo'],
        ['Valor unitario', 'ELT(o.posicion, m.T694ValorArticulo1, m.T694ValorArticulo2, m.T694ValorArticulo3, m.T694ValorArticulo4)', 'dinero']],
    'orden' => 'o.posicion, CAST(m.T694Consecutivo AS UNSIGNED), m.T694CodArticulo',
];
$legacy_screens['ordenes_trabajo']['nuevo'] = ['/modulo/ordenes_trabajo/nuevo', 'Nueva orden de trabajo'];
$legacy_screens['ordenes_trabajo']['facturar_orden'] = true;
if (extra_enabled('taller')) {
    $legacy_screens['ordenes_trabajo']['enlaces'] = [['/modulo/ordenes_trabajo/tecnicos', 'Técnicos']];
}
$legacy_screens['ordenes_trabajo']['editar_cfg'] = ['ruta' => '/modulo/ordenes_trabajo/editar', 'texto' => 'Editar orden'];
$legacy_screens['ordenes_trabajo']['anular_cfg'] = ['campo' => 'T646Anular', 'ruta' => '/modulo/ordenes_trabajo/anular',
    'anulado' => 'Esta orden está anulada.', 'confirmar' => '¿Anular esta orden de trabajo?', 'texto' => 'Anular orden'];
$legacy_screens['ordenes_trabajo']['hijos'] = [[
    'titulo' => 'Conceptos de la orden',
    'tablas' => 'T647ORDENDETALLE m',
    'donde' => ['m.T647CodEmpresa' => 'T646CodEmpresa', 'm.T647OrdenTrabajo' => 'T646OrdenTrabajo'],
    'cols' => [['Concepto', 'm.T647CodConcepto'], ['Cantidad', 'm.T647Cantidad', 'dinero'], ['Valor', 'm.T647Valor', 'dinero'], ['Descuento', 'm.T647Descuento', 'dinero'], ['Observación', 'm.T647Observacion']],
    'orden' => 'CAST(m.T647Consecutivo AS UNSIGNED)',
], [
    'titulo' => 'Técnico',
    'tablas' => 'SORI_ORDEN_TECNICO m LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = m.Empresa AND t.T12Nit = m.Nit',
    'donde' => ['m.Empresa' => 'T646CodEmpresa', 'm.Orden' => 'T646OrdenTrabajo'],
    'cols' => [['Documento', 'm.Nit'], ['Nombre', contact_name('t')], ['Porcentaje', 'm.Porcentaje']],
    'orden' => 'm.Nit',
]];
$legacy_screens['tablas']['nuevo'] = ['/modulo/tablas/nuevo', 'Nueva mesa'];
$legacy_screens['tablas']['editar_cfg'] = ['ruta' => '/modulo/tablas/editar', 'texto' => 'Editar mesa'];
$legacy_screens['tablas']['eliminar_cfg'] = ['ruta' => '/modulo/tablas/eliminar', 'texto' => 'Borrar mesa', 'confirmar' => '¿Borrar esta mesa?'];
$legacy_screens['horarios']['nuevo'] = ['/modulo/horarios/nuevo', 'Registrar entrada o salida'];
$legacy_screens['horarios']['eliminar_cfg'] = ['ruta' => '/modulo/horarios/eliminar', 'texto' => 'Borrar registro', 'confirmar' => '¿Borrar este registro de horario?'];
$legacy_screens['mantenimiento']['nuevo'] = ['/modulo/mantenimiento/nuevo', 'Nueva orden de mantenimiento'];
$legacy_screens['mantenimiento']['editar_cfg'] = ['ruta' => '/modulo/mantenimiento/editar', 'texto' => 'Editar orden'];
$legacy_screens['mantenimiento']['eliminar_cfg'] = ['ruta' => '/modulo/mantenimiento/eliminar', 'texto' => 'Borrar orden', 'confirmar' => '¿Borrar esta orden de mantenimiento?'];
$legacy_screens['recaudos']['anular_cfg'] = [
    'ruta' => '/modulo/recaudos/anular', 'campo' => 'T132Valor', 'valor' => '0', 'texto' => 'Anular recaudo',
    'confirmar' => '¿Anular este recaudo? Se borra su asiento contable.',
    'anulado' => 'Este recaudo está anulado.',
];
$legacy_screens['recaudos']['nuevo'] = ['/modulo/recaudos/nuevo', 'Recaudo directo'];
$legacy_screens['recaudos']['informe'] = ['/informes?informe=recaudos_tesoreria', 'Informe de recaudos'];
$legacy_screens['recaudos']['hijos'] = [[
    'titulo' => 'Conceptos del recaudo',
    'tablas' => 'T133RECAUDOCONCEPTO m',
    'donde' => ['m.T133CodEmpresa' => 'T132CodEmpresa', 'm.T133Agno' => 'T132Agno',
        'm.T133Prefijo' => 'T132Prefijo', 'm.T133Numero' => 'T132Numero'],
    'cols' => [['Concepto', 'm.T133CodCpto'], ['Valor', 'm.T133Valor', 'dinero']],
    'orden' => 'm.T133CodCpto',
], [
    'titulo' => 'Causaciones vinculadas',
    'tablas' => 'T141RECAUDOCAUSACION a',
    'donde' => ['a.T141CodEmpresa' => 'T132CodEmpresa', 'a.T141Agno' => 'T132Agno',
        'a.T141Prefijo' => 'T132Prefijo', 'a.T141Numero' => 'T132Numero'],
    'cols' => [['Ejercicio de la causación', 'a.T141AgnoCausacion'], ['Número', 'a.T141NumCausacion'],
        ['Descuento registrado', 'a.T141ValorDescuento', 'dinero']],
    'orden' => 'a.T141AgnoCausacion, CAST(a.T141NumCausacion AS UNSIGNED)',
]];
$legacy_screens['conciliacion']['nuevo'] = ['/modulo/conciliacion/conciliar', 'Conciliar una cuenta'];
$legacy_screens['conciliacion']['extra'] = [['/modulo/conciliacion/traslado', 'Traslado entre cuentas']];
$legacy_screens['conciliacion']['informe'] = ['/informes?informe=banco_revision', 'Movimientos para conciliación'];
$legacy_screens['presupuesto']['nuevo'] = ['/modulo/presupuesto/asignar', 'Asignar presupuesto'];
$legacy_screens['presupuesto']['informe'] = ['/informes?informe=presupuesto_ejecucion', 'Ejecución presupuestal'];
$legacy_screens['bonos']['anular_cfg'] = [
    'ruta' => '/modulo/bonos/anular', 'campo' => 'T709Tipo', 'valor' => 'ANULADO', 'texto' => 'Anular bono',
    'confirmar' => '¿Anular este bono? Ya no se podrá usar y se borra su asiento contable.',
    'anulado' => 'Este bono está anulado.',
];
$legacy_screens['bonos']['nuevo'] = ['/modulo/bonos/nuevo', 'Emitir bono prepagado'];
$legacy_screens['bonos']['informe'] = ['/informes?informe=bonos_saldos', 'Bonos con saldo'];
return $legacy_screens;
