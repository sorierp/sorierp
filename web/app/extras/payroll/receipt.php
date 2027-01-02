<?php
// Pay slip of one employee and period. Complete page without the application layout, to print or save as PDF.
// FILE: app/extras/payroll/receipt.php
$money = static fn(float $n): string => number_format($n, 2, ',', '.');
$p = $d['periodo'];
?>
<!DOCTYPE html>
<html lang="es-CO">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e('Desprendible ' . $d['nit'] . ' · ' . trim($p['T138Nombre'])) ?></title>
<link rel="stylesheet" href="/resources/print.css?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/print.css') ?>">
</head>
<body class="format-carta">
<div class="print-bar">
    <button type="button" id="imprimir"><?= e('Imprimir') ?></button>
    <a href="/nomina/liquidar?p=<?= e(urlencode(trim($p['T138Codigo']))) ?>"><?= e('Volver a la liquidación') ?></a>
</div>
<div class="invoice">
    <header>
        <h1><?= e(trim((string) $d['empresa']['T10Nombre'])) ?></h1>
        <p><?= e(trim((string) $d['empresa']['T10Nit'])) ?></p>
        <h2><?= e('Desprendible de nómina') ?></h2>
    </header>
    <dl>
        <dt><?= e('Funcionario') ?></dt><dd><?= e($d['empleado']) ?></dd>
        <dt><?= e('Documento') ?></dt><dd><?= e($d['nit']) ?></dd>
        <dt><?= e('Período') ?></dt><dd><?= e(trim($p['T138Nombre']) . ' (' . trim($p['T138FechaIni']) . ' a ' . trim($p['T138FechaFin']) . ')') ?></dd>
    </dl>
    <table>
        <thead><tr><th><?= e('Concepto') ?></th><th class="num"><?= e('Devengado') ?></th><th class="num"><?= e('Deducido') ?></th><th class="num"><?= e('Informativo') ?></th></tr></thead>
        <tbody>
        <?php foreach ($d['lineas'] as $l):
            $ret = payroll_num($l['T140ValorDevengado']); $ded = payroll_num($l['T140ValorDeducido']); $other = payroll_num($l['T140ValorOtro']); ?>
            <tr><td><?= e(trim($l['nombre'])) ?></td>
                <td class="num"><?= $ret != 0.0 ? e($money($ret)) : '' ?></td>
                <td class="num"><?= $ded != 0.0 ? e($money($ded)) : '' ?></td>
                <td class="num"><?= $other != 0.0 ? e($money($other)) : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <dl class="totals">
        <dt><?= e('Total devengado') ?></dt><dd><?= e($money($d['devengado'])) ?></dd>
        <dt><?= e('Total deducido') ?></dt><dd><?= e($money($d['deducido'])) ?></dd>
        <dt class="total"><?= e('Neto a pagar') ?></dt><dd class="total"><?= e($money($d['devengado'] - $d['deducido'])) ?></dd>
    </dl>
    <footer><p><?= e('Recibí: ____________________') ?></p></footer>
</div>
<script src="/resources/print.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/print.js') ?>"></script>
</body>
</html>
