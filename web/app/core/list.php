<?php
// Generic list: search and pages over the main table of a module
// FILE: app/core/list.php
$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['p'] ?? 1));
$is_invoice = $module['id'] === 'facturas';
$sort_options = $is_invoice ? invoice_list_order() : [];
$sort_columns = [1 => 'numero', 2 => 'fecha', 3 => 'tercero', 5 => 'total'];
$sort = $_GET['orden'] ?? '';
$sort = is_string($sort) && isset($sort_options[$sort]) ? $sort : 'fecha';
$direction = ($_GET['dir'] ?? '') === 'asc' ? 'asc' : 'desc';
$per = 50;
if ($is_invoice) {
    $size = $_GET['por'] ?? $_SESSION['facturas_por_pagina'] ?? '50';
    if (is_string($size) && in_array($size, ['25', '50', '100'], true)) {
        $per = (int) $size;
        $_SESSION['facturas_por_pagina'] = $size;
    }
}
$order = $screen['orden'];
if ($is_invoice) {
    $order = $sort_options[$sort] . ' ' . strtoupper($direction)
        . ', ' . $screen['orden'] . ', f.T604CodEmpresa, f.T604Prefijo, f.T604NumFactura';
}
$pk = $screen['pk'] ?? [];

$conditions = [];
$args = [];
if ($is_invoice && preg_match('/^([a-z0-9]{1,5})-([0-9]{1,10})$/iD', $q, $invoice_reference)) {
    $conditions[] = 'f.T604Prefijo = ? AND f.T604NumFactura = ?';
    $args = [$invoice_reference[1], $invoice_reference[2]];
} elseif ($q !== '' && $screen['busqueda']) {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $conditions[] = '(' . implode(' OR ', array_map(static fn($e) => "$e LIKE ?", $screen['busqueda'])) . ')';
    $args = array_fill(0, count($screen['busqueda']), $like);
}
// Optional filter chosen from a fixed list; its SQL comes from the view definition
$filter = $screen['filtro'] ?? null;
$f = (string) ($_GET['f'] ?? '');
if ($filter && isset($filter['opciones_lista'][$f])) {
    $conditions[] = $filter['opciones_lista'][$f][1];
} else {
    $f = '';
}
$dates = [];
$date_error = false;
if ($is_invoice) {
    foreach (['desde' => '>=', 'hasta' => '<='] as $key => $operator) {
        $value = $_GET[$key] ?? '';
        if ($value === '') {
            continue;
        }
        if (!is_string($value) || !report_date($value)) {
            $date_error = true;
            continue;
        }
        $dates[$key] = $value;
        $conditions[] = $sort_options['fecha'] . " $operator ?";
        $args[] = $value;
    }
    $date_error = $date_error || (isset($dates['desde'], $dates['hasta']) && $dates['desde'] > $dates['hasta']);
    if ($date_error) {
        $conditions[] = '1 = 0';
    }
}
$where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

$st = db_client()->prepare("SELECT COUNT(*) FROM {$screen['tablas']} $where");
$st->execute($args);
$total = (int) $st->fetchColumn();
$pages = max(1, (int) ceil($total / $per));
$page = min($page, $pages);
$off = ($page - 1) * $per;

$sel = [];
foreach ($screen['cols'] as $i => $c) {
    $sel[] = "{$c[1]} AS c$i";
}
foreach ($pk as $i => $k) {
    $sel[] = "{$screen['alias']}.$k AS k$i";
}
$st = db_client()->prepare('SELECT ' . implode(', ', $sel) . " FROM {$screen['tablas']} $where ORDER BY $order LIMIT $per OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();
$filters = array_filter(['q' => $q, 'f' => $f], static fn(string $value): bool => $value !== '');
if ($is_invoice) {
    $filters += $dates + ['orden' => $sort, 'dir' => $direction, 'por' => $per];
}
$page_query = static fn(int $target): string => '?' . http_build_query(['p' => $target] + $filters);
?>
<div class="area-content">
    <a class="btn-small" href="/"><?= e('← Volver') ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($module['nombre']) ?></h2>
    <?php if (!empty($screen['enlaces'])): ?>
        <p><?php foreach ($screen['enlaces'] as $link): ?><a class="btn-small" href="<?= e($link[0]) ?>"><?= e($link[1]) ?></a> <?php endforeach; ?></p>
    <?php endif; ?>
    <?php if (!empty($screen['informe'])): ?>
        <p><a class="btn-small" href="<?= e($screen['informe'][0]) ?>"><?= e($screen['informe'][1]) ?></a></p>
    <?php endif; ?>
    <?php if ($module['id'] === 'conciliacion' && !perm('conciliacion', 'grabar')): ?>
        <p><a class="btn-small" href="/modulo/conciliacion/conciliar"><?= e('Consultar conciliación') ?></a></p>
    <?php endif; ?>
    <?php if (!empty($screen['nuevo']) && perm($module['id'], 'grabar')): ?>
        <p><a class="btn-principal" href="<?= e($screen['nuevo'][0]) ?>"><i class="fas fa-plus"></i> <?= e($screen['nuevo'][1]) ?></a></p>
    <?php endif; ?>
    <?php foreach ($screen['extra'] ?? [] as $action): if (perm($module['id'], 'grabar')): ?>
        <p><a class="btn-principal" href="<?= e($action[0]) ?>"><i class="fas fa-plus"></i> <?= e($action[1]) ?></a></p>
    <?php endif; endforeach; ?>
    <?php if (!empty($screen['periodos']) && perm($module['id'], 'grabar')): ?>
        <p><a class="btn-small" href="<?= e($screen['periodos'][0]) ?>"><?= e($screen['periodos'][1]) ?></a></p>
    <?php endif; ?>
    <?php if (!empty($screen['nota'])): ?>
        <p class="dim"><?= e($screen['nota']) ?></p>
    <?php endif; ?>

    <?php if ($screen['busqueda']): ?>
    <form class="search" method="get" action="/modulo/<?= e($module['id']) ?>">
        <?php if ($filter): ?>
        <select name="f"<?= $is_invoice ? ' aria-label="' . e('Estado de factura') . '"' : '' ?>>
            <option value=""><?= e('Todos') ?></option>
            <?php foreach ($filter['opciones_lista'] as $value => $op): ?>
                <option value="<?= e((string) $value) ?>"<?= (string) $value === $f ? ' selected' : '' ?>><?= e($op[0]) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <input type="text" name="q" data-suggest="/api/sugerir-lista?modulo=<?= e($module['id']) ?>" autocomplete="off" value="<?= e($q) ?>" placeholder="<?= e('Filtrar esta lista') ?>" maxlength="60">
    <script src="/resources/search_bar.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/search_bar.js') ?>"></script>
        <?php if ($is_invoice): ?>
            <label><?= e('Desde') ?> <input type="date" name="desde" value="<?= e($dates['desde'] ?? '') ?>"></label>
            <label><?= e('Hasta') ?> <input type="date" name="hasta" value="<?= e($dates['hasta'] ?? '') ?>"></label>
            <input type="hidden" name="orden" value="<?= e($sort) ?>">
            <input type="hidden" name="dir" value="<?= e($direction) ?>">
            <label><?= e('Registros por página') ?>
                <select name="por">
                    <?php foreach ([25, 50, 100] as $size): ?><option value="<?= $size ?>"<?= $size === $per ? ' selected' : '' ?>><?= $size ?></option><?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <button type="submit" class="btn-small"><?= e($is_invoice ? 'Aplicar' : 'Buscar') ?></button>
    </form>
    <?php endif; ?>
    <?php if ($date_error): ?><p class="error"><?= e('Período no válido.') ?></p><?php endif; ?>

    <div class="table-wrap">
    <table class="content-table">
        <thead>
            <tr>
                <?php foreach ($screen['cols'] as $i => $c):
                    $column_sort = $is_invoice ? ($sort_columns[$i] ?? '') : '';
                    $active_sort = $column_sort !== '' && $column_sort === $sort;
                    ?>
                    <th scope="col"<?= $active_sort ? ' aria-sort="' . ($direction === 'asc' ? 'ascending' : 'descending') . '"' : '' ?>>
                        <?php if ($column_sort !== ''):
                            $next_direction = $active_sort && $direction === 'asc' ? 'desc' : 'asc';
                            $sort_query = http_build_query(['orden' => $column_sort, 'dir' => $next_direction] + $filters);
                            ?>
                            <a href="?<?= e($sort_query) ?>"><?= e($c[0]) ?><?php if ($active_sort): ?> <span aria-hidden="true"><?= $direction === 'asc' ? '↑' : '↓' ?></span><?php endif; ?></a>
                        <?php else: ?>
                            <?= e($c[0]) ?>
                        <?php endif; ?>
                    </th>
                <?php endforeach; ?>
                <?php if ($pk): ?><th></th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <?php foreach ($screen['cols'] as $i => $c): $type = $c[2] ?? 'texto'; ?>
                    <td<?= $type === 'dinero' ? ' class="num"' : '' ?>><?= e(value_format($r["c$i"], $type)) ?></td>
                <?php endforeach; ?>
                <?php if ($pk):
                    $keys = [];
                    foreach ($pk as $i => $_) {
                        $keys["k$i"] = $r["k$i"];
                    }
                    if ($is_invoice) {
                        $keys += $filters;
                        if ($page > 1) {
                            $keys['p'] = $page;
                        }
                    } ?>
                    <td><a class="btn-small" href="/modulo/<?= e($module['id']) ?>/ver?<?= e(http_build_query($keys)) ?>"><?= e('Ver') ?></a></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?>
            <tr><td colspan="<?= count($screen['cols']) + ($pk ? 1 : 0) ?>"><?= e($q !== '' ? 'Sin resultados para «' . $q . '». Pruebe con otra palabra o borre la búsqueda.'
                : (!empty($screen['nuevo']) && perm($module['id'], 'grabar') ? 'Aún no hay registros. Use el botón de arriba para crear el primero.' : 'Aún no hay registros.')) ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>

    <p class="pager">
        <?= num_format($total) ?> <?= e('registros') ?> · <?= e('página') ?> <?= $page ?> <?= e('de') ?> <?= $pages ?>
        <?php if ($is_invoice && $page > 1): ?><a class="btn-small" href="<?= e($page_query(1)) ?>"><?= e('Primera') ?></a><?php endif; ?>
        <?php if ($page > 1): ?><a class="btn-small" href="<?= e($page_query($page - 1)) ?>"><?= e('‹ Anterior') ?></a><?php endif; ?>
        <?php if ($is_invoice && $pages > 1): ?>
            <?php for ($i = max(1, $page - 2); $i <= min($pages, $page + 2); $i++): ?>
                <?php if ($i === $page): ?><span aria-current="page"><?= $i ?></span>
                <?php else: ?><a class="btn-small" href="<?= e($page_query($i)) ?>" aria-label="<?= e('Página ' . $i) ?>"><?= $i ?></a><?php endif; ?>
            <?php endfor; ?>
        <?php endif; ?>
        <?php if ($page < $pages): ?><a class="btn-small" href="<?= e($page_query($page + 1)) ?>"><?= e('Siguiente ›') ?></a><?php endif; ?>
        <?php if ($is_invoice && $page < $pages): ?><a class="btn-small" href="<?= e($page_query($pages)) ?>"><?= e('Última') ?></a><?php endif; ?>
    </p>
    <?php if ($is_invoice && $pages > 1): ?>
    <form class="pager" method="get" action="/modulo/facturas">
        <?php foreach ($filters as $name => $value): ?>
            <input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
        <?php endforeach; ?>
        <label><?= e('Ir a página') ?> <input type="number" name="p" min="1" max="<?= $pages ?>" value="<?= $page ?>" required></label>
        <button type="submit" class="btn-small"><?= e('Ir') ?></button>
    </form>
    <?php endif; ?>
</div>
