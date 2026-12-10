<?php
// POS screen: setup, open a shift, sell by barcode, and close the shift with the cash count.
// FILE: app/extras/pos/page.php
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
?>
<div class="area-content">
    <p><a class="btn-small" href="/"><i class="fas fa-house"></i> <?= e('Principal') ?></a></p>
    <h2><i class="fas fa-cash-register"></i> <?= e('Punto de Venta') ?></h2>
    <?php if ($config === null): ?>
        <p><?= e('Antes de vender, indique el prefijo de las ventas del POS y el tercero que recibe las ventas. Por defecto es el consumidor final.') ?></p>
        <?php if ($writes): ?>
        <form method="post" action="/pos/config" class="form-grid"><?= $token ?>
            <label><?= e('Prefijo') ?>
                <select name="prefijo"><?php foreach ($prefixes as $p): ?><option value="<?= e($p['codigo']) ?>"><?= e($p['codigo'] . ' ' . $p['nombre']) ?></option><?php endforeach; ?></select>
            </label>
            <label><?= e('NIT del consumidor final') ?><input type="text" name="tercero" maxlength="15" value="<?= e(POS_FINAL_CONSUMER) ?>"></label>
            <button type="submit" class="btn-principal"><?= e('Guardar') ?></button>
        </form>
        <?php endif; ?>
    <?php elseif ($shift === null): ?>
        <?php if ($writes): ?>
        <form method="post" action="/pos/abrir" class="form-grid"><?= $token ?>
            <label><?= e('Base inicial en el cajón') ?><input type="number" name="base" min="0" step="any" value="0" autofocus></label>
            <button type="submit" class="btn-principal"><?= e('Abrir turno') ?></button>
        </form>
        <?php endif; ?>
    <?php elseif ($closing): ?>
        <h3><?= e('Cierre del turno ' . $shift['Numero']) ?></h3>
        <p><strong><?= e('Efectivo esperado (base + ventas en efectivo − devoluciones en efectivo)') ?>:</strong> <?= e(num_format($expected, 2)) ?></p>
        <form method="post" action="/pos/cerrar" class="form-grid"><?= $token ?>
            <?php foreach (POS_DENOMINATIONS as $d): ?>
                <label><?= e('$ ' . num_format((float) $d, 0)) ?><input type="number" name="conteo[<?= e((string) $d) ?>]" min="0" step="1" placeholder="0"></label>
            <?php endforeach; ?>
            <button type="submit" class="btn-principal"><?= e('Cerrar turno e imprimir acta') ?></button>
        </form>
        <a class="btn-small" href="/modulo/pos"><?= e('Volver a vender') ?></a>
    <?php else: ?>
        <p class="pos-shift"><strong><?= e('Turno ' . $shift['Numero'] . ' · ventas: ' . $totals['ventas'] . ' · total: ' . num_format($totals['total'], 2)) ?></strong>
            <a class="btn-small" href="/modulo/pos?cerrar=1"><?= e('Cerrar turno') ?></a>
            <a class="btn-small" href="/pos/categorias"><?= e('Categorías') ?></a></p>
        <?php if ($writes): ?>
        <form method="post" action="/pos/vender" id="pos" class="pos-screen" data-sources='<?= e(json_encode(POS_SOURCES, JSON_UNESCAPED_UNICODE)) ?>'><?= $token ?>
            <section class="pos-sale">
                <div class="pos-cats" id="categorias">
                    <button type="button" class="btn-small on" data-cat=""><?= e('Todas') ?></button>
                    <?php foreach ($categories as $c): ?><button type="button" class="btn-small" data-cat="<?= e($c['Codigo']) ?>"><?= e($c['Nombre']) ?></button><?php endforeach; ?>
                </div>
                <label><?= e('Código de barras, código o nombre') ?>
                    <input type="text" id="barra" autocomplete="off" autofocus aria-keyshortcuts="F2">
                </label>
                <p id="mensaje" class="error" role="alert"></p>
                <ul id="sugeridos" class="pos-suggest"></ul>
                <table class="lines pos-lines">
                    <thead><tr><th><?= e('Artículo') ?></th><th class="num"><?= e('Cant.') ?></th><th class="num"><?= e('PVP') ?></th><th class="num"><?= e('Importe') ?></th><th></th></tr></thead>
                    <tbody id="lineas"></tbody>
                </table>
            </section>
            <aside class="pos-pay">
                <p class="pos-total"><?= e('Total') ?> <strong id="total">0</strong></p>
                <div id="pagos"></div>
                <button type="button" id="otro-pago" class="btn-small"><?= e('Agregar otra fuente de pago') ?></button>
                <label><?= e('Efectivo recibido') ?><input type="number" name="recibido" id="recibido" class="pad-target" min="0" step="any"></label>
                <p class="pos-change"><?= e('Cambio') ?> <strong id="cambio">0</strong></p>
                <div class="pos-pad" id="teclado">
                    <?php foreach (['7', '8', '9', '4', '5', '6', '1', '2', '3', '0', '.', 'CE'] as $key): ?><button type="button" data-key="<?= e($key) ?>"><?= e($key) ?></button><?php endforeach; ?>
                </div>
                <button type="submit" class="btn-principal pos-charge" id="cobrar" aria-keyshortcuts="F9"><i class="fas fa-print"></i> <?= e('Cobrar e imprimir') ?></button>
            </aside>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
<link rel="stylesheet" href="/resources/pos.css">
<script src="/resources/pos.js"></script>
