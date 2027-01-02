<?php
// Invoice print screen: format and, if the company uses a cash register, amount received and change.
// FILE: app/invoices/invoice_cashier.php
$f = $data['factura'];
$total = (float) (trim((string) $f['T604Total']) === '' ? 0 : $f['T604Total']);
$due = invoice_due($f);
?>
<div class="area-content">
    <a class="btn-small" aria-keyshortcuts="F12" href="/modulo/facturas/ver?<?= e(http_build_query($keys)) ?>"><?= e('← Volver a la factura') ?></a>
    <h2><i class="fas fa-print"></i> <?= e('Imprimir factura ' . trim($f['T604Prefijo']) . '-' . trim($f['T604NumFactura'])) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/modulo/facturas/imprimir" target="_blank" class="form-grid" id="caja" data-total="<?= e((string) $due) ?>">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <?php foreach ($keys as $k => $value): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string) $value) ?>"><?php endforeach; ?>
        <label><?= e('Formato') ?>
            <select name="formato">
                <?php foreach (INVOICE_FORMATS as $code => $name): ?>
                    <option value="<?= e($code) ?>"><?= e($name) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?= e('Destino') ?>
            <select name="destino" id="destino">
                <option value="pantalla"><?= e('Pantalla o impresora') ?></option>
                <option value="excel"><?= e('Archivo de Excel') ?></option>
                <option value="word"><?= e('Archivo de Word') ?></option>
            </select>
        </label>
        <p><strong><?= e('Total de la factura') ?>:</strong> <?= e(num_format($total, 2)) ?></p>
        <?php if ($due < $total): ?><p><strong><?= e('A pagar') ?>:</strong> <?= e(num_format($due, 2)) ?></p><?php endif; ?>
        <?php if ($cashier): ?>
            <label><?= e('Valor recibido') ?>
                <input type="number" name="recibido" id="recibido" min="0" step="any" autofocus>
            </label>
            <p><strong><?= e('Cambio') ?>:</strong> <span id="cambio">—</span></p>
        <?php endif; ?>
        <button type="submit" class="btn-principal"><i class="fas fa-print"></i> <?= e('Imprimir') ?></button>
    </form>
    <p class="dim"><?= e('Con «Pantalla o impresora» la factura se abre en una pestaña nueva para imprimirla o guardarla como PDF. Con Excel o Word se descarga un archivo.') ?></p>
</div>
<script src="/resources/cashier.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/cashier.js') ?>"></script>
