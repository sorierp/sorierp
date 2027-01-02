<?php
// SORI front controller: every request that is not a static file arrives here
// FILE: public/index.php
declare(strict_types=1);

$route = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';

// PHP built-in server (tests): let it serve the static files
if (PHP_SAPI === 'cli-server' && $route !== '/' && is_file(__DIR__ . $route)
    && !str_ends_with($route, '.php')) {
    return false;
}

require __DIR__ . '/../app/core/library.php';
require __DIR__ . '/../app/core/write.php';
require __DIR__ . '/../app/invoices/invoice.php';
require __DIR__ . '/../app/remission/remission.php';
require __DIR__ . '/../app/payments/payment.php';
require __DIR__ . '/../app/invoices/credit_note.php';
require __DIR__ . '/../app/purchases/purchase.php';
require __DIR__ . '/../app/purchases/price_request.php';
require __DIR__ . '/../app/purchases/debit_note.php';
require __DIR__ . '/../app/contacts/contact.php';
require __DIR__ . '/../app/contacts/seller.php';
require __DIR__ . '/../app/core/company.php';
require __DIR__ . '/../app/products/product.php';
require __DIR__ . '/../app/products/recipe.php';
require __DIR__ . '/../app/purchases/provider_payment.php';
require __DIR__ . '/../app/inventory/movement.php';
require __DIR__ . '/../app/core/print.php';
require __DIR__ . '/../app/core/query.php';
require __DIR__ . '/../app/core/security.php';
require __DIR__ . '/../app/core/search.php';
// Optional modules: only the ones switched on in sori.env
foreach (['registro' => ['registry/registry.php'], 'taller' => ['service/service_order.php', 'service/technician.php', 'service/commission.php'], 'hotel' => ['hotel/logic.php'], 'nomina' => ['payroll/logic.php', 'payroll/advance.php'], 'pos' => ['pos/logic.php']] as $extra => $files) {
    if (extra_enabled($extra)) {
        foreach ($files as $file) {
            require __DIR__ . '/../app/extras/' . $file;
        }
    }
}
require __DIR__ . '/../app/expenses/expense.php';

// A list sent where one value is expected is a tampered request: stop before anything is saved
set_error_handler(static function (int $level, string $message): bool {
    if ($message === 'Array to string conversion') {
        fail(400, 'Solicitud no válida.');
    }
    return false;
}, E_WARNING);

// Dates follow the time zone the installer detected on the server
if (!@date_default_timezone_set(env()['TIMEZONE'] ?? 'UTC')) {
    error_log('ERROR: invalid TIMEZONE in configuration -abort');
    fail(500, 'Error de configuración');
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");

session_open();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
repeat_guard($route);
$modules = array_values(array_filter(require __DIR__ . '/../app/core/modules.php', static fn($m) => !isset($m['extra']) || extra_enabled($m['extra'])));

// Login and logout
if ($route === '/ingresar') {
    $error = null;
    // Administrar: the support login; the same form, and only support can use it
    $target = (string) ($_POST['a'] ?? $_GET['a'] ?? '') === 'administrar' ? 'administrar' : '';
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $error = login(trim((string) ($_POST['usuario'] ?? '')), (string) ($_POST['clave'] ?? ''));
            if ($error === null && $target === 'administrar' && !is_support()) {
                $_SESSION = [];
                $error = 'Solo soporte técnico puede administrar.';
            }
            if ($error === null) {
                redirect(is_support() ? '/admin' : '/');
            }
        }
    }
    view('core/login', ['error' => $error, 'target' => $target]);
    exit;
}
if ($route === '/salir' && $method === 'POST') {
    if (csrf_valid()) {
        $_SESSION = [];
        session_destroy();
    }
    redirect('/');
}

// Without a session, the first screen is the login
if ($route === '/' && user() === null) {
    redirect('/ingresar');
}

$u = session_require();
$is_super = $u['codigo_cliente'] === null;

// POS: shift, sale by barcode, receipt and closing report
if (extra_enabled('pos') && ($route === '/modulo/pos' || $route === '/pos' || str_starts_with($route, '/pos/'))) {
    require __DIR__ . '/../app/extras/pos/routes.php';
    exit;
}

// Hotel: panel, bookings, check-in, folio, check-out and rack
if (extra_enabled('hotel') && ($route === '/modulo/hotel' || $route === '/hotel' || str_starts_with($route, '/hotel/'))) {
    require __DIR__ . '/../app/extras/hotel/routes.php';
    exit;
}

// Daily expenses: causes, payments and concepts
if ($route === '/modulo/gastos' || $route === '/gastos' || str_starts_with($route, '/gastos/')) {
    require __DIR__ . '/../app/expenses/routes.php';
    exit;
}

// Payroll: periods, concepts, settlement, accounting setup and pay slip
if (extra_enabled('nomina') && str_starts_with($route, '/nomina/')) {
    require __DIR__ . '/../app/extras/payroll/routes.php';
    exit;
}

// Support: chooses the client it works on, and has access to everything of that client
if ($route === '/admin/cliente' && $method === 'POST') {
    is_support() || fail(403, 'Prohibido');
    csrf_valid() || fail(403, 'Prohibido');
    foreach (support_clients() as $c) {
        if ($c['codigo_cliente'] === (string) ($_POST['cliente'] ?? '')) {
            // A page opened on another client cannot save into this one
            if (($_SESSION['soporte_cliente']['codigo'] ?? null) !== $c['codigo_cliente']) {
                unset($_SESSION['csrf']);
            }
            $_SESSION['soporte_cliente'] = ['id' => (int) $c['id'], 'codigo' => $c['codigo_cliente'], 'nombre' => $c['nombre']];
            redirect('/');
        }
    }
    fail(404, 'No encontrado');
}
if ($route === '/admin') {
    is_support() || fail(403, 'Prohibido');
    $clients = db()->query(
        'SELECT c.codigo_cliente, c.nombre, c.activo, c.creado,
                (SELECT COUNT(*) FROM sori_usuarios u WHERE u.cliente_id = c.id) AS usuarios
         FROM sori_clientes c ORDER BY c.nombre'
    )->fetchAll();
    view('core/admin', ['u' => $u, 'clients' => $clients]);
    exit;
}
if ($is_super) {
    redirect('/admin');
}

// Suggestions while typing in the search bar: the same groups as the results page
if ($route === '/api/sugerir' && $method === 'GET') {
    $q = field($_GET['q'] ?? '');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(search_global($q), JSON_UNESCAPED_UNICODE);
    exit;
}

// Suggestions while typing in the hotel bookings filter: the bookings it would show
if ($route === '/api/sugerir-reservas' && $method === 'GET' && extra_enabled('hotel')) {
    perm('hotel', 'consultar') || fail(403, 'Prohibido');
    $q = field($_GET['q'] ?? '');
    $items = [];
    if (text_len($q) >= SEARCH_MIN && text_len($q) <= 60) {
        foreach (array_slice(hotel_bookings(db_client(), $q), 0, SEARCH_LIMIT) as $r) {
            $items[] = ['Reserva ' . $r['numero'] . ' · ' . trim((string) $r['cliente']) . ' · ' . trim((string) $r['llegada']) . ' a ' . trim((string) $r['salida']),
                '', '/hotel/reservas?' . http_build_query(['q' => $r['numero']])];
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([['En las reservas', $items]], JSON_UNESCAPED_UNICODE);
    exit;
}

// Suggestions while typing in the filter of a module list: the rows the filter would show
if ($route === '/api/sugerir-lista' && $method === 'GET') {
    $module_id = field($_GET['modulo'] ?? '');
    $q = field($_GET['q'] ?? '');
    perm($module_id, 'consultar') || fail(403, 'Prohibido');
    $screen = (require __DIR__ . '/../app/core/screens.php')[$module_id] ?? null;
    $groups = [];
    if ($screen !== null && !empty($screen['busqueda']) && !empty($screen['pk']) && text_len($q) >= SEARCH_MIN && text_len($q) <= 60) {
        // The open list's filter and page travel with the link, as on its rows
        $back = [];
        if (is_string($_GET['volver'] ?? null)) {
            parse_str($_GET['volver'], $back);
            if ($module_id !== 'facturas') {
                $back = array_intersect_key($back, ['p' => true, 'q' => true, 'f' => true]);
            }
        }
        $filters = $back;
        if (is_string($_GET['filtros'] ?? null)) {
            parse_str($_GET['filtros'], $filters);
        }
        [$where, $args] = list_conditions($screen, $module_id === 'facturas', $q, $filters);
        $label_cols = array_slice($screen['cols'], 0, 4, true);
        $sel = [];
        foreach ($label_cols as $i => $c) {
            $sel[] = "{$c[1]} AS c$i";
        }
        foreach ($screen['pk'] as $i => $k) {
            $sel[] = "{$screen['alias']}.$k AS k$i";
        }
        $st = db_client()->prepare('SELECT ' . implode(', ', $sel) . " FROM {$screen['tablas']} $where ORDER BY {$screen['orden']} LIMIT " . SEARCH_LIMIT);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $keys = [];
            foreach ($screen['pk'] as $i => $_) {
                $keys["k$i"] = $r["k$i"];
            }
            $parts = [];
            foreach ($label_cols as $i => $c) {
                $type = $c[2] ?? 'texto';
                $part = trim(isset(CODE_NAMES[$type]) ? value_format($r["c$i"], $type) : (string) $r["c$i"]);
                if ($part !== '') {
                    $parts[] = $part;
                }
            }
            $items[] = [implode(' · ', $parts), '', "/modulo/$module_id/ver?" . http_build_query($keys + $back)];
        }
        $groups[] = ['En esta lista', $items];
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($groups, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($route === '/buscar' && $method === 'GET') {
    $q = field($_GET['q'] ?? '');
    view('core/search_page', ['q' => $q, 'groups' => search_global($q)]);
    exit;
}

if ($route === '/') {
    view('core/home', ['u' => $u, 'modules' => array_values(array_filter($modules, static fn($x) => perm($x['id'], 'consultar')))]);
    exit;
}

// Payment reminder to a customer, from the receivables reports
if ($route === '/informes/recordatorio' && $method === 'POST') {
    (perm('informes', 'consultar') && perm('informes', 'imprimir')) || fail(403, 'Prohibido');
    require_once __DIR__ . '/../app/accounting/reminder.php';
    $nit = trim(field($_POST['codigo'] ?? ''));
    $to = trim(field($_POST['correo'] ?? ''));
    if (!csrf_valid()) {
        $error = 'Sesión caducada. Intente de nuevo.';
    } else {
        $mail = connector_mail_config();
        $error = $mail === null ? 'El envío por correo no está configurado.' : reminder_send(db_client(), $mail, $nit, $to);
    }
    form_keep($route, ['error' => $error]);
    $_SESSION['aviso'] = $error ?? 'Recordatorio enviado a ' . $to . '.';
    redirect('/informes?' . http_build_query(['informe' => field($_POST['informe'] ?? '') === 'cartera_edades' ? 'cartera_edades' : 'estado_cuenta', 'codigo' => $nit]));
}

if ($route === '/informes' && $method === 'GET') {
    perm('informes', 'consultar') || fail(403, 'Prohibido');
    require_once __DIR__ . '/../app/accounting/reports.php';
    $options = report_options();
    $kind = field($_GET['informe'] ?? 'ventas');
    if (!isset($options[$kind])) {
        fail(404, 'No encontrado');
    }

    if (!perm('recaudos')) {
        unset($options['recaudos_tesoreria']);
        if ($kind === 'recaudos_tesoreria') {
            fail(403, 'Prohibido');
        }
    }
    if (!perm('presupuesto')) {
        unset($options['presupuesto_ejecucion']);
        if ($kind === 'presupuesto_ejecucion') {
            fail(403, 'Prohibido');
        }
    }
    $today = new DateTimeImmutable('today');
    $use_from = report_uses_from($kind);
    $use_code = report_uses_code($kind);
    $use_to = $use_from || in_array($kind, ['balance', 'plan_cuentas', 'presupuesto_ejecucion'], true);
    $from = $use_from ? field($_GET['desde'] ?? $today->format('Y-01-01')) : '';
    $to = $use_to ? field($_GET['hasta'] ?? $today->format('Y-m-d')) : '';
    $code = field($_GET['codigo'] ?? '');
    $code_max = $kind === 'cargue' ? 27 : 20;
    $code_label = match ($kind) {
        'compras_producto', 'articulos', 'no_vendidos', 'entradas_salidas', 'utilidad_producto', 'inventario', 'hoja_conteo', 'movimientos', 'impacto', 'rotacion', 'devoluciones_clientes' => 'Código de producto',
        'cargue' => 'Prefijo-factura inicial-factura final',
        'mayor', 'resultados', 'patrimonio', 'situacion', 'flujo_efectivo', 'comparativo', 'libro_inventario', 'comprobante_resumen', 'libro_comparativo', 'libro_comparativo_saldos', 'plan_cuentas' => 'Prefijo de cuenta',
        'recaudos_tesoreria', 'relacion_terceros', 'retencion_fuente', 'retencion_iva', 'retencion_ica', 'gastos_pagados' => 'Documento del tercero',
        'compras_grupo' => 'Código de grupo contable',
        'compras_fecha', 'compras_proveedor', 'cxp_edades', 'saldos_proveedores' => 'Documento del proveedor',
        'consecutivos' => 'Tipo de comprobante',
        'comision_tecnicos' => 'Documento del técnico',
        'libro', 'prueba', 'balance', 'presupuesto_ejecucion' => 'Prefijo de cuenta',
        'pagos' => 'Documento del proveedor',
        'banco_revision' => 'Cuenta contable',
        'auditoria' => 'Usuario',
        default => 'Documento del cliente',
    };
    $query = ['informe' => $kind, 'desde' => $from, 'hasta' => $to, 'codigo' => $code];
    $filter_labels = $kind === 'recaudos' ? ['vendedor' => 'Vendedor', 'departamento' => 'Departamento', 'ciudad' => 'Ciudad'] : [];
    if (in_array($kind, ['ventas_vendedor', 'ventas_tipo', 'ventas_vendedor_tipo', 'impacto', 'cierre_caja', 'diario', 'comision_contado', 'comision_credito', 'comision_recaudo', 'comision_articulo'], true)) {
        $filter_labels = ['vendedor' => 'Código de vendedor'];
    } elseif ($kind === 'facturas_resumen') {
        $filter_labels = ['forma' => 'Forma de pago'];
    }
    $filters = [];
    foreach ($filter_labels as $clave => $label) {
        $filters[$clave] = field($_GET[$clave] ?? '');
    }
    if ($kind === 'banco_revision') {
        $state = field($_GET['estado'] ?? '');
        $filters['estado'] = in_array($state, ['pendiente', 'conciliado'], true) ? $state : '';
    }
    $query += $filters;
    $export = field($_GET['exportar'] ?? '');
    $data = null;
    $error = null;
    $too_many = false;
    if (($use_from && !report_date($from)) || ($use_to && !report_date($to))
        || ($use_from && $from > $to) || ($kind === 'prueba' && substr($from, 0, 4) !== substr($to, 0, 4))) {
        $error = 'Período no válido.';
    } elseif (text_len($code) > $code_max || array_filter($filters, static fn($value) => text_len($value) > 20)) {
        $error = 'Código no válido.';
    } elseif ($kind === 'banco_revision' && $code === '') {
        $error = 'Indique la cuenta contable.';
    } elseif ($kind === 'estado_cuenta' && $code === '') {
        $error = 'Indique el documento del cliente.';
    } elseif (in_array($kind, ['movimientos', 'impacto'], true) && $code === '') {
        $error = 'Indique el código del producto.';
    } elseif ($kind === 'cargue' && !preg_match('/^[A-Za-z0-9]{1,5}-(\d{1,10})-(\d{1,10})$/', $code, $invoice_range)) {
        $error = 'Use prefijo-factura inicial-factura final, por ejemplo 1-100-120.';
    } elseif ($kind === 'cargue' && (int) $invoice_range[1] > (int) $invoice_range[2]) {
        $error = 'La factura inicial no puede ser mayor que la final.';
    } else {
        $data = report_data(db_client(), $kind, $from ?: '1900-01-01', $to ?: $today->format('Y-m-d'), $code, $filters);
        $source_limit = !empty($data['limite_origen']);
        $too_many = $source_limit || count($data['filas']) > REPORT_ROWS;
        if ($too_many) {
            $error = $source_limit
                ? 'Hay más de 30.000 compras por agrupar. Ajuste los filtros.'
                : 'El informe supera 30.000 filas. Ajuste los filtros.';
            $data = null;
        }
    }

    if ($export !== '') {
        if ($error !== null) {
            fail(422, $error);
        }
        if (!in_array($export, ['xlsx', 'pdf'], true)) {
            fail(404, 'No encontrado');
        }
        perm('informes', 'imprimir') || fail(403, 'Prohibido');
        require __DIR__ . '/../app/accounting/report_export.php';
        $headers = array_map(static fn($col): string => $col[0], $data['columnas']);
        if ($export === 'xlsx') {
            $content = report_xlsx($headers, $data['filas'], $data['columnas'], format_report: true);
        } else {
            $types = array_map(static fn(array $column): string => $column[1] ?? 'texto', $data['columnas']);
            $rows = array_map(static fn(array $row): array => array_map('report_display_cell', $row, $types), $data['filas']);
            $context = implode(' · ', array_filter([report_display_cell($from, 'fecha'), report_display_cell($to, 'fecha'), $code, $data['nota']], 'strlen'));
            $content = report_pdf($options[$kind], $context, $headers, $rows);
        }
        header('Content-Type: ' . ($export === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        header('Content-Disposition: attachment; filename="sori-' . $kind . '.' . $export . '"');
        header('Cache-Control: no-store');
        echo $content;
        exit;
    }
    $reminder = null;
    if (in_array($kind, ['cartera_edades', 'estado_cuenta'], true) && $code !== '' && $error === null && perm('informes', 'imprimir')) {
        require_once __DIR__ . '/../app/accounting/reminder.php';
        $overdue = reminder_overdue(db_client(), $code);
        if ($overdue) {
            $reminder = ['count' => count($overdue), 'total' => array_sum(array_column($overdue, 'saldo')),
                'email' => reminder_customer(db_client(), $code)['correo'], 'mail' => connector_mail_config() !== null];
        }
    }
    view('accounting/reports_page', compact('reminder', 'options', 'kind', 'use_code', 'use_from', 'use_to', 'code_max', 'from', 'to', 'code', 'code_label', 'query', 'data', 'error', 'too_many', 'filter_labels', 'filters'));
    exit;
}

if ($route === '/modulo/contabilidad/nuevo' || $route === '/modulo/contabilidad/periodos') {
    perm('contabilidad', 'grabar') || fail(403, 'Prohibido');
    require_once __DIR__ . '/../app/accounting/reports.php';
    require_once __DIR__ . '/../app/accounting/accounting.php';
    $periods = $route === '/modulo/contabilidad/periodos';
    $company = company_code(db_client());
    $error = null;
    $prior = $method === 'POST' ? $_POST : [];
    $date = field($prior['fecha'] ?? $_GET['fecha'] ?? date('Y-m-d'));
    $month = field($prior['mes'] ?? date('Y-m'));
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } elseif ($periods) {
            $scope = field($_POST['alcance'] ?? 'mes');
            $period = $scope === 'dia' ? field($_POST['dia'] ?? '') : $month;
            $error = accounting_setperiod(db_client(), $u['usuario'], $period, $scope, field($_POST['accion'] ?? ''));
            if ($error === null) {
                $_SESSION['aviso'] = 'Período actualizado.';
                redirect($route);
            }
        } elseif (!charge_request_valid(field($prior['solicitud'] ?? ''))) {
            $error = 'La solicitud de cobro no es válida. Revise el formulario e intente de nuevo.';
        } else {
            $result = accounting_savemanual(db_client(), $u['usuario'], $prior, field($prior['solicitud'] ?? ''));
            if (isset($result['claves'])) {
                redirect('/modulo/contabilidad/ver?' . http_build_query($result['claves']));
            }
            $error = $result['error'];
        }
    }
    if (!report_date($date)) {
        $error ??= 'Fecha no válida.';
        $date = date('Y-m-d');
    }
    $months = $periods ? accounting_months(db_client(), $company) : [];
    $types = $periods ? [] : accounting_manualtypes(db_client(), $company, substr($date, 0, 4));
    $days = $periods ? accounting_days(db_client(), $company) : [];
    view('accounting/form_accounting', compact('periods', 'error', 'prior', 'date', 'month', 'months', 'days', 'types'));
    exit;
}

// Quote form queries. Only an editor writes, so only an editor searches.
if ($route === '/api/buscar') {
    $can_search = false;
    foreach (['facturas', 'cotizaciones', 'ordenes_trabajo', 'inventario', 'traslados', 'compras', 'gastos', 'contabilidad', 'recaudos', 'bonos', 'hotel', 'nomina', 'remisiones', 'pedidos', 'solicitudes', 'conciliacion'] as $search_module) {
        $can_search = $can_search || perm($search_module, 'grabar');
    }
    $can_search || fail(403, 'Prohibido');
    $q = field($_GET['q'] ?? '');
    $type = field($_GET['tipo'] ?? '');
    $res = [];
    if ($q !== '' && text_len($q) <= 60) {
        $res = match ($type) {
            'tercero' => find_contacts(db_client(), $q),
            'articulo' => find_items(db_client(), $q, field($_GET['lista'] ?? ''), field($_GET['bodega'] ?? '')),
            default => [],
        };
    }
    // Invoicing a quote or a work order: the screen shows their prices
    if ($type === 'articulo') {
        $quote = perm('cotizaciones') ? field($_GET['cotizacion'] ?? '') : '';
        $quoted = agreed_prices(db_client(), [
            'cotizacion' => $quote,
            'orden_trabajo' => perm('ordenes_trabajo') ? field($_GET['orden_trabajo'] ?? '') : '',
        ]);
        foreach ($res as $i => $item) {
            $price = $quoted[$item['codigo']] ?? null;
            if ($quote !== '' && $price !== null && ($item['precio_libre'] || $price > 0)) {
                $res[$i]['precio_cotizado'] = $price;
                $res[$i]['precio'] = $price;
            } elseif (!$item['precio_libre'] && $price > 0) {
                $res[$i]['precio'] = $price;
            }
        }
        // Who may not choose the list sees the one the invoice will use
        if ($quote !== '' && !perm('facturas', 'lista')) {
            $quote_lists = quote_lists(db_client(), $quote);
            foreach ($res as $i => $item) {
                $res[$i]['lista'] = $quote_lists[$item['codigo']] ?? doc_line_options(db_client())['lista_predeterminada'];
            }
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

// New quote or invoice. Only an editor writes.
$new_routes = [
    '/modulo/cotizaciones/nuevo' => [
        'modulo' => 'cotizaciones', 'guardar' => 'quote_save', 'vista' => '/modulo/cotizaciones/ver',
        'tabla' => ['T638COTIZACION', 'T638Prefijo'],
        'documento' => ['ruta' => '/modulo/cotizaciones/nuevo', 'titulo' => 'Nueva cotización', 'articulos' => 'Ítems de la cotización', 'button' => 'Guardar cotización'],
    ],
    '/modulo/remisiones/nuevo' => [
        'modulo' => 'remisiones', 'guardar' => 'remission_save', 'vista' => '/modulo/remisiones/ver',
        'tabla' => ['T604FACTURA', 'T604Prefijo'],
        'documento' => ['ruta' => '/modulo/remisiones/nuevo', 'titulo' => 'Nueva remisión', 'articulos' => 'Ítems de la remisión', 'button' => 'Guardar remisión', 'remision' => true],
    ],
    '/modulo/facturas/nuevo' => [
        'modulo' => 'facturas', 'guardar' => 'invoice_save', 'vista' => '/modulo/facturas/ver',
        'tabla' => ['T604FACTURA', 'T604Prefijo'],
        'documento' => ['ruta' => '/modulo/facturas/nuevo', 'titulo' => 'Nueva factura', 'articulos' => 'Ítems de la factura', 'button' => 'Guardar factura', 'desbloqueo' => true],
    ],
];
if (isset($new_routes[$route])) {
    perm($new_routes[$route]['modulo'], 'grabar') || fail(403, 'Prohibido');
    $fresh_item = $new_routes[$route];
    $module = current(array_filter($modules, static fn($x) => $x['id'] === $fresh_item['modulo']));
    $prior = null;
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } elseif ($route === '/modulo/facturas/nuevo' && !charge_request_valid(field($_POST['solicitud'] ?? ''))) {
            $error = 'La solicitud de cobro no es válida. Revise el formulario e intente de nuevo.';
            $prior = $_POST;
        } elseif ($fresh_item['modulo'] === 'cotizaciones' && ($_POST['cotizacion_completa'] ?? '') !== '1') {
            $error = 'La cotización llegó incompleta. Vuelva a ingresar los ítems y envíela de nuevo.';
        } else {
            $r = $fresh_item['guardar'](db_client(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                if (!empty($r['aviso'])) {
                    $_SESSION['aviso'] = $r['aviso'];
                }
                redirect($fresh_item['vista'] . '?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $prior = $_POST;
        }
    } elseif ($route === '/modulo/facturas/nuevo' && (isset($_GET['remision']) || isset($_GET['remisiones']))) {
        perm('remisiones') || fail(403, 'Prohibido');
        $r = remission_forinvoice(db_client(), $_GET['remisiones'] ?? field($_GET['remision'] ?? ''));
        $prior = $r['anterior'] ?? null;
        $error = $r['error'] ?? null;
    } elseif ($route === '/modulo/facturas/nuevo' && isset($_GET['cotizacion'])) {
        perm('cotizaciones') || fail(403, 'Prohibido');
        [$quote_prefix, $quote_number] = array_pad(explode('-', field($_GET['cotizacion']), 2), 2, '');
        $r = quote_forinvoice(db_client(), $quote_prefix, $quote_number);
        $prior = $r['anterior'] ?? null;
        $error = $r['error'] ?? null;
    } elseif ($route === '/modulo/facturas/nuevo' && isset($_GET['orden']) && extra_enabled('taller')) {
        perm('ordenes_trabajo') || fail(403, 'Prohibido');
        $r = svcorder_forinvoice(db_client(), field($_GET['orden']));
        $prior = $r['anterior'] ?? null;
        $error = $r['error'] ?? null;
    }
    if ($method === 'POST' && $route === '/modulo/facturas/nuevo' && field($prior['remision'] ?? '') !== '' && perm('remisiones')) {
        $r = remission_forinvoice(db_client(), field($prior['remision']));
        if (isset($r['anterior'])) {
            $reloaded = $r['anterior'];
            $quantity = [];
            foreach ((array) ($prior['remision_linea'] ?? []) as $i => $link) {
                $link = field($link);
                $link = str_contains($link, ':') ? $link : field($prior['remision']) . ':' . $link;
                $quantity[$link] = $prior['cantidad'][$i] ?? '';
            }
            if (array_intersect($reloaded['remision_linea'], array_keys($quantity))) {
                $kept = array_filter($reloaded['remision_linea'], static fn($link) => array_key_exists($link, $quantity));
                foreach (['articulo', 'cantidad', 'valor', 'descuento', 'bodega', 'remision_linea', 'remision_iva', 'remision_nombre', 'remision_base', 'remision_iva_unitario', 'remision_descuento_unitario'] as $key) {
                    $reloaded[$key] = array_values(array_intersect_key($reloaded[$key], $kept));
                }
                $reloaded['cantidad'] = array_map(static fn($link) => field($quantity[$link]), $reloaded['remision_linea']);
            }
            $prior = array_replace($prior, $reloaded, array_intersect_key($prior, array_flip(['prefijo', 'pago', 'vendedor', 'fecha', 'detalle'])));
        }
    }
    view('invoices/form_document', [
        'u' => $u, 'module' => $module, 'options' => doc_options(db_client(), $fresh_item['tabla'][0], $fresh_item['tabla'][1]),
        'prior' => $prior, 'error' => $error, 'document' => $fresh_item['documento'],
    ]);
    exit;
}

// New payment received on a credit invoice
if ($route === '/modulo/cobros/nuevo') {
    perm('cobros', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'cobros'));
    $prior = null;
    $error = null;
    $q = ['p' => field($_GET['p'] ?? $_POST['prefijo'] ?? ''), 'n' => field($_GET['n'] ?? $_POST['numero'] ?? '')];
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } elseif (!charge_request_valid(field($_POST['solicitud'] ?? ''))) {
            $error = 'La solicitud de cobro no es válida. Revise el formulario e intente de nuevo.';
            $prior = $_POST;
        } else {
            $r = payment_save(db_client(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'] ?? 'El abono quedó registrado.';
                redirect('/modulo/cobros/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $prior = $_POST;
        }
    }
    $invoice = $q['p'] !== '' && $q['n'] !== '' ? payment_invoice(db_client(), company_code(db_client()), $q['p'], $q['n']) : null;
    view('payments/form_payment', ['u' => $u, 'module' => $module, 'options' => payment_options(db_client()), 'invoice' => $invoice, 'q' => $q, 'prior' => $prior, 'error' => $error]);
    exit;
}

// Company data printed on invoices. Only an editor writes.
if ($route === '/modulo/empresa/editar') {
    perm('empresa', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'empresa'));
    $company_id = company_code(db_client());
    $prior = company_read(db_client(), $company_id);
    $prior !== null || fail(404, 'No encontrado');
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } else {
            $r = company_save(db_client(), $company_id, $u['usuario'], $_POST);
            if (isset($r['ok'])) {
                $_SESSION['aviso'] = 'Los datos de la empresa quedaron guardados.';
                redirect('/modulo/empresa/ver?' . http_build_query(['k0' => $company_id]));
            }
            $error = $r['error'];
            $prior = $_POST;
        }
    }
    view('company/form_company', ['u' => $u, 'module' => $module, 'prior' => $prior, 'error' => $error]);
    exit;
}

// New and edited seller. Only an editor writes.
if ($route === '/modulo/vendedores/nuevo' || $route === '/modulo/vendedores/editar') {
    perm('vendedores', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'vendedores'));
    $edit = $route === '/modulo/vendedores/editar';
    $prior = null;
    $error = null;
    if ($edit) {
        $prior = seller_read(db_client(), field($_GET['k0'] ?? ''));
        $prior !== null || fail(404, 'No encontrado');
    }
    if ($method === 'POST') {
        $input = ($edit ? ['codigo' => $prior['codigo']] : []) + $_POST;
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $r = seller_save(db_client(), $u['usuario'], $input, !$edit);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = 'El vendedor quedó guardado.';
                redirect('/modulo/vendedores/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
        }
        $prior = array_map('field', $input) + ['activo' => ''];
    }
    view('contacts/form_seller', ['u' => $u, 'module' => $module, 'prior' => $prior, 'error' => $error, 'edit' => $edit]);
    exit;
}

// New and edited third party. Only an editor writes.
if ($route === '/modulo/terceros/nuevo' || $route === '/modulo/terceros/editar') {
    perm('terceros', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'terceros'));
    $edit = $route === '/modulo/terceros/editar';
    $company_id = company_code(db_client());
    $prior = null;
    $error = null;
    if ($edit) {
        $tax_id = field($_GET['k1'] ?? $_POST['nit'] ?? '');
        $current_row = contact_read(db_client(), $company_id, $tax_id);
        $current_row !== null || fail(404, 'No encontrado');
        $prior = $current_row;
    }
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } else {
            $r = contact_save(db_client(), $u['usuario'], $_POST, !$edit);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = 'El tercero quedó guardado.';
                redirect('/modulo/terceros/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $prior = $_POST + ($edit ? ['digito_verificacion' => $current_row['digito_verificacion']] : []);
        }
    }
    view('contacts/form_contact', ['u' => $u, 'module' => $module, 'options' => contact_options(db_client(), $edit ? $current_row['vendedor'] : ''), 'prior' => $prior, 'error' => $error, 'edit' => $edit]);
    exit;
}

// New and edited product or service. Only an editor writes.
if ($route === '/modulo/productos/nuevo' || $route === '/modulo/productos/editar') {
    perm('productos', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'productos'));
    $edit = $route === '/modulo/productos/editar';
    $prior = null;
    $error = null;
    if ($edit) {
        $current_row = product_read(db_client(), company_code(db_client()), field($_GET['k1'] ?? $_POST['codigo'] ?? ''));
        $current_row !== null || fail(404, 'No encontrado');
        $prior = $current_row;
    }
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } else {
            $r = product_save(db_client(), $u['usuario'], $_POST, !$edit);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = 'El producto quedó guardado.';
                redirect('/modulo/productos/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $prior = $_POST;
        }
        // An unchecked box is not sent: it is redrawn unchecked, not with its default
        $prior += ['activo' => 'N', 'precio_libre' => 'N', 'allows_descuento' => 'N'];
    }
    view('products/form_product', ['u' => $u, 'module' => $module, 'options' => product_options(db_client()), 'prior' => $prior, 'error' => $error, 'edit' => $edit]);
    exit;
}

// Year-end close. Only an editor writes.
if ($route === '/modulo/contabilidad/cierre') {
    perm('contabilidad', 'grabar') || fail(403, 'Prohibido');
    require_once __DIR__ . '/../app/accounting/accounting.php';
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'contabilidad'));
    $bd = db_client();
    $error = null;
    $year = field($_GET['a'] ?? $_POST['a'] ?? '') ?: date('Y');
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            field($_POST['accion'] ?? '') !== 'borrar' || perm('contabilidad', 'borrar') || fail(403, 'Prohibido');
            $r = field($_POST['accion'] ?? '') === 'borrar' ? close_undo($bd, $u['usuario'], $year)
                : close_year($bd, $u['usuario'], $year, field($_POST['tercero'] ?? ''), field($_POST['centro'] ?? '') ?: '00');
            if (isset($r['ok'])) {
                $_SESSION['aviso'] = $r['ok'];
                redirect('/modulo/contabilidad/cierre?a=' . urlencode($year));
            }
            $error = $r['error'];
        }
    }
    view('accounting/form_close', ['u' => $u, 'module' => $module, 'year' => $year, 'preview' => close_preview($bd, $year), 'prior' => $_POST, 'error' => $error]);
    exit;
}

// Transfer between bank or cash accounts. Only an editor writes.
if ($route === '/modulo/conciliacion/traslado') {
    perm('conciliacion', 'grabar') || fail(403, 'Prohibido');
    require_once __DIR__ . '/../app/accounting/accounting.php';
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'conciliacion'));
    $bd = db_client();
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } elseif (!charge_request_valid(field($_POST['solicitud'] ?? ''))) {
            $error = 'La solicitud de cobro no es válida. Revise el formulario e intente de nuevo.';
        } else {
            $r = treasury_transfer($bd, $u['usuario'], $_POST);
            if (isset($r['ok'])) {
                $_SESSION['aviso'] = $r['ok'];
                redirect('/modulo/conciliacion/traslado');
            }
            $error = $r['error'];
        }
    }
    view('accounting/form_transfer', ['u' => $u, 'module' => $module, 'types' => accounting_manualtypes($bd, company_code($bd), date('Y')), 'prior' => $_POST, 'error' => $error]);
    exit;
}

// Bank reconciliation: mark the movements of a bank account that appear in the statement. Only an editor writes.
if ($route === '/modulo/conciliacion/conciliar') {
    perm('conciliacion') || fail(403, 'Prohibido');
    require_once __DIR__ . '/../app/accounting/accounting.php';
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'conciliacion'));
    $bd = db_client();
    $error = null;
    $account = field($_GET['cuenta'] ?? $_POST['cuenta'] ?? '');
    $to_text = field($_GET['hasta'] ?? $_POST['hasta'] ?? date('d/m/Y'));
    $to = DateTimeImmutable::createFromFormat('!d/m/Y', $to_text);
    $valid_cut = str_starts_with($account, '11') && strlen($account) <= 20 && $to !== false && $to->format('d/m/Y') === $to_text;
    if ($method === 'POST') {
        $archive_action = field($_POST['archivo'] ?? '');
        perm('conciliacion', $archive_action === 'borrar' ? 'borrar' : 'grabar') || fail(403, 'Prohibido');
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            if ($archive_action !== '') {
                $valid_cut || fail(422, 'Indique una cuenta y un corte válidos.');
                if ($archive_action === 'guardar') {
                    require_once __DIR__ . '/../app/accounting/report_export.php';
                    $r = reconcile_archive_save($bd, $u['usuario'], $account, $to);
                } elseif ($archive_action === 'borrar') {
                    $r = reconcile_archive_delete($bd, $u['usuario'], $account, $to);
                } else {
                    fail(400, 'Acción desconocida.');
                }
            } else {
                $selection = reconcile_selection($_POST);
                $r = $selection === null ? ['error' => 'La selección llegó incompleta. Vuelva a cargar la página e inténtelo de nuevo.']
                    : reconcile_save($bd, $u['usuario'], ['marcar' => $selection, 'revision' => field($_POST['revision'] ?? '')] + $_POST);
            }
            if (isset($r['ok'])) {
                $_SESSION['aviso'] = $r['ok'];
                redirect('/modulo/conciliacion/conciliar?' . http_build_query(['cuenta' => $account, 'hasta' => $to_text]));
            }
            $error = $r['error'];
        }
    }
    $export = field($_GET['exportar'] ?? '');
    if ($method === 'GET' && in_array($export, ['pdf', 'archivo'], true)) {
        perm('conciliacion', $export === 'archivo' ? 'reimprimir' : 'imprimir') || fail(403, 'Prohibido');
        if (!$valid_cut) {
            fail(422, 'Indique la cuenta y un corte válido.');
        }
        require_once __DIR__ . '/../app/accounting/report_export.php';
        $pdf = $export === 'archivo' ? reconcile_archive_lookup($bd, $account, $to, true) : reconcile_pdf($bd, $account, $to);
        if ($pdf === false) {
            fail(404, 'No hay una copia archivada para esta cuenta y corte.');
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="conciliacion-' . $to->format('Y-m-d') . '.pdf"');
        header('Cache-Control: no-store');
        echo $pdf;
        exit;
    }
    $rows = $valid_cut ? reconcile_list($bd, $to->format('Y'), $account, $to) : null;
    $totals = $rows === null ? null : reconcile_totals($bd, $account, $to);
    $later = $rows === null ? [] : reconcile_list($bd, $to->format('Y'), $account, $to, later_only: true);
    $archived = $valid_cut && reconcile_archive_lookup($bd, $account, $to) !== false;
    view('accounting/form_reconcile', ['u' => $u, 'module' => $module, 'rows' => $rows, 'account' => $account, 'to_text' => $to_text,
        'error' => $error, 'totals' => $totals, 'archived' => $archived, 'later' => $later]);
    exit;
}

// Physical count of a warehouse. Only an editor writes.
if ($route === '/modulo/inventario/conteo') {
    perm('inventario', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'inventario'));
    $bd = db_client();
    $error = null;
    $options = movement_options($bd);
    $warehouse = field($_GET['bodega'] ?? $_POST['bodega'] ?? '');
    $warehouse = $warehouse === '' ? '00' : $warehouse;
    $prefix = field($_GET['prefijo_codigo'] ?? $_POST['prefijo_codigo'] ?? '');
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $r = count_apply($bd, $u['usuario'], $_POST);
            if (isset($r['ok'])) {
                $_SESSION['aviso'] = $r['ok'];
                redirect('/modulo/inventario/conteo?' . http_build_query(['bodega' => $warehouse, 'prefijo_codigo' => $prefix]));
            }
            $error = $r['error'];
        }
    }
    view('inventory/form_count', ['u' => $u, 'module' => $module, 'warehouses' => $options['bodegas'], 'warehouse' => $warehouse, 'prefix' => $prefix,
        'items' => isset($_GET['bodega']) || $method === 'POST' ? count_items($bd, $warehouse, $prefix) : [], 'prior' => $_POST, 'error' => $error]);
    exit;
}

// Change the prices of a list by a percentage. Only an editor writes.
if ($route === '/modulo/productos/precios') {
    perm('productos', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'productos'));
    $bd = db_client();
    $error = null;
    $result = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $apply = field($_POST['accion'] ?? '') === 'aplicar';
            $r = price_change($bd, $u['usuario'], $_POST, $apply);
            if (isset($r['ok'])) {
                $_SESSION['aviso'] = $r['ok'];
                redirect('/modulo/productos/precios');
            }
            $error = $r['error'] ?? null;
            $result = isset($r['count']) ? $r : null;
        }
    }
    view('products/form_prices', ['u' => $u, 'module' => $module, 'prior' => $_POST, 'error' => $error, 'result' => $result,
        'lists' => $bd->query('SELECT DISTINCT T630Codigo FROM T630LISTAVALORES ORDER BY CAST(T630Codigo AS UNSIGNED)')->fetchAll(PDO::FETCH_COLUMN)]);
    exit;
}

if ($route === '/modulo/productos/etiquetas' && $method === 'GET') {
    perm('productos', 'grabar') || fail(403, 'Prohibido');
    require __DIR__ . '/../app/products/labels.php';
    labels_page(db_client());
    exit;
}

// Recipe of a product: list, add and remove input lines. Only an editor writes.
if ($route === '/modulo/productos/receta') {
    perm('productos', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'productos'));
    $bd = db_client();
    $company = company_code($bd);
    $code = field($_GET['k1'] ?? '');
    $product = product_read($bd, $company, $code);
    $product !== null || fail(404, 'No encontrado');
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } elseif (isset($_POST['quitar'])) {
            recipe_remove($bd, $u['usuario'], $code, field($_POST['quitar']));
            $_SESSION['aviso'] = 'El insumo salió de la receta.';
            redirect('/modulo/productos/receta?k1=' . rawurlencode($code));
        } else {
            $r = recipe_add($bd, $u['usuario'], $code, $_POST);
            if (isset($r['ok'])) {
                $_SESSION['aviso'] = 'El insumo quedó en la receta.';
                redirect('/modulo/productos/receta?k1=' . rawurlencode($code));
            }
            $error = $r['error'];
        }
    }
    view('products/form_recipe', ['u' => $u, 'module' => $module, 'code' => $code, 'name' => $product['nombre'], 'lines' => recipe_list($bd, $company, $code),
        'keys' => ['k0' => $company, 'k1' => $code, 'k2' => SEASON_GENERAL], 'error' => $error]);
    exit;
}

// New payment to a supplier on a credit purchase
if ($route === '/modulo/pagos/nuevo') {
    perm('pagos', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'pagos'));
    $prior = null;
    $error = null;
    $q = ['y' => field($_GET['y'] ?? $_POST['anio'] ?? ''), 't' => field($_GET['t'] ?? $_POST['tipo'] ?? ''), 'n' => field($_GET['n'] ?? $_POST['numero'] ?? '')];
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } elseif (!charge_request_valid(field($_POST['solicitud'] ?? ''))) {
            $error = 'La solicitud de cobro no es válida. Revise el formulario e intente de nuevo.';
            $prior = $_POST;
        } else {
            $r = provpay_save(db_client(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'] ?? 'El pago quedó registrado.';
                redirect('/modulo/pagos/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $prior = $_POST;
        }
    }
    $purchase = $q['t'] !== '' && $q['n'] !== '' ? purchase_doc(db_client(), company_code(db_client()), $q['t'], $q['n'], $q['y']) : null;
    $options = purchase_options(db_client()) + ['accounts' => db_client()->query("SELECT T627Codigo AS codigo, T627Nombre AS nombre FROM T627BANCO WHERE T627Activo = 'S' ORDER BY T627Nombre")->fetchAll()];
    view('purchases/form_provpay', ['u' => $u, 'module' => $module, 'options' => $options, 'purchase' => $purchase, 's' => $purchase ? purchase_balance(db_client(), company_code(db_client()), $purchase) : null, 'q' => $q, 'prior' => $prior, 'error' => $error]);
    exit;
}

// Tables, Schedules and Maintenance: create, edit and delete of a single table. Only an editor writes.
if (extra_enabled('registro') && preg_match('#^/modulo/(tablas|horarios|mantenimiento)/(nuevo|editar|eliminar)$#', $route, $registry_route)) {
    [, $module_id, $registry_action] = $registry_route;
    perm($module_id, $registry_action === 'eliminar' ? 'borrar' : 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === $module_id));
    $registry_keys = array_values(array_filter($_GET + $_POST, static fn($k) => preg_match('/^k[0-9]$/', (string) $k), ARRAY_FILTER_USE_KEY));
    if ($registry_action === 'eliminar') {
        $method === 'POST' || fail(405, 'Método no permitido');
        csrf_valid() || fail(403, 'Sesión caducada');
        $_SESSION['aviso'] = registry_delete(db_client(), $u['usuario'], $module_id, array_map('field', $registry_keys))
            ? 'El registro quedó borrado.' : 'El registro no existe.';
        redirect('/modulo/' . $module_id);
    }
    $edit = $registry_action === 'editar';
    $prior = null;
    $error = null;
    if ($edit) {
        empty(REGISTRY[$module_id]['sin_editar']) || fail(404, 'No encontrado');
        if ($method !== 'POST') {
            $prior = registry_read(db_client(), $module_id, array_map('field', $registry_keys));
            $prior !== null || fail(404, 'No encontrado');
        }
    }
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $r = registry_save(db_client(), $u['usuario'], $module_id, $_POST, !$edit);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = 'El registro quedó guardado.';
                redirect('/modulo/' . $module_id . '/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
        }
        $prior = $_POST;
    }
    view('extras/registry/form_registry', ['u' => $u, 'module' => $module, 'prior' => $prior, 'error' => $error, 'edit' => $edit]);
    exit;
}

// New or edited work order. Only an editor writes.
if (extra_enabled('taller') && $route === '/modulo/ordenes_trabajo/tecnicos') {
    perm('ordenes_trabajo', 'grabar') || fail(403, 'Prohibido');
    if ($method === 'POST') {
        csrf_valid() || fail(403, 'Sesión caducada. Recargue la página.');
        $r = ($_POST['accion'] ?? '') === 'quitar' ? svctech_delete(db_client(), $u['usuario'], field($_POST['nit'] ?? ''))
            : svctech_save(db_client(), $u['usuario'], field($_POST['nit'] ?? ''), field($_POST['porcentaje'] ?? ''), ($_POST['descuenta'] ?? '') === 'S');
        form_keep($route, $r);
        $_SESSION['aviso'] = $r['ok'] ?? $r['error'];
        redirect('/modulo/ordenes_trabajo/tecnicos');
    }
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'ordenes_trabajo'));
    view('extras/service/technicians_page', ['u' => $u, 'module' => $module, 'technicians' => svctech_list(db_client())]);
    exit;
}

if (extra_enabled('taller') && $route === '/modulo/ordenes_trabajo/comisiones') {
    is_admin() || fail(403, 'Prohibido');
    $bd = db_client();
    if ($method === 'POST') {
        csrf_valid() || fail(403, 'Sesión caducada. Recargue la página.');
        $action = field($_POST['accion'] ?? '');
        $id = field($_POST['id'] ?? '');
        $reason = field($_POST['motivo'] ?? '');
        $r = match ($action) {
            'liquidar' => svctech_settle($bd, $u['usuario'], field($_POST['nit'] ?? ''), field($_POST['desde'] ?? ''), field($_POST['hasta'] ?? '')),
            'compensar' => svctech_compensate($bd, $u['usuario'], $id),
            'pago' => svctech_record_payment($bd, $u['usuario'], $id, $reason),
            default => svctech_adjustment_action($bd, $u['usuario'], $id, $action, $reason),
        };
        form_keep($route, $r);
        $_SESSION['aviso'] = $r['ok'] ?? $r['error'];
        redirect('/modulo/ordenes_trabajo/comisiones');
    }
    view('extras/service/commissions_page', ['u' => $u] + svctech_commission_records($bd));
    exit;
}

if (extra_enabled('taller') && ($route === '/modulo/ordenes_trabajo/nuevo' || $route === '/modulo/ordenes_trabajo/editar')) {
    perm('ordenes_trabajo', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'ordenes_trabajo'));
    $company_id = company_code(db_client());
    $number = $route === '/modulo/ordenes_trabajo/editar' ? field($_GET['k1'] ?? $_POST['numero'] ?? '') : null;
    $prior = null;
    $error = null;
    if ($number !== null) {
        $order = svcorder_read(db_client(), $company_id, $number);
        $order !== null || fail(404, 'No encontrado');
        if ($method !== 'POST') {
            svcorder_closed($order) && fail(404, 'La orden está facturada o anulada');
            $prior = [
                'fecha' => $order['T646Fecha'], 'tercero' => $order['T646CodTercero'], 'vendedor' => $order['T646Elaboro'],
                'responsable' => $order['T646Responsable'], 'proyecto' => $order['T646Proyecto'], 'detalle' => $order['T646Detalle'],
                'placa' => $order['T646Placa'], 'marca' => $order['T646Marca'], 'modelo' => $order['T646Modelo'],
                'facturar' => $order['T646Facturar'], 'entregado' => $order['T646InformeEntregado'],
                'concepto' => array_column($order['lineas'], 'T647CodConcepto'), 'cantidad' => array_column($order['lineas'], 'T647Cantidad'),
                'valor' => array_column($order['lineas'], 'T647Valor'), 'descuento' => array_column($order['lineas'], 'T647Descuento'),
                'observacion' => array_column($order['lineas'], 'T647Observacion'),
            ];
            $assigned = svctech_order(db_client(), $number);
            $prior['tecnico'] = $assigned['nit'] ?? '';
            $prior['porcentaje_tecnico'] = $assigned['porcentaje'] ?? '';
        }
    }
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $r = svcorder_save(db_client(), $u['usuario'], $_POST, $number);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = 'La orden quedó guardada.';
                redirect('/modulo/ordenes_trabajo/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
        }
        $prior = $_POST;
    }
    $sellers = doc_options(db_client(), 'T604FACTURA', 'T604Prefijo')['vendedores'];
    // The seller of the order stays selectable after becoming inactive
    if ($number !== null && !in_array($order['T646Elaboro'], array_column($sellers, 'codigo'), true)) {
        $st = db_client()->prepare("SELECT T625Codigo AS codigo, CONCAT(TRIM(T625Nombre), ' (inactivo)') AS nombre FROM T625VENDEDOR WHERE T625Codigo = ?");
        $st->execute([$order['T646Elaboro']]);
        $sellers = [...$sellers, ...$st->fetchAll()];
    }
    $technicians = svctech_list(db_client());
    // The technician of the order stays selectable after leaving the list
    $assigned = $number === null ? null : svctech_order(db_client(), $number);
    if ($assigned !== null && !in_array($assigned['nit'], array_column($technicians, 'nit'), true)) {
        $technicians[] = ['nit' => $assigned['nit'], 'porcentaje' => $assigned['porcentaje'], 'nombre' => $assigned['nit']];
    }
    view('extras/service/form_svcorder', ['technicians' => $technicians, 'u' => $u, 'module' => $module, 'prior' => $prior, 'error' => $error, 'number' => $number, 'sellers' => $sellers]);
    exit;
}

// New inventory entry or exit, or new transfer between warehouses. Only an editor writes.
$movement_routes =['/modulo/inventario/entrada' => 'entrada', '/modulo/inventario/salida' => 'salida', '/modulo/traslados/nuevo' => 'traslado'];
if (isset($movement_routes[$route])) {
    $kind = $movement_routes[$route];
    $module_id = $kind === 'traslado' ? 'traslados' : 'inventario';
    perm($module_id, 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === $module_id));
    $prior = null;
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } else {
            $r = $kind === 'traslado'
                ? transfer_save(db_client(), $u['usuario'], $_POST)
                : movement_save(db_client(), $u['usuario'], $_POST, $kind);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'];
                redirect($kind === 'traslado' ? '/modulo/traslados/ver?' . http_build_query($r['claves']) : '/modulo/inventario');
            }
            $error = $r['error'];
            $prior = $_POST;
        }
    }
    view('inventory/form_movement', ['u' => $u, 'module' => $module, 'kind' => $kind, 'route' => $route, 'options' => movement_options(db_client()), 'prior' => $prior, 'error' => $error]);
    exit;
}

// Client security: users, groups and permissions per module. Client admin only.
if ($route === '/seguridad') {
    is_admin() || fail(403, 'Prohibido');
    $client_id = (int) $u['cliente_id'];
    $perm_modules = perm_modules($modules);
    $security_notice = null;
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $action = field($_POST['accion'] ?? '');
            $groups_post = array_map('intval', (array) ($_POST['grupos'] ?? []));
            $password = is_string($_POST['clave'] ?? null) ? $_POST['clave'] : '';
            if ($action === 'usuario_crear') {
                $error = user_create($client_id, field($_POST['usuario'] ?? ''), field($_POST['nombre'] ?? ''), $password, field($_POST['rol'] ?? ''), $groups_post);
                $security_notice = $error === null ? 'Usuario creado.' : null;
            } elseif ($action === 'usuario_actualizar') {
                $error = user_update($client_id, (int) ($_POST['id'] ?? 0), (int) $u['id'], field($_POST['nombre'] ?? ''), field($_POST['rol'] ?? ''), ($_POST['activo'] ?? '') === '1', $password, $groups_post);
                $security_notice = $error === null ? 'Usuario actualizado.' : null;
            } elseif ($action === 'grupo_crear') {
                $group_name = field($_POST['nombre'] ?? '');
                if ($group_name === '' || text_len($group_name) > 50) {
                    $error = 'Indique el nombre del grupo, de hasta 50 caracteres.';
                } else {
                    try {
                        db()->prepare('INSERT INTO sori_grupos (cliente_id, nombre) VALUES (?, ?)')->execute([$client_id, $group_name]);
                        $security_notice = 'Grupo creado.';
                    } catch (PDOException) {
                        $error = 'Ya existe un grupo con ese nombre.';
                    }
                }
            } elseif ($action === 'grupo_permisos') {
                $group_id = (int) ($_POST['id'] ?? 0);
                if (group_valid($client_id, $group_id)) {
                    db()->beginTransaction();
                    perm_savegroup($group_id, (array) ($_POST['p'] ?? []), $perm_modules);
                    db()->commit();
                    $security_notice = 'Permisos guardados.';
                } else {
                    $error = 'Grupo no encontrado.';
                }
            } elseif ($action === 'grupo_eliminar') {
                $group_id = (int) ($_POST['id'] ?? 0);
                if (group_valid($client_id, $group_id)) {
                    db()->prepare('DELETE FROM sori_grupos WHERE cliente_id = ? AND id = ?')->execute([$client_id, $group_id]);
                    $security_notice = 'Grupo eliminado.';
                } else {
                    $error = 'Grupo no encontrado.';
                }
            } elseif ($action === 'grupos_importar') {
                try {
                    $security_notice = group_import(db_client(), $client_id, $perm_modules) . ' grupos traídos del programa anterior.';
                } catch (Throwable $ex) {
                    error_log('ERROR: [1/2] groups of the previous program not imported');
                    error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
                    $error = 'No se pudieron traer los grupos del programa anterior.';
                }
            }
        }
    }
    form_keep($route, ['error' => $error]);
    $group_edit = isset($_GET['grupo']) && group_valid($client_id, (int) $_GET['grupo']) ? (int) $_GET['grupo'] : null;
    if ($method === 'POST' && ($_POST['accion'] ?? '') === 'grupo_permisos' && $error === null) {
        $group_edit = (int) ($_POST['id'] ?? 0);
    }
    view('core/security_page', ['u' => $u, 'perm_modules' => $perm_modules, 'users' => user_list($client_id), 'groups' => group_list($client_id),
        'group_edit' => $group_edit, 'permissions_edit' => $group_edit ? perm_group($group_edit) : [], 'error' => $error, 'security_notice' => $security_notice]);
    exit;
}

// Query builder: read-only queries built by the user, who can save them and download them as CSV
if ($route === '/consultador') {
    perm('consultador', 'consultar') || fail(403, 'Prohibido');
    $bd_cliente = db_client();
    $client_id = (int) ($u['cliente_id'] ?? 0);
    $schema = query_schema($bd_cliente);
    $definition = ['tablas' => [], 'campos' => [], 'condiciones' => []];
    $result = null;
    $error = null;
    $query_notice = null;
    if ($method === 'GET' && isset($_GET['id'])) {
        $saved = query_savedone($client_id, (int) $_GET['id']);
        $saved !== null || fail(404, 'No encontrado');
        $definition = query_definition((array) json_decode($saved['definicion'], true));
        $_POST = [];
    } elseif ($method === 'POST') {
        $definition = query_formdef($_POST);
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $action = field($_POST['accion'] ?? 'actualizar');
            if ($action === 'eliminar' && perm('consultador', 'borrar')) {
                db()->prepare('DELETE FROM sori_consultas WHERE cliente_id = ? AND id = ?')->execute([$client_id, (int) ($_POST['id'] ?? 0)]);
                redirect('/consultador');
            }
            if ($action === 'guardar') {
                $built = query_build($schema, $definition);
                $error = perm('consultador', 'grabar') ? ($built['error'] ?? query_save($client_id, $u['usuario'], field($_POST['nombre'] ?? ''), $definition)) : 'Solo un editor guarda consultas.';
                $query_notice = $error === null ? 'Consulta guardada.' : null;
            } elseif (in_array($action, ['consultar', 'csv'], true)) {
                $built = query_build($schema, $definition);
                if (isset($built['error'])) {
                    $error = $built['error'];
                } else {
                    $result = query_run($bd_cliente, $built);
                    $error = $result['error'] ?? null;
                    if ($error === null && $action === 'csv') {
                        header('Content-Type: text/csv; charset=utf-8');
                        header('Content-Disposition: attachment; filename="consulta-sori.csv"');
                        header('Cache-Control: no-store');
                        echo query_csv($result['titulos'], $result['filas']);
                        exit;
                    }
                }
            }
        }
    }
    view('core/query_page', ['u' => $u, 'schema' => $schema, 'definition' => $definition, 'result' => $result, 'error' => $error, 'query_notice' => $query_notice,
        'saved_list' => $client_id > 0 ? query_saved($client_id) : []]);
    exit;
}

// Print an invoice: the format and cash register screen (GET) and the printing (POST)
if ($route === '/modulo/facturas/imprimir') {
    $input = $method === 'POST' ? $_POST : $_GET;
    $company_id = company_code(db_client());
    $keys = ['k0' => $company_id, 'k1' => field($input['k1'] ?? ''), 'k2' => field($input['k2'] ?? '')];
    $data = invoice_forprint(db_client(), $company_id, $keys['k1'], $keys['k2']);
    $data !== null || fail(404, 'No encontrado');
    perm('facturas', 'imprimir') || fail(403, 'Prohibido');
    ($data['factura']['T604Impresa'] ?? 'N') !== 'S' || perm('facturas', 'reimprimir') || fail(403, 'Prohibido');
    $cashier = empty($data['pagos_pos']) && ($data['empresa']['T10ManejaRegistradora'] ?? 'N') === 'S';
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $format_name = field($input['formato'] ?? '');
            isset(INVOICE_FORMATS[$format_name]) || fail(404, 'No encontrado');
            $received = $cashier ? money_pos($input['recibido'] ?? '', true) : null;
            {
                $pdo = db_client();
                $pdo->beginTransaction();
                invoice_markprinted($pdo, $u['usuario'], $data['factura']);
                $pdo->commit();
            }
            $target = field($input['destino'] ?? 'pantalla');
            $file_name = 'factura-' . preg_replace('/[^A-Za-z0-9]+/', '-', trim($data['factura']['T604Prefijo']) . '-' . trim($data['factura']['T604NumFactura']));
            if ($target === 'excel') {
                require __DIR__ . '/../app/accounting/report_export.php';
                $excel_rows = invoice_excel_rows($data, $received);
                header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                header('Content-Disposition: attachment; filename="' . $file_name . '.xlsx"');
                header('Cache-Control: no-store');
                $excel_cols = [['Código'], ['Descripción'], ['Cantidad', 'numero'], ['Valor unitario', 'numero'], ['IVA %', 'numero'], ['Total', 'numero']];
                echo report_xlsx(array_column($excel_cols, 0), $excel_rows, $excel_cols);
                exit;
            }
            if ($target === 'word') {
                ob_start();
                require __DIR__ . '/../app/invoices/invoice_print.php';
                $page = (string) ob_get_clean();
                // Word does not load external sheets or scripts: the style goes inline and the bar and scripts are removed
                $page = preg_replace(['#<link[^>]*print\.css[^>]*>#', '#<div class="print-bar">.*?</div>#s', '#<script[^>]*></script>#'],
                    ['<style>' . (string) file_get_contents(__DIR__ . '/resources/print.css') . '</style>', '', ''], $page);
                header('Content-Type: application/msword');
                header('Content-Disposition: attachment; filename="' . $file_name . '.doc"');
                header('Cache-Control: no-store');
                echo $page;
                exit;
            }
            require __DIR__ . '/../app/invoices/invoice_print.php';
            exit;
        }
    }
    view('invoices/invoice_cashier', ['u' => $u, 'module' => current(array_filter($modules, static fn($x) => $x['id'] === 'facturas')), 'data' => $data, 'keys' => $keys, 'cashier' => $cashier, 'error' => $error]);
    exit;
}

if ($route === '/modulo/presupuesto/asignar') {
    perm('presupuesto', 'grabar') || fail(403, 'Prohibido');
    require __DIR__ . '/../app/accounting/budget.php';
    $input = $method === 'POST' ? $_POST : $_GET;
    $year = field($input['anio'] ?? date('Y'));
    $account = field($input['cuenta'] ?? '');
    $error = null;
    $account_row = null;
    $value = '';
    $bd = db_client();
    if (!preg_match('/^\d{4}$/D', $year) || text_len($account) > 20) {
        $error = 'Indique un ejercicio y una cuenta válidos.';
    } elseif ($account !== '') {
        $account_row = budget_account($bd, company_code($bd), $year, $account);
        if ($account_row === null) {
            $error = 'La cuenta de movimiento no existe en ese ejercicio.';
        } else {
            $value = field($input['valor'] ?? $account_row['T100Presupuesto']);
        }
    }
    if ($method === 'POST' && $error === null) {
        $error = csrf_valid() ? budget_save($bd, $u['usuario'], $year, $account, $value) : 'Sesión caducada. Intente de nuevo.';
        if ($error === null) {
            $_SESSION['aviso'] = 'Presupuesto guardado.';
            redirect('/modulo/presupuesto/asignar?' . http_build_query(['anio' => $year, 'cuenta' => $account]));
        }
    }
    view('accounting/form_budget', compact('year', 'account', 'error', 'account_row', 'value'));
    exit;
}

// Issue a prepaid voucher
if ($route === '/modulo/bonos/nuevo') {
    perm('bonos', 'grabar') || fail(403, 'Prohibido');
    require_once __DIR__ . '/../app/accounting/accounting.php';
    require_once __DIR__ . '/../app/recaudos/recaudo.php';
    $bd = db_client();
    $prior = $method === 'POST' ? $_POST : [];
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } elseif (!charge_request_valid(field($prior['solicitud'] ?? ''))) {
            $error = 'La solicitud de cobro no es válida. Revise el formulario e intente de nuevo.';
        } else {
            $result = bonus_issue($bd, $u['usuario'], $prior);
            if (isset($result['claves'])) {
                redirect('/modulo/bonos/ver?' . http_build_query($result['claves']));
            }
            $error = $result['error'];
        }
    }
    view('bonos/form_issue', ['prior' => $prior, 'error' => $error, 'types' => recaudo_types($bd, company_code($bd))]);
    exit;
}

// Direct treasury collection
if ($route === '/modulo/recaudos/nuevo') {
    perm('recaudos', 'grabar') || fail(403, 'Prohibido');
    require_once __DIR__ . '/../app/accounting/accounting.php';
    require __DIR__ . '/../app/recaudos/recaudo.php';
    $bd = db_client();
    $company = company_code($bd);
    $prior = $method === 'POST' ? $_POST : [];
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } elseif (!charge_request_valid(field($prior['solicitud'] ?? ''))) {
            $error = 'La solicitud de cobro no es válida. Revise el formulario e intente de nuevo.';
        } else {
            $result = recaudo_save($bd, $u['usuario'], $prior);
            if (isset($result['claves'])) {
                redirect('/modulo/recaudos/ver?' . http_build_query($result['claves']));
            }
            $error = $result['error'];
        }
    }
    $date = expense_date(field($prior['fecha'] ?? ''));
    view('recaudos/form_direct', ['prior' => $prior, 'error' => $error, 'types' => recaudo_types($bd, $company),
        'concepts' => recaudo_concepts($bd, $company, $date?->format('Y') ?? date('Y'))]);
    exit;
}

// New price request
if ($route === '/modulo/solicitudes/nuevo') {
    perm('solicitudes', 'grabar') || fail(403, 'Prohibido');
    $error = null;
    $prior = [];
    if ($method === 'POST') {
        $prior = $_POST;
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $result = price_request_save(db_client(), $u['usuario'], $prior);
            if (isset($result['claves'])) {
                redirect('/modulo/solicitudes/ver?' . http_build_query($result['claves']));
            }
            $error = $result['error'];
        }
    }
    view('purchases/form_pricerequest', ['prior' => $prior, 'error' => $error]);
    exit;
}

// New purchase or supplier order
if ($route === '/modulo/compras/nuevo' || $route === '/modulo/pedidos/nuevo') {
    $order_doc = $route === '/modulo/pedidos/nuevo';
    $module_id = $order_doc ? 'pedidos' : 'compras';
    require __DIR__ . '/../app/orders/order.php';
    perm($module_id, 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === $module_id));
    $prior = null;
    $error = null;
    if (!$order_doc && $method === 'GET' && isset($_GET['solicitud'], $_GET['anio'])) {
        perm('solicitudes') || fail(403, 'Prohibido');
        $bd = db_client();
        $request = price_request_header($bd, company_code($bd), field($_GET['anio']), field($_GET['solicitud']));
        if ($request === null) {
            fail(404, 'Solicitud no encontrada.');
        }
        if (price_request_linked($bd, $request)) {
            fail(409, 'La solicitud ya está vinculada a una compra.');
        }
        $slot = field($_GET['opcion'] ?? '0');
        if (!isset(price_request_suppliers($request)[$slot])) {
            fail(422, 'Elija uno de los proveedores de la solicitud.');
        }
        $prior = price_request_purchase_values($bd, $request, $slot);
    } elseif (!$order_doc && $method === 'GET' && isset($_GET['pedido'], $_GET['anio'])) {
        perm('pedidos') || fail(403, 'Prohibido');
        $prior = order_purchasevalues(db_client(), field($_GET['anio']), field($_GET['pedido']));
        if ($prior === null) {
            fail(404, 'No encontrado');
        }
    }
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } elseif (!$order_doc && ($_POST['compra_completa'] ?? '') !== '1') {
            $error = 'La compra llegó incompleta. No se guardó. Vuelva a cargar el formulario.';
            $prior = $_POST;
        } else {
            if (!$order_doc && field($_POST['solicitud'] ?? '') !== '') {
                perm('solicitudes') || fail(403, 'Prohibido');
            }
            $r = $order_doc ? order_save(db_client(), $u['usuario'], $_POST) : purchase_save(db_client(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                if (!empty($r['aviso'])) {
                    $_SESSION['aviso'] = $r['aviso'];
                }
                redirect('/modulo/' . $module_id . '/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $prior = $_POST;
        }
    }
    $order_filters = [];
    $order_results = null;
    if (!$order_doc && $method === 'GET' && isset($_GET['buscar_pedido'])) {
        perm('pedidos') || fail(403, 'Prohibido');
        foreach (['numero', 'proveedor', 'fecha', 'concepto'] as $clave) {
            $order_filters[$clave] = field($_GET[$clave] ?? '');
        }
        $order_results = order_search(db_client(), $order_filters);
    }
    view('purchases/form_purchase', ['u' => $u, 'module' => $module, 'options' => purchase_options(db_client()),
        'prior' => $prior, 'error' => $error, 'order_doc' => $order_doc,
        'order_filters' => $order_filters, 'order_results' => $order_results]);
    exit;
}

// New return of goods to a supplier
if ($route === '/modulo/compras/devolucion') {
    perm('compras', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'compras'));
    $prior = null;
    $error = null;
    $q = ['t' => field($_GET['t'] ?? $_GET['k2'] ?? $_POST['tipo'] ?? ''),
        'n' => field($_GET['n'] ?? $_GET['k3'] ?? $_POST['numero'] ?? ''),
        'anio' => field($_GET['anio'] ?? $_GET['k1'] ?? $_POST['anio'] ?? '')];
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } elseif (!charge_request_valid(field($_POST['solicitud'] ?? ''))) {
            $error = 'La solicitud de devolución no es válida. Revise el formulario e intente de nuevo.';
            $prior = $_POST;
        } else {
            $r = debitnote_save(db_client(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'] ?? 'La devolución quedó registrada.';
                redirect('/modulo/compras/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $prior = $_POST;
        }
    }
    $purchase = $q['t'] !== '' && $q['n'] !== '' ? purchase_doc(db_client(), company_code(db_client()), $q['t'], $q['n'], $q['anio']) : null;
    $lines = $purchase ? debitnote_lines(db_client(), company_code(db_client()), $purchase) : [];
    view('purchases/form_debitnote', ['u' => $u, 'module' => $module, 'options' => purchase_options(db_client()), 'purchase' => $purchase, 'lines' => $lines, 'q' => $q, 'prior' => $prior, 'error' => $error]);
    exit;
}

// New customer return on a sales invoice
if ($route === '/modulo/facturas/devolucion') {
    perm('facturas', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'facturas'));
    $prior = null;
    $error = null;
    $q = ['p' => field($_GET['p'] ?? $_POST['prefijo'] ?? ''), 'n' => field($_GET['n'] ?? $_POST['numero'] ?? '')];
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $prior = $_POST;
        } elseif (!charge_request_valid(field($_POST['solicitud'] ?? ''))) {
            $error = 'La solicitud de devolución no es válida. Revise el formulario e intente de nuevo.';
            $prior = $_POST;
        } else {
            $r = creditnote_save(db_client(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'] ?? 'La devolución quedó registrada.';
                redirect('/modulo/facturas/ver?' . http_build_query(['k0' => company_code(db_client()), 'k1' => $q['p'], 'k2' => $q['n']]));
            }
            $error = $r['error'];
            $prior = $_POST;
        }
    }
    $invoice = $q['p'] !== '' && $q['n'] !== '' ? payment_invoice(db_client(), company_code(db_client()), $q['p'], $q['n']) : null;
    $lines = $invoice ? creditnote_lines(db_client(), company_code(db_client()), $q['p'], $q['n']) : [];
    view('invoices/form_creditnote', [
        'u' => $u, 'module' => $module, 'options' => doc_options(db_client(), 'T604FACTURA', 'T604Prefijo'),
        'invoice' => $invoice, 'lines' => $lines, 'q' => $q, 'prior' => $prior, 'error' => $error,
        'keep_balance' => $invoice && $invoice['credito'] !== 'S' && empty($invoice['paga_bono'])
            && creditnote_balance_code(db_client(), company_code(db_client()), trim((string) $invoice['tercero'])) !== null,
    ]);
    exit;
}

// Cancel an invoice. The response is always a page with a notice: the invoice, or the list if the token failed.
if ($route === '/modulo/facturas/anular' && $method === 'POST') {
    perm('facturas', 'anular') || fail(403, 'Prohibido');
    if (!csrf_valid()) {
        $_SESSION['aviso'] = 'Sesión caducada. Intente de nuevo.';
        redirect('/modulo/facturas');
    }
    $r = invoice_cancel(db_client(), $u['usuario'], $_POST);
    $_SESSION['aviso'] = $r['aviso'] ?? $r['error'];
    if (isset($r['claves'])) {
        redirect('/modulo/facturas/ver?' . http_build_query($r['claves']));
    }
    // A failed attempt goes back to the invoice if it exists, and to the list if it does not exist
    $keys = ['k0' => company_code(db_client()), 'k1' => field($_POST['k1'] ?? ''), 'k2' => field($_POST['k2'] ?? '')];
    $st = db_client()->prepare('SELECT COUNT(*) FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?');
    $st->execute([$keys['k0'], $keys['k1'], $keys['k2']]);
    redirect((int) $st->fetchColumn() ? '/modulo/facturas/ver?' . http_build_query($keys) : '/modulo/facturas');
}

// Send an invoice to the electronic invoicing provider (connectors/, installed next to app and public)
if ($route === '/modulo/facturas/enviar' && $method === 'POST') {
    perm('facturas', 'grabar') || fail(403, 'Prohibido');
    if (!csrf_valid()) {
        $_SESSION['aviso'] = 'Sesión caducada. Intente de nuevo.';
        redirect('/modulo/facturas');
    }
    foreach (['contract', 'payload', 'send'] as $connector_file) {
        require_once __DIR__ . '/../connectors/' . $connector_file . '.php';
    }
    connector_enabled() || fail(404, 'No encontrado');
    $r = connector_invoice_send(db_client(), $u['usuario'], $_POST);
    $_SESSION['aviso'] = $r['aviso'] ?? $r['error'];
    redirect('/modulo/facturas/ver?' . http_build_query(['k0' => company_code(db_client()), 'k1' => field($_POST['k1'] ?? ''), 'k2' => field($_POST['k2'] ?? '')]));
}

if ($route === '/modulo/cotizaciones/eliminar' && $method === 'POST') {
    perm('cotizaciones', 'borrar') || fail(403, 'Prohibido');
    $_SESSION['aviso'] = csrf_valid()
        ? quote_delete(db_client(), $u['usuario'], $_POST)
        : 'Sesión caducada. Intente de nuevo.';
    redirect('/modulo/cotizaciones');
}

// Return goods of a delivery note: form with the open quantity of each line
if ($route === '/modulo/remisiones/devolucion') {
    perm('remisiones', 'grabar') || fail(403, 'Prohibido');
    $module = current(array_filter($modules, static fn($x) => $x['id'] === 'remisiones'));
    $bd = db_client();
    $number = field($_GET['k1'] ?? $_POST['k1'] ?? '');
    $note = remission_read($bd, company_code($bd), $number);
    ($note !== null && $note['Anulada'] !== 'S') || fail(404, 'No encontrado');
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valid()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $r = remission_return($bd, $u['usuario'], $number, $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'];
                redirect('/modulo/remisiones/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
        }
    }
    view('remission/form_return', ['u' => $u, 'module' => $module, 'note' => $note, 'error' => $error]);
    exit;
}

// Cancel a purchase or a quote. The response is always a page with a notice: the document, or the list if it does not exist.
$cancel_routes = ['/modulo/compras/anular' => ['purchase_cancel', 'compras'], '/modulo/cotizaciones/anular' => ['quote_cancel', 'cotizaciones'], '/modulo/remisiones/anular' => ['remission_cancel', 'remisiones']];
if (extra_enabled('taller')) {
    $cancel_routes['/modulo/ordenes_trabajo/anular'] = ['svcorder_cancel', 'ordenes_trabajo'];
}
$money_cancel = ['cobros' => ['payment_cancel', 'payments/payment'], 'pagos' => ['provpay_cancel', 'purchases/provider_payment'],
    'recaudos' => ['recaudo_cancel', 'recaudos/recaudo'], 'bonos' => ['bonus_cancel', 'bonos/bono']];
foreach ($money_cancel as $money_module => [$money_function, $money_file]) {
    $cancel_routes["/modulo/$money_module/anular"] = [$money_function, $money_module];
    if ($route === "/modulo/$money_module/anular") {
        require_once __DIR__ . '/../app/expenses/expense.php';
        require_once __DIR__ . "/../app/$money_file.php";
    }
}
if (isset($cancel_routes[$route]) && $method === 'POST') {
    perm($cancel_routes[$route][1], 'anular') || fail(403, 'Prohibido');
    [$cancel_fn, $cancel_module] = $cancel_routes[$route];
    if (!csrf_valid()) {
        $_SESSION['aviso'] = 'Sesión caducada. Intente de nuevo.';
        redirect('/modulo/' . $cancel_module);
    }
    $r = $cancel_fn(db_client(), $u['usuario'], $_POST);
    $_SESSION['aviso'] = $r['aviso'] ?? $r['error'];
    if (!empty($r['falta'])) {
        redirect('/modulo/' . $cancel_module);
    }
    $keys = $r['claves'] ?? ['k0' => company_code(db_client()), 'k1' => field($_POST['k1'] ?? ''), 'k2' => field($_POST['k2'] ?? ''), 'k3' => field($_POST['k3'] ?? '')]
        + (isset($_POST['k4']) ? ['k4' => field($_POST['k4'])] : []);
    redirect('/modulo/' . $cancel_module . '/ver?' . http_build_query($keys));
}

if (preg_match('#^/modulo/([a-z_]+)(/ver)?$#', $route, $m)) {
    perm($m[1], 'consultar') || fail(403, 'Prohibido');
    $screens = require __DIR__ . '/../app/core/screens.php';
    foreach ($modules as $module) {
        if ($module['id'] !== $m[1]) {
            continue;
        }
        $screen = $screens[$module['id']] ?? null;
        $screen !== null || fail(404, 'No encontrado');
        if (isset($m[2])) {
            // Detail needs the record key, so a module without a key has no detail
            $screen['pk'] ?? fail(404, 'No encontrado');
            $resolution = null;
            $error = null;
            if ($module['id'] === 'resoluciones' && perm('resoluciones', 'grabar')) {
                $prefix = field($_GET['k0'] ?? '');
                $resolution = resolution_read(db_client(), $prefix, field($_GET['r'] ?? '')) ?? [];
                $resolution['actual'] = $resolution['T704Resolucion'] ?? '';
                if ($method === 'POST') {
                    $r = csrf_valid() ? resolution_save(db_client(), $u['usuario'], $prefix, $_POST) : ['error' => 'Sesión caducada. Intente de nuevo.'];
                    if (isset($r['ok'])) {
                        $_SESSION['aviso'] = 'La resolución quedó guardada.';
                        redirect('/modulo/resoluciones/ver?' . http_build_query(['k0' => $prefix]));
                    }
                    $error = $r['error'];
                    $resolution = $_POST;
                }
            }
            view('core/detail', ['u' => $u, 'module' => $module, 'screen' => $screen, 'resolution' => $resolution, 'error' => $error]);
        } else {
            view('core/list', ['u' => $u, 'module' => $module, 'screen' => $screen]);
        }
        exit;
    }
}

fail(404, 'No encontrado');
