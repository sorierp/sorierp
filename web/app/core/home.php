<?php
// Home after login: the client's modules in two tabs, Activos (tables with records) and Inactivos (empty tables).
// FILE: app/core/home.php
$home_page = true;
$tab = ($_GET['pestana'] ?? '') === 'inactivos' ? 'inactivos' : 'activos';
$active = [];
$inactive = [];
foreach ($modules as $module) {
    try {
        $has_rows = db_client()->query('SELECT 1 FROM `' . $module['tabla'] . '` LIMIT 1')->fetchColumn() !== false;
    } catch (PDOException) {
        $has_rows = false;
    }
    if ($has_rows || !empty($module['siempre_activo'])) {
        $active[] = $module;
    } else {
        $inactive[] = $module;
    }
}
$cards = $tab === 'activos' ? $active : $inactive;
?>
<nav class="tabs">
    <a class="btn-small<?= $tab === 'activos' ? ' on' : '' ?>" href="/"><?= e('Activos') ?></a>
    <a class="btn-small<?= $tab === 'inactivos' ? ' on' : '' ?>" href="/?pestana=inactivos"><?= e('Inactivos') ?></a>
</nav>
<div class="areas areas-home">
    <?php foreach ($cards as $module): ?>
    <a class="card" href="/modulo/<?= e($module['id']) ?>">
        <span class="card-name"><i class="fas <?= e($module['icono']) ?>"></i> <?= e($module['nombre']) ?></span>
    </a>
    <?php endforeach; ?>
    <?php if ($tab === 'activos' && perm('informes', 'consultar')): ?>
    <a class="card" href="/informes">
        <span class="card-name"><i class="fas fa-chart-column"></i> <?= e('Informes') ?></span>
    </a>
    <?php endif; ?>
</div>
