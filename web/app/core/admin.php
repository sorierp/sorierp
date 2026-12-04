<?php
// Platform administration: list of clients
// FILE: app/core/admin.php
?>
<div class="area-content">
    <h2><i class="fas fa-key"></i> <?= e('Clientes') ?></h2>
    <div class="table-wrap">
    <table class="content-table">
        <thead><tr><th><?= e('Código') ?></th><th><?= e('Cliente') ?></th><th><?= e('Usuarios') ?></th><th><?= e('Estado') ?></th><th><?= e('Creado') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($clients as $c): ?>
            <tr>
                <td><?= e($c['codigo_cliente']) ?></td>
                <td><?= e($c['nombre']) ?></td>
                <td><?= (int) $c['usuarios'] ?></td>
                <td><?= e((int) $c['activo'] ? 'Activo' : 'Inactivo') ?></td>
                <td><?= e($c['creado']) ?></td>
                <td><?php if ((int) $c['activo']): ?><form method="post" action="/admin/cliente"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="cliente" value="<?= e($c['codigo_cliente']) ?>"><button type="submit" class="btn-small"><?= e('Abrir') ?></button></form><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$clients): ?>
            <tr><td colspan="6"><?= e('No hay clientes. Cree uno con la herramienta de migración.') ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>
