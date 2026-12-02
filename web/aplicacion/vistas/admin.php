<?php
// Administración de la plataforma: lista de clientes
// FILE: aplicacion/vistas/admin.php
?>
<div class="area-contenido">
    <h2><i class="fas fa-key"></i> <?= e('Clientes') ?></h2>
    <div class="envoltura-tabla">
    <table class="tabla-contenido">
        <thead><tr><th><?= e('Código') ?></th><th><?= e('Cliente') ?></th><th><?= e('Usuarios') ?></th><th><?= e('Estado') ?></th><th><?= e('Creado') ?></th></tr></thead>
        <tbody>
        <?php foreach ($clientes as $c): ?>
            <tr>
                <td><?= e($c['codigo_cliente']) ?></td>
                <td><?= e($c['nombre']) ?></td>
                <td><?= (int) $c['usuarios'] ?></td>
                <td><?= e((int) $c['activo'] ? 'Activo' : 'Inactivo') ?></td>
                <td><?= e($c['creado']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$clientes): ?>
            <tr><td colspan="5"><?= e('No hay clientes. Cree uno con la herramienta de migración.') ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>
