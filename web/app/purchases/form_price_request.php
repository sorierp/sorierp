<?php
// FILE: app/purchases/form_price_request.php
$items = is_array($prior['items'] ?? null) ? $prior['items'] : [];
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/solicitudes">← Volver a Solicitudes</a>
    <h2>Nueva solicitud de precio</h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/modulo/solicitudes/nuevo">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <label>Fecha <input name="fecha" value="<?= e(field($prior['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa" required></label>
            <label>Concepto <input name="concepto" value="<?= e(field($prior['concepto'] ?? '')) ?>" maxlength="255"></label>
            <label>Proveedor principal <input name="proveedor" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e(field($prior['proveedor'] ?? '')) ?>" maxlength="15"><?= contact_hint() ?></label><?= contact_suggest() ?>
            <?php for ($slot = 1; $slot <= 4; $slot++): ?>
                <label>Proveedor <?= $slot ?> <input name="proveedores[<?= $slot ?>]" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e(field($prior['proveedores'][$slot] ?? '')) ?>" maxlength="15"><?= contact_hint() ?></label>
            <?php endfor; ?>
        </div>
        <div class="table-wrap">
            <table class="content-table items">
                <thead><tr><th>Artículo</th><th>Cantidad</th><th>Valor unitario estimado</th><th>IVA %</th>
                    <?php for ($slot = 1; $slot <= 4; $slot++): ?><th>Precio proveedor <?= $slot ?></th><?php endfor; ?>
                </tr></thead>
                <tbody>
                <?php for ($i = 0; $i < min(50, max(8, count($items))); $i++): $item = $items[$i] ?? []; ?>
                    <tr>
                        <td><input name="items[<?= $i ?>][codigo]" aria-label="Artículo <?= $i + 1 ?>" maxlength="20" value="<?= e(field($item['codigo'] ?? '')) ?>"></td>
                        <?php foreach (['cantidad' => 'Cantidad', 'valor' => 'Valor unitario estimado', 'iva' => 'IVA'] as $key => $label): ?>
                            <td><input type="number" min="0" step="0.0001" name="items[<?= $i ?>][<?= $key ?>]" aria-label="<?= e($label) ?>, artículo <?= $i + 1 ?>" value="<?= e(field($item[$key] ?? '')) ?>"></td>
                        <?php endforeach; ?>
                        <?php for ($slot = 1; $slot <= 4; $slot++): ?>
                            <td><input type="number" min="0" step="0.0001" name="items[<?= $i ?>][alternativas][<?= $slot ?>]" aria-label="Precio proveedor <?= $slot ?>, artículo <?= $i + 1 ?>" value="<?= e(field($item['alternativas'][$slot] ?? '')) ?>"></td>
                        <?php endfor; ?>
                    </tr>
                <?php endfor; ?>
                </tbody>
            </table>
        </div>
        <button type="submit" class="btn-principal">Guardar solicitud</button>
    </form>
</div>
