<?php
// POS vouchers: cash put into or taken out of the drawer of the open shift, with the list to reprint or annul.
// FILE: app/extras/pos/vouchers.php
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
$annuls = $writes && perm('pos', 'anular');
?>
<div class="area-content">
    <p><a class="btn-small" href="/modulo/pos"><?= e('← Volver al Punto de Venta') ?></a></p>
    <h2><i class="fas fa-ticket"></i> <?= e('Vales del turno ' . $shift['Numero']) ?></h2>
    <p><strong><?= e('Efectivo esperado en el cajón') ?>:</strong> <?= e(num_format($expected, 2)) ?></p>
    <?php if ($writes): ?>
    <form method="post" action="/pos/vale" class="form-grid"><?= $token ?>
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token()) ?>">
        <input type="hidden" name="turno" value="<?= e($shift['Numero']) ?>">
        <label><?= e('Tipo de vale') ?><select name="tipo"><option value="S"><?= e('Salida de dinero') ?></option><option value="E"><?= e('Entrada de dinero') ?></option></select></label>
        <label><?= e('Emitido a') ?><input type="text" name="persona" maxlength="60" required></label>
        <label><?= e('Motivo') ?><input type="text" name="motivo" maxlength="100" required></label>
        <label><?= e('Valor') ?><input type="number" name="valor" min="0.01" step="0.01" required></label>
        <button type="submit" class="btn-principal"><?= e('Guardar e imprimir') ?></button>
    </form>
    <p class="dim"><?= e('El vale solo mueve el efectivo del cajón: no genera asiento contable. Un gasto se registra además en Gastos.') ?></p>
    <?php endif; ?>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Vale') ?></th><th><?= e('Hora') ?></th><th><?= e('Tipo') ?></th><th><?= e('Emitido a') ?></th><th><?= e('Motivo') ?></th><th class="num"><?= e('Valor') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($vales as $v): ?>
            <tr>
                <td><?= e($v['Numero']) ?></td><td><?= e($v['Fecha'] . ' ' . $v['Hora']) ?></td><td><?= e($v['Tipo'] === 'E' ? 'Entrada' : 'Salida') ?></td>
                <td><?= e($v['Persona']) ?></td><td><?= e($v['Motivo']) ?></td><td class="num"><?= e(num_format((float) $v['Valor'], 2)) ?></td>
                <td><a class="btn-small" href="/pos/vale?numero=<?= e(urlencode($v['Numero'])) ?>" target="_blank"><?= e('Imprimir') ?></a>
                    <?php if ($v['Estado'] !== 'A'): ?><strong><?= e('Anulado') ?></strong>
                    <?php elseif ($annuls): ?>
                    <form method="post" action="/pos/vale-anular" data-confirmar="<?= e('¿Anular el vale ' . $v['Numero'] . '?') ?>"><?= $token ?><input type="hidden" name="numero" value="<?= e($v['Numero']) ?>"><button type="submit" class="btn-small"><?= e('Anular') ?></button></form>
                    <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
