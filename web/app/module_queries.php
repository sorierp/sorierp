<?php
// Read-only screens for the remaining legacy modules.
// FILE: app/module_queries.php

$legacy_queries = [
    'orders' => ['T635ORDENPEDIDO', ['T635CodEmpresa', 'T635Agno', 'T635NumeroDoc'], 'Pedido', [
        ['Número', 'T635NumeroDoc'], ['Fecha', 'T635Fecha'], ['Proveedor', 'T635CodProveedor'], ['Total', 'T635ValorTtFactura', 'money'],
    ]],
    'loans' => ['T678CREDITO', ['T678CodEmpresa', 'T678TipoLinea', 'T678Codigo'], 'Crédito', [
        ['Código', 'T678Codigo'], ['Tercero', 'T678CodTercero'], ['Fecha', 'T678Fecha'], ['Capital inicial', 'T678CapitalIni', 'money'],
    ]],
    'collections' => ['T132RECAUDO', ['T132CodEmpresa', 'T132Agno', 'T132Prefijo', 'T132Numero'], 'Recaudo', [
        ['Número', 'T132Numero'], ['Fecha', 'T132Fecha'], ['Tercero', 'T132Nit'], ['Valor', 'T132Valor', 'money'],
    ]],
    'reconciliation' => ['T115CONCILIACIONBANCARIA', [], 'Conciliación bancaria', [
        ['Cuenta', 'T115CodCuenta'], ['Número', 'T115Numero'], ['Fecha', 'T115Fecha'], ['Detalle', 'T115Detalle'],
        ['Débito', 'T115Debito', 'money'], ['Crédito', 'T115Credito', 'money'], ['Saldo', 'T115Saldo', 'money'],
    ]],
    'requests' => ['T693SOLICITACOSTO', ['T693CodEmpresa', 'T693Agno', 'T693NumeroDoc'], 'Solicitud', [
        ['Número', 'T693NumeroDoc'], ['Fecha', 'T693Fecha'], ['Proveedor', 'T693CodProveedor'],
        ['Concepto', 'T693Concepto'], ['Total', 'T693ValorTtFactura', 'money'],
    ]],
    'vouchers' => ['T709BONO', ['T709CodEmpresa', 'T709Numero'], 'Bono', [
        ['Número', 'T709Numero'], ['Fecha', 'T709Fecha'], ['Cliente', 'T709CodCliente'], ['Valor', 'T709Valor', 'money'],
    ]],
    'budget' => ['T36TIPOPLANPPTO', [], 'Presupuesto', [
        ['Código', 'T36Codigo'], ['Nombre', 'T36Nombre'],
    ]],
    'tables' => ['T817MESA', ['T817CodAmbiente', 'T817CodZona', 'T817Codigo'], 'Mesa', [
        ['Código', 'T817Codigo'], ['Nombre', 'T817Nombre'], ['Zona', 'T817CodZona'],
    ]],
    'hotel' => ['T823RESERVAHABITACION', ['T823Numero', 'T823Consecutivo'], 'Habitaciones reservadas', [
        ['Número', 'T823Numero'], ['Habitación', 'T823CodHabitacion'], ['Clase', 'T823CodClaseHabitacion'], ['Valor', 'T823Valor', 'money'],
    ]],
    'work_orders' => ['T646ORDENTRABAJO', [], 'Orden de trabajo', [
        ['Número', 'T646OrdenTrabajo'], ['Fecha', 'T646Fecha'], ['Tercero', 'T646CodTercero'],
        ['Proyecto', 'T646Proyecto'], ['Total', 'T646Total', 'money'], ['Saldo', 'T646Saldo', 'money'],
    ]],
    'maintenance' => ['T683ORDENMANTENIM', ['T683CodEmpresa', 'T683Numero'], 'Orden de mantenimiento', [
        ['Número', 'T683Numero'], ['Fecha', 'T683Fecha'], ['Área', 'T683CodArea'], ['Centro', 'T683CodCentro'], ['Estado', 'T683Estado'],
    ]],
    'schedule' => ['T640CONTROLHORARIO', ['T640CodEmpresa', 'T640Nit', 'T640Fecha', 'T640Hora'], 'Horario', [
        ['Tercero', 'T640Nit'], ['Fecha', 'T640Fecha'], ['Hora', 'T640Hora'], ['Evento', 'T640Evento'],
    ]],
];

$legacy_screens = [];
foreach ($legacy_queries as $id => [$table, $keys, $title, $columns]) {
    $cols = array_map(static fn($c): array => [$c[0], 'd.' . $c[1], $c[2] ?? 'text'], $columns);
    $legacy_screens[$id] = [
        'alias' => 'd', 'from' => $table . ' d', 'title' => "$title {" . $columns[0][1] . '}',
        'cols' => $cols, 'search' => array_column($cols, 1),
        'order' => implode(', ', array_unique([...array_column($cols, 1), ...array_map(static fn($key) => "d.$key", $keys)])),
    ];
    if ($keys) {
        $legacy_screens[$id]['pk'] = $keys;
    }
}
$legacy_screens['orders']['new'] = ['/module/orders/new', 'Nuevo pedido'];
$legacy_screens['orders']['children'] = [[
    'title' => 'Ítems del pedido',
    'from' => 'T636ORDENPEDIDOMOV m',
    'where' => ['m.T636CodEmpresa' => 'T635CodEmpresa', 'm.T636Agno' => 'T635Agno', 'm.T636NumeroDoc' => 'T635NumeroDoc'],
    'cols' => [['Código', 'm.T636CodArticulo'], ['Cantidad', 'm.T636Cantidad', 'money'],
        ['Costo unitario (sin IVA)', 'm.T636ValorArticulo', 'money'], ['IVA', 'm.T636ValorIVA', 'money']],
    'order' => 'CAST(m.T636Consecutivo AS UNSIGNED)',
]];
$legacy_screens['collections']['report'] = ['/reports?report=collections', 'Informe de abonos'];
$legacy_screens['collections']['children'] = [[
    'title' => 'Conceptos del recaudo',
    'from' => 'T133RECAUDOCONCEPTO m',
    'where' => ['m.T133CodEmpresa' => 'T132CodEmpresa', 'm.T133Agno' => 'T132Agno',
        'm.T133Prefijo' => 'T132Prefijo', 'm.T133Numero' => 'T132Numero'],
    'cols' => [['Concepto', 'm.T133CodCpto'], ['Valor', 'm.T133Valor', 'money']],
    'order' => 'm.T133CodCpto',
]];
$legacy_screens['reconciliation']['report'] = ['/reports?report=bank_review', 'Movimientos para conciliación'];
$legacy_screens['vouchers']['report'] = ['/reports?report=voucher_balances', 'Bonos con saldo'];
return $legacy_screens;
