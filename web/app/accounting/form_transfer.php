<?php
// Transfer between two bank or cash accounts: deposits, withdrawals and petty cash refills.
// FILE: app/accounting/form_transfer.php
$v = static fn(string $k, string $def = ''): string => (string) (($prior ?? [])[$k] ?? $def);
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/conciliacion"><?= e('← Volver a Conciliación') ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Traslado entre cuentas de banco o caja') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <p class="dim"><?= e('Sirve para consignaciones, retiros y la reposición de la caja menor: sale de la cuenta de origen y entra a la de destino.') ?></p>
    <form method="post" action="/modulo/conciliacion/traslado"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($prior['solicitud'] ?? ''))) ?>">
        <div class="form-grid">
            <label><?= e('Fecha') ?><input type="text" name="fecha" value="<?= e($v('fecha', date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa" required></label>
            <label><?= e('Tipo de comprobante') ?><select name="tipo"><?php foreach ($types as $t): ?><option value="<?= e((string) $t['codigo']) ?>"<?= $v('tipo') === (string) $t['codigo'] ? ' selected' : '' ?>><?= e($t['codigo'] . ' ' . $t['nombre']) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Cuenta de origen (sale)') ?><input type="text" name="origen" value="<?= e($v('origen')) ?>" maxlength="20" required></label>
            <label><?= e('Cuenta de destino (entra)') ?><input type="text" name="destino" value="<?= e($v('destino')) ?>" maxlength="20" required></label>
            <label><?= e('Valor') ?><input type="number" name="valor" value="<?= e($v('valor')) ?>" min="0" step="0.01" required></label>
            <label><?= e('Tercero') ?><input type="text" name="tercero" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e($v('tercero')) ?>" maxlength="20" required><?= contact_hint() ?></label><?= contact_suggest() ?>
            <label><?= e('Centro de costo') ?><input type="text" name="centro" value="<?= e($v('centro', '00')) ?>" maxlength="20"></label>
            <label class="wide"><?= e('Concepto') ?><input type="text" name="concepto" value="<?= e($v('concepto')) ?>" maxlength="255"></label>
        </div>
        <button class="btn-principal"><?= e('Guardar traslado') ?></button>
    </form>
</div>
