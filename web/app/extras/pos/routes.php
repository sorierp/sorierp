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

if ($route === '/pos/buscar' && $method === 'GET') {
    $options = doc_line_options($bd);
    $q = trim((string) ($_GET['q'] ?? ''));
    $found = find_items($bd, $q, $options['lista_predeterminada'], $options['bodega_predeterminada']);
    // A code or barcode match is found in any category; the category only narrows the name suggestions
    $exact = array_values(array_filter($found, static fn($x) => $x['coincide_barra'] || $x['codigo'] === $q));
    $category = field($_GET['cat'] ?? '');
    if (!$exact && $category !== '') {
        $found = find_items($bd, $q, $options['lista_predeterminada'], $options['bodega_predeterminada'], $category);
    }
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
    $q = trim((string) ($_GET['q'] ?? ''));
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
    $mail_on = pos_mail_config() !== null && perm('pos', 'imprimir');
    require __DIR__ . '/receipt.php';
    exit;
}

if ($route === '/pos/acta' && $method === 'GET') {
    $shift = pos_shift_get($bd, field($_GET['turno'] ?? ''));
    $shift !== null || fail(404, 'No encontrado');
    $company = $bd->query('SELECT * FROM T10EMPRESA ORDER BY T10CodEmpresa LIMIT 1')->fetch() ?: [];
    $totals = pos_shift_totals($bd, (string) $shift['Numero']);
    $returned = pos_shift_returned($bd, $shift);
    // A shift closed before returns were subtracted does not list them
    if (abs((float) $shift['Base'] + ($totals['fuentes']['contado'] ?? 0.0) - $returned - (float) $shift['Esperado']) > 0.01) {
        $returned = 0.0;
    }
    $title = 'Acta de cierre turno ' . $shift['Numero'];
    $kind = 'acta';
    require __DIR__ . '/receipt.php';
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
    switch ($route) {
        case '/pos/categorias':
            $action = field($_POST['accion'] ?? '');
            $category = field($_POST['categoria'] ?? '');
            $r = match ($action) {
                'crear' => pos_category_create($bd, $cashier, field($_POST['nombre'] ?? '')),
                'vaciar' => pos_category_clear($bd, $cashier, $category, false),
                'borrar' => pos_category_clear($bd, $cashier, $category, true),
                'asignar' => pos_category_assign($bd, $cashier, $category, field($_POST['producto'] ?? '')),
                'masiva' => pos_bulk_assign($bd, $cashier, $category, field($_POST['texto'] ?? '')),
                default => ['error' => 'Acción no válida.'],
            };
            $notice(isset($r['error']) ? $r['error'] : ($action === 'masiva' ? $r['ok'] . ' producto(s) asignados.' : 'Listo.'));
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
            $mail = pos_mail_config();
            $sale_prefix = field($_POST['k1'] ?? '');
            $sale_number = field($_POST['k2'] ?? '');
            $to = trim(field($_POST['correo'] ?? ''));
            $error = $mail === null ? 'El envío por correo no está configurado.' : pos_mail_send($bd, $mail, $sale_prefix, $sale_number, $to, (int) $u['cliente_id']);
            $notice($error ?? 'Tirilla enviada a ' . $to . '.');
            redirect('/pos/tirilla?' . http_build_query(['k1' => $sale_prefix, 'k2' => $sale_number]));
        case '/pos/config':
            $error = pos_config_save($bd, field($_POST['prefijo'] ?? ''), field($_POST['tercero'] ?? ''));
            $notice($error ?? 'Configuración guardada.');
            break;
        case '/pos/abrir':
            $r = pos_shift_open($bd, $cashier, field($_POST['base'] ?? ''));
            $notice(isset($r['ok']) ? 'Turno ' . $r['ok'] . ' abierto.' : $r['error']);
            break;
        case '/pos/vender':
            $items = [];
            foreach ((array) ($_POST['articulo'] ?? []) as $i => $code) {
                $items[] = [$code, ((array) ($_POST['cantidad'] ?? []))[$i] ?? '', ((array) ($_POST['valor'] ?? []))[$i] ?? ''];
            }
            $payments = [];
            foreach ((array) ($_POST['fuente'] ?? []) as $i => $source) {
                $payments[] = [$source, ((array) ($_POST['valor_pago'] ?? []))[$i] ?? ''];
            }
            $r = pos_sale($bd, $cashier, $items, $payments, field($_POST['recibido'] ?? ''), field($_POST['tercero'] ?? ''), field($_POST['vendedor'] ?? ''), field($_POST['plazo'] ?? ''));
            if (isset($r['ok'])) {
                redirect('/pos/tirilla?' . http_build_query(['k1' => $r['ok']['prefijo'], 'k2' => $r['ok']['numero']]));
            }
            $notice($r['error']);
            // The screen puts the rejected cart back
            $_SESSION['pos_rechazo'] = true;
            break;
        case '/pos/cerrar':
            $r = pos_shift_close($bd, $cashier, (array) ($_POST['conteo'] ?? []));
            if (isset($r['ok'])) {
                redirect('/pos/acta?turno=' . urlencode($r['ok']));
            }
            $notice($r['error']);
            break;
        default:
            fail(404, 'No encontrado');
    }
    redirect('/modulo/pos');
}

$config = pos_config($bd);
$shift = pos_shift_current($bd, $cashier);
$prefixes = $config === null ? $bd->query("SELECT TRIM(T629Codigo) AS codigo, TRIM(T629Nombre) AS nombre FROM T629PREFIJO WHERE T629Activo <> 'N' ORDER BY T629Codigo")->fetchAll() : [];
$categories = $shift !== null ? pos_categories($bd) : [];
$expected = $shift !== null ? pos_shift_expected($bd, $shift) : 0.0;
$totals = $shift !== null ? pos_shift_totals($bd, (string) $shift['Numero']) : ['fuentes' => [], 'total' => 0.0, 'ventas' => 0];
$sellers = $shift !== null ? $bd->query("SELECT TRIM(T625Codigo) AS codigo, TRIM(T625Nombre) AS nombre FROM T625VENDEDOR WHERE T625Activo = 'S' ORDER BY T625Nombre")->fetchAll() : [];
$restore = !empty($_SESSION['pos_rechazo']);
unset($_SESSION['pos_rechazo']);
view('extras/pos/page', ['restore' => $restore, 'sellers' => $sellers, 'terms' => $shift !== null ? pos_terms($bd) : [], 'u' => $u, 'module' => $module, 'writes' => $writes, 'config' => $config, 'shift' => $shift, 'prefixes' => $prefixes,
    'expected' => $expected, 'totals' => $totals, 'categories' => $categories, 'closing' => isset($_GET['cerrar']) && $shift !== null]);
