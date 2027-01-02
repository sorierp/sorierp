<?php
// Third party form, for a new one and for editing. The browser only helps fill it: the server checks everything again.
// $editar is true when the record exists: its document does not change.
// FILE: app/contacts/form_contact.php
$o = $prior ?? [];
$v = static fn(string $k, string $def = ''): string => (string) ($o[$k] ?? $def);
$person_type = $v('tipo_persona', '0');
$department_selected = $v('departamento', $options['empresa']['departamento']);
$city_selected = $v('ciudad', $options['empresa']['ciudad']);
$types_selected = (array) ($o['tipos'] ?? []);
// A third party without a listed city keeps what it has until another one is chosen
if ($edit && !array_filter($options['ciudades'], static fn(array $x): bool => $x['codigo'] === $city_selected && $x['departamento'] === $department_selected)) {
    $options['ciudades'][] = ['codigo' => $city_selected, 'departamento' => $department_selected, 'nombre' => 'Sin ciudad'];
    if (!in_array($department_selected, array_column($options['departamentos'], 'codigo'), true)) {
        $options['departamentos'][] = ['codigo' => $department_selected, 'nombre' => 'Sin departamento'];
    }
}
$route = $edit ? '/modulo/terceros/editar' : '/modulo/terceros/nuevo';
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($edit ? 'Editar tercero' : 'Nuevo tercero') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form method="post" action="<?= e($route) ?>" id="tercero">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <label><?= e('Tipo de documento') ?>
                <select name="documento_tipo">
                <?php $td = $v('documento_tipo', '13'); foreach ($options['documento_tipos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $td ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Documento') ?>
                <?php if ($edit): ?>
                    <input type="hidden" name="nit" value="<?= e($v('nit')) ?>">
                    <input type="text" value="<?= e($v('nit') . ($v('digito_verificacion') !== '' ? '-' . $v('digito_verificacion') : '')) ?>" readonly>
                <?php else: ?>
                    <input type="text" name="nit" value="<?= e($v('nit')) ?>" maxlength="15" inputmode="numeric" placeholder="<?= e('Solo números') ?>">
                <?php endif; ?>
            </label>
            <label><?= e('Tipo de persona') ?>
                <select name="tipo_persona" id="tipo_persona">
                    <option value="0"<?= $person_type === '0' ? ' selected' : '' ?>><?= e('Natural') ?></option>
                    <option value="1"<?= $person_type === '1' ? ' selected' : '' ?>><?= e('Jurídica') ?></option>
                </select>
            </label>
            <label><?= e('Régimen') ?>
                <select name="regimen">
                <?php $rg = $v('regimen', '0'); $regimes = ['0' => 'Sin definir', '1' => 'Común', '2' => 'Simplificado', '3' => 'Gran contribuyente'];
                // A code from older data is offered as it is, so saving does not replace it
                $regimes += [$rg => 'Otro (' . $rg . ')'];
                foreach ($regimes as $k => $n): ?>
                    <option value="<?= e((string) $k) ?>"<?= (string) $k === $rg ? ' selected' : '' ?>><?= e($n) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label class="natural"><?= e('Primer nombre') ?>
                <input type="text" name="nombre" value="<?= e($v('nombre')) ?>" maxlength="50">
            </label>
            <label class="natural"><?= e('Segundo nombre') ?>
                <input type="text" name="segundo_nombre" value="<?= e($v('segundo_nombre')) ?>" maxlength="20">
            </label>
            <label class="natural"><?= e('Primer apellido') ?>
                <input type="text" name="apellido" value="<?= e($v('apellido')) ?>" maxlength="50">
            </label>
            <label class="natural"><?= e('Segundo apellido') ?>
                <input type="text" name="segundo_apellido" value="<?= e($v('segundo_apellido')) ?>" maxlength="20">
            </label>
            <label class="legal wide"><?= e('Razón social') ?>
                <input type="text" name="empresa_nombre" value="<?= e($v('empresa_nombre')) ?>" maxlength="80">
            </label>
            <label><?= e('Departamento') ?>
                <select name="departamento" id="departamento">
                <?php foreach ($options['departamentos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $department_selected ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Ciudad') ?>
                <select name="ciudad" id="ciudad">
                <?php foreach ($options['ciudades'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>" data-departamento="<?= e($x['departamento']) ?>"<?= $x['codigo'] === $city_selected && $x['departamento'] === $department_selected ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label class="wide"><?= e('Dirección') ?>
                <input type="text" name="direccion" value="<?= e($v('direccion')) ?>" maxlength="100" placeholder="<?= e('Si queda vacía se usa el nombre de la ciudad') ?>">
            </label>
            <label><?= e('Teléfono') ?>
                <input type="text" name="telefono" value="<?= e($v('telefono')) ?>" maxlength="30">
            </label>
            <label><?= e('Celular') ?>
                <input type="text" name="celular" value="<?= e($v('celular')) ?>" maxlength="30">
            </label>
            <label><?= e('Correo') ?>
                <input type="text" name="correo" value="<?= e($v('correo')) ?>" maxlength="50">
            </label>
            <label><?= e('País') ?>
                <input type="text" name="pais" value="<?= e($v('pais', 'CO')) ?>" maxlength="2">
            </label>
            <label><?= e('Sexo') ?>
                <select name="sexo">
                    <?php $sex_selected = $v('sexo'); foreach (['' => '', '1' => 'Masculino', '2' => 'Femenino'] as $k => $n): ?>
                    <option value="<?= e($k) ?>"<?= (string) $k === $sex_selected ? ' selected' : '' ?>><?= e($n === '' ? '' : $n) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Fecha de nacimiento') ?>
                <input type="text" name="fecha_nacimiento" value="<?= e($v('fecha_nacimiento')) ?>" maxlength="10" placeholder="dd/mm/aaaa">
            </label>
            <label><?= e('Profesión') ?>
                <select name="profesion">
                    <option value=""></option>
                <?php $profession_selected = $v('profesion'); foreach ($options['profesiones'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $profession_selected ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Calificación') ?>
                <select name="calificacion">
                    <option value=""></option>
                <?php $rating_selected = $v('calificacion'); foreach ($options['calificaciones'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $rating_selected ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Cupo de crédito') ?>
                <input type="number" name="credito_limite" value="<?= e($v('credito_limite', '0')) ?>" min="0" step="any">
            </label>
            <label><?= e('Cupo de facturas') ?>
                <input type="number" name="factura_limite" value="<?= e($v('factura_limite', '0')) ?>" min="0" max="999" step="1">
            </label>
            <label><?= e('Forma de pago habitual') ?>
                <select name="pago">
                    <option value=""></option>
                <?php $payment_row = $v('pago'); foreach ($options['pagos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $payment_row ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Vendedor') ?>
                <select name="vendedor">
                    <option value=""></option>
                <?php $seller_selected = $v('vendedor'); foreach ($options['vendedores'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $seller_selected ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label class="wide"><?= e('Observación') ?>
                <input type="text" name="observacion" value="<?= e($v('observacion')) ?>" maxlength="255">
            </label>
        </div>
        <fieldset>
            <legend><?= e('Clase de tercero') ?></legend>
            <?php foreach ($options['tipos'] as $x): ?>
                <label class="check"><input type="checkbox" name="tipos[]" value="<?= e($x['codigo']) ?>"<?= in_array($x['codigo'], $types_selected, true) ? ' checked' : '' ?>> <?= e(trim($x['nombre'])) ?></label>
            <?php endforeach; ?>
        </fieldset>
        <button type="submit" class="btn-principal"><?= e('Guardar tercero') ?></button>
    </form>
</div>
<script src="/resources/contact.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/contact.js') ?>"></script>
