<?php
// Pantalla de impresión de la factura: formato y, si la empresa maneja registradora, valor recibido y cambio.
// FILE: aplicacion/vistas/factura_caja.php
$f = $datos['factura'];
$total = (float) (trim((string) $f['T604Total']) === '' ? 0 : $f['T604Total']);
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/facturas/ver?<?= e(http_build_query($claves)) ?>"><?= e('← Volver a la factura') ?></a>
    <h2><i class="fas fa-print"></i> <?= e('Imprimir factura ' . trim($f['T604Prefijo']) . '-' . trim($f['T604NumFactura'])) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/modulo/facturas/imprimir" target="_blank" class="cuadricula-formulario" id="caja" data-total="<?= e((string) $total) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <?php foreach ($claves as $k => $valor): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string) $valor) ?>"><?php endforeach; ?>
        <label><?= e('Formato') ?>
            <select name="formato">
                <?php foreach (FORMATOS_FACTURA as $codigo => $nombre): ?>
                    <option value="<?= e($codigo) ?>"><?= e($nombre) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <p><strong><?= e('Total de la factura') ?>:</strong> <?= e(formatear_numero($total, 0)) ?></p>
        <?php if ($registradora): ?>
            <label><?= e('Valor recibido') ?>
                <input type="number" name="recibido" id="recibido" min="0" step="any" autofocus>
            </label>
            <p><strong><?= e('Cambio') ?>:</strong> <span id="cambio">—</span></p>
        <?php endif; ?>
        <button type="submit" class="btn-principal"><i class="fas fa-print"></i> <?= e('Imprimir') ?></button>
    </form>
    <p class="atenuado"><?= e('La factura se abre en una pestaña nueva para imprimirla o guardarla como PDF.') ?></p>
</div>
<script src="/recursos/caja.js"></script>
