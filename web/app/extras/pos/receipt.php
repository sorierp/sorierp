<?php
// POS receipt (80 or 58 mm), closing report, X cut, cash count and voucher. A complete document, without the application layout.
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
<link rel="stylesheet" href="/resources/print.css?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/print.css') ?>">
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
    <?php // The result of the email belongs to this receipt only
    if (field($_GET['correo'] ?? '') === '1') { unset($_SESSION['aviso']); } ?>
<?php endif; ?>
</div>
<main class="invoice">
    <header>
        <?php if (pos_logo_has((int) $u['cliente_id'])): ?><img class="logo" src="/pos/logo" alt=""><?php endif; ?>
        <h1><?= e(trim((string) ($company['T10Nombre'] ?? ''))) ?></h1>
        <p><?= e('NIT ' . trim((string) ($company['T10Nit'] ?? ''))) ?></p>
        <?php foreach (['T10Direccion', 'T10Telefono'] as $company_field): if (trim((string) ($company[$company_field] ?? '')) !== ''): ?>
            <p><?= e(trim((string) $company[$company_field])) ?></p>
        <?php endif; endforeach; ?>
        <?php if ($kind === 'venta' && $data['resolucion']): ?><p><?= e(invoice_resolution_text($data['resolucion'])) ?></p><?php endif; ?>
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
        <p><?= e(trim((string) $l['codigo']) . ' ' . $l['nombre']) ?></p>
        <dl class="totals"><dt><?= e(num_format($n($l['cantidad']), 2) . ' x ' . $money($n($l['valor']) * (1 + $n($l['tarifa']) / 100))) ?></dt><dd><?= e($money($line_total)) ?></dd><?php if ($n($l['descuento']) > 0): ?><dt><?= e('Descuento incluido') ?></dt><dd><?= e($money(discount_with_vat($n($l['cantidad']), $n($l['valor']), $n($l['tarifa']), $n($l['iva']), $n($l['descuento'])))) ?></dd><?php endif; ?></dl>
    <?php endforeach; ?>
    <dl class="totals">
        <dt><?= e('IVA') ?></dt><dd><?= e($money($n($f['T604TotalIVA']))) ?></dd>
        <dt class="total"><?= e('Total') ?></dt><dd class="total"><?= e($money($total)) ?></dd>
    </dl>
    <p><?= e('Son: ' . invoice_total_words($total, (string) ($f['T604Moneda'] ?? ''))) ?></p>
    <?php if (trim((string) ($f['T604CUFE'] ?? '')) !== ''): ?><p class="cufe"><?= e('CUFE: ' . trim((string) $f['T604CUFE'])) ?></p><?php endif; ?>
    <?php if (!empty($tip)): ?>
        <dl class="totals"><dt><?= e('Propina voluntaria (' . (POS_LABELS[$tip['Fuente']] ?? $tip['Fuente']) . ')') ?></dt><dd><?= e($money($n($tip['Valor']))) ?></dd>
            <dt class="total"><?= e('Total a pagar') ?></dt><dd class="total"><?= e($money($total + $n($tip['Valor']))) ?></dd></dl>
    <?php endif; ?>
    <p><strong><?= e('Fuente de pago') ?></strong></p>
    <dl class="totals">
        <?php foreach ($payments as $p): ?>
            <dt><?= e(POS_LABELS[$p['Fuente']] ?? $p['Fuente']) ?></dt><dd><?= e($money($n($p['Valor']))) ?></dd>
            <?php if ($p['Fuente'] === 'contado' || $n($p['Recibido']) > 0): ?>
                <dt><?= e('Recibido en efectivo') ?></dt><dd><?= e($money($n($p['Recibido']))) ?></dd>
                <dt><?= e('Cambio') ?></dt><dd><?= e($money($n($p['Cambio']))) ?></dd>
            <?php endif; ?>
        <?php endforeach; ?>
    </dl>
    <?php if ($payments[0]['Fuente'] === 'credito'): ?>
        <p><?= e('Vence: ' . trim((string) $f['T604FechaVence'])) ?></p>
        <p><?= e('Firma del cliente: ______________') ?></p>
    <?php endif; ?>
    <footer>
        <?php $footers = array_filter([trim((string) ($company['T10ObservacionFact1'] ?? '')), trim((string) ($company['T10ObservacionFact2'] ?? ''))]); ?>
        <?php foreach ($footers ?: ['Gracias por su compra'] as $footer_text): ?><p><?= e($footer_text) ?></p><?php endforeach; ?>
    </footer>
<?php elseif ($kind === 'vale'): ?>
    <h2><?= e(($record['Tipo'] === 'E' ? 'Vale de entrada ' : 'Vale de salida ') . $record['Numero']) ?></h2>
    <?php if ($record['Estado'] !== 'A'): ?><p class="void"><?= e('VALE ANULADO') ?></p><?php endif; ?>
    <p><?= e($record['Fecha'] . ' ' . $record['Hora'] . ' · Turno ' . $record['Turno']) ?></p>
    <p><?= e('Cajero: ' . trim((string) $record['Cajero'])) ?></p>
    <p><?= e('Emitido a: ' . $record['Persona']) ?></p>
    <p><?= e('Motivo: ' . $record['Motivo']) ?></p>
    <dl class="totals"><dt class="total"><?= e('Valor') ?></dt><dd class="total"><?= e($money($n($record['Valor']))) ?></dd></dl>
    <footer><p><?= e('Firma: ____________________') ?></p></footer>
<?php elseif ($kind === 'apartado'): ?>
    <h2><?= e('Apartado ' . $record['Numero']) ?></h2>
    <p class="void"><?= e('NO ES UNA FACTURA') ?></p>
    <?php if ($record['Estado'] === 'X'): ?><p class="void"><?= e('APARTADO ANULADO') ?></p><?php endif; ?>
    <?php if ($record['Estado'] === 'F'): ?><p><?= e('Facturado: ' . $record['Prefijo'] . '-' . $record['Factura']) ?></p><?php endif; ?>
    <p><?= e($record['Fecha'] . ' ' . $record['Hora']) ?></p>
    <p><?= e('Cliente: ' . trim((string) $record['nombre']) . ' · ' . trim((string) $record['Cliente'])) ?></p>
    <dl class="totals">
        <?php foreach ($record['lineas'] as $line): ?>
            <dt><?= e(value_format((string) (float) $line['Cantidad'], 'dinero') . ' x ' . $line['nombre']) ?></dt><dd><?= e($money($n($line['Cantidad']) * $n($line['Precio']) - $n($line['Descuento']))) ?></dd>
        <?php endforeach; ?>
        <dt class="total"><?= e('Total') ?></dt><dd class="total"><?= e($money($n($record['Total']))) ?></dd>
    </dl>
    <p><strong><?= e('Abonos') ?></strong></p>
    <dl class="totals">
        <?php foreach ($record['abonos'] as $pay): ?>
            <dt><?= e($pay['Fecha'] . ' ' . (POS_LABELS[$pay['Fuente']] ?? $pay['Fuente']) . ($n($pay['Valor']) < 0 ? ' (devuelto)' : '')) ?></dt><dd><?= e($money($n($pay['Valor']))) ?></dd>
        <?php endforeach; ?>
        <dt><?= e('Abonado') ?></dt><dd><?= e($money($record['abonado'])) ?></dd>
        <?php if ($record['Estado'] === 'A'): ?><dt class="total"><?= e('Saldo') ?></dt><dd class="total"><?= e($money($n($record['Total']) - $record['abonado'])) ?></dd><?php endif; ?>
    </dl>
    <footer><p><?= e('Firma del cliente: ____________________') ?></p></footer>
<?php else:
    // A cash count prints what was saved; the X cut and the closing report print the sales of the shift
    $saved = $kind === 'arqueo' ? $record : $shift; ?>
    <?php if ($kind === 'arqueo'): ?>
        <h2><?= e('Arqueo ' . $record['Numero'] . ' · Turno ' . $record['Turno']) ?></h2>
        <p><?= e('Cajero: ' . trim((string) $record['Cajero'])) ?></p>
        <p><?= e($record['Fecha'] . ' ' . $record['Hora']) ?></p>
    <?php else: ?>
        <h2><?= e(($kind === 'corte' ? 'Corte X' : 'Acta de cierre') . ' · Turno ' . $shift['Numero']) ?></h2>
        <p><?= e('Cajero: ' . trim((string) $shift['Cajero'])) ?></p>
        <p><?= e('Apertura: ' . $shift['Fecha'] . ' ' . $shift['Hora']) ?></p>
        <p><?= e($kind === 'corte' ? 'Corte: ' . date('d/m/Y H:i:s') : 'Cierre: ' . trim((string) $shift['FechaCierre']) . ' ' . trim((string) $shift['HoraCierre'])) ?></p>
        <p><strong><?= e('Ventas por fuente') ?> (<?= e((string) $totals['ventas']) ?>)</strong></p>
        <dl class="totals">
            <?php foreach ($totals['fuentes'] as $source => $value): ?><dt><?= e(POS_LABELS[$source] ?? $source) ?></dt><dd><?= e($money($value)) ?></dd><?php endforeach; ?>
            <dt class="total"><?= e('Total ventas') ?></dt><dd class="total"><?= e($money($totals['total'])) ?></dd>
        </dl>
    <?php endif; ?>
    <?php if ($kind !== 'corte'): ?>
        <p><strong><?= e('Conteo de efectivo') ?></strong></p>
        <dl class="totals">
            <?php foreach (explode(',', trim((string) $saved['Conteo'])) as $pair): if (!preg_match('/^(\d+):(\d+)$/D', $pair, $m)) { continue; } ?>
                <dt><?= e('$ ' . num_format((float) $m[1], 0) . ' x ' . $m[2]) ?></dt><dd><?= e($money((float) $m[1] * (int) $m[2])) ?></dd>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
    <dl class="totals">
        <?php if ($kind !== 'arqueo'): ?>
            <dt><?= e('Base inicial') ?></dt><dd><?= e($money($n($shift['Base']))) ?></dd>
            <?php if ($moves['E'] > 0): ?><dt><?= e('Entradas de dinero') ?></dt><dd><?= e($money($moves['E'])) ?></dd><?php endif; ?>
            <?php if ($moves['S'] > 0): ?><dt><?= e('Salidas de dinero') ?></dt><dd><?= e($money($moves['S'])) ?></dd><?php endif; ?>
            <?php if ($returned > 0): ?><dt><?= e('Devoluciones en efectivo') ?></dt><dd><?= e($money($returned)) ?></dd><?php endif; ?>
            <?php if ($layaway_money['contado'] != 0): ?><dt><?= e('Abonos de apartados en efectivo') ?></dt><dd><?= e($money($layaway_money['contado'])) ?></dd><?php endif; ?>
            <?php if ($tip_money['contado'] != 0): ?><dt><?= e('Propinas en efectivo') ?></dt><dd><?= e($money($tip_money['contado'])) ?></dd><?php endif; ?>
            <?php if ($tip_money['otros'] != 0): ?><dt><?= e('Propinas por otros medios') ?></dt><dd><?= e($money($tip_money['otros'])) ?></dd><?php endif; ?>
            <?php if ($layaway_money['otros'] != 0): ?><dt><?= e('Abonos de apartados por otros medios') ?></dt><dd><?= e($money($layaway_money['otros'])) ?></dd><?php endif; ?>
        <?php endif; ?>
        <dt><?= e('Efectivo esperado') ?></dt><dd><?= e($money($kind === 'arqueo' ? $n($record['Esperado']) : $expected)) ?></dd>
        <?php if ($kind !== 'corte'): ?>
            <dt><?= e('Efectivo contado') ?></dt><dd><?= e($money($n($saved['Contado']))) ?></dd>
            <dt class="total"><?= e($n($saved['Diferencia']) < 0 ? 'Faltante' : ($n($saved['Diferencia']) > 0 ? 'Sobrante' : 'Diferencia')) ?></dt><dd class="total"><?= e($money(abs($n($saved['Diferencia'])))) ?></dd>
        <?php endif; ?>
    </dl>
    <?php if ($kind === 'arqueo' && trim((string) $record['Nota']) !== ''): ?><p><?= e('Nota: ' . $record['Nota']) ?></p><?php endif; ?>
    <?php if ($kind !== 'corte'): ?><footer><p><?= e('Firma del cajero: ____________________') ?></p></footer><?php endif; ?>
<?php endif; ?>
</main>
<script src="/resources/print.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/print.js') ?>"></script>
<script src="/resources/pos_receipt.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/pos_receipt.js') ?>"></script>
</body>
</html>
