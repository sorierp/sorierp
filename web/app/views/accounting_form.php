<?php
// Manual journal entry and accounting month forms.
// FILE: app/views/accounting_form.php
$old = $old ?? [];
?>
<div class="content-area">
    <a class="btn-small" href="/module/accounting"><?= e(t('← Volver')) ?></a>
    <h2><?= e(t($periods ? 'Períodos contables' : 'Nuevo comprobante manual')) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($periods): ?>
        <form class="search" method="post" action="/module/accounting/periods">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <label><?= e(t('Mes')) ?> <input type="month" name="month" value="<?= e($month) ?>" required></label>
            <button class="btn-small" name="action" value="close"><?= e(t('Cerrar mes')) ?></button>
            <button class="btn-small" name="action" value="open"><?= e(t('Reabrir mes')) ?></button>
        </form>
        <h3><?= e(t('Meses cerrados')) ?></h3>
        <?php if ($months): ?>
            <ul><?php foreach ($months as $lock): ?><li><?= e(sprintf('%s-%02d', $lock['year'], $lock['month'])) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p><?= e(t('Sin resultados.')) ?></p><?php endif; ?>
        <form class="search" method="post" action="/module/accounting/periods">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="scope" value="day">
            <label><?= e(t('Fecha')) ?> <input type="date" name="day" value="<?= e(field($old['day'] ?? date('Y-m-d'))) ?>" required></label>
            <button class="btn-small" name="action" value="close"><?= e(t('Bloquear día')) ?></button>
            <button class="btn-small" name="action" value="open"><?= e(t('Desbloquear día')) ?></button>
        </form>
        <h3><?= e(t('Días bloqueados')) ?></h3>
        <?php if ($days): ?>
            <ul><?php foreach ($days as $lock): ?><li><?= e($lock) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p><?= e(t('Sin resultados.')) ?></p><?php endif; ?>
    <?php else: ?>
        <form class="search" method="get" action="/module/accounting/new">
            <label><?= e(t('Fecha')) ?> <input type="date" name="date" value="<?= e($date) ?>" required></label>
            <button class="btn-small"><?= e(t('Cambiar fecha')) ?></button>
        </form>
        <form method="post" action="/module/accounting/new">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="date" value="<?= e($date) ?>">
            <div class="form-grid">
                <label><?= e(t('Tipo de documento')) ?>
                    <select name="type" required>
                        <?php foreach ($types as $type): ?>
                            <option value="<?= e($type['code']) ?>"<?= $type['code'] === ($old['type'] ?? '') ? ' selected' : '' ?>><?= e($type['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label><?= e(t('Concepto')) ?>
                    <input name="description" maxlength="255" value="<?= e(field($old['description'] ?? '')) ?>" required>
                </label>
            </div>
            <div class="table-wrap">
                <table class="content-table">
                    <thead><tr>
                        <?php foreach (['Cuenta', 'Tercero', 'Centro', 'Detalle', 'Débito', 'Crédito'] as $label): ?>
                            <th scope="col"><?= e(t($label)) ?></th>
                        <?php endforeach; ?>
                    </tr></thead>
                    <tbody id="journal-lines">
                        <?php
                        $fields = ['account' => ['Cuenta', 20], 'party' => ['Tercero', 15], 'center' => ['Centro', 6],
                            'detail' => ['Detalle', 100], 'debit' => ['Débito', 12], 'credit' => ['Crédito', 12]];
                        $render = static function (int|string $i, array $values) use ($fields): void {
                            echo '<tr>';
                            foreach ($fields as $key => [$label, $max]) {
                                $number = in_array($key, ['debit', 'credit'], true);
                                $type = $number ? 'type="number" min="0" step="0.01"' : 'type="text" maxlength="' . $max . '"';
                                echo '<td><input ' . $type . ' aria-label="' . e(t($label)) . '" name="lines[' . e((string) $i) . ']['
                                    . e($key) . ']" value="' . e(field($values[$key] ?? '')) . '"></td>';
                            }
                            echo '</tr>';
                        };
                        $saved = is_array($old['lines'] ?? null) ? array_values($old['lines']) : [];
                        for ($i = 0; $i < max(4, min(100, count($saved))); $i++) {
                            $render($i, (array) ($saved[$i] ?? []));
                        }
                        ?>
                    </tbody>
                </table>
            </div>
            <template id="journal-line"><?php $render('INDEX', []); ?></template>
            <button id="journal-add" type="button" class="btn-small" hidden><?= e(t('Agregar línea')) ?></button>
            <button class="btn-main" type="submit"><?= e(t('Guardar comprobante')) ?></button>
        </form>
        <script src="/assets/accounting.js"></script>
    <?php endif; ?>
</div>
