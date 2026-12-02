<?php
// Formulario de cotización o factura nueva. El navegador solo ayuda a llenarlo: el servidor verifica y calcula todo de nuevo.
// $documento da la dirección, el título, el encabezado de artículos y el texto del botón de cada tipo de documento.
// FILE: aplicacion/vistas/documento_nuevo.php
$o = $anterior ?? [];
$fila_conteo = max(1, count((array) ($o['articulo'] ?? [])));
$registro = static function (string $codigo_articulo, string $cantidad, string $val, string $desc, string $bodega, string $lista) use ($opciones, $modulo): void { ?>
            <tr class="registro">
                <td><input type="text" name="articulo[]" list="lista-articulo" value="<?= e($codigo_articulo) ?>" maxlength="20" autocomplete="off" class="f-codigo"></td>
                <td class="f-nombre"></td>
                <td><select name="bodega[]" class="f-bodega"<?= permiso($modulo['id'], 'bodega') ? '' : ' disabled' ?>><?php foreach ($opciones['bodegas'] as $b): ?><option value="<?= e(trim($b['codigo'])) ?>"<?= trim($b['codigo']) === $bodega ? ' selected' : '' ?>><?= e(trim($b['codigo']) . ' ' . trim($b['nombre'])) ?></option><?php endforeach; ?></select></td>
                <td><select name="lista[]" class="f-lista"<?= permiso($modulo['id'], 'lista') ? '' : ' disabled' ?>><?php foreach ($opciones['listas'] as $li): ?><option value="<?= e(trim($li['codigo'])) ?>"<?= trim($li['codigo']) === $lista ? ' selected' : '' ?>><?= e(trim($li['codigo'])) ?></option><?php endforeach; ?></select></td>
                <td><input type="number" name="cantidad[]" value="<?= e($cantidad) ?>" min="0" step="any" class="f-cantidad"></td>
                <td><input type="number" name="valor[]" value="<?= e($val) ?>" min="0" step="any" class="f-valor" readonly></td>
                <td><input type="number" name="descuento[]" value="<?= e($desc) ?>" min="0" step="any" class="f-desc" readonly></td>
                <td class="num f-iva">0</td>
                <td class="num f-sub">0</td>
                <td><button type="button" class="btn-pequeno f-quitar" title="<?= e('Quitar') ?>">×</button></td>
            </tr>
<?php };
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e($documento['titulo']) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form method="post" action="<?= e($documento['ruta']) ?>" id="documento">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="cuadricula-formulario">
            <label><?= e('Prefijo') ?>
                <select name="prefijo">
                <?php $prefijo_documento = (string) ($o['prefijo'] ?? $opciones['ultimo_prefijo']); foreach ($opciones['prefijos'] as $p): ?>
                    <option value="<?= e($p['codigo']) ?>"<?= $p['codigo'] === $prefijo_documento ? ' selected' : '' ?>><?= e($p['codigo'] . ' ' . trim($p['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Fecha') ?>
                <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
            </label>
            <label><?= e('Tercero') ?>
                <input type="text" name="tercero" id="tercero" list="lista-tercero" value="<?= e((string) ($o['tercero'] ?? '')) ?>" maxlength="20" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>">
            </label>
            <label><?= e('Forma de pago') ?>
                <select name="pago">
                <?php $pago = (string) ($o['pago'] ?? '1'); foreach ($opciones['pagos'] as $f): ?>
                    <option value="<?= e($f['codigo']) ?>"<?= $f['codigo'] === $pago ? ' selected' : '' ?>><?= e(trim($f['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Vendedor') ?>
                <select name="vendedor">
                    <option value=""></option>
                <?php $vendedor_seleccionado = (string) ($o['vendedor'] ?? ''); foreach ($opciones['vendedores'] as $v): ?>
                    <option value="<?= e($v['codigo']) ?>"<?= $v['codigo'] === $vendedor_seleccionado ? ' selected' : '' ?>><?= e(trim($v['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label class="ancho"><?= e('Detalle') ?>
                <input type="text" name="detalle" value="<?= e((string) ($o['detalle'] ?? '')) ?>" maxlength="100">
            </label>
            <?php if (!empty($documento['desbloqueo'])): ?>
            <label><?= e('Clave para facturar con facturas vencidas (opcional)') ?>
                <input type="password" name="clave_desbloqueo" maxlength="200" autocomplete="current-password">
            </label>
            <?php endif; ?>
        </div>
        <datalist id="lista-tercero"></datalist>
        <datalist id="lista-articulo"></datalist>

        <h3><?= e($documento['articulos']) ?></h3>
        <div class="envoltura-tabla">
        <table class="tabla-contenido articulos">
            <thead>
                <tr>
                    <th><?= e('Código') ?></th><th><?= e('Concepto') ?></th><th><?= e('Bodega') ?></th><th><?= e('Lista') ?></th><th><?= e('Cantidad') ?></th>
                    <th><?= e('Valor (IVA incluido)') ?></th><th><?= e('Descuento') ?></th><th><?= e('IVA %') ?></th>
                    <th><?= e('Subtotal') ?></th><th></th>
                </tr>
            </thead>
            <tbody id="articulos">
            <?php for ($i = 0; $i < $fila_conteo; $i++) {
                $registro((string) ($o['articulo'][$i] ?? ''), (string) ($o['cantidad'][$i] ?? '1'), (string) ($o['valor'][$i] ?? ''), (string) ($o['descuento'][$i] ?? '0'), (string) ($o['bodega'][$i] ?? '00'), (string) ($o['lista'][$i] ?? '1'));
            } ?>
            </tbody>
        </table>
        </div>
        <template id="registro"><?php $registro('', '1', '', '0', '00', '1'); ?></template>
        <p>
            <button type="button" class="btn-pequeno" id="agregar"><i class="fas fa-plus"></i> <?= e('Agregar ítem') ?></button>
        </p>
        <p class="totales">
            <?= e('IVA') ?>: <strong id="t-iva">0</strong> ·
            <?= e('Total') ?>: <strong id="t-total">0</strong>
            <span class="atenuado"><?= e('Los totales se calculan de nuevo al guardar.') ?></span>
        </p>
        <button type="submit" class="btn-principal"><?= e($documento['button']) ?></button>
    </form>
</div>
<script src="/recursos/document.js"></script>
