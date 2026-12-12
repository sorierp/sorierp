<?php
// SORI module registry: which modules exist and in which area they appear.
// FILE: app/core/modules.php

$module_list = [
    ['id' => 'terceros',     'nombre' => 'Terceros',                 'icono' => 'fa-users',                'tabla' => 'T12TERCERO'],
    ['id' => 'vendedores',   'nombre' => 'Vendedores',               'icono' => 'fa-address-book',         'tabla' => 'T625VENDEDOR'],
    ['id' => 'facturas', 'nombre' => 'Facturas',              'icono' => 'fa-file-invoice-dollar',  'tabla' => 'T604FACTURA'],
    ['id' => 'empresa',      'nombre' => 'Empresa', 'icono' => 'fa-building', 'tabla' => 'T10EMPRESA'],
    ['id' => 'resoluciones',         'nombre' => 'Resoluciones', 'icono' => 'fa-landmark',             'tabla' => 'T629PREFIJO'],
    ['id' => 'productos',    'nombre' => 'Productos',                'icono' => 'fa-tags',                 'tabla' => 'T603CONCEPTO'],
    ['id' => 'remisiones', 'nombre' => 'Remisiones', 'icono' => 'fa-truck', 'tabla' => 'SORI_REMISION'],
    ['id' => 'cotizaciones', 'nombre' => 'Cotizaciones',            'icono' => 'fa-file-lines',           'tabla' => 'T638COTIZACION'],
    ['id' => 'cobros',      'nombre' => 'Cobros',                  'icono' => 'fa-hand-holding-dollar',  'tabla' => 'T626ABONO'],
    ['id' => 'gastos', 'nombre' => 'Gastos', 'icono' => 'fa-coins', 'tabla' => 'T125CAUSACION'],
    ['id' => 'pagos',        'nombre' => 'Pagos',        'icono' => 'fa-truck',                'tabla' => 'T628ABONOCOMPRA'],
    ['id' => 'compras',      'nombre' => 'Compras',                  'icono' => 'fa-cart-shopping',        'tabla' => 'T611DOCUMENTO'],
    ['id' => 'inventario',   'nombre' => 'Inventario',               'icono' => 'fa-boxes-stacked',        'tabla' => 'T637TOTALES'],
    ['id' => 'traslados',    'nombre' => 'Traslados',                'icono' => 'fa-right-left',           'tabla' => 'T633TRASLADO'],
    ['id' => 'contabilidad', 'nombre' => 'Contabilidad',             'icono' => 'fa-chart-pie',            'tabla' => 'T104DOCUMENTO'],
    ['id' => 'exogena',      'nombre' => 'Exógena',      'icono' => 'fa-file-export',          'tabla' => 'T53FORMATOEXOGENA'],
    ['id' => 'nomina', 'extra' => 'nomina',       'nombre' => 'Nómina',                   'icono' => 'fa-id-card',              'tabla' => 'T140LIQUIDACION'],
    ['id' => 'certificados', 'nombre' => 'Certificados',             'icono' => 'fa-certificate',          'tabla' => 'T664CERTIFICADOS'],
    ['id' => 'niif',         'nombre' => 'NIIF',                     'icono' => 'fa-scale-balanced',       'tabla' => 'T104DOCUMENTONIIF'],
    ['id' => 'depreciacion', 'nombre' => 'Depreciación',             'icono' => 'fa-arrow-trend-down',     'tabla' => 'T121DEPRECIACION'],
    ['id' => 'ordenes_trabajo', 'extra' => 'taller',      'nombre' => 'Taller', 'icono' => 'fa-wrench',            'tabla' => 'T646ORDENTRABAJO'],
    ['id' => 'pedidos',      'nombre' => 'Pedidos',                  'icono' => 'fa-clipboard-list',       'tabla' => 'T635ORDENPEDIDO'],
    ['id' => 'horarios', 'extra' => 'registro',      'nombre' => 'Horarios',       'icono' => 'fa-clock',                'tabla' => 'T640CONTROLHORARIO'],
    ['id' => 'mantenimiento', 'extra' => 'registro', 'nombre' => 'Mantenimiento',            'icono' => 'fa-screwdriver-wrench',   'tabla' => 'T683ORDENMANTENIM'],
    ['id' => 'bonos',        'nombre' => 'Bonos',                    'icono' => 'fa-ticket',               'tabla' => 'T709BONO'],
    ['id' => 'creditos',     'nombre' => 'Créditos',                 'icono' => 'fa-credit-card',          'tabla' => 'T678CREDITO'],
    ['id' => 'recaudos',      'nombre' => 'Recaudo',                  'icono' => 'fa-coins',                'tabla' => 'T132RECAUDO'],
    ['id' => 'conciliacion', 'nombre' => 'Conciliación',    'icono' => 'fa-building-columns',     'tabla' => 'T115CONCILIACIONBANCARIA'],
    ['id' => 'solicitudes',    'nombre' => 'Solicitudes',       'icono' => 'fa-file-invoice',         'tabla' => 'T693SOLICITACOSTO'],
    ['id' => 'tablas', 'extra' => 'registro',        'nombre' => 'Mesas',         'icono' => 'fa-utensils',             'tabla' => 'T817MESA'],
    ['id' => 'presupuesto',  'nombre' => 'Presupuesto',              'icono' => 'fa-calculator',           'tabla' => 'T36TIPOPLANPPTO'],
    ['id' => 'pos',   'extra' => 'pos',          'nombre' => 'Punto de Venta',   'icono' => 'fa-cash-register',        'tabla' => 'SORI_POS_TURNO', 'siempre_activo' => true],
    ['id' => 'hotel', 'extra' => 'hotel',        'nombre' => 'Hotel',                    'icono' => 'fa-hotel',                'tabla' => 'T823RESERVAHABITACION'],
    ['id' => 'calendario',   'nombre' => 'Vencimientos',    'icono' => 'fa-calendar-days',        'tabla' => 'T49CALENDARIOTRIBUTARIO'],
];

return $module_list;
