<?php
// Expense screens: causes, payments and concepts. The server checks everything again on save.
// FILE: app/expenses/page.php
$v = static fn(string $k, string $def = ''): string => (string) (($prior ?? [])[$k] ?? $def);
$money = static fn(float $n): string => number_format($n, 2, ',', '.');
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
$yq = '?a=' . urlencode($year);
?>
<div class="area-content">
    <nav class="hotel-menu">
        <a class="btn-small" href="/gastos<?= e($yq) ?>"><i class="fas fa-coins"></i> <?= e('Causaciones') ?></a>
        <a class="btn-small" href="/gastos/pagos<?= e($yq) ?>"><?= e('Pagos') ?></a>
        <a class="btn-small" href="/gastos/conceptos<?= e($yq) ?>"><?= e('Conceptos') ?></a>
        <?php if ($writes): ?>
        <a class="btn-small" href="/gastos/causar<?= e($yq) ?>"><i class="fas fa-plus"></i> <?= e('Nueva causación') ?></a>
        <a class="btn-small" href="/gastos/pagar<?= e($yq) ?>"><i class="fas fa-plus"></i> <?= e('Pago directo') ?></a>
        <?php endif; ?>
    </nav>
    <?php if (in_array($screen, ['', 'pagos', 'conceptos'], true)): ?>
    <form method="get" action="/gastos<?= e($screen === '' ? '' : '/' . $screen) ?>">
        <label><?= e('Año') ?> <input type="text" name="a" maxlength="4" value="<?= e($year) ?>"></label>
        <?php if (($filter ?? '') !== ''): ?><input type="hidden" name="f" value="<?= e($filter) ?>"><?php endif; ?>
        <button class="btn-small"><?= e('Ver') ?></button>
    </form>
    <?php endif; ?>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

<?php if ($screen === ''): ?>
    <h2><?= e('Causaciones de gastos') ?> <?= e($year) ?></h2>
    <p><a class="btn-small" href="/gastos<?= e($yq) ?>"><?= e('Todas') ?></a> <a class="btn-small" href="/gastos<?= e($yq . '&f=pendientes') ?>"><?= e('Pendientes de pago') ?></a></p>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Número') ?></th><th><?= e('Fecha') ?></th><th><?= e('Tercero') ?></th><th><?= e('Observación') ?></th><th><?= e('Valor') ?></th><th><?= e('Estado') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($causes as $c): ?>
            <tr><td><?= e($c['numero']) ?></td><td><?= e(trim((string) $c['fecha'])) ?></td><td><?= e(trim((string) $c['tercero']) ?: trim((string) $c['nit'])) ?></td><td><?= e(trim((string) $c['observacion'])) ?></td>
                <td class="num"><?= e($money((float) $c['valor'])) ?></td><td><?= $c['pago'] === null ? e('Pendiente') : e('Pagada (pago ' . $c['pago'] . ')') ?></td>
                <td><a class="btn-small" href="/gastos/ver?a=<?= e(urlencode($year)) ?>&n=<?= e(urlencode($c['numero'])) ?>"><?= e('Ver') ?></a></td></tr>
        <?php endforeach; ?>
        <?php if (!$causes): ?><tr><td colspan="7"><?= e($filter === 'pendientes' ? 'No hay causaciones pendientes de pago en este año.' : 'Aún no hay causaciones en este año.') ?></td></tr><?php endif; ?>
        </tbody>
    </table></div>

<?php elseif ($screen === 'pagos'): ?>
    <h2><?= e('Pagos de gastos') ?> <?= e($year) ?></h2>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Pago') ?></th><th><?= e('Fecha') ?></th><th><?= e('Tercero') ?></th><th><?= e('Cuenta') ?></th><th><?= e('Causación') ?></th><th><?= e('Valor') ?></th><th><?= e('Estado') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($payments as $p): ?>
            <tr><td><?= e($p['referencia']) ?></td><td><?= e(trim((string) $p['fecha'])) ?></td><td><?= e(trim((string) $p['nit']) ?: 'Sin registrar') ?></td><td><?= e(trim((string) $p['banco'])) ?></td><td><?= e((string) ($p['causacion'] ?? e('Directo'))) ?></td>
                <td class="num"><?= e($money((float) $p['valor'])) ?></td><td><?= $p['anulado'] === 'S' ? e('Anulado') : e('Vigente') ?></td>
                <td><?php if ($writes && perm('gastos', 'anular') && $p['anulado'] !== 'S'): ?>
                    <?php if ((int) $p['pagos_mismo_numero'] !== 1): ?>
                        <?= e('Anulación no disponible. Hay varios pagos con el mismo año y número.') ?>
                    <?php elseif ($p['tipo_documento'] === ''): ?>
                        <?= e('Anulación no disponible. El pago no tiene tipo de comprobante.') ?>
                    <?php else: ?>
                        <form method="post" action="/gastos/anular-pago" data-confirmar="<?= e('Pago ' . $p['referencia'] . '. ¿Anular este pago? La causación vuelve a quedar pendiente.') ?>"><?= $token ?>
                            <input type="hidden" name="anio" value="<?= e($year) ?>"><input type="hidden" name="numero" value="<?= e($p['numero']) ?>"><button class="btn-small"><?= e('Anular') ?></button></form>
                    <?php endif; ?>
                <?php endif; ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$payments): ?><tr><td colspan="8"><?= e('Aún no hay pagos en este año.') ?></td></tr><?php endif; ?>
        </tbody>
    </table></div>

<?php elseif ($screen === 'causar'): ?>
    <h2><?= e('Nueva causación') ?></h2>
    <?php if (!$concepts): ?>
    <p class="notice"><?= e('No hay conceptos con causación y cuentas configuradas en ' . $year . '. Configure las cuentas en Conceptos.') ?></p>
    <?php else: ?>
    <form method="post" action="/gastos/causar"><?= $token ?>
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token(field($prior['solicitud'] ?? ''))) ?>">
        <div class="form-grid">
            <label><?= e('Fecha') ?><input type="text" name="fecha" value="<?= e($v('fecha', date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa" required></label>
            <label><?= e('Tercero') ?><input type="text" name="tercero" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e($v('tercero')) ?>" maxlength="20" required><?= contact_hint() ?></label><?= contact_suggest() ?>
            <label><?= e('Concepto') ?><select name="concepto" required><option value=""><?= e('Seleccione un concepto') ?></option><?php foreach ($concepts as $c): ?><option value="<?= e($c['codigo']) ?>"<?= $v('concepto') === $c['codigo'] ? ' selected' : '' ?>><?= e($c['codigo'] . ' ' . $c['nombre']) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Valor') ?><input type="number" name="valor" value="<?= e($v('valor')) ?>" min="0.01" step="0.01" required></label>
            <label><?= e('Centro de costo') ?><input type="text" name="centro" value="<?= e($v('centro', '00')) ?>" maxlength="20"></label>
            <label><?= e('IVA descontable (%)') ?><input type="number" name="iva" value="<?= e($v('iva', '0')) ?>" min="0" max="100" step="1"></label>
            <?php if ($taxes['reteiva'] !== ''): ?><label><input type="checkbox" name="reteiva" value="1"<?= $v('reteiva') === '1' ? ' checked' : '' ?>> <?= e('ReteIVA (15 % del IVA)') ?></label><?php endif; ?>
            <?php foreach ($taxes['retenciones'] as $w): if ($w['cuenta'] === '') continue; ?>
            <label><input type="checkbox" name="ret[]" value="<?= e($w['codigo']) ?>"<?= in_array($w['codigo'], (array) ($prior['ret'] ?? []), true) ? ' checked' : '' ?>> <?= e($w['nombre'] . ($w['asumido'] ? ' (asumida)' : '')) ?></label>
            <?php endforeach; ?>
            <label class="wide"><?= e('Observación') ?><input type="text" name="observacion" value="<?= e($v('observacion')) ?>" maxlength="255"></label>
        </div>
        <button class="btn-principal"><?= e('Guardar causación') ?></button>
    </form>
    <?php endif; ?>

<?php elseif ($screen === 'ver'): ?>
    <h2><?= e('Causación') ?> <?= e($year . '-' . $cause['T125Numero']) ?></h2>
    <div class="table-wrap"><table class="content-table kv"><tbody>
        <tr><th><?= e('Fecha') ?></th><td><?= e(trim((string) $cause['T125Fecha'])) ?></td></tr>
        <tr><th><?= e('Tercero') ?></th><td><?= e(trim((string) $cause['T125Nit']) . ' ' . trim((string) $cause['tercero_nombre'])) ?></td></tr>
        <tr><th><?= e('Observación') ?></th><td><?= e(trim((string) $cause['T125Observacion'])) ?></td></tr>
        <tr><th><?= e('Valor') ?></th><td><?= e($money((float) $cause['T125Valor'])) ?></td></tr>
        <tr><th><?= e('IVA descontable') ?></th><td><?= e($money((float) $cause['T125IVA'])) ?></td></tr>
        <?php foreach ($cause['retenciones'] as $w): ?><tr><th><?= e((string) $w['nombre']) ?><?= (float) $w['asumido'] > 0 ? e(' (asumida)') : '' ?></th><td><?= (float) $w['asumido'] > 0 ? '' : '-' ?><?= e($money((float) $w['valor'])) ?></td></tr><?php endforeach; ?>
        <?php if ($cause['T125ReteIVARegSimpl'] === 'S'): ?><tr><th><?= e('ReteIVA') ?></th><td>-<?= e($money(round((float) $cause['T125IVA'] * 0.15, 2))) ?></td></tr><?php endif; ?>
        <tr><th><?= e('Neto a pagar') ?></th><td><?= e($money((float) $cause['T125ValorNeto'])) ?></td></tr>
        <tr><th><?= e('Estado') ?></th><td><?= $cause['pago'] === null ? e('Pendiente') : e('Pagada (pago ' . $cause['pago'] . ')') ?></td></tr>
    </tbody></table></div>
    <h3><?= e('Conceptos') ?></h3>
    <div class="table-wrap"><table class="content-table"><thead><tr><th><?= e('Concepto') ?></th><th><?= e('Centro') ?></th><th><?= e('Valor') ?></th></tr></thead><tbody>
        <?php foreach ($cause['lineas'] as $l): ?><tr><td><?= e(trim($l['T126CodCpto']) . ' ' . trim((string) $l['nombre'])) ?></td><td><?= e(trim((string) $l['T126CodCentro'])) ?></td><td class="num"><?= e($money((float) $l['T126Valor'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php if ($writes && $cause['pago'] === null): ?>
        <p><a class="btn-principal" href="/gastos/pagar?a=<?= e(urlencode($year)) ?>&n=<?= e(urlencode($cause['T125Numero'])) ?>"><?= e('Pagar esta causación') ?></a></p>
        <?php if (perm('gastos', 'anular')): ?>
        <form method="post" action="/gastos/anular" data-confirmar="<?= e('Causación ' . $cause['T125Numero'] . '. ¿Anular esta causación? Se borra su documento contable.') ?>"><?= $token ?>
            <input type="hidden" name="anio" value="<?= e($year) ?>"><input type="hidden" name="numero" value="<?= e($cause['T125Numero']) ?>"><button class="btn-small"><i class="fas fa-ban"></i> <?= e('Anular causación') ?></button></form>
        <?php endif; ?>
    <?php endif; ?>

<?php elseif ($screen === 'pagar'): ?>
    <h2><?= $cause === null ? e('Pago directo de un gasto') : e('Pagar la causación ' . $year . '-' . $cause['T125Numero']) ?></h2>
    <?php if ($cause === null && !$concepts): ?>
    <p class="notice"><?= e('No hay conceptos disponibles para pago directo en ' . $year . '. Configure un concepto sin causación y sus cuentas en Conceptos.') ?></p>
    <?php else: ?>
    <form method="post" action="/gastos/pagar"><?= $token ?>
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token($v('solicitud'))) ?>">
        <input type="hidden" name="numero" value="<?= e($cause === null ? '' : $cause['T125Numero']) ?>"><input type="hidden" name="anio" value="<?= e($year) ?>">
        <div class="form-grid">
            <label><?= e('Fecha') ?><input type="text" name="fecha" value="<?= e($v('fecha', date('d/m/Y'))) ?>" maxlength="10" placeholder="dd/mm/aaaa" required></label>
            <label><?= e('Cuenta de banco o caja') ?><select name="banco" required><option value=""><?= e('Seleccione una cuenta') ?></option><?php foreach ($banks as $b): ?><option value="<?= e($b['codigo']) ?>"<?= $v('banco') === $b['codigo'] ? ' selected' : '' ?>><?= e($b['codigo'] . ' ' . $b['nombre']) ?></option><?php endforeach; ?></select></label>
            <?php if ($cause === null): ?>
            <label><?= e('Tercero') ?><input type="text" name="tercero" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e($v('tercero')) ?>" maxlength="20" required><?= contact_hint() ?></label><?= contact_suggest() ?>
            <label><?= e('Concepto') ?><select name="concepto" required><option value=""><?= e('Seleccione un concepto') ?></option><?php foreach ($concepts as $c): ?><option value="<?= e($c['codigo']) ?>"<?= $v('concepto') === $c['codigo'] ? ' selected' : '' ?>><?= e($c['codigo'] . ' ' . $c['nombre']) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Valor') ?><input type="number" name="valor" value="<?= e($v('valor')) ?>" min="0.01" step="0.01" required></label>
            <?php else: ?>
            <p><?= e('Valor a pagar') ?>: <strong><?= e($money((float) $cause['T125ValorNeto'])) ?></strong></p>
            <?php endif; ?>
            <label><?= e('Número de cheque') ?><input type="text" name="cheque" value="<?= e($v('cheque')) ?>" maxlength="10"></label>
            <label><?= e('Centro de costo') ?><input type="text" name="centro" value="<?= e($v('centro', '00')) ?>" maxlength="20"></label>
            <label class="wide"><?= e('Observación') ?><input type="text" name="observacion" value="<?= e($v('observacion')) ?>" maxlength="255"></label>
        </div>
        <button class="btn-principal"><?= e('Guardar pago') ?></button>
    </form>
    <?php endif; ?>

<?php elseif ($screen === 'conceptos'): ?>
    <h2><?= e('Conceptos de gastos') ?> <?= e($year) ?></h2>
    <div class="table-wrap"><table class="content-table"><thead><tr><th><?= e('Código') ?></th><th><?= e('Nombre') ?></th><th><?= e('Se causa') ?></th><th><?= e('Gasto') ?></th><th><?= e('Por pagar') ?></th><th><?= e('Banco') ?></th></tr></thead><tbody>
        <?php foreach ($concepts as $c): $a = $c['cuentas']; ?>
        <tr><td><?= e($c['codigo']) ?></td><td><?= e($c['nombre']) ?></td><td><?= $c['causa'] === 'S' ? e('Sí') : e('No') ?></td>
            <?php if ($a === null): ?><td colspan="3"><?= e('Sin cuentas configuradas') ?></td><?php else: ?><td><?= e($a['expense']) ?></td><td><?= e((string) $a['payable']) ?></td><td><?= e($a['bank']) ?></td><?php endif; ?></tr>
        <?php endforeach; ?>
    </tbody></table></div>
    <?php if ($writes): ?>
    <?php $tax_code = (string) ($tax_prior['codigo'] ?? '0'); ?>
    <h3><?= e('Cuentas del IVA descontable y de las retenciones') ?></h3>
    <div class="table-wrap"><table class="content-table"><thead><tr><th><?= e('Impuesto') ?></th><th><?= e('Cuenta') ?></th></tr></thead><tbody>
        <tr><td><?= e('IVA descontable') ?></td><td><?= e($taxes['iva'] ?: 'Sin cuenta') ?></td></tr>
        <tr><td><?= e('ReteIVA') ?></td><td><?= e($taxes['reteiva'] ?: 'Sin cuenta') ?></td></tr>
        <?php foreach ($taxes['retenciones'] as $w): ?><tr><td><?= e($w['codigo'] . ' ' . $w['nombre']) ?></td><td><?= e($w['cuenta'] ?: 'Sin cuenta') ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <form method="post" action="/gastos/conceptos"><?= $token ?>
        <input type="hidden" name="anio" value="<?= e($year) ?>">
        <div class="form-grid">
            <label><?= e('Impuesto') ?><select name="codigo"><option value="0"<?= $tax_code === '0' ? ' selected' : '' ?>><?= e('IVA descontable') ?></option><option value="RIVA"<?= $tax_code === 'RIVA' ? ' selected' : '' ?>><?= e('ReteIVA') ?></option><?php foreach ($taxes['retenciones'] as $w): ?><option value="<?= e($w['codigo']) ?>"<?= $tax_code === $w['codigo'] ? ' selected' : '' ?>><?= e($w['codigo'] . ' ' . $w['nombre']) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Cuenta') ?><input type="text" name="cuenta" value="<?= e((string) ($tax_prior['cuenta'] ?? '')) ?>" maxlength="20" required></label>
        </div>
        <button class="btn-principal"><?= e('Guardar cuenta') ?></button>
    </form>
    <h3><?= e('Crear un concepto o cambiar sus cuentas') ?></h3>
    <form method="post" action="/gastos/conceptos"><?= $token ?>
        <input type="hidden" name="anio" value="<?= e($year) ?>">
        <div class="form-grid">
            <label><?= e('Código (vacío para uno nuevo)') ?><input type="text" name="codigo" value="<?= e($v('codigo')) ?>" maxlength="5"></label>
            <label><?= e('Nombre') ?><input type="text" name="nombre" value="<?= e($v('nombre')) ?>" maxlength="50" required></label>
            <label><?= e('Se causa antes de pagar') ?><select name="causa"><option value="S"<?= $v('causa', 'S') === 'S' ? ' selected' : '' ?>><?= e('Sí: causación y pago') ?></option><option value="N"<?= $v('causa') === 'N' ? ' selected' : '' ?>><?= e('No: solo pago directo') ?></option></select></label>
            <label><?= e('Cuenta del gasto') ?><input type="text" name="gasto" value="<?= e($v('gasto')) ?>" maxlength="20" required></label>
            <label><?= e('Cuenta por pagar (si se causa)') ?><input type="text" name="por_pagar" value="<?= e($v('por_pagar')) ?>" maxlength="20"></label>
            <label><?= e('Cuenta de banco o caja por defecto') ?><input type="text" name="banco" value="<?= e($v('banco')) ?>" maxlength="20" required></label>
        </div>
        <button class="btn-principal"><?= e('Guardar concepto') ?></button>
    </form>
    <?php endif; ?>
<?php endif; ?>
</div>
