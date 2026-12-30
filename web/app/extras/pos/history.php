<?php
// POS history: the latest closed shifts and cash counts, to reprint them.
// FILE: app/extras/pos/history.php
?>
<div class="area-content">
    <p><a class="btn-small" href="/modulo/pos"><?= e('← Volver al Punto de Venta') ?></a></p>
    <h2><i class="fas fa-clock"></i> <?= e('Cierres anteriores') ?></h2>
    <p class="dim"><?= e('Se muestran los 100 más recientes de cada lista.') ?></p>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Turno') ?></th><th><?= e('Cajero') ?></th><th><?= e('Cierre') ?></th><th class="num"><?= e('Diferencia') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($turnos as $t): ?>
            <tr>
                <td><?= e($t['Numero']) ?></td><td><?= e($t['Cajero']) ?></td><td><?= e($t['FechaCierre'] . ' ' . $t['HoraCierre']) ?></td>
                <td class="num"><?= e(num_format((float) $t['Diferencia'], 2)) ?></td>
                <td><a class="btn-small" href="/pos/acta?turno=<?= e(urlencode($t['Numero'])) ?>" target="_blank"><?= e('Imprimir') ?></a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <h3><?= e('Arqueos') ?></h3>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Arqueo') ?></th><th><?= e('Turno') ?></th><th><?= e('Cajero') ?></th><th><?= e('Fecha') ?></th><th class="num"><?= e('Diferencia') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($arqueos as $a): ?>
            <tr>
                <td><?= e($a['Numero']) ?></td><td><?= e($a['Turno']) ?></td><td><?= e($a['Cajero']) ?></td><td><?= e($a['Fecha'] . ' ' . $a['Hora']) ?></td>
                <td class="num"><?= e(num_format((float) $a['Diferencia'], 2)) ?></td>
                <td><a class="btn-small" href="/pos/arqueo?numero=<?= e(urlencode($a['Numero'])) ?>" target="_blank"><?= e('Imprimir') ?></a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
