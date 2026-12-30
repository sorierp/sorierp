<?php
// Form to return goods of a delivery note: the open quantity of each line and how much comes back.
// FILE: app/remission/form_return.php
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/remisiones/ver?<?= e(http_build_query(['k0' => $note['Empresa'], 'k1' => $note['Numero']])) ?>"><?= e('← Volver a la remisión') ?> <?= e($note['Numero']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Devolver mercancía de la remisión') ?> <?= e($note['Numero']) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <p class="dim"><?= e('Escriba la cantidad que vuelve a la bodega. Solo se puede devolver lo que aún no se ha facturado.') ?></p>
    <form method="post" action="/modulo/remisiones/devolucion">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <input type="hidden" name="k1" value="<?= e($note['Numero']) ?>">
        <div class="table-wrap">
        <table class="content-table">
            <thead><tr><th><?= e('Ítem') ?></th><th><?= e('Código') ?></th><th><?= e('Concepto') ?></th><th><?= e('Bodega') ?></th><th><?= e('Pendiente') ?></th><th><?= e('Devolver') ?></th></tr></thead>
            <tbody>
            <?php foreach ($note['lineas'] as $line): $open = remission_open_qty($line); ?>
                <tr>
                    <td><?= e($line['Consecutivo']) ?></td>
                    <td><?= e($line['Concepto']) ?></td>
                    <td><?= e((string) $line['Nombre']) ?></td>
                    <td><?= e(trim((string) $line['Bodega'])) ?></td>
                    <td class="num"><?= e((string) $open) ?></td>
                    <td><?php if ($open > 0): ?><input type="number" name="devolver[<?= e($line['Consecutivo']) ?>]" value="<?= e(field(((array) ($_POST['devolver'] ?? []))[$line['Consecutivo']] ?? '0')) ?>" min="0" max="<?= e((string) $open) ?>" step="0.01"><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <button type="submit" class="btn-principal"><?= e('Guardar devolución') ?></button>
    </form>
</div>
