<?php
// SORI consulta: el consultador del programa anterior. El usuario elige tablas, campos, funciones, condiciones y orden; el servidor arma
// una consulta de solo lectura con nombres de la base del cliente y valores como parámetros. No se acepta SQL escrito a mano.
// Las consultas se guardan por cliente (el programa anterior las guardaba en archivos .RPC) y se pueden descargar en CSV.
// FILE: aplicacion/consultador.php
declare(strict_types=1);

const CONSULTADOR_TABLAS_MAX = 3;
const CONSULTADOR_CAMPOS_MAX = 30;
const CONSULTADOR_CONDICIONES_MAX = 8;
const CONSULTADOR_FILAS_MAX = 5000;
const CONSULTADOR_SEGUNDOS_MAX = 15;
// Tablas y columnas que nunca se ofrecen: usuarios y claves del programa anterior, y las claves, tokens y licencias de la empresa
const CONSULTADOR_TABLAS_PROHIBIDAS = '/^(CUSUARIO|CGRUPOSXUSUARIO|CPERMISOS|CPERMXGRUPXMOD|CPERMISOSXMUDULO|CGRUPOS)$/i';
const CONSULTADOR_COLUMNAS_PROHIBIDAS = '/(contrasena|clave|token|licencia|^T10(POS|NCPOS|NDPOS)$)/i';
const CONSULTADOR_FUNCIONES = ['' => 'Ninguna', 'agrupar' => 'Agrupar', 'suma' => 'Suma', 'promedio' => 'Promedio', 'minimo' => 'Mínimo', 'maximo' => 'Máximo', 'cuenta' => 'Cuenta'];
const CONSULTADOR_OPERADORES = ['=' => 'es igual a', '<>' => 'es distinto de', 'contiene' => 'contiene', 'empieza' => 'empieza por', '>' => 'es mayor que', '>=' => 'es mayor o igual que', '<' => 'es menor que', '<=' => 'es menor o igual que'];

// Tablas y columnas permitidas de la base del cliente: ['T104DOCUMENTO' => ['T104Agno', ...], ...]
function consultador_esquema(PDO $bd): array
{
    $esquema = [];
    foreach ($bd->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION')->fetchAll(PDO::FETCH_NUM) as [$tabla, $columna]) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $tabla) || !preg_match('/^[A-Za-z0-9_]+$/', $columna)
            || preg_match(CONSULTADOR_TABLAS_PROHIBIDAS, $tabla) || preg_match(CONSULTADOR_COLUMNAS_PROHIBIDAS, $columna)) {
            continue;
        }
        $esquema[$tabla][] = $columna;
    }
    return $esquema;
}

// Normaliza lo que llega del formulario o de una consulta guardada a una definición con la forma esperada
function consultador_definicion(array $entrada): array
{
    $tablas = array_values(array_unique(array_filter(array_map('campo', (array) ($entrada['tablas'] ?? [])), 'strlen')));
    $campos = [];
    foreach ((array) ($entrada['campos'] ?? []) as $i => $c) {
        $campo = campo(is_array($c) ? ($c['campo'] ?? '') : $c);
        if ($campo !== '') {
            $campos[] = ['campo' => $campo, 'funcion' => campo(is_array($c) ? ($c['funcion'] ?? '') : ''), 'orden' => campo(is_array($c) ? ($c['orden'] ?? '') : ''), 'titulo' => campo(is_array($c) ? ($c['titulo'] ?? '') : '')];
        }
    }
    $condiciones = [];
    foreach ((array) ($entrada['condiciones'] ?? []) as $c) {
        if (is_array($c) && campo($c['izq'] ?? '') !== '') {
            $condiciones[] = ['izq' => campo($c['izq']), 'op' => campo($c['op'] ?? '='), 'tipo' => campo($c['tipo'] ?? 'valor') === 'campo' ? 'campo' : 'valor', 'der' => campo($c['der'] ?? '')];
        }
    }
    return ['tablas' => $tablas, 'campos' => $campos, 'condiciones' => $condiciones];
}

// `TABLA`.`COLUMNA` si está en las tablas elegidas y permitida; si no, null
function consultador_columna(string $referencia, array $tablas, array $esquema): ?string
{
    $partes = explode('.', $referencia);
    if (count($partes) !== 2 || !in_array($partes[0], $tablas, true) || !in_array($partes[1], $esquema[$partes[0]] ?? [], true)) {
        return null;
    }
    return '`' . $partes[0] . '`.`' . $partes[1] . '`';
}

// Arma la consulta. Devuelve ['sql' => ..., 'parametros' => [...], 'titulos' => [...]] o ['error' => mensaje].
function consultador_construir(array $esquema, array $def): array
{
    $tablas = $def['tablas'];
    if (!$tablas || count($tablas) > CONSULTADOR_TABLAS_MAX) {
        return ['error' => 'Elija de una a ' . CONSULTADOR_TABLAS_MAX . ' tablas.'];
    }
    foreach ($tablas as $t) {
        if (!isset($esquema[$t])) {
            return ['error' => 'Tabla no válida: ' . $t];
        }
    }
    if (!$def['campos'] || count($def['campos']) > CONSULTADOR_CAMPOS_MAX) {
        return ['error' => 'Elija de uno a ' . CONSULTADOR_CAMPOS_MAX . ' campos.'];
    }
    if (count($def['condiciones']) > CONSULTADOR_CONDICIONES_MAX) {
        return ['error' => 'Demasiadas condiciones.'];
    }
    $agregado = false;
    foreach ($def['campos'] as $c) {
        if (!isset(CONSULTADOR_FUNCIONES[$c['funcion']]) || !in_array($c['orden'], ['', 'asc', 'desc'], true)) {
            return ['error' => 'Función u orden no válidos.'];
        }
        $agregado = $agregado || in_array($c['funcion'], ['suma', 'promedio', 'minimo', 'maximo', 'cuenta'], true);
    }
    $select = [];
    $titulos = [];
    $grupo = [];
    $orden = [];
    foreach ($def['campos'] as $i => $c) {
        $col = consultador_columna($c['campo'], $tablas, $esquema);
        if ($col === null) {
            return ['error' => 'Campo no válido: ' . $c['campo']];
        }
        $numerico = "CAST(COALESCE(NULLIF(TRIM($col), ''), '0') AS DECIMAL(24,4))";
        $expresion = match ($c['funcion']) {
            'suma' => "SUM($numerico)", 'promedio' => "AVG($numerico)", 'minimo' => "MIN($col)", 'maximo' => "MAX($col)", 'cuenta' => "COUNT($col)", default => $col,
        };
        $select[] = $expresion;
        $titulos[] = $c['titulo'] !== '' ? recortar_texto($c['titulo'], 60) : $c['campo'];
        if ($agregado && !in_array($c['funcion'], ['suma', 'promedio', 'minimo', 'maximo', 'cuenta'], true)) {
            $grupo[] = (string) ($i + 1);
        }
        if ($c['orden'] !== '') {
            $orden[] = ($i + 1) . ($c['orden'] === 'desc' ? ' DESC' : ' ASC');
        }
    }
    $donde = [];
    $parametros = [];
    foreach ($def['condiciones'] as $n => $c) {
        $izq = consultador_columna($c['izq'], $tablas, $esquema);
        if ($izq === null || !isset(CONSULTADOR_OPERADORES[$c['op']])) {
            return ['error' => 'Condición no válida.'];
        }
        $numero = static fn(string $x): string => "CAST(COALESCE(NULLIF(TRIM($x), ''), '0') AS DECIMAL(24,4))";
        $comparacion = in_array($c['op'], ['>', '>=', '<', '<='], true);
        if ($c['tipo'] === 'campo') {
            $der = consultador_columna($c['der'], $tablas, $esquema);
            if ($der === null || in_array($c['op'], ['contiene', 'empieza'], true)) {
                return ['error' => 'Condición no válida.'];
            }
            $donde[] = $comparacion ? $numero($izq) . " {$c['op']} " . $numero($der) : "TRIM($izq) {$c['op']} TRIM($der)";
            continue;
        }
        if ($c['der'] === '' || largo_texto($c['der']) > 100) {
            return ['error' => 'Indique el valor de la condición ' . ($n + 1) . '.'];
        }
        if ($comparacion) {
            if (!is_numeric($c['der'])) {
                return ['error' => 'La condición ' . ($n + 1) . ' compara con un número.'];
            }
            $donde[] = $numero($izq) . " {$c['op']} ?";
            $parametros[] = $c['der'];
        } elseif ($c['op'] === 'contiene' || $c['op'] === 'empieza') {
            $donde[] = "TRIM($izq) LIKE ?";
            $parametros[] = ($c['op'] === 'contiene' ? '%' : '') . addcslashes($c['der'], '%_\\') . '%';
        } else {
            $donde[] = "TRIM($izq) {$c['op']} ?";
            $parametros[] = trim($c['der']);
        }
    }
    $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . implode(', ', array_map(static fn(string $t): string => "`$t`", $tablas))
        . ($donde ? ' WHERE ' . implode(' AND ', $donde) : '') . ($grupo ? ' GROUP BY ' . implode(', ', $grupo) : '')
        . ($orden ? ' ORDER BY ' . implode(', ', $orden) : '') . ' LIMIT ' . (CONSULTADOR_FILAS_MAX + 1);
    return ['sql' => $sql, 'parametros' => $parametros, 'titulos' => $titulos];
}

// Ejecuta la consulta en una transacción de solo lectura y con tiempo máximo. Devuelve ['titulos' => ..., 'filas' => ..., 'recortado' => bool] o ['error' => mensaje].
function consultador_ejecutar(PDO $bd, array $consulta): array
{
    try {
        $bd->exec('START TRANSACTION READ ONLY');
        $st = $bd->prepare('SET STATEMENT max_statement_time=' . CONSULTADOR_SEGUNDOS_MAX . ' FOR ' . $consulta['sql']);
        $st->execute($consulta['parametros']);
        $filas = $st->fetchAll(PDO::FETCH_NUM);
        $bd->exec('ROLLBACK');
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->exec('ROLLBACK');
        }
        error_log('sori: consulta del consultador falló: ' . $ex->getMessage());
        return ['error' => 'La consulta no se pudo ejecutar. Revise las tablas, los campos y el tiempo máximo de ' . CONSULTADOR_SEGUNDOS_MAX . ' segundos.'];
    }
    $recortado = count($filas) > CONSULTADOR_FILAS_MAX;
    return ['titulos' => $consulta['titulos'], 'filas' => array_slice($filas, 0, CONSULTADOR_FILAS_MAX), 'recortado' => $recortado];
}

// Consultas guardadas del cliente de la sesión, en la base de control
function consultas_guardadas(int $cliente_id): array
{
    $st = bd()->prepare('SELECT id, nombre, usuario, creado FROM sori_consultas WHERE cliente_id = ? ORDER BY nombre');
    $st->execute([$cliente_id]);
    return $st->fetchAll();
}

function consulta_guardada(int $cliente_id, int $id): ?array
{
    $st = bd()->prepare('SELECT id, nombre, definicion FROM sori_consultas WHERE cliente_id = ? AND id = ?');
    $st->execute([$cliente_id, $id]);
    $fila = $st->fetch();
    return $fila ?: null;
}

// Guarda una consulta nueva o reemplaza la del mismo nombre. Devuelve un mensaje de error o null.
function consulta_guardar(int $cliente_id, string $usuario, string $nombre, array $def): ?string
{
    $nombre = trim($nombre);
    if ($nombre === '' || largo_texto($nombre) > 100) {
        return 'Indique un nombre de hasta 100 caracteres.';
    }
    bd()->prepare('INSERT INTO sori_consultas (cliente_id, nombre, definicion, usuario) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE definicion = VALUES(definicion), usuario = VALUES(usuario)')
        ->execute([$cliente_id, $nombre, json_encode($def, JSON_UNESCAPED_UNICODE), substr($usuario, 0, 30)]);
    return null;
}

// Una línea CSV como la del programa anterior: valores separados por comas
function consultador_csv(array $titulos, array $filas): string
{
    $flujo = fopen('php://temp', 'w+');
    fputcsv($flujo, $titulos, ',', '"', '\\');
    foreach ($filas as $fila) {
        fputcsv($flujo, array_map(static fn($v) => $v === null ? '' : (is_string($v) && preg_match('/^([=+@]|-[^0-9.])/', $v) ? "'" . $v : $v), $fila), ',', '"', '\\');
    }
    rewind($flujo);
    return "\xEF\xBB\xBF" . stream_get_contents($flujo);
}

// Definición a partir del formulario: tablas, campos elegidos (con su función, orden y título) y condiciones
function consultador_definicion_formulario(array $post): array
{
    $campos = [];
    foreach ((array) ($post['elegidos'] ?? []) as $referencia) {
        $referencia = campo($referencia);
        $campos[] = [
            'campo' => $referencia, 'funcion' => campo($post['cfg_funcion'][$referencia] ?? ''), 'orden' => campo($post['cfg_orden'][$referencia] ?? ''),
            'titulo' => campo($post['cfg_titulo'][$referencia] ?? ''),
        ];
    }
    $condiciones = [];
    foreach ((array) ($post['cond_izq'] ?? []) as $i => $izq) {
        $condiciones[] = ['izq' => campo($izq), 'op' => campo($post['cond_op'][$i] ?? '='), 'tipo' => campo($post['cond_tipo'][$i] ?? 'valor'), 'der' => campo($post['cond_der'][$i] ?? '')];
    }
    return consultador_definicion(['tablas' => $post['tablas'] ?? [], 'campos' => $campos, 'condiciones' => $condiciones]);
}
