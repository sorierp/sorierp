<?php
// Forms for the manual accounting voucher and the accounting month.
// FILE: app/accounting/form_accounting.php
$prior = $prior ?? [];
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/contabilidad"><?= e('← Volver') ?></a>
    <h2><?= e($periods ? 'Períodos contables' : 'Nuevo comprobante manual') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($periods): ?>
        <form class="search" method="post" action="/modulo/contabilidad/periodos">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <label><?= e('Mes') ?> <input type="month" name="mes" value="<?= e($month) ?>" required></label>
            <button class="btn-small" name="accion" value="cerrar"><?= e('Cerrar mes') ?></button>
            <button class="btn-small" name="accion" value="abrir"><?= e('Reabrir mes') ?></button>
        </form>
        <h3><?= e('Meses cerrados') ?></h3>
        <?php if ($months): ?>
            <ul><?php foreach ($months as $lock): ?><li><?= e(sprintf('%s-%02d', $lock['anio'], $lock['mes'])) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p><?= e('Sin resultados.') ?></p><?php endif; ?>
        <form class="search" method="post" action="/modulo/contabilidad/periodos">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="alcance" value="dia">
            <label><?= e('Fecha') ?> <input type="date" name="dia" value="<?= e(field($prior['dia'] ?? date('Y-m-d'))) ?>" required></label>
            <button class="btn-small" name="accion" value="cerrar"><?= e('Bloquear día') ?></button>
            <button class="btn-small" name="accion" value="abrir"><?= e('Desbloquear día') ?></button>
        </form>
        <h3><?= e('Días bloqueados') ?></h3>
        <?php if ($days): ?>
            <ul><?php foreach ($days as $lock): ?><li><?= e($lock) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p><?= e('Sin resultados.') ?></p><?php endif; ?>
    <?php else: ?>
        <form class="search" method="get" action="/modulo/contabilidad/nuevo">
            <label><?= e('Fecha') ?> <input type="date" name="fecha" value="<?= e($date) ?>" required></label>
            <button class="btn-small"><?= e('Cambiar fecha') ?></button>
        </form>
        <form method="post" action="/modulo/contabilidad/nuevo">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($prior['solicitud'] ?? ''))) ?>">
            <input type="hidden" name="fecha" value="<?= e($date) ?>">
            <div class="form-grid">
                <label><?= e('Tipo de comprobante') ?>
                    <select name="tipo" required>
                        <?php foreach ($types as $type): ?>
                            <option value="<?= e($type['codigo']) ?>"<?= $type['codigo'] === ($prior['tipo'] ?? '') ? ' selected' : '' ?>><?= e($type['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label><?= e('Concepto') ?>
                    <input name="descripcion" maxlength="255" value="<?= e(field($prior['descripcion'] ?? '')) ?>" required>
                </label>
            </div>
            <div class="table-wrap">
                <table class="content-table">
                    <thead><tr>
                        <?php foreach (['Cuenta', 'Tercero', 'Centro', 'Detalle', 'Débito', 'Crédito'] as $label): ?>
                            <th scope="col"><?= e($label) ?></th>
                        <?php endforeach; ?>
                    </tr></thead>
                    <tbody id="diario-lineas">
                        <?php
                        $fields = ['cuenta' => ['Cuenta', 20], 'tercero' => ['Tercero', 15], 'centro' => ['Centro', 6],
                            'detalle' => ['Detalle', 100], 'debito' => ['Débito', 12], 'credito' => ['Crédito', 12]];
                        $render = static function (int|string $i, array $values) use ($fields): void {
                            echo '<tr>';
                            foreach ($fields as $clave => [$label, $max]) {
                                $number = in_array($clave, ['debito', 'credito'], true);
                                $type = $number ? 'type="number" min="0" step="0.01"' : 'type="text" maxlength="' . $max . '"';
                                echo '<td><input ' . $type . ' aria-label="' . e($label) . '" name="lineas[' . e((string) $i) . ']['
                                    . e($clave) . ']" value="' . e(field($values[$clave] ?? '')) . '"></td>';
                            }
                            echo '</tr>';
                        };
                        $saved_flag = is_array($prior['lineas'] ?? null) ? array_values($prior['lineas']) : [];
                        for ($i = 0; $i < max(4, min(100, count($saved_flag))); $i++) {
                            $render($i, (array) ($saved_flag[$i] ?? []));
                        }
                        ?>
                    </tbody>
                </table>
            </div>
            <template id="diario-linea"><?php $render('INDEX', []); ?></template>
            <button id="diario-agregar" type="button" class="btn-small" hidden><?= e('Agregar línea') ?></button>
            <button class="btn-principal" type="submit"><?= e('Guardar comprobante') ?></button>
        </form>
        <script src="/resources/accounting.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/accounting.js') ?>"></script>
    <?php endif; ?>
</div>
