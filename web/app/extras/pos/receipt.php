<?php
// POS receipt (80 or 58 mm) and shift closing report. A complete document, without the application layout.
// FILE: app/extras/pos/receipt.php
$money = static fn(float $v): string => num_format($v, 2);
$n = static fn($v): float => (float) (trim((string) $v) === '' ? 0 : $v);
$company = $kind === 'venta' ? $data['empresa'] : $company;
$cancelled = $kind === 'venta' && ($data['factura']['T604Cancelado'] ?? 'N') === 'S';
?>
<!DOCTYPE html>
<html lang="es-CO">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?></title>
<link rel="stylesheet" href="/resources/print.css">
</head>
<body class="format-post">
<div class="print-bar">
    <button type="button" id="imprimir"><?= e('Imprimir') ?></button>
    <a href="/modulo/pos"><?= e('Volver al POS') ?></a>
<?php if ($kind === 'venta' && !empty($mail_on) && !$cancelled): ?>
    <form method="post" action="/pos/correo" class="mail-form">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="k1" value="<?= e($prefix) ?>"><input type="hidden" name="k2" value="<?= e($number) ?>">
        <input type="email" name="correo" maxlength="100" required placeholder="<?= e('correo del cliente') ?>" value="<?= e((string) ($data['cliente']['correo'] ?? '')) ?>">
        <button type="submit"><?= e('Enviar por correo') ?></button>
    </form>
<?php endif; ?>
<?php if (!empty($_SESSION['aviso'])): ?>
    <p class="mail-notice" role="status"><?= e($_SESSION['aviso']) ?></p>
<?php unset($_SESSION['aviso']); endif; ?>
</div>
<main class="invoice">
    <header>
        <?php if (pos_logo_has((int) $u['cliente_id'])): ?><img class="logo" src="/pos/logo" alt=""><?php endif; ?>
        <h1><?= e(trim((string) ($company['T10Nombre'] ?? ''))) ?></h1>
        <p><?= e('NIT ' . trim((string) ($company['T10Nit'] ?? ''))) ?></p>
        <?php foreach (['T10Direccion', 'T10Telefono'] as $company_field): if (trim((string) ($company[$company_field] ?? '')) !== ''): ?>
            <p><?= e(trim((string) $company[$company_field])) ?></p>
        <?php endif; endforeach; ?>
    </header>
<?php if ($cancelled): ?>
    <p class="void"><?= e('VENTA ANULADA') ?></p>
<?php endif; ?>
<?php if ($kind === 'venta'): $f = $data['factura']; $total = $n($f['T604Total']); ?>
    <h2><?= e('Venta POS ' . trim($f['T604Prefijo']) . '-' . trim($f['T604NumFactura'])) ?></h2>
    <p><?= e(trim((string) $f['T604Fecha']) . ' ' . trim((string) $f['T604HoraIni']) . ' · Turno ' . $payments[0]['Turno']) ?></p>
    <?php if (trim((string) $data['cliente']['T12Nit']) !== trim((string) (pos_config($bd)['tercero'] ?? ''))): ?>
        <p><?= e('Cliente: ' . $data['cliente']['nombre'] . ' · ' . trim((string) $data['cliente']['T12Nit'])) ?></p>
    <?php endif; ?>
    <?php foreach ($data['lineas'] as $l): $line_total = $n($l['cantidad']) * $n($l['valor']) + $n($l['iva']) - $n($l['descuento']); ?>
        <p><?= e((string) $l['nombre']) ?></p>
        <dl class="totals"><dt><?= e(num_format($n($l['cantidad']), 2) . ' x ' . $money($n($l['valor']) * (1 + $n($l['tarifa']) / 100))) ?></dt><dd><?= e($money($line_total)) ?></dd></dl>
    <?php endforeach; ?>
    <dl class="totals">
        <dt><?= e('IVA') ?></dt><dd><?= e($money($n($f['T604TotalIVA']))) ?></dd>
        <dt class="total"><?= e('Total') ?></dt><dd class="total"><?= e($money($total)) ?></dd>
    </dl>
    <p><?= e('Son: ' . invoice_total_words($total, (string) ($f['T604Moneda'] ?? ''))) ?></p>
    <p><strong><?= e('Fuente de pago') ?></strong></p>
    <dl class="totals">
        <?php foreach ($payments as $p): ?>
            <dt><?= e(POS_LABELS[$p['Fuente']] ?? $p['Fuente']) ?></dt><dd><?= e($money($n($p['Valor']))) ?></dd>
            <?php if ($p['Fuente'] === 'contado'): ?>
                <dt><?= e('Recibido') ?></dt><dd><?= e($money($n($p['Recibido']))) ?></dd>
                <dt><?= e('Cambio') ?></dt><dd><?= e($money($n($p['Cambio']))) ?></dd>
            <?php endif; ?>
        <?php endforeach; ?>
    </dl>
    <?php if ($payments[0]['Fuente'] === 'credito'): ?>
        <p><?= e('Vence: ' . trim((string) $f['T604FechaVence'])) ?></p>
        <p><?= e('Firma del cliente: ______________') ?></p>
    <?php endif; ?>
    <footer><p><?= e('Gracias por su compra') ?></p></footer>
<?php else: ?>
    <h2><?= e('Acta de cierre · Turno ' . $shift['Numero']) ?></h2>
    <p><?= e('Cajero: ' . trim((string) $shift['Cajero'])) ?></p>
    <p><?= e('Apertura: ' . $shift['Fecha'] . ' ' . $shift['Hora']) ?></p>
    <p><?= e('Cierre: ' . trim((string) $shift['FechaCierre']) . ' ' . trim((string) $shift['HoraCierre'])) ?></p>
    <p><strong><?= e('Ventas por fuente') ?> (<?= e((string) $totals['ventas']) ?>)</strong></p>
    <dl class="totals">
        <?php foreach ($totals['fuentes'] as $source => $value): ?><dt><?= e(POS_LABELS[$source] ?? $source) ?></dt><dd><?= e($money($value)) ?></dd><?php endforeach; ?>
        <dt class="total"><?= e('Total ventas') ?></dt><dd class="total"><?= e($money($totals['total'])) ?></dd>
    </dl>
    <p><strong><?= e('Conteo de efectivo') ?></strong></p>
    <dl class="totals">
        <?php foreach (explode(',', trim((string) $shift['Conteo'])) as $pair): if (!preg_match('/^(\d+):(\d+)$/D', $pair, $m)) { continue; } ?>
            <dt><?= e('$ ' . num_format((float) $m[1], 0) . ' x ' . $m[2]) ?></dt><dd><?= e($money((float) $m[1] * (int) $m[2])) ?></dd>
        <?php endforeach; ?>
    </dl>
    <dl class="totals">
        <dt><?= e('Base inicial') ?></dt><dd><?= e($money($n($shift['Base']))) ?></dd>
        <?php if ($returned > 0): ?><dt><?= e('Devoluciones en efectivo') ?></dt><dd><?= e($money($returned)) ?></dd><?php endif; ?>
        <dt><?= e('Efectivo esperado') ?></dt><dd><?= e($money($n($shift['Esperado']))) ?></dd>
        <dt><?= e('Efectivo contado') ?></dt><dd><?= e($money($n($shift['Contado']))) ?></dd>
        <dt class="total"><?= e($n($shift['Diferencia']) < 0 ? 'Faltante' : ($n($shift['Diferencia']) > 0 ? 'Sobrante' : 'Diferencia')) ?></dt><dd class="total"><?= e($money(abs($n($shift['Diferencia'])))) ?></dd>
    </dl>
    <footer><p><?= e('Firma del cajero: ____________________') ?></p></footer>
<?php endif; ?>
</main>
<script src="/resources/print.js"></script>
<script src="/resources/pos_receipt.js"></script>
</body>
</html>
