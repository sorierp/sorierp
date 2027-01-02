<?php
// Work order form, new or edited. The server checks everything again on save.
// FILE: app/extras/service/form_svcorder.php
$o = $prior ?? [];
$v = static fn(string $k, string $def = ''): string => (string) ($o[$k] ?? $def);
$lines = (array) ($o['concepto'] ?? []);
$rows = max(3, count($lines) + 1);
$route = $number === null ? '/modulo/ordenes_trabajo/nuevo' : '/modulo/ordenes_trabajo/editar';
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/<?= e($module['id']) ?>"><?= e('← Volver a') ?> <?= e($module['nombre']) ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($number === null ? 'Nueva orden de trabajo' : 'Editar orden de trabajo ' . $number) ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

    <form method="post" action="<?= e($route) ?>" id="orden">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <?php if ($number !== null): ?><input type="hidden" name="numero" value="<?= e($number) ?>"><?php endif; ?>
        <div class="form-grid">
            <label><?= e('Fecha') ?>
                <input type="text" name="fecha" value="<?= e($v('fecha', date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa">
            </label>
            <label><?= e('Tercero') ?>
                <input type="text" name="tercero" id="tercero" list="lista-tercero" value="<?= e($v('tercero')) ?>" maxlength="15" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>">
            <?= contact_hint() ?>
            </label>
            <label><?= e('Vendedor') ?>
                <select name="vendedor">
                <?php foreach ($sellers as $x): ?>
                    <option value="<?= e($x['codigo']) ?>"<?= $x['codigo'] === $v('vendedor') ? ' selected' : '' ?>><?= e(trim($x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Técnico') ?>
                <select name="tecnico" id="tecnico">
                <option value=""><?= e('Sin técnico') ?></option>
                <?php foreach ($technicians as $x):
                    $selected = $x['nit'] === $v('tecnico');
                    $percent = $selected ? $v('porcentaje_tecnico', $x['porcentaje']) : $x['porcentaje'];
                    ?>
                    <option value="<?= e($x['nit']) ?>" data-percent="<?= e($percent) ?>"<?= $selected ? ' selected' : '' ?>><?= e(trim((string) $x['nombre'])) ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <label><?= e('Porcentaje del técnico') ?><input type="text" name="porcentaje_tecnico" id="porcentaje-tecnico" value="<?= e($v('porcentaje_tecnico')) ?>" inputmode="decimal" maxlength="6"></label>
            <label><?= e('Responsable') ?><input type="text" name="responsable" value="<?= e($v('responsable')) ?>" maxlength="255"></label>
            <label><?= e('Proyecto') ?><input type="text" name="proyecto" value="<?= e($v('proyecto')) ?>" maxlength="255"></label>
            <label><?= e('Placa') ?><input type="text" name="placa" value="<?= e($v('placa')) ?>" maxlength="10"></label>
            <label><?= e('Marca') ?><input type="text" name="marca" value="<?= e($v('marca')) ?>" maxlength="100"></label>
            <label><?= e('Modelo') ?><input type="text" name="modelo" value="<?= e($v('modelo')) ?>" maxlength="5"></label>
            <label class="wide"><?= e('Detalle') ?><input type="text" name="detalle" value="<?= e($v('detalle')) ?>" maxlength="255"></label>
            <label><input type="checkbox" name="entregado" value="S"<?= $v('entregado') === 'S' ? ' checked' : '' ?>> <?= e('Trabajo entregado') ?></label>
            <label><input type="checkbox" name="facturar" value="S"<?= $v('facturar') === 'S' ? ' checked' : '' ?>> <?= e('Se debe facturar') ?></label>
        </div>

        <h3><?= e('Conceptos de la orden') ?></h3>
        <div class="table-wrap"><table class="content-table" id="lineas">
            <thead><tr><th><?= e('Concepto') ?></th><th><?= e('Cantidad') ?></th><th><?= e('Valor') ?></th><th><?= e('Descuento') ?></th><th><?= e('Observación') ?></th></tr></thead>
            <tbody>
            <?php for ($i = 0; $i < $rows; $i++): ?>
                <tr>
                    <td><input type="text" name="concepto[]" list="lista-concepto" value="<?= e((string) ($lines[$i] ?? '')) ?>" maxlength="20" autocomplete="off"></td>
                    <td><input type="number" name="cantidad[]" value="<?= e((string) ($o['cantidad'][$i] ?? '')) ?>" min="0" step="0.01"></td>
                    <td><input type="number" name="valor[]" value="<?= e((string) ($o['valor'][$i] ?? '')) ?>" min="0" step="any"></td>
                    <td><input type="number" name="descuento[]" value="<?= e((string) ($o['descuento'][$i] ?? '0')) ?>" min="0" step="any"></td>
                    <td><input type="text" name="observacion[]" value="<?= e((string) ($o['observacion'][$i] ?? '')) ?>" maxlength="250"></td>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table></div>
        <datalist id="lista-concepto"></datalist>
        <datalist id="lista-tercero"></datalist>
        <p><button type="button" class="btn-small" id="agregar"><i class="fas fa-plus"></i> <?= e('Agregar concepto') ?></button></p>
        <button type="submit" class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar orden') ?></button>
    </form>
</div>
<script src="/resources/order.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/order.js') ?>"></script>
