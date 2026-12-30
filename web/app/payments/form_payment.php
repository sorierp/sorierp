<?php
// New payment form: find the invoice first, then record the payment. The server checks everything again.
// FILE: app/payments/form_payment.php
$o = $prior ?? [];
$message = null;
$refund = $invoice && round($invoice['balance'], 2) < 0;
if ($invoice) {
    if ($invoice['anulado_flag'] === 'S') {
        $message = 'La factura está anulada.';
    } elseif ($invoice['credito'] !== 'S') {
        $message = 'La factura no es de crédito: no recibe abonos.';
    } elseif (round($invoice['balance'], 2) == 0) {
        $message = 'La factura no tiene saldo.';
    }
}
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Nuevo abono') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form class="search" method="get" action="/modulo/cobros/nuevo">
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
            <tr><th><?= e('Fecha de vencimiento') ?></th><td><?= e($invoice['vencimiento']) ?></td></tr>
            <tr><th><?= e('Forma de pago') ?></th><td><?= e(trim((string) $invoice['pago'])) ?></td></tr>
            <tr><th><?= e('Total') ?></th><td><?= e(value_format((string) $invoice['total'], 'dinero')) ?></td></tr>
            <tr><th><?= e('Aplicado a la deuda') ?></th><td><?= e(value_format((string) $invoice['pagado_cartera'], 'dinero')) ?></td></tr>
            <tr><th><?= e('Saldo') ?></th><td><strong><?= e(value_format((string) $invoice['balance'], 'dinero')) ?></strong></td></tr>
        </table>
        </div>

        <?php if ($message): ?>
            <p class="error"><?= e($message) ?></p>
        <?php else: ?>
        <form method="post" action="/modulo/cobros/nuevo">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($o['solicitud'] ?? ''))) ?>">
            <input type="hidden" name="prefijo" value="<?= e($invoice['prefijo']) ?>">
            <input type="hidden" name="numero" value="<?= e($invoice['numero']) ?>">
            <?php if ($refund): ?>
            <input type="hidden" name="devolver" value="1">
            <p class="dim"><?= e('El cliente tiene saldo a favor. Registre aquí el dinero que le devuelve. Para usarlo en otra factura, registre la devolución y luego un abono a esa factura por la misma cuenta.') ?></p>
            <?php endif; ?>
            <div class="form-grid">
                <label><?= e('Fecha') ?>
                    <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
                </label>
                <label><?= e('Valor') ?>
                    <input type="number" name="valor" value="<?= e((string) ($o['valor'] ?? abs(round($invoice['balance'], 2)))) ?>" min="0.01" step="0.01">
                </label>
                <label><?= e('Cuenta de pago') ?>
                    <select name="cuenta">
                    <?php $acct = (string) ($o['cuenta'] ?? ''); foreach ($options['accounts'] as $c): ?>
                        <option value="<?= e($c['codigo']) ?>"<?= $c['codigo'] === $acct ? ' selected' : '' ?>><?= e(trim($c['nombre'])) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <label><?= e('Prefijo del abono') ?>
                    <select name="abono_prefijo">
                    <?php $payment_prefix = (string) ($o['abono_prefijo'] ?? $options['ultimo_prefijo']); foreach ($options['prefijos'] as $p): ?>
                        <option value="<?= e($p['codigo']) ?>"<?= $p['codigo'] === $payment_prefix ? ' selected' : '' ?>><?= e($p['codigo'] . ' ' . trim($p['nombre'])) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <label class="wide"><?= e('Observación') ?>
                    <input type="text" name="observacion" value="<?= e((string) ($o['observacion'] ?? '')) ?>" maxlength="255">
                </label>
            </div>
            <button type="submit" class="btn-principal"><?= e($refund ? 'Devolver al cliente' : 'Guardar abono') ?></button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
