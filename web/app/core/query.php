<?php
// SORI queries: the query builder of the previous program. The user picks tables, fields, functions, conditions and order; the server builds
// a read-only query with client database names and values as parameters. Hand-written SQL is not accepted.
// Queries are saved per client (the previous program saved them in .RPC files) and can be downloaded as CSV.
// FILE: app/core/query.php
declare(strict_types=1);

const QUERY_MAXTABLES = 3;
const QUERY_MAXFIELDS = 30;
const QUERY_MAXCONDS = 8;
const QUERY_MAXROWS = 5000;
const QUERY_MAXSECS = 15;
// Tables and columns that are never offered: users and passwords of the previous program, and company keys, tokens and licenses
const QUERY_BLOCKTABLES = '/^(CUSUARIO|CGRUPOSXUSUARIO|CPERMISOS|CPERMXGRUPXMOD|CPERMISOSXMUDULO|CGRUPOS)$/i';
const QUERY_BLOCKCOLS = '/(contrasena|clave|token|licencia|^T10(POS|NCPOS|NDPOS)$)/i';
const QUERY_FUNCS = ['' => 'Ninguna', 'agrupar' => 'Agrupar', 'suma' => 'Suma', 'promedio' => 'Promedio', 'minimo' => 'Mínimo', 'maximo' => 'Máximo', 'cuenta' => 'Cuenta'];
const QUERY_OPERATORS = ['=' => 'es igual a', '<>' => 'es distinto de', 'contiene' => 'contiene', 'empieza' => 'empieza por', '>' => 'es mayor que', '>=' => 'es mayor o igual que', '<' => 'es menor que', '<=' => 'es menor o igual que'];

// Allowed tables and columns of the client database: ['T104DOCUMENTO' => ['T104Agno', ...], ...]
function query_schema(PDO $bd): array
{
    $schema = [];
    foreach ($bd->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION')->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)
            || preg_match(QUERY_BLOCKTABLES, $table) || preg_match(QUERY_BLOCKCOLS, $column)) {
            continue;
        }
        $schema[$table][] = $column;
    }
    return $schema;
}

// Normalize what comes from the form or a saved query into a definition of the expected shape
function query_definition(array $input): array
{
    $tables = array_values(array_unique(array_filter(array_map('field', (array) ($input['tablas'] ?? [])), 'strlen')));
    $fields = [];
    foreach ((array) ($input['campos'] ?? []) as $i => $c) {
        $field = field(is_array($c) ? ($c['campo'] ?? '') : $c);
        if ($field !== '') {
            $fields[] = ['campo' => $field, 'funcion' => field(is_array($c) ? ($c['funcion'] ?? '') : ''), 'orden' => field(is_array($c) ? ($c['orden'] ?? '') : ''), 'titulo' => field(is_array($c) ? ($c['titulo'] ?? '') : '')];
        }
    }
    $conditions = [];
    foreach ((array) ($input['condiciones'] ?? []) as $c) {
        if (is_array($c) && field($c['izq'] ?? '') . field($c['der'] ?? '') !== '') {
            $conditions[] = ['izq' => field($c['izq']), 'op' => field($c['op'] ?? '='), 'tipo' => field($c['tipo'] ?? 'valor') === 'campo' ? 'campo' : 'valor', 'der' => field($c['der'] ?? '')];
        }
    }
    return ['tablas' => $tables, 'campos' => $fields, 'condiciones' => $conditions];
}

// `TABLE`.`COLUMN` if it is in the chosen tables and allowed; otherwise null
function query_column(string $reference, array $tables, array $schema): ?string
{
    $parts = explode('.', $reference);
    if (count($parts) !== 2 || !in_array($parts[0], $tables, true) || !in_array($parts[1], $schema[$parts[0]] ?? [], true)) {
        return null;
    }
    return '`' . $parts[0] . '`.`' . $parts[1] . '`';
}

// Build the query. Returns ['sql' => ..., 'parametros' => [...], 'titulos' => [...]] or ['error' => message].
function query_build(array $schema, array $def): array
{
    $tables = $def['tablas'];
    if (!$tables || count($tables) > QUERY_MAXTABLES) {
        return ['error' => 'Elija de una a ' . QUERY_MAXTABLES . ' tablas.'];
    }
    foreach ($tables as $t) {
        if (!isset($schema[$t])) {
            return ['error' => 'Tabla no válida: ' . $t];
        }
    }
    if (!$def['campos'] || count($def['campos']) > QUERY_MAXFIELDS) {
        return ['error' => 'Elija de uno a ' . QUERY_MAXFIELDS . ' campos.'];
    }
    if (count($def['condiciones']) > QUERY_MAXCONDS) {
        return ['error' => 'Demasiadas condiciones.'];
    }
    $grouped = false;
    foreach ($def['campos'] as $c) {
        if (!isset(QUERY_FUNCS[$c['funcion']]) || !in_array($c['orden'], ['', 'asc', 'desc'], true)) {
            return ['error' => 'Función u orden no válidos.'];
        }
        $grouped = $grouped || in_array($c['funcion'], ['agrupar', 'suma', 'promedio', 'minimo', 'maximo', 'cuenta'], true);
    }
    $select = [];
    $titles = [];
    $group = [];
    $order = [];
    foreach ($def['campos'] as $i => $c) {
        $col = query_column($c['campo'], $tables, $schema);
        if ($col === null) {
            return ['error' => 'Campo no válido: ' . $c['campo']];
        }
        $numeric = "CAST(COALESCE(NULLIF(TRIM($col), ''), '0') AS DECIMAL(24,4))";
        // Legacy numbers are text: Minimum and Maximum compare as numbers when every filled value is a number, otherwise as text
        $is_number = "TRIM($col) REGEXP '^-?[0-9]+([.][0-9]+)?$'";
        $all_numbers = "SUM(TRIM($col) <> '' AND NOT ($is_number)) = 0 AND SUM($is_number) > 0";
        $as_number = "CASE WHEN $is_number THEN CAST(TRIM($col) AS DECIMAL(24,4)) END";
        $expression = match ($c['funcion']) {
            'suma' => "SUM($numeric)", 'promedio' => "AVG($numeric)", 'cuenta' => "COUNT($col)", default => $col,
            'minimo' => "IF($all_numbers, MIN($as_number), MIN($col))", 'maximo' => "IF($all_numbers, MAX($as_number), MAX($col))",
        };
        $select[] = $expression;
        $titles[] = $c['titulo'] !== '' ? text_cut($c['titulo'], 60) : $c['campo'];
        if ($grouped && !in_array($c['funcion'], ['suma', 'promedio', 'minimo', 'maximo', 'cuenta'], true)) {
            $group[] = (string) ($i + 1);
        }
        if ($c['orden'] !== '') {
            $direction = $c['orden'] === 'desc' ? ' DESC' : ' ASC';
            if (in_array($c['funcion'], ['', 'agrupar'], true)) {
                // Numbers first by value, then the rest by text: 2 before 10
                $order[] = "CASE WHEN $is_number THEN 0 ELSE 1 END$direction, $as_number$direction, $col$direction";
            } else {
                $order[] = ($i + 1) . $direction;
            }
        }
    }
    $where = [];
    $params = [];
    foreach ($def['condiciones'] as $n => $c) {
        if ($c['izq'] === '') {
            return ['error' => 'Elija el campo de la condición ' . ($n + 1) . '.'];
        }
        $left = query_column($c['izq'], $tables, $schema);
        if ($left === null || !isset(QUERY_OPERATORS[$c['op']])) {
            return ['error' => 'Condición no válida.'];
        }
        $number = static fn(string $x): string => "CAST(COALESCE(NULLIF(TRIM($x), ''), '0') AS DECIMAL(24,4))";
        $comparison = in_array($c['op'], ['>', '>=', '<', '<='], true);
        if ($c['tipo'] === 'campo') {
            $right = query_column($c['der'], $tables, $schema);
            if ($right === null || in_array($c['op'], ['contiene', 'empieza'], true)) {
                return ['error' => 'Condición no válida.'];
            }
            $where[] = $comparison ? $number($left) . " {$c['op']} " . $number($right) : "TRIM($left) {$c['op']} TRIM($right)";
            continue;
        }
        if ($c['der'] === '' || text_len($c['der']) > 100) {
            return ['error' => 'Indique el valor de la condición ' . ($n + 1) . '.'];
        }
        if ($comparison) {
            if (!is_numeric($c['der']) || thousands_point($c['der'], 4)) {
                return ['error' => 'La condición ' . ($n + 1) . ' compara con un número.'];
            }
            $where[] = $number($left) . " {$c['op']} ?";
            $params[] = $c['der'];
        } elseif ($c['op'] === 'contiene' || $c['op'] === 'empieza') {
            $where[] = "TRIM($left) LIKE ?";
            $params[] = ($c['op'] === 'contiene' ? '%' : '') . addcslashes($c['der'], '%_\\') . '%';
        } else {
            $where[] = "TRIM($left) {$c['op']} ?";
            $params[] = trim($c['der']);
        }
    }
    $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . implode(', ', array_map(static fn(string $t): string => "`$t`", $tables))
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ($group ? ' GROUP BY ' . implode(', ', $group) : '')
        . ($order ? ' ORDER BY ' . implode(', ', $order) : '') . ' LIMIT ' . (QUERY_MAXROWS + 1);
    return ['sql' => $sql, 'parametros' => $params, 'titulos' => $titles];
}

// Run the query in a read-only transaction with a time limit. Returns ['titulos' => ..., 'filas' => ..., 'recortado' => bool] or ['error' => message].
function query_run(PDO $bd, array $query_def): array
{
    try {
        $bd->exec('START TRANSACTION READ ONLY');
        $st = $bd->prepare('SET STATEMENT max_statement_time=' . QUERY_MAXSECS . ' FOR ' . $query_def['sql']);
        $st->execute($query_def['parametros']);
        $rows = $st->fetchAll(PDO::FETCH_NUM);
        $bd->exec('ROLLBACK');
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->exec('ROLLBACK');
        }
        error_log('ERROR: [1/2] query builder query failed');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'La consulta no se pudo ejecutar. Revise las tablas, los campos y el tiempo máximo de ' . QUERY_MAXSECS . ' segundos.'];
    }
    $cut = count($rows) > QUERY_MAXROWS;
    return ['titulos' => $query_def['titulos'], 'filas' => array_slice($rows, 0, QUERY_MAXROWS), 'recortado' => $cut];
}

// Saved queries of the session client, in the control database
function query_saved(int $client_id): array
{
    $st = db()->prepare('SELECT id, nombre, usuario, creado FROM sori_consultas WHERE cliente_id = ? ORDER BY nombre');
    $st->execute([$client_id]);
    return $st->fetchAll();
}

function query_savedone(int $client_id, int $id): ?array
{
    $st = db()->prepare('SELECT id, nombre, definicion FROM sori_consultas WHERE cliente_id = ? AND id = ?');
    $st->execute([$client_id, $id]);
    $row = $st->fetch();
    return $row ?: null;
}

// Save a new query or replace the one with the same name. Returns an error message or null.
function query_save(int $client_id, string $user, string $name, array $def): ?string
{
    $name = trim($name);
    if ($name === '' || text_len($name) > 100) {
        return 'Indique un nombre de hasta 100 caracteres.';
    }
    db()->prepare('INSERT INTO sori_consultas (cliente_id, nombre, definicion, usuario) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE definicion = VALUES(definicion), usuario = VALUES(usuario)')
        ->execute([$client_id, $name, json_encode($def, JSON_UNESCAPED_UNICODE), substr($user, 0, 30)]);
    return null;
}

// A CSV line like the previous program: comma-separated values
function query_csv(array $titles, array $rows): string
{
    $flow = fopen('php://temp', 'w+');
    $safe_cell = static fn($v) => $v === null ? '' : (is_string($v) && (preg_match('/^[=+@\t\r\n]/', $v) || ($v !== '' && $v[0] === '-' && !is_numeric($v))) ? "'" . $v : $v);
    fputcsv($flow, array_map($safe_cell, $titles), ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($flow, array_map($safe_cell, $row), ',', '"', '');
    }
    rewind($flow);
    return "\xEF\xBB\xBF" . stream_get_contents($flow);
}

// Definition from the form: tables, chosen fields (with function, order and title) and conditions
function query_formdef(array $post): array
{
    $fields = [];
    foreach ((array) ($post['elegidos'] ?? []) as $reference) {
        $reference = field($reference);
        $fields[] = [
            'campo' => $reference, 'funcion' => field($post['cfg_funcion'][$reference] ?? ''), 'orden' => field($post['cfg_orden'][$reference] ?? ''),
            'titulo' => field($post['cfg_titulo'][$reference] ?? ''),
        ];
    }
    $conditions = [];
    foreach ((array) ($post['cond_izq'] ?? []) as $i => $left) {
        $conditions[] = ['izq' => field($left), 'op' => field($post['cond_op'][$i] ?? '='), 'tipo' => field($post['cond_tipo'][$i] ?? 'valor'), 'der' => field($post['cond_der'][$i] ?? '')];
    }
    return query_definition(['tablas' => $post['tablas'] ?? [], 'campos' => $fields, 'condiciones' => $conditions]);
}
