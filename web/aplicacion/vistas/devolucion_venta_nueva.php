<?php
// Formulario de devolución de cliente: busque la factura y elija la cantidad por devolver de cada línea. El servidor verifica todo de nuevo.
// FILE: aplicacion/vistas/devolucion_venta_nueva.php
$o = $anterior ?? [];
$mensaje = null;
if ($factura) {
    if ($factura['anulado_flag'] === 'S') {
        $mensaje = 'La factura está anulada.';
    } elseif (!$lineas) {
        $mensaje = 'La factura no tiene ítems.';
    }
}
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e('Devolución de cliente') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form class="busqueda" method="get" action="/modulo/facturas/devolucion">
        <input type="text" name="p" value="<?= e($q['p']) ?>" placeholder="<?= e('Prefijo') ?>" maxlength="5">
        <input type="text" name="n" value="<?= e($q['n']) ?>" placeholder="<?= e('Número de factura') ?>" maxlength="10">
        <button type="submit" class="btn-pequeno"><?= e('Buscar factura') ?></button>
    </form>

    <?php if ($q['p'] !== '' && $q['n'] !== '' && !$factura): ?>
        <p class="error"><?= e('Factura no encontrada.') ?></p>
    <?php elseif ($factura): ?>
        <div class="envoltura-tabla">
        <table class="tabla-contenido kv">
            <tr><th><?= e('Factura') ?></th><td><?= e(trim($factura['prefijo']) . '-' . $factura['numero']) ?></td></tr>
            <tr><th><?= e('Tercero') ?></th><td><?= e($factura['nombre']) ?></td></tr>
            <tr><th><?= e('Fecha') ?></th><td><?= e($factura['fecha']) ?></td></tr>
            <tr><th><?= e('Total') ?></th><td><?= e(formatear_numero((float) $factura['total'])) ?></td></tr>
            <tr><th><?= e('Devuelto') ?></th><td><?= e(formatear_numero($factura['devuelto'])) ?></td></tr>
        </table>
        </div>

        <?php if ($mensaje): ?>
            <p class="error"><?= e($mensaje) ?></p>
        <?php else: ?>
        <form method="post" action="/modulo/facturas/devolucion">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="prefijo" value="<?= e($factura['prefijo']) ?>">
            <input type="hidden" name="numero" value="<?= e($factura['numero']) ?>">
            <div class="cuadricula-formulario">
                <label><?= e('Fecha') ?>
                    <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
                </label>
                <label><?= e('Forma de pago') ?>
                    <select name="pago">
                    <?php $pago_fila = (string) ($o['pago'] ?? ''); foreach ($opciones['pagos'] as $f): ?>
                        <option value="<?= e($f['codigo']) ?>"<?= $f['codigo'] === $pago_fila ? ' selected' : '' ?>><?= e(trim($f['nombre'])) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="envoltura-tabla">
            <table class="tabla-contenido">
                <thead><tr>
                    <th><?= e('Ítem') ?></th><th><?= e('Vendido') ?></th><th><?= e('Devuelto') ?></th><th><?= e('Cantidad a devolver') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($lineas as $l): ?>
                    <tr>
                        <td><?= e(trim((string) $l['codigo_articulo']) . ' ' . trim((string) $l['nombre'])) ?></td>
                        <td><?= e(formatear_numero((float) $l['cantidad'])) ?></td>
                        <td><?= e(formatear_numero((float) $l['devuelto'])) ?></td>
                        <td><input type="number" name="quantity[<?= e(trim((string) $l['linea_no'])) ?>]" value="<?= e((string) ($o['cantidad'][trim((string) $l['linea_no'])] ?? '')) ?>" min="0" step="any"></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <button type="submit" class="btn-principal"><?= e('Guardar devolución') ?></button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
