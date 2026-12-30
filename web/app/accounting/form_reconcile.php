<?php
// Bank reconciliation, books against statement: mark the movements that appear in the statement; what stays unmarked is pending.
// FILE: app/accounting/form_reconcile.php
$money = static fn(float $n): string => number_format($n, 2, ',', '.');
$can_save = perm('conciliacion', 'grabar');
$book = (float) ($totals['book'] ?? 0);
$pending = (float) ($totals['pending'] ?? 0);
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/conciliacion"><?= e('← Volver a Conciliación') ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Conciliación bancaria') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="get" action="/modulo/conciliacion/conciliar">
        <div class="form-grid">
            <label><?= e('Cuenta de banco o caja') ?><input type="text" name="cuenta" value="<?= e($account) ?>" maxlength="20" required></label>
            <label><?= e('Corte (dd/mm/aaaa)') ?><input type="text" name="hasta" value="<?= e($to_text) ?>" maxlength="10" required></label>
        </div>
        <button class="btn-small"><?= e('Ver movimientos') ?></button>
    </form>
    <?php if ($rows !== null): ?>
    <?php if (perm('conciliacion', 'imprimir')): ?>
        <p><a class="btn-small" href="/modulo/conciliacion/conciliar?<?= e(http_build_query(['cuenta' => $account, 'hasta' => $to_text, 'exportar' => 'pdf'])) ?>"><?= e('PDF del corte') ?></a></p>
    <?php endif; ?>
    <?php if ($archived && perm('conciliacion', 'reimprimir')): ?>
        <p><a class="btn-small" href="/modulo/conciliacion/conciliar?<?= e(http_build_query(['cuenta' => $account, 'hasta' => $to_text, 'exportar' => 'archivo'])) ?>"><?= e('Abrir copia archivada') ?></a></p>
    <?php endif; ?>
    <?php if ($archived ? perm('conciliacion', 'borrar') : $can_save): ?>
    <form method="post" action="/modulo/conciliacion/conciliar"<?= $archived ? ' data-confirmar="¿Eliminar la copia archivada del corte?"' : '' ?>>
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="cuenta" value="<?= e($account) ?>">
        <input type="hidden" name="hasta" value="<?= e($to_text) ?>">
        <?php if ($archived): ?>
            <button class="btn-small" name="archivo" value="borrar"><?= e('Eliminar copia archivada') ?></button>
        <?php else: ?>
            <button class="btn-small" name="archivo" value="guardar"><?= e('Archivar conciliación guardada') ?></button>
        <?php endif; ?>
    </form>
    <?php endif; ?>
    <form method="post" action="/modulo/conciliacion/conciliar" data-reconcile><input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="cuenta" value="<?= e($account) ?>"><input type="hidden" name="hasta" value="<?= e($to_text) ?>">
        <?php if ($can_save): ?>
        <p class="dim"><?= e('Marque lo que aparece en el extracto del banco. Lo que quede sin marcar es lo pendiente: cheques girados no cobrados y consignaciones en tránsito.') ?></p>
        <?php endif; ?>
        <div class="table-wrap"><table class="content-table"><thead><tr><th></th><th><?= e('Documento') ?></th><th><?= e('Fecha') ?></th><th><?= e('Tercero') ?></th><th><?= e('Débito') ?></th><th><?= e('Crédito') ?></th></tr></thead><tbody>
            <?php foreach ($rows as $r): $key = $r['anio'] . '|' . $r['tipo'] . '|' . $r['numero'] . '|' . $r['consec']; $done = $r['conciliado'] !== '' && $r['conciliado'] !== RECONCILE_NONE; ?>
            <tr><td><input type="checkbox" name="marcar[]" value="<?= e($key) ?>"<?= $done ? ' checked' : '' ?><?= $can_save ? '' : ' disabled' ?>></td><td><?= e($r['tipo'] . '-' . $r['numero']) ?></td><td><?= e($r['fecha']) ?></td><td><?= e($r['nit']) ?></td>
                <td class="num"><?= e($money((float) $r['debito'])) ?></td><td class="num"><?= e($money((float) $r['credito'])) ?></td></tr>
            <?php endforeach; ?>
            <?php foreach ($later as $r): ?>
            <tr><td><?= e('Conciliado el ' . $r['conciliado']) ?></td><td><?= e($r['tipo'] . '-' . $r['numero']) ?></td><td><?= e($r['fecha']) ?></td><td><?= e($r['nit']) ?></td>
                <td class="num"><?= e($money((float) $r['debito'])) ?></td><td class="num"><?= e($money((float) $r['credito'])) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$rows && !$later): ?><tr><td colspan="6"><?= e('No hay movimientos pendientes ni conciliados en este corte.') ?></td></tr><?php endif; ?>
        </tbody></table></div>
        <input type="hidden" name="revision" value="<?= e(reconcile_revision($rows)) ?>">
        <input type="hidden" name="marcas_completas" value="1">
        <p class="totals"><?= e('Saldo en libros al corte') ?>: <strong><?= e($money($book)) ?></strong> ·
            <?= e('Pendiente de conciliar') ?>: <strong><?= e($money($pending)) ?></strong> ·
            <?= e('Saldo en extracto esperado') ?>: <strong><?= e($money($book - $pending)) ?></strong></p>
        <?php if ($rows && $can_save): ?><button class="btn-principal"><?= e('Guardar conciliación') ?></button><?php endif; ?>
    </form>
    <?php endif; ?>
</div>
