<?php
// Formulario de compra nueva: encabezado y un número fijo de filas de artículos. El servidor verifica y calcula todo de nuevo.
// FILE: aplicacion/vistas/compra_nueva.php
$o = $anterior ?? [];
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e($pedido ? 'Nuevo pedido' : 'Nueva compra') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <?php if (!$pedido): ?>
    <form method="get" action="/modulo/compras/nuevo">
        <input type="hidden" name="buscar_pedido" value="1">
        <div class="cuadricula-formulario">
            <?php foreach (['numero' => 'Número', 'proveedor' => 'Proveedor', 'fecha' => 'Fecha', 'concepto' => 'Concepto'] as $clave => $etiqueta): ?>
                <label><?= e($etiqueta) ?>
                    <input name="<?= e($clave) ?>" value="<?= e($pedido_filtros[$clave] ?? '') ?>">
                </label>
            <?php endforeach; ?>
        </div>
        <button type="submit" class="btn-pequeno"><?= e('Buscar pedidos') ?></button>
    </form>
    <?php if ($pedido_resultados === []): ?>
        <p><?= e('No se encontraron pedidos.') ?></p>
    <?php elseif ($pedido_resultados): ?>
        <?php if (count($pedido_resultados) > 100): ?>
            <p><?= e('Se muestran 100 pedidos. Ajuste los filtros para ver otros resultados.') ?></p>
        <?php endif; ?>
        <div class="envoltura-tabla">
            <table class="tabla-contenido">
                <thead><tr>
                    <?php foreach (['Año', 'Número', 'Fecha', 'Proveedor', 'Concepto'] as $etiqueta): ?>
                        <th><?= e($etiqueta) ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                    <?php foreach (array_slice($pedido_resultados, 0, 100) as $match): ?>
                        <tr>
                            <td><?= e($match['anio']) ?></td>
                            <td><a href="/modulo/compras/nuevo?<?= e(http_build_query(['anio' => $match['anio'], 'pedido' => $match['numero']])) ?>"><?= e($match['numero']) ?></a></td>
                            <td><?= e($match['fecha'] ?? '') ?></td>
                            <td><?= e($match['proveedor'] ?? '') ?></td>
                            <td><?= e($match['concepto'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php endif; ?>

    <form method="post" action="<?= $pedido ? '/modulo/pedidos/nuevo' : '/modulo/compras/nuevo' ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="cuadricula-formulario">
            <label><?= e('Tipo de compra') ?>
                <select name="tipo">
                <?php $tipo_seleccionado = (string) ($o['tipo'] ?? ''); foreach ($opciones['tipos'] as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $tipo_seleccionado ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Fecha') ?>
                <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
            </label>
            <label><?= e('Proveedor') ?>
                <input type="text" name="proveedor" value="<?= e((string) ($o['proveedor'] ?? '')) ?>" maxlength="20" placeholder="<?= e('Documento del proveedor') ?>">
            </label>
            <?php if ($pedido): ?>
                <label><?= e('Concepto') ?>
                    <input type="text" name="concepto" value="<?= e(campo($o['concepto'] ?? '')) ?>" maxlength="255">
                </label>
            <?php else: ?>
            <label><?= e('Factura del proveedor') ?>
                <input type="text" name="factura" value="<?= e((string) ($o['factura'] ?? '')) ?>" maxlength="15">
            </label>
            <?php endif; ?>
            <label><?= e('Forma de pago') ?>
                <select name="pago">
                <?php $pago_fila = (string) ($o['pago'] ?? '1'); foreach ($opciones['pagos'] as $f): ?>
                    <option value="<?= e($f['codigo']) ?>"<?= $f['codigo'] === $pago_fila ? ' selected' : '' ?>><?= e(trim($f['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <?php if (!$pedido): ?>
            <label><?= e('Retención en la fuente %') ?>
                <input type="number" name="retencion_porcentaje" value="<?= e((string) ($o['retencion_porcentaje'] ?? '')) ?>" min="0" max="100" step="any">
            </label>
            <?php endif; ?>
        </div>

        <h3><?= e($pedido ? 'Ítems del pedido' : 'Ítems de la compra') ?></h3>
        <div class="envoltura-tabla">
        <table class="tabla-contenido articulos">
            <thead>
                <tr><th><?= e('Código') ?></th><th><?= e('Cantidad') ?></th><th><?= e('Costo unitario (sin IVA)') ?></th><th><?= e('IVA %') ?></th><?php if (!$pedido): ?><th><?= e('Lista de venta') ?></th><th><?= e('Precio de venta (IVA incluido)') ?></th><?php endif; ?></tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < min(200, max(8, count($o['articulo'] ?? []))); $i++): ?>
                <tr>
                    <td><input type="text" name="articulo[]" value="<?= e((string) ($o['articulo'][$i] ?? '')) ?>" maxlength="20" autocomplete="off"></td>
                    <td><input type="number" name="cantidad[]" value="<?= e((string) ($o['cantidad'][$i] ?? '')) ?>" min="0" step="any"></td>
                    <td><input type="number" name="valor[]" value="<?= e((string) ($o['valor'][$i] ?? '')) ?>" min="0" step="any"></td>
                    <td><input type="number" name="iva[]" value="<?= e((string) ($o['iva'][$i] ?? '0')) ?>" min="0" max="100" step="any"></td>
                    <?php if (!$pedido): ?>
                    <td><select name="lista_venta[]"><option value=""></option><?php foreach ($opciones['listas'] as $li): ?><option value="<?= e(trim($li['codigo'])) ?>"<?= trim($li['codigo']) === (string) ($o['lista_venta'][$i] ?? '') ? ' selected' : '' ?>><?= e(trim($li['codigo'])) ?></option><?php endforeach; ?></select></td>
                    <td><input type="number" name="precio_venta[]" value="<?= e((string) ($o['precio_venta'][$i] ?? '')) ?>" min="0" step="any"></td>
                    <?php endif; ?>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>
        </div>
        <p class="atenuado"><?= e('Los totales se calculan al guardar.') ?></p>
        <button type="submit" class="btn-principal"><?= e($pedido ? 'Guardar pedido' : 'Guardar compra') ?></button>
    </form>
</div>
