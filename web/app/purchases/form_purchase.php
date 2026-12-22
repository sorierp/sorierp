<?php
// New purchase form: header and a fixed number of item rows. The server checks and computes everything again.
// FILE: app/purchases/form_purchase.php
$o = $prior ?? [];
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($order_doc ? 'Nuevo pedido' : 'Nueva compra') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <?php if (!$order_doc && perm('pedidos') && field($o['solicitud'] ?? '') === ''): ?>
    <form method="get" action="/modulo/compras/nuevo">
        <input type="hidden" name="buscar_pedido" value="1">
        <div class="form-grid">
            <?php foreach (['numero' => 'Número', 'proveedor' => 'Proveedor', 'fecha' => 'Fecha', 'concepto' => 'Concepto'] as $clave => $label): ?>
                <label><?= e($label) ?>
                    <input name="<?= e($clave) ?>" value="<?= e($order_filters[$clave] ?? '') ?>">
                </label>
            <?php endforeach; ?>
        </div>
        <button type="submit" class="btn-small"><?= e('Buscar pedidos') ?></button>
    </form>
    <?php if ($order_results === []): ?>
        <p><?= e('No se encontraron pedidos.') ?></p>
    <?php elseif ($order_results): ?>
        <?php if (count($order_results) > 100): ?>
            <p><?= e('Se muestran 100 pedidos. Ajuste los filtros para ver otros resultados.') ?></p>
        <?php endif; ?>
        <div class="table-wrap">
            <table class="content-table">
                <thead><tr>
                    <?php foreach (['Año', 'Número', 'Fecha', 'Proveedor', 'Concepto'] as $label): ?>
                        <th><?= e($label) ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                    <?php foreach (array_slice($order_results, 0, 100) as $match): ?>
                        <tr>
                            <td><?= e($match['anio']) ?></td>
                            <td><a href="/modulo/compras/nuevo?<?= e(http_build_query(['anio' => $match['anio'], 'pedido' => $match['numero']])) ?>"><?= e($match['numero']) ?></a></td>
                            <td><?= e($match['fecha'] ?? '') ?></td>
                            <td><?= e($match['proveedor'] ?? '') ?></td>
                            <td><?= e($match['concepto'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if (count((array) ($o['articulo'] ?? [])) > DOCUMENT_MAX_LINES): ?>
        <p class="error"><?= e('El documento supera el máximo de ' . DOCUMENT_MAX_LINES . ' ítems. No se puede cargar parcialmente.') ?></p>
    <?php else: ?>
    <form method="post" action="<?= $order_doc ? '/modulo/pedidos/nuevo' : '/modulo/compras/nuevo' ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <?php if (!$order_doc && field($o['solicitud'] ?? '') !== ''): ?>
            <p>Solicitud <?= e(field($o['solicitud_anio'] ?? '')) ?>-<?= e(field($o['solicitud'])) ?></p>
            <?php foreach (['solicitud', 'solicitud_anio', 'solicitud_proveedor'] as $key): ?>
                <input type="hidden" name="<?= e($key) ?>" value="<?= e(field($o[$key] ?? '')) ?>">
            <?php endforeach; ?>
        <?php endif; ?>
        <div class="form-grid">
            <label><?= e('Tipo de compra') ?>
                <select name="tipo">
                <?php $type_selected = (string) ($o['tipo'] ?? ''); foreach ($options['tipos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $type_selected ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Fecha') ?>
                <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
            </label>
            <label><?= e('Tercero') ?>
                <input type="text" name="proveedor" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e((string) ($o['proveedor'] ?? '')) ?>" maxlength="20"<?= !$order_doc && field($o['solicitud'] ?? '') !== '' ? ' readonly' : '' ?>>
            <?= contact_hint() ?>
            </label><?= contact_suggest() ?>
            <?php if ($order_doc): ?>
                <label><?= e('Concepto') ?>
                    <input type="text" name="concepto" value="<?= e(field($o['concepto'] ?? '')) ?>" maxlength="255">
                </label>
            <?php else: ?>
            <label><?= e('Factura del proveedor') ?>
                <input type="text" name="factura" value="<?= e((string) ($o['factura'] ?? '')) ?>" maxlength="15">
            </label>
            <?php endif; ?>
            <label><?= e('Forma de pago') ?>
                <select name="pago">
                <?php $payment_row = (string) ($o['pago'] ?? '1'); foreach ($options['pagos'] as $f): ?>
                    <option value="<?= e($f['codigo']) ?>"<?= $f['codigo'] === $payment_row ? ' selected' : '' ?>><?= e(trim($f['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Bodega') ?>
                <select name="bodega">
                <?php $warehouse_row = (string) ($o['bodega'] ?? '00'); foreach ($options['bodegas'] as $b): ?>
                    <option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === $warehouse_row ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <?php if (!$order_doc): ?>
            <label><?= e('Retención en la fuente %') ?>
                <input type="number" name="retencion_porcentaje" value="<?= e((string) ($o['retencion_porcentaje'] ?? '')) ?>" min="0" max="100" step="any">
            </label>
            <?php endif; ?>
        </div>

        <h3><?= e($order_doc ? 'Ítems del pedido' : 'Ítems de la compra') ?></h3>
        <div class="table-wrap">
        <table class="content-table items">
            <thead>
                <tr><th><?= e('Código') ?></th><th><?= e('Cantidad') ?></th><th><?= e('Costo unitario (sin IVA)') ?></th><th><?= e('IVA %') ?></th><?php if (!$order_doc): ?><th><?= e('Descuento de la línea') ?></th><th><?= e('Lista de venta') ?></th><th><?= e('Precio de venta (IVA incluido)') ?></th><?php endif; ?></tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < max(8, count((array) ($o['articulo'] ?? []))); $i++): ?>
                <tr>
                    <td><input type="text" name="articulo[]" value="<?= e((string) ($o['articulo'][$i] ?? '')) ?>" maxlength="20" autocomplete="off"></td>
                    <td><input type="number" name="cantidad[]" value="<?= e((string) ($o['cantidad'][$i] ?? '')) ?>" min="0" step="0.01"></td>
                    <td><input type="number" name="valor[]" value="<?= e((string) ($o['valor'][$i] ?? '')) ?>" min="0" step="0.01"></td>
                    <td><input type="number" name="iva[]" value="<?= e((string) ($o['iva'][$i] ?? '0')) ?>" min="0" max="100" step="0.01"></td>
                    <?php if (!$order_doc): ?>
                    <td><input type="number" name="descuento[]" aria-label="<?= e('Descuento de la línea') ?>" value="<?= e((string) ($o['descuento'][$i] ?? '')) ?>" min="0" step="0.01"></td>
                    <td><select name="lista_venta[]"><option value=""></option><?php foreach ($options['listas'] as $li): ?><option value="<?= e(trim($li['codigo'])) ?>"<?= trim($li['codigo']) === (string) ($o['lista_venta'][$i] ?? '') ? ' selected' : '' ?>><?= e(trim($li['codigo'])) ?></option><?php endforeach; ?></select></td>
                    <td><input type="number" name="precio_venta[]" value="<?= e((string) ($o['precio_venta'][$i] ?? '')) ?>" min="0" step="any"></td>
                    <?php endif; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>
        </div>
        <?php if (!$order_doc): ?><input type="hidden" name="compra_completa" value="1"><?php endif; ?>
        <p class="dim"><?= e('Los totales se calculan al guardar.') ?></p>
        <button type="submit" class="btn-principal"><?= e($order_doc ? 'Guardar pedido' : 'Guardar compra') ?></button>
    </form>
    <?php endif; ?>
</div>
