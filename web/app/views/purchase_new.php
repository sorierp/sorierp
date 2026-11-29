<?php
// New purchase form: header and a fixed number of item rows. The server checks and computes everything again.
// FILE: app/views/purchase_new.php
$o = $old ?? [];
?>
<div class="content-area">
    <a class="btn-small" href="/module/<?= e($mod['id']) ?>"><?= e(t('← Volver a')) ?> <?= e(t($mod['name'])) ?></a>
    <h2><i class="fas <?= e($mod['icon']) ?>"></i> <?= e(t($order ? 'Nuevo pedido' : 'Nueva compra')) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <?php if (!$order): ?>
    <form method="get" action="/module/purchases/new">
        <input type="hidden" name="find_order" value="1">
        <div class="form-grid">
            <?php foreach (['number' => 'Número', 'supplier' => 'Proveedor', 'date' => 'Fecha', 'concept' => 'Concepto'] as $key => $label): ?>
                <label><?= e(t($label)) ?>
                    <input name="<?= e($key) ?>" value="<?= e($order_filters[$key] ?? '') ?>">
                </label>
            <?php endforeach; ?>
        </div>
        <button type="submit" class="btn-small"><?= e(t('Buscar pedidos')) ?></button>
    </form>
    <?php if ($order_results === []): ?>
        <p><?= e(t('No se encontraron pedidos.')) ?></p>
    <?php elseif ($order_results): ?>
        <?php if (count($order_results) > 100): ?>
            <p><?= e(t('Se muestran 100 pedidos. Ajuste los filtros para ver otros resultados.')) ?></p>
        <?php endif; ?>
        <div class="table-wrap">
            <table class="content-table">
                <thead><tr>
                    <?php foreach (['Año', 'Número', 'Fecha', 'Proveedor', 'Concepto'] as $label): ?>
                        <th><?= e(t($label)) ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                    <?php foreach (array_slice($order_results, 0, 100) as $match): ?>
                        <tr>
                            <td><?= e($match['year']) ?></td>
                            <td><a href="/module/purchases/new?<?= e(http_build_query(['year' => $match['year'], 'order' => $match['number']])) ?>"><?= e($match['number']) ?></a></td>
                            <td><?= e($match['date'] ?? '') ?></td>
                            <td><?= e($match['supplier'] ?? '') ?></td>
                            <td><?= e($match['concept'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php endif; ?>

    <form method="post" action="<?= $order ? '/module/orders/new' : '/module/purchases/new' ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <label><?= e(t('Tipo de compra')) ?>
                <select name="type">
                <?php $type_selected = (string) ($o['type'] ?? ''); foreach ($options['types'] as $x): ?>
                    <option value="<?= e($x['code']) ?>"<?= $x['code'] === $type_selected ? ' selected' : '' ?>><?= e(trim($x['name'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e(t('Fecha')) ?>
                <input type="text" name="date" value="<?= e((string) ($o['date'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
            </label>
            <label><?= e(t('Proveedor')) ?>
                <input type="text" name="supplier" value="<?= e((string) ($o['supplier'] ?? '')) ?>" maxlength="20" placeholder="<?= e(t('Documento del proveedor')) ?>">
            </label>
            <?php if ($order): ?>
                <label><?= e(t('Concepto')) ?>
                    <input type="text" name="concept" value="<?= e(field($o['concept'] ?? '')) ?>" maxlength="255">
                </label>
            <?php else: ?>
            <label><?= e(t('Factura del proveedor')) ?>
                <input type="text" name="invoice" value="<?= e((string) ($o['invoice'] ?? '')) ?>" maxlength="15">
            </label>
            <?php endif; ?>
            <label><?= e(t('Forma de pago')) ?>
                <select name="payment">
                <?php $payment_row = (string) ($o['payment'] ?? '1'); foreach ($options['payments'] as $f): ?>
                    <option value="<?= e($f['code']) ?>"<?= $f['code'] === $payment_row ? ' selected' : '' ?>><?= e(trim($f['name'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <?php if (!$order): ?>
            <label><?= e(t('Retención en la fuente %')) ?>
                <input type="number" name="withholding_percent" value="<?= e((string) ($o['withholding_percent'] ?? '')) ?>" min="0" max="100" step="any">
            </label>
            <?php endif; ?>
        </div>

        <h3><?= e(t($order ? 'Ítems del pedido' : 'Ítems de la compra')) ?></h3>
        <div class="table-wrap">
        <table class="content-table items">
            <thead>
                <tr><th><?= e(t('Código')) ?></th><th><?= e(t('Cantidad')) ?></th><th><?= e(t('Costo unitario (sin IVA)')) ?></th><th><?= e(t('IVA %')) ?></th></tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < min(200, max(8, count($o['item'] ?? []))); $i++): ?>
                <tr>
                    <td><input type="text" name="item[]" value="<?= e((string) ($o['item'][$i] ?? '')) ?>" maxlength="20" autocomplete="off"></td>
                    <td><input type="number" name="quantity[]" value="<?= e((string) ($o['quantity'][$i] ?? '')) ?>" min="0" step="any"></td>
                    <td><input type="number" name="value[]" value="<?= e((string) ($o['value'][$i] ?? '')) ?>" min="0" step="any"></td>
                    <td><input type="number" name="vat[]" value="<?= e((string) ($o['vat'][$i] ?? '0')) ?>" min="0" max="100" step="any"></td>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>
        </div>
        <p class="muted"><?= e(t('Los totales se calculan al guardar.')) ?></p>
        <button type="submit" class="btn-main"><?= e(t($order ? 'Guardar pedido' : 'Guardar compra')) ?></button>
    </form>
</div>
