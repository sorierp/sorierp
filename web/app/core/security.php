<?php
// SORI protects: users, groups and permissions per module, like the security of the previous program.
// A user belongs to groups; each group has permissions per module; the user can do what any of their groups allows.
// Without groups, the user keeps their role: the client admin can do everything, the editor can do everything except administer
// security and the rest only view and print. Groups can be imported from the previous program (CGRUPOS and CPERMXGRUPXMOD).
// FILE: app/core/security.php
declare(strict_types=1);

const PERMS = ['consultar' => 'Consultar', 'grabar' => 'Grabar / Modificar', 'borrar' => 'Borrar', 'imprimir' => 'Imprimir', 'reimprimir' => 'Reimprimir',
    'anular' => 'Anular', 'bodega' => 'Cambiar bodega', 'lista' => 'Cambiar lista de valor',
    'precio' => 'Cambiar precio en POS', 'descuento' => 'Dar descuento en POS'];
// Permissions that only exist in one module and are never given without a group
const PERMS_ONLY = ['precio' => 'pos', 'descuento' => 'pos'];
// Permissions and modules of the previous program (CPERMISOS and CMODULOS) and their Sori equivalent
const LEGACY_PERMS = ['1' => 'consultar', '2' => 'grabar', '3' => 'borrar', '4' => 'imprimir', '41' => 'reimprimir', '26' => 'anular', '43' => 'bodega', '44' => 'lista'];
const LEGACY_MODULES = ['12' => ['terceros'], '603' => ['productos'], '604' => ['facturas'], '6041' => ['facturas'], '6042' => ['facturas'], '6111' => ['facturas'],
    '611' => ['compras', 'inventario'], '626' => ['cobros'], '628' => ['pagos'], '633' => ['traslados'], '709' => ['bonos'], '132' => ['recaudos'],
    '104' => ['contabilidad'], '125' => ['gastos'], '129' => ['gastos'],
    '10' => ['empresa'], '49' => ['calendario'], '115' => ['conciliacion'], '140' => ['nomina'], '629' => ['resoluciones'], '664' => ['certificados'], '998' => ['depreciacion'], '995' => ['informes'], '997' => ['informes']];

// Modules that get permissions: the application ones, the reports and the query builder
function perm_modules(array $modules): array
{
    $list = [];
    foreach ($modules as $m) {
        $list[$m['id']] = $m['nombre'];
    }
    return $list + ['informes' => 'Informes', 'consultador' => 'Consultador'];
}

// Permissions of the session user: ['*' => true] if everything is allowed, or [module => [permission => true]]
function perm_user(): array
{
    static $permissions = null;
    if ($permissions !== null) {
        return $permissions;
    }
    $u = user();
    if ($u === null || $u['codigo_cliente'] === null) {
        return $permissions = [];
    }
    if ($u['rol'] === 'admin') {
        return $permissions = ['*' => true];
    }
    $st = db()->prepare('SELECT p.modulo, p.permiso FROM sori_usuario_grupos g LEFT JOIN sori_grupo_permisos p ON p.grupo_id = g.grupo_id WHERE g.usuario_id = ?');
    $st->execute([(int) $u['id']]);
    $rows = $st->fetchAll(PDO::FETCH_NUM);
    if ($rows) {
        $permissions = [];
        foreach ($rows as [$module, $permission]) {
            if ($module !== null) {
                $permissions[$module][$permission] = true;
            }
        }
        return $permissions;
    }
    // Without groups: the editor can do everything except the PERMS_ONLY ones; the rest view and print
    $actions = $u['rol'] === 'editor' ? array_keys(array_diff_key(PERMS, PERMS_ONLY)) : ['consultar', 'imprimir', 'reimprimir'];
    return $permissions = ['*' => array_fill_keys($actions, true)];
}

// Can the user do this action in the module? Saving, deleting and the rest also require viewing.
function perm(string $module, string $action = 'consultar'): bool
{
    $permissions = perm_user();
    if (($permissions['*'] ?? null) === true) {
        return true;
    }
    $del_modulo = $permissions[$module] ?? $permissions['*'] ?? [];
    return !empty($del_modulo[$action]) && ($action === 'consultar' || !empty($del_modulo['consultar']));
}

// The administrator of a client manages its security; support does it on the client it is working on
function is_admin(): bool
{
    $u = user();
    return $u !== null && $u['codigo_cliente'] !== null && $u['rol'] === 'admin';
}

function group_list(int $client_id): array
{
    $st = db()->prepare('SELECT g.id, g.nombre, (SELECT COUNT(*) FROM sori_usuario_grupos x WHERE x.grupo_id = g.id) AS usuarios FROM sori_grupos g WHERE g.cliente_id = ? ORDER BY g.nombre');
    $st->execute([$client_id]);
    return $st->fetchAll();
}

function perm_group(int $group_id): array
{
    $st = db()->prepare('SELECT modulo, permiso FROM sori_grupo_permisos WHERE grupo_id = ?');
    $st->execute([$group_id]);
    $permissions = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$module, $permission]) {
        $permissions[$module][$permission] = true;
    }
    return $permissions;
}

// The group belongs to the client
function group_valid(int $client_id, int $group_id): bool
{
    $st = db()->prepare('SELECT 1 FROM sori_grupos WHERE cliente_id = ? AND id = ?');
    $st->execute([$client_id, $group_id]);
    return (bool) $st->fetchColumn();
}

function user_list(int $client_id): array
{
    $st = db()->prepare("SELECT u.id, u.usuario, u.nombre, u.rol, u.activo, (SELECT GROUP_CONCAT(x.grupo_id) FROM sori_usuario_grupos x WHERE x.usuario_id = u.id) AS grupos
        FROM sori_usuarios u WHERE u.cliente_id = ? ORDER BY u.usuario");
    $st->execute([$client_id]);
    return $st->fetchAll();
}

// Save the permissions of a group: replaces the previous ones with the checked ones that exist. $marcados is [module => [permission => value]].
function perm_savegroup(int $group_id, array $checked_items, array $modules): void
{
    db()->prepare('DELETE FROM sori_grupo_permisos WHERE grupo_id = ?')->execute([$group_id]);
    $ins = db()->prepare('INSERT INTO sori_grupo_permisos (grupo_id, modulo, permiso) VALUES (?, ?, ?)');
    foreach ($checked_items as $module => $actions) {
        if (!isset($modules[$module]) || !is_array($actions)) {
            continue;
        }
        foreach (array_keys($actions) as $action) {
            if (isset(PERMS[$action])) {
                $ins->execute([$group_id, $module, $action]);
            }
        }
    }
}

// Import the groups of the previous program (CGRUPOS and CPERMXGRUPXMOD) into Sori. A group that already exists is skipped. Returns how many it created.
function group_import(PDO $bd_cliente, int $client_id, array $modules): int
{
    $created = 0;
    $exists = db()->prepare('SELECT id FROM sori_grupos WHERE cliente_id = ? AND nombre = ?');
    $create = db()->prepare('INSERT INTO sori_grupos (cliente_id, nombre) VALUES (?, ?)');
    $permissions = $bd_cliente->prepare('SELECT CodModulo, CodPermiso FROM CPERMXGRUPXMOD WHERE CodGrupo = ?');
    foreach ($bd_cliente->query('SELECT TRIM(Codigo) AS codigo, TRIM(Nombre) AS nombre FROM CGRUPOS')->fetchAll() as $g) {
        $name = text_cut($g['nombre'], 50);
        $exists->execute([$client_id, $name]);
        if ($name === '' || $exists->fetchColumn()) {
            continue;
        }
        $create->execute([$client_id, $name]);
        $group_id = (int) db()->lastInsertId();
        $checked_items = [];
        $permissions->execute([$g['codigo']]);
        foreach ($permissions->fetchAll(PDO::FETCH_NUM) as [$prior_module, $prior_permission]) {
            foreach (LEGACY_MODULES[trim((string) $prior_module)] ?? [] as $module) {
                $action = LEGACY_PERMS[trim((string) $prior_permission)] ?? (in_array($module, ['informes'], true) ? 'imprimir' : null);
                if ($action !== null) {
                    $checked_items[$module][$action] = true;
                }
                if ($module === 'informes') {
                    $checked_items[$module]['consultar'] = true;
                }
            }
        }
        perm_savegroup($group_id, $checked_items, $modules);
        $created++;
    }
    return $created;
}

// Create a client user. Returns an error message or null.
function user_create(int $client_id, string $user, string $name, string $clave, string $role, array $groups): ?string
{
    if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $user)) {
        return 'El usuario lleva de 3 a 30 letras, números, punto, guion o guion bajo.';
    }
    if ($name === '' || text_len($name) > 100) {
        return 'Indique el nombre, de hasta 100 caracteres.';
    }
    if (text_len($clave) < 8 || text_len($clave) > 200) {
        return 'La clave lleva al menos 8 caracteres.';
    }
    if (!in_array($role, ['admin', 'editor', 'user'], true)) {
        return 'Rol no válido.';
    }
    $st = db()->prepare('SELECT 1 FROM sori_usuarios WHERE usuario = ?');
    $st->execute([$user]);
    if ($st->fetchColumn()) {
        return 'Ya existe un usuario con ese nombre.';
    }
    foreach ($groups as $group_id) {
        if (!group_valid($client_id, (int) $group_id)) {
            return 'Grupo no válido.';
        }
    }
    db()->beginTransaction();
    try {
        db()->prepare('INSERT INTO sori_usuarios (cliente_id, usuario, nombre, clave_hash, rol) VALUES (?, ?, ?, ?, ?)')
            ->execute([$client_id, $user, $name, password_hash($clave, PASSWORD_ARGON2ID), $role]);
        $id = (int) db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO sori_usuario_grupos (usuario_id, grupo_id) VALUES (?, ?)');
        foreach (array_unique(array_map('intval', $groups)) as $group_id) {
            $ins->execute([$id, $group_id]);
        }
        db()->commit();
    } catch (PDOException $ex) {
        db()->rollBack();
        // Another request created the same user between the check and the insert
        if (($ex->errorInfo[1] ?? 0) === 1062) {
            return 'Ya existe un usuario con ese nombre.';
        }
        throw $ex;
    }
    return null;
}

// Change the role, the status, the password (optional) and the groups of a client user. Returns an error message or null.
function user_update(int $client_id, int $user_id, int $own_id, string $name, string $role, bool $activo, string $clave, array $groups): ?string
{
    $st = db()->prepare('SELECT 1 FROM sori_usuarios WHERE cliente_id = ? AND id = ?');
    $st->execute([$client_id, $user_id]);
    if (!$st->fetchColumn()) {
        return 'Usuario no encontrado.';
    }
    if (!in_array($role, ['admin', 'editor', 'user'], true) || $name === '' || text_len($name) > 100) {
        return 'Nombre o rol no válidos.';
    }
    if ($clave !== '' && (text_len($clave) < 8 || text_len($clave) > 200)) {
        return 'La clave lleva al menos 8 caracteres.';
    }
    if ($user_id === $own_id && (!$activo || $role !== 'admin')) {
        return 'No puede quitarse a sí mismo el acceso ni el rol de administrador.';
    }
    foreach ($groups as $group_id) {
        if (!group_valid($client_id, (int) $group_id)) {
            return 'Grupo no válido.';
        }
    }
    db()->beginTransaction();
    db()->prepare('UPDATE sori_usuarios SET nombre = ?, rol = ?, activo = ? WHERE cliente_id = ? AND id = ?')->execute([$name, $role, $activo ? 1 : 0, $client_id, $user_id]);
    if ($clave !== '') {
        $pass_hash = password_hash($clave, PASSWORD_ARGON2ID);
        db()->prepare('UPDATE sori_usuarios SET clave_hash = ? WHERE cliente_id = ? AND id = ?')->execute([$pass_hash, $client_id, $user_id]);
        // Whoever changes their own password stays signed in
        if ($user_id === $own_id) {
            $_SESSION['usuario']['marca'] = password_mark($pass_hash);
        }
    }
    db()->prepare('DELETE FROM sori_usuario_grupos WHERE usuario_id = ?')->execute([$user_id]);
    $ins = db()->prepare('INSERT INTO sori_usuario_grupos (usuario_id, grupo_id) VALUES (?, ?)');
    foreach (array_unique(array_map('intval', $groups)) as $group_id) {
        $ins->execute([$user_id, $group_id]);
    }
    db()->commit();
    return null;
}
