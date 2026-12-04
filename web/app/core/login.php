<?php
// Login form
// FILE: app/core/login.php
?>
<form class="login-card" method="post" action="/ingresar" autocomplete="off">
    <h2><?= e(($target ?? '') === 'administrar' ? 'Acceso de administrador' : 'Acceso de clientes') ?></h2>
    <?php if (!empty($error)): ?>
        <p class="error"><?= e($error) ?></p>
    <?php endif; ?>
    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
    <input type="hidden" name="a" value="<?= e($target ?? '') ?>">
    <input type="text" name="usuario" placeholder="<?= e('Usuario') ?>" required autofocus maxlength="30">
    <input type="password" name="clave" placeholder="<?= e('Contraseña') ?>" required maxlength="200">
    <button type="submit" class="btn-principal"><?= e('INGRESAR') ?></button>
</form>
<?php if (($target ?? '') !== 'administrar'): ?>
<div class="admin-row"><a class="admin-btn" href="/ingresar?a=administrar" title="<?= e('Soporte técnico: todos los clientes y módulos') ?>"><i class="fas fa-key"></i> <?= e('Administrar') ?></a></div>
<?php else: ?>
<div class="admin-row"><a class="admin-btn" href="/ingresar"><?= e('← Acceso de clientes') ?></a></div>
<?php endif; ?>
