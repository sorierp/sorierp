<?php
// Pantallas de solo lectura para los demás módulos del programa anterior.
// FILE: aplicacion/consultas_modulos.php

$heredado_consultas = [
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
    'hotel' => ['T823RESERVAHABITACION', ['T823Numero', 'T823Consecutivo'], 'Habitaciones reservadas', [
        ['Número', 'T823Numero'], ['Habitación', 'T823CodHabitacion'], ['Clase', 'T823CodClaseHabitacion'], ['Valor', 'T823Valor', 'dinero'],
    ]],
    'ordenes_trabajo' => ['T646ORDENTRABAJO', [], 'Orden de trabajo', [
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

$heredado_pantallas = [];
foreach ($heredado_consultas as $id => [$tabla, $claves, $titulo, $columnas]) {
    $cols = array_map(static fn($c): array => [$c[0], 'd.' . $c[1], $c[2] ?? 'texto'], $columnas);
    $heredado_pantallas[$id] = [
        'alias' => 'd', 'tablas' => $tabla . ' d', 'titulo' => "$titulo {" . $columnas[0][1] . '}',
        'cols' => $cols, 'busqueda' => array_column($cols, 1),
        'orden' => implode(', ', array_unique([...array_column($cols, 1), ...array_map(static fn($clave) => "d.$clave", $claves)])),
    ];
    if ($claves) {
        $heredado_pantallas[$id]['pk'] = $claves;
    }
}
$heredado_pantallas['pedidos']['nuevo'] = ['/modulo/pedidos/nuevo', 'Nuevo pedido'];
$heredado_pantallas['pedidos']['hijos'] = [[
    'titulo' => 'Ítems del pedido',
    'tablas' => 'T636ORDENPEDIDOMOV m',
    'donde' => ['m.T636CodEmpresa' => 'T635CodEmpresa', 'm.T636Agno' => 'T635Agno', 'm.T636NumeroDoc' => 'T635NumeroDoc'],
    'cols' => [['Código', 'm.T636CodArticulo'], ['Cantidad', 'm.T636Cantidad', 'dinero'],
        ['Costo unitario (sin IVA)', 'm.T636ValorArticulo', 'dinero'], ['IVA', 'm.T636ValorIVA', 'dinero']],
    'orden' => 'CAST(m.T636Consecutivo AS UNSIGNED)',
]];
$heredado_pantallas['recaudos']['informe'] = ['/informes?report=collections', 'Informe de abonos'];
$heredado_pantallas['recaudos']['hijos'] = [[
    'titulo' => 'Conceptos del recaudo',
    'tablas' => 'T133RECAUDOCONCEPTO m',
    'donde' => ['m.T133CodEmpresa' => 'T132CodEmpresa', 'm.T133Agno' => 'T132Agno',
        'm.T133Prefijo' => 'T132Prefijo', 'm.T133Numero' => 'T132Numero'],
    'cols' => [['Concepto', 'm.T133CodCpto'], ['Valor', 'm.T133Valor', 'dinero']],
    'orden' => 'm.T133CodCpto',
]];
$heredado_pantallas['conciliacion']['informe'] = ['/informes?report=banco_revision', 'Movimientos para conciliación'];
$heredado_pantallas['bonos']['informe'] = ['/informes?report=bonos_saldos', 'Bonos con saldo'];
return $heredado_pantallas;
