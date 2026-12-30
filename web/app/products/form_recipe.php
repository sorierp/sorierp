<?php
// Recipe of a product: its input lines, a form to add one and a button to remove one.
// FILE: app/products/form_recipe.php
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/productos/ver?<?= e(http_build_query($keys)) ?>"><?= e('← Volver al producto') ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Receta de ' . $code . ' · ' . $name) ?></h2>
    <p class="notice"><?= e('La receta dice de qué productos se compone este producto y en qué cantidad. Solo se guarda: no mueve el inventario.') ?></p>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <?php if (!$lines): ?>
        <p class="notice"><?= e('Este producto aún no tiene receta. Agregue su primer insumo abajo.') ?></p>
    <?php else: ?>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Insumo') ?></th><th><?= e('Producto') ?></th><th><?= e('Cantidad') ?></th><th><?= e('Observación') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($lines as $l): ?>
            <tr>
                <td><?= e($l['insumo']) ?></td><td><?= e((string) $l['nombre']) ?></td><td><?= e(trim($l['cantidad'])) ?></td><td><?= e(trim($l['observacion'])) ?></td>
                <td><form method="post" action="/modulo/productos/receta?k1=<?= e(rawurlencode($code)) ?>">
                    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                    <input type="hidden" name="quitar" value="<?= e($l['insumo']) ?>">
                    <button type="submit" class="btn-small"><?= e('Quitar') ?></button></form></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>

    <h3><?= e('Agregar un insumo') ?></h3>
    <form method="post" action="/modulo/productos/receta?k1=<?= e(rawurlencode($code)) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <label><?= e('Código del insumo') ?><input type="text" name="insumo" maxlength="20" value="<?= e((string) ($_POST['insumo'] ?? '')) ?>"></label>
            <label><?= e('Cantidad') ?><input type="number" name="cantidad" min="0" step="0.01" value="<?= e((string) ($_POST['cantidad'] ?? '')) ?>"></label>
            <label class="wide"><?= e('Observación') ?><input type="text" name="observacion" maxlength="255" value="<?= e((string) ($_POST['observacion'] ?? '')) ?>"></label>
        </div>
        <button type="submit" class="btn-principal"><?= e('Agregar') ?></button>
    </form>
</div>
