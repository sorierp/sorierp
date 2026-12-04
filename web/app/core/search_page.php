<?php
// Search results page
// FILE: app/core/search_page.php
?>
<h2><?= e('Resultados de la búsqueda') ?></h2>
<?php if (strlen($q) < SEARCH_MIN): ?>
    <p class="notice"><?= e('Escriba al menos 2 letras o números. Puede buscar por nombre, documento, código de producto o número de factura.') ?></p>
<?php else: ?>
    <?php $found = false; foreach ($groups as [$title, $items]): ?>
        <?php if (!$items) { continue; } $found = true; ?>
        <h3><?= e($title) ?></h3>
        <ul class="search-results">
        <?php foreach ($items as [$text, $detail, $link]): ?>
            <li><a href="<?= e($link) ?>"><?= e($text) ?></a> <span class="search-detail"><?= e($detail) ?></span></li>
        <?php endforeach; ?>
        </ul>
    <?php endforeach; ?>
    <?php if (!$found): ?>
        <p class="notice"><?= e('No hay resultados para «' . $q . '». Revise la escritura o pruebe con otra parte del nombre. Para una factura o compra escriba su número completo, con su prefijo, como en 3-155.') ?></p>
    <?php endif; ?>
<?php endif; ?>
