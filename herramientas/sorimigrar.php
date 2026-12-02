<?php
// Herramienta de migración de SORI: carga un cliente desde una base de datos Access (.mdb) del programa anterior
// FILE: herramientas/sorimigrar.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
// La instalación tiene aplicacion/ junto a herramientas/; el repositorio la guarda dentro de web/
require is_file(__DIR__ . '/../aplicacion/biblioteca.php') ? __DIR__ . '/../aplicacion/biblioteca.php' : __DIR__ . '/../web/aplicacion/biblioteca.php';

const LOTE = 500;
const USO = <<<TXT
Usage: sudo php sorimigrate.php --client SLUG --name "NAME" --mdb FILE
                                [--company N] [--anonymize] [--replace]

    --cliente    Código del cliente: letras minúsculas y números, de 2 a 30 (base de datos sori_CODIGO)
    --nombre     Nombre del cliente que se muestra
    --mdb        Archivo de la base de datos anterior (.mdb)
    --empresa    Código de la empresa que se conserva (por defecto 1); se omiten las filas de otras empresas
    --anonimizar Solo para demostraciones: reemplaza los datos de identidad y contacto de los terceros,
               blank secrets and skip logins, audit log and report tables.
               Without it, every table is copied as it is.
    --reemplazar Elimina antes la base de datos del cliente si ya existe

TXT;

// Una migración normal copia todas las tablas. Solo --anonimizar omite estas: los usuarios y claves
// del programa anterior, el registro de auditoría y las tablas de trabajo de informes contienen nombres o secretos.
const OMITIR_ANON = ['CUSUARIO', 'CAUDITORIA', 'CGRUPOSXUSUARIO'];
const OMITIR_ANON_RE = '/^(RPT_|TOTALES_UPD$)/';
const TIPOS_BLOB = ['blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary'];

// Columnas que guardan el documento de un tercero (NIT o similar) y conservan sus relaciones
const ID_RE = '/(Nit|CodTercero|CodProveedor|CodCliente|Tercero|TerceroAdic|TerceroRemite|TerceroDestino|NitBeneficiario|Infractor|Documento)$/i';
// Columnas con el usuario del programa anterior de quien digitó un registro
const USUARIO_RE = '/Digita$/i';
const NO_ID_RE = '/(Clase|Tipo|Califica)/i';
// Columnas que se vacían con --anonimizar
const VACIAR_RE = '/(NomOtroTercero|ObservaOtroTercero|NomNit|NombreCheque|Telefono|Celular|EMail|Correo|Fax|Foto|Huella|Logotipo)/i';
// Secretos de la fila de la empresa, que se vacían con --anonimizar
const SECRETOS = ['T10ClaveTecnica', 'T10ClaveTecnicaF', 'T10Licencia', 'T10LicenciaFact', 'T10Token', 'T10POS', 'T10NCPOS', 'T10NDPOS'];

function salida(string $s): void
{
    echo $s, "\n";
}

function detener(string $s): never
{
    fwrite(STDERR, "ERROR: $s\n");
    exit(1);
}

// El lector de Access viene del paquete mdbtools
function exigir_comando(string $cmd): void
{
    foreach (explode(':', (string) getenv('PATH')) as $dir) {
        if (is_executable("$dir/$cmd")) {
            return;
        }
    }
    detener("$cmd not found; install the package mdbtools");
}

// Ejecuta un comando sin shell y devuelve las líneas de su salida
function run_lineas(array $cmd): array
{
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias);
    if (!is_resource($p)) {
        detener('cannot run ' . $cmd[0]);
    }
    $texto = stream_get_contents($tuberias[1]);
    fclose($tuberias[1]);
    fclose($tuberias[2]);
    if (proc_close($p) !== 0) {
        detener($cmd[0] . ' failed');
    }
    return $texto === '' ? [] : explode("\n", rtrim($texto, "\n"));
}

function admin_pdo(?string $dbname): PDO
{
    $c = entorno();
    $dsn = 'mysql:host=' . ($c['BD_SERVIDOR'] ?? '127.0.0.1') . ';charset=utf8mb4';
    if (!empty($c['BD_SOCKET'])) {
        $dsn = 'mysql:unix_socket=' . $c['BD_SOCKET'] . ';charset=utf8mb4';
    }
    if ($dbname !== null) {
        $dsn .= ';dbname=' . $dbname;
    }
    return new PDO($dsn, getenv('SORI_ADMIN_USUARIO') ?: 'root', getenv('SORI_ADMIN_CLAVE') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

// ----------------------------------------------------------------------------
// Anonimización
// ----------------------------------------------------------------------------

$sal = random_bytes(16);

function anonimo_num(string $v): int
{
    global $sal;
    return (int) hexdec(substr(hash('sha256', $sal . $v), 0, 10));
}

// La misma entrada da la misma salida en todas las tablas, para que las relaciones sigan funcionando
function anonimo_id(string $v): string
{
    return (string) (1000000000 + anonimo_num($v) % 8999999999);
}

// $largos: largo máximo de cada columna de texto. Las columnas más cortas que un id guardan indicadores.
function anonimo_fila(string $tabla, array $cols, array $fila, string $cliente_nombre, array $largos): array
{
    $primero = ['ANA', 'LUIS', 'MARIA', 'JOSE', 'CARLOS', 'LAURA', 'JUAN', 'SOFIA', 'PEDRO', 'LUCIA',
              'ANDRES', 'PAULA', 'DIEGO', 'CAMILA', 'MIGUEL', 'VALERIA', 'JORGE', 'DANIELA', 'FELIPE', 'NATALIA'];
    $ultimo = ['GARCIA', 'RODRIGUEZ', 'MARTINEZ', 'LOPEZ', 'GOMEZ', 'PEREZ', 'SANCHEZ', 'RAMIREZ', 'TORRES', 'DIAZ',
             'VARGAS', 'CASTRO', 'ROJAS', 'MORENO', 'JIMENEZ', 'ORTIZ', 'SILVA', 'RUIZ', 'MEDINA', 'HERRERA'];
    $idx = array_flip($cols);
    // El sistema anterior guarda un espacio como valor vacío, por eso se recortan los valores
    $get = static fn(string $c): string => isset($idx[$c]) ? trim($fila[$idx[$c]]) : '';
    $fijar = static function (string $c, string $v) use (&$fila, $idx): void {
        if (isset($idx[$c])) {
            $fila[$idx[$c]] = $v;
        }
    };

    // Las reglas propias de cada tabla se aplican a los valores originales, antes de las genéricas
    if ($tabla === 'T12TERCERO') {
        $n = anonimo_num($get('T12Nit') . $get('T12Nombre') . $get('T12RazonSocial'));
        $empresa = $get('T12RazonSocial') !== '';
        $fijar('T12RazonSocial', $empresa ? 'EMPRESA ' . substr((string) $n, 0, 6) : '');
        $fijar('T12Nombre', $empresa ? '' : $primero[$n % 20]);
        $fijar('T12Nombre2', $empresa ? '' : $primero[intdiv($n, 8000) % 20]);
        $fijar('T12Apellido', $empresa ? '' : $ultimo[intdiv($n, 20) % 20]);
        $fijar('T12Apellido2', $empresa ? '' : $ultimo[intdiv($n, 400) % 20]);
        $fijar('T12Direccion', $get('T12Direccion') === '' ? '' : 'CALLE ' . ($n % 90 + 1) . ' # ' . ($n % 50 + 1) . '-' . ($n % 99 + 1));
        $fijar('T12EMail', $get('T12EMail') === '' ? '' : 'tercero' . ($n % 1000000) . '@example.com');
        foreach (['T12Telefono', 'T12Telefono2', 'T12Celular1', 'T12Celular2'] as $c) {
            $fijar($c, $get($c) === '' ? '' : '300' . str_pad((string) ($n % 10000000), 7, '0', STR_PAD_LEFT));
        }
        foreach (['T12Dv', 'T12LibretaMil', 'T12MatriProf', 'T12WebSite', 'T12Observacion', 'T12CodAlterno',
                  'T12NombreDe', 'T12FechaNace'] as $c) {
            $fijar($c, '');
        }
    } elseif ($tabla === 'T10EMPRESA') {
        $fijar('T10Nombre', $cliente_nombre);
        foreach (['T10Direccion', 'T10Observacion', 'T10WebSite', 'T10NomRepresentante', 'T10NomContador',
                  'T10NomRevisor', 'T10NomTesorero'] as $c) {
            $fijar($c, '');
        }
        foreach (['T10IdeRepresentante', 'T10IdeContador', 'T10IdeRevisor', 'T10IdeTesorero'] as $c) {
            $fijar($c, $get($c) === '' ? '' : anonimo_id($get($c)));
        }
        foreach (SECRETOS as $c) {
            $fijar($c, '');
        }
    } elseif (in_array($tabla, ['T100CUENTA', 'T100CUENTANIIF'], true)) {
        // Los nombres de las cuentas de un tercero llevan su nombre
        $tercero = $get('T100Nit');
        if ($tercero !== '') {
            $fijar('T100Nombre', 'TERCERO ' . anonimo_id($tercero));
            $fijar('T100NombreNIIF', 'TERCERO ' . anonimo_id($tercero));
        }
    } elseif (in_array($tabla, ['T625VENDEDOR', 'T665COBRADOR', 'T656CONDUCTOR'], true)) {
        $col = preg_replace('/^(T\d+).*$/', '$1', $tabla) . 'Nombre';
        $fijar($col, 'PERSONA ' . substr((string) anonimo_num($get($col)), 0, 4));
    } elseif ($tabla === 'T698PAGO') {
        foreach (['T698Nombre', 'T698Nombre1', 'T698Apellido', 'T698Apellido1'] as $c) {
            $fijar($c, '');
        }
    }

    // Reglas genéricas
    foreach ($cols as $i => $c) {
        // Los ids se calculan desde el valor original: los ids que solo difieren por espacios siguen siendo distintos
        $v = $fila[$i];
        if (trim($v) === '') {
            continue;
        }
        if (preg_match(VACIAR_RE, $c)) {
            $fila[$i] = '';
        } elseif (preg_match(USUARIO_RE, $c)) {
            $fila[$i] = 'USR' . substr((string) anonimo_num($v), 0, 3);
        } elseif (preg_match(ID_RE, $c) && !preg_match(NO_ID_RE, $c) && ($largos[$c] ?? 0) >= 10) {
            $fila[$i] = anonimo_id($v);
        }
    }
    return $fila;
}

// ----------------------------------------------------------------------------
// Argumentos
// ----------------------------------------------------------------------------

$o = getopt('', ['client:', 'name:', 'mdb:', 'company:', 'anonimizar', 'replace', 'ayuda']);
if ($o === false || isset($o['ayuda']) || !isset($o['cliente'], $o['nombre'], $o['mdb'])) {
    echo USO;
    exit(isset($o['ayuda']) ? 0 : 1);
}
$codigo_cliente = (string) $o['cliente'];
$nombre = trim((string) $o['nombre']);
$mdb = (string) $o['mdb'];
$empresa = (string) ($o['empresa'] ?? '1');
$anonimo = isset($o['anonimizar']);

if (!preg_match(SORI_CLIENTE_RE, $codigo_cliente)) {
    detener('invalid client code; use lowercase letters and digits');
}
if (!preg_match('/^.{1,100}$/us', $nombre)) {
    detener('invalid client name');
}
exigir_comando('mdb-tables');
exigir_comando('mdb-export');
if (!is_file($mdb) || !is_readable($mdb)) {
    detener('database file not readable');
}
if (!preg_match('/^[0-9]{1,5}$/', $empresa)) {
    detener('invalid company code');
}
$mdb_tablas = run_lineas(['mdb-tables', '-1', $mdb]);

// ----------------------------------------------------------------------------
// Base de datos del cliente
// ----------------------------------------------------------------------------

$dbname = 'sori_' . $codigo_cliente;
$ctl = entorno()['BD_NOMBRE'] ?? 'sori';
$root = admin_pdo(null);

$existe = (bool) $root->query("SHOW DATABASES LIKE '" . $dbname . "'")->fetch();
if ($existe && !isset($o['replace'])) {
    detener("database $dbname already exists; use --replace to delete it first");
}
if ($existe) {
    $root->exec("DROP DATABASE `$dbname`");
    salida("Deleted old database $dbname");
}
$root->exec("CREATE DATABASE `$dbname` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$pdo = admin_pdo($dbname);
$sql = file_get_contents(__DIR__ . '/../bd/esquema.sql');
foreach (preg_split('/;\s*\n/', $sql) as $stmt) {
    $stmt = trim((string) preg_replace('/^--.*$/m', '', $stmt));
    if ($stmt !== '') {
        $pdo->exec($stmt);
    }
}
salida('Schema created');

// ----------------------------------------------------------------------------
// Datos
// ----------------------------------------------------------------------------

$pdo->exec('SET SESSION foreign_key_checks = 0, unique_checks = 0');
$destino = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$total = 0;
$fallo = [];
$incompleto = [];

foreach ($mdb_tablas as $tabla) {
    if ($anonimo && (in_array($tabla, OMITIR_ANON, true) || preg_match(OMITIR_ANON_RE, $tabla))) {
        continue;
    }
    if (!in_array($tabla, $destino, true)) {
        $incompleto[] = "table $tabla is not in the schema; its data was not loaded";
        continue;
    }
    $tipos = [];
    $largos = [];
    $st = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH AS len FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
    $st->execute([$dbname, $tabla]);
    foreach ($st->fetchAll() as $c) {
        $tipos[$c['COLUMN_NAME']] = $c['DATA_TYPE'];
        $largos[$c['COLUMN_NAME']] = (int) $c['len'];
    }

    $p = proc_open(['mdb-export', '-D', '%Y-%m-%d', '-T', '%Y-%m-%d %H:%M:%S', '-b', 'hex', $mdb, $tabla],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias);
    $cols = fgetcsv($tuberias[1], 0, ',', '"', '');
    if (!is_array($cols) || $cols === [null]) {
        proc_close($p);
        continue;
    }
    $cols = array_map('strval', $cols);
    $ncols = count($cols);
    // Otra versión del programa puede tener columnas que este esquema no tiene: se omiten y se avisa
    $conservar = array_keys(array_filter($cols, static fn($c) => isset($tipos[$c])));
    $omitido = $ncols - count($conservar);
    if ($omitido > 0) {
        $incompleto[] = "table $tabla: $omitido column(s) not in the schema were not loaded";
    }
    $malo = 0;
    $todas_cols = $cols;
    $cols = array_map(static fn($i) => $todas_cols[$i], $conservar);
    $texto = array_map(static fn($c) => in_array($tipos[$c] ?? 'varchar', ['varchar', 'char', 'text', 'longtext', 'mediumtext', 'tinytext'], true), $cols);
    $empresa_id = null;
    foreach ($cols as $i => $c) {
        if (preg_match('/CodEmpresa$/i', $c)) {
            $empresa_id = $i;
            break;
        }
    }

    $colsql = '`' . implode('`,`', $cols) . '`';
    // Las columnas binarias llegan como texto hexadecimal
    $uno = '(' . implode(',', array_map(static fn($c) => in_array($tipos[$c], TIPOS_BLOB, true) ? 'UNHEX(?)' : '?', $cols)) . ')';
    $lote = [];
    $n = 0;
    $flush = static function () use (&$lote, $pdo, $tabla, $colsql, $uno): void {
        if (!$lote) {
            return;
        }
        $argumentos = [];
        foreach ($lote as $r) {
            array_push($argumentos, ...$r);
        }
        $pdo->prepare("INSERT INTO `$tabla` ($colsql) VALUES " . implode(',', array_fill(0, count($lote), $uno)))->execute($argumentos);
        $lote = [];
    };

    try {
        $pdo->beginTransaction();
        while (($fila = fgetcsv($tuberias[1], 0, ',', '"', '')) !== false) {
            if (count($fila) !== $ncols) {
                $malo++;
                continue;
            }
            if ($omitido > 0) {
                $fila = array_map(static fn($i) => $fila[$i], $conservar);
            }
            if ($empresa_id !== null && $fila[$empresa_id] !== $empresa) {
                continue;
            }
            if ($anonimo) {
                $fila = anonimo_fila($tabla, $cols, $fila, $nombre, $largos);
            }
            foreach ($fila as $i => $v) {
                if ($v === '' && !$texto[$i]) {
                    $fila[$i] = null;
                }
            }
            $lote[] = $fila;
            $n++;
            if (count($lote) >= LOTE) {
                $flush();
            }
        }
        $flush();
        $pdo->commit();
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $fallo[$tabla] = substr($ex->getMessage(), 0, 120);
        $n = 0;
    }
    fclose($tuberias[1]);
    proc_close($p);
    if ($malo > 0) {
        $incompleto[] = "table $tabla: $malo malformed row(s) were not loaded";
    }
    if ($n > 0) {
        salida(sprintf('%-28s %9d rows', $tabla, $n));
        $total += $n;
    }
}
salida("Rows loaded: $total");
foreach ($incompleto as $nota) {
    fwrite(STDERR, "WARNING: $nota\n");
}
foreach ($fallo as $t => $msg) {
    fwrite(STDERR, "ERROR: table $t failed: $msg\n");
}

// ----------------------------------------------------------------------------
// Cliente y primer usuario
// ----------------------------------------------------------------------------

$ctlpdo = admin_pdo($ctl);
$ctlpdo->prepare('INSERT INTO sori_clientes (codigo_cliente, nombre) VALUES (?, ?) ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), activo = 1')
    ->execute([$codigo_cliente, $nombre]);
$cliente_id = (int) $ctlpdo->query("SELECT id FROM sori_clientes WHERE codigo_cliente = " . $ctlpdo->quote($codigo_cliente))->fetchColumn();

$st = $ctlpdo->prepare('SELECT COUNT(*) FROM sori_usuarios WHERE usuario = ?');
$st->execute([$codigo_cliente]);
if ((int) $st->fetchColumn() === 0) {
    $alfabeto = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $clave = '';
    for ($i = 0; $i < 16; $i++) {
        $clave .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }
    $ctlpdo->prepare("INSERT INTO sori_usuarios (cliente_id, usuario, nombre, clave_hash, rol) VALUES (?, ?, ?, ?, 'admin')")
        ->execute([$cliente_id, $codigo_cliente, 'Administrador ' . $nombre, password_hash($clave, PASSWORD_DEFAULT)]);
    salida('');
    salida("Client user: $codigo_cliente");
    salida("Password:    $clave");
    salida('Shown only now. Store it in a safe place.');
} else {
    salida("User $codigo_cliente already exists; password unchanged");
}

// Un estado distinto de cero significa que algunos datos no se cargaron
exit($fallo || $incompleto ? 1 : 0);
