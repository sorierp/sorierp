<?php
// Company data form: name, tax id, contact and invoice texts.
// FILE: app/company/form_company.php
$o = $prior ?? [];
$labels = ['T10Nombre' => 'Nombre', 'T10Nit' => 'NIT', 'T10Direccion' => 'Dirección', 'T10Telefono' => 'Teléfono', 'T10EMail' => 'Correo',
    'T10WebSite' => 'Sitio web', 'T10Resolucion' => 'Resolución impresa', 'T10ObservacionFact1' => 'Pie de factura 1', 'T10ObservacionFact2' => 'Pie de factura 2'];
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Editar datos de la empresa') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/modulo/empresa/editar">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <?php foreach ($labels as $column => $label): ?>
            <label><?= e($label) ?>
                <input type="text" name="<?= e($column) ?>" maxlength="<?= (int) COMPANY_FIELDS[$column] ?>" value="<?= e(trim((string) ($o[$column] ?? ''))) ?>"<?= in_array($column, ['T10Nombre', 'T10Nit'], true) ? ' required' : '' ?>>
            </label>
            <?php endforeach; ?>
        </div>
        <button type="submit"><?= e('Guardar') ?></button>
    </form>
</div>
