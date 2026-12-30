<?php
// Payroll screens: periods, concepts, settlement, accounting setup. The server checks everything again on save.
// FILE: app/extras/payroll/page.php
$v = static fn(string $k, string $def = ''): string => (string) (($prior ?? [])[$k] ?? $def);
$money = static fn(float $n): string => number_format($n, 2, ',', '.');
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
$natures = ['D' => 'Devengado (suma)', 'X' => 'Deducido (resta)', 'O' => 'Otro (ni suma ni resta)'];
?>
<div class="area-content">
    <nav class="hotel-menu">
        <a class="btn-small" href="/modulo/nomina"><i class="fas fa-id-card"></i> <?= e('Consulta de liquidaciones') ?></a>
        <a class="btn-small" href="/nomina/periodos"><?= e('Períodos') ?></a>
        <a class="btn-small" href="/nomina/conceptos"><?= e('Conceptos') ?></a>
        <a class="btn-small" href="/nomina/funcionarios"><?= e('Funcionarios') ?></a>
        <a class="btn-small" href="/nomina/novedades"><?= e('Novedades') ?></a>
        <a class="btn-small" href="/nomina/vales"><?= e('Vales de anticipo') ?></a>
        <a class="btn-small" href="/nomina/liquidar"><?= e('Liquidación periódica') ?></a>
        <a class="btn-small" href="/nomina/contable"><?= e('Parametrización contable') ?></a>
    </nav>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

<?php if ($screen === 'periodos'): ?>
    <h2><?= e('Períodos de nómina') ?></h2>
    <?php if ($writes): ?>
    <p><a class="btn-principal" href="/nomina/periodo"><i class="fas fa-plus"></i> <?= e('Nuevo período') ?></a></p>
    <form method="post" action="/nomina/periodos"><?= $token ?>
        <div class="form-grid">
            <label><?= e('Año') ?><input type="text" name="anio" maxlength="4" value="<?= e(date('Y')) ?>" required></label>
            <label><?= e('Periodicidad') ?><select name="tipo"><option value="M"><?= e('Mensual (12 períodos)') ?></option><option value="Q"><?= e('Quincenal (24 períodos)') ?></option></select></label>
        </div>
        <button class="btn-small"><?= e('Crear los períodos del año') ?></button>
    </form>
    <?php endif; ?>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Código') ?></th><th><?= e('Nombre') ?></th><th><?= e('Desde') ?></th><th><?= e('Hasta') ?></th><th><?= e('Periódico') ?></th><th><?= e('Bloqueado') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($periods as $p): ?>
            <tr><td><?= e(trim($p['T138Codigo'])) ?></td><td><?= e(trim($p['T138Nombre'])) ?></td><td><?= e(trim($p['T138FechaIni'])) ?></td><td><?= e(trim($p['T138FechaFin'])) ?></td>
                <td><?= trim($p['T138LiquidaPeriodico']) === 'S' ? e('Sí') : e('No') ?></td><td><?= trim($p['T138Bloqueado']) === 'S' ? e('Sí') : e('No') ?></td>
                <td><a class="btn-small" href="/nomina/liquidar?p=<?= e(urlencode(trim($p['T138Codigo']))) ?>"><?= e('Liquidar') ?></a>
                <?php if ($writes): ?> <a class="btn-small" href="/nomina/periodo?c=<?= e(urlencode(trim($p['T138Codigo']))) ?>"><?= e('Editar') ?></a><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (!$periods): ?><p><?= e('Aún no hay períodos.') ?></p><?php endif; ?>

<?php elseif ($screen === 'periodo'): ?>
    <h2><?= e($code === '' ? 'Nuevo período' : 'Período ' . $code) ?></h2>
    <form method="post" action="/nomina/periodo"><?= $token ?><input type="hidden" name="codigo" value="<?= e($code) ?>">
        <div class="form-grid">
            <label><?= e('Nombre') ?><input type="text" name="nombre" maxlength="50" value="<?= e($v('nombre')) ?>" required></label>
            <label><?= e('Fecha inicial (dd/mm/aaaa)') ?><input type="text" name="fecha_ini" maxlength="10" value="<?= e($v('fecha_ini')) ?>" required></label>
            <label><?= e('Fecha final (dd/mm/aaaa)') ?><input type="text" name="fecha_fin" maxlength="10" value="<?= e($v('fecha_fin')) ?>" required></label>
            <label><input type="checkbox" name="periodico" value="S"<?= $v('periodico', 'S') === 'S' ? ' checked' : '' ?>> <?= e('Periódico') ?></label>
            <label><input type="checkbox" name="navidad" value="S"<?= $v('navidad') === 'S' ? ' checked' : '' ?>> <?= e('Liquida prima de navidad') ?></label>
            <label><input type="checkbox" name="servicios" value="S"<?= $v('servicios') === 'S' ? ' checked' : '' ?>> <?= e('Liquida prima de servicios') ?></label>
            <label><input type="checkbox" name="vacaciones" value="S"<?= $v('vacaciones') === 'S' ? ' checked' : '' ?>> <?= e('Liquida vacaciones') ?></label>
            <label><input type="checkbox" name="definitiva" value="S"<?= $v('definitiva') === 'S' ? ' checked' : '' ?>> <?= e('Liquidación definitiva') ?></label>
            <label><input type="checkbox" name="bloqueado" value="S"<?= $v('bloqueado') === 'S' ? ' checked' : '' ?>> <?= e('Bloqueado') ?></label>
        </div>
        <p class="dim"><?= e('El código lo asigna el sistema y es también el número del comprobante contable de la causación.') ?></p>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar período') ?></button>
    </form>

<?php elseif ($screen === 'conceptos'): ?>
    <h2><?= e('Conceptos de nómina') ?></h2>
    <?php if ($writes): ?><p><a class="btn-principal" href="/nomina/concepto"><i class="fas fa-plus"></i> <?= e('Nuevo concepto') ?></a></p><?php endif; ?>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Código') ?></th><th><?= e('Nombre') ?></th><th><?= e('Tipo') ?></th><th><?= e('Naturaleza') ?></th><th><?= e('Valor o fórmula') ?></th><th><?= e('Beneficiario') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($concepts as $c): $es_f = trim($c['T137Tipo']) === '1'; ?>
            <tr><td><?= e(trim($c['T137Codigo'])) ?></td><td><?= e(trim($c['T137Nombre'])) ?></td><td><?= e($es_f ? 'Fórmula' : 'Valor') ?></td>
                <td><?= e(explode(' ', $natures[payroll_nature($c)])[0]) ?></td>
                <td><?= e($es_f ? trim($c['T137Formula']) : trim($c['T137Valor'])) ?></td>
                <td><?= e(PAYROLL_PAYEES[trim($c['T137NitBeneficiario'])][0] ?? trim($c['T137NitBeneficiario'])) ?></td>
                <td><?php if ($writes): ?><a class="btn-small" href="/nomina/concepto?c=<?= e(urlencode(trim($c['T137Codigo']))) ?>"><?= e('Editar') ?></a>
                    <a class="btn-small" href="/nomina/contable?c=<?= e(urlencode(trim($c['T137Codigo']))) ?>"><?= e('Contabilidad') ?></a><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (!$concepts): ?><p><?= e('Aún no hay conceptos.') ?></p><?php endif; ?>

<?php elseif ($screen === 'concepto'): ?>
    <h2><?= e($code === '' ? 'Nuevo concepto' : 'Concepto ' . $code) ?></h2>
    <form method="post" action="/nomina/concepto"><?= $token ?><input type="hidden" name="codigo" value="<?= e($code) ?>">
        <div class="form-grid">
            <label><?= e('Nombre') ?><input type="text" name="nombre" maxlength="50" value="<?= e($v('nombre')) ?>" required></label>
            <label><?= e('Tipo') ?><select name="tipo"><option value="0"<?= $v('tipo') === '0' ? ' selected' : '' ?>><?= e('Valor') ?></option><option value="1"<?= $v('tipo') === '1' ? ' selected' : '' ?>><?= e('Fórmula') ?></option></select></label>
            <label><?= e('Valor (si es de tipo valor)') ?><input type="text" name="valor" maxlength="15" value="<?= e($v('valor', '0')) ?>"></label>
            <label><?= e('Fórmula, por ejemplo REDONDEAR[CPTO_1/30*CPTO_2:0]') ?><input type="text" name="formula" maxlength="200" value="<?= e($v('formula')) ?>"></label>
            <label><?= e('Naturaleza') ?><select name="naturaleza"><?php foreach ($natures as $k => $t): ?><option value="<?= e($k) ?>"<?= $v('naturaleza') === $k ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Beneficiario (vacío = el mismo funcionario)') ?>
                <select name="beneficiario"><option value=""><?= e('El funcionario') ?></option>
                <?php foreach (PAYROLL_PAYEES as $k => [$t]): ?><option value="<?= e($k) ?>"<?= $v('beneficiario') === $k ? ' selected' : '' ?>><?= e($t . ' del funcionario') ?></option><?php endforeach; ?>
                <?php if ($v('beneficiario') !== '' && !isset(PAYROLL_PAYEES[$v('beneficiario')])): ?><option value="<?= e($v('beneficiario')) ?>" selected><?= e($v('beneficiario')) ?></option><?php endif; ?>
                </select></label>
            <label><input type="checkbox" name="imprimir" value="S"<?= $v('imprimir') === 'S' ? ' checked' : '' ?>> <?= e('Imprimir en el desprendible') ?></label>
            <label><input type="checkbox" name="periodica" value="S"<?= $v('periodica') === 'S' ? ' checked' : '' ?>> <?= e('Liquidación periódica') ?></label>
            <label><input type="checkbox" name="navidad" value="S"<?= $v('navidad') === 'S' ? ' checked' : '' ?>> <?= e('Se liquida en prima de navidad') ?></label>
            <label><input type="checkbox" name="servicios" value="S"<?= $v('servicios') === 'S' ? ' checked' : '' ?>> <?= e('Se liquida en prima de servicios') ?></label>
            <label><input type="checkbox" name="vacaciones" value="S"<?= $v('vacaciones') === 'S' ? ' checked' : '' ?>> <?= e('Se liquida en vacaciones') ?></label>
            <label><input type="checkbox" name="definitiva" value="S"<?= $v('definitiva') === 'S' ? ' checked' : '' ?>> <?= e('Se liquida en la definitiva') ?></label>
            <label><?= e('Día de liquidación (vacío = todos)') ?><input type="text" name="dia" maxlength="2" value="<?= e($v('dia')) ?>"></label>
            <label><?= e('Fecha única de liquidación (01/01/1900 = sin fecha)') ?><input type="text" name="unica_fecha" maxlength="10" value="<?= e($v('unica_fecha', '01/01/1900')) ?>"></label>
            <label><?= e('Columna de la planilla de nómina') ?><input type="text" name="reporte" maxlength="2" value="<?= e($v('reporte')) ?>"></label>
            <label><?= e('Columna del archivo UGPP') ?><input type="text" name="ugpp" maxlength="2" value="<?= e($v('ugpp')) ?>"></label>
            <label><?= e('Columna de la planilla de seguridad social') ?><input type="text" name="planilla" maxlength="2" value="<?= e($v('planilla')) ?>"></label>
        </div>
        <p class="dim"><?= e('La fórmula usa conceptos en lugar de celdas: CPTO_1 es el concepto 1. Se admiten + - * / paréntesis, REDONDEAR[valor:decimales], SI[a>b:si:no] (también < = >= <= <>) y SUMACPTO[concepto:días], que suma ese concepto en los períodos de los últimos días. Un concepto que no se liquida al funcionario vale cero en las fórmulas. Una novedad o una configuración fija reemplaza el valor o la fórmula del concepto (una novedad en 0 en pensión exime a un pensionado).') ?></p>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar concepto') ?></button>
    </form>

<?php elseif ($screen === 'funcionarios'): ?>
    <h2><?= e('Funcionarios de nómina') ?></h2>
    <?php if ($writes): ?><p><a class="btn-principal" href="/nomina/funcionario"><i class="fas fa-plus"></i> <?= e('Nuevo funcionario') ?></a></p><?php endif; ?>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Documento') ?></th><th><?= e('Nombre') ?></th><th><?= e('Asignación básica') ?></th><th><?= e('Ingreso') ?></th><th><?= e('Activo') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($staff as $f): ?>
            <tr><td><?= e(trim($f['T136Nit'])) ?></td><td><?= e($f['nombre']) ?></td><td class="num"><?= e($money((float) $f['T136AsignaBasica'])) ?></td>
                <td><?= e(trim($f['T136FechaIngreso'])) ?></td><td><?= trim($f['T136Activo']) === 'S' ? e('Sí') : e('No') ?></td>
                <td><a class="btn-small" href="/nomina/fijos?n=<?= e(urlencode(trim($f['T136Nit']))) ?>"><?= e('Configuración fija') ?></a>
                <?php if ($writes): ?> <a class="btn-small" href="/nomina/funcionario?n=<?= e(urlencode(trim($f['T136Nit']))) ?>"><?= e('Editar') ?></a><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (!$staff): ?><p><?= e('Aún no hay funcionarios.') ?></p><?php endif; ?>

<?php elseif ($screen === 'funcionario'): ?>
    <h2><?= e($fresh_item ? 'Nuevo funcionario' : 'Funcionario ' . $v('nit')) ?></h2>
    <form method="post" action="/nomina/funcionario"><?= $token ?><input type="hidden" name="nuevo" value="<?= $fresh_item ? '1' : '0' ?>">
        <div class="form-grid">
            <?php if ($fresh_item): ?><label><?= e('Tercero') ?><input type="text" name="nit" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" maxlength="15" value="<?= e($v('nit')) ?>" required><?= contact_hint() ?></label><?= contact_suggest() ?>
            <?php else: ?><input type="hidden" name="nit" value="<?= e($v('nit')) ?>"><?php endif; ?>
            <label><?= e('Asignación básica') ?><input type="text" name="asigna" maxlength="15" value="<?= e($v('asigna', '0')) ?>"></label>
            <label><?= e('Fecha de ingreso (dd/mm/aaaa)') ?><input type="text" name="ingreso" maxlength="10" value="<?= e($v('ingreso')) ?>" required></label>
            <label><?= e('Fecha de retiro (vacía si sigue)') ?><input type="text" name="retiro" maxlength="10" value="<?= e($v('retiro')) ?>"></label>
            <label><input type="checkbox" name="activo" value="S"<?= $v('activo') === 'S' ? ' checked' : '' ?>> <?= e('Activo') ?></label>
            <label><?= e('Cargo') ?><select name="cargo"><option value=""><?= e('Sin cargo') ?></option><?php foreach ($options['cargos'] as $o): ?><option value="<?= e(trim($o['codigo'])) ?>"<?= $v('cargo') === trim($o['codigo']) ? ' selected' : '' ?>><?= e(trim($o['nombre'])) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Área') ?><select name="area"><option value=""><?= e('Sin área') ?></option><?php foreach ($options['areas'] as $o): ?><option value="<?= e(trim($o['codigo'])) ?>"<?= $v('area') === trim($o['codigo']) ? ' selected' : '' ?>><?= e(trim($o['nombre'])) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Documento de la entidad de salud') ?><input type="text" name="eps" maxlength="15" value="<?= e($v('eps')) ?>"></label>
            <label><?= e('Documento de riesgos laborales') ?><input type="text" name="ars" maxlength="15" value="<?= e($v('ars')) ?>"></label>
            <label><?= e('Documento del fondo de pensión') ?><input type="text" name="pension" maxlength="15" value="<?= e($v('pension')) ?>"></label>
            <label><?= e('Documento de la caja de compensación') ?><input type="text" name="caja" maxlength="15" value="<?= e($v('caja')) ?>"></label>
            <label><?= e('Documento del fondo de cesantías (opcional)') ?><input type="text" name="ces" maxlength="15" value="<?= e($v('ces')) ?>"></label>
        </div>
        <p class="dim"><?= e('Las entidades deben existir en Terceros. Un activo necesita salud, riesgos y caja. Sin fondo de pensión (pensionado) no se liquidan los conceptos de pensión; sin fondo de cesantías se liquidan sin beneficiario.') ?></p>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar funcionario') ?></button>
    </form>

<?php elseif ($screen === 'fijos'): ?>
    <h2><?= e('Configuración fija del funcionario ' . $tax_id) ?></h2>
    <p class="dim"><?= e('El valor se liquida en todos los períodos periódicos. Una novedad del período lo reemplaza.') ?></p>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Concepto') ?></th><th><?= e('Valor') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($fixed as $f): ?>
            <tr><td><?= e(trim($f['codigo']) . ' · ' . trim((string) $f['nombre'])) ?></td><td class="num"><?= e($money((float) $f['valor'])) ?></td>
                <td><?php if ($writes): ?><form method="post" action="/nomina/fijos"><?= $token ?><input type="hidden" name="nit" value="<?= e($tax_id) ?>"><input type="hidden" name="concepto" value="<?= e(trim($f['codigo'])) ?>"><input type="hidden" name="accion" value="quitar"><button class="btn-small"><?= e('Quitar') ?></button></form><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (!$fixed): ?><p><?= e('Sin configuración fija.') ?></p><?php endif; ?>
    <?php if ($writes): ?>
    <form method="post" action="/nomina/fijos"><?= $token ?><input type="hidden" name="nit" value="<?= e($tax_id) ?>"><input type="hidden" name="accion" value="grabar">
        <div class="form-grid">
            <label><?= e('Concepto') ?><select name="concepto"><?php foreach ($values as $c): ?><option value="<?= e(trim($c['T137Codigo'])) ?>"><?= e(trim($c['T137Codigo']) . ' · ' . trim($c['T137Nombre'])) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Valor') ?><input type="text" name="valor" maxlength="15" required></label>
        </div>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar') ?></button>
    </form>
    <?php endif; ?>

<?php elseif ($screen === 'novedades'): ?>
    <h2><?= e('Novedades por período') ?></h2>
    <form class="search" method="get" action="/nomina/novedades">
        <select name="p"><option value=""><?= e('Elija el período') ?></option>
        <?php foreach ($periods as $p): ?><option value="<?= e(trim($p['T138Codigo'])) ?>"<?= $period && trim($p['T138Codigo']) === trim($period['T138Codigo']) ? ' selected' : '' ?>><?= e(trim($p['T138Codigo']) . ' · ' . trim($p['T138Nombre'])) ?></option><?php endforeach; ?></select>
        <button class="btn-small"><?= e('Ver') ?></button>
    </form>
    <?php if ($period): ?>
    <p class="dim"><?= e('Solo para ese período. Reemplaza la configuración fija y el valor del concepto. Después de cambiarlas, vuelva a liquidar.') ?></p>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Funcionario') ?></th><th><?= e('Concepto') ?></th><th><?= e('Valor') ?></th><th><?= e('Observación') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($novelties as $n): ?>
            <tr><td><?= e(trim($n['nit']) . ' · ' . trim((string) $n['nombre'])) ?></td><td><?= e(trim($n['codigo']) . ' · ' . trim((string) $n['concepto'])) ?></td><td class="num"><?= e($money((float) $n['valor'])) ?></td><td><?= e(trim((string) $n['obs'])) ?></td>
                <td><?php if ($writes): ?><form method="post" action="/nomina/novedades"><?= $token ?><input type="hidden" name="p" value="<?= e(trim($period['T138Codigo'])) ?>"><input type="hidden" name="nit" value="<?= e(trim($n['nit'])) ?>"><input type="hidden" name="concepto" value="<?= e(trim($n['codigo'])) ?>"><input type="hidden" name="accion" value="quitar"><button class="btn-small"><?= e('Quitar') ?></button></form><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (!$novelties): ?><p><?= e('Sin novedades en este período.') ?></p><?php endif; ?>
    <?php if ($writes): ?>
    <form method="post" action="/nomina/novedades"><?= $token ?><input type="hidden" name="p" value="<?= e(trim($period['T138Codigo'])) ?>"><input type="hidden" name="accion" value="grabar">
        <div class="form-grid">
            <label><?= e('Funcionario') ?><select name="nit"><?php foreach ($staff as $f): ?><option value="<?= e(trim($f['T136Nit'])) ?>"><?= e(trim($f['T136Nit']) . ' · ' . $f['nombre']) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Concepto') ?><select name="concepto"><?php foreach ($values as $c): ?><option value="<?= e(trim($c['T137Codigo'])) ?>"><?= e(trim($c['T137Codigo']) . ' · ' . trim($c['T137Nombre'])) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Valor') ?><input type="text" name="valor" maxlength="15" required></label>
            <label><?= e('Observación') ?><input type="text" name="obs" maxlength="255"></label>
        </div>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar novedad') ?></button>
    </form>
    <?php endif; ?>
    <?php endif; ?>

<?php elseif ($screen === 'vales'): ?>
    <h2><?= e('Vales de anticipo') ?></h2>
    <?php if ($writes): ?>
    <form method="post" action="/nomina/vales"><?= $token ?><input type="hidden" name="accion" value="grabar">
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token()) ?>">
        <div class="form-grid">
            <label><?= e('Funcionario') ?><select name="nit" required><option value=""><?= e('Elija el funcionario') ?></option><?php foreach ($staff as $f): ?><option value="<?= e(trim($f['T136Nit'])) ?>"><?= e(trim($f['T136Nit']) . ' · ' . $f['nombre']) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Período en que se descuenta') ?><select name="p" required><option value=""><?= e('Elija el período') ?></option><?php foreach ($periods as $p): ?><option value="<?= e(trim($p['T138Codigo'])) ?>"><?= e(trim($p['T138Codigo']) . ' · ' . trim($p['T138Nombre'])) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Valor') ?><input type="text" name="valor" inputmode="decimal" maxlength="12" required></label>
            <label><?= e('Motivo') ?><input type="text" name="motivo" maxlength="200" required></label>
        </div>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar vale') ?></button>
    </form>
    <?php endif; ?>
    <div class="table-wrap"><table class="content-table">
        <thead><tr><th><?= e('Vale') ?></th><th><?= e('Fecha') ?></th><th><?= e('Funcionario') ?></th><th><?= e('Período') ?></th><th><?= e('Motivo') ?></th><th><?= e('Valor') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($vouchers as $v): $gone = $v['Anulado'] === 'S'; ?>
            <tr><td><?= e($v['Numero']) ?></td><td><?= e($v['Fecha']) ?></td><td><?= e(trim((string) $v['nombre'])) ?></td><td><?= e((string) $v['periodo_nombre']) ?></td><td><?= e($v['Motivo']) ?></td><td class="num"><?= e($money((float) $v['Valor'])) ?></td>
                <td><?php if ($gone): ?><?= e('Anulado') ?><?php else: ?>
                    <?php if (perm('nomina', 'imprimir')): ?><a class="btn-small" href="/nomina/vale?n=<?= e(urlencode($v['Numero'])) ?>"><?= e('Imprimir') ?></a><?php endif; ?>
                    <?php if ($writes && perm('nomina', 'anular')): ?><form method="post" action="/nomina/vales"><?= $token ?><input type="hidden" name="accion" value="anular"><input type="hidden" name="numero" value="<?= e($v['Numero']) ?>"><button class="btn-small"><?= e('Anular') ?></button></form><?php endif; ?>
                <?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (!$vouchers): ?><p><?= e('Sin vales.') ?></p><?php endif; ?>
    <?php if ($writes): ?>
    <h3><?= e('Configuración de los vales') ?></h3>
    <p class="dim"><?= e('El concepto es un deducido de valor cero. Su cuenta crédito, en la parametrización contable, es la de anticipos a trabajadores.') ?></p>
    <form method="post" action="/nomina/vales"><?= $token ?><input type="hidden" name="accion" value="config">
        <div class="form-grid">
            <label><?= e('Tipo de documento') ?><select name="tipo"><option value=""></option><?php foreach ($options['types'] as $o): ?><option value="<?= e($o['codigo']) ?>"<?= $o['codigo'] === $config['TipoDoc'] ? ' selected' : '' ?>><?= e($o['codigo'] . ' · ' . $o['nombre']) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Cuenta de salida') ?><select name="cuenta"><option value=""></option><?php foreach ($options['accounts'] as $o): ?><option value="<?= e($o['codigo']) ?>"<?= $o['codigo'] === $config['Cuenta'] ? ' selected' : '' ?>><?= e($o['codigo'] . ' · ' . $o['nombre']) ?></option><?php endforeach; ?></select></label>
            <label><?= e('Concepto de descuento') ?><select name="concepto"><option value=""></option><?php foreach ($options['concepts'] as $o): ?><option value="<?= e(trim($o['T137Codigo'])) ?>"<?= trim($o['T137Codigo']) === trim($config['Concepto']) ? ' selected' : '' ?>><?= e(trim($o['T137Codigo']) . ' · ' . trim($o['T137Nombre'])) ?></option><?php endforeach; ?></select></label>
        </div>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar configuración') ?></button>
    </form>
    <?php endif; ?>

<?php elseif ($screen === 'liquidar'): ?>
    <h2><?= e('Liquidación periódica') ?></h2>
    <form class="search" method="get" action="/nomina/liquidar">
        <select name="p"><option value=""><?= e('Elija el período') ?></option>
        <?php foreach ($periods as $p): ?><option value="<?= e(trim($p['T138Codigo'])) ?>"<?= $period && trim($p['T138Codigo']) === trim($period['T138Codigo']) ? ' selected' : '' ?>><?= e(trim($p['T138Codigo']) . ' · ' . trim($p['T138Nombre'])) ?></option><?php endforeach; ?></select>
        <button class="btn-small"><?= e('Ver') ?></button>
    </form>
    <?php if ($period): ?>
        <p><?= e(trim($period['T138Nombre']) . ' (' . trim($period['T138FechaIni']) . ' a ' . trim($period['T138FechaFin']) . ')') ?>
            <?= $posted ? e(' · Contabilizado: documento ' . PAYROLL_DOCTYPE . '-' . payroll_code($period['T138Codigo'])) : '' ?></p>
        <?php if ($writes && !$posted): ?>
        <form method="post" action="/nomina/liquidar"><?= $token ?><input type="hidden" name="p" value="<?= e(trim($period['T138Codigo'])) ?>"><input type="hidden" name="accion" value="liquidar">
            <label><?= e('Documento de un solo funcionario (vacío = todos)') ?> <input type="text" name="nit" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" maxlength="15"><?= contact_hint() ?></label><?= contact_suggest() ?>
            <button class="btn-small"><?= e('Liquidar') ?></button>
        </form>
        <?php endif; ?>
        <?php if ($writes && !$posted && $summary): ?>
        <form method="post" action="/nomina/liquidar"><?= $token ?><input type="hidden" name="p" value="<?= e(trim($period['T138Codigo'])) ?>"><input type="hidden" name="accion" value="contabilizar">
            <button class="btn-small"><?= e('Contabilizar') ?></button>
        </form>
        <?php endif; ?>
        <div class="table-wrap"><table class="content-table">
            <thead><tr><th><?= e('Documento') ?></th><th><?= e('Funcionario') ?></th><th><?= e('Devengado') ?></th><th><?= e('Deducido') ?></th><th><?= e('Neto a pagar') ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($summary as $r): ?>
                <tr><td><?= e($r['nit']) ?></td><td><?= e($r['nombre']) ?></td><td class="num"><?= e($money((float) $r['devengado'])) ?></td><td class="num"><?= e($money((float) $r['deducido'])) ?></td>
                    <td class="num"><?= e($money((float) $r['devengado'] - (float) $r['deducido'])) ?></td>
                    <td><?php if ($can_print): ?><a class="btn-small" target="_blank" href="/nomina/desprendible?<?= e(http_build_query(['p' => trim($period['T138Codigo']), 'n' => $r['nit']])) ?>"><?= e('Desprendible') ?></a><?php endif; ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (!$summary): ?><p><?= e('Este período aún no se ha liquidado.') ?></p><?php endif; ?>
    <?php endif; ?>

<?php elseif ($screen === 'contable'): ?>
    <h2><?= e('Parametrización contable de conceptos') ?></h2>
    <p class="dim"><?= e('Documento contable tipo ' . PAYROLL_DOCTYPE . '; el número es el código del período.') ?></p>
    <form class="search" method="get" action="/nomina/contable">
        <input type="text" name="a" maxlength="4" value="<?= e($year) ?>">
        <select name="c"><option value=""><?= e('Elija el concepto') ?></option>
        <?php foreach ($concepts as $c): ?><option value="<?= e(trim($c['T137Codigo'])) ?>"<?= $concept && trim($c['T137Codigo']) === trim($concept['T137Codigo']) ? ' selected' : '' ?>><?= e(trim($c['T137Codigo']) . ' · ' . trim($c['T137Nombre'])) ?></option><?php endforeach; ?></select>
        <button class="btn-small"><?= e('Cargar') ?></button>
    </form>
    <?php if ($concept && $accounts['protected']): ?>
        <p class="notice"><?= e('La parametrización importada contiene expresiones o campos que SORI aún no admite.') ?></p>
    <?php elseif ($concept && $writes):
        $tax_ids = ['' => 'Sin tercero', 'NIT_TERCERO' => 'El funcionario', 'NIT_BENEFICIARIO' => 'El beneficiario del concepto'];
        foreach (PAYROLL_PAYEES as $key => [$label]) {
            $tax_ids[$key] = $label;
        }
        $blank = ['id' => '', 'side' => 'debito', 'account' => '', 'tax_id' => '', 'points' => 0];
        $rows = $typed_rows ?? $accounts['rows'] ?: [array_replace($blank, ['points' => 10000]), array_replace($blank, ['side' => 'credito', 'points' => 10000])];
        $print_row = static function (array $row, string|int $index) use ($tax_ids): void {
            $name = 'partidas[' . $index . ']';
        ?>
            <tr>
                <td><input type="hidden" data-field="id" name="<?= e($name . '[id]') ?>" value="<?= e($row['id']) ?>">
                    <select data-field="side" name="<?= e($name . '[side]') ?>" aria-label="<?= e('Lado de la partida') ?>">
                        <option value="debito"<?= $row['side'] === 'debito' ? ' selected' : '' ?>><?= e('Débito') ?></option>
                        <option value="credito"<?= $row['side'] === 'credito' ? ' selected' : '' ?>><?= e('Crédito') ?></option>
                    </select>
                </td>
                <td><input type="text" data-field="account" name="<?= e($name . '[account]') ?>" maxlength="20" value="<?= e($row['account']) ?>" aria-label="<?= e('Cuenta') ?>" required></td>
                <td><select data-field="tax_id" name="<?= e($name . '[tax_id]') ?>" aria-label="<?= e('Tercero') ?>"><?php foreach ($tax_ids as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $row['tax_id'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?></select></td>
                <td><input type="number" data-field="percent" name="<?= e($name . '[percent]') ?>" min="0.01" max="100" step="0.01" value="<?= e($row['points'] ? (string) ($row['points'] / 100) : '') ?>" aria-label="<?= e('Porcentaje') ?>" required></td>
                <td><button type="button" class="btn-small" data-remove-payroll-account><?= e('Quitar partida') ?></button></td>
            </tr>
        <?php }; ?>
        <form method="post" action="/nomina/contable" data-payroll-accounts><?= $token ?><input type="hidden" name="anio" value="<?= e($year) ?>"><input type="hidden" name="codigo" value="<?= e(trim($concept['T137Codigo'])) ?>">
            <p class="dim"><?= e('Las partidas de débito y las de crédito deben sumar 100 % por separado.') ?></p>
            <div class="table-wrap"><table class="content-table">
                <thead><tr><th><?= e('Lado') ?></th><th><?= e('Cuenta') ?></th><th><?= e('Tercero') ?></th><th><?= e('Porcentaje') ?></th><th><?= e('Acción') ?></th></tr></thead>
                <tbody><?php foreach ($rows as $i => $row) { $print_row($row, $i); } ?></tbody>
            </table></div>
            <template><?php $print_row($blank, 'new'); ?></template>
            <button type="button" class="btn-small" data-add-payroll-account><?= e('Añadir partida') ?></button>
            <button class="btn-small" name="accion" value="auto"><?= e('Automático (genera los terceros)') ?></button>
            <button class="btn-small" name="accion" value="grabar"><i class="fas fa-save"></i> <?= e('Grabar') ?></button>
        </form>
    <?php endif; ?>
<?php endif; ?>
</div>
