<?php
// Filters and results of the read-only reports.
// FILE: app/accounting/reports_page.php
$report_groups = [
    'Ventas y caja' => 'ventas facturas_resumen ventas_forma_pago cierre_caja diario clientes articulos ventas_ciudad ventas_vendedor ventas_tipo ventas_vendedor_tipo utilidad_factura utilidad_cliente utilidad_producto utilidad_vendedor impacto devoluciones_clientes iva_ventas cargue numeracion',
    'Cartera y tesorería' => 'cobros cartera_edades estado_cuenta recaudos recaudos_tesoreria bonos_saldos banco_revision',
    'Compras y cuentas por pagar' => 'compras_fecha compras_proveedor compras_producto compras_grupo pagos cxp_edades saldos_proveedores gastos_pagados',
    'Inventario y remisiones' => 'inventario hoja_conteo movimientos entradas_salidas rotacion no_vendidos remisiones_pendientes',
    'Comisiones' => 'comision_contado comision_credito comision_recaudo comision_articulo comision_tecnicos',
    'Contabilidad y presupuesto' => 'plan_cuentas libro mayor prueba balance resultados flujo_efectivo patrimonio situacion comparativo libro_comparativo libro_comparativo_saldos libro_inventario comprobante_resumen presupuesto_ejecucion ingresos_gastos',
    'Auditoría y certificados' => 'auditoria consecutivos docs_descuadrados docs_sin_tercero docs_sin_centro docs_anulados relacion_terceros retencion_fuente retencion_iva retencion_ica',
];
$grouped = [];
$remaining = $options;
foreach ($report_groups as $title => $ids) {
    $group = [];
    foreach (explode(' ', $ids) as $id) {
        if (isset($remaining[$id])) {
            $group[$id] = $remaining[$id];
            unset($remaining[$id]);
        }
    }
    if ($group) {
        $grouped[$title] = $group;
    }
}
if ($remaining) {
    $grouped['Otros informes'] = $remaining;
}
?>
<div class="area-content">
    <a class="btn-small" href="/"><?= e('← Volver') ?></a>
    <h2><?= e('Informes') ?></h2>
    <details class="report-catalog" open>
        <summary><?= e('Explorar informes') ?></summary>
        <label class="search"><?= e('Buscar informe') ?> <input type="search" data-filter-links="report-list"></label>
        <nav id="report-list" aria-label="<?= e('Informes') ?>">
            <?php foreach ($grouped as $title => $group): ?>
                <section class="report-group">
                    <h3><?= e($title) ?></h3>
                    <ul>
                        <?php foreach ($group as $id => $label): ?>
                            <li><a href="/informes?<?= e(http_build_query(['informe' => $id])) ?>"<?= $id === $kind ? ' aria-current="page"' : '' ?>><?= e($label) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endforeach; ?>
            <?php if (perm('consultador')): ?>
            <section class="report-group">
                <h3><?= e('Consultas personalizadas') ?></h3>
                <ul><li><a href="/consultador"><?= e('Consultador') ?></a></li></ul>
            </section>
            <?php endif; ?>
            <p data-filter-empty role="status" hidden><?= e('No se encontraron informes.') ?></p>
        </nav>
    </details>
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
        <label><?= e($code_label) ?> <input name="codigo" value="<?= e($code) ?>" maxlength="<?= $code_max ?>"<?= in_array($kind, ['movimientos', 'banco_revision', 'impacto', 'cargue'], true) ? ' required' : '' ?>></label>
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
    <?php if (!empty($reminder)): ?>
        <p><?= e('Facturas vencidas de este cliente: ' . $reminder['count'] . ', por ' . num_format((float) $reminder['total'], 2)) ?></p>
        <?php if ($reminder['mail']): ?>
            <form method="post" action="/informes/recordatorio" class="search report-controls">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                <input type="hidden" name="informe" value="<?= e($kind) ?>">
                <input type="hidden" name="codigo" value="<?= e($code) ?>">
                <label><?= e('Correo') ?> <input type="email" name="correo" value="<?= e($reminder['email']) ?>" maxlength="100" required></label>
                <button class="btn-small" type="submit"><?= e('Enviar recordatorio') ?></button>
            </form>
        <?php else: ?>
            <p class="dim"><?= e('Para enviar el recordatorio, configure el envío por correo.') ?></p>
        <?php endif; ?>
    <?php endif; ?>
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
