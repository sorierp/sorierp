<?php
// New supplier payment form: find the purchase first, then record the payment. The server checks everything again.
// FILE: app/purchases/form_provpay.php
$o = $prior ?? [];
$message = null;
$refund = $purchase && !isset($s['error']) && round($s['balance'], 2) <= 0 && $s['a_favor'] > 0;
if ($purchase) {
    if ($purchase['anulado'] === 'S') {
        $message = 'La compra está anulada.';
    } elseif ($purchase['credito'] !== 'S' && !$refund) {
        $message = 'La compra no es a crédito: no recibe pagos.';
    } elseif (isset($s['error'])) {
        $message = $s['error'];
    } elseif (round($s['balance'], 2) <= 0 && !$refund) {
        $message = 'La compra no tiene saldo.';
    }
}
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Nuevo pago a proveedor') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form class="search" method="get" action="/modulo/pagos/nuevo">
        <select name="t">
        <?php foreach ($options['tipos'] as $x): ?>
            <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $q['t'] ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
        <?php endforeach; ?>
        </select>
        <input type="text" name="y" value="<?= e($q['y']) ?>" placeholder="<?= e('Año') ?>" maxlength="4">
        <input type="text" name="n" value="<?= e($q['n']) ?>" placeholder="<?= e('Número de compra') ?>" maxlength="10">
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
            <tr><th><?= e('Fecha de vencimiento') ?></th><td><?= e($purchase['vencimiento']) ?></td></tr>
            <tr><th><?= e('Forma de pago') ?></th><td><?= e(trim((string) $purchase['pago_nombre'])) ?></td></tr>
            <tr><th><?= e('Deuda') ?></th><td><?= e(value_format((string) $s['deuda'], 'dinero')) ?></td></tr>
            <tr><th><?= e('Pagado') ?></th><td><?= e(value_format((string) $s['pagado'], 'dinero')) ?></td></tr>
            <tr><th><?= e('Devuelto') ?></th><td><?= $s['devuelto'] === null ? e('Por conciliar') : e(value_format((string) $s['devuelto'], 'dinero')) ?></td></tr>
            <tr><th><?= e('Saldo') ?></th><td><strong><?= $s['balance'] === null ? e('Por conciliar') : e(value_format((string) $s['balance'], 'dinero')) ?></strong></td></tr>
            <?php if ($refund): ?><tr><th><?= e('Saldo a favor') ?></th><td><strong><?= e(value_format((string) $s['a_favor'], 'dinero')) ?></strong></td></tr><?php endif; ?>
        </table>
        </div>

        <?php if ($message): ?>
            <p class="error"><?= e($message) ?></p>
        <?php else: ?>
        <form method="post" action="/modulo/pagos/nuevo">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($o['solicitud'] ?? ''))) ?>">
            <input type="hidden" name="tipo" value="<?= e($purchase['tipo']) ?>">
            <input type="hidden" name="anio" value="<?= e($purchase['documento_anio']) ?>">
            <input type="hidden" name="numero" value="<?= e($purchase['numero']) ?>">
            <?php if ($refund): ?>
            <input type="hidden" name="reintegro" value="1">
            <p class="dim"><?= e('Hay saldo a favor con el proveedor. Registre aquí el dinero que le devuelve. Para usarlo en otra compra, registre el reintegro y luego un pago a esa compra por la misma cuenta.') ?></p>
            <?php endif; ?>
            <div class="form-grid">
                <label><?= e('Fecha') ?>
                    <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
                </label>
                <label><?= e('Valor') ?>
                    <input type="number" name="valor" value="<?= e((string) ($o['valor'] ?? round($refund ? $s['a_favor'] : $s['balance'], 2))) ?>" min="0.01" step="0.01">
                </label>
                <label><?= e('Cuenta de pago') ?>
                    <select name="cuenta">
                    <?php $acct = (string) ($o['cuenta'] ?? ''); foreach ($options['accounts'] as $c): ?>
                        <option value="<?= e($c['codigo']) ?>"<?= $c['codigo'] === $acct ? ' selected' : '' ?>><?= e(trim($c['nombre'])) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <label><?= e('Documento') ?>
                    <input type="text" name="documento" value="<?= e((string) ($o['documento'] ?? '')) ?>" maxlength="5">
                </label>
                <label class="wide"><?= e('Observación') ?>
                    <input type="text" name="observacion" value="<?= e((string) ($o['observacion'] ?? '')) ?>" maxlength="255">
                </label>
            </div>
            <button type="submit" class="btn-principal"><?= e($refund ? 'Guardar reintegro' : 'Guardar pago') ?></button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
