<?php
// Formulario de ingreso
// FILE: aplicacion/vistas/ingreso.php
?>
<form class="tarjeta-ingreso" method="post" action="/ingresar" autocomplete="off">
    <h2><?= e('Acceso al sistema') ?></h2>
    <?php if (!empty($error)): ?>
        <p class="error"><?= e($error) ?></p>
    <?php endif; ?>
    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
    <input type="text" name="usuario" placeholder="<?= e('Usuario') ?>" required autofocus maxlength="30">
    <input type="password" name="clave" placeholder="<?= e('Contraseña') ?>" required maxlength="200">
    <button type="submit" class="btn-principal"><?= e('INGRESAR') ?></button>
</form>
