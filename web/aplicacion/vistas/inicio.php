<?php
// Inicio: cuadrícula de módulos con una pestaña por área del negocio.
// FILE: aplicacion/vistas/inicio.php
$hojas = [
    'catalogos'    => ['Catálogos', []],
    'ventas'       => ['Ventas', []],
    'bodega'      => ['Almacén', []],
    'tesoreria'    => ['Tesorería', []],
    'contabilidad' => ['Contabilidad', []],
    'personal'     => ['Personal', []],
    'servicios'    => ['Servicios', []],
];
foreach ($modulos as $modulo) {
    $hojas[$modulo['grupo']][1][] = $modulo;
}
?>
<p><a class="btn-pequeno" href="/informes"><i class="fas fa-chart-column"></i> <?= e('Informes') ?></a></p>
<div class="pestanas">
    <?php $primero = true; foreach ($hojas as $clave => [$etiqueta, $lista]): ?>
        <button type="button" class="btn-pestana<?= $primero ? ' activo' : '' ?>" data-pestana="pestana-<?= e($clave) ?>">
            <?= e($etiqueta) ?> <span class="pestana-n"><?= count($lista) ?></span>
        </button>
    <?php $primero = false; endforeach; ?>
</div>

<?php $primero = true; foreach ($hojas as $clave => [$etiqueta, $lista]): ?>
<div class="panel-pestana" id="pestana-<?= e($clave) ?>"<?= $primero ? '' : ' hidden' ?>>
    <div class="botones-cuadricula">
        <?php foreach ($lista as $modulo): $n = $conteo($modulo['tabla']); ?>
        <a class="btn-menu" href="/modulo/<?= e($modulo['id']) ?>">
            <i class="fas <?= e($modulo['icono']) ?>"></i>
            <span><?= e($modulo['nombre']) ?></span>
            <small><?= $n === null ? e('sin datos') : formatear_numero($n) . ' ' . e('registros') ?></small>
        </a>
        <?php endforeach; ?>
    </div>
</div>
<?php $primero = false; endforeach; ?>
