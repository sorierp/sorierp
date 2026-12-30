<?php
// Hotel screens: panel, bookings, check-in, folio, check-out and rack. The server checks everything again on save.
// FILE: app/extras/hotel/page.php
$v = static fn(string $k, string $def = ''): string => (string) (($prior ?? [])[$k] ?? $def);
$money = static fn(float $n): string => value_format((string) round($n, 2), 'dinero');
$options_sel = static function (array $list, string $current, string $col = 'codigo'): string {
    $h = '';
    foreach ($list as $x) {
        $h .= '<option value="' . e($x[$col]) . '"' . ($x[$col] === $current ? ' selected' : '') . '>' . e(trim($x['nombre'])) . '</option>';
    }
    return $h;
};
$token = '<input type="hidden" name="csrf" value="' . e(csrf()) . '">';
?>
<div class="area-content">
    <nav class="hotel-menu">
        <a class="btn-small" href="/hotel"><i class="fas fa-hotel"></i> <?= e('Panel') ?></a>
        <a class="btn-small" href="/hotel/reservas"><?= e('Reservas') ?></a>
        <?php if ($writes): ?>
        <a class="btn-small" href="/hotel/reserva"><?= e('Nueva reserva') ?></a>
        <a class="btn-small" href="/hotel/ingreso"><?= e('Ingreso (check-in)') ?></a>
        <?php endif; ?>
        <a class="btn-small" href="/hotel/rack"><?= e('Rack') ?></a>
    </nav>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>

<?php if ($screen === 'panel'): ?>
    <h2><i class="fas fa-hotel"></i> <?= e('Habitaciones') ?></h2>
    <p class="hotel-leyenda">
        <?php foreach (HOTEL_STATES as [$name, $kind]): ?><span class="hab <?= e($kind) ?>"><?= e($name) ?></span><?php endforeach; ?>
    </p>
    <?php if (!$rooms): ?><p><?= e('Aún no hay habitaciones.') ?></p><?php endif; ?>
    <div class="hotel-panel">
    <?php foreach ($rooms as $h): $est = HOTEL_STATES[$h['estado']] ?? ['Sin estado', 'free']; ?>
        <div class="hab <?= e($est[1]) ?>">
            <strong><?= e($h['nombre']) ?></strong>
            <small><?= e(trim((string) $h['tipo'])) ?> · <?= e($est[0]) ?></small>
            <?php if ($h['huesped']): ?><small><?= e($h['huesped']) ?></small><?php endif; ?>
            <?php if ($h['folio']): ?><a href="/hotel/folio?f=<?= e(urlencode($h['folio'])) ?>"><?= e('Folio') ?> <?= e($h['folio']) ?></a><?php endif; ?>
            <?php if ($writes && in_array($h['estado'], ['1', '4', '5'], true)): ?>
            <form method="post" action="/hotel"><?= $token ?>
                <input type="hidden" name="accion" value="estado"><input type="hidden" name="habitacion" value="<?= e($h['codigo']) ?>">
                <select name="estado">
                    <?php foreach (['1', '4', '5'] as $c): ?><option value="<?= $c ?>"<?= $c === $h['estado'] ? ' selected' : '' ?>><?= e(HOTEL_STATES[$c][0]) ?></option><?php endforeach; ?>
                </select>
                <button class="btn-small"><?= e('Cambiar') ?></button>
            </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </div>
    <?php if ($writes): ?>
    <h3><?= e('Agregar habitación') ?></h3>
    <form method="post" action="/hotel"><?= $token ?><input type="hidden" name="accion" value="crear">
        <div class="form-grid">
            <label><?= e('Código') ?><input type="text" name="codigo" maxlength="5" required></label>
            <label><?= e('Nombre') ?><input type="text" name="nombre" maxlength="100" required></label>
            <label><?= e('Tipo') ?><select name="tipo"><?= $options_sel($options['tipos'], '') ?></select></label>
        </div>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar habitación') ?></button>
    </form>
    <h3><?= e('Auditoría nocturna') ?></h3>
    <form method="post" action="/hotel"><?= $token ?><input type="hidden" name="accion" value="nocturna">
        <label><?= e('Concepto de alojamiento (servicio de valor libre)') ?> <input type="text" name="concepto" maxlength="20" required></label>
        <button class="btn-small"><?= e('Cargar el alojamiento de hoy a las habitaciones ocupadas') ?></button>
    </form>
    <?php endif; ?>

<?php elseif ($screen === 'reservas'): ?>
    <h2><?= e('Reservas') ?></h2>
    <form class="search" method="get" action="/hotel/reservas">
        <input type="text" name="q" data-suggest="/api/sugerir-reservas" autocomplete="off" value="<?= e($q) ?>" placeholder="<?= e('Número, documento o nombre') ?>" maxlength="60">
        <script src="/resources/search_bar.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/search_bar.js') ?>"></script>
        <button class="btn-small"><?= e('Filtrar') ?></button>
    </form>
    <table class="content-table">
        <thead><tr><th><?= e('Número') ?></th><th><?= e('Estado') ?></th><th><?= e('Cliente') ?></th><th><?= e('Llegada') ?></th><th><?= e('Salida') ?></th><th><?= e('Habitaciones') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($bookings as $r): ?>
            <tr>
                <td><?= e($r['numero']) ?></td><td><?= e(['1' => 'Vigente', '2' => 'Con ingreso', '3' => 'Anulada'][$r['estado']] ?? $r['estado']) ?></td>
                <td><?= e($r['cliente']) ?></td><td><?= e($r['llegada']) ?></td><td><?= e($r['salida']) ?></td><td><?= e((string) $r['habitaciones']) ?></td>
                <td>
                <?php if ($writes && $r['estado'] === '1'): ?>
                    <?php if (!$r['tiene_ingresos'] && perm('hotel', 'anular')): ?>
                        <form method="post" action="/hotel/reservas"><?= $token ?><input type="hidden" name="numero" value="<?= e($r['numero']) ?>">
                            <button class="btn-small"><?= e('Anular') ?></button></form>
                    <?php elseif ($r['tiene_ingresos']): ?>
                        <?= e('La reserva ya tiene ingresos y no se puede anular.') ?>
                    <?php endif; ?>
                    <a class="btn-small" href="/hotel/ingreso?reserva=<?= e(urlencode($r['numero'])) ?>"><?= e('Ingreso') ?></a>
                <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

<?php elseif ($screen === 'reserva'): ?>
    <h2><?= e('Nueva reserva') ?></h2>
    <form method="post" action="/hotel/reserva"><?= $token ?>
        <div class="form-grid">
            <label><?= e('Fecha') ?><input type="text" name="fecha" value="<?= e($v('fecha', date('d/m/Y'))) ?>" maxlength="10"></label>
            <label><?= e('Plan') ?><select name="plan"><?= $options_sel($options['planes'], $v('plan')) ?></select></label>
            <label><?= e('Tercero') ?><input type="text" name="tercero" list="lista-tercero" autocomplete="off" placeholder="<?= e('Documento o nombre') ?>" value="<?= e($v('tercero')) ?>" maxlength="15" required><?= contact_hint() ?></label><?= contact_suggest() ?>
            <label><?= e('Llegada') ?><input type="text" name="llegada" value="<?= e($v('llegada')) ?>" maxlength="10" placeholder="dd/mm/aaaa" required></label>
            <label><?= e('Salida') ?><input type="text" name="salida" value="<?= e($v('salida')) ?>" maxlength="10" placeholder="dd/mm/aaaa" required></label>
            <label><?= e('Hora de llegada') ?><input type="text" name="hora" value="<?= e($v('hora', '14:00')) ?>" maxlength="5"></label>
            <label><?= e('Forma de pago') ?><select name="pago"><option value=""></option><?= $options_sel($options['pagos'], $v('pago')) ?></select></label>
            <label class="wide"><?= e('Observaciones') ?><input type="text" name="observacion" value="<?= e($v('observacion')) ?>" maxlength="255"></label>
        </div>
        <p><?= e('El cliente debe existir en') ?> <?php if (perm('terceros', 'grabar')): ?><a href="/modulo/terceros/nuevo"><?= e('Terceros') ?></a><?php else: ?>Terceros<?php endif; ?>.</p>
        <h3><?= e('Habitaciones') ?></h3>
        <table class="content-table">
            <thead><tr><th><?= e('Habitación') ?></th><th><?= e('Clase') ?></th><th><?= e('Adultos') ?></th><th><?= e('Niños') ?></th><th><?= e('Valor por noche (vacío = tarifa del plan)') ?></th></tr></thead>
            <tbody>
            <?php for ($i = 0; $i < 4; $i++): ?>
                <tr>
                    <td><select name="habitacion[]"><option value=""></option><?= $options_sel($options['habitaciones'], (string) ($prior['habitacion'][$i] ?? '')) ?></select></td>
                    <td><select name="clase[]"><?= $options_sel($options['clases'], (string) ($prior['clase'][$i] ?? '')) ?></select></td>
                    <td><input type="number" name="adultos[]" min="1" max="99" value="<?= e((string) ($prior['adultos'][$i] ?? '')) ?>"></td>
                    <td><input type="number" name="ninos[]" min="0" max="99" value="<?= e((string) ($prior['ninos'][$i] ?? '0')) ?>"></td>
                    <td><input type="number" name="valor[]" min="0" step="0.01" value="<?= e((string) ($prior['valor'][$i] ?? '')) ?>"></td>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Guardar reserva') ?></button>
    </form>

<?php elseif ($screen === 'ingreso'): ?>
    <h2><?= e('Ingreso (check-in)') ?></h2>
    <?php if (empty($prior['habitacion']) && $booking): ?>
        <p><?= e('Reserva') ?> <?= e($booking['T822Numero']) ?> — <?= e($booking['cliente']) ?>. <?= e('Elija la habitación que ingresa:') ?></p>
        <ul>
        <?php foreach ($booking['lineas'] as $l): ?>
            <?php if ($l['tiene_ingreso']) { continue; } ?>
            <li><a href="/hotel/ingreso?reserva=<?= e(urlencode($booking['T822Numero'])) ?>&amp;habitacion=<?= e(urlencode($l['T823CodHabitacion'])) ?>"><?= e(trim((string) $l['habitacion'])) ?></a></li>
        <?php endforeach; ?>
        </ul>
    <?php else: ?>
    <form method="post" action="/hotel/ingreso"><?= $token ?>
        <input type="hidden" name="reserva" value="<?= e($v('reserva')) ?>">
        <div class="form-grid">
            <label><?= e('Plan') ?><select name="plan"><?= $options_sel($options['planes'], $v('plan')) ?></select></label>
            <label><?= e('Habitación') ?><select name="habitacion"><?= $options_sel($options['habitaciones'], $v('habitacion')) ?></select></label>
            <label><?= e('Clase') ?><select name="clase"><?= $options_sel($options['clases'], $v('clase')) ?></select></label>
            <label><?= e('Adultos') ?><input type="number" name="adultos" min="1" max="99" value="<?= e($v('adultos')) ?>" required></label>
            <label><?= e('Niños') ?><input type="number" name="ninos" min="0" max="99" value="<?= e($v('ninos', '0')) ?>"></label>
            <label><?= e('Valor por noche (vacío = tarifa del plan)') ?><input type="number" name="valor" min="0" step="0.01" value="<?= e($v('valor')) ?>"></label>
            <label><?= e('Llegada') ?><input type="text" name="llegada" value="<?= e($v('llegada', date('d/m/Y'))) ?>" maxlength="10"></label>
            <label><?= e('Salida') ?><input type="text" name="salida" value="<?= e($v('salida')) ?>" maxlength="10" required></label>
            <label><?= e('Motivo del viaje') ?><select name="motivo"><option value=""></option><?= $options_sel($options['motivos'], $v('motivo')) ?></select></label>
            <label class="wide"><?= e('Observaciones') ?><input type="text" name="observacion" value="<?= e($v('observacion')) ?>" maxlength="255"></label>
        </div>
        <h3><?= e('Huéspedes (documento). Todos deben quedar registrados; el primero es el titular.') ?></h3>
        <div class="form-grid" id="hotel-huespedes">
        <?php $hs = array_values((array) ($prior['huesped'] ?? [])); $guest_fields = min(198, max(6, count($hs))); ?>
        <?php for ($i = 0; $i < $guest_fields; $i++): ?>
            <label><?= e('Huésped') ?> <span><?= $i + 1 ?></span><input type="text" name="huesped[]" value="<?= e((string) ($hs[$i] ?? '')) ?>" maxlength="15"></label>
        <?php endfor; ?>
        </div>
        <button type="button" class="btn-small" id="hotel-agregar-huesped" hidden><?= e('Agregar huésped') ?></button>
        <script src="/resources/hotel_guests.js" defer></script>
        <p><?= e('Cada huésped debe existir en') ?> <?php if (perm('terceros', 'grabar')): ?><a href="/modulo/terceros/nuevo"><?= e('Terceros') ?></a><?php else: ?>Terceros<?php endif; ?>.</p>
        <button class="btn-small"><i class="fas fa-save"></i> <?= e('Registrar ingreso') ?></button>
    </form>
    <?php endif; ?>

<?php elseif ($screen === 'folio'): ?>
    <h2><?= e('Folio') ?> <?= e($folio['T824NumFolio']) ?> — <?= e(trim((string) $folio['habitacion'])) ?></h2>
    <p><?= e('Titular:') ?> <?= e($folio['titular']) ?> · <?= e('Llegada') ?> <?= e($folio['llegada']) ?> · <?= e('Salida') ?> <?= e($folio['salida']) ?> ·
        <?= e('Estado:') ?> <?= e($folio['abierto'] ? 'abierto' : ($folio['T824Estado'] === '3' ? 'ingreso anulado' : 'cerrado, factura ' . $folio['T824NumFactura'])) ?></p>
    <h3><?= e('Estado de cuenta') ?></h3>
    <table class="content-table">
        <thead><tr><th><?= e('Fecha') ?></th><th><?= e('Concepto') ?></th><th><?= e('Cantidad') ?></th><th><?= e('Total') ?></th><th></th></tr></thead>
        <tbody>
        <?php $may_cancel = $folio['abierto'] && $writes && perm('hotel', 'anular');
        $cancel_form = static fn(string $action, array $fields, string $question): string => '<form method="post" action="/hotel/folio">' . $token
            . '<input type="hidden" name="f" value="' . e($folio['T824NumFolio']) . '"><input type="hidden" name="accion" value="' . e($action) . '">'
            . implode('', array_map(static fn($n, $v): string => '<input type="hidden" name="' . e($n) . '" value="' . e($v) . '">', array_keys($fields), $fields))
            . '<button class="btn-small" data-confirmar="' . e($question) . '">' . e('Anular') . '</button></form>'; ?>
        <?php foreach ($folio['lineas'] as $l): ?>
            <tr><td><?= e($l['T825Fecha']) ?></td><td><?= e(trim($l['T825CodConcepto'] . ' ' . $l['nombre'])) ?></td><td class="num"><?= e(trim($l['T825Cantidad'])) ?></td><td class="num"><?= $money((float) $l['T825ValorTotal']) ?></td><td><?= $may_cancel ? $cancel_form('anular_cargo', ['linea' => $l['T825Consecutivo']], '¿Anular este cargo?') : '' ?></td></tr>
        <?php endforeach; ?>
        <tr><th colspan="3"><?= e('Total de cargos') ?></th><td class="num"><?= $money($folio['total_cargos']) ?></td></tr>
        <?php foreach ($folio['abonos'] as $a): ?>
            <tr><td><?= e($a['T626Fecha']) ?></td><td><?= e('Anticipo') ?> <?= e($a['T626PrefijoAbono'] . '-' . $a['T626NumAbono']) ?></td><td></td><td class="num">-<?= $money((float) $a['T626Valor']) ?></td><td><?= $may_cancel && (float) $a['T626Valor'] != 0.0 ? $cancel_form('anular_anticipo', ['prefijo' => $a['T626PrefijoAbono'], 'numero' => $a['T626NumAbono']], '¿Anular este anticipo?') : '' ?></td></tr>
        <?php endforeach; ?>
        <tr><th colspan="3"><?= e('Saldo por pagar') ?></th><td class="num"><?= $money($folio['saldo']) ?></td></tr>
        </tbody>
    </table>
    <?php if ($folio['abierto'] && $writes): ?>
    <h3><?= e('Cargar alojamiento de hoy') ?></h3>
    <form method="post" action="/hotel/folio"><?= $token ?><input type="hidden" name="f" value="<?= e($folio['T824NumFolio']) ?>"><input type="hidden" name="accion" value="alojamiento">
        <label><?= e('Concepto de alojamiento (servicio de valor libre)') ?> <input type="text" name="concepto" maxlength="20" required></label>
        <button class="btn-small"><?= e('Cargar') ?> <?= $money(hotel_num($folio['valor_noche'])) ?></button>
    </form>
    <h3><?= e('Cargo de consumo (minibar, restaurante, lavandería)') ?></h3>
    <form method="post" action="/hotel/folio"><?= $token ?><input type="hidden" name="f" value="<?= e($folio['T824NumFolio']) ?>"><input type="hidden" name="accion" value="cargo">
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token()) ?>">
        <label><?= e('Concepto') ?> <input type="text" name="concepto" maxlength="20" required></label>
        <label><?= e('Cantidad') ?> <input type="number" name="cantidad" min="1" step="0.01" value="1" required></label>
        <button class="btn-small"><?= e('Cargar al folio') ?></button>
    </form>
    <h3><?= e('Abono (anticipo)') ?></h3>
    <form method="post" action="/hotel/folio"><?= $token ?><input type="hidden" name="f" value="<?= e($folio['T824NumFolio']) ?>"><input type="hidden" name="accion" value="anticipo">
        <input type="hidden" name="solicitud" value="<?= e(charge_request_token()) ?>">
        <div class="form-grid">
            <label><?= e('Prefijo del comprobante') ?><select name="abono_prefijo"><?= $options_sel($accounts['prefijos'], $accounts['ultimo_prefijo']) ?></select></label>
            <label><?= e('Recibido en') ?><select name="cuenta"><?= $options_sel($accounts['accounts'], '') ?></select></label>
            <label><?= e('Valor') ?><input type="number" name="valor" min="1" step="any" required></label>
            <label><?= e('Detalle') ?><input type="text" name="observacion" maxlength="255"></label>
        </div>
        <button class="btn-small"><?= e('Guardar anticipo') ?></button>
    </form>
    <p><a class="btn-small" href="/hotel/salida?f=<?= e(urlencode($folio['T824NumFolio'])) ?>"><?= e('Salida (check-out)') ?></a></p>
    <?php if (!$folio['lineas'] && $folio['total_abonos'] == 0.0 && perm('hotel', 'anular')): ?>
    <form method="post" action="/hotel/folio"><?= $token ?><input type="hidden" name="f" value="<?= e($folio['T824NumFolio']) ?>"><input type="hidden" name="accion" value="anular">
        <button class="btn-small" data-confirmar="<?= e('¿Anular este ingreso?') ?>"><?= e('Anular ingreso') ?></button>
    </form>
    <?php endif; ?>
    <?php endif; ?>

<?php elseif ($screen === 'salida'): ?>
    <h2><?= e('Salida (check-out)') ?> — <?= e('Folio') ?> <?= e($folio['T824NumFolio']) ?></h2>
    <p><?= e('Total de cargos') ?> <?= $money($folio['total_cargos']) ?> · <?= e('Anticipos') ?> <?= $money($folio['total_abonos']) ?> · <?= e('Saldo') ?> <?= $money($folio['saldo']) ?>.
        <a href="/hotel/folio?f=<?= e(urlencode($folio['T824NumFolio'])) ?>"><?= e('Revisar el estado de cuenta') ?></a></p>
    <?php if ($folio['abierto']): ?>
    <form method="post" action="/hotel/salida"><?= $token ?><input type="hidden" name="f" value="<?= e($folio['T824NumFolio']) ?>">
        <div class="form-grid">
            <label><?= e('Prefijo de facturación') ?><select name="prefijo"><?= $options_sel($docs['prefijos'], $v('prefijo', (string) $docs['ultimo_prefijo'])) ?></select></label>
            <label><?= e('Forma de pago (con anticipos, a crédito)') ?><select name="pago"><?= $options_sel($docs['pagos'], $v('pago')) ?></select></label>
            <label><?= e('Vendedor') ?><select name="vendedor"><option value=""></option><?= $options_sel($docs['vendedores'], $v('vendedor')) ?></select></label>
        </div>
        <button class="btn-small"><i class="fas fa-file-invoice-dollar"></i> <?= e('Cerrar folio y facturar') ?></button>
    </form>
    <p><?= e('El saldo que quede se paga con un abono a la factura, en Cobros.') ?></p>
    <?php endif; ?>

<?php elseif ($screen === 'rack'): ?>
    <h2><?= e('Rack: 31 días desde') ?> <?= e($from->format('d/m/Y')) ?></h2>
    <form class="search" method="get" action="/hotel/rack">
        <input type="text" name="desde" value="<?= e($from->format('d/m/Y')) ?>" maxlength="10">
        <button class="btn-small"><?= e('Ver') ?></button>
    </form>
    <p class="hotel-leyenda">
        <span class="hab booked"><?= e('Reserva') ?></span><span class="hab occupied"><?= e('Ingreso') ?></span><span class="hab checkout"><?= e('Salida') ?></span>
        <span class="hab cleaning"><?= e('Limpieza') ?></span><span class="hab maintenance"><?= e('Mantenimiento') ?></span>
    </p>
    <div class="hotel-rack">
    <table class="content-table">
        <thead><tr><th><?= e('Habitación') ?></th>
        <?php for ($i = 0; $i < 31; $i++): ?><th><?= e($from->modify("+$i days")->format('d')) ?></th><?php endfor; ?></tr></thead>
        <tbody>
        <?php foreach ($rooms as $h): ?>
            <tr><th><?= e($h['nombre']) ?></th>
            <?php for ($i = 0; $i < 31; $i++):
                $c = $cells[$h['codigo']][$from->modify("+$i days")->format('Y-m-d')] ?? null; ?>
                <td class="<?= $c ? e($c[0] === 'reserva' ? 'booked' : ($c[0] === 'ingreso' ? 'occupied' : $c[0])) : '' ?>"<?= $c ? ' title="' . e($c[1]) . '"' : '' ?>></td>
            <?php endfor; ?></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
</div>
