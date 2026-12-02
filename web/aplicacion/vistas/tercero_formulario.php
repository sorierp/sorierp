<?php
// Formulario de tercero, para uno nuevo y para editar. El navegador solo ayuda a llenarlo: el servidor verifica todo de nuevo.
// $editar es verdadero cuando el registro existe: su documento no cambia.
// FILE: aplicacion/vistas/tercero_formulario.php
$o = $anterior ?? [];
$v = static fn(string $k, string $def = ''): string => (string) ($o[$k] ?? $def);
$tipo_persona = $v('tipo_persona', '0');
$departamento_seleccionado = $v('departamento', $opciones['empresa']['departamento']);
$ciudad_seleccionado = $v('ciudad', $opciones['empresa']['ciudad']);
$tipos_seleccionado = (array) ($o['tipos'] ?? []);
$ruta = $editar ? '/modulo/terceros/editar' : '/modulo/terceros/nuevo';
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e($editar ? 'Editar tercero' : 'Nuevo tercero') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form method="post" action="<?= e($ruta) ?>" id="tercero">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="cuadricula-formulario">
            <label><?= e('Tipo de documento') ?>
                <select name="documento_tipo">
                <?php $td = $v('documento_tipo', '13'); foreach ($opciones['documento_tipos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $td ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Documento') ?>
                <?php if ($editar): ?>
                    <input type="hidden" name="nit" value="<?= e($v('nit')) ?>">
                    <input type="text" value="<?= e($v('nit') . ($v('digito_verificacion') !== '' ? '-' . $v('digito_verificacion') : '')) ?>" readonly>
                <?php else: ?>
                    <input type="text" name="nit" value="<?= e($v('nit')) ?>" maxlength="15" inputmode="numeric" placeholder="<?= e('Solo números') ?>">
                <?php endif; ?>
            </label>
            <label><?= e('Tipo de persona') ?>
                <select name="tipo_persona" id="tipo_persona">
                    <option value="0"<?= $tipo_persona === '0' ? ' selected' : '' ?>><?= e('Natural') ?></option>
                    <option value="1"<?= $tipo_persona === '1' ? ' selected' : '' ?>><?= e('Jurídica') ?></option>
                </select>
            </label>
            <label><?= e('Régimen') ?>
                <select name="regimen">
                <?php $rg = $v('regimen', '0'); foreach (['0' => 'Sin definir', '1' => 'Común', '2' => 'Simplificado', '3' => 'Gran contribuyente'] as $k => $n): ?>
                    <option value="<?= e($k) ?>"<?= $k === $rg ? ' selected' : '' ?>><?= e($n) ?></option>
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
            <label class="juridica ancho"><?= e('Razón social') ?>
                <input type="text" name="empresa_nombre" value="<?= e($v('empresa_nombre')) ?>" maxlength="80">
            </label>
            <label><?= e('Departamento') ?>
                <select name="departamento" id="departamento">
                <?php foreach ($opciones['departamentos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $departamento_seleccionado ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Ciudad') ?>
                <select name="ciudad" id="ciudad">
                <?php foreach ($opciones['ciudades'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>" data-departamento="<?= e($x['departamento']) ?>"<?= $x['codigo'] === $ciudad_seleccionado && $x['departamento'] === $departamento_seleccionado ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label class="ancho"><?= e('Dirección') ?>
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
                    <?php $sexo_seleccionado = $v('sexo'); foreach (['' => '', '1' => 'Masculino', '2' => 'Femenino'] as $k => $n): ?>
                    <option value="<?= e($k) ?>"<?= $k === $sexo_seleccionado ? ' selected' : '' ?>><?= e($n === '' ? '' : $n) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Fecha de nacimiento') ?>
                <input type="text" name="fecha_nacimiento" value="<?= e($v('fecha_nacimiento')) ?>" maxlength="10" placeholder="dd/mm/aaaa">
            </label>
            <label><?= e('Profesión') ?>
                <select name="profesion">
                    <option value=""></option>
                <?php $profesion_seleccionado = $v('profesion'); foreach ($opciones['profesiones'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $profesion_seleccionado ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Calificación') ?>
                <select name="calificacion">
                    <option value=""></option>
                <?php $calificacion_seleccionado = $v('calificacion'); foreach ($opciones['calificaciones'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $calificacion_seleccionado ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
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
                <?php $pago_fila = $v('pago'); foreach ($opciones['pagos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $pago_fila ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Vendedor') ?>
                <select name="vendedor">
                    <option value=""></option>
                <?php $vendedor_seleccionado = $v('vendedor'); foreach ($opciones['vendedores'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $vendedor_seleccionado ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label class="ancho"><?= e('Observación') ?>
                <input type="text" name="observacion" value="<?= e($v('observacion')) ?>" maxlength="255">
            </label>
        </div>
        <fieldset>
            <legend><?= e('Clase de tercero') ?></legend>
            <?php foreach ($opciones['tipos'] as $x): ?>
                <label class="verificar"><input type="checkbox" name="tipos[]" value="<?= e($x['codigo']) ?>"<?= in_array($x['codigo'], $tipos_seleccionado, true) ? ' checked' : '' ?>> <?= e(trim($x['nombre'])) ?></label>
            <?php endforeach; ?>
        </fieldset>
        <button type="submit" class="btn-principal"><?= e('Guardar tercero') ?></button>
    </form>
</div>
<script src="/recursos/tercero.js"></script>
