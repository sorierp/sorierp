<?php
// Customer return form: find the invoice and choose the quantity to return for each line. The server checks everything again.
// FILE: app/invoices/form_creditnote.php
$o = $prior ?? [];
$message = null;
if ($invoice) {
    if ($invoice['anulado_flag'] === 'S') {
        $message = 'La factura está anulada.';
    } elseif (!$lines) {
        $message = 'La factura no tiene ítems.';
    }
}
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Devolución de cliente') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form class="search" method="get" action="/modulo/facturas/devolucion">
        <input type="text" name="p" value="<?= e($q['p']) ?>" placeholder="<?= e('Prefijo') ?>" maxlength="5">
        <input type="text" name="n" value="<?= e($q['n']) ?>" placeholder="<?= e('Número de factura') ?>" maxlength="10">
        <button type="submit" class="btn-small"><?= e('Buscar factura') ?></button>
    </form>

    <?php if ($q['p'] !== '' && $q['n'] !== '' && !$invoice): ?>
        <p class="error"><?= e('Factura no encontrada.') ?></p>
    <?php elseif ($invoice): ?>
        <div class="table-wrap">
        <table class="content-table kv">
            <tr><th><?= e('Factura') ?></th><td><?= e(trim($invoice['prefijo']) . '-' . $invoice['numero']) ?></td></tr>
            <tr><th><?= e('Tercero') ?></th><td><?= e($invoice['nombre']) ?></td></tr>
            <tr><th><?= e('Fecha') ?></th><td><?= e($invoice['fecha']) ?></td></tr>
            <tr><th><?= e('Total') ?></th><td><?= e(num_format((float) $invoice['total'], 2)) ?></td></tr>
            <tr><th><?= e('Devuelto') ?></th><td><?= e(num_format($invoice['devuelto'], 2)) ?></td></tr>
        </table>
        </div>

        <?php if ($message): ?>
            <p class="error"><?= e($message) ?></p>
        <?php else: ?>
        <form method="post" action="/modulo/facturas/devolucion">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($o['solicitud'] ?? ''))) ?>">
            <input type="hidden" name="prefijo" value="<?= e($invoice['prefijo']) ?>">
            <input type="hidden" name="numero" value="<?= e($invoice['numero']) ?>">
            <div class="form-grid">
                <label><?= e('Fecha') ?>
                    <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
                </label>
                <?php if (!empty($invoice['paga_bono'])): ?>
                    <input type="hidden" name="pago" value="<?= e($invoice['pago_codigo']) ?>">
                    <p>La devolución reparte el reintegro entre el bono y el otro medio de pago en la misma proporción de la factura.</p>
                <?php elseif ($invoice['credito'] === 'S'): ?>
                    <input type="hidden" name="pago" value="<?= e($invoice['pago_codigo']) ?>">
                    <p><?= e('La devolución descuenta la deuda del cliente (' . trim($invoice['pago']) . ').') ?></p>
                <?php else: ?>
                <label><?= e('Forma de pago') ?>
                    <select name="pago">
                    <?php $payment_row = (string) ($o['pago'] ?? ''); foreach ($options['pagos'] as $f): if ($f['cartera'] === 'S') { continue; } ?>
                        <option value="<?= e($f['codigo']) ?>"<?= $f['codigo'] === $payment_row ? ' selected' : '' ?>><?= e(trim($f['nombre'])) ?></option>
                    <?php endforeach; ?>
                    <?php if ($keep_balance): ?><option value="saldo"<?= $payment_row === 'saldo' ? ' selected' : '' ?>><?= e('Dejar saldo a favor (bono)') ?></option><?php endif; ?>
                    </select>
                </label>
                <?php endif; ?>
            </div>
            <div class="table-wrap">
            <table class="content-table">
                <thead><tr>
                    <th><?= e('Ítem') ?></th><th><?= e('Bodega') ?></th><th><?= e('Valor sin IVA') ?></th><th><?= e('Descuento sin IVA') ?></th>
                    <th><?= e('Vendido') ?></th><th><?= e('Devuelto por bodega y valor') ?></th><th><?= e('Cantidad a devolver') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($lines as $l): ?>
                    <tr>
                        <td><?= e(trim((string) $l['codigo_articulo']) . ' ' . trim((string) $l['nombre'])) ?></td>
                        <td><?= e($l['bodega'] === '' ? '00' : $l['bodega']) ?></td>
                        <td><?= e(num_format((float) $l['valor'], 4)) ?></td>
                        <td><?= e(num_format((float) $l['descuento'], 2)) ?></td>
                        <td><?= e(value_format((string) (float) $l['cantidad'], 'dinero')) ?></td>
                        <td><?= e(value_format((string) (float) $l['devuelto_grupo'], 'dinero')) ?></td>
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
