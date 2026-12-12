<?php
// POS screen: setup, open a shift, sell by barcode, and close the shift with the cash count.
// FILE: app/extras/pos/page.php
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
?>
<div class="area-content">
    <p><a class="btn-small" href="/"><i class="fas fa-house"></i> <?= e('Principal') ?></a></p>
    <h2><i class="fas fa-cash-register"></i> <?= e('Punto de Venta') ?></h2>
    <?php
    // Screens tied to selling: each needs its module permission and opens apart, so the cart stays
    $today = date('Y-m-d');
    $report = static fn(string $kind): string => '/informes?' . http_build_query(['informe' => $kind, 'desde' => $today, 'hasta' => $today]);
    $links = array_filter([
        ['terceros', '/modulo/terceros', 'Clientes'], ['productos', '/modulo/productos', 'Productos'], ['vendedores', '/modulo/vendedores', 'Vendedores'],
        ['facturas', '/modulo/facturas', 'Anular o reimprimir ventas'], ['cobros', '/modulo/cobros', 'Cobros y abonos'], ['informes', $report('ventas_forma_pago'), 'Ventas de hoy por forma de pago'],
        ['informes', $report('cierre_caja'), 'Cierre de caja de hoy'],
    ], static fn($x) => perm($x[0], 'consultar'));
    ?>
    <nav class="pos-links" aria-label="<?= e('Funciones del punto de venta') ?>">
        <?php foreach ($links as [, $href, $label]): ?><a class="btn-small" href="<?= e($href) ?>" target="_blank"><?= e($label) ?></a><?php endforeach; ?>
    </nav>
    <?php if (is_admin()): ?>
    <details class="pos-logo">
        <summary><?= e('Logo de la tirilla') ?></summary>
        <?php if (pos_logo_has((int) $u['cliente_id'])): ?><p><img src="/pos/logo" alt="<?= e('Logo actual') ?>"></p><?php endif; ?>
        <form method="post" action="/pos/logo" enctype="multipart/form-data" class="form-grid"><?= $token ?>
            <label><?= e('Imagen PNG o JPG, hasta 200 KB') ?><input type="file" name="logo" accept="image/png,image/jpeg" required></label>
            <button type="submit" class="btn-small"><?= e('Guardar logo') ?></button>
        </form>
        <?php if (pos_logo_has((int) $u['cliente_id'])): ?>
        <form method="post" action="/pos/logo" data-confirmar="<?= e('¿Quitar el logo de la tirilla?') ?>"><?= $token ?><input type="hidden" name="accion" value="quitar"><button type="submit" class="btn-small"><?= e('Quitar logo') ?></button></form>
        <?php endif; ?>
    </details>
    <?php endif; ?>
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
        <form method="post" action="/pos/vender" id="pos" class="pos-screen"<?= $restore ? ' data-restore' : '' ?> data-sources='<?= e(json_encode(POS_SOURCES, JSON_UNESCAPED_UNICODE)) ?>'><?= $token ?>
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
                <p><button type="button" id="borrar-venta" class="btn-small" aria-keyshortcuts="F7"><i class="fas fa-trash"></i> <?= e('Borrar venta (F7)') ?></button>
                    <label class="pos-paper"><?= e('Tirilla') ?> <select id="ancho"><option value="80"><?= e('80 mm') ?></option><option value="58"><?= e('58 mm') ?></option></select></label></p>
            </section>
            <aside class="pos-pay">
                <p class="pos-total"><?= e('Total') ?> <strong id="total">0</strong></p>
                <label><?= e('Cliente (vacío: consumidor final; obligatorio a crédito)') ?><input type="text" name="tercero" id="cliente" list="lista-cliente" maxlength="15" autocomplete="off" placeholder="<?= e('NIT o nombre') ?>"></label>
                <datalist id="lista-cliente"></datalist>
                <p id="cliente-nombre"></p>
                <label><?= e('Vendedor') ?>
                    <select name="vendedor"><option value=""><?= e('Sin vendedor') ?></option><?php foreach ($sellers as $s): ?><option value="<?= e($s['codigo']) ?>"><?= e($s['nombre']) ?></option><?php endforeach; ?></select>
                </label>
                <label><?= e('Venta') ?>
                    <select name="plazo" id="plazo"><option value=""><?= e('De contado') ?></option><?php foreach ($terms as $t): ?><option value="<?= e($t['codigo']) ?>"><?= e('Crédito ' . $t['nombre']) ?></option><?php endforeach; ?></select>
                </label>
                <div id="de-contado">
                    <div id="pagos"></div>
                    <button type="button" id="otro-pago" class="btn-small"><?= e('Agregar otra fuente de pago') ?></button>
                    <label><?= e('Efectivo recibido') ?><input type="number" name="recibido" id="recibido" class="pad-target" min="0" step="any"></label>
                    <p class="pos-change"><?= e('Cambio') ?> <strong id="cambio">0</strong></p>
                    <div class="pos-pad" id="teclado">
                        <?php foreach (['7', '8', '9', '4', '5', '6', '1', '2', '3', '0', '.', 'CE'] as $key): ?><button type="button" data-key="<?= e($key) ?>"><?= e($key) ?></button><?php endforeach; ?>
                    </div>
                </div>
                <button type="submit" class="btn-principal pos-charge" id="cobrar" aria-keyshortcuts="F9"><i class="fas fa-print"></i> <?= e('Cobrar e imprimir') ?></button>
            </aside>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
<link rel="stylesheet" href="/resources/pos.css">
<script src="/resources/pos.js"></script>
