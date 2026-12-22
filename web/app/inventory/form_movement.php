<?php
// Form for inventory entry, exit or transfer. The browser only helps fill it: the server checks and computes everything again.
// FILE: app/inventory/form_movement.php
$o = $prior ?? [];
$titles = ['entrada' => 'Nueva entrada de inventario', 'salida' => 'Nueva salida de inventario', 'traslado' => 'Nuevo traslado entre bodegas'];
$types = $kind === 'entrada' ? $options['tipos_entrada'] : $options['tipos_salida'];
$with_warehouse = $kind !== 'traslado';
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($titles[$kind]) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="<?= e($route) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <?php if ($kind !== 'traslado'): ?>
            <label><?= e('Tipo de movimiento') ?>
                <select name="tipo" required>
                    <?php foreach ($types as $t): ?>
                        <option value="<?= e($t['codigo']) ?>"<?= $t['codigo'] === (string) ($o['tipo'] ?? '') ? ' selected' : '' ?>><?= e($t['codigo'] . ' ' . trim($t['nombre'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php else: ?>
            <label><?= e('Bodega de origen') ?>
                <select name="origen" required>
                    <?php foreach ($options['bodegas'] as $b): ?>
                        <option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === (string) ($o['origen'] ?? '') ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Bodega de destino') ?>
                <select name="destino" required>
                    <?php foreach ($options['bodegas'] as $b): ?>
                        <option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === (string) ($o['destino'] ?? '') ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label><?= e('Fecha') ?>
                <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" required>
            </label>
            <label><?= e('Tercero') ?>
                <input type="text" name="tercero" id="tercero" list="lista-tercero" placeholder="<?= e('Documento o nombre') ?>" value="<?= e((string) ($o['tercero'] ?? '')) ?>" maxlength="20" autocomplete="off" required>
                <?= contact_hint() ?>
            </label>
            <label class="wide"><?= e('Observación') ?>
                <input type="text" name="concepto" value="<?= e((string) ($o['concepto'] ?? '')) ?>" maxlength="255">
                <small class="field-hint"><?= e('Motivo o nota de la entrada (opcional).') ?></small>
            </label>
        </div>
        <h3><?= e('Ítems') ?></h3>
        <div class="table-wrap">
        <table class="content-table items">
            <thead>
                <tr><th><?= e('Código') ?></th><th><?= e('Cantidad') ?></th><?php if ($kind === 'entrada'): ?><th><?= e('Costo unitario (sin IVA)') ?></th><?php endif; ?><?php if ($with_warehouse): ?><th><?= e('Bodega') ?></th><?php endif; ?></tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < min(200, max(8, count((array) ($o['articulo'] ?? [])))); $i++): ?>
                <tr>
                    <td><input type="text" name="articulo[]" list="lista-articulo" placeholder="<?= e('Código o nombre') ?>" class="f-code" value="<?= e((string) ($o['articulo'][$i] ?? '')) ?>" maxlength="20" autocomplete="off"></td>
                    <td><input type="number" name="cantidad[]" value="<?= e((string) ($o['cantidad'][$i] ?? '')) ?>" min="0" step="0.01"></td>
                    <?php if ($kind === 'entrada'): ?><td><input type="number" name="valor[]" value="<?= e((string) ($o['valor'][$i] ?? '')) ?>" min="0" step="any"></td><?php endif; ?>
                    <?php if ($with_warehouse): ?>
                    <td><select name="bodega[]"><?php foreach ($options['bodegas'] as $b): ?><option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === (string) ($o['bodega'][$i] ?? '00') ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option><?php endforeach; ?></select></td>
                    <?php endif; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>
        </div>
        <p class="dim"><?= e($kind === 'entrada' ? 'La entrada suma las existencias de la bodega y actualiza el costo promedio.' : ($kind === 'salida' ? 'La salida resta las existencias de la bodega y usa el costo promedio del artículo.' : 'El traslado crea la salida y la entrada con el mismo número, al costo promedio del artículo.')) ?></p>
        <button type="submit" class="btn-principal"><?= e('Guardar') ?></button>
    </form>
    <datalist id="lista-tercero"></datalist>
    <datalist id="lista-articulo"></datalist>
</div>
<script src="/resources/suggest.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/suggest.js') ?>"></script>
