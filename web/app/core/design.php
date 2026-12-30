<?php
// Page layout: header, user area and footer shared by all views
// FILE: app/core/design.php
$who = user();
?>
<!DOCTYPE html>
<html lang="es-CO">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#1e3a5f">
    <title>SORI ERP · <?= e('Sistema de Operaciones y Recursos Integrales') ?></title>
    <link rel="stylesheet" href="/resources/sori.css?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/sori.css') ?>">
    <script src="/resources/theme.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/theme.js') ?>"></script>
</head>
<body>
<div class="main-container">
    <div class="header">
        <a class="group-title" href="https://sorierp.com" target="_blank" rel="noopener"><img src="/img/soriheader.png?v=<?= (int) @filemtime(__DIR__ . '/../../public/img/soriheader.png') ?>" alt="Sori ERP"></a>
        <?php if ($who): ?>
        <form class="user-box" method="post" action="/salir">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <span><i class="fas fa-user"></i> <?= e(is_support() ? trim($who['nombre'] . ' · ' . ($who['cliente_nombre'] ?? ''), ' ·') : ($who['cliente_nombre'] ?? $who['nombre'])) ?></span>
            <?php if (is_support()): ?>
            <a class="btn-small" href="/admin"><?= e('Clientes') ?></a>
            <?php endif; ?>
            <?php if (is_admin()): ?><a class="btn-small" href="/seguridad"><?= e('Seguridad') ?></a><?php endif; ?>
            <button type="submit" class="btn-small"><?= e('Salir') ?></button>
        </form>
        <?php endif; ?>
        <button type="button" id="tema" class="btn-small"><?= e('Fondo oscuro') ?></button>
    </div>

    <?php if (!empty($_SESSION['aviso'])): ?>
        <p class="notice" role="status"><i class="fas fa-circle-info"></i> <?= e($_SESSION['aviso']) ?></p>
        <?php unset($_SESSION['aviso']); ?>
    <?php endif; ?>

    <?php if ($who && $who['codigo_cliente'] !== null && empty($home_page)): ?>
    <form class="search-bar" method="get" action="/buscar">
        <input type="search" name="q" data-suggest="/api/sugerir" autocomplete="off" value="<?= e(is_string($q ?? null) ? $q : '') ?>" maxlength="60" placeholder="<?= e('Buscar cliente, proveedor, producto o número de factura') ?>" aria-label="<?= e('Buscar en todo el sistema') ?>">
        <button type="submit" class="btn-small"><?= e('Buscar en todo el sistema') ?></button>
    </form>
    <script src="/resources/search_bar.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/search_bar.js') ?>"></script>
    <?php endif; ?>

    <?php
    // Client screens: the Principal button sits on the same row as the first Volver button, on the right
    if ($who && $who['codigo_cliente'] !== null && empty($home_page)) {
        $content = preg_replace('#(<a class="btn-small"[^>]*>\s*← Volver.*?</a>)#s',
            '<div class="back-row">$1<a class="btn-small" href="/">' . e('Principal') . '</a></div>', (string) $content, 1);
    }
    ?>
    <?= $content ?>
    <?php if (!empty($_SESSION['formulario'])): ?>
        <div id="formulario-rechazado" hidden data-formulario="<?= e((string) json_encode($_SESSION['formulario'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"></div>
        <?php unset($_SESSION['formulario']); ?>
    <?php endif; ?>

    <div class="sori-footer">Sori ERP by <a href="https://www.maravento.com" target="_blank" rel="noopener">maravento.com</a></div>
</div>
<script src="/resources/sori.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/sori.js') ?>"></script>
</body>
</html>
