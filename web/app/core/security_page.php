<?php
// Client security: users, groups and permissions per module.
// FILE: app/core/security_page.php

?>
<div class="area-content">
    <a class="btn-small" href="/"><?= e('← Volver') ?></a>
    <h2><i class="fas fa-user-shield"></i> <?= e('Seguridad') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($security_notice): ?><p class="notice"><?= e($security_notice) ?></p><?php endif; ?>

    <h3><?= e('Usuarios') ?></h3>
    <div class="table-wrap">
    <table class="content-table">
        <thead><tr><th><?= e('Usuario') ?></th><th><?= e('Nombre') ?></th><th><?= e('Rol') ?></th><th><?= e('Activo') ?></th><th><?= e('Grupos') ?></th><th><?= e('Clave nueva') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($users as $x): $group_ids = array_map('intval', explode(',', (string) $x['grupos'])); ?>
            <tr>
                <td><?= e($x['usuario']) ?></td>
                <td><input form="u<?= (int) $x['id'] ?>" type="text" name="nombre" value="<?= e($x['nombre']) ?>" maxlength="100"></td>
                <td><select form="u<?= (int) $x['id'] ?>" name="rol"><?php foreach (['admin' => 'Administrador', 'editor' => 'Editor', 'user' => 'Consulta'] as $value => $label): ?><option value="<?= e($value) ?>"<?= $x['rol'] === $value ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
                <td><input form="u<?= (int) $x['id'] ?>" type="checkbox" name="activo" value="1"<?= (int) $x['activo'] ? ' checked' : '' ?>></td>
                <td>
                    <?php foreach ($groups as $g): ?>
                        <label class="chk-field"><input form="u<?= (int) $x['id'] ?>" type="checkbox" name="grupos[]" value="<?= (int) $g['id'] ?>"<?= in_array((int) $g['id'], $group_ids, true) ? ' checked' : '' ?>> <?= e($g['nombre']) ?></label>
                    <?php endforeach; ?>
                </td>
                <td><input form="u<?= (int) $x['id'] ?>" type="password" name="clave" maxlength="200" autocomplete="new-password"></td>
                <td><button form="u<?= (int) $x['id'] ?>" type="submit" class="btn-small"><?= e('Guardar') ?></button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php foreach ($users as $x): ?>
        <form method="post" action="/seguridad" id="u<?= (int) $x['id'] ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="usuario_actualizar"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
        </form>
    <?php endforeach; ?>

    <h3><?= e('Nuevo usuario') ?></h3>
    <form method="post" action="/seguridad" class="form-grid">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="usuario_crear">
        <label><?= e('Usuario') ?> <input type="text" name="usuario" maxlength="30" required></label>
        <label><?= e('Nombre') ?> <input type="text" name="nombre" maxlength="100" required></label>
        <label><?= e('Clave (mínimo 8 caracteres)') ?> <input type="password" name="clave" maxlength="200" required autocomplete="new-password"></label>
        <label><?= e('Rol') ?> <select name="rol"><option value="user"><?= e('Consulta') ?></option><option value="editor"><?= e('Editor') ?></option><option value="admin"><?= e('Administrador') ?></option></select></label>
        <div><?= e('Grupos') ?>: <?php foreach ($groups as $g): ?><label class="chk-field"><input type="checkbox" name="grupos[]" value="<?= (int) $g['id'] ?>"> <?= e($g['nombre']) ?></label><?php endforeach; ?></div>
        <button type="submit" class="btn-principal"><?= e('Crear usuario') ?></button>
    </form>

    <h3><?= e('Grupos') ?></h3>
    <ul>
    <?php foreach ($groups as $g): ?>
        <li><a href="/seguridad?grupo=<?= (int) $g['id'] ?>"><?= e($g['nombre']) ?></a> <span class="dim"><?= e($g['usuarios'] . ' usuarios') ?></span>
            <form method="post" action="/seguridad" class="online" data-confirmar="<?= e('¿Eliminar este grupo? Un usuario que no tenga otro grupo queda con todos los permisos de su rol.') ?>">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="grupo_eliminar"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                <button type="submit" class="btn-small"><?= e('Eliminar') ?></button>
            </form>
        </li>
    <?php endforeach; ?>
    </ul>
    <form method="post" action="/seguridad" class="form-grid">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="grupo_crear">
        <label><?= e('Nuevo grupo') ?> <input type="text" name="nombre" maxlength="50" required></label>
        <button type="submit" class="btn-small"><?= e('Crear grupo') ?></button>
    </form>
    <form method="post" action="/seguridad" data-confirmar="<?= e('¿Traer los grupos y permisos del programa anterior? Los grupos que ya existen se omiten.') ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="grupos_importar">
        <button type="submit" class="btn-small"><?= e('Traer grupos del programa anterior') ?></button>
    </form>

    <?php if ($group_edit): ?>
        <h3><?= e('Permisos del grupo') ?></h3>
        <?php $shown = array_filter(PERMS, static fn($code) => !isset(PERMS_ONLY[$code]) || isset($perm_modules[PERMS_ONLY[$code]]), ARRAY_FILTER_USE_KEY); ?>
        <form method="post" action="/seguridad?grupo=<?= (int) $group_edit ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="grupo_permisos"><input type="hidden" name="id" value="<?= (int) $group_edit ?>">
            <div class="table-wrap">
            <table class="content-table">
                <thead><tr><th><?= e('Módulo') ?></th><?php foreach ($shown as $label): ?><th><?= e($label) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($perm_modules as $id => $name): ?>
                    <tr><td><?= e($name) ?></td>
                    <?php foreach ($shown as $code => $_): ?>
                        <td><?php if ((PERMS_ONLY[$code] ?? $id) === $id): ?><input type="checkbox" name="p[<?= e($id) ?>][<?= e($code) ?>]" value="1"<?= !empty($permissions_edit[$id][$code]) ? ' checked' : '' ?>><?php endif; ?></td>
                    <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <p class="dim"><?= e('Grabar, borrar y los demás permisos exigen también consultar.') ?></p>
            <button type="submit" class="btn-principal"><?= e('Guardar permisos') ?></button>
        </form>
    <?php endif; ?>
</div>
