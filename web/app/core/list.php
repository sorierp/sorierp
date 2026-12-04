<?php
// Generic list: search and pages over the main table of a module
// FILE: app/core/list.php
$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['p'] ?? 1));
$per = 50;
$off = ($page - 1) * $per;
$pk = $screen['pk'] ?? [];

$conditions = [];
$args = [];
if ($q !== '' && $screen['busqueda']) {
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
$where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

$st = db_client()->prepare("SELECT COUNT(*) FROM {$screen['tablas']} $where");
$st->execute($args);
$total = (int) $st->fetchColumn();
$pages = max(1, (int) ceil($total / $per));

$sel = [];
foreach ($screen['cols'] as $i => $c) {
    $sel[] = "{$c[1]} AS c$i";
}
foreach ($pk as $i => $k) {
    $sel[] = "{$screen['alias']}.$k AS k$i";
}
$st = db_client()->prepare('SELECT ' . implode(', ', $sel) . " FROM {$screen['tablas']} $where ORDER BY {$screen['orden']} LIMIT $per OFFSET $off");
$st->execute($args);
$rows = $st->fetchAll();
$qs = ($q === '' ? '' : '&q=' . urlencode($q)) . ($f === '' ? '' : '&f=' . urlencode($f));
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
        <select name="f">
            <option value=""><?= e('Todos') ?></option>
            <?php foreach ($filter['opciones_lista'] as $value => $op): ?>
                <option value="<?= e((string) $value) ?>"<?= (string) $value === $f ? ' selected' : '' ?>><?= e($op[0]) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="<?= e('Filtrar esta lista') ?>" maxlength="60">
        <button type="submit" class="btn-small"><?= e('Buscar') ?></button>
    </form>
    <?php endif; ?>

    <div class="table-wrap">
    <table class="content-table">
        <thead>
            <tr>
                <?php foreach ($screen['cols'] as $c): ?>
                    <th><?= e($c[0]) ?></th>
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
        <?php if ($page > 1): ?> <a class="btn-small" href="?p=<?= $page - 1 . e($qs) ?>"><?= e('‹ Anterior') ?></a><?php endif; ?>
        <?php if ($page < $pages): ?> <a class="btn-small" href="?p=<?= $page + 1 . e($qs) ?>"><?= e('Siguiente ›') ?></a><?php endif; ?>
    </p>
</div>
