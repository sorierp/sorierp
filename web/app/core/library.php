<?php
// SORI core: configuration, database access, sessions and helpers
// FILE: app/core/library.php
declare(strict_types=1);

const SORI_ENVFILE = '/etc/sori/sori.env';
const SORI_SESSIONS = '/var/lib/sori';
const SORI_CLIENTRE = '/^[a-z][a-z0-9]{1,29}$/';

// Stop the request with a plain message. Details never reach the browser.
function fail(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit(PHP_SAPI === 'cli' ? 1 : 0);
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Numeric setting of sori.env; the default is used if the key is missing or not a positive number
function setting(string $clave, int $default): int
{
    $v = env()[$clave] ?? '';
    return ctype_digit($v) && (int) $v > 0 ? (int) $v : $default;
}

// Optional modules (web/app/extras) switched on in sori.env: EXTRAS=hotel,nomina,taller,registro
function extra_enabled(string $name): bool
{
    return in_array($name, explode(',', env()['EXTRAS'] ?? ''), true);
}

// Read the .env file. Any malformed line aborts.
function env(): array
{
    static $environment = null;
    if ($environment !== null) {
        return $environment;
    }
    $route = getenv('SORI_ENTORNO') ?: SORI_ENVFILE;
    $lines = @file($route, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        error_log("ERROR: cannot read $route -abort");
        fail(500, 'Error de configuración');
    }
    $environment = [];
    foreach ($lines as $line) {
        if (preg_match('/^[[:space:]]*(?:#|$)/D', $line)) {
            continue;
        }
        if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)
            || $m[2] !== trim($m[2], " \t\"'")) {
            error_log("ERROR: malformed line in $route -abort");
            fail(500, 'Error de configuración');
        }
        $environment[$m[1]] = $m[2];
    }
    return $environment;
}

function connect(string $dbname): PDO
{
    $c = env();
    $dsn = 'mysql:host=' . ($c['DB_HOST'] ?? '127.0.0.1') . ';dbname=' . $dbname . ';charset=utf8mb4';
    if (!empty($c['DB_SOCKET'])) {
        $dsn = 'mysql:unix_socket=' . $c['DB_SOCKET'] . ';dbname=' . $dbname . ';charset=utf8mb4';
    }
    try {
        return new PDO($dsn, $c['DB_USER'] ?? '', $c['DB_PASS'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $ex) {
        error_log('ERROR: [1/2] database connection failed');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        fail(500, 'Error de base de datos');
    }
}

// Control database: clients and users
function db(): PDO
{
    static $pdo = null;
    return $pdo ??= connect(env()['DB_NAME'] ?? 'sori');
}

// Database of the session client. The name comes from the session,
// which only login fills, and must match the client code pattern.
function db_client(): PDO
{
    static $pdo = null;
    $client_code = user()['codigo_cliente'] ?? '';
    if (!preg_match(SORI_CLIENTRE, $client_code)) {
        fail(403, 'Sin cliente');
    }
    if ($pdo === null) {
        $pdo = connect('sori_' . $client_code);
        year_open($pdo, date('Y'));
    }
    return $pdo;
}

function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    // Only the local tunnel connects from loopback, so its header is trusted.
    if (in_array($ip, ['127.0.0.1', '::1'], true)
        && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
        && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
        return $_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    return $ip;
}

function password_mark(string $pass_hash): string
{
    return hash('sha256', $pass_hash);
}

function session_open(): void
{
    $https = !empty($_SERVER['HTTPS'])
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name('sori');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    // The system cleaner applies the PHP limit to the shared folder; SORI keeps and cleans its own with SESSION_MAX
    if (is_writable(SORI_SESSIONS)) {
        session_save_path(SORI_SESSIONS);
        ini_set('session.gc_maxlifetime', (string) setting('SESSION_MAX', 7200));
        ini_set('session.gc_probability', '1');
    }
    session_start();
    if (isset($_SESSION['ultimo']) && time() - $_SESSION['ultimo'] > setting('SESSION_MAX', 7200)) {
        $_SESSION = [];
    }
    if (isset($_SESSION['usuario']['id'])) {
        // Status, role and password come from the database on every request: a change by the administrator applies to open sessions
        $st = db()->prepare('SELECT u.nombre, u.rol, u.clave_hash FROM sori_usuarios u LEFT JOIN sori_clientes c ON c.id = u.cliente_id
            WHERE u.id = ? AND u.activo = 1 AND (u.cliente_id IS NULL OR c.activo = 1)');
        $st->execute([(int) $_SESSION['usuario']['id']]);
        $row = $st->fetch();
        // A new password closes the sessions opened with the previous one
        if ($row && hash_equals(password_mark($row['clave_hash']), $_SESSION['usuario']['marca'] ?? '')) {
            $_SESSION['usuario']['nombre'] = $row['nombre'];
            $_SESSION['usuario']['rol'] = $row['rol'];
            // Support drops the chosen client when it is deactivated
            if (isset($_SESSION['soporte_cliente']['id'])) {
                $st = db()->prepare('SELECT 1 FROM sori_clientes WHERE id = ? AND activo = 1');
                $st->execute([(int) $_SESSION['soporte_cliente']['id']]);
                if (!$st->fetchColumn()) {
                    unset($_SESSION['soporte_cliente']);
                }
            }
        } else {
            $_SESSION = [];
        }
    }
    $_SESSION['ultimo'] = time();
}

function csrf(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}

function csrf_valid(): bool
{
    return hash_equals(csrf(), (string) ($_POST['csrf'] ?? ''));
}

// The session user. Support working on a client acts as that client's administrator.
function user(): ?array
{
    $u = $_SESSION['usuario'] ?? null;
    $c = $_SESSION['soporte_cliente'] ?? null;
    if ($u !== null && $u['cliente_id'] === null && $c !== null) {
        return ['rol' => 'admin', 'cliente_id' => $c['id'], 'codigo_cliente' => $c['codigo'], 'cliente_nombre' => $c['nombre']] + $u;
    }
    return $u;
}

// Support is the platform administrator: it belongs to no client
function is_support(): bool
{
    return isset($_SESSION['usuario']) && $_SESSION['usuario']['cliente_id'] === null;
}

// Active clients support can work on: code and name
function support_clients(): array
{
    return db()->query('SELECT id, codigo_cliente, nombre FROM sori_clientes WHERE activo = 1 ORDER BY nombre')->fetchAll();
}

// Check the password of a Sori user without opening a session. Failed attempts count as in login.
function userpass_valid(string $user, string $clave): bool
{
    if ($clave === '') {
        return false;
    }
    $ip = client_ip();
    $st = db()->prepare('SELECT COUNT(*) FROM sori_intentos WHERE ip = ? AND intentado_en > NOW() - INTERVAL ' . setting('LOGIN_WINDOW', 10) . ' MINUTE');
    $st->execute([$ip]);
    if ((int) $st->fetchColumn() >= setting('LOGIN_ATTEMPTS', 5)) {
        return false;
    }
    $st = db()->prepare('SELECT clave_hash FROM sori_usuarios WHERE usuario = ? AND activo = 1');
    $st->execute([$user]);
    $pass_hash = $st->fetchColumn();
    if ($pass_hash !== false && password_verify($clave, (string) $pass_hash)) {
        return true;
    }
    db()->prepare('INSERT INTO sori_intentos (ip) VALUES (?)')->execute([$ip]);
    return false;
}

// Return an error message, or null if the login was correct.
function login(string $user, string $clave): ?string
{
    $ip = client_ip();
    $minutes = setting('LOGIN_WINDOW', 10);
    // The attempt is recorded before it is counted, so parallel requests cannot all pass the limit
    $forget_attempt = static fn() => db()->prepare('DELETE FROM sori_intentos WHERE ip = ? ORDER BY intentado_en DESC LIMIT 1')->execute([$ip]);
    db()->prepare('INSERT INTO sori_intentos (ip) VALUES (?)')->execute([$ip]);
    $st = db()->prepare('SELECT COUNT(*) FROM sori_intentos WHERE ip = ? AND intentado_en > NOW() - INTERVAL ' . $minutes . ' MINUTE');
    $st->execute([$ip]);
    if ((int) $st->fetchColumn() > setting('LOGIN_ATTEMPTS', 5)) {
        $forget_attempt();
        return str_replace('{n}', (string) $minutes, 'Demasiados intentos. Espere {n} minutos.');
    }
    $st = db()->prepare(
        'SELECT u.id, u.usuario, u.nombre, u.clave_hash, u.rol, u.cliente_id, c.codigo_cliente, c.nombre AS cliente_nombre, c.activo AS cliente_activo
         FROM sori_usuarios u LEFT JOIN sori_clientes c ON c.id = u.cliente_id
         WHERE u.usuario = ? AND u.activo = 1'
    );
    $st->execute([$user]);
    $row = $st->fetch();
    // Check against a dummy password when the user does not exist, to equalize timing
    $pass_hash = $row['clave_hash'] ?? '$argon2id$v=19$m=65536,t=4,p=1$TzZUeHJsVlk5cGEwZWJvWQ$0aJ1+IIhmzQHrMYE2g756/O6t2fhPwTquVDOmASvxFk';
    $ok = password_verify($clave, $pass_hash) && $row;
    if ($ok && $row['cliente_id'] !== null && !(int) $row['cliente_activo']) {
        $ok = false;
    }
    if (!$ok) {
        db()->exec('DELETE FROM sori_intentos WHERE intentado_en < NOW() - INTERVAL ' . setting('LOGIN_DAYS', 1) . ' DAY');
        return 'Usuario o contraseña incorrectos.';
    }
    $forget_attempt();
    session_regenerate_id(true);
    // A page opened under the previous account cannot save into this one
    unset($_SESSION['soporte_cliente'], $_SESSION['csrf']);
    $_SESSION['usuario'] = [
        'id' => (int) $row['id'],
        'usuario' => $row['usuario'],
        'nombre' => $row['nombre'],
        'rol' => $row['rol'],
        'cliente_id' => $row['cliente_id'] === null ? null : (int) $row['cliente_id'],
        'codigo_cliente' => $row['codigo_cliente'],
        'cliente_nombre' => $row['cliente_nombre'],
        'marca' => password_mark($row['clave_hash']),
    ];
    return null;
}

function redirect(string $to): never
{
    if (isset($GLOBALS['send_key'])) {
        // Where each of the last sends ended, to answer the same one again
        $_SESSION['envios'] = array_slice([$GLOBALS['send_key'] => $to] + ($_SESSION['envios'] ?? []), 0, 50, true);
    }
    header('Location: ' . $to);
    exit;
}

// A form sent twice (lost answer, reload, second click) is not run again: it goes where the first one went.
// The open session makes the second request wait until the first one ends.
function repeat_guard(string $route): void
{
    if (($_POST['envio'] ?? '') === '' || !csrf_valid()) {
        return;
    }
    $key = hash('sha256', $route . serialize($_POST) . serialize(array_column($_FILES, 'name')));
    if (isset($_SESSION['envios'][$key])) {
        $_SESSION['aviso'] = 'Ese envío ya se había recibido y no se repitió. Revise el resultado.';
        redirect($_SESSION['envios'][$key]);
    }
    $GLOBALS['send_key'] = $key;
}

function session_require(): array
{
    $u = user();
    if ($u === null) {
        redirect('/ingresar');
    }
    return $u;
}

// Imported payments may lack a tax ID. Use the linked causes only if they all agree.
function expense_payment_nit_sql(): string
{
    return "COALESCE(NULLIF(TRIM(g.T129Nit), ''), (
        SELECT CASE WHEN COUNT(*) = COUNT(NULLIF(TRIM(h.T125Nit), ''))
                     AND COUNT(DISTINCT TRIM(h.T125Nit)) = 1 THEN MIN(TRIM(h.T125Nit)) END
        FROM T130PAGOCAUSACION p LEFT JOIN T125CAUSACION h
          ON h.T125CodEmpresa = p.T130CodEmpresa AND h.T125Agno = p.T130AgnoCausacion
         AND h.T125Numero = p.T130NumCausacion AND h.T125Prefijo = p.T130PrefijoCausa
        WHERE p.T130CodEmpresa = g.T129CodEmpresa AND p.T130Agno = g.T129Agno
          AND p.T130Numero = g.T129Numero AND p.T130Prefijo = g.T129TipoDoc
    ))";
}

// SQL expression with the full name of a third party, from an alias of T12TERCERO
function contact_name(string $a): string
{
    return "TRIM(CONCAT_WS(' ', NULLIF(TRIM($a.T12RazonSocial), ''), NULLIF(TRIM($a.T12Nombre), ''), "
         . "NULLIF(TRIM($a.T12Nombre2), ''), NULLIF(TRIM($a.T12Apellido), ''), NULLIF(TRIM($a.T12Apellido2), '')))";
}

// SQL condition: the text is one of the barcodes of the product, which are stored separated by commas
function barcode_sql(string $column): string
{
    return "(FIND_IN_SET(?, REPLACE(REPLACE(TRIM($column), ', ', ','), ' ,', ',')) > 0)";
}

// The previous database stores dates as dd/mm/yyyy text. This makes them sortable.
function report_date(string $s): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $s)) {
        return false;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $date !== false && $date->format('Y-m-d') === $s;
}

function date_sql(string $col): string
{
    return "STR_TO_DATE($col, '%d/%m/%Y')";
}

// MariaDB can parse dates whose day does not exist in the month.
function reconciled_date_sql(string $column, string $movement_column): string
{
    $date = date_sql($column);
    $movement = date_sql($movement_column);
    return "(CASE WHEN DAYOFMONTH($date) BETWEEN 1 AND DAYOFMONTH(LAST_DAY($date))
        AND ($movement IS NULL OR $date >= $movement) THEN $date END)";
}

// Stored codes shown by name, by column type; an unknown code is shown as it is
const CODE_NAMES = ['tipo_producto' => ['1' => 'Almacén', '2' => 'Servicio'], 'unidad' => ['94' => 'Unidad']];

// Format a value for display by its type: text, money or a stored code
function value_format(?string $v, string $type = 'texto'): string
{
    $v = (string) $v;
    if ($type === 'dinero' && is_numeric($v)) {
        $n = (float) $v;
        return num_format($n, $n == round($n) ? 0 : 2);
    }
    return CODE_NAMES[$type][trim($v)] ?? $v;
}

// Number with Spanish separators: 1.234,50
function num_format(float|int $n, int $decimals = 0): string
{
    return number_format($n, $decimals, ',', '.');
}

function list_conditions(array $screen, bool $is_invoice, string $q, array $input): array
{
    $sort_options = $is_invoice ? invoice_list_order() : [];
    $conditions = [];
    $args = [];
    if ($is_invoice && preg_match('/^([a-z0-9]{1,5})-([0-9]{1,10})$/iD', $q, $invoice_reference)) {
        $conditions[] = 'f.T604Prefijo = ? AND f.T604NumFactura = ?';
        $args = [$invoice_reference[1], $invoice_reference[2]];
    } elseif ($q !== '' && $screen['busqueda']) {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $conditions[] = '(' . implode(' OR ', array_map(static fn($e) => "$e LIKE ?", $screen['busqueda'])) . ')';
        $args = array_fill(0, count($screen['busqueda']), $like);
    }
    // Optional filter chosen from a fixed list; its SQL comes from the view definition
    $filter = $screen['filtro'] ?? null;
    $f = is_string($input['f'] ?? null) ? $input['f'] : '';
    if ($filter && isset($filter['opciones_lista'][$f])) {
        $conditions[] = $filter['opciones_lista'][$f][1];
    } else {
        $f = '';
    }
    $dates = [];
    $date_error = false;
    if ($is_invoice) {
        foreach (['desde' => '>=', 'hasta' => '<='] as $key => $operator) {
            $value = $input[$key] ?? '';
            if ($value === '') {
                continue;
            }
            if (!is_string($value) || !report_date($value)) {
                $date_error = true;
                continue;
            }
            $dates[$key] = $value;
            $conditions[] = $sort_options['fecha'] . " $operator ?";
            $args[] = $value;
        }
        $date_error = $date_error || (isset($dates['desde'], $dates['hasta']) && $dates['desde'] > $dates['hasta']);
        if ($date_error) {
            $conditions[] = '1 = 0';
        }
    }
    $extra = [];
    if ($is_invoice) {
        $invoice_filters = [
            'tercero' => 'f.T604CodTercero = ?',
            'forma' => 'f.T604CodFormaPago = ?',
            'vendedor' => 'f.T604Vendedor = ?',
            'min' => $sort_options['total'] . ' >= ?',
            'max' => $sort_options['total'] . ' <= ?',
        ];
        foreach ($invoice_filters as $key => $condition) {
            $value = $input[$key] ?? '';
            if (!is_string($value) || $value === '' || (($key === 'min' || $key === 'max') && !is_numeric($value))) {
                continue;
            }
            $extra[$key] = $value;
            $args[] = $value;
            // Text with letters also matches part of the name
            if ($key === 'tercero' && preg_match('/\p{L}/u', $value)) {
                $condition = "($condition OR {$sort_options['tercero']} LIKE ?)";
                $args[] = '%' . addcslashes($value, '%_\\') . '%';
            }
            $conditions[] = $condition;
        }
    }
    $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
    return [$where, $args, $f, $dates, $extra, $date_error];
}

function invoice_list_order(): array
{
    return [
        'fecha' => date_sql('f.T604Fecha'),
        'numero' => 'CAST(f.T604NumFactura AS UNSIGNED)',
        'tercero' => contact_name('t'),
        'total' => num_sql('f.T604Total'),
    ];
}

// Readable label from a previous column name: T604NumFactura -> Num Factura
function label(string $col): string
{
    $col = preg_replace('/^T\d+/', '', $col);
    return trim((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $col));
}

// Draw a view inside the layout
// Help shown under every third party field, and the suggestion list with its script, written once per page
function contact_hint(): string
{
    return '<small class="field-hint">' . e('Cliente, proveedor o empleado. Escriba el documento o parte del nombre.') . '</small>';
}

function contact_suggest(): string
{
    static $written = false;
    if ($written) {
        return '';
    }
    $written = true;
    return '<datalist id="lista-tercero"></datalist><script src="/resources/suggest.js?v=' . (int) @filemtime(__DIR__ . '/../../public/resources/suggest.js') . '"></script>';
}

// Keep what was typed in a form the server rejected; the layout hands it back to that form. Passwords are not kept.
function form_keep(string $route, array $result): void
{
    if (isset($result['error'])) {
        $_SESSION['formulario'] = ['ruta' => $route, 'campos' => array_diff_key($_POST, array_flip(['csrf', 'clave', 'solicitud', 'envio']))];
    }
}

function view(string $template_path, array $vars = []): void
{
    extract($vars, EXTR_SKIP);
    ob_start();
    require __DIR__ . '/../' . $template_path . '.php';
    $content = ob_get_clean();
    require __DIR__ . '/design.php';
}
