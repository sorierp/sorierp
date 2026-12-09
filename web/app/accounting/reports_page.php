<?php
// Filters and results of the read-only reports.
// FILE: app/accounting/reports_page.php
?>
<div class="area-content">
    <a class="btn-small" href="/"><?= e('← Volver') ?></a>
    <h2><?= e('Informes') ?></h2>
    <label class="search"><?= e('Buscar informe') ?> <input type="search" data-filter-links="report-list"></label>
    <nav id="report-list" class="search report-controls" aria-label="<?= e('Informes') ?>">
        <?php foreach ($options as $id => $label): ?>
            <a class="btn-small" href="/informes?<?= e(http_build_query(['informe' => $id])) ?>"<?= $id === $kind ? ' aria-current="pagina"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
        <a class="btn-small" href="/consultador"><?= e('Consultador') ?></a>
    </nav>
    <h3><?= e($options[$kind]) ?></h3>
    <form method="get" action="/informes" class="search report-controls">
        <input type="hidden" name="informe" value="<?= e($kind) ?>">
        <?php if ($use_from): ?>
            <label><?= e('Desde') ?> <input type="date" name="desde" value="<?= e($from) ?>" required></label>
        <?php endif; ?>
        <?php if ($use_to): ?>
            <label><?= e('Hasta') ?> <input type="date" name="hasta" value="<?= e($to) ?>" required></label>
        <?php endif; ?>
        <?php if ($use_code): ?>
        <label><?= e($code_label) ?> <input name="codigo" value="<?= e($code) ?>" maxlength="20"<?= in_array($kind, ['movimientos', 'banco_revision', 'impacto', 'cargue'], true) ? ' required' : '' ?>></label>
        <?php endif; ?>
        <?php foreach ($filter_labels as $clave => $label): ?>
            <label><?= e($label) ?> <input name="<?= e($clave) ?>" value="<?= e($filters[$clave]) ?>" maxlength="20"></label>
        <?php endforeach; ?>
        <?php if ($kind === 'banco_revision'): ?>
            <label><?= e('Estado') ?>
                <select name="estado">
                    <?php foreach (['' => 'Todos', 'pendiente' => 'Sin conciliar', 'conciliado' => 'Conciliados'] as $value => $label): ?>
                        <option value="<?= e($value) ?>"<?= $filters['estado'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <button class="btn-small" type="submit"><?= e('Consultar') ?></button>
        <?php if ($data && !$too_many && $data['filas']): ?>
            <a class="btn-small" href="/informes?<?= e(http_build_query($query + ['exportar' => 'xlsx'])) ?>"><?= e('Descargar Excel') ?></a>
            <a class="btn-small" href="/informes?<?= e(http_build_query($query + ['exportar' => 'pdf'])) ?>"><?= e('Descargar PDF') ?></a>
        <?php endif; ?>
    </form>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($data):
        $pages = max(1, (int) ceil(count($data['filas']) / 100));
        $page = min($pages, max(1, (int) field($_GET['pagina'] ?? '1')));
        $rows = array_slice($data['filas'], ($page - 1) * 100, 100);
    ?>
        <?php if ($data['nota']): ?><p class="dim"><?= e($data['nota']) ?></p><?php endif; ?>
        <div class="table-wrap">
            <table class="content-table">
                <thead><tr><?php foreach ($data['columnas'] as [$label]): ?><th scope="col"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr><?php foreach ($row as $j => $value): ?>
                            <td><?= e(report_display_cell($value, $data['columnas'][$j][1] ?? 'texto')) ?></td>
                        <?php endforeach; ?></tr>
                    <?php endforeach; ?>
                    <?php if (!$data['filas']): ?>
                        <tr><td colspan="<?= count($data['columnas']) ?>"><?= e('Sin resultados.') ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <p class="pager">
                <?= e('página') ?> <?= $page ?> <?= e('de') ?> <?= $pages ?>
                <?php if ($page > 1): ?><a class="btn-small" href="/informes?<?= e(http_build_query($query + ['pagina' => $page-1])) ?>"><?= e('‹ Anterior') ?></a><?php endif; ?>
                <?php if ($page < $pages): ?><a class="btn-small" href="/informes?<?= e(http_build_query($query + ['pagina' => $page+1])) ?>"><?= e('Siguiente ›') ?></a><?php endif; ?>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>
