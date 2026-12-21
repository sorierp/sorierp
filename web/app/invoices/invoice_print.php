<?php
// Invoice print page. It is a complete document, without the application layout, to print or save as PDF.
// FILE: app/invoices/invoice_print.php
$f = $data['factura'];
$company = $data['empresa'];
$client = $data['cliente'];
$res = $data['resolucion'];
$n = static fn($v): float => (float) (trim((string) $v) === '' ? 0 : $v);
$money = static fn(float $v): string => num_format($v, 2);
$precise = static fn(float $v, int $minimum): string => num_format($v, abs($v - round($v, $minimum)) > 0.00000001 ? 4 : $minimum);
$total = $n($f['T604Total']);
$subtotal = 0.0;
foreach ($data['lineas'] as $l) {
    $subtotal += $n($l['cantidad']) * $n($l['valor']);
}
$cancelled = ($f['T604Cancelado'] ?? 'N') === 'S';
$due = invoice_due($f);
$change = invoice_change($due, $received);
$cash = invoice_pos_cash($data);
?>
<!DOCTYPE html>
<html lang="es-CO">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e('Factura ' . trim($f['T604Prefijo']) . '-' . trim($f['T604NumFactura'])) ?></title>
<link rel="stylesheet" href="/resources/print.css">
</head>
<body class="format-<?= e($format_name) ?>">
<div class="print-bar">
    <button type="button" id="imprimir"><?= e('Imprimir') ?></button>
    <a href="/modulo/facturas/ver?<?= e(http_build_query(['k0' => $f['T604CodEmpresa'], 'k1' => $f['T604Prefijo'], 'k2' => $f['T604NumFactura']])) ?>"><?= e('Volver a la factura') ?></a>
</div>
<main class="invoice">
    <?php if ($cancelled): ?><p class="cancelled"><?= e('FACTURA ANULADA') ?></p><?php endif; ?>
    <header>
        <h1><?= e(trim((string) ($company['T10Nombre'] ?? ''))) ?></h1>
        <p><?= e('NIT ' . trim((string) ($company['T10Nit'] ?? ''))) ?></p>
        <?php foreach (['T10Direccion', 'T10Telefono', 'T10EMail', 'T10WebSite'] as $company_field): if (trim((string) ($company[$company_field] ?? '')) !== ''): ?>
            <p><?= e(trim((string) $company[$company_field])) ?></p>
        <?php endif; endforeach; ?>
        <?php if (trim((string) ($company['T10Resolucion'] ?? '')) !== ''): ?><p class="resolution"><?= e(trim((string) $company['T10Resolucion'])) ?></p><?php endif; ?>
        <?php if ($res): ?>
            <p class="resolution"><?= e('Resolución N. ' . trim((string) $res['T704Resolucion']) . ' de Fecha: ' . trim((string) $res['T704FechaIni']) . '. Numeración del ' . trim((string) $res['T704NumeroIni']) . ' al ' . trim((string) $res['T704NumeroFin'])) ?></p>
        <?php endif; ?>
    </header>
    <h2><?= e('Factura de venta ' . trim($f['T604Prefijo']) . '-' . trim($f['T604NumFactura'])) ?></h2>
    <dl class="data">
        <dt><?= e('Fecha') ?></dt><dd><?= e(trim((string) $f['T604Fecha'])) ?></dd>
        <dt><?= e('Cliente') ?></dt><dd><?= e(trim((string) $client['nombre'])) ?></dd>
        <dt><?= e('NIT / CC') ?></dt><dd><?= e(trim((string) $client['T12Nit'])) ?></dd>
        <?php if ($client['direccion'] !== ''): ?><dt><?= e('Dirección') ?></dt><dd><?= e($client['direccion']) ?></dd><?php endif; ?>
        <?php if ($client['telefono'] !== ''): ?><dt><?= e('Teléfono') ?></dt><dd><?= e($client['telefono']) ?></dd><?php endif; ?>
        <dt><?= e('Forma de pago') ?></dt><dd><?php if (!empty($data['pagos_pos'])): ?>
            <?php foreach ($data['pagos_pos'] as $payment): ?>
                <?= e(POS_LABELS[$payment['Fuente']] ?? $payment['Fuente']) ?> · <?= e($money((float) $payment['Valor'])) ?><br>
            <?php endforeach; ?>
        <?php else: ?>
            <?= e((string) $f['forma_pago_nombre']) ?><?php if ($n($f['T604TotalFormaPago2']) > 0 && trim((string) $f['T604CodFormaPago2']) !== ''): ?> · <?= e($money($n($f['T604TotalFormaPago1']))) ?><br><?= e(trim((string) $f['forma_pago2_nombre']) ?: trim((string) $f['T604CodFormaPago2'])) ?> · <?= e($money($n($f['T604TotalFormaPago2']))) ?><?php endif; ?>
        <?php endif; ?></dd>
        <?php if (trim((string) $f['T604FechaVence']) !== '' && trim((string) $f['T604FechaVence']) !== trim((string) $f['T604Fecha'])): ?><dt><?= e('Vence') ?></dt><dd><?= e(trim((string) $f['T604FechaVence'])) ?></dd><?php endif; ?>
        <?php if ((string) $f['vendedor_nombre'] !== ''): ?><dt><?= e('Vendedor') ?></dt><dd><?= e((string) $f['vendedor_nombre']) ?></dd><?php endif; ?>
    </dl>
    <table class="lines">
        <thead><tr><th><?= e('Código') ?></th><th><?= e('Descripción') ?></th><th class="num"><?= e('Cant.') ?></th><th class="num"><?= e('Valor unit.') ?></th><th class="num"><?= e('IVA %') ?></th><th class="num"><?= e('Total') ?></th></tr></thead>
        <tbody>
        <?php foreach ($data['lineas'] as $l): $line_total = $n($l['cantidad']) * $n($l['valor']) + $n($l['iva']) - $n($l['descuento']); ?>
            <tr>
                <td><?= e(trim((string) $l['codigo'])) ?></td><td><?= e((string) $l['nombre']) ?></td>
                <td class="num"><?= e($precise($n($l['cantidad']), 2)) ?></td><td class="num"><?= e($precise($n($l['valor']), 2)) ?></td>
                <td class="num"><?= e($precise($n($l['tarifa']), 0)) ?></td><td class="num"><?= e($money($line_total)) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <dl class="totals">
        <dt><?= e('Subtotal') ?></dt><dd><?= e($money($subtotal)) ?></dd>
        <?php if ($n($f['T604TotalDescuento']) > 0): ?><dt><?= e('Descuentos') ?></dt><dd><?= e($money($n($f['T604TotalDescuento']))) ?></dd><?php endif; ?>
        <dt><?= e('IVA') ?></dt><dd><?= e($money($n($f['T604TotalIVA']))) ?></dd>
        <?php foreach (['T604Retencion' => 'Retención en la fuente', 'T604ReteIVA' => 'Retención de IVA', 'T604ReteICA' => 'Retención de ICA'] as $withholding_field => $withholding_label): if ($n($f[$withholding_field]) > 0): ?>
            <dt><?= e($withholding_label) ?></dt><dd><?= e($money($n($f[$withholding_field]))) ?></dd>
        <?php endif; endforeach; ?>
        <dt class="total"><?= e('Total') ?></dt><dd class="total"><?= e($money($total)) ?></dd>
        <?php if ($n($f['bono_pagado']) > 0): ?><dt><?= e('Bono aplicado') ?></dt><dd><?= e($money($n($f['bono_pagado']))) ?></dd><?php endif; ?>
        <?php if ($due < $total): ?><dt><?= e('A pagar') ?></dt><dd><?= e($money($due)) ?></dd><?php endif; ?>
        <?php $tip = $data['propina_pos'] ?? null; if ($tip && $n($tip['Valor']) > 0): ?>
            <dt><?= e('Propina voluntaria (' . (POS_LABELS[$tip['Fuente']] ?? $tip['Fuente']) . ')') ?></dt><dd><?= e($money($n($tip['Valor']))) ?></dd>
            <dt><?= e('A pagar con propina') ?></dt><dd><?= e($money($due + $n($tip['Valor']))) ?></dd>
        <?php endif; ?>
        <?php if ($cash !== null): ?>
            <dt><?= e('Recibido en efectivo') ?></dt><dd><?= e($money($cash['received'])) ?></dd>
            <dt><?= e('Cambio') ?></dt><dd><?= e($money($cash['change'])) ?></dd>
        <?php elseif (empty($data['pagos_pos']) && $received !== null): ?>
            <dt><?= e('Recibido') ?></dt><dd><?= e($money($received)) ?></dd>
            <?php if ($change !== null): ?><dt><?= e('Cambio') ?></dt><dd><?= e($money($change)) ?></dd><?php endif; ?>
        <?php endif; ?>
    </dl>
    <p><strong><?= e('Total en letras') ?>:</strong> <?= e(invoice_total_words($total, (string) ($f['T604Moneda'] ?? ''))) ?></p>
    <?php if (trim((string) ($f['T604CUFE'] ?? '')) !== ''): ?><p class="cufe"><?= e('CUFE: ' . trim((string) $f['T604CUFE'])) ?></p><?php endif; ?>
    <footer>
        <?php foreach (['T10ObservacionFact1', 'T10ObservacionFact2'] as $footer_field): if (trim((string) ($company[$footer_field] ?? '')) !== ''): ?>
            <p><?= e(trim((string) $company[$footer_field])) ?></p>
        <?php endif; endforeach; ?>
        <?php if (trim((string) $f['T604Detalle']) !== ''): ?><p><?= e(trim((string) $f['T604Detalle'])) ?></p><?php endif; ?>
    </footer>
</main>
<script src="/resources/print.js"></script>
</body>
</html>
