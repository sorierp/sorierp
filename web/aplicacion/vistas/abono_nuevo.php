<?php
// Formulario de abono nuevo: primero busque la factura y luego registre el abono. El servidor verifica todo de nuevo.
// FILE: aplicacion/vistas/abono_nuevo.php
$o = $anterior ?? [];
$mensaje = null;
if ($factura) {
    if ($factura['anulado_flag'] === 'S') {
        $mensaje = 'La factura está anulada.';
    } elseif ($factura['credito'] !== 'S') {
        $mensaje = 'La factura no es de crédito: no recibe abonos.';
    } elseif (round($factura['balance'], 2) <= 0) {
        $mensaje = 'La factura no tiene saldo.';
    }
}
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e('Nuevo abono') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form class="busqueda" method="get" action="/modulo/cobros/nuevo">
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
            <tr><th><?= e('Fecha de vencimiento') ?></th><td><?= e($factura['vencimiento']) ?></td></tr>
            <tr><th><?= e('Forma de pago') ?></th><td><?= e(trim((string) $factura['pago'])) ?></td></tr>
            <tr><th><?= e('Total') ?></th><td><?= e(formatear_numero((float) $factura['total'])) ?></td></tr>
            <tr><th><?= e('Pagado') ?></th><td><?= e(formatear_numero((float) trim((string) $factura['pagado']))) ?></td></tr>
            <tr><th><?= e('Saldo') ?></th><td><strong><?= e(formatear_numero($factura['balance'])) ?></strong></td></tr>
        </table>
        </div>

        <?php if ($mensaje): ?>
            <p class="error"><?= e($mensaje) ?></p>
        <?php else: ?>
        <form method="post" action="/modulo/cobros/nuevo">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="prefijo" value="<?= e($factura['prefijo']) ?>">
            <input type="hidden" name="numero" value="<?= e($factura['numero']) ?>">
            <div class="cuadricula-formulario">
                <label><?= e('Fecha') ?>
                    <input type="text" name="fecha" value="<?= e((string) ($o['fecha'] ?? date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
                </label>
                <label><?= e('Valor') ?>
                    <input type="number" name="valor" value="<?= e((string) ($o['valor'] ?? round($factura['balance'], 2))) ?>" min="0.01" step="0.01">
                </label>
                <label><?= e('Cuenta de pago') ?>
                    <select name="cuenta">
                    <?php $acct = (string) ($o['cuenta'] ?? ''); foreach ($opciones['accounts'] as $c): ?>
                        <option value="<?= e($c['codigo']) ?>"<?= $c['codigo'] === $acct ? ' selected' : '' ?>><?= e(trim($c['nombre'])) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <label><?= e('Prefijo del abono') ?>
                    <select name="abono_prefijo">
                    <?php $abono_prefijo = (string) ($o['abono_prefijo'] ?? $opciones['ultimo_prefijo']); foreach ($opciones['prefijos'] as $p): ?>
                        <option value="<?= e($p['codigo']) ?>"<?= $p['codigo'] === $abono_prefijo ? ' selected' : '' ?>><?= e($p['codigo'] . ' ' . trim($p['nombre'])) ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
                <label class="ancho"><?= e('Observación') ?>
                    <input type="text" name="observacion" value="<?= e((string) ($o['observacion'] ?? '')) ?>" maxlength="255">
                </label>
            </div>
            <button type="submit" class="btn-principal"><?= e('Guardar abono') ?></button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
