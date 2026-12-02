<?php
// Consultador: tablas, campos, funciones, condiciones, consulta guardada y resultado. El servidor arma y verifica la consulta.
// FILE: aplicacion/vistas/consultador.php
$tablas = $definicion['tablas'];
$elegidos = array_column($definicion['campos'], null, 'campo');
$referencias = [];
foreach ($tablas as $t) {
    foreach ($esquema[$t] ?? [] as $columna) {
        $referencias[] = $t . '.' . $columna;
    }
}
$condiciones = $definicion['condiciones'] ?: [['izq' => '', 'op' => '=', 'tipo' => 'valor', 'der' => '']];
while (count($condiciones) < min(CONSULTADOR_CONDICIONES_MAX, count($definicion['condiciones']) + 1)) {
    $condiciones[] = ['izq' => '', 'op' => '=', 'tipo' => 'valor', 'der' => ''];
}
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/informes"><?= e('← Volver a Informes') ?></a>
    <h2><i class="fas fa-magnifying-glass-chart"></i> <?= e('Consultador') ?></h2>
    <p class="atenuado"><?= e('Arme una consulta de solo lectura: elija las tablas, los campos, las funciones y las condiciones. Se muestran hasta 5.000 filas.') ?></p>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($aviso_consulta): ?><p class="aviso"><?= e($aviso_consulta) ?></p><?php endif; ?>

    <?php if ($guardadas): ?>
        <h3><?= e('Consultas guardadas') ?></h3>
        <ul>
        <?php foreach ($guardadas as $g): ?>
            <li><a href="/consultador?id=<?= (int) $g['id'] ?>"><?= e($g['nombre']) ?></a> <span class="atenuado"><?= e($g['usuario'] . ' · ' . $g['creado']) ?></span>
                <?php if (permiso('consultador', 'grabar')): ?>
                <form method="post" action="/consultador" class="en-linea" data-confirmar="<?= e('¿Eliminar esta consulta guardada?') ?>">
                    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="accion" value="eliminar"><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                    <button type="submit" class="btn-pequeno"><?= e('Eliminar') ?></button>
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
                <?php foreach (array_keys($esquema) as $nombre_tabla): ?>
                    <option value="<?= e($nombre_tabla) ?>"<?= in_array($nombre_tabla, $tablas, true) ? ' selected' : '' ?>><?= e($nombre_tabla) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" name="accion" value="actualizar" class="btn-pequeno"><?= e('Mostrar campos') ?></button>

        <?php if ($tablas): ?>
        <h3><?= e('2. Campos') ?></h3>
        <div class="envoltura-tabla lista-campos">
            <?php foreach ($referencias as $referencia): ?>
                <label class="campo-chk"><input type="checkbox" name="elegidos[]" value="<?= e($referencia) ?>"<?= isset($elegidos[$referencia]) ? ' checked' : '' ?>> <?= e($referencia) ?></label>
            <?php endforeach; ?>
        </div>
        <button type="submit" name="accion" value="actualizar" class="btn-pequeno"><?= e('Actualizar campos elegidos') ?></button>

        <?php if ($elegidos): ?>
        <h3><?= e('3. Funciones, orden y títulos') ?></h3>
        <div class="envoltura-tabla">
        <table class="tabla-contenido">
            <thead><tr><th><?= e('Campo') ?></th><th><?= e('Función') ?></th><th><?= e('Orden') ?></th><th><?= e('Título') ?></th></tr></thead>
            <tbody>
            <?php foreach ($elegidos as $referencia => $cfg): ?>
                <tr>
                    <td><?= e($referencia) ?></td>
                    <td><select name="cfg_funcion[<?= e($referencia) ?>]"><?php foreach (CONSULTADOR_FUNCIONES as $valor => $etiqueta): ?><option value="<?= e($valor) ?>"<?= $cfg['funcion'] === $valor ? ' selected' : '' ?>><?= e($etiqueta) ?></option><?php endforeach; ?></select></td>
                    <td><select name="cfg_orden[<?= e($referencia) ?>]"><?php foreach (['' => 'Sin orden', 'asc' => 'Ascendente', 'desc' => 'Descendente'] as $valor => $etiqueta): ?><option value="<?= e($valor) ?>"<?= $cfg['orden'] === $valor ? ' selected' : '' ?>><?= e($etiqueta) ?></option><?php endforeach; ?></select></td>
                    <td><input type="text" name="cfg_titulo[<?= e($referencia) ?>]" value="<?= e($cfg['titulo']) ?>" maxlength="60"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>

        <h3><?= e('4. Condiciones') ?></h3>
        <div class="envoltura-tabla">
        <table class="tabla-contenido">
            <tbody>
            <?php foreach ($condiciones as $i => $c): ?>
                <tr>
                    <td><select name="cond_izq[]"><option value=""></option><?php foreach ($referencias as $referencia): ?><option value="<?= e($referencia) ?>"<?= $c['izq'] === $referencia ? ' selected' : '' ?>><?= e($referencia) ?></option><?php endforeach; ?></select></td>
                    <td><select name="cond_op[]"><?php foreach (CONSULTADOR_OPERADORES as $valor => $etiqueta): ?><option value="<?= e($valor) ?>"<?= $c['op'] === $valor ? ' selected' : '' ?>><?= e($etiqueta) ?></option><?php endforeach; ?></select></td>
                    <td><select name="cond_tipo[]"><option value="valor"<?= $c['tipo'] === 'valor' ? ' selected' : '' ?>><?= e('el valor') ?></option><option value="campo"<?= $c['tipo'] === 'campo' ? ' selected' : '' ?>><?= e('el campo') ?></option></select></td>
                    <td><input type="text" name="cond_der[]" value="<?= e($c['der']) ?>" maxlength="100" list="campos-cond"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <datalist id="campos-cond"><?php foreach ($referencias as $referencia): ?><option value="<?= e($referencia) ?>"><?php endforeach; ?></datalist>
        </div>
        <p class="atenuado"><?= e('Con varias tablas, relaciónelas con una condición entre campos. Mayor y menor comparan números.') ?></p>

        <button type="submit" name="accion" value="consultar" class="btn-principal"><i class="fas fa-play"></i> <?= e('Consultar') ?></button>
        <button type="submit" name="accion" value="csv" class="btn-pequeno"><?= e('Descargar CSV') ?></button>
        <?php if (permiso('consultador', 'grabar')): ?>
            <label><?= e('Guardar como') ?> <input type="text" name="nombre" maxlength="100"></label>
            <button type="submit" name="accion" value="guardar" class="btn-pequeno"><?= e('Guardar consulta') ?></button>
        <?php endif; ?>
        <?php endif; ?>
    </form>

    <?php if ($resultado && !isset($resultado['error'])):
        $filas = array_slice($resultado['filas'], 0, 200); ?>
        <h3><?= e('Resultado') ?></h3>
        <?php if ($resultado['recortado']): ?><p class="atenuado"><?= e('Hay más de 5.000 filas: se muestran las primeras 5.000. Agregue condiciones.') ?></p><?php endif; ?>
        <p class="atenuado"><?= e(count($resultado['filas']) . ' filas; en pantalla las primeras ' . count($filas) . '. El CSV trae todas.') ?></p>
        <div class="envoltura-tabla">
            <table class="tabla-contenido">
                <thead><tr><?php foreach ($resultado['titulos'] as $titulo): ?><th scope="col"><?= e($titulo) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($filas as $fila): ?>
                    <tr><?php foreach ($fila as $valor): ?><td><?= e((string) $valor) ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
                <?php if (!$resultado['filas']): ?><tr><td colspan="<?= count($resultado['titulos']) ?>"><?= e('Sin resultados.') ?></td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
