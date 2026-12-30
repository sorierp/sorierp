<?php
// Change the prices of a list by a percentage: first it shows what would change, then it applies it.
// FILE: app/products/form_prices.php
$v = static fn(string $k, string $def = ''): string => (string) (($prior ?? [])[$k] ?? $def);
?>
<div class="area-content">
    <a class="btn-small" href="/modulo/productos"><?= e('← Volver a Productos') ?></a>
    <h2><i class="fas <?= e($module['icono']) ?>"></i> <?= e('Cambiar precios de una lista') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <form method="post" action="/modulo/productos/precios"><input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
        <div class="form-grid">
            <label><?= e('Lista de precios') ?><select name="lista"><?php foreach ($lists as $l): ?><option value="<?= e(trim($l)) ?>"<?= $v('lista', '1') === trim($l) ? ' selected' : '' ?>><?= e(trim($l)) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Porcentaje (ej. 5 sube 5 %, -3 baja 3 %)') ?><input type="text" name="porcentaje" value="<?= e($v('porcentaje')) ?>" maxlength="7" required></label>
            <label><?= e('Redondear a') ?><select name="redondeo"><?php foreach ([1, 10, 100, 1000] as $step): ?><option value="<?= $step ?>"<?= (int) $v('redondeo', '1') === $step ? ' selected' : '' ?>><?= $step ?></option><?php endforeach; ?></select></label>
            <label><?= e('Solo códigos que empiezan por (opcional)') ?><input type="text" name="prefijo_codigo" value="<?= e($v('prefijo_codigo')) ?>" maxlength="20"></label>
        </div>
        <button class="btn-small" name="accion" value="ver"><?= e('Ver qué cambia') ?></button>
        <?php if ($result): ?><input type="hidden" name="visto" value="<?= e($result['seen']) ?>"><button class="btn-principal" name="accion" value="aplicar" data-confirmar="<?= e('¿Aplicar el cambio a ' . $result['count'] . ' precios?') ?>"><?= e('Aplicar a ' . $result['count'] . ' precios') ?></button><?php endif; ?>
    </form>
    <?php if ($result): ?>
    <p class="dim"><?= e('Se muestran los primeros ' . count($result['preview']) . ' de ' . $result['count'] . '. Los precios incluyen IVA.') ?></p>
    <div class="table-wrap"><table class="content-table"><thead><tr><th><?= e('Código') ?></th><th><?= e('Producto') ?></th><th><?= e('Actual') ?></th><th><?= e('Nuevo') ?></th></tr></thead><tbody>
        <?php foreach ($result['preview'] as $c): ?><tr><td><?= e($c['code']) ?></td><td><?= e($c['name']) ?></td><td class="num"><?= e(number_format($c['old'], 2, ',', '.')) ?></td><td class="num"><?= e(number_format($c['new'], 2, ',', '.')) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</div>
