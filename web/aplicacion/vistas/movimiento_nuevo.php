<?php
// Formulario de entrada, salida o traslado de inventario. El navegador solo ayuda a llenarlo: el servidor verifica y calcula todo de nuevo.
// FILE: aplicacion/vistas/movimiento_nuevo.php
$o = $anterior ?? [];
$titulos = ['entrada' => 'Nueva entrada de inventario', 'salida' => 'Nueva salida de inventario', 'traslado' => 'Nuevo traslado entre bodegas'];
$tipos = $clase === 'entrada' ? $opciones['tipos_entrada'] : $opciones['tipos_salida'];
$con_bodega = $clase !== 'traslado';
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e($titulos[$clase]) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= e($ruta) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="cuadricula-formulario">
            <?php if ($clase !== 'traslado'): ?>
            <label><?= e('Tipo de documento') ?>
                <select name="tipo" required>
                    <?php foreach ($tipos as $t): ?>
                        <option value="<?= e($t['codigo']) ?>"<?= $t['codigo'] === (string) ($o['tipo'] ?? '') ? ' selected' : '' ?>><?= e($t['codigo'] . ' ' . trim($t['nombre'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php else: ?>
            <label><?= e('Bodega de origen') ?>
                <select name="origen" required>
                    <?php foreach ($opciones['bodegas'] as $b): ?>
                        <option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === (string) ($o['origen'] ?? '') ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Bodega de destino') ?>
                <select name="destino" required>
                    <?php foreach ($opciones['bodegas'] as $b): ?>
                        <option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === (string) ($o['destino'] ?? '') ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label><?= e('Fecha') ?>
                <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" required>
            </label>
            <label><?= e('Tercero (documento)') ?>
                <input type="text" name="tercero" value="<?= e((string) ($o['tercero'] ?? '')) ?>" maxlength="20" autocomplete="off" required>
            </label>
            <label class="ancho"><?= e('Concepto') ?>
                <input type="text" name="concepto" value="<?= e((string) ($o['concepto'] ?? '')) ?>" maxlength="255">
            </label>
        </div>
        <h3><?= e('Ítems') ?></h3>
        <div class="envoltura-tabla">
        <table class="tabla-contenido articulos">
            <thead>
                <tr><th><?= e('Código') ?></th><th><?= e('Cantidad') ?></th><?php if ($clase === 'entrada'): ?><th><?= e('Costo unitario (sin IVA)') ?></th><?php endif; ?><?php if ($con_bodega): ?><th><?= e('Bodega') ?></th><?php endif; ?></tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < min(200, max(8, count($o['articulo'] ?? []))); $i++): ?>
                <tr>
                    <td><input type="text" name="articulo[]" value="<?= e((string) ($o['articulo'][$i] ?? '')) ?>" maxlength="20" autocomplete="off"></td>
                    <td><input type="number" name="cantidad[]" value="<?= e((string) ($o['cantidad'][$i] ?? '')) ?>" min="0" step="any"></td>
                    <?php if ($clase === 'entrada'): ?><td><input type="number" name="valor[]" value="<?= e((string) ($o['valor'][$i] ?? '')) ?>" min="0" step="any"></td><?php endif; ?>
                    <?php if ($con_bodega): ?>
                    <td><select name="bodega[]"><?php foreach ($opciones['bodegas'] as $b): ?><option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === (string) ($o['bodega'][$i] ?? '00') ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option><?php endforeach; ?></select></td>
                    <?php endif; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>
        </div>
        <p class="atenuado"><?= e($clase === 'entrada' ? 'La entrada suma las existencias de la bodega y actualiza el costo promedio.' : ($clase === 'salida' ? 'La salida resta las existencias de la bodega y usa el costo promedio del artículo.' : 'El traslado crea la salida y la entrada con el mismo número, al costo promedio del artículo.')) ?></p>
        <button type="submit" class="btn-principal"><?= e('Guardar') ?></button>
    </form>
</div>
