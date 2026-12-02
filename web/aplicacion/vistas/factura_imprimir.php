<?php
// Página de impresión de la factura. Es un documento completo, sin el diseño de la aplicación, para imprimirlo o guardarlo como PDF.
// FILE: aplicacion/vistas/factura_imprimir.php
$f = $datos['factura'];
$empresa = $datos['empresa'];
$cliente = $datos['cliente'];
$res = $datos['resolucion'];
$n = static fn($v): float => (float) (trim((string) $v) === '' ? 0 : $v);
$dinero = static fn(float $v): string => formatear_numero($v, 0);
$total = $n($f['T604Total']);
$subtotal = 0.0;
foreach ($datos['lineas'] as $l) {
    $subtotal += $n($l['cantidad']) * $n($l['valor']);
}
$anulada = ($f['T604Cancelado'] ?? 'N') === 'S';
$cambio = factura_cambio($total, $recibido);
?>
<!DOCTYPE html>
<html lang="es-CO">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e('Factura ' . trim($f['T604Prefijo']) . '-' . trim($f['T604NumFactura'])) ?></title>
<link rel="stylesheet" href="/recursos/impresion.css">
</head>
<body class="formato-<?= e($formato) ?>">
<div class="barra-impresion">
    <button type="button" id="imprimir"><?= e('Imprimir') ?></button>
    <a href="/modulo/facturas/ver?<?= e(http_build_query(['k0' => $f['T604CodEmpresa'], 'k1' => $f['T604Prefijo'], 'k2' => $f['T604NumFactura']])) ?>"><?= e('Volver a la factura') ?></a>
</div>
<main class="factura">
    <?php if ($anulada): ?><p class="anulada"><?= e('FACTURA ANULADA') ?></p><?php endif; ?>
    <header>
        <h1><?= e(trim((string) ($empresa['T10Nombre'] ?? ''))) ?></h1>
        <p><?= e('NIT ' . trim((string) ($empresa['T10Nit'] ?? ''))) ?></p>
        <?php foreach (['T10Direccion', 'T10Telefono', 'T10EMail', 'T10WebSite'] as $campo_empresa): if (trim((string) ($empresa[$campo_empresa] ?? '')) !== ''): ?>
            <p><?= e(trim((string) $empresa[$campo_empresa])) ?></p>
        <?php endif; endforeach; ?>
        <?php if (trim((string) ($empresa['T10Resolucion'] ?? '')) !== ''): ?><p class="resolucion"><?= e(trim((string) $empresa['T10Resolucion'])) ?></p><?php endif; ?>
        <?php if ($res): ?>
            <p class="resolucion"><?= e('Resolución N. ' . trim((string) $res['T704Resolucion']) . ' de Fecha: ' . trim((string) $res['T704FechaIni']) . '. Numeración del ' . trim((string) $res['T704NumeroIni']) . ' al ' . trim((string) $res['T704NumeroFin'])) ?></p>
        <?php endif; ?>
    </header>
    <h2><?= e('Factura de venta ' . trim($f['T604Prefijo']) . '-' . trim($f['T604NumFactura'])) ?></h2>
    <dl class="datos">
        <dt><?= e('Fecha') ?></dt><dd><?= e(trim((string) $f['T604Fecha'])) ?></dd>
        <dt><?= e('Cliente') ?></dt><dd><?= e(trim((string) $cliente['nombre'])) ?></dd>
        <dt><?= e('NIT / CC') ?></dt><dd><?= e(trim((string) $cliente['T12Nit'])) ?></dd>
        <?php if ($cliente['direccion'] !== ''): ?><dt><?= e('Dirección') ?></dt><dd><?= e($cliente['direccion']) ?></dd><?php endif; ?>
        <?php if ($cliente['telefono'] !== ''): ?><dt><?= e('Teléfono') ?></dt><dd><?= e($cliente['telefono']) ?></dd><?php endif; ?>
        <dt><?= e('Forma de pago') ?></dt><dd><?= e((string) $f['forma_pago_nombre']) ?></dd>
        <?php if (trim((string) $f['T604FechaVence']) !== '' && trim((string) $f['T604FechaVence']) !== trim((string) $f['T604Fecha'])): ?><dt><?= e('Vence') ?></dt><dd><?= e(trim((string) $f['T604FechaVence'])) ?></dd><?php endif; ?>
        <?php if ((string) $f['vendedor_nombre'] !== ''): ?><dt><?= e('Vendedor') ?></dt><dd><?= e((string) $f['vendedor_nombre']) ?></dd><?php endif; ?>
    </dl>
    <table class="lineas">
        <thead><tr><th><?= e('Código') ?></th><th><?= e('Descripción') ?></th><th class="num"><?= e('Cant.') ?></th><th class="num"><?= e('Valor unit.') ?></th><th class="num"><?= e('IVA %') ?></th><th class="num"><?= e('Total') ?></th></tr></thead>
        <tbody>
        <?php foreach ($datos['lineas'] as $l): $linea_total = $n($l['cantidad']) * $n($l['valor']) + $n($l['iva']) - $n($l['descuento']); ?>
            <tr>
                <td><?= e(trim((string) $l['codigo'])) ?></td><td><?= e((string) $l['nombre']) ?></td>
                <td class="num"><?= e(formatear_numero($n($l['cantidad']), 2)) ?></td><td class="num"><?= e($dinero($n($l['valor']))) ?></td>
                <td class="num"><?= e(formatear_numero($n($l['tarifa']), 0)) ?></td><td class="num"><?= e($dinero($linea_total)) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <dl class="totales">
        <dt><?= e('Subtotal') ?></dt><dd><?= e($dinero($subtotal)) ?></dd>
        <?php if ($n($f['T604TotalDescuento']) > 0): ?><dt><?= e('Descuentos') ?></dt><dd><?= e($dinero($n($f['T604TotalDescuento']))) ?></dd><?php endif; ?>
        <dt><?= e('IVA') ?></dt><dd><?= e($dinero($n($f['T604TotalIVA']))) ?></dd>
        <?php foreach (['T604Retencion' => 'Retención en la fuente', 'T604ReteIVA' => 'Retención de IVA', 'T604ReteICA' => 'Retención de ICA'] as $campo_retencion => $etiqueta_retencion): if ($n($f[$campo_retencion]) > 0): ?>
            <dt><?= e($etiqueta_retencion) ?></dt><dd><?= e($dinero($n($f[$campo_retencion]))) ?></dd>
        <?php endif; endforeach; ?>
        <dt class="total"><?= e('Total') ?></dt><dd class="total"><?= e($dinero($total)) ?></dd>
        <?php if ($recibido !== null): ?>
            <dt><?= e('Recibido') ?></dt><dd><?= e($dinero($recibido)) ?></dd>
            <?php if ($cambio !== null): ?><dt><?= e('Cambio') ?></dt><dd><?= e($dinero($cambio)) ?></dd><?php endif; ?>
        <?php endif; ?>
    </dl>
    <?php if (trim((string) ($f['T604CUFE'] ?? '')) !== ''): ?><p class="cufe"><?= e('CUFE: ' . trim((string) $f['T604CUFE'])) ?></p><?php endif; ?>
    <footer>
        <?php foreach (['T10ObservacionFact1', 'T10ObservacionFact2'] as $campo_pie): if (trim((string) ($empresa[$campo_pie] ?? '')) !== ''): ?>
            <p><?= e(trim((string) $empresa[$campo_pie])) ?></p>
        <?php endif; endforeach; ?>
        <?php if (trim((string) $f['T604Detalle']) !== ''): ?><p><?= e(trim((string) $f['T604Detalle'])) ?></p><?php endif; ?>
    </footer>
</main>
<script src="/recursos/imprimir.js"></script>
</body>
</html>
