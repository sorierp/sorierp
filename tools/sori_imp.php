<?php
// SORI importer: creates a client and loads it from the data of the program it replaces.
// It detects the source: an Access (.mdb) file is PuntoSoftware (every table, as it is); a folder of FoxPro .DBF files is Agil
// (the setup of the demo, then masters and sales invoices).
// FILE: tools/sori_imp.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
// The installation has app/ next to tools/; the repository keeps it inside web/
require is_file(__DIR__ . '/../app/core/library.php') ? __DIR__ . '/../app/core/library.php' : __DIR__ . '/../web/app/core/library.php';

const BATCH = 500;
const USAGE = <<<TXT
Usage: sudo php sori_imp.php --client CODE --name "NAME" --source PATH [--replace] [more options]

    --client     Client code: lowercase letters and digits, 2 to 30 (database sori_CODE)
    --name       Client name shown in the interface
    --source     What to import; the type is detected:
                   a .mdb file                      PuntoSoftware (Access database): every table, as it is
                   a folder with .DBF files         Agil: the folder of the installation (with COMUNES and the company folder)
                                                    or the COMUNES folder itself
    --replace    First drop the client database if it already exists
    --company    Company code to import (default 1); the other companies of the source are skipped

  PuntoSoftware
    --anonymize  Demo only: replaces identity and contact data of third parties,
                 blanks the secrets and skips the users, the audit log and the report tables.
                 Without this option, every table is copied as is.

  Agil
    --datos      Folder with the company .DBF files. When omitted, the importer looks for VENTAS.DBF inside the source.
                 Without a company folder, it loads only master data and opening stock.
                 With those files available, it also loads sales, purchases, balances, returns, delivery notes and yearly accounting.
                 The importer uses bd/template.mdb for the technical catalogs. Company data comes from Agil.

TXT;

// A normal migration copies every table. Only --anonymize skips these: the users and passwords
// of the previous program, the audit log and the report work tables hold names or secrets.
const ANON_SKIP = ['CUSUARIO', 'CAUDITORIA', 'CGRUPOSXUSUARIO', 'SORI_CONCILIACION'];
const ANON_SKIPRE = '/^(RPT_|TOTALES_UPD$)/';
// These catalogs can contain repeated copies of the same Access record.
const EXACT_DUPLICATE_CATALOGS = ['CIDEAVERSION', 'CUSUARIO', 'T53FORMATOEXOGENA'];
// Leftovers of MG 2025.mdb checked on 2026-12-03: pasted-error rows, a stray copy of T10EMPRESA and a price-list column that is zero in every row.
const DISCARDED_TABLES = ['Errores de pegado', 'T10EMPRESA-mala'];
const DISCARDED_COLUMNS = ['T630LISTAVALORES' => ['F11']];
const BLOB_TYPES = ['blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary'];

// Columns that hold the document of a third party (NIT or similar) and keep its relations
const ID_RE = '/(Nit|CodTercero|CodProveedor|CodCliente|Tercero|TerceroAdic|TerceroRemite|TerceroDestino|NitBeneficiario|Infractor|Documento)$/i';
// Columns with the previous program user who typed a record
const USER_RE = '/(Digita|Usuario|Cajero)$/i';
const NO_ID_RE = '/(Clase|Tipo|Califica)/i';
// Columns that are blanked with --anonymize
const BLANK_RE = '/(NomOtroTercero|ObservaOtroTercero|NomNit|NombreCheque|Telefono|Celular|EMail|Correo|Fax|Foto|Huella|Logotipo)/i';
// Secrets of the company row, which are blanked with --anonymize
const SECRETS = ['T10ClaveTecnica', 'T10ClaveTecnicaF', 'T10Licencia', 'T10LicenciaFact', 'T10Token', 'T10POS', 'T10NCPOS', 'T10NDPOS'];

function out(string $s): void
{
    echo $s, "\n";
}

function stop(string $s): never
{
    fwrite(STDERR, date('Y-m-d H:i:s') . " ERROR: $s -abort\n");
    exit(1);
}

// The Access reader comes from the mdbtools package
function need_cmd(string $cmd): void
{
    foreach (explode(':', (string) getenv('PATH')) as $dir) {
        if (is_executable("$dir/$cmd")) {
            return;
        }
    }
    stop("$cmd not found; install the mdbtools package");
}

// Run a command without a shell and return the lines of its output
function run_lines(array $cmd): array
{
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
        stop('cannot run ' . $cmd[0]);
    }
    $text = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($p) !== 0) {
        stop($cmd[0] . ' failed');
    }
    return $text === '' ? [] : explode("\n", rtrim($text, "\n"));
}

// Check the company in the source before creating or replacing its database.
function mdb_has_company(string $mdb, string $company): bool
{
    $p = proc_open(['mdb-export', '-D', '%Y-%m-%d', '-T', '%Y-%m-%d %H:%M:%S', '-b', 'hex', $mdb, 'T10EMPRESA'],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) {
        stop('cannot read companies from the Access database');
    }
    $cols = fgetcsv($pipes[1], 0, ',', '"', '');
    $index = is_array($cols) ? array_search('T10CodEmpresa', $cols, true) : false;
    $found = false;
    while (($row = fgetcsv($pipes[1], 0, ',', '"', '')) !== false) {
        if ($index !== false && count($row) === count($cols) && $row[$index] === $company) {
            $found = true;
        }
    }
    fclose($pipes[1]);
    if (proc_close($p) !== 0 || $index === false) {
        stop('cannot read companies from the Access database');
    }
    return $found;
}

function admin_pdo(?string $dbname): PDO
{
    $c = env();
    $dsn = 'mysql:host=' . ($c['DB_HOST'] ?? '127.0.0.1') . ';charset=utf8mb4';
    if (!empty($c['DB_SOCKET'])) {
        $dsn = 'mysql:unix_socket=' . $c['DB_SOCKET'] . ';charset=utf8mb4';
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
// Anonymization
// ----------------------------------------------------------------------------

$exit_row = random_bytes(16);

function anon_num(string $v): int
{
    global $exit_row;
    return (int) hexdec(substr(hash('sha256', $exit_row . $v), 0, 10));
}

// The same input gives the same output in every table, so relations keep working
function anon_id(string $v): string
{
    return (string) (1000000000 + anon_num($v) % 8999999999);
}

function anon_user(string $v): string
{
    global $exit_row;
    return 'USR' . substr(hash('sha256', $exit_row . $v), 0, 16);
}

// $largos: maximum length of each text column. Columns shorter than an id hold flags.
function anon_row(string $table, array $cols, array $row, string $client_name, array $lengths): array
{
    $first = ['ANA', 'LUIS', 'MARIA', 'JOSE', 'CARLOS', 'LAURA', 'JUAN', 'SOFIA', 'PEDRO', 'LUCIA',
              'ANDRES', 'PAULA', 'DIEGO', 'CAMILA', 'MIGUEL', 'VALERIA', 'JORGE', 'DANIELA', 'FELIPE', 'NATALIA'];
    $last = ['GARCIA', 'RODRIGUEZ', 'MARTINEZ', 'LOPEZ', 'GOMEZ', 'PEREZ', 'SANCHEZ', 'RAMIREZ', 'TORRES', 'DIAZ',
             'VARGAS', 'CASTRO', 'ROJAS', 'MORENO', 'JIMENEZ', 'ORTIZ', 'SILVA', 'RUIZ', 'MEDINA', 'HERRERA'];
    $idx = array_flip($cols);
    // The previous system stores a space as the empty value, so values are trimmed
    $get = static fn(string $c): string => isset($idx[$c]) ? trim($row[$idx[$c]]) : '';
    $set_value = static function (string $c, string $v) use (&$row, $idx): void {
        if (isset($idx[$c])) {
            $row[$idx[$c]] = $v;
        }
    };

    // The rules of each table apply to the original values, before the generic ones
    if ($table === 'T12TERCERO') {
        $n = anon_num($get('T12Nit') . $get('T12Nombre') . $get('T12RazonSocial'));
        $company = $get('T12RazonSocial') !== '';
        $set_value('T12RazonSocial', $company ? 'EMPRESA ' . substr((string) $n, 0, 6) : '');
        $set_value('T12Nombre', $company ? '' : $first[$n % 20]);
        $set_value('T12Nombre2', $company ? '' : $first[intdiv($n, 8000) % 20]);
        $set_value('T12Apellido', $company ? '' : $last[intdiv($n, 20) % 20]);
        $set_value('T12Apellido2', $company ? '' : $last[intdiv($n, 400) % 20]);
        $set_value('T12Direccion', $get('T12Direccion') === '' ? '' : 'CALLE ' . ($n % 90 + 1) . ' # ' . ($n % 50 + 1) . '-' . ($n % 99 + 1));
        $set_value('T12EMail', $get('T12EMail') === '' ? '' : 'tercero' . ($n % 1000000) . '@example.com');
        foreach (['T12Telefono', 'T12Telefono2', 'T12Celular1', 'T12Celular2'] as $c) {
            $set_value($c, $get($c) === '' ? '' : '300' . str_pad((string) ($n % 10000000), 7, '0', STR_PAD_LEFT));
        }
        foreach (['T12Dv', 'T12LibretaMil', 'T12MatriProf', 'T12WebSite', 'T12Observacion', 'T12CodAlterno',
                  'T12NombreDe', 'T12FechaNace'] as $c) {
            $set_value($c, '');
        }
    } elseif ($table === 'T10EMPRESA') {
        $set_value('T10Nombre', $client_name);
        foreach (['T10Nit', 'T10Telefono', 'T10EMail', 'T10Resolucion', 'T10ObservacionFact1', 'T10ObservacionFact2',
                  'T10Direccion', 'T10Observacion', 'T10WebSite', 'T10NomRepresentante', 'T10NomContador',
                  'T10NomRevisor', 'T10NomTesorero'] as $c) {
            $set_value($c, '');
        }
        foreach (['T10IdeRepresentante', 'T10IdeContador', 'T10IdeRevisor', 'T10IdeTesorero'] as $c) {
            $set_value($c, $get($c) === '' ? '' : anon_id($get($c)));
        }
        foreach (SECRETS as $c) {
            $set_value($c, '');
        }
    } elseif (in_array($table, ['T100CUENTA', 'T100CUENTANIIF'], true)) {
        // The account names of a third party carry its name
        $tercero = $get('T100Nit');
        if ($tercero !== '') {
            $set_value('T100Nombre', 'TERCERO ' . anon_id($tercero));
            $set_value('T100NombreNIIF', 'TERCERO ' . anon_id($tercero));
        }
    } elseif (in_array($table, ['T625VENDEDOR', 'T665COBRADOR', 'T656CONDUCTOR'], true)) {
        $col = preg_replace('/^(T\d+).*$/', '$1', $table) . 'Nombre';
        $set_value($col, 'PERSONA ' . substr((string) anon_num($get($col)), 0, 4));
    } elseif ($table === 'T698PAGO') {
        foreach (['T698Nombre', 'T698Nombre1', 'T698Apellido', 'T698Apellido1'] as $c) {
            $set_value($c, '');
        }
    }

    // Generic rules
    $sori_table = str_starts_with($table, 'SORI_');
    foreach ($cols as $i => $c) {
        // Ids are computed from the original value: ids that differ only by spaces stay different
        $v = $row[$i];
        if (trim($v) === '') {
            continue;
        }
        if (preg_match(BLANK_RE, $c)) {
            $row[$i] = '';
        } elseif (preg_match(USER_RE, $c)) {
            $row[$i] = anon_user($v);
        } elseif ($sori_table && $c === 'Persona') {
            $row[$i] = 'PERSONA ' . substr((string) anon_num($v), 0, 6);
        } elseif ($sori_table && $c === 'Documento') {
            // The SORI accounting document number is a foreign key, not a third-party ID.
            continue;
        } elseif ((preg_match(ID_RE, $c) || ($sori_table && $c === 'Cliente')) && !preg_match(NO_ID_RE, $c) && ($lengths[$c] ?? 0) >= 10) {
            $row[$i] = anon_id($v);
        }
    }
    return $row;
}

// ----------------------------------------------------------------------------
// Agil: masters and sales invoices
// ----------------------------------------------------------------------------

// Read and validate the header before loading any records.
function dbf_header($f, string $path): array
{
    $h = fread($f, 32);
    if ($h === false || strlen($h) !== 32) {
        throw new RuntimeException("Incomplete DBF header: $path");
    }
    $count = unpack('V', substr($h, 4, 4))[1];
    $header_len = unpack('v', substr($h, 8, 2))[1];
    $row_len = unpack('v', substr($h, 10, 2))[1];
    $size = fstat($f)['size'];
    if ($header_len < 33 || $row_len < 1 || $size < $header_len + $count * $row_len) {
        throw new RuntimeException("Incomplete DBF records: $path");
    }
    $fields = [];
    $pos = 1;
    while (ftell($f) < $header_len) {
        $first = fread($f, 1);
        if ($first === "\r") {
            return [$count, $header_len, $row_len, $fields];
        }
        if ($first === false || $first === '' || ftell($f) + 31 > $header_len) {
            break;
        }
        $d = $first . fread($f, 31);
        if (strlen($d) !== 32) {
            break;
        }
        $len = ord($d[16]);
        if ($len === 0 || $pos + $len > $row_len) {
            throw new RuntimeException("Invalid DBF field width: $path");
        }
        $fields[] = [strtolower(rtrim(substr($d, 0, 11), "\0")), $d[11], $len, $pos];
        $pos += $len;
    }
    throw new RuntimeException("Incomplete DBF field descriptors: $path");
}

// Rows of a FoxPro table as arrays of text (lowercase column names). Deleted rows are skipped.
function dbf_rows(string $path): Generator
{
    $f = fopen($path, 'rb');
    if ($f === false) {
        throw new RuntimeException("Cannot open DBF: $path");
    }
    try {
        [$count, $header_len, $row_len, $fields] = dbf_header($f, $path);
        fseek($f, $header_len);
        for ($i = 0; $i < $count; $i++) {
            $rec = fread($f, $row_len);
            if ($rec === false || strlen($rec) < $row_len) {
                throw new RuntimeException("Incomplete DBF record: $path");
            }
            if ($rec[0] === '*') {
                continue;
            }
            $row = [];
            foreach ($fields as [$name, $type, $len, $at]) {
                $raw = substr($rec, $at, $len);
                $row[$name] = match ($type) {
                    'C' => trim((string) iconv('CP1252', 'UTF-8//TRANSLIT//IGNORE', rtrim($raw, " \0"))),
                    'N', 'F' => trim($raw),
                    'Y' => (string) (unpack('q', $raw)[1] / 10000),
                    'D' => strlen(trim($raw)) === 8 && trim($raw) !== '00000000' ? substr($raw, 6, 2) . '/' . substr($raw, 4, 2) . '/' . substr($raw, 0, 4) : '',
                    'L' => in_array($raw, ['T', 't', 'Y', 'y'], true) ? '1' : '0',
                    'I' => (string) unpack('l', $raw)[1],
                    'T' => ($jd = unpack('l', substr($raw, 0, 4))[1]) > 2440588 ? gmdate('d/m/Y', ($jd - 2440588) * 86400) : '',
                    default => '',
                };
            }
            yield $row;
        }
    } finally {
        fclose($f);
    }
}

// Insert a row; every column the caller does not give is a blank, as the previous program stores it
function insert_row(PDO $pdo, string $table, array $values): void
{
    static $columns = [];
    if (!isset($columns[$table])) {
        foreach ($pdo->query("SHOW COLUMNS FROM $table")->fetchAll() as $col) {
            $columns[$table][$col['Field']] = preg_match('/^varchar\((\d+)\)/', $col['Type'], $m) ? (int) $m[1] : 0;
        }
    }
    $row = array_fill_keys(array_keys($columns[$table]), ' ');
    foreach ($values as $k => $v) {
        // A value longer than its column is cut, as the previous program does
        $limit = $columns[$table][$k] ?? 0;
        $row[$k] = $v === '' ? ' ' : ($limit > 0 ? (string) iconv_substr((string) $v, 0, $limit, 'UTF-8') : $v);
    }
    $pdo->prepare("INSERT INTO $table (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
}

// A number as text that fits a column of $limit characters: up to $decimals decimals without trailing zeros; null if it does not fit
function fit(float $n, int $limit, int $decimals = 4): ?string
{
    for ($d = $decimals; $d >= 0; $d--) {
        $text = number_format($n, $d, '.', '');
        $text = str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
        if (strlen($text) <= $limit) {
            return $text === '-0' ? '0' : $text;
        }
    }
    return null;
}

// One product at one price is one line of an invoice: join the repeated lines of the source.
// Lines at different prices are sales already made and stay. Returns [lines removed, groups left as they were].
function join_invoice_lines(PDO $pdo): array
{
    $same = ['T605CodConcepto', 'T605CodCentro', 'T605PorcIVA', 'T605PorcIVA2', 'T605SubCodConcepto', 'T605Fecha', 'T605Tercero',
        'T605FechaVence', 'T605Lote', 'T605ImpuestoAdic', 'T605PorcImpAdic', 'T605TerceroAdic'];
    $sums = ['T605ValorIVA', 'T605Descuento', 'T605ValorPagado', 'T605ValorIVA2', 'T605BaseImpAdic', 'T605ValorImpAdic'];
    $key = 'T605CodEmpresa, T605Prefijo, T605NumFactura';
    $columns = implode(', ', $same);
    $repeated = $pdo->query("SELECT $key, $columns, ROUND(T605Valor, 4) AS price FROM T605FACTURADETALLE
        GROUP BY $key, $columns, price HAVING COUNT(*) > 1")->fetchAll();
    $where = 'T605CodEmpresa = ? AND T605Prefijo = ? AND T605NumFactura = ?';
    $read = $pdo->prepare("SELECT * FROM T605FACTURADETALLE WHERE $where ORDER BY CAST(T605Consecutivo AS UNSIGNED)");
    $row_key = "$where AND T605Consecutivo = ? AND T605Digita = ?";
    $delete = $pdo->prepare("DELETE FROM T605FACTURADETALLE WHERE $row_key");
    $update = $pdo->prepare('UPDATE T605FACTURADETALLE SET T605Cantidad = ?, T605ValorCosto = ?, T605Observacion = ?, '
        . implode(' = ?, ', $sums) . " = ? WHERE $row_key");
    $removed = 0;
    $left = 0;
    $pdo->beginTransaction();
    foreach ($repeated as $g) {
        $read->execute([$g['T605CodEmpresa'], $g['T605Prefijo'], $g['T605NumFactura']]);
        $rows = array_values(array_filter($read->fetchAll(), static function (array $r) use ($g, $same): bool {
            foreach ($same as $column) {
                if ((string) $r[$column] !== (string) $g[$column]) {
                    return false;
                }
            }
            return abs(round(money((string) $r['T605Valor']), 4) - (float) $g['price']) < 0.00001;
        }));
        if (count($rows) < 2) {
            continue;
        }
        $price = money((string) $rows[0]['T605Valor']);
        foreach ($rows as $row) {
            if (money((string) $row['T605Valor']) !== $price) {
                $left++;
                continue 2;
            }
        }
        $total = static fn(string $column): float => array_sum(array_map(static fn(array $r): float => money((string) $r[$column]), $rows));
        $quantity = $total('T605Cantidad');
        $text = fit($quantity, 5, 2);
        // The quantity column holds 5 characters: a sum that does not fit exactly keeps its lines
        if ($text === null || abs((float) $text - $quantity) > 0.00001) {
            $left++;
            continue;
        }
        $total_cost = array_sum(array_map(static fn(array $r): float => money((string) $r['T605Cantidad']) * money((string) $r['T605ValorCosto']), $rows));
        $cost = $quantity == 0.0 ? money((string) $rows[0]['T605ValorCosto']) : $total_cost / $quantity;
        $stored_cost = fit($cost, 15, 6);
        // The weighted unit cost must preserve the cost of the original lines.
        if ($stored_cost === null || abs((float) $stored_cost * $quantity - $total_cost) > 0.00000001) {
            $left++;
            continue;
        }
        $notes = implode('; ', array_unique(array_filter(array_map(static fn(array $r): string => trim((string) $r['T605Observacion']), $rows), 'strlen')));
        $values = [$text, $stored_cost, $notes === '' ? ' ' : $notes];
        foreach ($sums as $column) {
            $sum = $total($column);
            $stored = fit($sum, $column === 'T605ValorPagado' ? 20 : 15, 6);
            if ($stored === null || abs((float) $stored - $sum) > 0.00000001) {
                $left++;
                continue 2;
            }
            $values[] = trim((string) $rows[0][$column]) === '' && $sum == 0.0 ? $rows[0][$column] : $stored;
        }
        // Keep original lines if the merged amounts or observation cannot be stored.
        if (in_array(null, $values, true) || strlen($notes) > 65535) {
            $left++;
            continue;
        }
        $id = static fn(array $r): array => [$r['T605CodEmpresa'], $r['T605Prefijo'], $r['T605NumFactura'], $r['T605Consecutivo'], $r['T605Digita']];
        $update->execute([...$values, ...$id($rows[0])]);
        foreach (array_slice($rows, 1) as $r) {
            $delete->execute($id($r));
            $removed++;
        }
    }
    $pdo->commit();
    return [$removed, $left];
}

function money(string $text): float
{
    return is_numeric($text) ? (float) $text : 0.0;
}

// Insert many rows of one table at once. $rows are arrays of values in the order of $cols.
function insert_batch(PDO $pdo, string $table, array $cols, array $rows): void
{
    if (!$rows) {
        return;
    }
    $one = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $pdo->prepare("INSERT INTO $table (" . implode(',', $cols) . ') VALUES ' . implode(',', array_fill(0, count($rows), $one)))->execute(array_merge(...$rows));
}

// Load the masters of an Agil installation and, with $datos, its historical documents.
function load_agil(PDO $pdo, string $dir, ?string $datos): void
{
    $company = (string) $pdo->query('SELECT T10CodEmpresa FROM T10EMPRESA LIMIT 1')->fetchColumn();
    $season = '1';
    $rejected = [];
    $pdo->beginTransaction();

    // Salespeople
    $n_sellers = 0;
    foreach (dbf_rows(find_ci($dir, 'VENDEDOR.DBF')) as $r) {
        if ($r['vencod'] === '') {
            continue;
        }
        insert_row($pdo, 'T625VENDEDOR', ['T625Codigo' => $r['vencod'], 'T625Nombre' => $r['vennom'] ?? ($r['vendnom'] ?? $r['vencod']), 'T625Activo' => ($r['veninact'] ?? '0') === '1' ? 'N' : 'S']);
        $n_sellers++;
    }

    // Warehouses from the Agil catalog
    $existing = array_column($pdo->query('SELECT T24CodCentro FROM T24CENTROCOSTO')->fetchAll(), 'T24CodCentro');
    $existing = array_map('trim', $existing);
    $n_warehouses = 0;
    foreach (dbf_rows(find_ci($dir, 'BODEGAS.DBF')) as $r) {
        if ($r['bodcod'] !== '' && !in_array($r['bodcod'], $existing, true)) {
            insert_row($pdo, 'T24CENTROCOSTO', ['T24CodEmpresa' => $company, 'T24CodCentro' => $r['bodcod'], 'T24Nombre' => $r['bodnom'] ?? $r['bodcod'], 'T24EsBodega' => 'S']);
            $existing[] = $r['bodcod'];
            $n_warehouses++;
        }
    }

    // Third parties. A NIT that appears twice (customer and supplier) is one third party with two types.
    $types = [];
    foreach ($pdo->query('SELECT T14Codigo, T14Nombre FROM T14TIPOTERCERO')->fetchAll() as $t) {
        $upper = strtoupper($t['T14Nombre']);
        if (str_starts_with($upper, 'CLIENTE')) {
            $types['C'] = $t['T14Codigo'];
        } elseif (str_starts_with($upper, 'PROVEEDOR')) {
            $types['P'] = $t['T14Codigo'];
        }
    }
    // The Agil city code is the department (2 digits) followed by the city (3 digits)
    $cities = array_flip($pdo->query('SELECT CONCAT(TRIM(T20CodDpto), TRIM(T20Codigo)) FROM T20CIUDAD')->fetchAll(PDO::FETCH_COLUMN));
    $seen = [];
    $n_thirds = 0;
    foreach (dbf_rows(find_ci($dir, 'TERCEROS.DBF')) as $r) {
        $nit = $r['ternit'];
        if ($nit === '') {
            $rejected[] = ['tercero', '(sin NIT)', 'documento vacío'];
            continue;
        }
        if (!isset($seen[$nit])) {
            $natural = in_array($r['tertipdoc'], ['CC', 'CE', 'TI', 'PP', 'RC'], true);
            // A few third parties keep the name only in the business name field
            $third_name = $r['ternom'] !== '' ? $r['ternom'] : $r['terrzn'];
            insert_row($pdo, 'T12TERCERO', [
                'T12CodEmpresa' => $company, 'T12Nit' => $nit, 'T12Dv' => $r['terdigver'], 'T12TipoDoc' => $natural ? '13' : '31', 'T12TipoPersona' => $natural ? '0' : '1',
                'T12Nombre' => $natural ? $third_name : '', 'T12RazonSocial' => $natural ? '' : $third_name, 'T12Direccion' => $r['terdir'], 'T12Telefono' => $r['tertel'],
                'T12EMail' => $r['tercorele'], 'T12Cupo' => (string) (int) money($r['tercupo']), 'T12TipoRegimen' => '1', 'T12FechaIngreso' => $r['terfecing'] ?: date('d/m/Y'),
                'T12Pais' => 'CO', 'T12Saldo' => '0', 'T12ReteCompras' => '0', 'T12ReteVentas' => '0', 'T12ReteIVAComp' => '0', 'T12ReteICAComp' => '0',
                'T12ReteIVAVenta' => '0', 'T12ReteICAVenta' => '0', 'T12Vendedor' => $r['vencod'],
            ] + (isset($cities[$r['ciucod']]) ? ['T12CodDpto' => substr($r['ciucod'], 0, 2), 'T12CodCiudad' => substr($r['ciucod'], 2)] : []));
            $seen[$nit] = [];
            $n_thirds++;
        }
        $kind = $r['tertipo'];
        if (isset($types[$kind]) && !in_array($kind, $seen[$nit], true)) {
            insert_row($pdo, 'T13TERCEROPORTIPO', ['T13CodEmpresa' => $company, 'T13Nit' => $nit, 'T13CodTipoTer' => $types[$kind]]);
            $seen[$nit][] = $kind;
        }
    }

    // Items and their price lists. The price of Agil includes VAT, as the lists of SORI.
    $prices = [];
    foreach (dbf_rows(find_ci($dir, 'PRODPRECIOS.DBF')) as $r) {
        // Agil writes list 01 and SORI reads list 1. A zero here does not replace the price of the item card.
        if (money($r['tprvlr']) > 0) {
            $prices[$r['procod']][ltrim($r['tprcod'], '0') ?: $r['tprcod']] = $r['tprvlr'];
        }
    }
    $cost_of = [];
    foreach (dbf_rows(find_ci($dir, 'PRODEXIS.DBF')) as $r) {
        $cost_of[$r['procod']] = $cost_of[$r['procod']] ?? money($r['proprmcto']);
    }
    // Alternate barcodes of Agil: SORI has no table for them, so they go in the detail of the item, where the search of the cash desk finds them
    $alt_codes = [];
    $barcode_file = $datos === null ? null : find_ci($datos, 'PRODBARRA.DBF');
    foreach ($barcode_file === null ? [] : dbf_rows($barcode_file) as $r) {
        // An alternate code that is only signs, or equals the item code, finds nothing new
        if ($r['procod'] !== '' && preg_match('/[0-9A-Za-z]/', $r['procodbar']) && $r['procodbar'] !== $r['procod']) {
            $alt_codes[$r['procod']][] = $r['procodbar'];
        }
    }
    $n_items = 0;
    $n_prices = 0;
    $items = [];
    $item_cost = [];
    $names = [];
    $item_type = [];
    $item_vat = [];
    foreach (dbf_rows(find_ci($dir, 'PRODUCTOS.DBF')) as $r) {
        $code = $r['procod'];
        if ($code === '' || isset($items[$code])) {
            $rejected[] = ['producto', $code ?: '(sin código)', $code === '' ? 'código vacío' : 'código repetido'];
            continue;
        }
        $items[$code] = true;
        $average = ($cost_of[$code] ?? 0.0) > 0 ? $cost_of[$code] : money($r['procosto']);
        $item_cost[$code] = $average;
        $names[$code] = $r['pronom'];
        $item_type[$code] = $r['protipo'] === '1' ? '1' : '2';
        $item_vat[$code] = money($r['proivapor']);
        insert_row($pdo, 'T603CONCEPTO', [
            'T603CodEmpresa' => $company, 'T603Codigo' => $code, 'T603CodTemporada' => $season, 'T603Nombre' => $r['pronom'], 'T603Detalle' => substr(implode(', ', array_unique($alt_codes[$code] ?? [])), 0, 100), 'T603CobroAut' => 'N',
            'T603Imprimir' => $r['proinact'] === '1' ? 'N' : 'S', 'T603Tipo' => $r['protipo'] === '1' ? '1' : '2', 'T603Operacion' => '1', 'T603Peso' => '0',
            'T603ActivaValor' => 'N', 'T603ActivaDescuento' => 'N', 'T603UltValorCompra' => (string) money($r['proultcto']), 'T603CostoPromedio' => (string) $average,
            'T603CostoDigitado' => '0', 'T603UnidadMedida' => '94', 'T603BaseInteres' => 'N', 'T603GrupoCC' => '-1', 'T603UltFlete' => '0', 'T603UltFlete1' => '0', 'T603UltFlete2' => '0',
        ]);
        // Accounting group 1 (merchandise) of the setup, so that the item can be invoiced and posted
        insert_row($pdo, 'T623CONCEPTOxGRUPO', ['T623CodEmpresa' => $company, 'T623CodConcepto' => $code, 'T623CodGrupo' => '1']);
        $n_items++;
        $vat = money($r['proivapor']);
        $list_prices = ['1' => $r['proprecio'], '2' => $r['proprecio2'], '3' => $r['proprecio3'], '4' => $r['proprecio4'], '5' => $r['proprecio5'], '6' => $r['proprecio6']];
        foreach (($prices[$code] ?? []) as $list => $value) {
            $list_prices[$list] = $value;
        }
        foreach ($list_prices as $list => $value) {
            if (money((string) $value) > 0) {
                insert_row($pdo, 'T630LISTAVALORES', ['T630CodEmpresa' => $company, 'T630CodTemporada' => $season, 'T630CodConcepto' => $code, 'T630Codigo' => (string) $list,
                    'T630Valor' => (string) money((string) $value), 'T630ValorIVA' => (string) $vat, 'T630CodTipoIVA' => $vat > 0 ? '0' : '1']);
                $n_prices++;
            }
        }
    }

    // Presentations of Agil with their own price (a box of 100, a roll): SORI has no presentations, so each one becomes
    // an item of its own, as the previous program does with variants. It has its own stock; selling it does not move the base item.
    $variants = 0;
    $presentation_file = find_ci($dir, 'PRODPRESEN.DBF');
    foreach ($presentation_file === null ? [] : dbf_rows($presentation_file) as $r) {
        $base = $r['procod'];
        $price = money($r['proprecio']);
        $equivalence = money($r['undequ']);
        $variant = $base . '-' . $r['undcod'];
        if (!isset($items[$base]) || $equivalence == 1 || $price <= 0 || isset($items[$variant]) || strlen($variant) > 20) {
            continue;
        }
        $items[$variant] = true;
        $variant_cost = $item_cost[$base] * $equivalence;
        insert_row($pdo, 'T603CONCEPTO', [
            'T603CodEmpresa' => $company, 'T603Codigo' => $variant, 'T603CodTemporada' => $season, 'T603Nombre' => $names[$base] . ' - ' . $r['undcod'], 'T603Detalle' => ' ', 'T603CobroAut' => 'N',
            'T603Imprimir' => 'S', 'T603Tipo' => $item_type[$base], 'T603Operacion' => '1', 'T603Peso' => '0',
            'T603ActivaValor' => 'N', 'T603ActivaDescuento' => 'N', 'T603UltValorCompra' => '0', 'T603CostoPromedio' => (string) $variant_cost,
            'T603CostoDigitado' => '0', 'T603UnidadMedida' => '94', 'T603BaseInteres' => 'N', 'T603GrupoCC' => '-1', 'T603UltFlete' => '0', 'T603UltFlete1' => '0', 'T603UltFlete2' => '0',
        ]);
        insert_row($pdo, 'T623CONCEPTOxGRUPO', ['T623CodEmpresa' => $company, 'T623CodConcepto' => $variant, 'T623CodGrupo' => '1']);
        $vat = $item_vat[$base];
        insert_row($pdo, 'T630LISTAVALORES', ['T630CodEmpresa' => $company, 'T630CodTemporada' => $season, 'T630CodConcepto' => $variant, 'T630Codigo' => '1',
            'T630Valor' => (string) $price, 'T630ValorIVA' => (string) $vat, 'T630CodTipoIVA' => $vat > 0 ? '0' : '1']);
        $n_items++;
        $n_prices++;
        $variants++;
    }

    // Warehouse stock: what Agil has now enters as opening stock at its average cost (a negative one ends at zero, see tables.sql).
    // Agil can keep several rows for the same item and warehouse; they are added up, with the cost weighted by quantity.
    $stock = [];
    foreach (dbf_rows(find_ci($dir, 'PRODEXIS.DBF')) as $r) {
        $code = $r['procod'];
        $warehouse = $r['bodcod'];
        if (!isset($items[$code])) {
            $rejected[] = ['existencia', $code . '/' . $warehouse, 'el producto no existe'];
            continue;
        }
        if (!in_array($warehouse, $existing, true)) {
            $rejected[] = ['existencia', $code . '/' . $warehouse, 'bodega desconocida'];
            continue;
        }
        $quantity = money($r['existen']);
        if (abs($quantity) > 1000000) {
            $rejected[] = ['existencia', $code . '/' . $warehouse, 'cantidad fuera de rango (' . $quantity . '): revisar en Ágil'];
            continue;
        }
        $cost = money($r['proprmcto']) > 0 ? money($r['proprmcto']) : $item_cost[$code];
        $stock[$code][$warehouse] ??= [0.0, 0.0];
        $stock[$code][$warehouse][0] += $quantity;
        $stock[$code][$warehouse][1] += $quantity * $cost;
    }
    $n_stock = 0;
    $units = 0.0;
    $value = 0.0;
    foreach ($stock as $code => $by_warehouse) {
        foreach ($by_warehouse as $warehouse => [$quantity, $amount]) {
            // A zero is also a recorded stock: without its row the screens cannot tell it from an item with none
            $total = abs($amount);
            insert_row($pdo, 'T637TOTALES', ['T637CodEmpresa' => $company, 'T637CodConcepto' => $code, 'T637CodCentro' => $warehouse,
                'T637CantEntrada' => $quantity > 0 ? (string) $quantity : '0', 'T637TotalEntrada' => $quantity > 0 ? (string) $total : '0',
                'T637CantSalida' => $quantity < 0 ? (string) -$quantity : '0', 'T637TotalSalida' => $quantity < 0 ? (string) $total : '0']);
            $n_stock++;
            $units += $quantity;
            $value += $quantity > 0 ? $total : -$total;
        }
    }
    $pdo->commit();

    // Sales invoices (--datos)

    $sales = ['invoices' => 0, 'cancelled' => 0, 'credit' => 0, 'lines' => 0, 'total' => 0.0, 'no_header' => 0];
    if ($datos !== null) {
        // Prefixes
        $names = [];
        foreach (dbf_rows(find_ci($datos, 'PREFIJOS.DBF')) as $r) {
            $names[$r['prfcod']] = $r['prfnom'];
        }
        $known = array_map('trim', array_column($pdo->query('SELECT T629Codigo FROM T629PREFIJO')->fetchAll(), 'T629Codigo'));
        // How each invoice was paid: credit (CR), cancelled (AN) or cash
        $paid_by = [];
        foreach (dbf_rows(find_ci($datos, 'VENTASPAG.DBF')) as $r) {
            $key = $r['prfcod'] . '|' . $r['vtanum'];
            $paid_by[$key] = ($paid_by[$key] ?? '') === 'CR' ? 'CR' : $r['fpgcod'];
        }
        $header_cols = array_column($pdo->query('SHOW COLUMNS FROM T604FACTURA')->fetchAll(), 'Field');
        $line_cols = array_column($pdo->query('SHOW COLUMNS FROM T605FACTURADETALLE')->fetchAll(), 'Field');
        $header_default = array_fill_keys($header_cols, ' ');
        $line_default = array_fill_keys($line_cols, ' ');
        $limit = [];
        foreach (['T604FACTURA', 'T605FACTURADETALLE'] as $table) {
            foreach ($pdo->query("SHOW COLUMNS FROM $table")->fetchAll() as $col) {
                $limit[$col['Field']] = preg_match('/^varchar\((\d+)\)/', $col['Type'], $m) ? (int) $m[1] : 255;
            }
        }
        $pdo->beginTransaction();
        $batch = [];
        $keys = [];
        // Invoices that still hold the merchandise of a delivery note: cancelled ones release it
        $billed = [];
        foreach (dbf_rows(find_ci($datos, 'VENTAS.DBF')) as $r) {
            $prefix = $r['prfcod'];
            $number = (string) (int) $r['vtanum'];
            $key = $prefix . '|' . $r['vtanum'];
            if ($prefix === '' || $number === '0' || isset($keys[$key])) {
                $rejected[] = ['factura', $prefix . '-' . $r['vtanum'], $prefix === '' || $number === '0' ? 'prefijo o número vacío' : 'factura repetida'];
                continue;
            }
            $keys[$key] = money($r['vtavlrdes']) > 0;
            if (!in_array($prefix, $known, true)) {
                insert_row($pdo, 'T629PREFIJO', ['T629Codigo' => $prefix, 'T629Nombre' => $names[$prefix] ?? $prefix]);
                $known[] = $prefix;
            }
            $how = $paid_by[$key] ?? 'EF';
            $cancelled = $r['vtaestado'] === '1' || $how === 'AN';
            $credit = $how === 'CR';
            $total = round(money($r['vtasubtot']) - money($r['vtavlrdes']) + money($r['vtavlriva']), 0);
            $date = DateTimeImmutable::createFromFormat('!d/m/Y', $r['vtafec']);
            $due = $date === false ? $r['vtafec'] : $date->modify('+' . (int) $r['vtaplazo'] . ' days')->format('d/m/Y');
            $withheld = round(money($r['vtaretfte']), 0);
            $texts = ['T604Total' => fit($total, $limit['T604Total'], 0), 'T604TotalIVA' => fit(money($r['vtavlriva']), $limit['T604TotalIVA'], 2),
                'T604TotalDescuento' => fit(money($r['vtavlrdes']), $limit['T604TotalDescuento'], 2), 'T604Retencion' => fit($withheld, $limit['T604Retencion'], 0)];
            if (in_array(null, $texts, true)) {
                $rejected[] = ['factura', $prefix . '-' . $number, 'un valor no cabe en la columna'];
                unset($keys[$key]);
                continue;
            }
            $row = array_merge($header_default, [
                'T604CodEmpresa' => $company, 'T604Prefijo' => $prefix, 'T604NumFactura' => $number, 'T604Fecha' => $r['vtafec'], 'T604CodTercero' => $r['tercod'],
                'T604Total' => $texts['T604Total'], 'T604TotalIVA' => $texts['T604TotalIVA'], 'T604TotalDescuento' => $texts['T604TotalDescuento'],
                'T604CodFormaPago' => $credit ? ((int) $r['vtaplazo'] >= 60 ? '3' : '2') : '1', 'T604Cancelado' => $cancelled ? 'S' : 'N', 'T604FechaVence' => $due,
                'T604Vendedor' => $r['vencod'], 'T604Digita' => 'AGIL', 'T604Impresa' => 'S', 'T604PorcRetencion' => '0', 'T604Retencion' => $texts['T604Retencion'],
                'T604PorcReteIVA' => '0', 'T604ReteIVA' => '0', 'T604PorcReteICA' => '0', 'T604ReteICA' => '0', 'T604ValorPagado' => $texts['T604Retencion'], 'T604Moneda' => 'COP',
            ]);
            $batch[] = array_values($row);
            if (!$cancelled) {
                $billed[$key] = true;
            }
            $sales['invoices']++;
            $sales['cancelled'] += $cancelled ? 1 : 0;
            $sales['credit'] += $credit ? 1 : 0;
            $sales['total'] += $cancelled ? 0 : $total;
            if (count($batch) >= 500) {
                insert_batch($pdo, 'T604FACTURA', $header_cols, $batch);
                $batch = [];
            }
        }
        insert_batch($pdo, 'T604FACTURA', $header_cols, $batch);
        $batch = [];
        $line_no = [];
        foreach (dbf_rows(find_ci($datos, 'VENTASDET.DBF')) as $r) {
            $key = $r['prfcod'] . '|' . $r['vtanum'];
            if (!isset($keys[$key])) {
                $sales['no_header']++;
                continue;
            }
            $quantity = money($r['vtacant']);
            $base = money($r['vtavlruni']);
            $rate = money($r['vtaporiva']);
            // Agil applies a line discount only when the invoice header has it too
            $discount = $keys[$key] ? money($r['vtavlrdes']) : 0.0;
            $texts = ['T605Cantidad' => fit($quantity, $limit['T605Cantidad'], 2), 'T605Valor' => fit($base, $limit['T605Valor'], 4),
                'T605ValorIVA' => fit(round(($quantity * $base - $discount) * $rate / 100, 2), $limit['T605ValorIVA'], 2), 'T605Descuento' => fit($discount, $limit['T605Descuento'], 2),
                'T605PorcIVA' => fit($rate, $limit['T605PorcIVA'], 2), 'T605ValorCosto' => fit(money($r['vtacosto']), $limit['T605ValorCosto'], 4)];
            if (in_array(null, $texts, true)) {
                $rejected[] = ['línea', $r['prfcod'] . '-' . (int) $r['vtanum'] . '/' . (int) $r['vtaconse'], 'un valor no cabe en la columna'];
                continue;
            }
            $row = array_merge($line_default, [
                'T605CodEmpresa' => $company, 'T605Prefijo' => $r['prfcod'], 'T605NumFactura' => (string) (int) $r['vtanum'], 'T605Consecutivo' => (string) ($line_no[$key] = ($line_no[$key] ?? 0) + 1),
                'T605Cantidad' => $texts['T605Cantidad'], 'T605CodConcepto' => $r['procod'], 'T605Valor' => $texts['T605Valor'], 'T605ValorIVA' => $texts['T605ValorIVA'],
                'T605Descuento' => $texts['T605Descuento'], 'T605CodCentro' => $r['bodcod'] ?: '00', 'T605Digita' => 'AGIL', 'T605PorcIVA' => $texts['T605PorcIVA'],
                'T605ValorCosto' => $texts['T605ValorCosto'], 'T605ValorPagado' => '0', 'T605Lote' => ' ',
            ]);
            $batch[] = array_values($row);
            $sales['lines']++;
            if (count($batch) >= 500) {
                insert_batch($pdo, 'T605FACTURADETALLE', $line_cols, $batch);
                $batch = [];
            }
        }
        insert_batch($pdo, 'T605FACTURADETALLE', $line_cols, $batch);
        // Receivables: what was already collected on a credit invoice is the paid amount of the CXCMOVI row (added to the retention already stored as paid)
        $collected = 0;
        if (find_ci($datos, 'CXCMOVI.DBF') !== null) {
            $set_paid = $pdo->prepare("UPDATE T604FACTURA SET T604ValorPagado = CAST(CAST(COALESCE(NULLIF(TRIM(T604Retencion), ''), '0') AS DECIMAL(20,2)) + ? AS CHAR) WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? AND T604Cancelado <> ?");
            foreach (dbf_rows(find_ci($datos, 'CXCMOVI.DBF')) as $r) {
                $invoice = (string) (int) $r['cxcnum'];
                if ($r['tcccod'] !== 'FV' || !isset($keys[$r['prfcod'] . '|' . $r['cxcnum']]) || money($r['cxcabono']) <= 0) {
                    continue;
                }
                $paid = fit(money($r['cxcabono']), $limit['T604ValorPagado'], 2);
                if ($paid !== null) {
                    $set_paid->execute([$paid, $company, $r['prfcod'], $invoice, 'S']);
                    $collected += $set_paid->rowCount();
                }
            }
        }
        $pdo->commit();

        // Purchases: header and lines as recorded, no stock movement (the stock is already loaded) and no entries
        $type = $pdo->query("SELECT T617Codigo FROM T617TIPOTRANSACCION WHERE T617Tipo = 'E' AND T617Nombre LIKE 'COMPRA%' ORDER BY T617Codigo LIMIT 1")->fetchColumn();
        if ($type !== false && find_ci($datos, 'COMPRAS.DBF') !== null) {
            $cols = ['T611DOCUMENTO' => [], 'T612MOVIMIENTO' => []];
            $plimit = [];
            foreach ($cols as $table => $_) {
                foreach ($pdo->query("SHOW COLUMNS FROM $table")->fetchAll() as $col) {
                    $cols[$table][] = $col['Field'];
                    $plimit[$col['Field']] = preg_match('/^varchar\((\d+)\)/', $col['Type'], $m) ? (int) $m[1] : 255;
                }
            }
            $doc_default = array_fill_keys($cols['T611DOCUMENTO'], '0');
            $mov_default = array_fill_keys($cols['T612MOVIMIENTO'], '0');
            foreach (['T611Concepto', 'T611Prefijo', 'T611FechaPago', 'T611Consecutivo', 'T611Impresa', 'T611FechaDevol', 'T611Obra', 'T611Vendedor', 'T611Conductor', 'T611CUFE', 'T611PdfCufe', 'T611Hora'] as $c) {
                $doc_default[$c] = ' ';
            }
            foreach (['T612SubCodConcepto', 'T612CodMetro2', 'T612NumMetro2', 'T612Lote'] as $c) {
                $mov_default[$c] = ' ';
            }
            $mov_default['T612FechaVence'] = '01/01/1900';
            // What the payables file says about each purchase: the CO row keeps what is owed and what was paid; the last CP row that points to it gives the payment date
            $last_paid = [];
            $owed = [];
            if (find_ci($datos, 'CXPMOVI.DBF') !== null) {
                foreach (dbf_rows(find_ci($datos, 'CXPMOVI.DBF')) as $r) {
                    if ($r['tcpcod'] === 'CP' && $r['tcpcodabo'] === 'CO' && $r['cxpfec'] !== '') {
                        $last_paid[$r['prfcod'] . '|' . (int) $r['cxpnumabo']] = $r['cxpfec'];
                    }
                    if ($r['tcpcod'] === 'CO') {
                        $owed[$r['prfcod'] . '|' . (int) $r['cxpnum']] = [$r['cxpabono'], $r['cxpfec'], $r['cxpvlr']];
                    }
                }
            }
            $pdo->beginTransaction();
            $purchases = ['documents' => 0, 'lines' => 0, 'no_header' => 0, 'total' => 0.0];
            $payment_terms = [];
            $payment_codes = [];
            $next_payment_code = 1000;
            foreach ($pdo->query('SELECT T616Codigo, T616DiasInc, T616Cartera FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED), T616Codigo') as $payment) {
                $code = trim((string) $payment['T616Codigo']);
                $payment_codes[$code] = true;
                $term = (int) $payment['T616DiasInc'];
                if ($payment['T616Cartera'] === 'S' && $term > 0) {
                    $payment_terms[$term] ??= $code;
                }
            }
            $pkeys = [];
            $pnit = [];
            $pdate = [];
            $pdebt = [];
            $taken = [];
            $batch = [];
            foreach (dbf_rows(find_ci($datos, 'COMPRAS.DBF')) as $r) {
                $number = (string) (int) $r['comnum'];
                $date = DateTimeImmutable::createFromFormat('!d/m/Y', $r['comfecha']);
                $key = $r['prfcod'] . '|' . $number;
                if ($number === '0' || $date === false || $r['ternit'] === '' || isset($pkeys[$key])) {
                    $rejected[] = ['compra', $r['prfcod'] . '-' . $r['comnum'], 'número, fecha o proveedor vacío, o compra repetida'];
                    continue;
                }
                $year = $date->format('Y');
                if (isset($taken[$year . '|' . $number])) {
                    $rejected[] = ['compra', $r['prfcod'] . '-' . $number, 'el número ya existe ese año'];
                    continue;
                }
                $subtotal = money($r['comsubt']);
                $vat = money($r['comiva']);
                // The amount owed in the payables file is the real total of the purchase; what is missing from subtotal plus VAT was a discount
                $withholding_income = money($r['comretfte']);
                $withholding_rate = $withholding_income > 0 ? money($r['comretpor']) : 0.0;
                $withheld = $withholding_income + money($r['comretiva']) + money($r['comretica']);
                $payable = isset($owed[$key]) ? money($owed[$key][2]) + $withheld : $subtotal + $vat;
                $discount = max(0.0, $subtotal + $vat - $payable);
                $texts = ['T611ValorBase' => fit($subtotal, $plimit['T611ValorBase'], 4), 'T611ValorIVA' => fit($vat, $plimit['T611ValorIVA'], 2),
                    'T611ValorTtFactura' => fit($subtotal + $vat - $discount, $plimit['T611ValorTtFactura'], 4), 'T611ValorDescuento' => fit($discount, $plimit['T611ValorDescuento'], 2), 'T611ValorReteRenta' => fit($withholding_income, $plimit['T611ValorReteRenta'], 2),
                    'T611PorcRenta' => fit($withholding_rate, $plimit['T611PorcRenta'], 2),
                    'T611ValorReteIVA' => fit(money($r['comretiva']), $plimit['T611ValorReteIVA'], 2), 'T611ValorReteICA' => fit(money($r['comretica']), $plimit['T611ValorReteICA'], 2)];
                if (in_array(null, $texts, true)) {
                    $rejected[] = ['compra', $r['prfcod'] . '-' . $number, 'un valor no cabe en la columna'];
                    continue;
                }
                $days = (int) $r['complazo'];
                if ($days > 999) {
                    $rejected[] = ['compra', $r['prfcod'] . '-' . $number, 'el plazo supera los 999 días admitidos'];
                    continue;
                }
                if ($days > 0 && !isset($payment_terms[$days])) {
                    while (isset($payment_codes[$next_payment_code])) {
                        $next_payment_code++;
                    }
                    $code = (string) $next_payment_code++;
                    insert_row($pdo, 'T616TIPOFORMAPAGO', [
                        'T616Codigo' => $code, 'T616Nombre' => $days === 1 ? '1 DIA' : $days . ' DIAS',
                        'T616DiasInc' => (string) $days, 'T616Cartera' => 'S',
                    ]);
                    $payment_terms[$days] = $code;
                    $payment_codes[$code] = true;
                }
                $pkeys[$key] = $year;
                $pnit[$key] = $r['ternit'];
                $pdate[$key] = $r['comfecha'];
                $cancelled = $r['comestado'] === '1';
                if (!$cancelled) {
                    $pdebt[$key] = $payable - $withheld;
                }
                $taken[$year . '|' . $number] = true;
                $row = array_merge($doc_default, $texts, [
                    'T611CodEmpresa' => $company, 'T611Agno' => $year, 'T611TipoTransaccion' => $type, 'T611NumeroDoc' => $number, 'T611Fecha' => $r['comfecha'],
                    'T611CodProveedor' => $r['ternit'], 'T611FormaPago' => $days > 0 ? $payment_terms[$days] : '1', 'T611FechaVence' => $date->modify("+$days days")->format('d/m/Y'),
                    'T611NumFactura' => fit((int) $r['comfacpro'], $plimit['T611NumFactura'], 0) ?? $number, 'T611Anular' => $cancelled ? 'S' : 'N', 'T611Digita' => 'AGIL', 'T611Moneda' => 'COP',
                ]);
                $batch[] = array_values($row);
                $purchases['documents']++;
                $purchases['total'] += $subtotal + $vat;
                if (count($batch) >= 500) {
                    insert_batch($pdo, 'T611DOCUMENTO', $cols['T611DOCUMENTO'], $batch);
                    $batch = [];
                }
            }
            insert_batch($pdo, 'T611DOCUMENTO', $cols['T611DOCUMENTO'], $batch);
            $batch = [];
            $line_no = [];
            foreach (dbf_rows(find_ci($datos, 'COMPDET.DBF')) as $r) {
                $key = $r['prfcod'] . '|' . (string) (int) $r['comnum'];
                if (!isset($pkeys[$key])) {
                    $purchases['no_header']++;
                    continue;
                }
                $quantity = money($r['comcant']);
                $cost = money($r['comvlr']);
                $gross = $quantity * $cost;
                $rate = money($r['comiva']);
                $discount = money($r['comdesvlr']);
                if ($discount === 0.0) {
                    $discount = round($gross * money($r['comdes']) / 100, 2);
                }
                $texts = ['T612Cantidad' => fit($quantity, $plimit['T612Cantidad'], 4), 'T612ValorArticulo' => fit($cost, $plimit['T612ValorArticulo'], 4),
                    'T612ValorVenta' => fit($cost, $plimit['T612ValorVenta'], 4), 'T612ValorDescuento' => fit($discount, $plimit['T612ValorDescuento'], 2),
                    'T612PorcIVA' => fit($rate, $plimit['T612PorcIVA'], 2), 'T612ValorIVA' => fit(round(($gross - $discount) * $rate / 100, 2), $plimit['T612ValorIVA'], 2)];
                if (in_array(null, $texts, true)) {
                    $rejected[] = ['línea de compra', $key . '/' . (int) $r['comconse'], 'un valor no cabe en la columna'];
                    continue;
                }
                $line_no[$key] = ($line_no[$key] ?? 0) + 1;
                $row = array_merge($mov_default, $texts, [
                    'T612CodEmpresa' => $company, 'T612Agno' => $pkeys[$key], 'T612TipoTransaccion' => $type, 'T612NumeroDoc' => (string) (int) $r['comnum'], 'T612CodArticulo' => $r['procod'],
                    'T612Consecutivo' => (string) $line_no[$key], 'T612CodCentro' => $r['bodcod'] ?: '00', 'T612Digita' => 'AGIL',
                ]);
                $batch[] = array_values($row);
                $purchases['lines']++;
                if (count($batch) >= 500) {
                    insert_batch($pdo, 'T612MOVIMIENTO', $cols['T612MOVIMIENTO'], $batch);
                    $batch = [];
                }
            }
            insert_batch($pdo, 'T612MOVIMIENTO', $cols['T612MOVIMIENTO'], $batch);

            // What was paid on each purchase: the CO row of the payables file keeps the paid amount; the payment date is the last CP row that points to it
            $purchases['payments'] = 0;
            if (find_ci($datos, 'CXPMOVI.DBF') !== null) {
                $paid_cols = array_column($pdo->query('SHOW COLUMNS FROM T628ABONOCOMPRA')->fetchAll(), 'Field');
                $paid_default = array_fill_keys($paid_cols, '0');
                foreach (['T628NumDoc', 'T628Observacion', 'T628FechaVence', 'T628PorcRetencion', 'T628Referencia', 'T628CodBanco'] as $c) {
                    $paid_default[$c] = ' ';
                }
                $batch = [];
                // A purchase with no row in the payables file was paid at once: it is recorded as fully paid
                foreach ($pdebt as $key => $debt) {
                    if (!isset($owed[$key])) {
                        $owed[$key] = [(string) $debt, $pdate[$key]];
                    }
                }
                foreach ($owed as $key => [$paid, $day]) {
                    $value = money($paid);
                    $text = fit($value, $plimit['T611ValorBase'], 2);
                    if ($value <= 0 || !isset($pkeys[$key]) || $text === null) {
                        continue;
                    }
                    [, $number] = explode('|', $key);
                    $batch[] = array_values(array_merge($paid_default, [
                        'T628CodEmpresa' => $company, 'T628NumAbono' => (string) ++$purchases['payments'], 'T628NumEntrada' => $number, 'T628TipoTransaccion' => $type,
                        'T628Fecha' => $last_paid[$key] ?? $day, 'T628Valor' => $text, 'T628CodTercero' => $pnit[$key], 'T628AgnoFactura' => $pkeys[$key], 'T628Digita' => 'AGIL',
                        'T628Vendedor' => 'AGIL', 'T628TipoAbono' => '0', 'T628PrefijoAbono' => $type, 'T628FormaPago' => 'MIGRADO',
                    ]));
                    if (count($batch) >= 500) {
                        insert_batch($pdo, 'T628ABONOCOMPRA', $paid_cols, $batch);
                        $batch = [];
                    }
                }
                insert_batch($pdo, 'T628ABONOCOMPRA', $paid_cols, $batch);
            }

            // Returns: customer returns (type 6, pointing to the invoice) and supplier returns (debit note, pointing to the purchase); no stock movement, no entries
            $purchases['returns'] = 0;
            $returns = [['DEVOLVTA.DBF', 'DEVTADET.DBF', '6', 'vtanum', 'prfcodvta'], ['DEVOLCOM.DBF', 'DEVCOMDET.DBF', '3', 'comnum', 'prfcodcom']];
            foreach ($returns as [$head_file, $line_file, $rtype, $ref_number, $ref_prefix]) {
                if (find_ci($datos, $head_file) === null || find_ci($datos, $line_file) === null) {
                    continue;
                }
                $rkeys = [];
                $head_year = [];
                $head_number = [];
                $batch = [];
                // Agil numbers returns per prefix, SORI per year: a repeated number gets one above the highest of the file
                $next = 0;
                foreach (dbf_rows(find_ci($datos, $head_file)) as $r) {
                    $next = max($next, (int) $r['devnum']);
                }
                foreach (dbf_rows(find_ci($datos, $head_file)) as $r) {
                    $number = (string) (int) $r['devnum'];
                    $date = DateTimeImmutable::createFromFormat('!d/m/Y', $r['devfec']);
                    $source_key = $r['prfcod'] . '|' . $number;
                    if ($number === '0' || $date === false || ($head_year[$source_key] ?? '') === $date->format('Y')) {
                        $rejected[] = ['devolución', $r['prfcod'] . '-' . $r['devnum'], 'número o fecha vacío, o repetida'];
                        continue;
                    }
                    $total = money($r['devsubt']) - money($r['devdes']) + money($r['deviva']);
                    $texts = ['T611ValorBase' => fit(money($r['devsubt']), $plimit['T611ValorBase'], 4), 'T611ValorIVA' => fit(money($r['deviva']), $plimit['T611ValorIVA'], 2),
                        'T611ValorDescuento' => fit(money($r['devdes']), $plimit['T611ValorDescuento'], 2), 'T611ValorTtFactura' => fit($total, $plimit['T611ValorTtFactura'], 4)];
                    if ($rtype === '3') {
                        $texts['T611ValorReteRenta'] = fit(money($r['devrfte']), $plimit['T611ValorReteRenta'], 2);
                        $texts['T611ValorReteIVA'] = fit(money($r['devriva']), $plimit['T611ValorReteIVA'], 2);
                        $texts['T611ValorReteICA'] = fit(money($r['devrica']), $plimit['T611ValorReteICA'], 2);
                    }
                    if (in_array(null, $texts, true)) {
                        $rejected[] = ['devolución', $r['prfcod'] . '-' . $number, 'un valor no cabe en la columna'];
                        continue;
                    }
                    $stored = isset($rkeys[$number . '|' . $date->format('Y')]) ? (string) ++$next : $number;
                    $rkeys[$stored . '|' . $date->format('Y')] = true;
                    $head_year[$source_key] = $date->format('Y');
                    $head_number[$source_key] = $stored;
                    $row = array_merge($doc_default, $texts, [
                        'T611CodEmpresa' => $company, 'T611Agno' => $date->format('Y'), 'T611TipoTransaccion' => $rtype, 'T611NumeroDoc' => $stored, 'T611Fecha' => $r['devfec'],
                        'T611CodProveedor' => $r['tercod'],
                        'T611Concepto' => trim(($stored === $number ? '' : 'Ágil ' . $r['prfcod'] . '-' . $number . '. ') . ($rtype === '3' ? $r['devobs'] : '')) ?: ' ',
                        'T611FormaPago' => '1', 'T611FechaVence' => $r['devfec'], 'T611Prefijo' => $rtype === '6' ? $r[$ref_prefix] : $type,
                        'T611NumFactura' => (string) (int) $r[$ref_number], 'T611Anular' => $r['devestado'] === '' ? 'N' : 'S', 'T611Digita' => 'AGIL', 'T611Moneda' => 'COP',
                    ]);
                    $batch[] = array_values($row);
                    $purchases['returns']++;
                    if (count($batch) >= 500) {
                        insert_batch($pdo, 'T611DOCUMENTO', $cols['T611DOCUMENTO'], $batch);
                        $batch = [];
                    }
                }
                insert_batch($pdo, 'T611DOCUMENTO', $cols['T611DOCUMENTO'], $batch);
                $batch = [];
                $line_no = [];
                foreach (dbf_rows(find_ci($datos, $line_file)) as $r) {
                    $number = (string) (int) $r['devnum'];
                    $key = $r['prfcod'] . '|' . $number;
                    if (!isset($head_year[$key])) {
                        continue;
                    }
                    $quantity = money($r['devcant']);
                    // Customer returns keep the unit value in devvlr; in some of their lines devvlrbas is off by a factor and does not add up to the header
                    $base = money($rtype === '6' ? $r['devvlr'] : $r['devvlrbas']);
                    $gross = $quantity * $base;
                    $discount = 0.0;
                    if ($rtype === '3') {
                        $discount = money($r['devdesvlr']);
                        if ($discount === 0.0) {
                            $discount = round($gross * money($r['devdespor']) / 100, 2);
                        }
                    }
                    $rate = money($r['devivapor']);
                    $texts = ['T612Cantidad' => fit($quantity, $plimit['T612Cantidad'], 4), 'T612ValorArticulo' => fit($base, $plimit['T612ValorArticulo'], 4),
                        'T612ValorVenta' => fit($base, $plimit['T612ValorVenta'], 4), 'T612ValorDescuento' => fit($discount, $plimit['T612ValorDescuento'], 2),
                        'T612PorcIVA' => fit($rate, $plimit['T612PorcIVA'], 2), 'T612ValorIVA' => fit(round(($gross - $discount) * $rate / 100, 2), $plimit['T612ValorIVA'], 2)];
                    if (in_array(null, $texts, true)) {
                        continue;
                    }
                    $line_no[$key] = ($line_no[$key] ?? 0) + 1;
                    $row = array_merge($mov_default, $texts, [
                        'T612CodEmpresa' => $company, 'T612Agno' => $head_year[$key], 'T612TipoTransaccion' => $rtype, 'T612NumeroDoc' => $head_number[$key], 'T612CodArticulo' => $r['procod'],
                        'T612Consecutivo' => (string) $line_no[$key], 'T612CodCentro' => $r['bodcod'] ?: '00', 'T612Digita' => 'AGIL',
                    ]);
                    $batch[] = array_values($row);
                    if (count($batch) >= 500) {
                        insert_batch($pdo, 'T612MOVIMIENTO', $cols['T612MOVIMIENTO'], $batch);
                        $batch = [];
                    }
                }
                insert_batch($pdo, 'T612MOVIMIENTO', $cols['T612MOVIMIENTO'], $batch);
            }
            $pdo->commit();
        }
    }

    // ----------------------------------------------------------------------------
    // Delivery notes (REM of COTIREMI/COTREMDET): state '1' is cancelled; invoiced quantity comes from the links of VENTASDET
    // ----------------------------------------------------------------------------

    $remissions = ['headers' => 0, 'lines' => 0, 'links' => 0];
    if ($datos !== null && find_ci($datos, 'COTIREMI.DBF') !== null && find_ci($datos, 'COTREMDET.DBF') !== null) {
        $links = [];
        foreach (dbf_rows(find_ci($datos, 'VENTASDET.DBF')) as $r) {
            if (($r['movtip'] ?? '') === 'REM' && (int) $r['movnum'] > 0 && isset($billed[$r['prfcod'] . '|' . $r['vtanum']])) {
                $lk = (int) $r['movnum'] . '|' . (int) $r['movcns'];
                $inv = $r['prfcod'] . '|' . (string) (int) $r['vtanum'];
                $links[$lk][$inv] = ($links[$lk][$inv] ?? 0) + money($r['vtacant']);
            }
        }
        $rem_keys = [];
        foreach (dbf_rows(find_ci($datos, 'COTIREMI.DBF')) as $r) {
            if ($r['movtip'] !== 'REM' || (int) $r['movnum'] < 1) {
                continue;
            }
            $number = (string) (int) $r['movnum'];
            insert_row($pdo, 'SORI_REMISION', ['Empresa' => $company, 'Numero' => $number, 'Fecha' => $r['movfec'], 'Tercero' => iconv_substr($r['ternit'] ?: ' ', 0, 15, 'UTF-8'),
                'Detalle' => iconv_substr($r['movobs'] ?: ' ', 0, 100, 'UTF-8'), 'Anulada' => $r['movest'] === '1' ? 'S' : 'N', 'Digita' => 'AGIL', 'Hora' => $r['movhor'] ?: ' ']);
            $rem_keys[$number] = true;
            $remissions['headers']++;
        }
        foreach (dbf_rows(find_ci($datos, 'COTREMDET.DBF')) as $r) {
            if ($r['movtip'] !== 'REM') {
                continue;
            }
            $number = (string) (int) $r['movnum'];
            if (!isset($rem_keys[$number])) {
                $rejected[] = ['remisión', $number, 'línea sin encabezado'];
                continue;
            }
            $quantity = money($r['movcan']);
            $rate = money($r['moviva']);
            if ($rate < 0) {
                $rejected[] = ['remisión', $number . '/' . (int) $r['movcns'], 'IVA negativo'];
                continue;
            }
            $gross = money($r['movvlr']);
            $base = round($gross / (1 + $rate / 100), 4);
            $tax = round($quantity * ($gross - $base), 2);
            $lk = (int) $r['movnum'] . '|' . (int) $r['movcns'];
            $invoiced = array_sum($links[$lk] ?? []);
            $texts = [fit($quantity, 15, 2), fit($base, 20, 4), fit($tax, 20, 2), fit($rate, 10, 2),
                fit(money($r['movdesvlr']), 20, 2), fit(money($r['movcosto']), 20, 4), fit($invoiced, 15, 2)];
            if (in_array(null, $texts, true)) {
                $rejected[] = ['remisión', $number . '/' . (int) $r['movcns'], 'un valor no cabe en la columna'];
                continue;
            }
            insert_row($pdo, 'SORI_REMISIONDET', ['Empresa' => $company, 'Numero' => $number, 'Consecutivo' => (string) (int) $r['movcns'], 'Concepto' => $r['procod'], 'Cantidad' => $texts[0],
                'Valor' => $texts[1], 'ValorIVA' => $texts[2], 'PorcIVA' => $texts[3], 'Descuento' => $texts[4], 'Bodega' => $r['bodcod'] ?: '00', 'Costo' => $texts[5], 'Facturado' => $texts[6], 'Devuelto' => '0']);
            $remissions['lines']++;
            foreach ($links[$lk] ?? [] as $inv => $q) {
                [$prefix, $invnum] = explode('|', $inv);
                insert_row($pdo, 'SORI_REMISIONFAC', ['Empresa' => $company, 'Numero' => $number, 'Consecutivo' => (string) (int) $r['movcns'], 'Prefijo' => $prefix, 'NumFactura' => $invnum, 'Cantidad' => fit($q, 15, 2)]);
                $remissions['links']++;
            }
        }
    }

    // ----------------------------------------------------------------------------
    // Accounting: chart of accounts and documents of every year folder (DT2016, DT2017...)
    // ----------------------------------------------------------------------------

    $accounting = ['years' => 0, 'accounts' => 0, 'documents' => 0, 'lines' => 0, 'unbalanced' => 0];
    $years = [];
    foreach ($datos !== null ? (glob(dirname($datos) . '/[Dd][Tt][0-9][0-9][0-9][0-9]') ?: []) : [] as $folder) {
        $years[substr($folder, -4)] = $folder;
    }
    ksort($years);
    $type_names = [];
    $type_used = [];
    foreach ($years as $year => $folder) {
        $year = (string) $year;
        if (find_ci($folder, 'CNTDOCUS.DBF') === null || find_ci($folder, 'CNTDOCUDET.DBF') === null || find_ci($folder, 'PLANCTAS.DBF') === null) {
            continue;
        }
        $accounting['years']++;
        $types_file = find_ci($folder, 'TIPCMPRBT.DBF');
        foreach ($types_file !== null ? dbf_rows($types_file) : [] as $r) {
            if ($r['tpcnom'] !== '') {
                $type_names[$r['tpccod']] = $r['tpcnom'];
            }
        }
        $pdo->beginTransaction();
        // Keep accounts already loaded for this company and year.
        $known_accounts = array_flip(array_map('trim', $pdo->query("SELECT T100CodCta FROM T100CUENTA WHERE T100CodEmpresa = " . $pdo->quote($company) . " AND T100Agno = " . $pdo->quote($year))->fetchAll(PDO::FETCH_COLUMN)));
        $account_cols = array_column($pdo->query('SHOW COLUMNS FROM T100CUENTA')->fetchAll(), 'Field');
        $account_default = array_fill_keys($account_cols, ' ');
        $batch = [];
        foreach (dbf_rows(find_ci($folder, 'PLANCTAS.DBF')) as $r) {
            $code = $r['plncod'];
            if ($code === '' || isset($known_accounts[$code])) {
                continue;
            }
            $known_accounts[$code] = true;
            $row = array_merge($account_default, [
                'T100CodEmpresa' => $company, 'T100Agno' => $year, 'T100CodCta' => $code, 'T100Naturaleza' => $r['plntip'] === 'C' ? '2' : '1',
                'T100Nombre' => iconv_substr($r['plnnom'], 0, 255, 'UTF-8'), 'T100Movimiento' => $r['plnaux'] === '1' ? 'S' : 'N', 'T100CentroCosto' => $r['plncto'] === '1' ? 'S' : 'N',
                'T100Tercero' => $r['plnter'] === '1' ? 'S' : 'N', 'T100CodTipoMoneda' => '1', 'T100Nivel' => (string) (int) $r['plnniv'], 'T100Presupuesto' => '0', 'T100PorcRetencion' => '0',
            ]);
            $batch[] = array_values($row);
            $accounting['accounts']++;
            if (count($batch) >= 500) {
                insert_batch($pdo, 'T100CUENTA', $account_cols, $batch);
                $batch = [];
            }
        }
        insert_batch($pdo, 'T100CUENTA', $account_cols, $batch);

        $doc_cols = array_column($pdo->query('SHOW COLUMNS FROM T104DOCUMENTO')->fetchAll(), 'Field');
        $mov_cols = array_column($pdo->query('SHOW COLUMNS FROM T106MOVIMIENTO')->fetchAll(), 'Field');
        $doc_def = array_fill_keys($doc_cols, ' ');
        $mov_def = array_fill_keys($mov_cols, ' ');
        $mov_def['T106FechaConciliado'] = '01/01/1900';
        $mov_def['Anterior'] = '';
        $mov_def['Nuevo'] = '';
        $numbers = [];
        $doc_types = [];
        $taken = [];
        $dates = [];
        $batch = [];
        foreach (dbf_rows(find_ci($folder, 'CNTDOCUS.DBF')) as $r) {
            $key = $r['tpccod'] . '|' . $r['prfcod'] . '|' . $r['docnum'];
            if ($r['tpccod'] === '' || $r['docnum'] === '' || $r['docfec'] === '' || isset($numbers[$key])) {
                $rejected[] = ['documento contable', $year . ' ' . $key, 'tipo, número o fecha vacío, o repetido'];
                continue;
            }
            $number = (string) (int) $r['docnum'];
            // The Agil year close becomes the SORI close type, which the result reports leave out
            $type = $r['tpccod'] === 'ZZZ' && $r['docest'] !== '1' ? '99' : $r['tpccod'];
            if (isset($taken[$type . '|' . $number])) {
                $number = iconv_substr($r['prfcod'] . '-' . $number, 0, 15, 'UTF-8');
            }
            if (isset($taken[$type . '|' . $number])) {
                $rejected[] = ['documento contable', $year . ' ' . $key, 'número repetido en el año'];
                continue;
            }
            $taken[$type . '|' . $number] = true;
            $type_used[$type] = true;
            $numbers[$key] = $number;
            $doc_types[$key] = $type;
            $dates[$key] = $r['docfec'];
            $total = fit(money($r['docdeb']), 20, 2);
            $row = array_merge($doc_def, [
                'T104CodEmpresa' => $company, 'T104Agno' => $year, 'T104CodTipoDoc' => $type, 'T104NumeroDoc' => $number, 'T104Fecha' => $r['docfec'],
                'T104Anulado' => $r['docest'] === '1' ? 'S' : 'N', 'T104Aplicacion' => 'AGIL', 'T104ValorTotal' => $total ?? '0', 'T104Bloqueado' => 'N', 'NumeroAnterior' => '', 'NuevoNumero' => '',
            ]);
            $batch[] = array_values($row);
            $accounting['documents']++;
            if (count($batch) >= 500) {
                insert_batch($pdo, 'T104DOCUMENTO', $doc_cols, $batch);
                $batch = [];
            }
        }
        insert_batch($pdo, 'T104DOCUMENTO', $doc_cols, $batch);
        $batch = [];
        $line_no = [];
        foreach (dbf_rows(find_ci($folder, 'CNTDOCUDET.DBF')) as $r) {
            $key = $r['tpccod'] . '|' . $r['prfcod'] . '|' . $r['docnum'];
            if (!isset($numbers[$key])) {
                continue;
            }
            if ($r['plncod'] === '') {
                $rejected[] = ['línea contable', $year . ' ' . $key, 'sin cuenta en Ágil (débito ' . money($r['docdeb']) . ', crédito ' . money($r['doccre']) . ')'];
                continue;
            }
            $debit = fit(money($r['docdeb']), 15, 2);
            $credit = fit(money($r['doccre']), 15, 2);
            if ($debit === null || $credit === null) {
                $rejected[] = ['línea contable', $year . ' ' . $key, 'un valor no cabe en la columna'];
                continue;
            }
            $line_no[$key] = ($line_no[$key] ?? 0) + 1;
            $row = array_merge($mov_def, [
                'T106CodEmpresa' => $company, 'T106Agno' => $year, 'T106CodTipoDoc' => $doc_types[$key], 'T106NumeroDoc' => $numbers[$key], 'T106CodCta' => $r['plncod'],
                'T106ConsecCta' => (string) $line_no[$key], 'T106Fecha' => $dates[$key], 'T106CodCentro' => $r['ctocod'] ?: '00', 'T106Nit' => iconv_substr($r['ternit'] ?: ' ', 0, 15, 'UTF-8'),
                'T106Detalle' => iconv_substr($r['docdet'] ?: ' ', 0, 100, 'UTF-8'), 'T106ValorDebito' => $debit, 'T106ValorCredito' => $credit,
            ]);
            $batch[] = array_values($row);
            $accounting['lines']++;
            if (count($batch) >= 500) {
                insert_batch($pdo, 'T106MOVIMIENTO', $mov_cols, $batch);
                $batch = [];
            }
        }
        insert_batch($pdo, 'T106MOVIMIENTO', $mov_cols, $batch);
        $pdo->commit();
    }

    // Names of the imported voucher types; inactive, so they are not offered for new vouchers
    $known_types = array_flip(array_map('trim', $pdo->query("SELECT T26Codigo FROM T26TIPODOCUMENTOCIA WHERE T26CodEmpresa = " . $pdo->quote($company))->fetchAll(PDO::FETCH_COLUMN)));
    foreach (array_intersect_key($type_names, $type_used) as $code => $type_name) {
        if (!isset($known_types[$code])) {
            insert_row($pdo, 'T26TIPODOCUMENTOCIA', ['T26CodEmpresa' => $company, 'T26Codigo' => (string) $code, 'T26Nombre' => iconv_substr($type_name, 0, 30, 'UTF-8'), 'T26Activo' => 'N']);
        }
    }

    // ----------------------------------------------------------------------------
    // Summary
    // ----------------------------------------------------------------------------

    printf("Salespeople: %d\nNew warehouses: %d\nThird parties: %d\nItems: %d\nPrices: %d\nStock rows: %d (%s units, value %s)\n",
        $n_sellers, $n_warehouses, $n_thirds, $n_items, $n_prices, $n_stock, number_format($units, 2, '.', ''), number_format($value, 2, '.', ''));
    if ($datos !== null) {
        printf("Invoices: %d (%d cancelled, %d on credit), lines: %d, lines without invoice: %d, total of the valid ones: %s\n", $sales['invoices'], $sales['cancelled'], $sales['credit'], $sales['lines'], $sales['no_header'], number_format($sales['total'], 0, '.', ''));
    }
    if ($datos !== null) {
        printf("Credit invoices with a collection: %d\n", $collected ?? 0);
    }
    if ($accounting['years']) {
        printf("Accounting: %d years, %d new accounts, %d documents, %d lines\n", $accounting['years'], $accounting['accounts'], $accounting['documents'], $accounting['lines']);
    }
    if (isset($purchases)) {
        printf("Purchases: %d, lines: %d, lines without purchase: %d, payments: %d, returns: %d, total: %s\n", $purchases['documents'], $purchases['lines'], $purchases['no_header'], $purchases['payments'] ?? 0, $purchases['returns'] ?? 0, number_format($purchases['total'], 0, '.', ''));
    }
    if ($remissions["headers"]) {
        printf("Delivery notes: %d, lines: %d, invoice links: %d\n", $remissions["headers"], $remissions["lines"], $remissions["links"]);
    }
    printf("Rejected: %d\n", count($rejected));
    foreach (array_slice($rejected, 0, 40) as [$kind, $key, $why]) {
        echo "  $kind $key: $why\n";
    }
}

// ----------------------------------------------------------------------------
// Arguments
// ----------------------------------------------------------------------------

$o = getopt('', ['client:', 'name:', 'source:', 'company:', 'anonymize', 'datos:', 'replace', 'help']);
if ($o === false || isset($o['help']) || !isset($o['client'], $o['name'], $o['source'])) {
    echo USAGE;
    exit(isset($o['help']) ? 0 : 1);
}
// Dates and messages follow the server time zone, as the web does; PHP on the command line defaults to UTC
date_default_timezone_set(env()['TIMEZONE'] ?? 'UTC');
$client_code = (string) $o['client'];
$name = trim((string) $o['name']);
$company = (string) ($o['company'] ?? '1');
$anon = isset($o['anonymize']);

// Find a file or folder inside $dir whatever its capitals (Agil keeps them in capitals)
function find_ci(string $dir, string $wanted): ?string
{
    foreach (is_dir($dir) ? scandir($dir) : [] as $entry) {
        if (strcasecmp($entry, $wanted) === 0) {
            return "$dir/$entry";
        }
    }
    return null;
}

// Detect the type of the source: an Access file is PuntoSoftware; a folder with the .DBF files of Agil is Agil
$source = rtrim((string) $o['source'], '/');
$agil_dir = '';
$agil_data = null;
if (is_file($source) && preg_match('/\.mdb$/i', $source)) {
    $from = 'punto';
    $mdb = $source;
} elseif (is_dir($source)) {
    $from = 'agil';
    $agil_dir = find_ci($source, 'TERCEROS.DBF') !== null ? $source : (find_ci($source, 'COMUNES') ?? '');
    if ($agil_dir === '' || find_ci($agil_dir, 'TERCEROS.DBF') === null) {
        stop('the folder has no Agil .DBF files (TERCEROS.DBF was not found in it or in its COMUNES folder)');
    }
    $agil_data = isset($o['datos']) ? rtrim((string) $o['datos'], '/') : null;
    $other_company = false;
    // The company folder with the sales: given, or the first folder inside the source that has VENTAS.DBF.
    // Agil keeps each company in its own folder: EMP001, EMP002...
    foreach ($agil_data === null ? [$source, ...glob("$source/*", GLOB_ONLYDIR) ?: [], ...glob("$source/*/*", GLOB_ONLYDIR) ?: []] : [] as $candidate) {
        if (find_ci($candidate, 'VENTAS.DBF') === null) {
            continue;
        }
        if (preg_match('~/EMP(\d+)(/|$)~i', substr($candidate, strlen($source)), $m) && (int) $m[1] !== (int) $company) {
            $other_company = true;
            continue;
        }
        $agil_data = $candidate;
        break;
    }
    if ($agil_data === null && $other_company) {
        stop("the source has no folder with sales for company $company; choose another with --company");
    }
    $mdb = dirname(__DIR__) . '/bd/template.mdb';
} else {
    stop('the source is not a .mdb file or a folder');
}
$template = $from === 'agil';
if ($template && $anon) {
    stop('--anonymize is only supported for Access databases');
}
if ($template) {
    $agil_files = array_map(static fn($f) => find_ci($agil_dir, "$f.DBF") ?? "$agil_dir/$f.DBF", ['TERCEROS', 'PRODUCTOS', 'PRODEXIS', 'PRODPRECIOS', 'VENDEDOR', 'BODEGAS']);
    foreach ($agil_data === null ? [] : ['VENTAS', 'VENTASDET', 'VENTASPAG', 'PREFIJOS'] as $f) {
        $agil_files[] = find_ci($agil_data, "$f.DBF") ?? "$agil_data/$f.DBF";
    }
    // Purchases use the detail file whenever the header file is present.
    if ($agil_data !== null && find_ci($agil_data, 'COMPRAS.DBF') !== null) {
        $agil_files[] = find_ci($agil_data, 'COMPDET.DBF') ?? "$agil_data/COMPDET.DBF";
    }
    foreach ($agil_files as $f) {
        if (!is_file($f)) {
            stop("missing $f");
        }
    }
    $optional = [find_ci($agil_dir, 'PRODPRESEN.DBF')];
    if ($agil_data !== null) {
        foreach (['PRODBARRA', 'CXCMOVI', 'CXPMOVI', 'COMPRAS', 'DEVOLVTA', 'DEVTADET',
                  'DEVOLCOM', 'DEVCOMDET', 'COTIREMI', 'COTREMDET', 'PAGFORMA'] as $file) {
            $optional[] = find_ci($agil_data, "$file.DBF");
        }
        foreach (glob(dirname($agil_data) . '/[Dd][Tt][0-9][0-9][0-9][0-9]') ?: [] as $folder) {
            foreach (['CNTDOCUS', 'CNTDOCUDET', 'PLANCTAS', 'TIPCMPRBT'] as $file) {
                $optional[] = find_ci($folder, "$file.DBF");
            }
        }
    }
    foreach (array_merge($agil_files, array_filter($optional)) as $f) {
        // Check files used by the import before creating or replacing the destination database.
        $handle = fopen($f, 'rb');
        if ($handle === false) {
            stop("cannot read $f");
        }
        try {
            dbf_header($handle, $f);
        } catch (RuntimeException $ex) {
            stop($ex->getMessage());
        } finally {
            fclose($handle);
        }
    }
    out('Source: Agil (' . $agil_dir . ($agil_data === null ? ', without sales invoices' : ', sales from ' . $agil_data) . ')');
} else {
    out('Source: PuntoSoftware (' . $mdb . ')');
}

if (!preg_match(SORI_CLIENTRE, $client_code)) {
    stop('invalid client code; use lowercase letters and digits');
}
if (!preg_match('/^.{1,100}$/us', $name)) {
    stop('invalid client name');
}
if (!preg_match('/^[0-9]{1,5}$/', $company)) {
    stop('invalid company code');
}
$agil_company = [];
if ($template) {
    $company = (string) (int) $company;
    $company_file = find_ci($source, 'EMPRESA.DBF') ?? find_ci(dirname($agil_dir), 'EMPRESA.DBF');
    foreach ($company_file === null ? [] : dbf_rows($company_file) as $row) {
        $code = $row['empcod'];
        if (ctype_digit($code) && (int) $code === (int) $company) {
            $agil_company = $row;
            break;
        }
    }
}

need_cmd('mdb-tables');
need_cmd('mdb-export');
if (!is_file($mdb) || !is_readable($mdb)) {
    stop('cannot read the database file');
}
$mdb_tablas = run_lines(['mdb-tables', '-1', $mdb]);
if (!$template && (!in_array('T10EMPRESA', $mdb_tablas, true) || !mdb_has_company($mdb, $company))) {
    stop("company $company was not found in the Access database");
}
$group_without_key = false;
if (!$template && in_array('T54GRUPOEXOGENA', $mdb_tablas, true)) {
    need_cmd('mdb-schema');
    $group_schema = implode("\n", run_lines(['mdb-schema', '--indexes', '--no-relations', '-T', 'T54GRUPOEXOGENA', $mdb, 'postgres']));
    if (!preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?"t54grupoexogena"\s*$/im', $group_schema)) {
        stop('cannot read the Access schema for T54GRUPOEXOGENA');
    }
    $group_without_key = stripos($group_schema, 'PRIMARY KEY') === false;
}

// ----------------------------------------------------------------------------
// Client database
// ----------------------------------------------------------------------------

$dbname = 'sori_' . $client_code;
$ctl = env()['DB_NAME'] ?? 'sori';
$root = admin_pdo(null);

// Reject a username owned by the platform or another client before changing data.
$st = admin_pdo($ctl)->prepare(
    'SELECT 1 FROM sori_usuarios u LEFT JOIN sori_clientes c ON c.id = u.cliente_id
     WHERE u.usuario = ? AND (c.codigo_cliente IS NULL OR c.codigo_cliente <> ?)'
);
$st->execute([$client_code, $client_code]);
if ($st->fetchColumn()) {
    stop("username $client_code belongs to another account");
}

$st = $root->prepare('SELECT 1 FROM information_schema.SCHEMATA WHERE BINARY SCHEMA_NAME = ?');
$st->execute([$dbname]);
$exists = (bool) $st->fetchColumn();
if ($exists && !isset($o['replace'])) {
    stop("database $dbname already exists; use --replace to drop it first");
}
if ($exists) {
    $root->exec("DROP DATABASE `$dbname`");
    out("Previous database $dbname dropped");
}
$root->exec("CREATE DATABASE `$dbname` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$pdo = admin_pdo($dbname);
// The schema of the previous program, then the tables that only SORI has
foreach (['schema.sql', 'tables.sql'] as $schema_file) {
    $sql = file_get_contents(__DIR__ . '/../bd/' . $schema_file);
    foreach (preg_split('/;\s*\n/', $sql) as $stmt) {
        $stmt = trim((string) preg_replace('/^--.*$/m', '', $stmt));
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
}
if ($group_without_key) {
    // Access databases without this key can store different entries for the same year, format and code.
    $pdo->exec('ALTER TABLE T54GRUPOEXOGENA DROP PRIMARY KEY, ADD INDEX (T54Agno, T54CodFormato, T54Codigo)');
    out('T54GRUPOEXOGENA: preserving rows from Access without a primary key');
}
out('Schema created');

// ----------------------------------------------------------------------------
// Data
// ----------------------------------------------------------------------------

$pdo->exec('SET SESSION foreign_key_checks = 0');
$target = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$total = 0;
$failures = [];
$incomplete = [];

foreach ($mdb_tablas as $table) {
    if ($anon && (in_array($table, ANON_SKIP, true) || preg_match(ANON_SKIPRE, $table))) {
        continue;
    }
    if (in_array($table, DISCARDED_TABLES, true)) {
        continue;
    }
    if (!in_array($table, $target, true)) {
        $incomplete[] = "table $table is not in the schema; its data was not loaded";
        continue;
    }
    $types = [];
    $lengths = [];
    $nullable = [];
    $sori_table = str_starts_with($table, 'SORI_');
    $null_marker = $sori_table ? bin2hex(random_bytes(16)) : '';
    $st = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH AS len, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
    $st->execute([$dbname, $table]);
    foreach ($st->fetchAll() as $c) {
        $types[$c['COLUMN_NAME']] = $c['DATA_TYPE'];
        $lengths[$c['COLUMN_NAME']] = (int) $c['len'];
        $nullable[$c['COLUMN_NAME']] = $c['IS_NULLABLE'] === 'YES';
    }

    $export = ['mdb-export', '-D', '%Y-%m-%d', '-T', '%Y-%m-%d %H:%M:%S', '-b', 'hex'];
    if ($sori_table) {
        array_push($export, '-0', $null_marker);
    }
    $p = proc_open([...$export, $mdb, $table],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) {
        $failures[$table] = 'cannot start mdb-export';
        continue;
    }
    $cols = fgetcsv($pipes[1], 0, ',', '"', '');
    if (!is_array($cols) || $cols === [null]) {
        fclose($pipes[1]);
        $status = proc_close($p);
        $failures[$table] = "mdb-export produced no header (exit $status)";
        continue;
    }
    $cols = array_map('strval', $cols);
    $ncols = count($cols);
    // Another program version may have columns this schema lacks: they are skipped and reported
    $keep = array_keys(array_filter($cols, static fn($c) => isset($types[$c])));
    $skipped = $ncols - count($keep);
    $reported = $skipped - count(array_filter($cols, static fn($c) => !isset($types[$c]) && in_array($c, DISCARDED_COLUMNS[$table] ?? [], true)));
    if ($reported > 0) {
        $incomplete[] = "table $table: $reported column(s) not in the schema were not loaded";
    }
    if (!$keep) {
        fclose($pipes[1]);
        proc_close($p);
        continue;
    }
    $bad = 0;
    $duplicates = 0;
    $seen = [];
    $deduplicate = in_array($table, EXACT_DUPLICATE_CATALOGS, true);
    $all_cols = $cols;
    $cols = array_map(static fn($i) => $all_cols[$i], $keep);
    $text = array_map(static fn($c) => in_array($types[$c] ?? 'varchar', ['varchar', 'char', 'text', 'longtext', 'mediumtext', 'tinytext'], true), $cols);
    $company_id = null;
    foreach ($cols as $i => $c) {
        if (preg_match('/CodEmpresa$/i', $c) || ($sori_table && $c === 'Empresa')) {
            $company_id = $i;
            break;
        }
    }

    $colsql = '`' . implode('`,`', $cols) . '`';
    // Binary columns arrive as hexadecimal text
    $one_value = '(' . implode(',', array_map(static fn($c) => in_array($types[$c], BLOB_TYPES, true) ? 'UNHEX(?)' : '?', $cols)) . ')';
    $batch = [];
    $n = 0;
    $flush = static function () use (&$batch, $pdo, $table, $colsql, $one_value): void {
        if (!$batch) {
            return;
        }
        $args = [];
        foreach ($batch as $r) {
            array_push($args, ...$r);
        }
        $pdo->prepare("INSERT INTO `$table` ($colsql) VALUES " . implode(',', array_fill(0, count($batch), $one_value)))->execute($args);
        $batch = [];
    };

    try {
        $pdo->beginTransaction();
        while (($row = fgetcsv($pipes[1], 0, ',', '"', '')) !== false) {
            if (count($row) !== $ncols) {
                $bad++;
                continue;
            }
            if ($deduplicate) {
                $record = serialize($row);
                if (isset($seen[$record])) {
                    $duplicates++;
                    continue;
                }
                $seen[$record] = true;
            }
            if ($skipped > 0) {
                $row = array_map(static fn($i) => $row[$i], $keep);
            }
            if ($company_id !== null) {
                // The technical catalogs belong to company 1 of the template
                if ($row[$company_id] !== ($template ? '1' : $company)) {
                    continue;
                }
                $row[$company_id] = $company;
            }
            $nulls = [];
            if ($sori_table) {
                foreach ($row as $i => $v) {
                    if ($v === $null_marker) {
                        $nulls[$i] = $nullable[$cols[$i]];
                        $row[$i] = '';
                    }
                }
            }
            if ($anon) {
                $row = anon_row($table, $cols, $row, $name, $lengths);
            }
            foreach ($row as $i => $v) {
                if (($nulls[$i] ?? false) || ($v === '' && !$text[$i])) {
                    $row[$i] = null;
                }
            }
            $batch[] = $row;
            $n++;
            if (count($batch) >= BATCH) {
                $flush();
            }
        }
        fclose($pipes[1]);
        $status = proc_close($p);
        if ($status !== 0) {
            throw new RuntimeException("mdb-export exited with status $status");
        }
        $flush();
        $pdo->commit();
    } catch (RuntimeException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $failures[$table] = substr($ex->getMessage(), 0, 120);
        $n = 0;
    }
    if (is_resource($pipes[1])) {
        fclose($pipes[1]);
        proc_close($p);
    }
    if ($bad > 0) {
        $incomplete[] = "table $table: $bad malformed row(s) were not loaded";
    }
    if ($n > 0) {
        out(sprintf('%-28s %9d rows', $table, $n));
        $total += $n;
        if ($duplicates > 0) {
            out("Identical copies skipped in $table: $duplicates");
        }
    }
}
out("Rows loaded: $total");
foreach ($incomplete as $note) {
    fwrite(STDERR, date('Y-m-d H:i:s') . " WARNING: $note -alert\n");
}
foreach ($failures as $t => $msg) {
    fwrite(STDERR, date('Y-m-d H:i:s') . " WARNING: table $t failed: $msg -alert\n");
}
if ($template) {
    if ($failures || $incomplete) {
        stop('cannot load the technical catalogs');
    }
    // The company uses its own identity and manual posting until its accounts are configured.
    insert_row($pdo, 'T10EMPRESA', [
        'T10CodEmpresa' => $company, 'T10Nombre' => $name,
        'T10Nit' => $agil_company['empnit'] ?? '', 'T10Direccion' => $agil_company['empdir'] ?? '',
        'T10Telefono' => $agil_company['emptel'] ?? '', 'T10EMail' => $agil_company['empcorele'] ?? '',
        'T10ContabilidadBloque' => 'S', 'T10ContabilidadAbono' => 'S',
    ]);
    $payment_file = $agil_data === null ? null : find_ci($agil_data, 'PAGFORMA.DBF');
    $payment_codes = ['CH' => '10', 'CN' => '5'];
    foreach ($payment_file === null ? [] : dbf_rows($payment_file) as $row) {
        $code = $payment_codes[$row['fpgcod']] ?? null;
        if ($code !== null && $row['fpgnom'] !== '') {
            insert_row($pdo, 'T616TIPOFORMAPAGO', [
                'T616Codigo' => $code, 'T616Nombre' => $row['fpgnom'],
                'T616DiasInc' => '0', 'T616Cartera' => 'N',
            ]);
            unset($payment_codes[$row['fpgcod']]);
        }
    }
    load_agil($pdo, $agil_dir, $agil_data);
    fwrite(STDERR, date('Y-m-d H:i:s') . " WARNING: configure accounting before enabling automatic posting -alert\n");
}

// ----------------------------------------------------------------------------
// Statistics
// ----------------------------------------------------------------------------

[$joined, $kept] = join_invoice_lines($pdo);
out("Repeated invoice lines joined: $joined" . ($kept ? " ($kept groups too large to join)" : ''));

// Some vouchers use auxiliary accounts that the chart does not list: they are added so the reports show their name
require_once is_file(__DIR__ . '/../app/core/write.php') ? __DIR__ . '/../app/core/write.php' : __DIR__ . '/../web/app/core/write.php';
$unlisted = $pdo->query('SELECT DISTINCT m.T106CodEmpresa, m.T106Agno, m.T106CodCta FROM T106MOVIMIENTO m
    LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = m.T106CodCta
    WHERE a.T100CodCta IS NULL')->fetchAll(PDO::FETCH_NUM);
$added = 0;
foreach ($unlisted as [$account_company, $account_year, $account]) {
    $added += (int) account_ensure($pdo, (string) $account_company, (string) $account_year, (string) $account);
}
if ($unlisted) {
    out("Accounts used by vouchers added to the chart: $added of " . count($unlisted));
}

// Fresh statistics let the database use the indexes on the rows just loaded
try {
    foreach ($target as $table) {
        $pdo->query('ANALYZE TABLE `' . str_replace('`', '``', $table) . '`')->fetchAll();
    }
} catch (PDOException $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . " WARNING: statistics not updated -alert\n");
}

// ----------------------------------------------------------------------------
// Client and first user
// ----------------------------------------------------------------------------

// The loaded data follows the stock rule of tables.sql
foreach (preg_split('/;\s*\n/', (string) file_get_contents(__DIR__ . '/../bd/tables.sql')) as $stmt) {
    $stmt = trim((string) preg_replace('/^--.*$/m', '', $stmt));
    if ($stmt !== '') {
        $pdo->exec($stmt);
    }
}
$negative = (int) $pdo->query('SELECT COUNT(*) FROM SORI_EXISTENCIA_NEGATIVA')->fetchColumn();
if ($negative > 0) {
    out("Negative stocks set to zero: $negative (list in SORI_EXISTENCIA_NEGATIVA)");
}

$ctlpdo = admin_pdo($ctl);
$ctlpdo->prepare('INSERT INTO sori_clientes (codigo_cliente, nombre) VALUES (?, ?) ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), activo = 1')
    ->execute([$client_code, $name]);
$client_id = (int) $ctlpdo->query("SELECT id FROM sori_clientes WHERE codigo_cliente = " . $ctlpdo->quote($client_code))->fetchColumn();

$st = $ctlpdo->prepare('SELECT COUNT(*) FROM sori_usuarios WHERE usuario = ?');
$st->execute([$client_code]);
if ((int) $st->fetchColumn() === 0) {
    $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $clave = '';
    for ($i = 0; $i < 16; $i++) {
        $clave .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    $ctlpdo->prepare("INSERT INTO sori_usuarios (cliente_id, usuario, nombre, clave_hash, rol) VALUES (?, ?, ?, ?, 'admin')")
        ->execute([$client_id, $client_code, $name, password_hash($clave, PASSWORD_ARGON2ID)]);
    out('');
    out("Client user:     $client_code");
    out("Password:        $clave");
    out('Shown only now. Keep it in a safe place.');
} else {
    out("User $client_code already exists; the password is unchanged");
}

// A nonzero status means some data was not loaded
exit($failures || $incomplete ? 1 : 0);
