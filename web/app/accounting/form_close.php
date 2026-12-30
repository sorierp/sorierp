<?php
// Year-end close: cancels the result accounts (4 to 7) into 3605 (profit) or 3610 (loss) with one accounting document.
// FILE: app/accounting/form_close.php
$money = static fn(float $n): string => num_format($n, 2);
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/contabilidad"><?= e('← Volver a Contabilidad') ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Cierre del ejercicio') ?> <?= e($year) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="get" action="/modulo/contabilidad/cierre"><label><?= e('Año') ?> <input type="text" name="a" value="<?= e($year) ?>" maxlength="4"></label> <button class="btn-small"><?= e('Ver') ?></button></form>
    <p><?= e('Cuentas de resultados con saldo') ?>: <strong><?= count($preview['accounts']) ?></strong> ·
        <?= $preview['result'] >= 0 ? e('Utilidad') : e('Pérdida') ?>: <strong><?= e($money(abs($preview['result']))) ?></strong></p>
    <?php if ($preview['done'] !== null): ?>
        <p class="notice"><?= e('El año está cerrado con el documento ' . CLOSE_DOCTYPE . '-' . $preview['done'] . '.') ?></p>
        <?php if (perm('contabilidad', 'borrar')): ?>
        <form method="post" action="/modulo/contabilidad/cierre" data-confirmar="<?= e('¿Borrar el documento de cierre? Las cuentas de resultados vuelven a tener saldo.') ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="a" value="<?= e($year) ?>"><input type="hidden" name="accion" value="borrar">
            <button class="btn-small"><i class="fas fa-ban"></i> <?= e('Borrar el cierre') ?></button></form>
        <?php endif; ?>
    <?php else: ?>
        <form method="post" action="/modulo/contabilidad/cierre"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="a" value="<?= e($year) ?>"><input type="hidden" name="accion" value="cerrar">
            <div class="form-grid">
                <label><?= e('NIT de la empresa (debe existir como tercero)') ?><input type="text" name="tercero" value="<?= e((string) ($prior['tercero'] ?? '')) ?>" maxlength="20" required></label>
                <label><?= e('Centro de costo') ?><input type="text" name="centro" value="<?= e((string) ($prior['centro'] ?? '00')) ?>" maxlength="20"></label>
            </div>
            <p class="dim"><?= e('Antes de cerrar compruebe que el balance de prueba del año cuadra. El cierre se hace con fecha 31 de diciembre.') ?></p>
            <button class="btn-principal" data-confirmar="<?= e('¿Cerrar el ejercicio ' . $year . '?') ?>"><?= e('Cerrar el ejercicio') ?></button>
        </form>
    <?php endif; ?>
    <?php if ($preview['accounts']): ?>
    <div class="table-wrap"><table class="content-table"><thead><tr><th><?= e('Cuenta') ?></th><th><?= e('Saldo (débito menos crédito)') ?></th></tr></thead><tbody>
        <?php foreach ($preview['accounts'] as $cta => $net): ?><tr><td><?= e((string) $cta) ?></td><td class="num"><?= e($money($net)) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</div>
