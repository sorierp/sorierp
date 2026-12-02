<?php
// Formulario de producto, para uno nuevo y para editar. El navegador solo ayuda a llenarlo: el servidor verifica todo de nuevo.
// $editar es verdadero cuando el registro existe: su código y tipo no cambian.
// FILE: aplicacion/vistas/producto_formulario.php
$o = $anterior ?? [];
$v = static fn(string $k, string $def = ''): string => (string) ($o[$k] ?? $def);
$checked = static fn(string $k, bool $def): bool => isset($o[$k]) ? $o[$k] === 'S' : $def;
$ruta = $editar ? '/modulo/productos/editar' : '/modulo/productos/nuevo';
$precios = (array) ($o['precio'] ?? []);
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e($editar ? 'Editar producto' : 'Nuevo producto') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form method="post" action="<?= e($ruta) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="cuadricula-formulario">
            <label><?= e('Código') ?>
                <?php if ($editar): ?>
                    <input type="hidden" name="codigo" value="<?= e($v('codigo')) ?>">
                    <input type="text" value="<?= e($v('codigo')) ?>" readonly>
                <?php else: ?>
                    <input type="text" name="codigo" value="<?= e($v('codigo')) ?>" maxlength="20">
                <?php endif; ?>
            </label>
            <label><?= e('Tipo') ?>
                <?php if ($editar): ?>
                    <input type="hidden" name="tipo" value="<?= e($v('tipo')) ?>">
                    <input type="text" value="<?= e($v('tipo') === '2' ? 'Servicio' : 'Almacén') ?>" readonly>
                <?php else: ?>
                    <select name="tipo">
                        <?php $tipo_seleccionado = $v('tipo', '1'); foreach (['1' => 'Almacén', '2' => 'Servicio'] as $k => $n): ?>
                        <option value="<?= e($k) ?>"<?= $k === $tipo_seleccionado ? ' selected' : '' ?>><?= e($n) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </label>
            <label class="ancho"><?= e('Nombre') ?>
                <input type="text" name="nombre" value="<?= e($v('nombre')) ?>" maxlength="255">
            </label>
            <label><?= e('Grupo contable') ?>
                <select name="grupo">
                <?php $grupo_seleccionado = $v('grupo'); foreach ($opciones['grupos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $grupo_seleccionado ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Impuesto') ?>
                <select name="iva_tipo">
                <?php $iva_tipo_seleccionado = $v('iva_tipo', '0'); foreach ($opciones['iva_tipos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $iva_tipo_seleccionado ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('IVA %') ?>
                <input type="number" name="iva_porcentaje" value="<?= e($v('iva_porcentaje', '19')) ?>" min="0" max="100" step="any">
            </label>
        </div>
        <h3><?= e('Precios (IVA incluido)') ?></h3>
        <div class="cuadricula-formulario">
            <?php foreach (LISTAS_PRECIOS as $lista_precios): ?>
            <label><?= e('Lista') ?> <?= e($lista_precios) ?>
                <input type="number" name="precio[<?= e($lista_precios) ?>]" value="<?= e((string) ($precios[$lista_precios] ?? '')) ?>" min="0" step="any">
            </label>
            <?php endforeach; ?>
        </div>
        <fieldset>
            <label class="verificar"><input type="checkbox" name="activo" value="S"<?= $checked('activo', true) ? ' checked' : '' ?>> <?= e('Activo') ?></label>
            <label class="verificar"><input type="checkbox" name="precio_libre" value="S"<?= $checked('precio_libre', false) ? ' checked' : '' ?>> <?= e('El precio se puede cambiar al facturar') ?></label>
            <label class="verificar"><input type="checkbox" name="allows_descuento" value="S"<?= $checked('allows_descuento', false) ? ' checked' : '' ?>> <?= e('Permite descuento') ?></label>
        </fieldset>
        <button type="submit" class="btn-principal"><?= e('Guardar producto') ?></button>
    </form>
</div>
