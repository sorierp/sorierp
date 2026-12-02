<?php
// Detalle genérico: un registro con sus nombres resueltos, cada campo lleno y sus filas hijas
// FILE: aplicacion/vistas/detalle.php
$pk = $pantalla['pk'];
$vals = [];
foreach ($pk as $i => $_) {
    $vals[] = (string) ($_GET["k$i"] ?? '');
}

$sel = ["{$pantalla['alias']}.*"];
foreach ($pantalla['cols'] as $i => $c) {
    $sel[] = "{$c[1]} AS c$i";
}
$donde = implode(' AND ', array_map(static fn($k) => "{$pantalla['alias']}.$k = ?", $pk));
$st = bd_cliente()->prepare('SELECT ' . implode(', ', $sel) . " FROM {$pantalla['tablas']} WHERE $donde LIMIT 1");
$st->execute($vals);
$fila = $st->fetch();
if (!$fila) {
    fallar(404, 'No encontrado');
}

$titulo = preg_replace_callback('/\{(\w+)\}/', static fn($m) => trim((string) ($fila[$m[1]] ?? '')), $pantalla['titulo']);
$todas_filas = isset($_GET['todas_filas']);
$fila_limite = ajuste('DETALLE_FILAS_LIMITE', 500);
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/<?= e($modulo['id']) ?>"><?= e('← Volver a') ?> <?= e($modulo['nombre']) ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e($titulo) ?></h2>

    <?php $anular_cfg = $pantalla['anular_cfg'] ?? null; if ($anular_cfg): ?>
        <?php if (trim((string) ($fila[$anular_cfg['campo']] ?? '')) === 'S'): ?>
            <p class="aviso"><i class="fas fa-ban"></i> <?= e($anular_cfg['anulado']) ?></p>
        <?php elseif (permiso($modulo['id'], 'anular')): ?>
            <form method="post" action="<?= e($anular_cfg['ruta']) ?>" data-confirmar="<?= e($anular_cfg['confirmar']) ?>">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                <?php foreach ($pk as $i => $_): ?>
                    <input type="hidden" name="k<?= $i ?>" value="<?= e($vals[$i]) ?>">
                <?php endforeach; ?>
                <button type="submit" class="btn-pequeno"><i class="fas fa-ban"></i> <?= e($anular_cfg['texto']) ?></button>
            </form>
            <?php if (!empty($anular_cfg['recibir'])): ?>
                <p><a class="btn-pequeno" href="<?= e($anular_cfg['recibir']['ruta'] . '?' . http_build_query(['p' => $vals[1] ?? '', 'n' => $vals[2] ?? ''])) ?>"><i class="fas fa-hand-holding-dollar"></i> <?= e($anular_cfg['recibir']['texto']) ?></a></p>
            <?php endif; ?>
            <?php if (!empty($anular_cfg['devolucion_cfg'])): ?>
                <p><a class="btn-pequeno" href="<?= e($anular_cfg['devolucion_cfg']['ruta'] . '?' . http_build_query(['p' => $vals[1] ?? '', 'n' => $vals[2] ?? ''])) ?>"><i class="fas fa-rotate-left"></i> <?= e($anular_cfg['devolucion_cfg']['texto']) ?></a></p>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($modulo['id'] === 'cotizaciones' && permiso('cotizaciones', 'borrar')): ?>
        <form method="post" action="/modulo/cotizaciones/eliminar" data-confirmar="<?= e('¿Borrar definitivamente esta cotización y sus líneas?') ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <?php for ($i = 1; $i <= 3; $i++): ?>
                <input type="hidden" name="k<?= $i ?>" value="<?= e($vals[$i]) ?>">
            <?php endfor; ?>
            <button type="submit" class="btn-pequeno"><?= e('Borrar cotización') ?></button>
        </form>
    <?php endif; ?>

    <?php $imprimir_enlace = $pantalla['imprimir'] ?? null; if ($imprimir_enlace): ?>
        <p><a class="btn-pequeno" href="<?= e($imprimir_enlace['ruta'] . '?' . http_build_query(['k0' => $vals[0] ?? '', 'k1' => $vals[1] ?? '', 'k2' => $vals[2] ?? ''])) ?>"><i class="fas fa-print"></i> <?= e($imprimir_enlace['texto']) ?></a></p>
    <?php endif; ?>

    <?php $editar_enlace = $pantalla['editar_cfg'] ?? null; if ($editar_enlace && permiso($modulo['id'], 'grabar')): ?>
        <p><a class="btn-pequeno" href="<?= e($editar_enlace['ruta'] . '?' . http_build_query(array_combine(array_map(static fn($i) => "k$i", array_keys($pk)), array_map(static fn($i) => $vals[$i] ?? '', array_keys($pk))))) ?>"><i class="fas fa-pen"></i> <?= e($editar_enlace['texto']) ?></a></p>
    <?php endif; ?>

    <?php $devolucion_enlace = $pantalla['devolucion_cfg'] ?? null; if ($devolucion_enlace && permiso($modulo['id'], 'grabar')): ?>
        <p><a class="btn-pequeno" href="<?= e($devolucion_enlace['ruta'] . '?' . http_build_query(['t' => $vals[2] ?? '', 'n' => $vals[3] ?? ''])) ?>"><i class="fas fa-rotate-left"></i> <?= e($devolucion_enlace['texto']) ?></a></p>
    <?php endif; ?>

    <?php $pago_cfg = $pantalla['pago'] ?? null; if ($pago_cfg && permiso($modulo['id'], 'grabar')): ?>
        <p><a class="btn-pequeno" href="<?= e($pago_cfg['ruta'] . '?' . http_build_query(['y' => $vals[1] ?? '', 't' => $vals[2] ?? '', 'n' => $vals[3] ?? ''])) ?>"><i class="fas fa-hand-holding-dollar"></i> <?= e($pago_cfg['texto']) ?></a></p>
    <?php endif; ?>

    <div class="envoltura-tabla">
    <table class="tabla-contenido kv">
        <?php foreach ($pantalla['cols'] as $i => $c): ?>
            <tr><th><?= e($c[0]) ?></th><td><?= e(dar_formato($fila["c$i"], $c[2] ?? 'texto')) ?></td></tr>
        <?php endforeach; ?>
    </table>
    </div>

    <?php
    // Un campo que guarda una lista de códigos se muestra como tabla, con descripción cuando se conoce
    $lista_precios = $pantalla['lista_precios'] ?? null;
    if ($lista_precios):
        $codigos = array_values(array_filter(array_map('trim', explode($lista_precios['separator'], (string) ($fila[$lista_precios['campo']] ?? ''))), 'strlen'));
    ?>
    <h3><?= e($lista_precios['titulo']) ?> <span class="atenuado">(<?= count($codigos) ?>)</span></h3>
    <?php if (!empty($lista_precios['nota'])): ?><p class="atenuado"><?= e($lista_precios['nota']) ?></p><?php endif; ?>
    <div class="envoltura-tabla">
    <table class="tabla-contenido">
        <thead><tr><th>#</th><th><?= e('Código') ?></th><th><?= e('Descripción') ?></th></tr></thead>
        <tbody>
        <?php foreach ($codigos as $i => $codigo_articulo): ?>
            <tr><td class="num"><?= $i + 1 ?></td><td><?= e($codigo_articulo) ?></td><td><?= e($lista_precios['nombres'][$codigo_articulo] ?? '') ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>

    <?php foreach ($pantalla['hijos'] ?? [] as $h):
        $cond = [];
        $argumentos = [];
        foreach ($h['donde'] as $hijo_col => $pc) {
            $cond[] = "$hijo_col = ?";
            $argumentos[] = (string) ($fila[$pc] ?? '');
        }
        $hijo_select = [];
        foreach ($h['cols'] as $i => $c) {
            $hijo_select[] = "{$c[1]} AS c$i";
        }
        $st = bd_cliente()->prepare('SELECT ' . implode(', ', $hijo_select) . " FROM {$h['tablas']} WHERE " . implode(' AND ', $cond)
            . " ORDER BY {$h['orden']} LIMIT $fila_limite");
        $st->execute($argumentos);
        $hijo_filas = $st->fetchAll();
    ?>
    <h3><?= e($h['titulo']) ?> <span class="atenuado">(<?= count($hijo_filas) ?><?= count($hijo_filas) === $fila_limite ? ', ' . str_replace('{n}', (string) $fila_limite, 'primeros {n}') : '' ?>)</span></h3>
    <div class="envoltura-tabla">
    <table class="tabla-contenido">
        <thead><tr><?php foreach ($h['cols'] as $c): ?><th><?= e($c[0]) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($hijo_filas as $r): ?>
            <tr>
            <?php foreach ($h['cols'] as $i => $c): $tipo = $c[2] ?? 'texto'; ?>
                <td<?= $tipo === 'dinero' ? ' class="num"' : '' ?>><?= e(dar_formato($r["c$i"], $tipo)) ?></td>
            <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        <?php if (!$hijo_filas): ?>
            <tr><td colspan="<?= count($h['cols']) ?>"><?= e('Sin registros.') ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    <?php endforeach; ?>

    <?php
    // Campos que no están en el resumen anterior: los que son una columna simple de la tabla principal
    $mostrado = $lista_precios ? [$lista_precios['campo'] => true] : [];
    foreach ($pantalla['cols'] as $c) {
        if (preg_match('/^' . preg_quote($pantalla['alias'], '/') . '\.(\w+)$/', $c[1], $m)) {
            $mostrado[$m[1]] = true;
        }
    }
    $extra = [];
    $vacio_filas = 0;
    foreach ($fila as $col => $v) {
        if (preg_match('/^c\d+$/', $col) || isset($mostrado[$col])) {
            continue;
        }
        if (trim((string) $v) === '') {
            $vacio_filas++;
            if (!$todas_filas) {
                continue;
            }
        }
        $extra[$col] = (string) $v;
    }
    $base = $_GET;
    unset($base['todas_filas']);
    ?>
    <?php if ($extra): ?>
    <h3><?= e('Otros campos') ?>
        <?php if ($vacio_filas): ?>
        <a class="btn-pequeno" href="?<?= e(http_build_query($todas_filas ? $base : $base + ['todas_filas' => 1])) ?>"><?= e($todas_filas ? 'Ocultar vacíos' : 'Mostrar vacíos') ?></a>
        <?php endif; ?>
    </h3>
    <div class="envoltura-tabla">
    <table class="tabla-contenido kv">
        <?php foreach ($extra as $col => $v): ?>
            <tr><th><?= e(etiqueta($col)) ?></th><td><?= e($v) ?></td></tr>
        <?php endforeach; ?>
    </table>
    </div>
    <?php endif; ?>
</div>
