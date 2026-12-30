<?php
// Physical count of a warehouse: type what was counted; the differences become an adjustment entry and a write-off.
// FILE: app/inventory/form_count.php
$v = static fn(string $k, string $def = ''): string => (string) (($prior ?? [])[$k] ?? $def);
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/inventario"><?= e('← Volver a Inventario') ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Conteo físico') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="get" action="/modulo/inventario/conteo">
        <div class="form-grid">
            <label><?= e('Bodega') ?><select name="bodega"><?php foreach ($warehouses as $w): ?><option value="<?= e(trim($w['codigo'])) ?>"<?= $warehouse === trim($w['codigo']) ? ' selected' : '' ?>><?= e(trim($w['codigo']) . ' ' . trim($w['nombre'])) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Solo códigos que empiezan por (opcional)') ?><input type="text" name="prefijo_codigo" value="<?= e($prefix) ?>" maxlength="20"></label>
        </div>
        <button class="btn-small"><?= e('Ver artículos') ?></button>
    </form>
    <?php if ($items): ?>
    <form method="post" action="/modulo/inventario/conteo"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="bodega" value="<?= e($warehouse) ?>">
        <input type="hidden" name="prefijo_codigo" value="<?= e($prefix) ?>">
        <div class="form-grid">
            <label><?= e('Fecha') ?><input type="text" name="fecha" value="<?= e($v('fecha', date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa"></label>
            <label><?= e('Tercero') ?><input type="text" name="tercero" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e($v('tercero')) ?>" maxlength="20" required><?= contact_hint() ?></label><?= contact_suggest() ?>
        </div>
        <p class="dim"><?= e('Escriba solo lo que contó. Lo que deje vacío no cambia. Se muestran hasta 300 artículos.') ?></p>
        <div class="table-wrap"><table class="content-table"><thead><tr><th><?= e('Código') ?></th><th><?= e('Producto') ?></th><th><?= e('Según el sistema') ?></th><th><?= e('Conteo') ?></th></tr></thead><tbody>
            <?php foreach ($items as $it): ?><tr><td><?= e($it['code']) ?></td><td><?= e((string) $it['name']) ?></td><td class="num"><?= e(num_legacy((float) $it['stock'], 4)) ?></td>
                <td><input type="hidden" name="sistema[<?= e($it['code']) ?>]" value="<?= e(num_legacy((float) $it['stock'], 4)) ?>"><input type="number" name="conteo[<?= e($it['code']) ?>]" value="<?= e(field($prior['conteo'][$it['code']] ?? '')) ?>" min="0" step="0.0001"></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <button class="btn-principal" data-confirmar="<?= e('¿Aplicar el conteo? Las diferencias se guardan como entrada por ajuste y baja.') ?>"><?= e('Aplicar conteo') ?></button>
    </form>
    <?php elseif (isset($_GET['bodega'])): ?>
        <p><?= e('No hay artículos para contar con ese filtro.') ?></p>
    <?php endif; ?>
</div>
