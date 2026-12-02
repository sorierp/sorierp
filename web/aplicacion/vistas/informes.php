<?php
// Filtros y resultados de los informes de solo lectura.
// FILE: aplicacion/vistas/informes.php
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/"><?= e('← Volver') ?></a>
    <h2><?= e('Informes') ?></h2>
    <nav class="busqueda controles-informe" aria-label="<?= e('Informes') ?>">
        <?php foreach ($opciones as $id => $etiqueta): ?>
            <a class="btn-pequeno" href="/informes?<?= e(http_build_query(['informe' => $id])) ?>"<?= $id === $clase ? ' aria-current="pagina"' : '' ?>><?= e($etiqueta) ?></a>
        <?php endforeach; ?>
        <a class="btn-pequeno" href="/consultador"><?= e('Consultador') ?></a>
    </nav>
    <h3><?= e($opciones[$clase]) ?></h3>
    <form method="get" action="/informes" class="busqueda controles-informe">
        <input type="hidden" name="informe" value="<?= e($clase) ?>">
        <?php if ($usar_desde): ?>
            <label><?= e('Desde') ?> <input type="date" name="desde" value="<?= e($desde) ?>" required></label>
        <?php endif; ?>
        <?php if ($usar_hasta): ?>
            <label><?= e('Hasta') ?> <input type="date" name="hasta" value="<?= e($hasta) ?>" required></label>
        <?php endif; ?>
        <?php if ($usar_codigo): ?>
        <label><?= e($codigo_etiqueta) ?> <input name="codigo" value="<?= e($codigo) ?>" maxlength="20"<?= in_array($clase, ['movimientos', 'banco_revision', 'impacto', 'cargue'], true) ? ' required' : '' ?>></label>
        <?php endif; ?>
        <?php foreach ($filtro_etiquetas as $clave => $etiqueta): ?>
            <label><?= e($etiqueta) ?> <input name="<?= e($clave) ?>" value="<?= e($filtros[$clave]) ?>" maxlength="20"></label>
        <?php endforeach; ?>
        <?php if ($clase === 'banco_revision'): ?>
            <label><?= e('Estado') ?>
                <select name="estado">
                    <?php foreach (['' => 'Todos', 'pendiente' => 'Sin conciliar', 'conciliado' => 'Conciliados'] as $valor => $etiqueta): ?>
                        <option value="<?= e($valor) ?>"<?= $filtros['estado'] === $valor ? ' selected' : '' ?>><?= e($etiqueta) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <button class="btn-pequeno" type="submit"><?= e('Consultar') ?></button>
        <?php if ($datos && !$demasiados && $datos['filas']): ?>
            <a class="btn-pequeno" href="/informes?<?= e(http_build_query($query + ['exportar' => 'xlsx'])) ?>"><?= e('Descargar Excel') ?></a>
            <a class="btn-pequeno" href="/informes?<?= e(http_build_query($query + ['exportar' => 'pdf'])) ?>"><?= e('Descargar PDF') ?></a>
        <?php endif; ?>
    </form>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($datos):
        $paginas = max(1, (int) ceil(count($datos['filas']) / 100));
        $pagina = min($paginas, max(1, (int) campo($_GET['pagina'] ?? '1')));
        $filas = array_slice($datos['filas'], ($pagina - 1) * 100, 100);
    ?>
        <?php if ($datos['nota']): ?><p class="atenuado"><?= e($datos['nota']) ?></p><?php endif; ?>
        <div class="envoltura-tabla">
            <table class="tabla-contenido">
                <thead><tr><?php foreach ($datos['columnas'] as [$etiqueta]): ?><th scope="col"><?= e($etiqueta) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                    <?php foreach ($filas as $fila): ?>
                        <tr><?php foreach ($fila as $j => $valor): ?>
                            <td><?= e(($datos['columnas'][$j][1] ?? '') === 'numero' ? ($valor === null ? '—' : formatear_numero((float) $valor, 4)) : (string) $valor) ?></td>
                        <?php endforeach; ?></tr>
                    <?php endforeach; ?>
                    <?php if (!$datos['filas']): ?>
                        <tr><td colspan="<?= count($datos['columnas']) ?>"><?= e('Sin resultados.') ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($paginas > 1): ?>
            <p class="paginador">
                <?= e('página') ?> <?= $pagina ?> <?= e('de') ?> <?= $paginas ?>
                <?php if ($pagina > 1): ?><a class="btn-pequeno" href="/informes?<?= e(http_build_query($query + ['pagina' => $pagina-1])) ?>"><?= e('‹ Anterior') ?></a><?php endif; ?>
                <?php if ($pagina < $paginas): ?><a class="btn-pequeno" href="/informes?<?= e(http_build_query($query + ['pagina' => $pagina+1])) ?>"><?= e('Siguiente ›') ?></a><?php endif; ?>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>
