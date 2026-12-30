<?php
// FILE: app/bonos/form_issue.php
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/bonos">← Volver a Bonos</a>
    <h2>Emitir bono prepagado</h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/modulo/bonos/nuevo">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($prior['solicitud'] ?? ''))) ?>">
        <div class="form-grid">
            <label>Fecha <input name="fecha" value="<?= e(field($prior['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" required></label>
            <label>Tercero <input name="tercero" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e(field($prior['tercero'] ?? '')) ?>" maxlength="15" required><?= contact_hint() ?></label><?= contact_suggest() ?>
            <label>Valor recibido <input type="number" name="valor" min="0.01" step="0.01" value="<?= e(field($prior['valor'] ?? '')) ?>" required></label>
            <label>Tipo de recibo
                <select name="tipo" required>
                    <option value="">Elija un tipo</option>
                    <?php foreach ($types as $type): ?>
                        <option value="<?= e($type['codigo']) ?>"<?= field($prior['tipo'] ?? '') === $type['codigo'] ? ' selected' : '' ?>><?= e($type['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Cuenta de caja o banco <input name="cuenta" value="<?= e(field($prior['cuenta'] ?? '')) ?>" maxlength="20" required></label>
            <label>Cuenta de pasivo <input name="pasivo" value="<?= e(field($prior['pasivo'] ?? '')) ?>" maxlength="20" required></label>
            <label>Centro de costo <input name="centro" value="<?= e(field($prior['centro'] ?? '00')) ?>" maxlength="6"></label>
        </div>
        <button type="submit" class="btn-principal">Emitir bono</button>
    </form>
</div>
