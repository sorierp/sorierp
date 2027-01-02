<?php
// Hotel routes: room panel, bookings, check-in, folio, check-out and rack. Who can view sees; who can save changes.
// FILE: app/extras/hotel/routes.php
declare(strict_types=1);

perm('hotel', 'consultar') || fail(403, 'Prohibido');
$bd = db_client();
hotel_prepare($bd);
$module = current(array_filter($modules, static fn($x) => $x['id'] === 'hotel'));
$post = $method === 'POST';
$writes = perm('hotel', 'grabar');
$error = null;
$notice = static function (string $text): void {
    $_SESSION['aviso'] = $text;
};
if ($post) {
    $writes || fail(403, 'Prohibido');
    csrf_valid() || fail(403, 'Sesión caducada. Recargue la página.');
}
$screen = $route === '/modulo/hotel' || $route === '/hotel' ? 'panel' : substr($route, 7);
$data = ['module' => $module, 'writes' => $writes, 'error' => null, 'options' => hotel_options($bd)];

switch ($screen) {
    case 'panel':
        if ($post) {
            $action = field($_POST['accion'] ?? '');
            $r = match ($action) {
                'estado' => hotel_setstate($bd, $u['usuario'], field($_POST['habitacion'] ?? ''), field($_POST['estado'] ?? '')),
                'crear' => hotel_roomcreate($bd, $u['usuario'], $_POST),
                'nocturna' => (static function () use ($bd, $u): array {
                    $r = hotel_nightaudit($bd, $u['usuario'], field($_POST['concepto'] ?? ''));
                    $message = 'Alojamiento cargado a ' . $r['cargados'] . ' folio(s).';
                    if ($r['ya_cargados'] > 0) {
                        $message .= ' Folios que ya tenían el alojamiento: ' . $r['ya_cargados'] . '.';
                    }
                    if ($r['errores']) {
                        $message .= ' Sin cargar: ' . implode(' | ', $r['errores']);
                    }
                    return ['ok' => $message];
                })(),
                default => ['error' => 'Acción no válida.'],
            };
            form_keep('/hotel', $r);
            isset($r['ok']) ? $notice($r['ok']) : $notice($r['error']);
            redirect('/hotel');
        }
        $data += ['rooms' => hotel_panel($bd)];
        break;

    case 'reservas':
        if ($post) {
            perm('hotel', 'anular') || fail(403, 'Prohibido');
            $r = hotel_cancelbooking($bd, $u['usuario'], field($_POST['numero'] ?? ''));
            $notice($r['ok'] ?? $r['error']);
            redirect('/hotel/reservas');
        }
        $data += ['bookings' => hotel_bookings($bd, field($_GET['q'] ?? '')), 'q' => field($_GET['q'] ?? '')];
        break;

    case 'reserva':
        $writes || fail(403, 'Prohibido');
        $prior = $_GET;
        if ($post) {
            $r = hotel_savebooking($bd, $u['usuario'], $_POST);
            if (isset($r['numero'])) {
                $notice('La reserva ' . $r['numero'] . ' quedó guardada.');
                redirect('/hotel/reservas');
            }
            $data['error'] = $r['error'];
            $prior = $_POST;
        }
        $data += ['prior' => $prior];
        break;

    case 'ingreso':
        $writes || fail(403, 'Prohibido');
        $prior = $_GET;
        $booking = field($_GET['reserva'] ?? $_POST['reserva'] ?? '');
        if ($post) {
            $r = hotel_checkin($bd, $u['usuario'], $_POST);
            if (isset($r['folio'])) {
                $notice('Ingreso registrado. Folio ' . $r['folio'] . '.');
                redirect('/hotel/folio?f=' . urlencode($r['folio']));
            }
            $data['error'] = $r['error'];
            $prior = $_POST;
        } elseif ($booking !== '' && field($_GET['habitacion'] ?? '') !== '') {
            $r = hotel_checkinfrom($bd, $booking, field($_GET['habitacion']));
            isset($r['error']) ? $data['error'] = $r['error'] : $prior = $r['anterior'];
        }
        $data += ['prior' => $prior, 'booking' => $booking !== '' ? hotel_readbooking($bd, $booking) : null];
        break;

    case 'folio':
        $number = field($_GET['f'] ?? $_POST['f'] ?? '');
        if ($post) {
            $action = field($_POST['accion'] ?? '');
            $today = new DateTimeImmutable('today');
            if ($action === 'anular') {
                perm('hotel', 'anular') || fail(403, 'Prohibido');
                $r = hotel_cancelcheckin($bd, $u['usuario'], $number);
                $notice($r['ok'] ?? $r['error']);
                redirect(isset($r['ok']) ? '/hotel' : '/hotel/folio?f=' . urlencode($number));
            }
            if (in_array($action, ['anular_cargo', 'anular_anticipo'], true)) {
                perm('hotel', 'anular') || fail(403, 'Prohibido');
            }
            $request = field($_POST['solicitud'] ?? '');
            if (in_array($action, ['anticipo', 'cargo'], true) && !charge_request_valid($request)) {
                $notice('La solicitud de cobro no es válida. Abra el folio de nuevo.');
                redirect('/hotel/folio?f=' . urlencode($number));
            }
            $r = match ($action) {
                'anular_cargo' => hotel_cancelcharge($bd, $u['usuario'], $number, field($_POST['linea'] ?? '')),
                'anular_anticipo' => hotel_cancelprepay($bd, $u['usuario'], $number, field($_POST['prefijo'] ?? ''), field($_POST['numero'] ?? '')),
                'alojamiento' => hotel_chargestay($bd, $u['usuario'], $number, field($_POST['concepto'] ?? ''), $today),
                'cargo' => (static function () use ($bd, $u, $number, $today, $request): array {
                    $qty = decimal_pos(field($_POST['cantidad'] ?? ''), exact: true);
                    return $qty === null ? ['error' => 'Cantidad no válida.']
                        : hotel_addcharge($bd, $u['usuario'], $number, field($_POST['concepto'] ?? ''), $qty, null, $today, request: $request);
                })(),
                'anticipo' => hotel_saveprepay($bd, $u['usuario'], $number, $_POST),
                default => ['error' => 'Acción no válida.'],
            };
            form_keep($route, $r);
            $notice($r['ok'] ?? $r['error']);
            redirect('/hotel/folio?f=' . urlencode($number));
        }
        $folio = hotel_readfolio($bd, $number);
        $folio !== null || fail(404, 'No encontrado');
        $data += ['folio' => $folio, 'accounts' => payment_options($bd)];
        break;

    case 'salida':
        $writes || fail(403, 'Prohibido');
        $number = field($_GET['f'] ?? $_POST['f'] ?? '');
        if ($post) {
            $r = hotel_checkout($bd, $u['usuario'], $number, $_POST);
            if (isset($r['claves'])) {
                $notice('Salida registrada. La factura quedó guardada y la habitación está en limpieza.'
                    . (isset($r['sobrante']) ? ' El cliente tiene ' . num_format($r['sobrante'], 2) . ' a favor: devuélvalo en Cobros, «Nuevo abono», con esta factura.' : '') . rtrim(' ' . $r['aviso']));
                redirect('/modulo/facturas/ver?' . http_build_query($r['claves']));
            }
            $data['error'] = $r['error'];
        }
        $folio = hotel_readfolio($bd, $number);
        $folio !== null || fail(404, 'No encontrado');
        $data += ['folio' => $folio, 'docs' => doc_options($bd, 'T604FACTURA', 'T604Prefijo'), 'prior' => $_POST];
        break;

    case 'rack':
        $from = hotel_date(field($_GET['desde'] ?? '')) ?? new DateTimeImmutable('today');
        $data += ['from' => $from, 'cells' => hotel_rack($bd, $from), 'rooms' => hotel_panel($bd)];
        break;

    default:
        fail(404, 'No encontrado');
}
view('extras/hotel/page', $data + ['screen' => $screen, 'u' => $u]);
