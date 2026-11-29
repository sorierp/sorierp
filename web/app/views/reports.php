<?php
// Filters and results for the read-only reports.
// FILE: app/views/reports.php
?>
<div class="content-area">
    <a class="btn-small" href="/"><?= e(t('← Volver')) ?></a>
    <h2><?= e(t('Informes')) ?></h2>
    <nav class="search report-controls" aria-label="<?= e(t('Informes')) ?>">
        <?php foreach ($options as $id => $label): ?>
            <a class="btn-small" href="/reports?<?= e(http_build_query(['report' => $id])) ?>"<?= $id === $kind ? ' aria-current="page"' : '' ?>><?= e(t($label)) ?></a>
        <?php endforeach; ?>
    </nav>
    <h3><?= e(t($options[$kind])) ?></h3>
    <form method="get" action="/reports" class="search report-controls">
        <input type="hidden" name="report" value="<?= e($kind) ?>">
        <?php if ($use_from): ?>
            <label><?= e(t('Desde')) ?> <input type="date" name="from" value="<?= e($from) ?>" required></label>
        <?php endif; ?>
        <?php if ($use_to): ?>
            <label><?= e(t('Hasta')) ?> <input type="date" name="to" value="<?= e($to) ?>" required></label>
        <?php endif; ?>
        <label><?= e(t($code_label)) ?> <input name="code" value="<?= e($code) ?>" maxlength="20"<?= in_array($kind, ['movements', 'bank_review'], true) ? ' required' : '' ?>></label>
        <?php foreach ($filter_labels as $key => $label): ?>
            <label><?= e(t($label)) ?> <input name="<?= e($key) ?>" value="<?= e($filters[$key]) ?>" maxlength="20"></label>
        <?php endforeach; ?>
        <?php if ($kind === 'bank_review'): ?>
            <label><?= e(t('Estado')) ?>
                <select name="status">
                    <?php foreach (['' => 'Todos', 'pending' => 'Sin conciliar', 'cleared' => 'Conciliados'] as $value => $label): ?>
                        <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e(t($label)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <button class="btn-small" type="submit"><?= e(t('Consultar')) ?></button>
        <?php if ($data && !$too_many && $data['rows']): ?>
            <a class="btn-small" href="/reports?<?= e(http_build_query($query + ['export' => 'xlsx'])) ?>"><?= e(t('Descargar Excel')) ?></a>
            <a class="btn-small" href="/reports?<?= e(http_build_query($query + ['export' => 'pdf'])) ?>"><?= e(t('Descargar PDF')) ?></a>
        <?php endif; ?>
    </form>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($data):
        $pages = max(1, (int) ceil(count($data['rows']) / 100));
        $page = min($pages, max(1, (int) field($_GET['page'] ?? '1')));
        $rows = array_slice($data['rows'], ($page - 1) * 100, 100);
    ?>
        <?php if ($data['note']): ?><p class="muted"><?= e(t($data['note'])) ?></p><?php endif; ?>
        <div class="table-wrap">
            <table class="content-table">
                <thead><tr><?php foreach ($data['columns'] as [$label]): ?><th scope="col"><?= e(t($label)) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr><?php foreach ($row as $j => $value): ?>
                            <td><?= e(($data['columns'][$j][1] ?? '') === 'number' ? ($value === null ? '—' : num((float) $value, 4)) : (string) $value) ?></td>
                        <?php endforeach; ?></tr>
                    <?php endforeach; ?>
                    <?php if (!$data['rows']): ?>
                        <tr><td colspan="<?= count($data['columns']) ?>"><?= e(t('Sin resultados.')) ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <p class="pager">
                <?= e(t('página')) ?> <?= $page ?> <?= e(t('de')) ?> <?= $pages ?>
                <?php if ($page > 1): ?><a class="btn-small" href="/reports?<?= e(http_build_query($query + ['page' => $page-1])) ?>"><?= e(t('‹ Anterior')) ?></a><?php endif; ?>
                <?php if ($page < $pages): ?><a class="btn-small" href="/reports?<?= e(http_build_query($query + ['page' => $page+1])) ?>"><?= e(t('Siguiente ›')) ?></a><?php endif; ?>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>
