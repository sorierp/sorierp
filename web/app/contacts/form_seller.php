<?php
// Seller form: code, name, document and whether it can be chosen in new documents.
// FILE: app/contacts/form_seller.php
$o = $prior ?? ['activo' => 'S'];
$code = (string) ($o['codigo'] ?? '');
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($edit ? 'Editar vendedor' : 'Nuevo vendedor') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= e($edit ? '/modulo/vendedores/editar?k0=' . rawurlencode($code) : '/modulo/vendedores/nuevo') ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <label><?= e('Código') ?><input type="text" name="codigo" maxlength="5" value="<?= e($code) ?>"<?= $edit ? ' readonly' : ' required' ?>></label>
            <label><?= e('Nombre') ?><input type="text" name="nombre" maxlength="30" value="<?= e((string) ($o['nombre'] ?? '')) ?>" required></label>
            <label><?= e('Documento') ?><input type="text" name="documento" maxlength="20" value="<?= e((string) ($o['documento'] ?? '')) ?>"></label>
            <label><input type="checkbox" name="activo" value="S"<?= ($o['activo'] ?? '') === 'S' ? ' checked' : '' ?>> <?= e('Activo') ?></label>
        </div>
        <button type="submit"><?= e('Guardar') ?></button>
    </form>
</div>
