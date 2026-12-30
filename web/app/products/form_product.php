<?php
// Product form, for a new one and for editing. The browser only helps fill it: the server checks everything again.
// $editar is true when the record exists: its code and type do not change.
// FILE: app/products/form_product.php
$o = $prior ?? [];
$v = static fn(string $k, string $def = ''): string => (string) ($o[$k] ?? $def);
$checked = static fn(string $k, bool $def): bool => isset($o[$k]) ? $o[$k] === 'S' : $def;
$route = $edit ? '/modulo/productos/editar' : '/modulo/productos/nuevo';
$prices = (array) ($o['precio'] ?? []);
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($edit ? 'Editar producto' : 'Nuevo producto') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form method="post" action="<?= e($route) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <label><?= e('Código') ?>
                <?php if ($edit): ?>
                    <input type="hidden" name="codigo" value="<?= e($v('codigo')) ?>">
                    <input type="text" value="<?= e($v('codigo')) ?>" readonly>
                <?php else: ?>
                    <input type="text" name="codigo" value="<?= e($v('codigo')) ?>" maxlength="20">
                <?php endif; ?>
            </label>
            <label><?= e('Tipo') ?>
                <?php if ($edit): ?>
                    <input type="hidden" name="tipo" value="<?= e($v('tipo')) ?>">
                    <input type="text" value="<?= e($v('tipo') === '2' ? 'Servicio' : 'Almacén') ?>" readonly>
                <?php else: ?>
                    <select name="tipo">
                        <?php $type_selected = $v('tipo', '1'); foreach (['1' => 'Almacén', '2' => 'Servicio'] as $k => $n): ?>
                        <option value="<?= e($k) ?>"<?= (string) $k === $type_selected ? ' selected' : '' ?>><?= e($n) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </label>
            <label class="wide"><?= e('Nombre') ?>
                <input type="text" name="nombre" value="<?= e($v('nombre')) ?>" maxlength="255">
            </label>
            <label><?= e('Grupo contable') ?>
                <select name="grupo">
                <?php $group_selected = $v('grupo'); foreach ($options['grupos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $group_selected ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Impuesto') ?>
                <select name="iva_tipo">
                <?php $vat_type_selected = $v('iva_tipo', '0'); foreach ($options['iva_tipos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $vat_type_selected ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('IVA %') ?>
                <input type="number" name="iva_porcentaje" value="<?= e($v('iva_porcentaje', '19')) ?>" min="0" max="100" step="any">
            </label>
        </div>
        <h3><?= e('Precios (IVA incluido)') ?></h3>
        <div class="form-grid">
            <?php foreach (PRICE_LISTS as $price_list): ?>
            <label><?= e('Lista') ?> <?= e($price_list) ?>
                <input type="number" name="precio[<?= e($price_list) ?>]" value="<?= e((string) ($prices[$price_list] ?? '')) ?>" min="0" step="any">
            </label>
            <?php endforeach; ?>
        </div>
        <fieldset>
            <label class="check"><input type="checkbox" name="activo" value="S"<?= $checked('activo', true) ? ' checked' : '' ?>> <?= e('Activo') ?></label>
            <label class="check"><input type="checkbox" name="precio_libre" value="S"<?= $checked('precio_libre', false) ? ' checked' : '' ?>> <?= e('El precio se puede cambiar al facturar') ?></label>
            <label class="check"><input type="checkbox" name="allows_descuento" value="S"<?= $checked('allows_descuento', false) ? ' checked' : '' ?>> <?= e('Permite descuento') ?></label>
        </fieldset>
        <button type="submit" class="btn-principal"><?= e('Guardar producto') ?></button>
    </form>
</div>
