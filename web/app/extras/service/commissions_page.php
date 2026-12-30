<?php
// Technician settlements and adjustments page.
// FILE: app/extras/service/commissions_page.php
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
$route = '/modulo/ordenes_trabajo/comisiones';
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/ordenes_trabajo"><?= e('Volver a órdenes de trabajo') ?></a>
    <h2><?= e('Liquidaciones y ajustes de técnicos') ?></h2>
    <form method="post" action="<?= e($route) ?>" class="form-grid">
        <?= $token ?>
        <input type="hidden" name="accion" value="liquidar">
        <label><?= e('Documento del técnico') ?> <input name="nit" maxlength="15" required></label>
        <label><?= e('Desde') ?> <input type="date" name="desde" required></label>
        <label><?= e('Hasta') ?> <input type="date" name="hasta" required></label>
        <button class="btn-small"><?= e('Guardar liquidación') ?></button>
    </form>
    <h3><?= e('Ajustes por devoluciones') ?></h3>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Ajuste') ?></th><th><?= e('Fecha') ?></th><th><?= e('Factura y nota crédito') ?></th><th><?= e('Técnico') ?></th><th><?= e('Valor') ?></th><th><?= e('Aplicado') ?></th><th><?= e('Pendiente de aplicar') ?></th><th><?= e('Estado y decisión') ?></th></tr></thead>
        <tbody>
        <?php foreach ($adjustments as $a): ?>
            <tr>
                <td><?= e((string) $a['Id']) ?></td><td><?= e($a['Fecha']) ?></td>
                <td><?= e($a['Prefijo'] . '-' . $a['Factura'] . ' / ' . $a['Agno'] . '-' . $a['Nota']) ?>
                    <?php if ($a['LiquidacionOrigen'] !== null): ?><br><?= e('Liquidación ' . $a['LiquidacionOrigen']) ?><?php endif; ?>
                    <?php if ($a['Original'] !== null): ?><br><?= e('Reversión del ajuste ' . $a['Original']) ?><?php endif; ?></td>
                <td><?= e($a['Nit']) ?></td>
                <td><?= e(num_format((float) $a['Valor'], 2)) ?></td><td><?= e(num_format((float) $a['Aplicado'], 2)) ?></td>
                <td><?= e(num_format($a['Estado'] === 'aprobado' ? (float) $a['Valor'] - (float) $a['Aplicado'] : 0.0, 2)) ?></td>
                <td><?= e(['pendiente' => 'Pendiente de revisión', 'aprobado' => 'Aprobado', 'condonado' => 'Condonado', 'revertido' => 'Revertido'][$a['Estado']]) ?>
                    <?php if ($a['Motivo']): ?><br><?= e($a['Motivo']) ?><?php endif; ?>
                    <?php if ($a['Sentido'] === 'D' && $a['Estado'] !== 'revertido'): ?>
                        <form method="post" action="<?= e($route) ?>">
                            <?= $token ?><input type="hidden" name="id" value="<?= e((string) $a['Id']) ?>">
                            <label><?= e('Motivo o referencia del documento de reversión') ?> <input name="motivo" maxlength="200"></label>
                            <?php if ($a['Estado'] === 'pendiente'): ?>
                                <button class="btn-small" name="accion" value="aprobar"><?= e('Aprobar') ?></button>
                                <button class="btn-small" name="accion" value="condonar"><?= e('Condonar') ?></button>
                            <?php endif; ?>
                            <?php if ($a['Estado'] === 'aprobado' && $a['LiquidacionOrigen'] !== null && (float) $a['Valor'] < (float) $a['Aplicado']): ?>
                                <button class="btn-small" name="accion" value="compensar"><?= e('Compensar antes del pago') ?></button>
                            <?php endif; ?>
                            <button class="btn-small" name="accion" value="revertir"><?= e('Revertir ajuste') ?></button>
                        </form>
                    <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <h3><?= e('Liquidaciones guardadas') ?></h3>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Liquidación') ?></th><th><?= e('Técnico') ?></th><th><?= e('Período') ?></th><th><?= e('Total original') ?></th><th><?= e('Neto a pagar') ?></th><th><?= e('Pago') ?></th></tr></thead>
        <tbody>
        <?php foreach ($settlements as $s): ?>
            <tr><td><details><summary><?= e((string) $s['Id']) ?></summary>
                    <?php foreach ($settlement_lines[$s['Id']] as $line): ?>
                        <p><?= e($line['Ajuste'] === null ? $line['Prefijo'] . '-' . $line['Factura'] : 'Ajuste ' . $line['Ajuste']) ?>
                            <?= e(num_format((float) $line['Valor'], 2)) ?></p>
                    <?php endforeach; ?>
                </details></td>
                <td><?= e($s['Nit']) ?></td><td><?= e($s['Desde'] . ' a ' . $s['Hasta']) ?></td><td><?= e(num_format((float) $s['Total'], 2)) ?></td><td><?= e(num_format((float) $s['Neto'], 2)) ?></td>
                <td><?php if ($s['Pago'] !== null): ?>
                        <?= e($s['FechaPago'] . ' · ' . $s['Pago']) ?>
                    <?php else: ?>
                        <form method="post" action="<?= e($route) ?>">
                            <?= $token ?><input type="hidden" name="id" value="<?= e((string) $s['Id']) ?>">
                            <label><?= e('Referencia del pago realizado') ?> <input name="motivo" maxlength="100" required></label>
                            <button class="btn-small" name="accion" value="pago"><?= e('Registrar pago') ?></button>
                        </form>
                    <?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
