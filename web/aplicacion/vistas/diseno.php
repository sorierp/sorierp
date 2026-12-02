<?php
// Diseño de página: encabezado, zona de usuario y pie compartidos por todas las vistas
// FILE: aplicacion/vistas/diseno.php
$quien = usuario();
?>
<!DOCTYPE html>
<html lang="es-CO">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#1e3a5f">
    <title>SORI ERP · <?= e('Sistema de Operaciones y Recursos Integrales') ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="/recursos/sori.css">
</head>
<body>
<div class="contenedor-principal">
    <div class="encabezado">
        <div class="logo"><i class="fas fa-cubes"></i></div>
        <div class="grupo-titulo">
            <h1>SORI ERP</h1>
            <div class="subtitulo"><?= e('Sistema de Operaciones y Recursos Integrales') ?></div>
        </div>
        <?php if ($quien): ?>
        <form class="caja-usuario" method="post" action="/salir">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <span><i class="fas fa-user"></i> <?= e($quien['nombre']) ?></span>
            <?php if (es_administrador()): ?><a class="btn-pequeno" href="/seguridad"><?= e('Seguridad') ?></a><?php endif; ?>
            <button type="submit" class="btn-pequeno"><?= e('Salir') ?></button>
        </form>
        <?php endif; ?>
    </div>

    <?php if (!empty($_SESSION['aviso'])): ?>
        <p class="aviso"><i class="fas fa-circle-info"></i> <?= e($_SESSION['aviso']) ?></p>
        <?php unset($_SESSION['aviso']); ?>
    <?php endif; ?>

    <?= $contenido ?>

    <div class="pie-sori">SORI ERP · maravento.com</div>
</div>
<script src="/recursos/sori.js"></script>
</body>
</html>
