<?php
// Página provisional para los módulos que aún no están implementados
// FILE: aplicacion/vistas/pendiente.php
try {
    $n = (int) bd_cliente()->query('SELECT COUNT(*) FROM `' . $modulo['tabla'] . '`')->fetchColumn();
} catch (PDOException) {
    $n = null;
}
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/"><?= e('← Volver') ?></a>
    <h2><i class="fas <?= e($modulo['icono']) ?>"></i> <?= e($modulo['nombre']) ?></h2>
    <p class="atenuado"><?= e('🚧 Módulo en construcción.') ?></p>
    <p class="atenuado">
        <?= e('Datos migrados:') ?> <?= $n === null ? e('la tabla no existe') : formatear_numero($n) . ' ' . e('registros') ?>
        <?= e('en') ?> <code><?= e($modulo['tabla']) ?></code>.
    </p>
</div>
