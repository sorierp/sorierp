<?php
// Printed voucher of a salary advance. Complete page without the application layout, to print or save as PDF.
// FILE: app/extras/payroll/voucher_print.php
$company = $bd->prepare('SELECT T10Nombre, T10Nit FROM T10EMPRESA WHERE T10CodEmpresa = ?');
$company->execute([company_code($bd)]);
$company = $company->fetch();
?>
<!DOCTYPE html>
<html lang="es-CO">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e('Vale de anticipo ' . $voucher['Numero']) ?></title>
<link rel="stylesheet" href="/resources/print.css?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/print.css') ?>">
</head>
<body class="format-carta">
<div class="print-bar">
    <button type="button" id="imprimir"><?= e('Imprimir') ?></button>
    <a href="/nomina/vales"><?= e('Volver a los vales') ?></a>
</div>
<div class="invoice">
    <header>
        <h1><?= e(trim((string) $company['T10Nombre'])) ?></h1>
        <p><?= e(trim((string) $company['T10Nit'])) ?></p>
        <h2><?= e('Vale de anticipo ' . $voucher['Numero'] . ($voucher['Anulado'] === 'S' ? ' (ANULADO)' : '')) ?></h2>
    </header>
    <dl>
        <dt><?= e('Fecha') ?></dt><dd><?= e($voucher['Fecha']) ?></dd>
        <dt><?= e('Funcionario') ?></dt><dd><?= e(trim((string) $voucher['nombre'])) ?></dd>
        <dt><?= e('Documento') ?></dt><dd><?= e($voucher['Nit']) ?></dd>
        <dt><?= e('Se descuenta en') ?></dt><dd><?= e((string) $voucher['periodo_nombre']) ?></dd>
        <dt><?= e('Motivo') ?></dt><dd><?= e($voucher['Motivo']) ?></dd>
        <dt><?= e('Comprobante contable') ?></dt><dd><?= e($voucher['TipoDoc'] . '-' . $voucher['Documento'] . ' de ' . $voucher['Agno']) ?></dd>
    </dl>
    <dl class="totals">
        <dt class="total"><?= e('Valor') ?></dt><dd class="total"><?= e(number_format((float) $voucher['Valor'], 2, ',', '.')) ?></dd>
    </dl>
    <footer><p><?= e('Recibí: ____________________') ?></p></footer>
</div>
<script src="/resources/print.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/print.js') ?>"></script>
</body>
</html>
