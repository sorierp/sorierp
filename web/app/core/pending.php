<?php
// Placeholder page for modules not implemented yet
// FILE: app/core/pending.php
try {
    $n = (int) db_client()->query('SELECT COUNT(*) FROM `' . $module['tabla'] . '`')->fetchColumn();
} catch (PDOException) {
    $n = null;
}
?>
<div class="area-content">
    <a class="btn-small" href="/"><?= e('← Volver') ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e($module['nombre']) ?></h2>
    <p class="dim"><?= e('🚧 Módulo en construcción.') ?></p>
    <p class="dim">
        <?= e('Datos migrados:') ?> <?= $n === null ? e('la tabla no existe') : num_format($n) . ' ' . e('registros') ?>
        <?= e('en') ?> <code><?= e($module['tabla']) ?></code>.
    </p>
</div>
