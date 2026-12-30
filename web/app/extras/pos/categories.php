<?php
// POS categories: create them, put products in them one by one or in bulk by name, and empty or delete them.
// FILE: app/extras/pos/categories.php
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
?>
<div class="area-content">
    <p><a class="btn-small" href="/modulo/pos"><?= e('← Volver al Punto de Venta') ?></a></p>
    <h2><i class="fas fa-tags"></i> <?= e('Categorías del Punto de Venta') ?></h2>
    <p class="dim"><?= e('Un producto tiene una sola categoría. Los productos sin categoría solo se ven en «Todas».') ?></p>
    <?php if ($writes): ?>
    <form method="post" action="/pos/categorias" class="form-grid"><?= $token ?>
        <input type="hidden" name="accion" value="crear">
        <label><?= e('Nueva categoría') ?><input type="text" name="nombre" maxlength="40" required></label>
        <button type="submit" class="btn-principal"><?= e('Crear') ?></button>
    </form>
    <?php endif; ?>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Categoría') ?></th><th class="num"><?= e('Productos') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($categories as $c): ?>
            <tr>
                <td><?= e($c['Nombre']) ?></td><td class="num"><?= e((string) $c['productos']) ?></td>
                <td><?php if ($writes && perm('pos', 'borrar')): ?>
                    <form method="post" action="/pos/categorias"><?= $token ?><input type="hidden" name="categoria" value="<?= e($c['Codigo']) ?>">
                        <button type="submit" name="accion" value="vaciar" class="btn-small" data-confirmar="<?= e('¿Quitar todos los productos de esta categoría?') ?>"><?= e('Vaciar') ?></button>
                        <button type="submit" name="accion" value="borrar" class="btn-small" data-confirmar="<?= e('¿Borrar la categoría y quitar sus productos?') ?>"><?= e('Borrar') ?></button>
                    </form>
                <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if ($writes && $categories): ?>
    <h3><?= e('Agregar un producto') ?></h3>
    <form method="post" action="/pos/categorias" class="form-grid"><?= $token ?>
        <input type="hidden" name="accion" value="asignar">
        <label><?= e('Categoría') ?><select name="categoria"><?php foreach ($categories as $c): ?><option value="<?= e($c['Codigo']) ?>"><?= e($c['Nombre']) ?></option><?php endforeach; ?></select></label>
        <label><?= e('Código del producto') ?><input type="text" name="producto" maxlength="20" required></label>
        <button type="submit" class="btn-principal"><?= e('Asignar') ?></button>
    </form>
    <h3><?= e('Asignar en bloque por nombre') ?></h3>
    <form method="get" action="/pos/categorias" class="form-grid">
        <label><?= e('Categoría') ?><select name="cat"><?php foreach ($categories as $c): ?><option value="<?= e($c['Codigo']) ?>"<?= $c['Codigo'] === $bulk_category ? ' selected' : '' ?>><?= e($c['Nombre']) ?></option><?php endforeach; ?></select></label>
        <label><?= e('El nombre contiene') ?><input type="text" name="texto" maxlength="40" value="<?= e($bulk_text) ?>" required></label>
        <button type="submit" class="btn-small"><?= e('Ver cuántos son') ?></button>
    </form>
    <?php if ($preview !== null): ?>
        <?php if (isset($preview['error'])): ?><p class="error"><?= e($preview['error']) ?></p>
        <?php else: ?>
        <p><?= e($preview['total'] . ' producto(s) contienen «' . $preview['texto'] . '».') ?>
            <?= $preview['otra_categoria'] > 0 ? e($preview['otra_categoria'] . ' ya están en otra categoría y pasarían a esta.') : '' ?></p>
        <?php if ($preview['total'] > 0): ?>
        <form method="post" action="/pos/categorias"><?= $token ?>
            <input type="hidden" name="accion" value="masiva"><input type="hidden" name="categoria" value="<?= e($bulk_category) ?>"><input type="hidden" name="texto" value="<?= e($preview['texto']) ?>">
            <button type="submit" class="btn-principal"><?= e('Confirmar y asignar') ?></button>
        </form>
        <?php endif; endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</div>
