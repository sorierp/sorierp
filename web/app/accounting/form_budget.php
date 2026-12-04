<?php
// FILE: app/accounting/form_budget.php
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/presupuesto">← Volver a Presupuesto</a>
    <h2>Presupuesto anual por cuenta</h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="get" action="/modulo/presupuesto/asignar">
        <div class="form-grid">
            <label>Ejercicio <input name="anio" maxlength="4" pattern="[0-9]{4}" value="<?= e($year) ?>" required></label>
            <label>Cuenta de movimiento <input name="cuenta" maxlength="20" value="<?= e($account) ?>" required></label>
        </div>
        <button class="btn-small">Consultar cuenta</button>
    </form>
    <?php if ($account_row): ?>
    <form method="post" action="/modulo/presupuesto/asignar">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="anio" value="<?= e($year) ?>">
        <input type="hidden" name="cuenta" value="<?= e($account) ?>">
        <p><?= e($account) ?> · <?= e($account_row['T100Nombre'] ?? '') ?></p>
        <label>Importe anual <input type="number" name="valor" min="0" step="0.01" value="<?= e($value) ?>" required></label>
        <button class="btn-principal">Guardar presupuesto</button>
    </form>
    <?php endif; ?>
</div>
