<?php
// Lista genérica: búsqueda y páginas sobre la tabla principal de un módulo
// FILE: aplicacion/vistas/lista.php
$q = trim((string) ($_GET['q'] ?? ''));
$pagina = max(1, (int) ($_GET['p'] ?? 1));
$por = 50;
$off = ($pagina - 1) * $por;
$pk = $pantalla['pk'] ?? [];

$condiciones = [];
$argumentos = [];
if ($q !== '' && $pantalla['busqueda']) {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $condiciones[] = '(' . implode(' OR ', array_map(static fn($e) => "$e LIKE ?", $pantalla['busqueda'])) . ')';
    $argumentos = array_fill(0, count($pantalla['busqueda']), $like);
}
// Filtro opcional elegido de una lista fija; su SQL viene de la definición de la vista
$filtro = $pantalla['filtro'] ?? null;
$f = (string) ($_GET['f'] ?? '');
if ($filtro && isset($filtro['opciones_lista'][$f])) {
    $condiciones[] = $filtro['opciones_lista'][$f][1];
} else {
    $f = '';
}
$donde = $condiciones ? 'WHERE ' . implode(' AND ', $condiciones) : '';

$st = bd_cliente()->prepare("SELECT COUNT(*) FROM {$pantalla['tablas']} $donde");
$st->execute($argumentos);
$total = (int) $st->fetchColumn();
$paginas = max(1, (int) ceil($total / $por));

$sel = [];
foreach ($pantalla['cols'] as $i => $c) {
    $sel[] = "{$c[1]} AS c$i";
}
foreach ($pk as $i => $k) {
    $sel[] = "{$pantalla['alias']}.$k AS k$i";
}
$st = bd_cliente()->prepare('SELECT ' . implode(', ', $sel) . " FROM {$pantalla['tablas']} $donde ORDER BY {$pantalla['orden']} LIMIT $por OFFSET $off");
$st->execute($argumentos);
$filas = $st->fetchAll();
$qs = ($q === '' ? '' : '&q=' . urlencode($q)) . ($f === '' ? '' : '&f=' . urlencode($f));
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/"><?= e('← Volver') ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e($modulo['nombre']) ?></h2>
    <?php if (!empty($pantalla['informe'])): ?>
        <p><a class="btn-pequeno" href="<?= e($pantalla['informe'][0]) ?>"><?= e($pantalla['informe'][1]) ?></a></p>
    <?php endif; ?>
    <?php if (!empty($pantalla['nuevo']) && permiso($modulo['id'], 'grabar')): ?>
        <p><a class="btn-principal" href="<?= e($pantalla['nuevo'][0]) ?>"><i class="fas fa-plus"></i> <?= e($pantalla['nuevo'][1]) ?></a></p>
    <?php endif; ?>
    <?php foreach ($pantalla['extra'] ?? [] as $accion): if (permiso($modulo['id'], 'grabar')): ?>
        <p><a class="btn-principal" href="<?= e($accion[0]) ?>"><i class="fas fa-plus"></i> <?= e($accion[1]) ?></a></p>
    <?php endif; endforeach; ?>
    <?php if (!empty($pantalla['periodos']) && permiso($modulo['id'], 'grabar')): ?>
        <p><a class="btn-pequeno" href="<?= e($pantalla['periodos'][0]) ?>"><?= e($pantalla['periodos'][1]) ?></a></p>
    <?php endif; ?>
    <?php if (!empty($pantalla['nota'])): ?>
        <p class="atenuado"><?= e($pantalla['nota']) ?></p>
    <?php endif; ?>

    <?php if ($pantalla['busqueda']): ?>
    <form class="busqueda" method="get" action="/modulo/<?= e($modulo['id']) ?>">
        <?php if ($filtro): ?>
        <select name="f">
            <option value=""><?= e('Todos') ?></option>
            <?php foreach ($filtro['opciones_lista'] as $valor => $op): ?>
                <option value="<?= e((string) $valor) ?>"<?= (string) $valor === $f ? ' selected' : '' ?>><?= e($op[0]) ?></option>
            <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="<?= e('Buscar') ?>" maxlength="60">
        <button type="submit" class="btn-pequeno"><?= e('Buscar') ?></button>
    </form>
    <?php endif; ?>

    <div class="envoltura-tabla">
    <table class="tabla-contenido">
        <thead>
            <tr>
                <?php foreach ($pantalla['cols'] as $c): ?>
                    <th><?= e($c[0]) ?></th>
                <?php endforeach; ?>
                <?php if ($pk): ?><th></th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($filas as $r): ?>
            <tr>
                <?php foreach ($pantalla['cols'] as $i => $c): $tipo = $c[2] ?? 'texto'; ?>
                    <td<?= $tipo === 'dinero' ? ' class="num"' : '' ?>><?= e(dar_formato($r["c$i"], $tipo)) ?></td>
                <?php endforeach; ?>
                <?php if ($pk):
                    $claves = [];
                    foreach ($pk as $i => $_) {
                        $claves["k$i"] = $r["k$i"];
                    } ?>
                    <td><a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>/ver?<?= e(http_build_query($claves)) ?>"><?= e('Ver') ?></a></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        <?php if (!$filas): ?>
            <tr><td colspan="<?= count($pantalla['cols']) + ($pk ? 1 : 0) ?>"><?= e('Sin resultados.') ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>

    <p class="paginador">
        <?= formatear_numero($total) ?> <?= e('registros') ?> · <?= e('página') ?> <?= $pagina ?> <?= e('de') ?> <?= $paginas ?>
        <?php if ($pagina > 1): ?> <a class="btn-pequeno" href="?p=<?= $pagina - 1 . e($qs) ?>"><?= e('‹ Anterior') ?></a><?php endif; ?>
        <?php if ($pagina < $paginas): ?> <a class="btn-pequeno" href="?p=<?= $pagina + 1 . e($qs) ?>"><?= e('Siguiente ›') ?></a><?php endif; ?>
    </p>
</div>
