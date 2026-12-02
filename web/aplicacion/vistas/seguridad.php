<?php
// Seguridad del cliente: usuarios, grupos y permisos por módulo.
// FILE: aplicacion/vistas/seguridad.php

?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/"><?= e('← Volver') ?></a>
    <h2><i class="fas fa-user-shield"></i> <?= e('Seguridad') ?></h2>
    <p class="atenuado"><?= e('Un usuario con grupos puede lo que alguno de sus grupos permite. Un usuario sin grupos conserva su rol: el administrador puede todo, el editor puede todo menos administrar la seguridad y los demás consultan e imprimen.') ?></p>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($aviso_seguridad): ?><p class="aviso"><?= e($aviso_seguridad) ?></p><?php endif; ?>

    <h3><?= e('Usuarios') ?></h3>
    <div class="envoltura-tabla">
    <table class="tabla-contenido">
        <thead><tr><th><?= e('Usuario') ?></th><th><?= e('Nombre') ?></th><th><?= e('Rol') ?></th><th><?= e('Activo') ?></th><th><?= e('Grupos') ?></th><th><?= e('Clave nueva') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($usuarios as $x): $ids_grupos = array_map('trim', explode(', ', (string) $x['grupos'])); ?>
            <tr>
                <td><?= e($x['usuario']) ?></td>
                <td><input form="u<?= (int) $x['id'] ?>" type="text" name="nombre" value="<?= e($x['nombre']) ?>" maxlength="100"></td>
                <td><select form="u<?= (int) $x['id'] ?>" name="rol"><?php foreach (['admin' => 'Administrador', 'editor' => 'Editor', 'user' => 'Consulta'] as $valor => $etiqueta): ?><option value="<?= e($valor) ?>"<?= $x['rol'] === $valor ? ' selected' : '' ?>><?= e($etiqueta) ?></option><?php endforeach; ?></select></td>
                <td><input form="u<?= (int) $x['id'] ?>" type="checkbox" name="activo" value="1"<?= (int) $x['activo'] ? ' checked' : '' ?>></td>
                <td>
                    <?php foreach ($grupos as $g): ?>
                        <label class="campo-chk"><input form="u<?= (int) $x['id'] ?>" type="checkbox" name="grupos[]" value="<?= (int) $g['id'] ?>"<?= in_array($g['nombre'], $ids_grupos, true) ? ' checked' : '' ?>> <?= e($g['nombre']) ?></label>
                    <?php endforeach; ?>
                </td>
                <td><input form="u<?= (int) $x['id'] ?>" type="password" name="clave" maxlength="200" autocomplete="new-password"></td>
                <td><button form="u<?= (int) $x['id'] ?>" type="submit" class="btn-pequeno"><?= e('Guardar') ?></button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php foreach ($usuarios as $x): ?>
        <form method="post" action="/seguridad" id="u<?= (int) $x['id'] ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="usuario_actualizar"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
        </form>
    <?php endforeach; ?>

    <h3><?= e('Nuevo usuario') ?></h3>
    <form method="post" action="/seguridad" class="cuadricula-formulario">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="usuario_crear">
        <label><?= e('Usuario') ?> <input type="text" name="usuario" maxlength="30" required></label>
        <label><?= e('Nombre') ?> <input type="text" name="nombre" maxlength="100" required></label>
        <label><?= e('Clave (mínimo 8 caracteres)') ?> <input type="password" name="clave" maxlength="200" required autocomplete="new-password"></label>
        <label><?= e('Rol') ?> <select name="rol"><option value="user"><?= e('Consulta') ?></option><option value="editor"><?= e('Editor') ?></option><option value="admin"><?= e('Administrador') ?></option></select></label>
        <div><?= e('Grupos') ?>: <?php foreach ($grupos as $g): ?><label class="campo-chk"><input type="checkbox" name="grupos[]" value="<?= (int) $g['id'] ?>"> <?= e($g['nombre']) ?></label><?php endforeach; ?></div>
        <button type="submit" class="btn-principal"><?= e('Crear usuario') ?></button>
    </form>

    <h3><?= e('Grupos') ?></h3>
    <ul>
    <?php foreach ($grupos as $g): ?>
        <li><a href="/seguridad?grupo=<?= (int) $g['id'] ?>"><?= e($g['nombre']) ?></a> <span class="atenuado"><?= e($g['usuarios'] . ' usuarios') ?></span>
            <form method="post" action="/seguridad" class="en-linea" data-confirmar="<?= e('¿Eliminar este grupo? Sus usuarios quedan sin él.') ?>">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="grupo_eliminar"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                <button type="submit" class="btn-pequeno"><?= e('Eliminar') ?></button>
            </form>
        </li>
    <?php endforeach; ?>
    </ul>
    <form method="post" action="/seguridad" class="cuadricula-formulario">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="grupo_crear">
        <label><?= e('Nuevo grupo') ?> <input type="text" name="nombre" maxlength="50" required></label>
        <button type="submit" class="btn-pequeno"><?= e('Crear grupo') ?></button>
    </form>
    <form method="post" action="/seguridad" data-confirmar="<?= e('¿Traer los grupos y permisos del programa anterior? Los grupos que ya existen se omiten.') ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="grupos_importar">
        <button type="submit" class="btn-pequeno"><?= e('Traer grupos del programa anterior') ?></button>
    </form>

    <?php if ($grupo_editar): ?>
        <h3><?= e('Permisos del grupo') ?></h3>
        <form method="post" action="/seguridad?grupo=<?= (int) $grupo_editar ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="grupo_permisos"><input type="hidden" name="id" value="<?= (int) $grupo_editar ?>">
            <div class="envoltura-tabla">
            <table class="tabla-contenido">
                <thead><tr><th><?= e('Módulo') ?></th><?php foreach (PERMISOS as $etiqueta): ?><th><?= e($etiqueta) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($modulos_permiso as $id => $nombre): ?>
                    <tr><td><?= e($nombre) ?></td>
                    <?php foreach (PERMISOS as $codigo => $_): ?>
                        <td><input type="checkbox" name="p[<?= e($id) ?>][<?= e($codigo) ?>]" value="1"<?= !empty($permisos_editar[$id][$codigo]) ? ' checked' : '' ?>></td>
                    <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <p class="atenuado"><?= e('Grabar, borrar y los demás permisos exigen también consultar.') ?></p>
            <button type="submit" class="btn-principal"><?= e('Guardar permisos') ?></button>
        </form>
    <?php endif; ?>
</div>
