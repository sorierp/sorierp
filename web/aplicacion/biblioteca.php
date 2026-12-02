<?php
// Núcleo de SORI: configuración, acceso a la base de datos, sesiones y ayudas
// FILE: aplicacion/biblioteca.php
declare(strict_types=1);

const SORI_ENTORNO_DEFECTO = '/etc/sori/sori.env';
const SORI_CLIENTE_RE = '/^[a-z][a-z0-9]{1,29}$/';

// Detiene la solicitud con un mensaje simple. Los detalles nunca llegan al navegador.
function fallar(int $codigo, string $msg): never
{
    http_response_code($codigo);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Ajuste numérico de sori.env; se usa el valor por defecto si la clave falta o no es un número positivo
function ajuste(string $clave, int $default): int
{
    $v = entorno()[$clave] ?? '';
    return ctype_digit($v) && (int) $v > 0 ? (int) $v : $default;
}

// Lee el archivo .env. Cualquier línea mal formada aborta.
function entorno(): array
{
    static $entorno = null;
    if ($entorno !== null) {
        return $entorno;
    }
    $ruta = getenv('SORI_ENTORNO') ?: SORI_ENTORNO_DEFECTO;
    $lineas = @file($ruta, FILE_IGNORE_NEW_LINES);
    if ($lineas === false) {
        error_log("sori: no se puede leer $ruta");
        fallar(500, 'Error de configuración');
    }
    $entorno = [];
    foreach ($lineas as $linea) {
        if ($linea === '' || $linea[0] === '#') {
            continue;
        }
        if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $linea, $m)
            || $m[2] !== trim($m[2], " \t\"'")) {
            error_log("sori: línea mal formada en $ruta");
            fallar(500, 'Error de configuración');
        }
        $entorno[$m[1]] = $m[2];
    }
    return $entorno;
}

function conectar(string $dbname): PDO
{
    $c = entorno();
    $dsn = 'mysql:host=' . ($c['BD_SERVIDOR'] ?? '127.0.0.1') . ';dbname=' . $dbname . ';charset=utf8mb4';
    if (!empty($c['BD_SOCKET'])) {
        $dsn = 'mysql:unix_socket=' . $c['BD_SOCKET'] . ';dbname=' . $dbname . ';charset=utf8mb4';
    }
    try {
        return new PDO($dsn, $c['BD_USUARIO'] ?? '', $c['BD_CLAVE'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $ex) {
        error_log('sori: falló la conexión a la base de datos: ' . $ex->getMessage());
        fallar(500, 'Error de base de datos');
    }
}

// Base de datos de control: clientes y usuarios
function bd(): PDO
{
    static $pdo = null;
    return $pdo ??= conectar(entorno()['BD_NOMBRE'] ?? 'sori');
}

// Base de datos del cliente de la sesión. El nombre sale de la sesión,
// que solo llena el ingreso, y debe cumplir el patrón del código del cliente.
function bd_cliente(): PDO
{
    static $pdo = null;
    $codigo_cliente = $_SESSION['usuario']['codigo_cliente'] ?? '';
    if (!preg_match(SORI_CLIENTE_RE, $codigo_cliente)) {
        fallar(403, 'Sin cliente');
    }
    return $pdo ??= conectar('sori_' . $codigo_cliente);
}

function ip_cliente(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    // Solo el túnel local se conecta desde loopback, así que se confía en su encabezado.
    if (in_array($ip, ['127.0.0.1', '::1'], true)
        && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
        && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
        return $_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    return $ip;
}

function abrir_sesion(): void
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
    session_start();
    if (isset($_SESSION['ultimo']) && time() - $_SESSION['ultimo'] > ajuste('SESION_TIEMPO_MAX', 7200)) {
        $_SESSION = [];
    }
    $_SESSION['ultimo'] = time();
}

function csrf(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}

function csrf_valido(): bool
{
    return hash_equals(csrf(), (string) ($_POST['csrf'] ?? ''));
}

function usuario(): ?array
{
    return $_SESSION['usuario'] ?? null;
}

// Verifica la clave de un usuario de Sori sin abrir sesión. Los intentos fallidos cuentan igual que en el ingreso.
function clave_usuario_valida(string $usuario, string $clave): bool
{
    if ($clave === '') {
        return false;
    }
    $ip = ip_cliente();
    $st = bd()->prepare('SELECT COUNT(*) FROM sori_intentos WHERE ip = ? AND intentado_en > NOW() - INTERVAL ' . ajuste('INGRESO_VENTANA_MINUTOS', 10) . ' MINUTE');
    $st->execute([$ip]);
    if ((int) $st->fetchColumn() >= ajuste('INGRESO_INTENTOS_MAX', 5)) {
        return false;
    }
    $st = bd()->prepare('SELECT clave_hash FROM sori_usuarios WHERE usuario = ? AND activo = 1');
    $st->execute([$usuario]);
    $clave_hash = $st->fetchColumn();
    if ($clave_hash !== false && password_verify($clave, (string) $clave_hash)) {
        return true;
    }
    bd()->prepare('INSERT INTO sori_intentos (ip) VALUES (?)')->execute([$ip]);
    return false;
}

// Devuelve un mensaje de error, o null si el ingreso fue correcto.
function ingresar(string $usuario, string $clave): ?string
{
    $ip = ip_cliente();
    $minutos = ajuste('INGRESO_VENTANA_MINUTOS', 10);
    $st = bd()->prepare('SELECT COUNT(*) FROM sori_intentos WHERE ip = ? AND intentado_en > NOW() - INTERVAL ' . $minutos . ' MINUTE');
    $st->execute([$ip]);
    if ((int) $st->fetchColumn() >= ajuste('INGRESO_INTENTOS_MAX', 5)) {
        return str_replace('{n}', (string) $minutos, 'Demasiados intentos. Espere {n} minutos.');
    }
    $st = bd()->prepare(
        'SELECT u.id, u.usuario, u.nombre, u.clave_hash, u.rol, u.cliente_id, c.codigo_cliente, c.nombre AS cliente_nombre, c.activo AS cliente_activo
         FROM sori_usuarios u LEFT JOIN sori_clientes c ON c.id = u.cliente_id
         WHERE u.usuario = ? AND u.activo = 1'
    );
    $st->execute([$usuario]);
    $fila = $st->fetch();
    // Se verifica contra una clave ficticia cuando el usuario no existe, para igualar los tiempos
    $clave_hash = $fila['clave_hash'] ?? '$2y$10$mmQNATPIXh/msWUnvSlKBu90zEJwbFJDiWk02rSWpXMj.P2bckjca';
    $ok = password_verify($clave, $clave_hash) && $fila;
    if ($ok && $fila['cliente_id'] !== null && !(int) $fila['cliente_activo']) {
        $ok = false;
    }
    if (!$ok) {
        bd()->prepare('INSERT INTO sori_intentos (ip) VALUES (?)')->execute([$ip]);
        bd()->exec('DELETE FROM sori_intentos WHERE intentado_en < NOW() - INTERVAL ' . ajuste('INGRESO_INTENTOS_DIAS', 1) . ' DAY');
        return 'Usuario o contraseña incorrectos.';
    }
    session_regenerate_id(true);
    $_SESSION['usuario'] = [
        'id' => (int) $fila['id'],
        'usuario' => $fila['usuario'],
        'nombre' => $fila['nombre'],
        'rol' => $fila['rol'],
        'cliente_id' => $fila['cliente_id'] === null ? null : (int) $fila['cliente_id'],
        'codigo_cliente' => $fila['codigo_cliente'],
        'cliente_nombre' => $fila['cliente_nombre'],
    ];
    return null;
}

function redirigir(string $hasta): never
{
    header('Location: ' . $hasta);
    exit;
}

function exigir_sesion(): array
{
    $u = usuario();
    if ($u === null) {
        redirigir('/ingresar');
    }
    return $u;
}

// Expresión SQL con el nombre completo de un tercero, desde un alias de T12TERCERO
function tercero_nombre(string $a): string
{
    return "TRIM(CONCAT_WS(' ', NULLIF(TRIM($a.T12RazonSocial), ''), NULLIF(TRIM($a.T12Nombre), ''), "
         . "NULLIF(TRIM($a.T12Nombre2), ''), NULLIF(TRIM($a.T12Apellido), ''), NULLIF(TRIM($a.T12Apellido2), '')))";
}

// La base de datos anterior guarda las fechas como texto dd/mm/aaaa. Esto la vuelve ordenable.
function fecha_sql(string $col): string
{
    return "STR_TO_DATE($col, '%d/%m/%Y')";
}

// Da formato a un valor para mostrarlo según su tipo: texto, dinero o número
function dar_formato(?string $v, string $tipo = 'texto'): string
{
    $v = (string) $v;
    if ($tipo === 'dinero' && is_numeric($v)) {
        $n = (float) $v;
        return formatear_numero($n, $n == round($n) ? 0 : 2);
    }
    return $v;
}

// Número con separadores en español: 1.234,50
function formatear_numero(float|int $n, int $decimales = 0): string
{
    return number_format($n, $decimales, ',', '.');
}

// Etiqueta legible a partir del nombre de una columna anterior: T604NumFactura -> Num Factura
function etiqueta(string $col): string
{
    $col = preg_replace('/^T\d+/', '', $col);
    return trim((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $col));
}

// Dibuja una vista dentro del diseño
function vista(string $nombre, array $variables = []): void
{
    extract($variables, EXTR_SKIP);
    ob_start();
    require __DIR__ . '/vistas/' . $nombre . '.php';
    $contenido = ob_get_clean();
    require __DIR__ . '/vistas/diseno.php';
}
