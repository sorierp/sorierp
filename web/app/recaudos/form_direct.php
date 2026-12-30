<?php
// FILE: app/recaudos/form_direct.php
$items = is_array($prior['items'] ?? null) ? array_values($prior['items']) : [];
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/recaudos">← Volver a Recaudo</a>
    <h2>Recaudo directo</h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/modulo/recaudos/nuevo" data-recaudo-direct>
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($prior['solicitud'] ?? ''))) ?>">
        <div class="form-grid">
            <label>Fecha <input name="fecha" value="<?= e(field($prior['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" required></label>
            <label>Tipo de recibo
                <select name="tipo" required>
                    <option value="">Elija un tipo</option>
                    <?php foreach ($types as $type): ?>
                        <option value="<?= e($type['codigo']) ?>"<?= field($prior['tipo'] ?? '') === $type['codigo'] ? ' selected' : '' ?>><?= e($type['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Tercero <input name="tercero" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" maxlength="15" value="<?= e(field($prior['tercero'] ?? '')) ?>" required><?= contact_hint() ?></label><?= contact_suggest() ?>
            <label>Cuenta de caja o banco <input name="cuenta" maxlength="20" value="<?= e(field($prior['cuenta'] ?? '')) ?>" required></label>
            <label>Centro de costo <input name="centro" maxlength="6" value="<?= e(field($prior['centro'] ?? '00')) ?>"></label>
            <label>Observación <input name="observacion" maxlength="255" value="<?= e(field($prior['observacion'] ?? '')) ?>"></label>
        </div>
        <datalist id="recaudo-conceptos">
            <?php foreach ($concepts as $concept): ?><option value="<?= e($concept['codigo']) ?>"><?= e($concept['nombre']) ?></option><?php endforeach; ?>
        </datalist>
        <div class="table-wrap">
            <table class="content-table items">
                <thead><tr><th>Concepto</th><th>Cuenta de crédito</th><th>Valor</th></tr></thead>
                <tbody>
                <?php for ($i = 0; $i < min(50, max(8, count($items))); $i++): $item = $items[$i] ?? []; ?>
                    <tr>
                        <td><input list="recaudo-conceptos" name="items[<?= $i ?>][concepto]" maxlength="5" aria-label="Concepto <?= $i + 1 ?>" value="<?= e(field($item['concepto'] ?? '')) ?>"></td>
                        <td><input name="items[<?= $i ?>][credito]" maxlength="20" aria-label="Cuenta de crédito <?= $i + 1 ?>" value="<?= e(field($item['credito'] ?? '')) ?>"></td>
                        <td><input type="number" min="0" step="0.01" name="items[<?= $i ?>][valor]" aria-label="Valor <?= $i + 1 ?>" value="<?= e(field($item['valor'] ?? '')) ?>"></td>
                    </tr>
                <?php endfor; ?>
                </tbody>
            </table>
        </div>
        <button type="button" class="btn-small" data-add-recaudo-item>Añadir concepto</button>
        <button type="submit" class="btn-principal">Guardar recaudo</button>
    </form>
</div>
