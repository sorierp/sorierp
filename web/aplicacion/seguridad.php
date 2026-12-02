<?php
// SORI protege: usuarios, grupos y permisos por módulo, como la seguridad del programa anterior.
// Un usuario pertenece a grupos; cada grupo tiene permisos por módulo; el usuario puede lo que alguno de sus grupos permite.
// Sin grupos, el usuario conserva su rol: el administrador del cliente puede todo, el editor puede todo menos administrar
// la seguridad y los demás solo consultan e imprimen. Los grupos se pueden traer del programa anterior (CGRUPOS y CPERMXGRUPXMOD).
// FILE: aplicacion/seguridad.php
declare(strict_types=1);

const PERMISOS = ['consultar' => 'Consultar', 'grabar' => 'Grabar / Modificar', 'borrar' => 'Borrar', 'imprimir' => 'Imprimir', 'reimprimir' => 'Reimprimir',
    'anular' => 'Anular', 'bodega' => 'Cambiar bodega', 'lista' => 'Cambiar lista de valor'];
// Permisos y módulos del programa anterior (CPERMISOS y CMODULOS) y su equivalente en Sori
const PERMISOS_ANTERIORES = ['1' => 'consultar', '2' => 'grabar', '3' => 'borrar', '4' => 'imprimir', '41' => 'reimprimir', '26' => 'anular', '43' => 'bodega', '44' => 'lista'];
const MODULOS_ANTERIORES = ['12' => ['terceros'], '603' => ['productos'], '604' => ['facturas'], '6041' => ['facturas'], '6042' => ['facturas'], '6111' => ['facturas'],
    '611' => ['compras', 'inventario'], '626' => ['cobros'], '628' => ['pagos'], '633' => ['traslados'], '709' => ['bonos'], '132' => ['recaudos'],
    '104' => ['contabilidad'], '125' => ['contabilidad'], '129' => ['pagos'], '995' => ['informes'], '997' => ['informes']];

// Módulos a los que se da permiso: los de la aplicación, los informes y el consultador
function modulos_permiso(array $modulos): array
{
    $lista = [];
    foreach ($modulos as $m) {
        $lista[$m['id']] = $m['nombre'];
    }
    return $lista + ['informes' => 'Informes', 'consultador' => 'Consultador'];
}

// Permisos del usuario de la sesión: ['*' => true] si puede todo, o [módulo => [permiso => true]]
function permisos_usuario(): array
{
    static $permisos = null;
    if ($permisos !== null) {
        return $permisos;
    }
    $u = usuario();
    if ($u === null || $u['codigo_cliente'] === null) {
        return $permisos = [];
    }
    if ($u['rol'] === 'admin') {
        return $permisos = ['*' => true];
    }
    $st = bd()->prepare('SELECT p.modulo, p.permiso FROM sori_grupo_permisos p JOIN sori_usuario_grupos g ON g.grupo_id = p.grupo_id WHERE g.usuario_id = ?');
    $st->execute([(int) $u['id']]);
    $filas = $st->fetchAll(PDO::FETCH_NUM);
    if ($filas) {
        $permisos = [];
        foreach ($filas as [$modulo, $permiso]) {
            $permisos[$modulo][$permiso] = true;
        }
        return $permisos;
    }
    // Sin grupos: el editor puede todo; los demás consultan e imprimen
    $acciones = $u['rol'] === 'editor' ? array_keys(PERMISOS) : ['consultar', 'imprimir', 'reimprimir'];
    return $permisos = ['*' => array_fill_keys($acciones, true)];
}

// ¿Puede el usuario hacer esta acción en el módulo? Grabar, borrar y las demás exigen también consultar.
function permiso(string $modulo, string $accion = 'consultar'): bool
{
    $permisos = permisos_usuario();
    if (($permisos['*'] ?? null) === true) {
        return true;
    }
    $del_modulo = $permisos[$modulo] ?? $permisos['*'] ?? [];
    return !empty($del_modulo[$accion]) && ($accion === 'consultar' || !empty($del_modulo['consultar']));
}

// Solo el administrador del cliente administra la seguridad
function es_administrador(): bool
{
    $u = usuario();
    return $u !== null && $u['codigo_cliente'] !== null && $u['rol'] === 'admin';
}

function grupos_cliente(int $cliente_id): array
{
    $st = bd()->prepare('SELECT g.id, g.nombre, (SELECT COUNT(*) FROM sori_usuario_grupos x WHERE x.grupo_id = g.id) AS usuarios FROM sori_grupos g WHERE g.cliente_id = ? ORDER BY g.nombre');
    $st->execute([$cliente_id]);
    return $st->fetchAll();
}

function permisos_grupo(int $grupo_id): array
{
    $st = bd()->prepare('SELECT modulo, permiso FROM sori_grupo_permisos WHERE grupo_id = ?');
    $st->execute([$grupo_id]);
    $permisos = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$modulo, $permiso]) {
        $permisos[$modulo][$permiso] = true;
    }
    return $permisos;
}

// El grupo pertenece al cliente
function grupo_valido(int $cliente_id, int $grupo_id): bool
{
    $st = bd()->prepare('SELECT 1 FROM sori_grupos WHERE cliente_id = ? AND id = ?');
    $st->execute([$cliente_id, $grupo_id]);
    return (bool) $st->fetchColumn();
}

function usuarios_cliente(int $cliente_id): array
{
    $st = bd()->prepare("SELECT u.id, u.usuario, u.nombre, u.rol, u.activo, (SELECT GROUP_CONCAT(g.nombre ORDER BY g.nombre SEPARATOR ', ') FROM sori_usuario_grupos x JOIN sori_grupos g ON g.id = x.grupo_id WHERE x.usuario_id = u.id) AS grupos
        FROM sori_usuarios u WHERE u.cliente_id = ? ORDER BY u.usuario");
    $st->execute([$cliente_id]);
    return $st->fetchAll();
}

// Guarda los permisos de un grupo: reemplaza los anteriores con los marcados que existen. $marcados es [módulo => [permiso => valor]].
function permisos_grupo_guardar(int $grupo_id, array $marcados, array $modulos): void
{
    bd()->prepare('DELETE FROM sori_grupo_permisos WHERE grupo_id = ?')->execute([$grupo_id]);
    $ins = bd()->prepare('INSERT INTO sori_grupo_permisos (grupo_id, modulo, permiso) VALUES (?, ?, ?)');
    foreach ($marcados as $modulo => $acciones) {
        if (!isset($modulos[$modulo]) || !is_array($acciones)) {
            continue;
        }
        foreach (array_keys($acciones) as $accion) {
            if (isset(PERMISOS[$accion])) {
                $ins->execute([$grupo_id, $modulo, $accion]);
            }
        }
    }
}

// Trae los grupos del programa anterior (CGRUPOS y CPERMXGRUPXMOD) a Sori. Un grupo que ya existe se omite. Devuelve cuántos creó.
function grupos_importar(PDO $bd_cliente, int $cliente_id, array $modulos): int
{
    $creados = 0;
    $existe = bd()->prepare('SELECT id FROM sori_grupos WHERE cliente_id = ? AND nombre = ?');
    $crear = bd()->prepare('INSERT INTO sori_grupos (cliente_id, nombre) VALUES (?, ?)');
    $permisos = $bd_cliente->prepare('SELECT CodModulo, CodPermiso FROM CPERMXGRUPXMOD WHERE CodGrupo = ?');
    foreach ($bd_cliente->query('SELECT TRIM(Codigo) AS codigo, TRIM(Nombre) AS nombre FROM CGRUPOS')->fetchAll() as $g) {
        $nombre = recortar_texto($g['nombre'], 50);
        $existe->execute([$cliente_id, $nombre]);
        if ($nombre === '' || $existe->fetchColumn()) {
            continue;
        }
        $crear->execute([$cliente_id, $nombre]);
        $grupo_id = (int) bd()->lastInsertId();
        $marcados = [];
        $permisos->execute([$g['codigo']]);
        foreach ($permisos->fetchAll(PDO::FETCH_NUM) as [$modulo_anterior, $permiso_anterior]) {
            foreach (MODULOS_ANTERIORES[trim((string) $modulo_anterior)] ?? [] as $modulo) {
                $accion = PERMISOS_ANTERIORES[trim((string) $permiso_anterior)] ?? (in_array($modulo, ['informes'], true) ? 'imprimir' : null);
                if ($accion !== null) {
                    $marcados[$modulo][$accion] = true;
                }
                if ($modulo === 'informes') {
                    $marcados[$modulo]['consultar'] = true;
                }
            }
        }
        permisos_grupo_guardar($grupo_id, $marcados, $modulos);
        $creados++;
    }
    return $creados;
}

// Crea un usuario del cliente. Devuelve un mensaje de error o null.
function usuario_crear(int $cliente_id, string $usuario, string $nombre, string $clave, string $rol, array $grupos): ?string
{
    if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $usuario)) {
        return 'El usuario lleva de 3 a 30 letras, números, punto, guion o guion bajo.';
    }
    if ($nombre === '' || largo_texto($nombre) > 100) {
        return 'Indique el nombre, de hasta 100 caracteres.';
    }
    if (largo_texto($clave) < 8 || largo_texto($clave) > 200) {
        return 'La clave lleva al menos 8 caracteres.';
    }
    if (!in_array($rol, ['admin', 'editor', 'user'], true)) {
        return 'Rol no válido.';
    }
    $st = bd()->prepare('SELECT 1 FROM sori_usuarios WHERE usuario = ?');
    $st->execute([$usuario]);
    if ($st->fetchColumn()) {
        return 'Ya existe un usuario con ese nombre.';
    }
    foreach ($grupos as $grupo_id) {
        if (!grupo_valido($cliente_id, (int) $grupo_id)) {
            return 'Grupo no válido.';
        }
    }
    bd()->beginTransaction();
    bd()->prepare('INSERT INTO sori_usuarios (cliente_id, usuario, nombre, clave_hash, rol) VALUES (?, ?, ?, ?, ?)')
        ->execute([$cliente_id, $usuario, $nombre, password_hash($clave, PASSWORD_DEFAULT), $rol]);
    $id = (int) bd()->lastInsertId();
    $ins = bd()->prepare('INSERT INTO sori_usuario_grupos (usuario_id, grupo_id) VALUES (?, ?)');
    foreach (array_unique(array_map('intval', $grupos)) as $grupo_id) {
        $ins->execute([$id, $grupo_id]);
    }
    bd()->commit();
    return null;
}

// Cambia el rol, el estado, la clave (opcional) y los grupos de un usuario del cliente. Devuelve un mensaje de error o null.
function usuario_actualizar(int $cliente_id, int $usuario_id, int $propio_id, string $nombre, string $rol, bool $activo, string $clave, array $grupos): ?string
{
    $st = bd()->prepare('SELECT 1 FROM sori_usuarios WHERE cliente_id = ? AND id = ?');
    $st->execute([$cliente_id, $usuario_id]);
    if (!$st->fetchColumn()) {
        return 'Usuario no encontrado.';
    }
    if (!in_array($rol, ['admin', 'editor', 'user'], true) || $nombre === '' || largo_texto($nombre) > 100) {
        return 'Nombre o rol no válidos.';
    }
    if ($clave !== '' && (largo_texto($clave) < 8 || largo_texto($clave) > 200)) {
        return 'La clave lleva al menos 8 caracteres.';
    }
    if ($usuario_id === $propio_id && (!$activo || $rol !== 'admin')) {
        return 'No puede quitarse a sí mismo el acceso ni el rol de administrador.';
    }
    foreach ($grupos as $grupo_id) {
        if (!grupo_valido($cliente_id, (int) $grupo_id)) {
            return 'Grupo no válido.';
        }
    }
    bd()->beginTransaction();
    bd()->prepare('UPDATE sori_usuarios SET nombre = ?, rol = ?, activo = ? WHERE cliente_id = ? AND id = ?')->execute([$nombre, $rol, $activo ? 1 : 0, $cliente_id, $usuario_id]);
    if ($clave !== '') {
        bd()->prepare('UPDATE sori_usuarios SET clave_hash = ? WHERE cliente_id = ? AND id = ?')->execute([password_hash($clave, PASSWORD_DEFAULT), $cliente_id, $usuario_id]);
    }
    bd()->prepare('DELETE FROM sori_usuario_grupos WHERE usuario_id = ?')->execute([$usuario_id]);
    $ins = bd()->prepare('INSERT INTO sori_usuario_grupos (usuario_id, grupo_id) VALUES (?, ?)');
    foreach (array_unique(array_map('intval', $grupos)) as $grupo_id) {
        $ins->execute([$usuario_id, $grupo_id]);
    }
    bd()->commit();
    return null;
}
