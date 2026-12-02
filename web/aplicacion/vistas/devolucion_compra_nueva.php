<?php
// Formulario de devolución a proveedor: busque la compra y elija la cantidad por devolver de cada línea. El servidor verifica todo de nuevo.
// FILE: aplicacion/vistas/devolucion_compra_nueva.php
$o = $anterior ?? [];
$mensaje = null;
if ($compra) {
    if ($compra['anulado'] === 'S') {
        $mensaje = 'La compra está anulada.';
    } elseif (!$lineas) {
        $mensaje = 'La compra no tiene ítems.';
    }
}
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e('Devolución a proveedor') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form class="busqueda" method="get" action="/modulo/compras/devolucion">
        <select name="t">
        <?php foreach ($opciones['tipos'] as $x): ?>
            <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $q['t'] ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
        <?php endforeach; ?>
        </select>
        <input type="text" name="n" value="<?= e($q['n']) ?>" placeholder="<?= e('Número de compra') ?>" maxlength="10">
        <button type="submit" class="btn-pequeno"><?= e('Buscar compra') ?></button>
    </form>

    <?php if ($q['t'] !== '' && $q['n'] !== '' && !$compra): ?>
        <p class="error"><?= e('Compra no encontrada.') ?></p>
    <?php elseif ($compra): ?>
        <div class="envoltura-tabla">
        <table class="tabla-contenido kv">
            <tr><th><?= e('Compra') ?></th><td><?= e(trim($compra['tipo']) . '-' . $compra['numero']) ?></td></tr>
            <tr><th><?= e('Proveedor') ?></th><td><?= e($compra['nombre']) ?></td></tr>
            <tr><th><?= e('Factura del proveedor') ?></th><td><?= e($compra['factura']) ?></td></tr>
            <tr><th><?= e('Fecha') ?></th><td><?= e($compra['fecha']) ?></td></tr>
            <tr><th><?= e('Total') ?></th><td><?= e(formatear_numero((float) $compra['total'])) ?></td></tr>
        </table>
        </div>

        <?php if ($mensaje): ?>
            <p class="error"><?= e($mensaje) ?></p>
        <?php else: ?>
        <form method="post" action="/modulo/compras/devolucion">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="tipo" value="<?= e($compra['tipo']) ?>">
            <input type="hidden" name="numero" value="<?= e($compra['numero']) ?>">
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
                    <th><?= e('Ítem') ?></th><th><?= e('Comprado') ?></th><th><?= e('Devuelto') ?></th><th><?= e('Cantidad a devolver') ?></th>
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
