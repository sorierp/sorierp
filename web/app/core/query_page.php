<?php
// Query builder: tables, fields, functions, conditions, saved query and result. The server builds and checks the query.
// FILE: app/core/query_page.php
$tables = $definition['tablas'];
$chosen = array_column($definition['campos'], null, 'campo');
$references = [];
foreach ($tables as $t) {
    foreach ($schema[$t] ?? [] as $column) {
        $references[] = $t . '.' . $column;
    }
}
$conditions = $definition['condiciones'] ?: [['izq' => '', 'op' => '=', 'tipo' => 'valor', 'der' => '']];
while (count($conditions) < min(QUERY_MAXCONDS, count($definition['condiciones']) + 1)) {
    $conditions[] = ['izq' => '', 'op' => '=', 'tipo' => 'valor', 'der' => ''];
}
?>
<div class="area-content">
    <a class="btn-small" href="/informes"><?= e('← Volver a Informes') ?></a>
    <h2><i class="fas fa-magnifying-glass-chart"></i> <?= e('Consultador') ?></h2>
    <p class="dim"><?= e('Arme una consulta de solo lectura: elija las tablas, los campos, las funciones y las condiciones. Se muestran hasta 5.000 filas.') ?></p>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($query_notice): ?><p class="notice"><?= e($query_notice) ?></p><?php endif; ?>

    <?php if ($saved_list): ?>
        <h3><?= e('Consultas guardadas') ?></h3>
        <ul>
        <?php foreach ($saved_list as $g): ?>
            <li><a href="/consultador?id=<?= (int) $g['id'] ?>"><?= e($g['nombre']) ?></a> <span class="dim"><?= e($g['usuario'] . ' · ' . $g['creado']) ?></span>
                <?php if (perm('consultador', 'borrar')): ?>
                <form method="post" action="/consultador" class="online" data-confirmar="<?= e('¿Eliminar esta consulta guardada?') ?>">
                    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="eliminar"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                    <button type="submit" class="btn-small"><?= e('Eliminar') ?></button>
                </form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <form method="post" action="/consultador">
        <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <h3><?= e('1. Tablas') ?></h3>
        <label><?= e('Tablas (hasta 3; mantenga Ctrl para elegir varias)') ?>
            <select name="tablas[]" multiple size="8">
                <?php foreach (array_keys($schema) as $table_name): ?>
                    <option value="<?= e($table_name) ?>"<?= in_array($table_name, $tables, true) ? ' selected' : '' ?>><?= e($table_name) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" name="accion" value="actualizar" class="btn-small"><?= e('Mostrar campos') ?></button>

        <?php if ($tables): ?>
        <h3><?= e('2. Campos') ?></h3>
        <div class="table-wrap field-list">
            <?php foreach ($references as $reference): ?>
                <label class="chk-field"><input type="checkbox" name="elegidos[]" value="<?= e($reference) ?>"<?= isset($chosen[$reference]) ? ' checked' : '' ?>> <?= e($reference) ?></label>
            <?php endforeach; ?>
        </div>
        <button type="submit" name="accion" value="actualizar" class="btn-small"><?= e('Actualizar campos elegidos') ?></button>

        <?php if ($chosen): ?>
        <h3><?= e('3. Funciones, orden y títulos') ?></h3>
        <div class="table-wrap">
        <table class="content-table">
            <thead><tr><th><?= e('Campo') ?></th><th><?= e('Función') ?></th><th><?= e('Orden') ?></th><th><?= e('Título') ?></th></tr></thead>
            <tbody>
            <?php foreach ($chosen as $reference => $cfg): ?>
                <tr>
                    <td><?= e($reference) ?></td>
                    <td><select name="cfg_funcion[<?= e($reference) ?>]"><?php foreach (QUERY_FUNCS as $value => $label): ?><option value="<?= e($value) ?>"<?= $cfg['funcion'] === $value ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
                    <td><select name="cfg_orden[<?= e($reference) ?>]"><?php foreach (['' => 'Sin orden', 'asc' => 'Ascendente', 'desc' => 'Descendente'] as $value => $label): ?><option value="<?= e($value) ?>"<?= $cfg['orden'] === $value ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
                    <td><input type="text" name="cfg_titulo[<?= e($reference) ?>]" value="<?= e($cfg['titulo']) ?>" maxlength="60"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>

        <h3><?= e('4. Condiciones') ?></h3>
        <div class="table-wrap">
        <table class="content-table">
            <tbody>
            <?php foreach ($conditions as $i => $c): ?>
                <tr>
                    <td><select name="cond_izq[]"><option value=""></option><?php foreach ($references as $reference): ?><option value="<?= e($reference) ?>"<?= $c['izq'] === $reference ? ' selected' : '' ?>><?= e($reference) ?></option><?php endforeach; ?></select></td>
                    <td><select name="cond_op[]"><?php foreach (QUERY_OPERATORS as $value => $label): ?><option value="<?= e($value) ?>"<?= $c['op'] === $value ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
                    <td><select name="cond_tipo[]"><option value="valor"<?= $c['tipo'] === 'valor' ? ' selected' : '' ?>><?= e('el valor') ?></option><option value="campo"<?= $c['tipo'] === 'campo' ? ' selected' : '' ?>><?= e('el campo') ?></option></select></td>
                    <td><input type="text" name="cond_der[]" value="<?= e($c['der']) ?>" maxlength="100" list="campos-cond"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <datalist id="campos-cond"><?php foreach ($references as $reference): ?><option value="<?= e($reference) ?>"><?php endforeach; ?></datalist>
        </div>
        <p class="dim"><?= e('Con varias tablas, relaciónelas con una condición entre campos. Mayor y menor comparan números.') ?></p>

        <button type="submit" name="accion" value="consultar" class="btn-principal"><i class="fas fa-play"></i> <?= e('Consultar') ?></button>
        <button type="submit" name="accion" value="csv" class="btn-small" data-repetir><?= e('Descargar CSV') ?></button>
        <?php if (perm('consultador', 'grabar')): ?>
            <label><?= e('Guardar como') ?> <input type="text" name="nombre" maxlength="100"></label>
            <button type="submit" name="accion" value="guardar" class="btn-small"><?= e('Guardar consulta') ?></button>
        <?php endif; ?>
        <?php endif; ?>
    </form>

    <?php if ($result && !isset($result['error'])):
        $rows = array_slice($result['filas'], 0, 200); ?>
        <h3><?= e('Resultado') ?></h3>
        <?php if ($result['recortado']): ?><p class="dim"><?= e('Hay más de 5.000 filas: se muestran las primeras 5.000. Agregue condiciones.') ?></p><?php endif; ?>
        <p class="dim"><?= e(count($result['filas']) . ' filas; en pantalla las primeras ' . count($rows) . '. El CSV trae todas.') ?></p>
        <div class="table-wrap">
            <table class="content-table">
                <thead><tr><?php foreach ($result['titulos'] as $title): ?><th scope="col"><?= e($title) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr><?php foreach ($row as $value): ?><td><?= e((string) $value) ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
                <?php if (!$result['filas']): ?><tr><td colspan="<?= count($result['titulos']) ?>"><?= e('Sin resultados.') ?></td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
