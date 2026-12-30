<?php
// Form for a new quote or invoice. The browser only helps fill it: the server checks and computes everything again.
// $documento gives the address, the title, the item header and the button text of each document type.
// FILE: app/invoices/form_document.php
$o = $prior ?? [];
$from_remission = field($o['remision'] ?? '') !== '';
$row_count = max(1, count((array) ($o['articulo'] ?? [])));
$registry_row = static function (string $item_code, string $quantity, string $val, string $desc, string $warehouse, string $list, string $link = '', string $rate = '0', string $name = '', string $base = '', string $unit_vat = '', string $unit_discount = '') use ($options, $module): void {
    $can_change_warehouse = $link === '' && perm($module['id'], 'bodega');
    $can_change_list = $link === '' && perm($module['id'], 'lista');
    if ($link === '') {
        $warehouse = $can_change_warehouse && $warehouse !== '' ? $warehouse : $options['bodega_predeterminada'];
        $list = $can_change_list && $list !== '' ? $list : $options['lista_predeterminada'];
    }
    ?>
            <tr class="registry"<?= $link !== '' ? ' data-remission-base="' . e($base) . '" data-remission-vat="' . e($unit_vat) . '" data-remission-discount="' . e($unit_discount) . '" data-iva="' . e($rate) . '"' : '' ?>>
                <td><input type="text" name="articulo[]" aria-label="<?= e('Código, nombre o código de barras del artículo') ?>" value="<?= e($item_code) ?>" maxlength="20" autocomplete="off" class="f-code"<?= $link !== '' ? ' readonly' : '' ?>>
                    <?php if ($link === ''): ?>
                        <div class="f-suggestions" hidden>
                            <select class="f-matches" aria-label="<?= e('Artículos encontrados') ?>"></select>
                            <button type="button" class="btn-small f-pick"><?= e('Usar artículo') ?></button>
                        </div>
                    <?php endif; ?>
                    <?php if ($link !== ''): ?><input type="hidden" name="remision_linea[]" value="<?= e($link) ?>"><small><?= e('Remisión ' . explode(':', $link, 2)[0]) ?></small><?php endif; ?>
                </td>
                <td><span class="f-name"><?= e($name) ?></span><small class="f-stock field-hint" role="status"></small></td>
                <td><select name="bodega[]" aria-label="<?= e('Bodega') ?>" class="f-warehouse"<?= $can_change_warehouse ? '' : ' disabled' ?>><?php foreach ($options['bodegas'] as $b): ?><option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === $warehouse ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option><?php endforeach; ?></select></td>
                <td><select name="lista[]" aria-label="<?= e('Lista') ?>" class="f-list"<?= $can_change_list ? '' : ' disabled' ?>><?php foreach ($options['listas'] as $li): ?><option value="<?= e(trim($li['codigo'])) ?>"<?= trim($li['codigo']) === $list ? ' selected' : '' ?>><?= e(trim($li['codigo'])) ?></option><?php endforeach; ?></select></td>
                <td><input type="number" name="cantidad[]" aria-label="<?= e('Cantidad') ?>" value="<?= e($quantity) ?>" min="0" step="0.01" class="f-qty"></td>
                <td><input type="number" <?= $link === '' ? 'name="valor[]"' : '' ?> aria-label="<?= e('Valor') ?>" value="<?= e($val) ?>" min="0" step="any" class="f-value" readonly></td>
                <td><input type="number" <?= $link === '' ? 'name="descuento[]"' : '' ?> aria-label="<?= e('Descuento') ?>" value="<?= e($desc) ?>" min="0" step="any" class="f-disc" readonly></td>
                <td class="num f-vat">0</td>
                <td class="num f-sub">0</td>
                <td><button type="button" class="btn-small f-remove" aria-label="<?= e('Quitar artículo') ?>" title="<?= e('Quitar') ?>">×</button></td>
            </tr>
<?php };
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($document['titulo']) ?></h2>
    <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>

    <?php if ($from_remission && count($o['remision_opciones'] ?? []) > 1): ?>
        <form method="get" action="/modulo/facturas/nuevo" class="search">
            <label><?= e('Remisiones del cliente') ?>
                <select name="remisiones[]" multiple required>
                <?php foreach ($o['remision_opciones'] as $choice): ?>
                    <option value="<?= e((string) $choice['Numero']) ?>"<?= in_array((string) $choice['Numero'], remission_numbers($o['remision']), true) ? ' selected' : '' ?>>
                        <?= e($choice['Numero'] . ' · ' . $choice['Fecha']) ?>
                    </option>
                <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="btn-small"><?= e('Cargar pendientes') ?></button>
        </form>
    <?php endif; ?>
    <form method="post" action="<?= e($document['ruta']) ?>" id="documento">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <?php if ($module['id'] === 'facturas'): ?><input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($o['solicitud'] ?? ''))) ?>"><?php endif; ?>
        <?php if (!empty($o['remision'])): ?><input type="hidden" name="remision" value="<?= e((string) $o['remision']) ?>"><?php endif; ?>
        <?php if (!empty($o['cotizacion'])): ?><input type="hidden" name="cotizacion" value="<?= e((string) $o['cotizacion']) ?>"><?php endif; ?>
        <?php if (!empty($o['orden_trabajo'])): ?><input type="hidden" name="orden_trabajo" value="<?= e((string) $o['orden_trabajo']) ?>"><?php endif; ?>
        <div class="form-grid">
            <?php if (empty($document['remision'])): ?>
            <label><?= e('Prefijo') ?>
                <select name="prefijo">
                <?php $doc_prefix = (string) ($o['prefijo'] ?? $options['ultimo_prefijo']); foreach ($options['prefijos'] as $p): ?>
                    <option value="<?= e($p['codigo']) ?>"<?= $p['codigo'] === $doc_prefix ? ' selected' : '' ?>><?= e($p['codigo'] . ' ' . trim($p['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label><?= e('Fecha') ?>
                <?php if ($module['id'] === 'facturas'):
                    $date_value = field($o['fecha'] ?? date('Y-m-d'));
                    if (!report_date($date_value)) {
                        $previous_date = DateTimeImmutable::createFromFormat('!d/m/Y', $date_value);
                        $date_value = $previous_date !== false && $previous_date->format('d/m/Y') === $date_value ? $previous_date->format('Y-m-d') : '';
                    }
                    ?>
                    <input type="date" name="fecha" value="<?= e($date_value) ?>" max="<?= e(date('Y-m-d')) ?>" required>
                <?php else: ?>
                    <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
                <?php endif; ?>
            </label>
            <label><?= e('Tercero') ?>
                <input type="text" name="tercero" id="tercero" list="lista-tercero" value="<?= e((string) ($o['tercero'] ?? '')) ?>" maxlength="20" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>"<?= $from_remission ? ' readonly' : '' ?>>
                <?= contact_hint() ?>
                <?php
                // The standard DIAN final consumer, offered only when the client database has it
                $final_consumer = false;
                if ($module['id'] === 'facturas' && !$from_remission) {
                    $st = db_client()->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ? LIMIT 1');
                    $st->execute([company_code(db_client()), '222222222222']);
                    $final_consumer = $st->fetchColumn() !== false;
                }
                ?>
                <?php if ($final_consumer): ?>
                    <button type="button" id="consumidor-final" class="btn-small" data-nit="222222222222"><?= e('Consumidor final') ?></button>
                    <span id="tercero-aviso" hidden><?= e('El cliente no está registrado.') ?>
                        <button type="button" id="usar-consumidor" class="btn-small"><?= e('Continuar con consumidor final') ?></button>
                        <?php if (perm('terceros', 'grabar')): ?><a href="/modulo/terceros/nuevo" target="_blank" rel="noopener"><?= e('Registrar cliente') ?></a><?php endif; ?>
                    </span>
                <?php endif; ?>
            </label>
            <?php if (empty($document['remision'])): ?>
            <label><?= e('Forma de pago') ?>
                <select name="pago">
                <?php $payment = (string) ($o['pago'] ?? '1'); foreach ($options['pagos'] as $f):
                    if (!empty($document['desbloqueo']) && strcasecmp(trim($f['nombre']), 'BONO') === 0) { continue; } ?>
                    <option value="<?= e($f['codigo']) ?>"<?= $f['codigo'] === $payment ? ' selected' : '' ?>><?= e(trim($f['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Vendedor') ?>
                <select name="vendedor">
                    <option value=""></option>
                <?php $seller_selected = (string) ($o['vendedor'] ?? ''); foreach ($options['vendedores'] as $v): ?>
                    <option value="<?= e($v['codigo']) ?>"<?= $v['codigo'] === $seller_selected ? ' selected' : '' ?>><?= e(trim($v['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label class="wide"><?= e('Detalle') ?>
                <input type="text" name="detalle" value="<?= e((string) ($o['detalle'] ?? '')) ?>" maxlength="100">
            </label>
            <?php if (!empty($document['desbloqueo'])): ?>
            <details class="wide"<?= array_filter(array_map(static fn($k) => (string) ($o[$k] ?? ''), ['retencion_porcentaje', 'retencion_iva_porcentaje', 'retencion_ica_porcentaje', 'bono', 'valor_bono'])) ? ' open' : '' ?>>
            <summary><?= e(perm('bonos') ? 'Retenciones y bono' : 'Retenciones') ?></summary>
            <div class="form-grid">
            <label><?= e('Retención en la fuente % (opcional)') ?>
                <input type="number" name="retencion_porcentaje" value="<?= e((string) ($o['retencion_porcentaje'] ?? '')) ?>" min="0" max="100" step="any">
            </label>
            <label><?= e('Retención de IVA % (opcional)') ?>
                <input type="number" name="retencion_iva_porcentaje" value="<?= e((string) ($o['retencion_iva_porcentaje'] ?? '')) ?>" min="0" max="100" step="any">
            </label>
            <label><?= e('Retención de ICA % (opcional)') ?>
                <input type="number" name="retencion_ica_porcentaje" value="<?= e((string) ($o['retencion_ica_porcentaje'] ?? '')) ?>" min="0" max="100" step="any">
            </label>
            <?php if (perm('bonos')): ?>
            <label>Número de bono prepagado <input name="bono" maxlength="5" value="<?= e(field($o['bono'] ?? '')) ?>"></label>
            <label>Valor a aplicar del bono <input type="number" name="valor_bono" min="0.01" step="0.01" value="<?= e(field($o['valor_bono'] ?? '')) ?>"></label>
            <?php endif; ?>
            </div>
            </details>
            <label><?= e('Clave para facturar con facturas vencidas (opcional)') ?>
                <input type="password" name="clave_desbloqueo" maxlength="200" autocomplete="new-password">
            </label>
            <?php endif; ?>
        </div>
        <datalist id="lista-tercero"></datalist>

        <h3><?= e($document['articulos']) ?></h3>
        <div class="table-wrap">
        <table class="content-table items">
            <thead>
                <tr>
                    <th><?= e('Código') ?></th><th><?= e('Concepto') ?></th><th><?= e('Bodega') ?></th><th><?= e('Lista') ?></th><th><?= e('Cantidad') ?></th>
                    <th><?= e('Valor (IVA incluido)') ?></th><th><?= e('Descuento') ?></th><th><?= e('IVA %') ?></th>
                    <th><?= e('Subtotal') ?></th><th></th>
                </tr>
            </thead>
            <tbody id="articulos">
            <?php for ($i = 0; $i < $row_count; $i++) {
                $registry_row((string) ($o['articulo'][$i] ?? ''), (string) ($o['cantidad'][$i] ?? '1'), (string) ($o['valor'][$i] ?? ''), (string) ($o['descuento'][$i] ?? '0'),
                    (string) ($o['bodega'][$i] ?? $options['bodega_predeterminada']), (string) ($o['lista'][$i] ?? $options['lista_predeterminada']), (string) ($o['remision_linea'][$i] ?? ''),
                    (string) ($o['remision_iva'][$i] ?? '0'), (string) ($o['remision_nombre'][$i] ?? ''), (string) ($o['remision_base'][$i] ?? ''), (string) ($o['remision_iva_unitario'][$i] ?? ''), (string) ($o['remision_descuento_unitario'][$i] ?? ''));
            } ?>
            </tbody>
        </table>
        </div>
        <?php if (!$from_remission): ?>
        <template id="registro"><?php $registry_row('', '1', '', '0', $options['bodega_predeterminada'], $options['lista_predeterminada']); ?></template>
        <p>
            <button type="button" class="btn-small" id="agregar"><i class="fas fa-plus"></i> <?= e('Agregar ítem') ?></button>
        </p>
        <?php endif; ?>
        <p class="totals">
            <?= e('IVA') ?>: <strong id="t-iva">0</strong> ·
            <?= e('Total') ?>: <strong id="t-total">0</strong>
            <span class="dim"><?= e('Los totales se calculan de nuevo al guardar.') ?></span>
        </p>
        <button type="submit" class="btn-principal"><?= e($document['button']) ?></button>
        <?php if ($module['id'] === 'cotizaciones'): ?><input type="hidden" name="cotizacion_completa" value="1"><?php endif; ?>
    </form>
</div>
<script src="/resources/document.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/document.js') ?>"></script>
