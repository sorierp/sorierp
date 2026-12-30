<?php
// Technicians of the workshop and their usual percentage. The server checks everything again on save.
// FILE: app/extras/service/technicians_page.php
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><?= e('Técnicos') ?></h2>
    <?php if (is_admin()): ?><p><a class="btn-small" href="/modulo/ordenes_trabajo/comisiones"><?= e('Liquidaciones y ajustes') ?></a></p><?php endif; ?>
    <p class="dim"><?= e('El porcentaje se gana sobre los servicios facturados. Cada orden guarda el porcentaje acordado.') ?></p>
    <form method="post" action="/modulo/ordenes_trabajo/tecnicos"><?= $token ?><input type="hidden" name="accion" value="grabar">
        <div class="form-grid">
            <label><?= e('Técnico') ?><input type="text" name="nit" list="lista-tercero" autocomplete="off" maxlength="15" placeholder="<?= e('Documento o nombre') ?>" required><?= contact_hint() ?></label><?= contact_suggest() ?>
            <label><?= e('Porcentaje') ?><input type="text" name="porcentaje" inputmode="decimal" maxlength="6" required></label>
            <label><input type="checkbox" name="descuenta" value="S"> <?= e('El acuerdo descuenta devoluciones') ?></label>
        </div>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar técnico') ?></button>
    </form>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Documento') ?></th><th><?= e('Nombre') ?></th><th><?= e('%') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($technicians as $t): ?>
            <tr><td><?= e($t['nit']) ?></td><td><?= e(trim((string) $t['nombre'])) ?></td><td class="num"><?= e($t['porcentaje']) ?></td>
                <td><form method="post" action="/modulo/ordenes_trabajo/tecnicos"><?= $token ?><input type="hidden" name="accion" value="quitar"><input type="hidden" name="nit" value="<?= e($t['nit']) ?>"><button class="btn-small"><?= e('Quitar') ?></button></form></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (!$technicians): ?><p><?= e('Sin técnicos.') ?></p><?php endif; ?>
</div>
