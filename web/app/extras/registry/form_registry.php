<?php
// Form of a single-table module (Tables, Schedules). The keys do not change when editing.
// The date and time of a schedule are set by the server.
// FILE: app/extras/registry/form_registry.php
$def = REGISTRY[$module['id']];
$o = $prior ?? [];
$route = '/modulo/' . $module['id'] . ($edit ? '/editar' : '/nuevo');
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e(($edit ? 'Editar ' : 'Nuevo ') . $def['titulo']) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form method="post" action="<?= e($route) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
        <?php foreach ($def['campos'] as [$col, $label, $length, $kind]): ?>
            <?php if (in_array($kind, ['empresa', 'hoy', 'ahora', 'hora', 'suma'], true) || ($kind === 'consecutivo' && !$edit)) { continue; } ?>
            <?php $value = (string) ($o[$col] ?? ''); ?>
            <label><?= e($label) ?>
            <?php if (is_array($kind)): ?>
                <select name="<?= e($col) ?>">
                <?php foreach ($kind as $option): ?>
                    <option value="<?= e($option) ?>"<?= $option === $value ? ' selected' : '' ?>><?= e($option) ?></option>
                <?php endforeach; ?>
                </select>
            <?php elseif ($edit && in_array($kind, ['clave', 'consecutivo'], true)): ?>
                <input type="hidden" name="<?= e($col) ?>" value="<?= e($value) ?>">
                <input type="text" value="<?= e($value) ?>" readonly>
            <?php elseif ($kind === 'num'): ?>
                <input type="number" name="<?= e($col) ?>" value="<?= e($value) ?>" min="0" step="any">
            <?php elseif ($kind === 'fecha' || $kind === 'fecha_opcional'): ?>
                <input type="text" name="<?= e($col) ?>" value="<?= e($value !== '' ? $value : ($kind === 'fecha' ? date('d/m/Y') : '')) ?>" maxlength="10" placeholder="dd/mm/aaaa">
            <?php else: ?>
                <input type="text" name="<?= e($col) ?>" value="<?= e($value) ?>" maxlength="<?= (int) $length ?>">
            <?php endif; ?>
            </label>
        <?php endforeach; ?>
        </div>
        <button type="submit" class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar') ?></button>
    </form>
</div>
