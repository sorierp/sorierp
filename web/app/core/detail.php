<?php
// Generic detail: one record with its resolved names, every field filled and its child rows
// FILE: app/core/detail.php
$pk = $screen['pk'];
$vals = [];
foreach ($pk as $i => $_) {
    $vals[] = is_scalar($_GET["k$i"] ?? '') ? (string) ($_GET["k$i"] ?? '') : '';
}

$sel = ["{$screen['alias']}.*"];
foreach ($screen['cols'] as $i => $c) {
    $sel[] = "{$c[1]} AS c$i";
}
$where = implode(' AND ', array_map(static fn($k) => "{$screen['alias']}.$k = ?", $pk));
$st = db_client()->prepare('SELECT ' . implode(', ', $sel) . " FROM {$screen['tablas']} WHERE $where LIMIT 1");
$st->execute($vals);
$row = $st->fetch();
if (!$row) {
    fail(404, 'No encontrado');
}

$title = preg_replace_callback('/\{(\w+)\}/', static fn($m) => trim((string) ($row[$m[1]] ?? '')), $screen['titulo']);
$all_rows = isset($_GET['todas_filas']);
$row_limit = setting('DETAIL_ROWS', 500);
$back_url = '/modulo/' . $module['id'];
$is_invoice = $module['id'] === 'facturas';
$page = $_GET['p'] ?? '';
$search = $_GET['q'] ?? '';
$state = $_GET['f'] ?? '';
$back_filters = [
    'p' => is_string($page) && ctype_digit($page) && (int) $page > 1 ? (int) $page : null,
    'q' => is_string($search) && $search !== '' ? $search : null,
    'f' => is_string($state) && isset($screen['filtro']['opciones_lista'][$state]) ? $state : null,
];
if ($is_invoice) {
    $sort = $_GET['orden'] ?? '';
    $direction = $_GET['dir'] ?? '';
    $size = $_GET['por'] ?? '';
    $from = $_GET['desde'] ?? '';
    $to = $_GET['hasta'] ?? '';
    $back_filters += [
        'desde' => is_string($from) && report_date($from) ? $from : null,
        'hasta' => is_string($to) && report_date($to) ? $to : null,
        'orden' => is_string($sort) && isset(invoice_list_order()[$sort]) ? $sort : null,
        'dir' => in_array($direction, ['asc', 'desc'], true) ? $direction : null,
        'por' => in_array($size, ['25', '50', '100'], true) ? $size : null,
    ];
    foreach (['tercero', 'forma', 'vendedor', 'min', 'max'] as $key) {
        $value = $_GET[$key] ?? '';
        if (is_string($value) && $value !== '' && (!in_array($key, ['min', 'max'], true) || is_numeric($value))) {
            $back_filters[$key] = $value;
        }
    }
}
$back_query = http_build_query($back_filters);
if ($back_query !== '') {
    $back_url .= '?' . $back_query;
}
$purchase = $module['id'] === 'compras' ? purchase_doc(db_client(), $vals[0], $vals[2], $vals[3], $vals[1]) : null;
$purchase_actions = $module['id'] !== 'compras' || $purchase !== null;
$cancel_cfg = $purchase_actions ? ($screen['anular_cfg'] ?? null) : null;
$cancelled = $cancel_cfg !== null && trim((string) ($row[$cancel_cfg['campo']] ?? '')) === ($cancel_cfg['valor'] ?? 'S');
$can_cancel = $cancel_cfg !== null && !$cancelled && perm($module['id'], 'anular');
$render_cancel = static function () use ($cancel_cfg, $pk, $vals, $is_invoice, $title): void { ?>
    <?php if ($is_invoice): ?>
        <button type="button" class="btn-small btn-danger" data-open-dialog="invoice-cancel"><?= e($cancel_cfg['texto']) ?></button>
        <dialog id="invoice-cancel" aria-labelledby="invoice-cancel-title" aria-describedby="invoice-cancel-effect">
            <h3 id="invoice-cancel-title"><?= e('Anular ' . $title) ?></h3>
            <p id="invoice-cancel-effect"><?= e($cancel_cfg['confirmar']) ?></p>
    <?php endif; ?>
    <form method="post" action="<?= e($cancel_cfg['ruta']) ?>"<?= $is_invoice ? '' : ' data-confirmar="' . e($title . '. ' . $cancel_cfg['confirmar']) . '"' ?>>
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <?php foreach ($pk as $i => $_): ?>
            <input type="hidden" name="k<?= $i ?>" value="<?= e($vals[$i]) ?>">
        <?php endforeach; ?>
        <?php if ($is_invoice): ?><button type="button" class="btn-small" data-close-dialog autofocus><?= e('Volver') ?></button><?php endif; ?>
        <button type="submit" class="btn-small<?= $is_invoice ? ' btn-danger' : '' ?>"><i class="fas fa-ban"></i> <?= e($is_invoice ? 'Anular ' . ($vals[1] ?? '') . '-' . ($vals[2] ?? '') : $cancel_cfg['texto']) ?></button>
    </form>
    <?php if ($is_invoice): ?></dialog><?php endif; ?>
<?php };
?>
<div class="area-content">
    <a class="btn-small" href="<?= e($back_url) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($title) ?></h2>

    <?php if ($cancel_cfg): ?>
        <?php if ($cancelled): ?>
            <p class="notice"><i class="fas fa-ban"></i> <?= e($cancel_cfg['anulado']) ?></p>
        <?php else: ?>
            <?php if ($can_cancel && !$is_invoice): $render_cancel(); endif; ?>
            <?php $due = !empty($cancel_cfg['recibir']) ? payment_invoice(db_client(), $vals[0], $vals[1], $vals[2]) : null;
            if ($due && $due['credito'] === 'S' && round($due['balance'], 2) > 0 && perm('cobros', 'grabar')): ?>
                <p><a class="btn-small" href="<?= e($cancel_cfg['recibir']['ruta'] . '?' . http_build_query(['p' => $vals[1] ?? '', 'n' => $vals[2] ?? ''])) ?>"><i class="fas fa-hand-holding-dollar"></i> <?= e($cancel_cfg['recibir']['texto']) ?></a></p>
            <?php endif; ?>
            <?php if (!empty($cancel_cfg['devolucion_cfg']) && perm($module['id'], 'grabar')): ?>
                <p><a class="btn-small" href="<?= e($cancel_cfg['devolucion_cfg']['ruta'] . '?' . http_build_query(['p' => $vals[1] ?? '', 'n' => $vals[2] ?? ''])) ?>"><i class="fas fa-rotate-left"></i> <?= e($cancel_cfg['devolucion_cfg']['texto']) ?></a></p>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($module['id'] === 'cotizaciones' && perm('cotizaciones', 'borrar')): ?>
        <form method="post" action="/modulo/cotizaciones/eliminar" data-confirmar="<?= e('¿Borrar definitivamente esta cotización y sus líneas?') ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <?php for ($i = 1; $i <= 3; $i++): ?>
                <input type="hidden" name="k<?= $i ?>" value="<?= e($vals[$i]) ?>">
            <?php endfor; ?>
            <button type="submit" class="btn-small"><?= e('Borrar cotización') ?></button>
        </form>
    <?php endif; ?>

    <?php $send_cfg = $screen['enviar_cfg'] ?? null;
    if ($send_cfg) { require_once __DIR__ . '/../../connectors/contract.php'; require_once __DIR__ . '/../../connectors/send.php'; }
    $missing_cufe = $is_invoice && trim((string) ($row['T604CUFE'] ?? '')) === '';
    $imported = $is_invoice && trim((string) ($row['T604Digita'] ?? '')) === 'AGIL';
    $connector_available = $send_cfg && connector_enabled();
    $last_send_error = $send_cfg && $missing_cufe && !$imported && !$cancelled
        ? connector_invoice_error(db_client(), $vals[0], $vals[1], $vals[2]) : null;
    if ($missing_cufe):
        $cufe_status = match (true) {
            $imported => 'Importada de Ágil sin CUFE. SORI no la vuelve a enviar.',
            $cancelled => 'La factura está anulada y no se puede enviar.',
            !$connector_available => 'El envío electrónico no está habilitado.',
            default => 'SORI aún no tiene un CUFE para esta factura.',
        };
    ?>
        <p class="notice"><?= e('Sin CUFE. ' . $cufe_status) ?></p>
        <?php if ($last_send_error !== null): ?>
            <p class="error"><?= e('Último error de envío: ' . $last_send_error) ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($connector_available && perm($module['id'], 'grabar') && $missing_cufe && !$imported && !$cancelled): ?>
        <form method="post" action="<?= e($send_cfg['ruta']) ?>" data-confirmar="<?= e('¿Enviar esta factura al proveedor de factura electrónica? Una vez enviada no se puede anular.') ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <?php foreach ($pk as $i => $_): ?>
                <input type="hidden" name="k<?= $i ?>" value="<?= e($vals[$i]) ?>">
            <?php endforeach; ?>
            <button type="submit" class="btn-small"><i class="fas fa-paper-plane"></i> <?= e($last_send_error === null ? $send_cfg['texto'] : 'Reintentar envío electrónico') ?></button>
        </form>
    <?php endif; ?>

    <?php $print_link = $screen['imprimir'] ?? null; if ($print_link): ?>
        <?php $print_shortcut = perm($module['id'], 'imprimir')
            && (($row['T604Impresa'] ?? 'N') !== 'S' || perm($module['id'], 'reimprimir')); ?>
        <p><a class="btn-small"<?= $print_shortcut ? ' aria-keyshortcuts="F8"' : '' ?> href="<?= e($print_link['ruta'] . '?' . http_build_query(['k0' => $vals[0] ?? '', 'k1' => $vals[1] ?? '', 'k2' => $vals[2] ?? ''])) ?>"><i class="fas fa-print"></i> <?= e($print_link['texto']) ?></a></p>
    <?php endif; ?>

    <?php $edit_link = $screen['editar_cfg'] ?? null; if ($edit_link && perm($module['id'], 'grabar')
        && !($module['id'] === 'ordenes_trabajo' && svcorder_closed($row))): ?>
        <p><a class="btn-small" href="<?= e($edit_link['ruta'] . '?' . http_build_query(array_combine(array_map(static fn($i) => "k$i", array_keys($pk)), array_map(static fn($i) => $vals[$i] ?? '', array_keys($pk))))) ?>"><i class="fas fa-pen"></i> <?= e($edit_link['texto']) ?></a></p>
    <?php endif; ?>

    <?php $recipe_link = $screen['receta_cfg'] ?? null; if ($recipe_link && perm($module['id'], 'grabar')): ?>
        <p><a class="btn-small" href="<?= e($recipe_link['ruta'] . '?k1=' . rawurlencode((string) ($vals[1] ?? ''))) ?>"><i class="fas fa-list-check"></i> <?= e($recipe_link['texto']) ?></a></p>
    <?php endif; ?>

    <?php if ($module['id'] === 'recaudos' && perm('contabilidad')):
        $entry_keys = [$row['T132CodEmpresa'], $row['T132Agno'], $row['T132Prefijo'], $row['T132Numero']];
        $entry = db_client()->prepare("SELECT 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ?
            AND T104CodTipoDoc = ? AND T104NumeroDoc = ? AND T104Aplicacion = 'RECAUDO'");
        $entry->execute($entry_keys);
        if ($entry->fetchColumn()): ?>
            <p><a class="btn-small" href="/modulo/contabilidad/ver?<?= e(http_build_query(array_combine(['k0', 'k1', 'k2', 'k3'], $entry_keys))) ?>">Ver asiento del recaudo</a></p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($module['id'] === 'solicitudes'):
        $request_suppliers = price_request_suppliers($row);
        if (price_request_has_link($row)): ?>
            <?php
            $purchase_type = field($row['T693TipoTransaccion'] ?? '');
            $purchase_number = field($row['T693NumEntrada'] ?? '');
            $purchase_label = 'Compra vinculada ' . $purchase_type . '-' . $purchase_number;
            $linked_purchase = perm('compras') ? price_request_linked_purchase(db_client(), $row) : null;
            ?>
            <?php if ($linked_purchase): ?>
                <p><a href="/modulo/compras/ver?<?= e(http_build_query(['k0' => $row['T693CodEmpresa'],
                    'k1' => $linked_purchase['anio'], 'k2' => $purchase_type, 'k3' => $purchase_number])) ?>"><?= e($purchase_label) ?></a>
                    <?php if ($linked_purchase['anulada'] === 'S'): ?><span class="dim">Anulada</span><?php endif; ?></p>
            <?php else: ?>
                <p><?= e($purchase_label) ?></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($request_suppliers && perm('compras', 'grabar') && !price_request_linked(db_client(), $row)): ?>
            <form method="get" action="/modulo/compras/nuevo">
                <input type="hidden" name="solicitud" value="<?= e($row['T693NumeroDoc']) ?>">
                <input type="hidden" name="anio" value="<?= e($row['T693Agno']) ?>">
                <label>Proveedor para la compra
                    <select name="opcion">
                        <?php foreach ($request_suppliers as $slot => $supplier): ?>
                            <option value="<?= $slot ?>"><?= e($supplier) ?><?= $slot === 0 ? ' (principal)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="btn-small">Preparar compra</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (($screen['facturar_orden'] ?? false) && perm('facturas', 'grabar') && trim((string) ($row['T646Anular'] ?? '')) !== 'S'
        && trim((string) ($row['T646NumFactura'] ?? '')) === '' && ($row['T646Facturar'] ?? '') === 'S' && ($row['T646InformeEntregado'] ?? '') === 'S'): ?>
        <p><a class="btn-small" href="/modulo/facturas/nuevo?orden=<?= e(rawurlencode((string) $vals[1])) ?>"><i class="fas fa-file-invoice"></i> <?= e('Facturar esta orden') ?></a></p>
    <?php endif; ?>

    <?php if (($screen['remision_acciones'] ?? false) && ($row['Anulada'] ?? '') !== 'S'
        && array_filter(remission_read(db_client(), $vals[0], $vals[1])['lineas'] ?? [], static fn($l) => remission_open_qty($l) > 0)): ?>
        <?php if (perm('facturas', 'grabar')): ?>
            <p><a class="btn-small" href="/modulo/facturas/nuevo?remision=<?= e(rawurlencode((string) $vals[1])) ?>"><i class="fas fa-file-invoice"></i> <?= e('Facturar esta remisión') ?></a></p>
        <?php endif; ?>
        <?php if (perm('remisiones', 'grabar')): ?>
            <p><a class="btn-small" href="/modulo/remisiones/devolucion?k1=<?= e(rawurlencode((string) $vals[1])) ?>"><i class="fas fa-rotate-left"></i> <?= e('Devolver mercancía') ?></a></p>
        <?php endif; ?>
    <?php endif; ?>

    <?php $quote_billed = $module['id'] === 'cotizaciones' ? quote_invoice(db_client(), trim((string) $vals[1]), trim((string) $vals[2])) : null; ?>
    <?php if ($quote_billed !== null): ?>
        <p><strong><?= e('Facturada en ' . trim($quote_billed['prefijo']) . '-' . trim($quote_billed['numero'])) ?></strong></p>
    <?php elseif ($module['id'] === 'cotizaciones' && perm('facturas', 'grabar') && trim((string) ($row['T638Cancelado'] ?? '')) !== 'S'): ?>
        <p><a class="btn-small" href="/modulo/facturas/nuevo?cotizacion=<?= e(rawurlencode((string) $vals[1] . '-' . (string) $vals[2])) ?>"><i class="fas fa-file-invoice"></i> <?= e('Facturar esta cotización') ?></a></p>
    <?php endif; ?>

    <?php $delete_cfg = $screen['eliminar_cfg'] ?? null; if ($delete_cfg && perm($module['id'], 'borrar')): ?>
        <form method="post" action="<?= e($delete_cfg['ruta']) ?>" data-confirmar="<?= e($delete_cfg['confirmar']) ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <?php foreach (array_keys($pk) as $i): ?>
                <input type="hidden" name="k<?= (int) $i ?>" value="<?= e($vals[$i] ?? '') ?>">
            <?php endforeach; ?>
            <button type="submit" class="btn-small"><i class="fas fa-trash"></i> <?= e($delete_cfg['texto']) ?></button>
        </form>
    <?php endif; ?>

    <?php $return_link = $screen['devolucion_cfg'] ?? null; if ($purchase_actions && !$cancelled && $return_link && perm($module['id'], 'grabar')): ?>
        <p><a class="btn-small" href="<?= e($return_link['ruta'] . '?' . http_build_query(['anio' => $vals[1] ?? '', 't' => $vals[2] ?? '', 'n' => $vals[3] ?? ''])) ?>"><i class="fas fa-rotate-left"></i> <?= e($return_link['texto']) ?></a></p>
    <?php endif; ?>

    <?php $payment_cfg = $screen['pago'] ?? null; if ($purchase_actions && !$cancelled && $payment_cfg && perm('pagos', 'grabar')
        && $purchase['credito'] === 'S' && round(purchase_balance(db_client(), $vals[0], $purchase)['balance'] ?? 0.0, 2) > 0): ?>
        <p><a class="btn-small" href="<?= e($payment_cfg['ruta'] . '?' . http_build_query(['y' => $vals[1] ?? '', 't' => $vals[2] ?? '', 'n' => $vals[3] ?? ''])) ?>"><i class="fas fa-hand-holding-dollar"></i> <?= e($payment_cfg['texto']) ?></a></p>
    <?php endif; ?>

    <div class="table-wrap">
    <table class="content-table kv">
        <?php foreach ($screen['cols'] as $i => $c): ?>
            <tr><th><?= e($c[0]) ?></th><td><?= e(value_format($row["c$i"], $c[2] ?? 'texto')) ?></td></tr>
        <?php endforeach; ?>
    </table>
    </div>

    <?php
    // A field that stores a list of codes is shown as a table, with a description when known
    $price_list = $screen['lista_precios'] ?? null;
    if ($price_list):
        $codes = array_values(array_filter(array_map('trim', explode($price_list['separator'], (string) ($row[$price_list['campo']] ?? ''))), 'strlen'));
    ?>
    <h3><?= e($price_list['titulo']) ?> <span class="dim">(<?= count($codes) ?>)</span></h3>
    <?php if (!empty($price_list['nota'])): ?><p class="dim"><?= e($price_list['nota']) ?></p><?php endif; ?>
    <div class="table-wrap">
    <table class="content-table">
        <thead><tr><th>#</th><th><?= e('Código') ?></th><th><?= e('Descripción') ?></th></tr></thead>
        <tbody>
        <?php foreach ($codes as $i => $item_code): ?>
            <tr><td class="num"><?= $i + 1 ?></td><td><?= e($item_code) ?></td><td><?= e($price_list['nombres'][$item_code] ?? '') ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>

    <?php foreach ($screen['hijos'] ?? [] as $h):
        $cond = [];
        $args = [];
        foreach ($h['donde'] as $child_col => $pc) {
            $cond[] = "$child_col = ?";
            $args[] = (string) ($row[$pc] ?? '');
        }
        $child_select = [];
        foreach ($h['cols'] as $i => $c) {
            $child_select[] = "{$c[1]} AS c$i";
        }
        $st = db_client()->prepare('SELECT ' . implode(', ', $child_select) . " FROM {$h['tablas']} WHERE " . implode(' AND ', $cond)
            . " ORDER BY {$h['orden']} LIMIT $row_limit");
        $st->execute($args);
        $child_rows = $st->fetchAll();
    ?>
    <h3><?= e($h['titulo']) ?> <span class="dim">(<?= count($child_rows) ?><?= count($child_rows) === $row_limit ? ', ' . str_replace('{n}', (string) $row_limit, 'primeros {n}') : '' ?>)</span></h3>
    <div class="table-wrap">
    <table class="content-table">
        <thead><tr><?php foreach ($h['cols'] as $c): ?><th><?= e($c[0]) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($child_rows as $r): ?>
            <tr>
            <?php foreach ($h['cols'] as $i => $c): $type = $c[2] ?? 'texto'; ?>
                <td<?= $type === 'dinero' ? ' class="num"' : '' ?>><?= e(value_format($r["c$i"], $type)) ?></td>
            <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        <?php if (!$child_rows): ?>
            <tr><td colspan="<?= count($h['cols']) ?>"><?= e('Sin registros.') ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    <?php endforeach; ?>

    <?php if ($resolution !== null):
        $current = field($resolution['actual'] ?? '');
        $st = db_client()->prepare('SELECT T704Resolucion FROM T704RANGOFACTURA WHERE T704CodPrefijo = ? ORDER BY ' . date_sql('T704FechaIni') . ' DESC');
        $st->execute([$vals[0]]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $number): ?>
            <a class="btn-small" href="?<?= e(http_build_query(['k0' => $vals[0], 'r' => $number])) ?>#resolucion"><i class="fas fa-pen"></i> <?= e('Corregir ' . trim((string) $number)) ?></a>
        <?php endforeach; ?>
        <h3 id="resolucion"><?= e($current === '' ? 'Registrar o renovar la resolución' : 'Corregir la resolución ' . $current) ?></h3>
        <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <form method="post" action="/modulo/resoluciones/ver?<?= e(http_build_query(['k0' => $vals[0]] + ($current === '' ? [] : ['r' => $current]))) ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="actual" value="<?= e($current) ?>">
            <div class="form-grid">
            <?php foreach (['T704Resolucion' => ['Número de la resolución', 100], 'T704FechaIni' => ['Desde (dd/mm/aaaa)', 10], 'T704FechaFin' => ['Hasta (dd/mm/aaaa)', 10],
                'T704NumeroIni' => ['Número inicial', 10], 'T704NumeroFin' => ['Número final', 10], 'T704Avisar' => ['Avisar cuando queden', 10],
                'T704Observacion' => ['Observación', 255]] as $name => [$label, $max]): ?>
                <label><?= e($label) ?>
                    <input type="text" name="<?= e($name) ?>" value="<?= e(field($resolution[$name] ?? '')) ?>" maxlength="<?= $max ?>"<?= in_array($name, ['T704Avisar', 'T704Observacion'], true) ? '' : ' required' ?>>
                </label>
            <?php endforeach; ?>
            </div>
            <button type="submit" class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar') ?></button>
            <?php if ($current !== ''): ?><a class="btn-small" href="?<?= e(http_build_query(['k0' => $vals[0]])) ?>#resolucion"><?= e('Registrar otra') ?></a><?php endif; ?>
        </form>
    <?php endif; ?>

    <?php
    // Fields not in the previous summary: those that are a simple column of the main table
    $shown = $price_list ? [$price_list['campo'] => true] : [];
    foreach ($screen['cols'] as $c) {
        if (preg_match('/^' . preg_quote($screen['alias'], '/') . '\.(\w+)$/', $c[1], $m)) {
            $shown[$m[1]] = true;
        }
    }
    $extra = [];
    $empty_rows = 0;
    foreach ($row as $col => $v) {
        if (preg_match('/^c\d+$/', $col) || isset($shown[$col])) {
            continue;
        }
        if (trim((string) $v) === '') {
            $empty_rows++;
            if (!$all_rows) {
                continue;
            }
        }
        $extra[$col] = (string) $v;
    }
    $base = $_GET;
    unset($base['todas_filas']);
    ?>
    <?php if ($extra): ?>
    <?php if ($is_invoice): ?>
        <details<?= $all_rows ? ' open' : '' ?>>
            <summary><?= e('Otros campos') ?></summary>
    <?php else: ?>
        <h3><?= e('Otros campos') ?></h3>
    <?php endif; ?>
        <?php if ($empty_rows): ?>
        <a class="btn-small" href="?<?= e(http_build_query($all_rows ? $base : $base + ['todas_filas' => 1])) ?>"><?= e($all_rows ? 'Ocultar vacíos' : 'Mostrar vacíos') ?></a>
        <?php endif; ?>
    <div class="table-wrap">
    <table class="content-table kv">
        <?php foreach ($extra as $col => $v):
            $label = $screen['otros_campos'][$col] ?? label($col);
            if (in_array($col, $screen['estados_si_no'] ?? [], true)) {
                $v = match (trim($v)) {
                    'S' => 'Sí',
                    'N' => 'No',
                    default => $v,
                };
            }
            ?>
            <tr><th scope="row"><?= e($label) ?></th><td><?= e($v) ?></td></tr>
        <?php endforeach; ?>
    </table>
    </div>
    <?php if ($is_invoice): ?></details><?php endif; ?>
    <?php endif; ?>
    <?php if ($is_invoice && $can_cancel): ?>
        <?php $render_cancel(); ?>
    <?php endif; ?>
</div>
