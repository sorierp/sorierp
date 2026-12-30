<?php
// Supplier return form: find the purchase and choose the quantity to return for each line. The server checks everything again.
// FILE: app/purchases/form_debitnote.php
$o = $prior ?? [];
$message = null;
$format_qty = static fn(float $quantity): string => rtrim(rtrim(num_format($quantity, 4), '0'), ',');
if ($purchase) {
    if ($purchase['anulado'] === 'S') {
        $message = 'La compra está anulada.';
    } elseif (!$lines) {
        $message = 'La compra no tiene ítems.';
    }
}
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Devolución a proveedor') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form class="search" method="get" action="/modulo/compras/devolucion">
        <select name="t">
        <?php foreach ($options['tipos'] as $x): ?>
            <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $q['t'] ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
        <?php endforeach; ?>
        </select>
        <input type="text" name="n" value="<?= e($q['n']) ?>" placeholder="<?= e('Número de compra') ?>" maxlength="10">
        <?php if ($q['anio'] !== ''): ?><input type="hidden" name="anio" value="<?= e($q['anio']) ?>"><?php endif; ?>
        <button type="submit" class="btn-small"><?= e('Buscar compra') ?></button>
    </form>

    <?php if ($q['t'] !== '' && $q['n'] !== '' && !$purchase): ?>
        <p class="error"><?= e('Compra no encontrada.') ?></p>
    <?php elseif ($purchase): ?>
        <div class="table-wrap">
        <table class="content-table kv">
            <tr><th><?= e('Compra') ?></th><td><?= e(trim($purchase['tipo']) . '-' . $purchase['numero']) ?></td></tr>
            <tr><th><?= e('Proveedor') ?></th><td><?= e($purchase['nombre']) ?></td></tr>
            <tr><th><?= e('Factura del proveedor') ?></th><td><?= e($purchase['factura']) ?></td></tr>
            <tr><th><?= e('Fecha') ?></th><td><?= e($purchase['fecha']) ?></td></tr>
            <tr><th><?= e('Total') ?></th><td><?= e(value_format((string) $purchase['total'], 'dinero')) ?></td></tr>
        </table>
        </div>

        <?php if ($message): ?>
            <p class="error"><?= e($message) ?></p>
        <?php else: ?>
        <form method="post" action="/modulo/compras/devolucion">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($o['solicitud'] ?? ''))) ?>">
            <input type="hidden" name="tipo" value="<?= e($purchase['tipo']) ?>">
            <input type="hidden" name="numero" value="<?= e($purchase['numero']) ?>">
            <input type="hidden" name="anio" value="<?= e($purchase['documento_anio']) ?>">
            <div class="form-grid">
                <label><?= e('Fecha') ?>
                    <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
                </label>
                <?php if ($purchase['credito'] === 'S'): ?>
                    <input type="hidden" name="pago" value="<?= e($purchase['pago']) ?>">
                    <p><?= e('La devolución descuenta la deuda con el proveedor (' . trim($purchase['pago_nombre']) . ').') ?></p>
                <?php else: ?>
                <label><?= e('Forma de pago') ?>
                    <select name="pago">
                    <?php $payment_row = (string) ($o['pago'] ?? ''); foreach ($options['pagos'] as $f): ?>
                        <option value="<?= e($f['codigo']) ?>"<?= $f['codigo'] === $payment_row ? ' selected' : '' ?>><?= e(trim($f['nombre'])) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>
                <label><?= e('Motivo de la devolución') ?>
                    <input type="text" name="concepto" value="<?= e(field($o['concepto'] ?? '')) ?>" maxlength="255">
                </label>
            </div>
            <div class="table-wrap">
            <table class="content-table">
                <thead><tr>
                    <th><?= e('Ítem') ?></th><th><?= e('Comprado') ?></th><th><?= e('Descuento de la línea') ?></th><th><?= e('Devuelto') ?></th><th><?= e('Cantidad a devolver') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($lines as $l): ?>
                    <tr>
                        <td><?= e(trim((string) $l['codigo_articulo']) . ' ' . trim((string) $l['nombre'])) ?></td>
                        <td><?= e($format_qty((float) $l['cantidad'])) ?></td>
                        <td><?= e(value_format((string) $l['descuento'], 'dinero')) ?></td>
                        <td><?= e($l['sin_vinculo'] ? $format_qty($l['devuelto_producto']) . ' ' . e('del artículo') : $format_qty($l['devuelto'])) ?></td>
                        <td><input type="number" name="cantidad[<?= e(trim((string) $l['linea_no'])) ?>]" value="<?= e((string) ($o['cantidad'][trim((string) $l['linea_no'])] ?? '')) ?>" min="0" step="0.01"></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <button type="submit" class="btn-principal"><?= e('Guardar devolución') ?></button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
