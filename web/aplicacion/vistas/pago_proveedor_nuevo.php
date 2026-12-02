<?php
// Formulario de pago a proveedor nuevo: primero busque la compra y luego registre el pago. El servidor verifica todo de nuevo.
// FILE: aplicacion/vistas/pago_proveedor_nuevo.php
$o = $anterior ?? [];
$mensaje = null;
if ($compra) {
    if ($compra['anulado'] === 'S') {
        $mensaje = 'La compra está anulada.';
    } elseif ($compra['credito'] !== 'S') {
        $mensaje = 'La compra no es a crédito: no recibe pagos.';
    } elseif (round($s['balance'], 2) <= 0) {
        $mensaje = 'La compra no tiene saldo.';
    }
}
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e('Nuevo pago a proveedor') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form class="busqueda" method="get" action="/modulo/pagos/nuevo">
        <select name="t">
        <?php foreach ($opciones['tipos'] as $x): ?>
            <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $q['t'] ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
        <?php endforeach; ?>
        </select>
        <input type="text" name="y" value="<?= e($q['y']) ?>" placeholder="<?= e('Año') ?>" maxlength="4">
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
            <tr><th><?= e('Fecha de vencimiento') ?></th><td><?= e($compra['vencimiento']) ?></td></tr>
            <tr><th><?= e('Forma de pago') ?></th><td><?= e(trim((string) $compra['pago_nombre'])) ?></td></tr>
            <tr><th><?= e('Deuda') ?></th><td><?= e(formatear_numero($s['deuda'])) ?></td></tr>
            <tr><th><?= e('Pagado') ?></th><td><?= e(formatear_numero($s['pagado'])) ?></td></tr>
            <tr><th><?= e('Devuelto') ?></th><td><?= e(formatear_numero($s['devuelto'])) ?></td></tr>
            <tr><th><?= e('Saldo') ?></th><td><strong><?= e(formatear_numero($s['balance'])) ?></strong></td></tr>
        </table>
        </div>

        <?php if ($mensaje): ?>
            <p class="error"><?= e($mensaje) ?></p>
        <?php else: ?>
        <form method="post" action="/modulo/pagos/nuevo">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="tipo" value="<?= e($compra['tipo']) ?>">
            <input type="hidden" name="anio" value="<?= e($compra['documento_anio']) ?>">
            <input type="hidden" name="numero" value="<?= e($compra['numero']) ?>">
            <div class="cuadricula-formulario">
                <label><?= e('Fecha') ?>
                    <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
                </label>
                <label><?= e('Valor') ?>
                    <input type="number" name="valor" value="<?= e((string) ($o['valor'] ?? round($s['balance'], 2))) ?>" min="0.01" step="0.01">
                </label>
                <label><?= e('Cuenta de pago') ?>
                    <select name="cuenta">
                    <?php $acct = (string) ($o['cuenta'] ?? ''); foreach ($opciones['accounts'] as $c): ?>
                        <option value="<?= e($c['codigo']) ?>"<?= $c['codigo'] === $acct ? ' selected' : '' ?>><?= e(trim($c['nombre'])) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <label><?= e('Documento') ?>
                    <input type="text" name="documento" value="<?= e((string) ($o['documento'] ?? '')) ?>" maxlength="5">
                </label>
                <label class="ancho"><?= e('Observación') ?>
                    <input type="text" name="observacion" value="<?= e((string) ($o['observacion'] ?? '')) ?>" maxlength="255">
                </label>
            </div>
            <button type="submit" class="btn-principal"><?= e('Guardar pago') ?></button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
