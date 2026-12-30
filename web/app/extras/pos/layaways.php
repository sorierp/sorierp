<?php
// POS layaways: the active ones with their balance, to receive a payment, invoice or cancel, and the last closed ones.
// FILE: app/extras/pos/layaways.php
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
$annuls = $writes && perm('pos', 'anular');
$states = ['A' => 'Activo', 'F' => 'Facturado', 'X' => 'Anulado'];
?>
<div class="area-content">
    <p><a class="btn-small" href="/modulo/pos"><?= e('← Volver al Punto de Venta') ?></a></p>
    <h2><i class="fas fa-boxes-stacked"></i> <?= e('Apartados') ?></h2>
    <p class="dim"><?= e($shift === null ? 'Abra un turno para recibir abonos, facturar o anular.' : 'Un apartado nuevo se hace desde la venta: productos, cliente y «Apartar».') ?></p>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Apartado') ?></th><th><?= e('Fecha') ?></th><th><?= e('Cliente') ?></th><th class="num"><?= e('Total') ?></th><th class="num"><?= e('Abonado') ?></th><th class="num"><?= e('Saldo') ?></th><th><?= e('Estado') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r):
            $balance = round((float) $r['Total'] - (float) $r['abonado'], 2); ?>
            <tr>
                <td><?= e($r['Numero']) ?></td><td><?= e($r['Fecha']) ?></td><td><?= e(trim((string) $r['nombre']) . ' · ' . trim((string) $r['Cliente'])) ?></td>
                <td class="num"><?= e(num_format((float) $r['Total'], 2)) ?></td><td class="num"><?= e(num_format((float) $r['abonado'], 2)) ?></td>
                <td class="num"><?= e($r['Estado'] === 'A' ? num_format($balance, 2) : '') ?></td>
                <td><?= e($states[$r['Estado']] . ($r['Estado'] === 'F' ? ' ' . $r['Prefijo'] . '-' . $r['Factura'] : '')) ?></td>
                <td><a class="btn-small" href="/pos/apartado?numero=<?= e(urlencode($r['Numero'])) ?>" target="_blank"><?= e('Imprimir') ?></a>
                    <?php if ($r['Estado'] === 'A' && $writes && $shift !== null): ?>
                        <?php if ($balance > 0): ?>
                        <form method="post" action="/pos/abonar"><?= $token ?><input type="hidden" name="solicitud" value="<?= e(bin2hex(random_bytes(16))) ?>"><input type="hidden" name="numero" value="<?= e($r['Numero']) ?>">
                            <input type="number" name="valor" min="0.01" step="0.01" value="<?= e((string) $balance) ?>" aria-label="<?= e('Abono') ?>" required>
                            <select name="fuente" aria-label="<?= e('Fuente') ?>"><?php foreach (POS_SOURCES as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
                            <button type="submit" class="btn-small"><?= e('Abonar') ?></button></form>
                        <?php else: ?>
                        <form method="post" action="/pos/apartado-facturar" data-confirmar="<?= e('¿Facturar y entregar el apartado ' . $r['Numero'] . '?') ?>"><?= $token ?><input type="hidden" name="numero" value="<?= e($r['Numero']) ?>"><button type="submit" class="btn-small"><?= e('Facturar y entregar') ?></button></form>
                        <?php endif; ?>
                        <?php if ($annuls): ?>
                        <form method="post" action="/pos/apartado-anular" data-confirmar="<?= e('¿Anular el apartado ' . $r['Numero'] . ' y devolver ' . num_format((float) $r['abonado'], 2) . '?') ?>"><?= $token ?><input type="hidden" name="numero" value="<?= e($r['Numero']) ?>"><button type="submit" class="btn-small"><?= e('Anular y devolver') ?></button></form>
                        <?php endif; ?>
                    <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="8"><?= e('No hay apartados.') ?></td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
