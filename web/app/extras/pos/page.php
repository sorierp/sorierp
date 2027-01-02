<?php
// POS screen: setup, open a shift, sell by barcode, and close the shift with the cash count.
// FILE: app/extras/pos/page.php
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
?>
<div class="area-content">
    <p><a class="btn-small" href="/"><?= e('Principal') ?></a></p>
    <h2><i class="fas fa-cash-register"></i> <?= e('Punto de Venta') ?></h2>
    <?php $setup_form = static function () use ($token, $prefixes, $config): void { ?>
        <form method="post" action="/pos/config" class="form-grid"><?= $token ?>
            <label><?= e('Prefijo') ?>
                <select name="prefijo"><?php foreach ($prefixes as $p): ?><option value="<?= e($p['codigo']) ?>"<?= $p['codigo'] === ($config['prefijo'] ?? '') ? ' selected' : '' ?>><?= e($p['codigo'] . ' ' . $p['nombre']) ?></option><?php endforeach; ?></select>
            </label>
            <label><?= e('NIT del consumidor final') ?><input type="text" name="tercero" maxlength="15" value="<?= e($config['tercero'] ?? POS_FINAL_CONSUMER) ?>"></label>
            <button type="submit" class="btn-principal"><?= e('Guardar') ?></button>
        </form>
    <?php }; ?>
    <?php if (is_admin() && $config !== null): ?>
    <details class="pos-logo">
        <summary><?= e('Prefijo de ventas: ' . $config['prefijo']) ?></summary>
        <?php $setup_form(); ?>
        <details class="pos-logo">
            <summary><?= e('Propina voluntaria: ' . ($tip_account === '' ? 'apagada' : 'activa')) ?></summary>
            <form method="post" action="/pos/propina" class="form-grid"><?= $token ?>
                <label><?= e('Cuenta de pasivo donde queda la propina') ?>
                    <select name="cuenta"><option value=""><?= e('Sin propina') ?></option><?php foreach ($tip_accounts as $a): ?><option value="<?= e($a['codigo']) ?>"<?= $a['codigo'] === $tip_account ? ' selected' : '' ?>><?= e($a['codigo'] . ' ' . $a['nombre']) ?></option><?php endforeach; ?></select>
                </label>
                <button type="submit" class="btn-small"><?= e('Guardar propina') ?></button>
            </form>
        </details>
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
    </details>
    <?php endif; ?>
    <?php
    // The menu of this screen, by topic: the module permission it needs ('' for none), address, label and whether it opens apart, so the cart stays
    $today = date('Y-m-d');
    $report = static fn(string $kind): string => '/informes?' . http_build_query(['informe' => $kind, 'desde' => $today, 'hasta' => $today]);
    $counts = $closing || $counting;
    $selling = $config !== null && $shift !== null && !$counts;
    $button = static fn(bool $shown, string $needs, string $href, string $label, bool $apart = true): ?array
        => $shown && ($needs === '' || perm($needs, 'consultar')) ? [$href, $label, $apart] : null;
    $groups = array_filter(array_map('array_filter', [
        'Ventas' => [
            $button($selling, '', '/pos/apartados', 'Apartados'),
            $button($config !== null && perm('facturas', 'grabar'), '', '/modulo/facturas/devolucion?' . http_build_query(['p' => $config['prefijo'] ?? '']), 'Devolver una venta'),
            $button(true, 'facturas', '/modulo/facturas', 'Anular o reimprimir ventas'),
            $button(true, 'cobros', '/modulo/cobros', 'Cobros y abonos'),
        ],
        'Caja' => [
            $button($selling, '', '/pos/vales', 'Vales'),
            $button($selling, '', '/modulo/pos?arqueo=1', 'Arqueo'),
            $button($selling, '', '/pos/corte', 'Corte X'),
            $button($config !== null && !$counts, '', '/pos/cierres', 'Cierres anteriores'),
            $button($selling, '', '/modulo/pos?cerrar=1', 'Cerrar turno', false),
        ],
        'Informes' => [
            $button(true, 'informes', $report('ventas_forma_pago'), 'Ventas por forma de pago'),
            $button(true, 'informes', $report('cierre_caja'), 'Cierre de caja'),
        ],
        'Listas' => [
            $button(true, 'terceros', '/modulo/terceros', 'Clientes'),
            $button(true, 'productos', '/modulo/productos', 'Productos'),
            $button($selling, '', '/pos/categorias', 'Categorías', false),
            $button(true, 'vendedores', '/modulo/vendedores', 'Vendedores'),
        ],
    ]));
    ?>
    <?php if ($selling): ?>
    <p class="pos-shift"><strong><?= e('Turno ' . $shift['Numero'] . ' · ventas: ' . $totals['ventas'] . ' · total: ' . num_format($totals['total'], 2)) ?></strong></p>
    <?php endif; ?>
    <nav class="pos-menu" aria-label="<?= e('Funciones del punto de venta') ?>">
        <?php foreach ($groups as $topic => $items): ?>
        <details><summary><?= e($topic) ?></summary><div><?php foreach ($items as [$href, $label, $apart]): ?><a href="<?= e($href) ?>"<?= $apart ? ' target="_blank"' : '' ?>><?= e($label) ?></a><?php endforeach; ?></div></details>
        <?php endforeach; ?>
    </nav>
    <?php if ($config === null): ?>
        <p><?= e('Antes de vender, indique el prefijo de las ventas del POS y el tercero que recibe las ventas. Por defecto es el consumidor final.') ?></p>
        <?php if ($writes): ?>
        <?php $setup_form(); ?>
        <?php endif; ?>
    <?php elseif ($shift === null): ?>
        <?php if ($writes): ?>
        <form method="post" action="/pos/abrir" class="form-grid"><?= $token ?>
            <input type="hidden" name="solicitud" value="<?= e(charge_request_token()) ?>">
            <label><?= e('Base inicial en el cajón') ?><input type="number" name="base" min="0" step="any" value="0" autofocus></label>
            <button type="submit" class="btn-principal"><?= e('Abrir turno') ?></button>
        </form>
        <?php endif; ?>
    <?php elseif ($closing || $counting): ?>
        <h3><?= e(($closing ? 'Cierre del turno ' : 'Arqueo del turno ') . $shift['Numero']) ?></h3>
        <p><strong><?= e('Efectivo esperado (base + ventas en efectivo + propinas en efectivo + abonos de apartados + entradas − salidas − devoluciones en efectivo)') ?>:</strong> <?= e(num_format($expected, 2)) ?></p>
        <form method="post" action="<?= $closing ? '/pos/cerrar' : '/pos/arqueo' ?>" class="form-grid"><?= $token ?>
            <input type="hidden" name="turno" value="<?= e($shift['Numero']) ?>">
            <?php if (!$closing): ?><input type="hidden" name="solicitud" value="<?= e(charge_request_token()) ?>"><?php endif; ?>
            <?php foreach (POS_DENOMINATIONS as $d): ?>
                <label><?= e('$ ' . num_format((float) $d, 0)) ?><input type="number" name="conteo[<?= e((string) $d) ?>]" min="0" step="1" placeholder="0"></label>
            <?php endforeach; ?>
            <?php if (!$closing): ?><label><?= e('Nota (opcional)') ?><input type="text" name="nota" maxlength="100"></label><?php endif; ?>
            <?php if ($writes): ?><button type="submit" class="btn-principal"><?= e($closing ? 'Cerrar turno e imprimir acta' : 'Guardar arqueo e imprimir') ?></button><?php endif; ?>
        </form>
        <a class="btn-small" href="/modulo/pos"><?= e('Volver a vender') ?></a>
    <?php else: ?>
        <?php if ($writes): ?>
        <form method="post" action="/pos/vender" id="pos" class="pos-screen"<?= $restore ? ' data-restore' : '' ?> data-sources='<?= e(json_encode(POS_SOURCES, JSON_UNESCAPED_UNICODE)) ?>' data-lists="<?= e(json_encode($lists)) ?>" data-list="<?= e($default_list) ?>" data-till="<?= e((string) $u['cliente_id']) ?>"><?= $token ?>
            <input type="hidden" name="solicitud" value="<?= e(bin2hex(random_bytes(16))) ?>">
            <section class="pos-sale">
                <div class="pos-cats" id="categorias">
                    <button type="button" class="btn-small on" data-cat=""><?= e('Todas') ?></button>
                    <?php foreach ($categories as $c): ?><button type="button" class="btn-small" data-cat="<?= e($c['Codigo']) ?>"><?= e($c['Nombre']) ?></button><?php endforeach; ?>
                </div>
                <?php if ($tables): ?>
                <p class="pos-table">
                    <label><?= e('Mesa') ?> <select id="mesa-elegida"><option value=""><?= e('Sin mesa') ?></option><?php foreach ($tables as $key => $t): ?><option value="<?= e($key) ?>"><?= e($t['nombre'] . ($t['ocupada'] ? ' · con pedido' : '')) ?></option><?php endforeach; ?></select></label>
                    <button type="button" class="btn-small" id="mesa-guardar" disabled><?= e('Guardar pedido') ?></button>
                    <button type="button" class="btn-small" id="mesa-cocina" disabled><?= e('Guardar y enviar a cocina') ?></button>
                    <button type="button" class="btn-small" id="mesa-cuenta" disabled><?= e('Cuenta previa') ?></button>
                </p>
                <input type="hidden" name="mesa" id="mesa"><input type="hidden" name="mesa_version" id="mesa-version">
                <?php endif; ?>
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
                    <button type="button" id="en-espera" class="btn-small"><?= e('Poner en espera') ?></button>
                    <label class="pos-paper"><?= e('Tirilla') ?> <select id="ancho"><option value="80"><?= e('80 mm') ?></option><option value="58"><?= e('58 mm') ?></option></select></label></p>
                <div id="esperas" hidden>
                    <p><strong><?= e('Ventas en espera (quedan en este equipo)') ?></strong></p>
                    <ul class="pos-suggest"></ul>
                </div>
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
                    <?php if ($vouchers): ?>
                    <details class="pos-bonus" id="con-bono">
                        <summary><?= e('Pagar con bono') ?></summary>
                        <label><?= e('Número de bono') ?><input type="text" name="bono" id="bono" inputmode="numeric" maxlength="5" autocomplete="off"></label>
                        <label><?= e('Valor del bono') ?><input type="number" name="valor_bono" id="valor-bono" class="pad-target" min="0" step="any"></label>
                    </details>
                    <?php endif; ?>
                    <?php if ($tip_account !== ''): ?>
                    <label><?= e('Propina voluntaria') ?><input type="number" name="propina" id="propina" class="pad-target" min="0" step="any"></label>
                    <p><button type="button" class="btn-small" id="propina-diez"><?= e('Sugerir 10 %') ?></button>
                        <label><?= e('Se paga con') ?> <select name="propina_fuente" id="propina-fuente"><?php foreach (POS_SOURCES as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label></p>
                    <?php endif; ?>
                    <label><?= e('Efectivo recibido') ?><input type="number" name="recibido" id="recibido" class="pad-target" min="0" step="any"></label>
                    <p class="pos-change"><?= e('Cambio') ?> <strong id="cambio">0</strong></p>
                    <div class="pos-pad" id="teclado">
                        <?php foreach (['7', '8', '9', '4', '5', '6', '1', '2', '3', '0', '.', 'CE'] as $key): ?><button type="button" data-key="<?= e($key) ?>"><?= e($key) ?></button><?php endforeach; ?>
                    </div>
                </div>
                <details class="pos-bonus" id="apartar">
                    <summary><?= e('Apartar (el cliente paga por partes)') ?></summary>
                    <label><?= e('Abono de hoy') ?><input type="number" name="abono" id="abono" class="pad-target" min="0" step="any"></label>
                    <label><?= e('Fuente del abono') ?>
                        <select name="abono_fuente" id="abono-fuente"><?php foreach (POS_SOURCES as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
                    </label>
                    <button type="submit" class="btn-small" id="guardar-apartado" formaction="/pos/apartar" formnovalidate><?= e('Apartar e imprimir recibo') ?></button>
                </details>
                <button type="submit" class="btn-principal pos-charge" id="cobrar" aria-keyshortcuts="F9"><i class="fas fa-print"></i> <?= e('Cobrar e imprimir') ?></button>
            </aside>
        </form>
        <?php if ($tables): ?>
        <form method="post" action="/pos/mesa" id="mesa-form" hidden><?= $token ?><input name="mesa"><input name="version"><input name="lineas"><input name="tercero"><input name="vendedor"><input name="accion"></form>
        <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
<link rel="stylesheet" href="/resources/pos.css?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/pos.css') ?>">
<script src="/resources/pos.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/pos.js') ?>"></script>
