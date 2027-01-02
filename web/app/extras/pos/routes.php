<?php
// POS routes: screen, setup, shift opening and closing, sale, item search, receipt and closing report.
// FILE: app/extras/pos/routes.php
declare(strict_types=1);

perm('pos', 'consultar') || fail(403, 'Prohibido');
$bd = db_client();
$module = current(array_filter($modules, static fn($x) => $x['id'] === 'pos'));
$writes = perm('pos', 'grabar');
$post = $method === 'POST';
$cashier = (string) $u['usuario'];
if ($post) {
    $writes || fail(403, 'Prohibido');
    csrf_valid() || fail(403, 'Sesión caducada. Recargue la página.');
}
$notice = static function (string $text): void {
    $_SESSION['aviso'] = $text;
};

require_once __DIR__ . '/tables.php';

// The saved order of a table, for the screen to load it
if ($route === '/pos/mesa' && $method === 'GET') {
    $writes || fail(403, 'Prohibido');
    $order = pos_table_order($bd, field($_GET['m'] ?? ''));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($order === null ? ['version' => 'v0', 'ocupada' => false, 'lineas' => [], 'cliente' => '', 'vendedor' => '']
        : ['version' => 'v' . $order['Version'], 'ocupada' => (bool) $order['Abierto'], 'lineas' => json_decode($order['Lineas'], true), 'cliente' => $order['Cliente'], 'vendedor' => $order['Vendedor']], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($route === '/pos/buscar' && $method === 'GET') {
    $options = doc_line_options($bd);
    $q = field($_GET['q'] ?? '');
    // Another price list only for who may choose it on an invoice, or for a product saved with it on the table being opened
    $order = field($_GET['mesa'] ?? '') === '' ? null : pos_table_order($bd, field($_GET['mesa']));
    $list = pos_line_list($q, field($_GET['lista'] ?? ''), $order === null ? [] : (json_decode($order['Lineas'], true) ?: []), $options['lista_predeterminada']);
    if (!in_array($list, array_column($options['listas'], 'codigo'), true)) {
        $list = $options['lista_predeterminada'];
    }
    $found = find_items($bd, $q, $list, $options['bodega_predeterminada']);
    // A code or barcode match is found in any category; the category only narrows the name suggestions
    $exact = array_values(array_filter($found, static fn($x) => $x['coincide_barra'] || $x['codigo'] === $q));
    $category = field($_GET['cat'] ?? '');
    if (!$exact && $category !== '') {
        $found = find_items($bd, $q, $list, $options['bodega_predeterminada'], $category);
    }
    $free = static function (array $item) use ($bd, $options): array {
        if ($item['existencia'] !== null) {
            $item['existencia'] = round($item['existencia'] - layaway_reserved($bd, company_code($bd), $item['codigo'], $options['bodega_predeterminada']), 2);
        }
        // The screen lets the price or the discount be typed only if the product and the user's group allow it
        $item['producto_precio_libre'] = $item['precio_libre'];
        $item['producto_descuento_libre'] = $item['descuento_libre'];
        $item['precio_libre'] = $item['precio_libre'] && perm('pos', 'precio');
        $item['descuento_libre'] = $item['descuento_libre'] && perm('pos', 'descuento');
        return $item;
    };
    $exact = array_map($free, $exact);
    $found = array_map($free, $found);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['item' => $exact[0] ?? null, 'sugeridos' => $exact ? [] : array_slice($found, 0, 8)], JSON_UNESCAPED_UNICODE);
    exit;
}

// Receipt logo, shown on the receipt and on the screen where the administrator loads it
if ($route === '/pos/logo' && $method === 'GET') {
    $logo = pos_logo_get((int) $u['cliente_id']);
    $logo !== null || fail(404, 'No encontrado');
    header('Content-Type: ' . $logo['tipo']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=60');
    echo $logo['datos'];
    exit;
}

// The customer of the sale: the name of the exact document typed, and suggestions while typing
if ($route === '/pos/cliente' && $method === 'GET') {
    $writes || fail(403, 'Prohibido');
    $q = field($_GET['q'] ?? '');
    $st = $bd->prepare('SELECT ' . contact_name('t') . ' FROM T12TERCERO t WHERE t.T12CodEmpresa = ? AND t.T12Nit = ?');
    $st->execute([company_code($bd), $q]);
    $name = $st->fetchColumn();
    $found = $q !== '' && text_len($q) <= 60 ? find_contacts($bd, $q) : [];
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['nombre' => $name === false ? null : $name, 'sugeridos' => $found], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($route === '/pos/tirilla' && $method === 'GET') {
    $company_id = company_code($bd);
    $prefix = field($_GET['k1'] ?? '');
    $number = field($_GET['k2'] ?? '');
    $payments = pos_payments($bd, $prefix, $number);
    $data = $payments ? invoice_forprint($bd, $company_id, $prefix, $number) : null;
    $data !== null || fail(404, 'No encontrado');
    $title = 'Tirilla POS ' . $prefix . '-' . $number;
    $kind = 'venta';
    $tip = pos_tip_of($bd, $prefix, $number);
    $mail_on = connector_mail_config() !== null && perm('pos', 'imprimir');
    require __DIR__ . '/receipt.php';
    exit;
}

// Closing report of a shift, or the X cut: the same report of the open shift, without closing it
if (($route === '/pos/acta' || $route === '/pos/corte') && $method === 'GET') {
    $kind = $route === '/pos/corte' ? 'corte' : 'acta';
    $shift = $kind === 'corte' ? pos_shift_current($bd, $cashier) : pos_shift_get($bd, field($_GET['turno'] ?? ''));
    $shift !== null && ($kind === 'corte' || $shift['Estado'] === 'C') || fail(404, 'No encontrado');
    $company = $bd->query('SELECT * FROM T10EMPRESA ORDER BY T10CodEmpresa LIMIT 1')->fetch() ?: [];
    $totals = pos_shift_totals($bd, (string) $shift['Numero']);
    $moves = pos_shift_moves($bd, (string) $shift['Numero']);
    $returned = pos_shift_returned($bd, $shift);
    $layaway_money = pos_shift_layaway($bd, (string) $shift['Numero']);
    $tip_money = pos_shift_tips($bd, (string) $shift['Numero']);
    // A shift closed before returns were subtracted does not list them
    if ($kind === 'acta' && abs((float) $shift['Base'] + ($totals['fuentes']['contado'] ?? 0.0) - $returned + $moves['E'] - $moves['S'] + $layaway_money['contado'] + $tip_money['contado'] - (float) $shift['Esperado']) > 0.01) {
        $returned = 0.0;
    }
    $expected = $kind === 'corte' ? pos_shift_expected($bd, $shift) : (float) $shift['Esperado'];
    $title = ($kind === 'corte' ? 'Corte X turno ' : 'Acta de cierre turno ') . $shift['Numero'];
    require __DIR__ . '/receipt.php';
    exit;
}

// Printed voucher or cash count
if (($route === '/pos/vale' || $route === '/pos/arqueo') && $method === 'GET') {
    $kind = $route === '/pos/vale' ? 'vale' : 'arqueo';
    $record = $kind === 'vale' ? pos_vale_get($bd, field($_GET['numero'] ?? '')) : pos_arqueo_get($bd, field($_GET['numero'] ?? ''));
    $record !== null || fail(404, 'No encontrado');
    $company = $bd->query('SELECT * FROM T10EMPRESA ORDER BY T10CodEmpresa LIMIT 1')->fetch() ?: [];
    $title = ($kind === 'vale' ? 'Vale ' : 'Arqueo ') . $record['Numero'];
    require __DIR__ . '/receipt.php';
    exit;
}

if ($route === '/pos/apartados' && $method === 'GET') {
    view('extras/pos/layaways', ['u' => $u, 'module' => $module, 'writes' => $writes, 'shift' => pos_shift_current($bd, $cashier), 'rows' => pos_layaway_list($bd)]);
    exit;
}

if ($route === '/pos/apartado' && $method === 'GET') {
    $record = pos_layaway_get($bd, field($_GET['numero'] ?? ''));
    $record !== null || fail(404, 'No encontrado');
    $company = $bd->query('SELECT * FROM T10EMPRESA ORDER BY T10CodEmpresa LIMIT 1')->fetch() ?: [];
    $kind = 'apartado';
    $title = 'Apartado ' . $record['Numero'];
    require __DIR__ . '/receipt.php';
    exit;
}

if ($route === '/pos/vales' && $method === 'GET') {
    $shift = pos_shift_current($bd, $cashier);
    $shift !== null || redirect('/modulo/pos');
    view('extras/pos/vouchers', ['u' => $u, 'module' => $module, 'writes' => $writes, 'shift' => $shift,
        'expected' => pos_shift_expected($bd, $shift), 'vales' => pos_vales($bd, (string) $shift['Numero'])]);
    exit;
}

if ($route === '/pos/cierres' && $method === 'GET') {
    view('extras/pos/history', ['u' => $u, 'module' => $module] + pos_history($bd));
    exit;
}

if ($route === '/pos/categorias' && $method === 'GET') {
    $bulk_category = field($_GET['cat'] ?? '');
    $preview = $bulk_category !== '' && field($_GET['texto'] ?? '') !== '' ? pos_bulk_preview($bd, $bulk_category, field($_GET['texto'])) : null;
    view('extras/pos/categories', ['u' => $u, 'module' => $module, 'writes' => $writes, 'categories' => pos_categories($bd), 'preview' => $preview,
        'bulk_category' => $bulk_category, 'bulk_text' => field($_GET['texto'] ?? '')]);
    exit;
}

if ($post) {
    $charge_request = field($_POST['solicitud'] ?? '');
    if (in_array($route, ['/pos/vender', '/pos/apartar', '/pos/abonar', '/pos/vale', '/pos/abrir', '/pos/arqueo'], true)
        && !charge_request_valid($charge_request)) {
        fail(400, 'La solicitud de cobro no es válida. Abra el formulario de nuevo.');
    }
    switch ($route) {
        case '/pos/categorias':
            $action = field($_POST['accion'] ?? '');
            $category = field($_POST['categoria'] ?? '');
            !in_array($action, ['vaciar', 'borrar'], true) || perm('pos', 'borrar') || fail(403, 'Prohibido');
            $r = match ($action) {
                'crear' => pos_category_create($bd, $cashier, field($_POST['nombre'] ?? '')),
                'vaciar' => pos_category_clear($bd, $cashier, $category, false),
                'borrar' => pos_category_clear($bd, $cashier, $category, true),
                'asignar' => pos_category_assign($bd, $cashier, $category, field($_POST['producto'] ?? '')),
                'masiva' => pos_bulk_assign($bd, $cashier, $category, field($_POST['texto'] ?? '')),
                default => ['error' => 'Acción no válida.'],
            };
            $notice(isset($r['error']) ? $r['error'] : ($action === 'masiva' ? $r['ok'] . ' producto(s) asignados.' : 'Listo.'));
            form_keep($route, $r);
            redirect('/pos/categorias');
        case '/pos/logo':
            is_admin() || fail(403, 'Prohibido');
            if (($_POST['accion'] ?? '') === 'quitar') {
                db()->prepare('DELETE FROM sori_logos WHERE cliente_id = ?')->execute([(int) $u['cliente_id']]);
                $notice('Logo quitado.');
            } else {
                $error = pos_logo_save((int) $u['cliente_id'], (array) ($_FILES['logo'] ?? []));
                $notice($error ?? 'Logo guardado.');
            }
            break;
        case '/pos/correo':
            perm('pos', 'imprimir') || fail(403, 'Prohibido');
            $mail = connector_mail_config();
            $sale_prefix = field($_POST['k1'] ?? '');
            $sale_number = field($_POST['k2'] ?? '');
            $to = trim(field($_POST['correo'] ?? ''));
            $error = $mail === null ? 'El envío por correo no está configurado.' : pos_mail_send($bd, $mail, $sale_prefix, $sale_number, $to, (int) $u['cliente_id']);
            $notice($error ?? 'Tirilla enviada a ' . $to . '.');
            redirect('/pos/tirilla?' . http_build_query(['k1' => $sale_prefix, 'k2' => $sale_number, 'correo' => '1']));
        case '/pos/config':
            // The first setup is open to the cashier; changing it is for the administrator
            pos_config($bd) === null || is_admin() || fail(403, 'Prohibido');
            $error = pos_config_save($bd, field($_POST['prefijo'] ?? ''), field($_POST['tercero'] ?? ''));
            form_keep($route, ['error' => $error]);
            $notice($error ?? 'Configuración guardada.' . (posting_setup($bd, company_code($bd), date('Y'), '0', field($_POST['prefijo'] ?? '')) ? ''
                : ' Las ventas quedarán sin asiento: el prefijo no tiene configuración contable.'));
            break;
        case '/pos/propina':
            is_admin() || fail(403, 'Prohibido');
            $error = pos_tip_account_save($bd, field($_POST['cuenta'] ?? ''));
            $notice($error ?? 'Propina guardada.');
            break;
        case '/pos/abrir':
            $r = pos_shift_open($bd, $cashier, field($_POST['base'] ?? ''), $charge_request);
            form_keep($route, $r);
            $notice(isset($r['ok']) ? 'Turno ' . $r['ok'] . ' abierto.' : $r['error']);
            break;
        case '/pos/mesa':
            $table = field($_POST['mesa'] ?? '');
            $action = field($_POST['accion'] ?? '');
            $kitchen = $action === 'cocina';
            $lines = pos_table_lines($bd, is_string($_POST['lineas'] ?? null) ? $_POST['lineas'] : '');
            $customer = field($_POST['tercero'] ?? '');
            $seller = field($_POST['vendedor'] ?? '');
            $r = $lines === null || text_len($customer) > 15 || text_len($seller) > 10 ? ['error' => 'El pedido no es válido.']
                : pos_table_save($bd, $cashier, $table, pos_table_version(field($_POST['version'] ?? '')), $lines, $customer, $seller, $kitchen);
            $bill = $action === 'cuenta';
            if (isset($r['ok']) && ($bill ? $lines : $r['comanda'])) {
                pos_table_print(pos_tables($bd)[$table]['nombre'] ?? 'Mesa', $cashier, $bill ? $lines : $r['comanda'], $bill);
                exit;
            }
            if (isset($r['error'])) {
                $_SESSION['pos_rechazo'] = true;
            }
            $notice($r['error'] ?? ($kitchen ? 'No hay nada nuevo para la cocina.' : 'Pedido guardado.'));
            break;
        case '/pos/vender':
            $items = [];
            foreach ((array) ($_POST['articulo'] ?? []) as $i => $code) {
                $items[] = [$code, ((array) ($_POST['cantidad'] ?? []))[$i] ?? '', ((array) ($_POST['valor'] ?? []))[$i] ?? '',
                    ((array) ($_POST['descuento'] ?? []))[$i] ?? '', ((array) ($_POST['lista'] ?? []))[$i] ?? ''];
            }
            $payments = [];
            foreach ((array) ($_POST['fuente'] ?? []) as $i => $source) {
                $payments[] = [$source, ((array) ($_POST['valor_pago'] ?? []))[$i] ?? ''];
            }
            $r = pos_sale($bd, $cashier, $items, $payments, field($_POST['recibido'] ?? ''), field($_POST['tercero'] ?? ''), field($_POST['vendedor'] ?? ''), field($_POST['plazo'] ?? ''),
                field($_POST['bono'] ?? ''), field($_POST['valor_bono'] ?? ''),
                field($_POST['mesa'] ?? ''), pos_table_version(field($_POST['mesa_version'] ?? '')),
                field($_POST['propina'] ?? ''), field($_POST['propina_fuente'] ?? ''), $charge_request);
            if (isset($r['ok'])) {
                // The receipt screen shows the notice above the paper
                empty($r['aviso']) || $notice($r['aviso']);
                redirect('/pos/tirilla?' . http_build_query(['k1' => $r['ok']['prefijo'], 'k2' => $r['ok']['numero']]));
            }
            $notice($r['error']);
            // The screen puts the rejected cart back
            $_SESSION['pos_rechazo'] = true;
            break;
        case '/pos/apartar':
            $items = [];
            foreach ((array) ($_POST['articulo'] ?? []) as $i => $code) {
                $items[] = [$code, ((array) ($_POST['cantidad'] ?? []))[$i] ?? '', ((array) ($_POST['valor'] ?? []))[$i] ?? '',
                    ((array) ($_POST['descuento'] ?? []))[$i] ?? '', ((array) ($_POST['lista'] ?? []))[$i] ?? ''];
            }
            $r = pos_layaway_create($bd, $cashier, $items, field($_POST['tercero'] ?? ''), field($_POST['vendedor'] ?? ''),
                field($_POST['abono_fuente'] ?? ''), field($_POST['abono'] ?? ''), $charge_request);
            if (isset($r['ok'])) {
                redirect('/pos/apartado?numero=' . urlencode($r['ok']));
            }
            $notice($r['error']);
            $_SESSION['pos_rechazo'] = true;
            break;
        case '/pos/abonar':
            $r = pos_layaway_pay($bd, $cashier, field($_POST['numero'] ?? ''), field($_POST['fuente'] ?? ''), field($_POST['valor'] ?? ''), $charge_request);
            if (isset($r['ok'])) {
                redirect('/pos/apartado?numero=' . urlencode($r['ok']));
            }
            form_keep($route, $r);
            $notice($r['error']);
            redirect('/pos/apartados');
        case '/pos/apartado-facturar':
            $r = pos_layaway_finish($bd, $cashier, field($_POST['numero'] ?? ''));
            if (isset($r['ok'])) {
                empty($r['aviso']) || $notice($r['aviso']);
                redirect('/pos/tirilla?' . http_build_query(['k1' => $r['ok']['prefijo'], 'k2' => $r['ok']['numero']]));
            }
            $notice($r['error']);
            redirect('/pos/apartados');
        case '/pos/apartado-anular':
            perm('pos', 'anular') || fail(403, 'Prohibido');
            $r = pos_layaway_cancel($bd, $cashier, field($_POST['numero'] ?? ''));
            $notice(isset($r['ok']) ? 'Apartado ' . $r['ok'] . ' anulado: entregue al cliente lo abonado.' : $r['error']);
            redirect('/pos/apartados');
        case '/pos/vale':
            $r = pos_vale_save($bd, $cashier, field($_POST['tipo'] ?? ''), field($_POST['persona'] ?? ''), field($_POST['motivo'] ?? ''), field($_POST['valor'] ?? ''), $charge_request, field($_POST['turno'] ?? ''));
            if (isset($r['ok'])) {
                redirect('/pos/vale?numero=' . urlencode($r['ok']));
            }
            form_keep($route, $r);
            $notice($r['error']);
            redirect('/pos/vales');
        case '/pos/vale-anular':
            perm('pos', 'anular') || fail(403, 'Prohibido');
            $r = pos_vale_annul($bd, $cashier, field($_POST['numero'] ?? ''));
            $notice(isset($r['ok']) ? 'Vale ' . $r['ok'] . ' anulado.' : $r['error']);
            redirect('/pos/vales');
        case '/pos/arqueo':
            $r = pos_arqueo_save($bd, $cashier, (array) ($_POST['conteo'] ?? []), field($_POST['nota'] ?? ''), $charge_request, field($_POST['turno'] ?? ''));
            if (isset($r['ok'])) {
                redirect('/pos/arqueo?numero=' . urlencode($r['ok']));
            }
            form_keep($route, $r);
            $notice($r['error']);
            redirect('/modulo/pos?arqueo=1');
        case '/pos/cerrar':
            $r = pos_shift_close($bd, $cashier, (array) ($_POST['conteo'] ?? []), field($_POST['turno'] ?? ''));
            if (isset($r['ok'])) {
                redirect('/pos/acta?turno=' . urlencode($r['ok']));
            }
            form_keep($route, $r);
            $notice($r['error']);
            redirect('/modulo/pos?cerrar=1');
        default:
            fail(404, 'No encontrado');
    }
    redirect('/modulo/pos');
}

$config = pos_config($bd);
$shift = pos_shift_current($bd, $cashier);
$prefixes = $config === null || is_admin() ? $bd->query("SELECT TRIM(T629Codigo) AS codigo, TRIM(T629Nombre) AS nombre FROM T629PREFIJO WHERE T629Activo <> 'N' ORDER BY T629Codigo")->fetchAll() : [];
$categories = $shift !== null ? pos_categories($bd) : [];
$expected = $shift !== null ? pos_shift_expected($bd, $shift) : 0.0;
$totals = $shift !== null ? pos_shift_totals($bd, (string) $shift['Numero']) : ['fuentes' => [], 'total' => 0.0, 'ventas' => 0];
$sellers = $shift !== null ? $bd->query("SELECT TRIM(T625Codigo) AS codigo, TRIM(T625Nombre) AS nombre FROM T625VENDEDOR WHERE T625Activo = 'S' ORDER BY T625Nombre")->fetchAll() : [];
$restore = !empty($_SESSION['pos_rechazo']);
unset($_SESSION['pos_rechazo']);
$line_options = $shift !== null ? doc_line_options($bd) : ['listas' => [], 'lista_predeterminada' => ''];
view('extras/pos/page', ['tip_account' => pos_tip_account($bd), 'tip_accounts' => is_admin() && $config !== null ? pos_tip_accounts($bd) : [], 'tables' => $shift !== null ? pos_tables($bd) : [], 'restore' => $restore, 'vouchers' => perm('bonos'), 'lists' => perm('facturas', 'lista') && count($line_options['listas']) > 1 ? array_column($line_options['listas'], 'codigo') : [],
    'default_list' => $line_options['lista_predeterminada'],'sellers' => $sellers, 'terms' => $shift !== null ? pos_terms($bd) : [], 'u' => $u, 'module' => $module, 'writes' => $writes, 'config' => $config, 'shift' => $shift, 'prefixes' => $prefixes,
    'expected' => $expected, 'totals' => $totals, 'categories' => $categories, 'closing' => isset($_GET['cerrar']) && $shift !== null, 'counting' => isset($_GET['arqueo']) && $shift !== null]);
