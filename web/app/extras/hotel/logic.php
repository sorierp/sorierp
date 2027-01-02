<?php
// Hotel: rooms and their state, bookings, guest check-in, folio with charges and payments, check-out with invoice and rack.
// Tables of the previous program: T806 room, T822 and T823 booking, T808 and T809 check-in record, T824 and T825 folio.
// Room states (T806CodEstado, table T807): 1 free, 2 booked, 3 occupied, 4 cleaning, 5 maintenance.
// Booking state (T822Estado): 1 valid, 2 checked in, 3 cancelled. Folio state (T824Estado): 1 open, 2 closed.
// FILE: app/extras/hotel/logic.php
declare(strict_types=1);

const HOTEL_STATES = [
    '1' => ['Libre', 'free'], '2' => ['Reservada', 'booked'], '3' => ['Ocupada', 'occupied'],
    '4' => ['En limpieza', 'cleaning'], '5' => ['En mantenimiento', 'maintenance'],
];

// Date dd/mm/yyyy as an object, or null
function hotel_date(string $s): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $s);
    return $d !== false && $d->format('d/m/Y') === $s ? $d : null;
}

// Text number of the previous program as a decimal
function hotel_num(?string $s): float
{
    return (float) trim((string) $s);
}

// A value of a query or null
function hotel_one(PDO $bd, string $sql, array $p = []): mixed
{
    $st = $bd->prepare($sql);
    $st->execute($p);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

// Next number of a table, taken under a lock
function hotel_next(PDO $bd, string $table, string $col): string
{
    return (string) $bd->query("SELECT COALESCE(MAX(CAST($col AS UNSIGNED)), 0) + 1 FROM $table")->fetchColumn();
}

function hotel_lock(PDO $bd): bool
{
    return (int) $bd->query("SELECT GET_LOCK('sori_hotel', 5)")->fetchColumn() === 1;
}

function hotel_unlock(PDO $bd): void
{
    $bd->query("SELECT RELEASE_LOCK('sori_hotel')")->fetchColumn();
}

// Create the room states, types, classes and plans if their table is empty: no screen creates them
function hotel_prepare(PDO $bd): void
{
    foreach ([
        'T800TIPOHABITACION (T800Codigo, T800Nombre)' => "('1', 'SENCILLA'), ('2', 'DOBLE'), ('3', 'TRIPLE'), ('4', 'FAMILIAR'), ('5', 'SUITE')",
        'T801CLASEHABITACION (T801Codigo, T801Nombre, T801CantPersonas)' => "('1', 'ESTANDAR', '2')",
        'T804PLAN (T804Codigo, T804Nombre, T804CodTarifa, T804ValorAdicional, T804ValorNino, T804CodEstado, T804Observacion)'
            => "('1', 'SOLO ALOJAMIENTO', ' ', '0', '0', '5', ' '), ('2', 'ALOJAMIENTO Y DESAYUNO', ' ', '0', '0', '5', ' ')",
    ] as $table => $rows) {
        if ((int) $bd->query('SELECT COUNT(*) FROM ' . strtok($table, ' '))->fetchColumn() === 0) {
            $bd->exec("INSERT IGNORE INTO $table VALUES $rows");
        }
    }
    if ((int) $bd->query('SELECT COUNT(*) FROM T807ESTADO')->fetchColumn() === 0) {
        $ins = $bd->prepare("INSERT INTO T807ESTADO (T807Codigo, T807Nombre, T807Imagen) VALUES (?, ?, ' ')");
        foreach (HOTEL_STATES as $code => [$name]) {
            $ins->execute([(string) $code, $name]);
        }
    }
}

// Rooms with their state and, if occupied, the main guest and the open folio
function hotel_panel(PDO $bd): array
{
    $st = $bd->prepare(
        "SELECT h.T806Codigo AS codigo, h.T806Nombre AS nombre, h.T806CodEstado AS estado, h.T806CodTipoHabitacion AS tipo_codigo,
                t.T800Nombre AS tipo, f.T824NumFolio AS folio, " . contact_name('x') . " AS huesped
         FROM T806HABITACION h
         LEFT JOIN T800TIPOHABITACION t ON t.T800Codigo = h.T806CodTipoHabitacion
         LEFT JOIN T824FOLIO f ON f.T824NumRegistro = h.T806NumRegistro AND f.T824Estado = '1' AND TRIM(h.T806NumRegistro) <> ''
         LEFT JOIN T12TERCERO x ON x.T12CodEmpresa = ? AND x.T12Nit = f.T824CodTercero
         ORDER BY h.T806Nombre"
    );
    $st->execute([company_code($bd)]);
    return $st->fetchAll();
}

// Create a free room
function hotel_roomcreate(PDO $bd, string $user, array $e): array
{
    $code = field($e['codigo'] ?? '');
    $name = field($e['nombre'] ?? '');
    $type = field($e['tipo'] ?? '');
    if (!preg_match('/^[A-Za-z0-9]{1,5}$/', $code)) {
        return ['error' => 'El código debe tener de 1 a 5 letras o números.'];
    }
    if ($name === '' || text_len($name) > 100) {
        return ['error' => 'Escriba el nombre de la habitación (máximo 100 caracteres).'];
    }
    if (hotel_one($bd, 'SELECT 1 FROM T800TIPOHABITACION WHERE T800Codigo = ?', [$type]) === null) {
        return ['error' => 'Tipo de habitación no válido.'];
    }
    if (hotel_one($bd, 'SELECT 1 FROM T806HABITACION WHERE T806Codigo = ?', [$code]) !== null) {
        return ['error' => 'Ya existe una habitación con ese código.'];
    }
    return in_transaction($bd, function () use ($bd, $user, $code, $name, $type): array {
        $bd->prepare("INSERT INTO T806HABITACION (T806Codigo, T806Nombre, T806Descripcion, T806Foto, T806CodTipoHabitacion, T806CodEstado, T806NumRegistro) VALUES (?, ?, ' ', ' ', ?, '1', ' ')")
            ->execute([$code, $name, $type]);
        audit($bd, $user, 'MODULO T806HABITACION', '1');
        return ['ok' => 'La habitación quedó creada.'];
    }, 'No se pudo crear la habitación.');
}

// Change by hand between free, cleaning and maintenance. Booked and occupied change only with the booking and the check-in.
function hotel_setstate(PDO $bd, string $user, string $room_code, string $state): array
{
    $failure = 'No se pudo cambiar el estado de la habitación.';
    if (!hotel_lock($bd)) {
        return ['error' => $failure . ' Intente de nuevo.'];
    }
    try {
        return in_transaction($bd, function () use ($bd, $user, $room_code, $state): array {
            $current = hotel_one($bd, 'SELECT T806CodEstado FROM T806HABITACION WHERE T806Codigo = ? FOR UPDATE', [$room_code]);
            if ($current === null) {
                return ['error' => 'La habitación no existe.'];
            }
            if (!in_array($state, ['1', '4', '5'], true)) {
                return ['error' => 'Solo se puede cambiar a libre, limpieza o mantenimiento.'];
            }
            if (!in_array($current, ['1', '4', '5'], true)) {
                return ['error' => 'La habitación está ' . strtolower(HOTEL_STATES[$current][0] ?? 'en otro estado') . '; su estado cambia con la reserva, el ingreso o la salida.'];
            }
            if ($state === '1' && hotel_pending_booking($bd, $room_code)) {
                $state = '2';
            }
            $bd->prepare('UPDATE T806HABITACION SET T806CodEstado = ? WHERE T806Codigo = ?')->execute([$state, $room_code]);
            audit($bd, $user, 'MODULO T806HABITACION', '2');
            return ['ok' => 'La habitación quedó ' . strtolower(HOTEL_STATES[$state][0]) . '.'];
        }, $failure);
    } finally {
        hotel_unlock($bd);
    }
}

// Is the room taken between two dates (arrival included, departure not)? By a valid booking or by a check-in with an open folio.
// Returns the text of the clash or null.
function hotel_clash(PDO $bd, string $room_code, DateTimeImmutable $start, DateTimeImmutable $finish, string $exclude_booking = ''): ?string
{
    $p = [$room_code, $exclude_booking, $finish->format('Y-m-d'), $start->format('Y-m-d')];
    $r = hotel_one($bd,
        "SELECT r.T822Numero FROM T823RESERVAHABITACION l JOIN T822RESERVA r ON r.T822Numero = l.T823Numero
         WHERE l.T823CodHabitacion = ? AND r.T822Estado = '1' AND r.T822Numero <> ?
           AND NOT EXISTS (SELECT 1 FROM T808REGISTRO g WHERE g.T808NumReserva = l.T823Numero AND g.T808CodHabitacion = l.T823CodHabitacion)
           AND STR_TO_DATE(r.T822FechaLlegada, '%d/%m/%Y') < ? AND STR_TO_DATE(r.T822FechaSalida, '%d/%m/%Y') > ? LIMIT 1", $p);
    if ($r !== null) {
        return "la reserva $r";
    }
    $r = hotel_one($bd,
        "SELECT g.T808Numero FROM T808REGISTRO g JOIN T824FOLIO f ON f.T824NumRegistro = g.T808Numero
         WHERE g.T808CodHabitacion = ? AND f.T824Estado = '1'
           AND STR_TO_DATE(g.T808FechaLlegada, '%d/%m/%Y') < ? AND STR_TO_DATE(g.T808FechaSalida, '%d/%m/%Y') > ? LIMIT 1",
        [$room_code, $finish->format('Y-m-d'), $start->format('Y-m-d')]);
    return $r !== null ? "el ingreso $r" : null;
}

// Room rate per night by plan: the plan rate row for its type, class and date. Null if there is none.
function hotel_rate(PDO $bd, string $plan, string $type, string $kind, DateTimeImmutable $d): ?float
{
    $v = hotel_one($bd,
        'SELECT r.T803Valor FROM T804PLAN p JOIN T803TARIFARANGO r ON r.T803CodTarifa = p.T804CodTarifa
         WHERE p.T804Codigo = ? AND r.T803CodTipoHabitacion = ? AND r.T803CodClaseHabitacion = ?
           AND STR_TO_DATE(r.T803FechaIni, \'%d/%m/%Y\') <= ? AND STR_TO_DATE(r.T803FechaFin, \'%d/%m/%Y\') >= ? LIMIT 1',
        [$plan, $type, $kind, $d->format('Y-m-d'), $d->format('Y-m-d')]);
    return $v === null ? null : hotel_num((string) $v);
}

// Form options
function hotel_options(PDO $bd): array
{
    return [
        'planes' => $bd->query('SELECT T804Codigo AS codigo, T804Nombre AS nombre FROM T804PLAN ORDER BY T804Nombre')->fetchAll(),
        'clases' => $bd->query('SELECT T801Codigo AS codigo, T801Nombre AS nombre, T801CantPersonas AS personas FROM T801CLASEHABITACION ORDER BY T801Nombre')->fetchAll(),
        'tipos' => $bd->query('SELECT T800Codigo AS codigo, T800Nombre AS nombre FROM T800TIPOHABITACION ORDER BY T800Nombre')->fetchAll(),
        'habitaciones' => $bd->query('SELECT T806Codigo AS codigo, T806Nombre AS nombre, T806CodTipoHabitacion AS tipo, T806CodEstado AS estado FROM T806HABITACION ORDER BY T806Nombre')->fetchAll(),
        'pagos' => $bd->query('SELECT T616Codigo AS codigo, T616Nombre AS nombre, T616Cartera AS cartera FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED)')->fetchAll(),
        'motivos' => $bd->query('SELECT T813Codigo AS codigo, T813Nombre AS nombre FROM T813MOTIVOVIAJE ORDER BY T813Nombre')->fetchAll(),
    ];
}

// ---------------------------------------------------------------- Bookings

function hotel_readbooking(PDO $bd, string $number): ?array
{
    $st = $bd->prepare('SELECT r.*, ' . contact_name('t') . ' AS cliente FROM T822RESERVA r LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = COALESCE(NULLIF(TRIM(r.T822Empresa), \'\'), ?) AND t.T12Nit = r.T822CodTercero WHERE r.T822Numero = ?');
    $st->execute([company_code($bd), $number]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $st = $bd->prepare('SELECT l.*, h.T806Nombre AS habitacion, c.T801Nombre AS clase,
            EXISTS (SELECT 1 FROM T808REGISTRO g WHERE g.T808NumReserva = l.T823Numero AND g.T808CodHabitacion = l.T823CodHabitacion) AS tiene_ingreso
        FROM T823RESERVAHABITACION l
        LEFT JOIN T806HABITACION h ON h.T806Codigo = l.T823CodHabitacion LEFT JOIN T801CLASEHABITACION c ON c.T801Codigo = l.T823CodClaseHabitacion
        WHERE l.T823Numero = ? ORDER BY CAST(l.T823Consecutivo AS UNSIGNED)');
    $st->execute([$number]);
    $r['lineas'] = $st->fetchAll();
    return $r;
}

// Every valid booking and the last 100 of any state, newest first
function hotel_bookings(PDO $bd, string $q = ''): array
{
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $st = $bd->prepare(
        'SELECT * FROM (SELECT ROW_NUMBER() OVER (ORDER BY CAST(r.T822Numero AS UNSIGNED) DESC) AS puesto, r.T822Numero AS numero, r.T822Estado AS estado, r.T822FechaLlegada AS llegada, r.T822FechaSalida AS salida,
                EXISTS (SELECT 1 FROM T808REGISTRO g WHERE g.T808NumReserva = r.T822Numero) AS tiene_ingresos,
                ' . contact_name('t') . ' AS cliente, GROUP_CONCAT(h.T806Nombre SEPARATOR \', \') AS habitaciones
         FROM T822RESERVA r LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = COALESCE(NULLIF(TRIM(r.T822Empresa), \'\'), ?) AND t.T12Nit = r.T822CodTercero
         LEFT JOIN T823RESERVAHABITACION l ON l.T823Numero = r.T822Numero LEFT JOIN T806HABITACION h ON h.T806Codigo = l.T823CodHabitacion
         WHERE (? = \'%%\' OR r.T822Numero LIKE ? OR r.T822CodTercero LIKE ? OR ' . contact_name('t') . ' LIKE ?)
         GROUP BY r.T822Numero) x WHERE estado = \'1\' OR puesto <= 100 ORDER BY puesto'
    );
    $st->execute([company_code($bd), $like, $like, $like, $like]);
    return $st->fetchAll();
}

// Save a new booking with its rooms. Returns ['numero' => ...] or ['error' => ...]
function hotel_savebooking(PDO $bd, string $user, array $e): array
{
    $company = company_code($bd);
    $c = static fn(string $k): string => field($e[$k] ?? '');
    $date = hotel_date($c('fecha'));
    $arrival = hotel_date($c('llegada'));
    $output = hotel_date($c('salida'));
    if ($date === null || $arrival === null || $output === null) {
        return ['error' => 'Fecha no válida: use dd/mm/aaaa.'];
    }
    if ($output <= $arrival) {
        return ['error' => 'La salida debe ser posterior a la llegada.'];
    }
    if (hotel_one($bd, 'SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company, $c('tercero')]) === null) {
        return ['error' => 'No existe un tercero con ese documento. Créelo en Terceros.'];
    }
    if (hotel_one($bd, 'SELECT 1 FROM T804PLAN WHERE T804Codigo = ?', [$c('plan')]) === null) {
        return ['error' => 'Plan no válido.'];
    }
    if ($c('pago') !== '' && hotel_one($bd, 'SELECT 1 FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?', [$c('pago')]) === null) {
        return ['error' => 'Forma de pago no válida.'];
    }
    $hour = $c('hora') === '' ? '00:00' : $c('hora');
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hour)) {
        return ['error' => 'La hora de llegada debe ser hh:mm.'];
    }
    if (text_len($c('observacion')) > 255) {
        return ['error' => 'La observación supera los 255 caracteres.'];
    }
    $lines = [];
    foreach ((array) ($e['habitacion'] ?? []) as $i => $room) {
        $room = field($room);
        if ($room === '') {
            if (field($e['adultos'][$i] ?? '') !== '' || field($e['valor'][$i] ?? '') !== '' || !in_array(field($e['ninos'][$i] ?? ''), ['', '0'], true)) {
                return ['error' => 'Elija la habitación de la línea ' . ((int) $i + 1) . ', o borre sus datos.'];
            }
            continue;
        }
        $type = hotel_one($bd, 'SELECT T806CodTipoHabitacion FROM T806HABITACION WHERE T806Codigo = ?', [$room]);
        if ($type === null) {
            return ['error' => "La habitación $room no existe."];
        }
        if (in_array($room, array_column($lines, 'hab'), true)) {
            return ['error' => "La habitación $room está repetida."];
        }
        $kind = field($e['clase'][$i] ?? '');
        if (hotel_one($bd, 'SELECT 1 FROM T801CLASEHABITACION WHERE T801Codigo = ?', [$kind]) === null) {
            return ['error' => "Clase no válida en la habitación $room."];
        }
        $adults = field($e['adultos'][$i] ?? '');
        $children = field($e['ninos'][$i] ?? '0') ?: '0';
        if (!preg_match('/^[1-9]\d?$/', $adults) || !preg_match('/^\d{1,2}$/', $children)) {
            return ['error' => "Revise adultos (mínimo 1) y niños en la habitación $room."];
        }
        $value = field($e['valor'][$i] ?? '');
        if ($value === '') {
            $v = hotel_rate($bd, $c('plan'), (string) $type, $kind, $arrival);
            if ($v === null) {
                return ['error' => "El plan no tiene tarifa para la habitación $room en esa fecha: escriba el valor."];
            }
            // An imported rate may have more decimals than a typed one
            $value = num_legacy($v, 2);
        }
        $value_n = money_pos($value, true, exact: true);
        if ($value_n === null) {
            return ['error' => "Valor no válido en la habitación $room."];
        }
        if (($clash = hotel_clash($bd, $room, $arrival, $output)) !== null) {
            return ['error' => "La habitación $room ya está tomada en esas fechas por $clash."];
        }
        $lines[] = ['hab' => $room, 'tipo' => (string) $type, 'clase' => $kind, 'valor' => $value_n, 'adultos' => $adults, 'ninos' => $children];
    }
    if (!$lines) {
        return ['error' => 'Agregue al menos una habitación.'];
    }
    if (!hotel_lock($bd)) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    $bd->beginTransaction();
    try {
        foreach ($lines as $l) {
            if (($clash = hotel_clash($bd, $l['hab'], $arrival, $output)) !== null) {
                $bd->rollBack();
                return ['error' => "La habitación {$l['hab']} ya está tomada en esas fechas por $clash."];
            }
        }
        $number = hotel_next($bd, 'T822RESERVA', 'T822Numero');
        $bd->prepare('INSERT INTO T822RESERVA (T822Numero, T822Estado, T822CodTercero, T822CodPlan, T822Fecha, T822FechaLlegada, T822FechaSalida, T822HoraLlegada, T822FormaPago, T822Observacion, T822Digita, T822Empresa)'
            . " VALUES (?, '1', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$number, $c('tercero'), $c('plan'), $c('fecha'), $c('llegada'), $c('salida'), $hour, $c('pago') ?: ' ', $c('observacion') === '' ? ' ' : $c('observacion'), substr($user, 0, 20), $company]);
        $ins = $bd->prepare('INSERT INTO T823RESERVAHABITACION (T823Numero, T823Consecutivo, T823CodTipoHabitacion, T823CodClaseHabitacion, T823CodHabitacion, T823Valor, T823NumAdulto, T823NumNino) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($lines as $i => $l) {
            $ins->execute([$number, (string) ($i + 1), $l['tipo'], $l['clase'], $l['hab'], num_legacy($l['valor'], 2), $l['adultos'], $l['ninos']]);
            $bd->prepare("UPDATE T806HABITACION SET T806CodEstado = '2' WHERE T806Codigo = ? AND T806CodEstado = '1'")->execute([$l['hab']]);
        }
        audit($bd, $user, 'MODULO T822RESERVA', '1');
        $bd->commit();
    } catch (Throwable $ex) {
        $bd->rollBack();
        error_log('ERROR: [1/2] booking not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la reserva.'];
    } finally {
        hotel_unlock($bd);
    }
    return ['numero' => $number];
}

// Cancel a valid booking. With check-ins, only the rooms that have not arrived leave it. Rooms booked only by it become free.
function hotel_cancelbooking(PDO $bd, string $user, string $number): array
{
    if (!hotel_lock($bd)) {
        return ['error' => 'No se pudo anular la reserva. Intente de nuevo.'];
    }
    try {
        return in_transaction($bd, function () use ($bd, $user, $number): array {
            $r = hotel_readbooking($bd, $number);
            if ($r === null) {
                return ['error' => 'La reserva no existe.'];
            }
            if ($r['T822Estado'] !== '1') {
                return ['error' => 'Solo se anula una reserva vigente.'];
            }
            $pending = array_filter($r['lineas'], static fn(array $l): bool => !$l['tiene_ingreso']);
            $partial = count($pending) < count($r['lineas']);
            if ($partial) {
                $del = $bd->prepare('DELETE FROM T823RESERVAHABITACION WHERE T823Numero = ? AND T823Consecutivo = ?');
                foreach ($pending as $l) {
                    $del->execute([$number, $l['T823Consecutivo']]);
                }
            }
            $bd->prepare('UPDATE T822RESERVA SET T822Estado = ? WHERE T822Numero = ?')->execute([$partial ? '2' : '3', $number]);
            hotel_freebooked($bd, array_column($pending, 'T823CodHabitacion'));
            audit($bd, $user, 'MODULO T822RESERVA', '3');
            return ['ok' => $partial ? 'Las habitaciones sin ingreso quedaron fuera de la reserva.' : 'La reserva quedó anulada.'];
        }, 'No se pudo anular la reserva.');
    } finally {
        hotel_unlock($bd);
    }
}

function hotel_pending_booking(PDO $bd, string $room): bool
{
    return hotel_one($bd, "SELECT 1 FROM T823RESERVAHABITACION l JOIN T822RESERVA r ON r.T822Numero = l.T823Numero WHERE l.T823CodHabitacion = ? AND r.T822Estado = '1' AND NOT EXISTS (SELECT 1 FROM T808REGISTRO g WHERE g.T808NumReserva = l.T823Numero AND g.T808CodHabitacion = l.T823CodHabitacion) LIMIT 1", [$room]) !== null;
}

// Set to free the booked rooms that have no other valid booking
function hotel_freebooked(PDO $bd, array $rooms): void
{
    foreach ($rooms as $h) {
        if (!hotel_pending_booking($bd, $h)) {
            $bd->prepare("UPDATE T806HABITACION SET T806CodEstado = '1' WHERE T806Codigo = ? AND T806CodEstado = '2'")->execute([$h]);
        }
    }
}

// ---------------------------------------------------------------- Check-in

// Data for a check-in: from a booking line, or empty
function hotel_checkinfrom(PDO $bd, string $booking, string $room_code): array
{
    $r = hotel_readbooking($bd, $booking);
    if ($r === null || $r['T822Estado'] !== '1') {
        return ['error' => 'La reserva no existe o no está vigente.'];
    }
    foreach ($r['lineas'] as $l) {
        if ($l['T823CodHabitacion'] === $room_code) {
            if ($l['tiene_ingreso']) {
                return ['error' => 'Esa habitación de la reserva ya tiene ingreso.'];
            }
            return ['anterior' => [
                'reserva' => $booking, 'plan' => $r['T822CodPlan'], 'habitacion' => $room_code, 'clase' => $l['T823CodClaseHabitacion'],
                'adultos' => $l['T823NumAdulto'], 'ninos' => $l['T823NumNino'], 'valor' => num_legacy(hotel_num($l['T823Valor']), 2),
                'llegada' => date('d/m/Y'), 'salida' => $r['T822FechaSalida'], 'observacion' => trim((string) $r['T822Observacion']),
                'huesped' => [trim((string) $r['T822CodTercero'])],
            ], 'reserva' => $r];
        }
    }
    return ['error' => 'La habitación no pertenece a esa reserva.'];
}

// Save the check-in of a room: record, guests and open folio; the room becomes occupied.
// Returns ['folio' => ...] or ['error' => ...]
function hotel_checkin(PDO $bd, string $user, array $e): array
{
    $company = company_code($bd);
    $c = static fn(string $k): string => field($e[$k] ?? '');
    $room = $c('habitacion');
    $booking = $c('reserva');
    $arrival = hotel_date($c('llegada'));
    $output = hotel_date($c('salida'));
    if ($arrival === null || $output === null || $output <= $arrival) {
        return ['error' => 'Fechas no válidas: use dd/mm/aaaa y la salida debe ser posterior a la llegada.'];
    }
    $row = $bd->prepare('SELECT T806CodTipoHabitacion, T806CodEstado FROM T806HABITACION WHERE T806Codigo = ?');
    $row->execute([$room]);
    $h = $row->fetch();
    if (!$h) {
        return ['error' => 'La habitación no existe.'];
    }
    if (hotel_one($bd, 'SELECT 1 FROM T804PLAN WHERE T804Codigo = ?', [$c('plan')]) === null) {
        return ['error' => 'Plan no válido.'];
    }
    if (hotel_one($bd, 'SELECT 1 FROM T801CLASEHABITACION WHERE T801Codigo = ?', [$c('clase')]) === null) {
        return ['error' => 'Clase de habitación no válida.'];
    }
    if (!preg_match('/^[1-9]\d?$/', $c('adultos')) || !preg_match('/^\d{1,2}$/', $c('ninos') ?: '0')) {
        return ['error' => 'Revise adultos (mínimo 1) y niños.'];
    }
    $children = $c('ninos') ?: '0';
    $value = $c('valor');
    if ($value === '') {
        $v = hotel_rate($bd, $c('plan'), (string) $h['T806CodTipoHabitacion'], $c('clase'), $arrival);
        if ($v === null) {
            return ['error' => 'El plan no tiene tarifa para esa habitación y fecha: escriba el valor.'];
        }
        $value = num_legacy($v, 2);
    }
    if (money_pos($value, true, exact: true) === null) {
        return ['error' => 'Valor no válido.'];
    }
    if (text_len($c('observacion')) > 255) {
        return ['error' => 'La observación supera los 255 caracteres.'];
    }
    if ($c('motivo') !== '' && hotel_one($bd, 'SELECT 1 FROM T813MOTIVOVIAJE WHERE T813Codigo = ?', [$c('motivo')]) === null) {
        return ['error' => 'Motivo de viaje no válido.'];
    }
    if ($booking !== '') {
        $r = hotel_checkinfrom($bd, $booking, $room);
        if (isset($r['error'])) {
            return $r;
        }
    }
    // A booked room takes any check-in whose dates do not clash with its bookings
    if (!in_array($h['T806CodEstado'], ['1', '2'], true)) {
        return ['error' => 'La habitación está ' . strtolower(HOTEL_STATES[$h['T806CodEstado']][0] ?? 'en otro estado') . ' y no puede recibir un ingreso.'];
    }
    if (($clash = hotel_clash($bd, $room, $arrival, $output, $booking)) !== null) {
        return ['error' => "La habitación ya está tomada en esas fechas por $clash."];
    }
    // All guests are registered: their count must equal adults plus children
    $guests = array_values(array_unique(array_filter(array_map('field', (array) ($e['huesped'] ?? [])), static fn($x) => $x !== '')));
    if (count($guests) !== (int) $c('adultos') + (int) $children) {
        return ['error' => 'La cantidad de huéspedes (' . count($guests) . ') no coincide con adultos más niños (' . ((int) $c('adultos') + (int) $children) . '). Todos deben quedar registrados.'];
    }
    foreach ($guests as $tax_id) {
        if (hotel_one($bd, 'SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company, $tax_id]) === null) {
            return ['error' => "El huésped $tax_id no existe en Terceros. Créelo primero."];
        }
    }
    if (!hotel_lock($bd)) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    $bd->beginTransaction();
    try {
        $st = $bd->prepare('SELECT T806CodEstado FROM T806HABITACION WHERE T806Codigo = ?');
        $st->execute([$room]);
        $state_now = $st->fetchColumn();
        if (!in_array($state_now, ['1', '2'], true)) {
            $bd->rollBack();
            return ['error' => 'La habitación está ' . strtolower(HOTEL_STATES[$state_now][0] ?? 'en otro estado') . ' y no puede recibir un ingreso.'];
        }
        if ($booking !== '' && isset(($again = hotel_checkinfrom($bd, $booking, $room))['error'])) {
            $bd->rollBack();
            return $again;
        }
        if (($clash = hotel_clash($bd, $room, $arrival, $output, $booking)) !== null) {
            $bd->rollBack();
            return ['error' => "La habitación ya está tomada en esas fechas por $clash."];
        }
        $registry_row = hotel_next($bd, 'T808REGISTRO', 'T808Numero');
        $folio = hotel_next($bd, 'T824FOLIO', 'T824NumFolio');
        $bd->prepare('INSERT INTO T808REGISTRO (T808Numero, T808CodPlan, T808NumReserva, T808CodTipoHabitacion, T808CodClaseHabitacion, T808CodHabitacion, T808Valor, T808NumAdulto, T808NumNino, T808NumAdicional, T808FechaLlegada, T808FechaSalida, T808Observacion)'
            . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, '0', ?, ?, ?)")
            ->execute([$registry_row, $c('plan'), $booking ?: ' ', $h['T806CodTipoHabitacion'], $c('clase'), $room, num_legacy((float) $value, 2), $c('adultos'), $children, $c('llegada'), $c('salida'), $c('observacion') === '' ? ' ' : $c('observacion')]);
        $ins = $bd->prepare("INSERT INTO T809REGISTROTERCERO (T809NumRegistro, T809CodTercero, T809CodClaseTercero, T809NumFolio, T809FechaLlegada, T809FechaSalida, T809CodMotivoViaje, T809CodDptoOrigen, T809CodCiudadOrigen, T809CodDptoDest, T809CodCiudadDest, T809Empresa) VALUES (?, ?, ' ', ?, ?, ?, ?, ' ', ' ', ' ', ' ', ?)");
        foreach ($guests as $tax_id) {
            $ins->execute([$registry_row, $tax_id, $folio, $c('llegada'), $c('salida'), $c('motivo') ?: ' ', $company]);
        }
        $bd->prepare("INSERT INTO T824FOLIO (T824NumFolio, T824Fecha, T824NumRegistro, T824CodHabitacion, T824CodTercero, T824Total, T824TotalIVA, T824TotalDescuento, T824Detalle, T824Anulado, T824Digita, T824Estado, T824NumFactura, T824CodFormaPago) VALUES (?, ?, ?, ?, ?, '0', '0', '0', ' ', 'N', ?, '1', ' ', ' ')")
            ->execute([$folio, $c('llegada'), $registry_row, $room, $guests[0], substr($user, 0, 20)]);
        $bd->prepare("UPDATE T806HABITACION SET T806CodEstado = '3', T806NumRegistro = ? WHERE T806Codigo = ?")->execute([$registry_row, $room]);
        if ($booking !== '') {
            // The booking becomes "checked in" when all its rooms already have a check-in
            $missing = hotel_one($bd, 'SELECT COUNT(*) FROM T823RESERVAHABITACION l WHERE l.T823Numero = ? AND NOT EXISTS (SELECT 1 FROM T808REGISTRO g WHERE g.T808NumReserva = l.T823Numero AND g.T808CodHabitacion = l.T823CodHabitacion)', [$booking]);
            if ((int) $missing === 0) {
                $bd->prepare("UPDATE T822RESERVA SET T822Estado = '2' WHERE T822Numero = ?")->execute([$booking]);
            }
        }
        audit($bd, $user, 'MODULO T808REGISTRO', '1');
        $bd->commit();
    } catch (Throwable $ex) {
        $bd->rollBack();
        error_log('ERROR: [1/2] check-in not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el ingreso.'];
    } finally {
        hotel_unlock($bd);
    }
    return ['folio' => $folio, 'registro' => $registry_row];
}

// Undo a check-in entered by mistake: only an open folio without charges or prepayments. The record stays as cancelled.
function hotel_cancelcheckin(PDO $bd, string $user, string $folio): array
{
    $company = company_code($bd);
    $failure = 'No se pudo anular el ingreso.';
    if (!hotel_lock($bd)) {
        return ['error' => $failure . ' Intente de nuevo.'];
    }
    try {
        return in_transaction($bd, function () use ($bd, $user, $folio, $company, $failure): array {
            $st = $bd->prepare('SELECT T824Estado, T824NumRegistro, T824CodHabitacion FROM T824FOLIO WHERE T824NumFolio = ? FOR UPDATE');
            $st->execute([$folio]);
            $f = $st->fetch();
            if (!$f || $f['T824Estado'] !== '1') {
                return ['error' => 'El folio no existe o ya está cerrado.'];
            }
            if (hotel_one($bd, 'SELECT 1 FROM T825FOLIODETALLE WHERE T825NumFolio = ? LIMIT 1', [$folio]) !== null
                || hotel_one($bd, 'SELECT 1 FROM T626ABONO WHERE T626CodEmpresa = ? AND T626Folio = ? AND ' . num_sql('T626Valor') . ' <> 0 LIMIT 1', [$company, $folio]) !== null) {
                return ['error' => 'El folio tiene cargos o anticipos: registre la salida.'];
            }
            $booking = trim((string) hotel_one($bd, 'SELECT T808NumReserva FROM T808REGISTRO WHERE T808Numero = ?', [$f['T824NumRegistro']]));
            $bd->prepare("UPDATE T824FOLIO SET T824Estado = '3', T824Anulado = 'S' WHERE T824NumFolio = ?")->execute([$folio]);
            // Without its booking number the record no longer counts as the arrival of that booking
            $bd->prepare("UPDATE T808REGISTRO SET T808NumReserva = ' ' WHERE T808Numero = ?")->execute([$f['T824NumRegistro']]);
            if ($booking !== '') {
                // The booking takes its nights back: another one may have them if the check-in left earlier
                $r = hotel_readbooking($bd, $booking);
                $start = hotel_date(trim((string) ($r['T822FechaLlegada'] ?? '')));
                $finish = hotel_date(trim((string) ($r['T822FechaSalida'] ?? '')));
                if ($start !== null && $finish !== null && ($clash = hotel_clash($bd, $f['T824CodHabitacion'], $start, $finish, $booking)) !== null) {
                    return ['error' => "No se puede anular el ingreso: las noches de la reserva $booking ya están tomadas por $clash."];
                }
                $bd->prepare("UPDATE T822RESERVA SET T822Estado = '1' WHERE T822Numero = ? AND T822Estado = '2'")->execute([$booking]);
            }
            $state = hotel_pending_booking($bd, $f['T824CodHabitacion']) ? '2' : '1';
            $bd->prepare("UPDATE T806HABITACION SET T806CodEstado = ?, T806NumRegistro = ' ' WHERE T806Codigo = ? AND T806NumRegistro = ?")
                ->execute([$state, $f['T824CodHabitacion'], $f['T824NumRegistro']]);
            audit($bd, $user, 'MODULO T808REGISTRO', '3');
            return ['ok' => 'El ingreso quedó anulado.'];
        }, $failure);
    } finally {
        hotel_unlock($bd);
    }
}

// ---------------------------------------------------------------- Folio

// Folio with its check-in data, charges, prepayments and totals. Null if it does not exist.
function hotel_readfolio(PDO $bd, string $folio, bool $lock = false): ?array
{
    $company = company_code($bd);
    $st = $bd->prepare('SELECT f.*, g.T808Valor AS valor_noche, g.T808FechaLlegada AS llegada, g.T808FechaSalida AS salida, g.T808NumAdulto AS adultos, g.T808NumNino AS ninos,
            h.T806Nombre AS habitacion, ' . contact_name('t') . ' AS titular
        FROM T824FOLIO f LEFT JOIN T808REGISTRO g ON g.T808Numero = f.T824NumRegistro LEFT JOIN T806HABITACION h ON h.T806Codigo = f.T824CodHabitacion
        LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = ? AND t.T12Nit = f.T824CodTercero WHERE f.T824NumFolio = ?');
    $st->execute([$company, $folio]);
    $f = $st->fetch();
    if (!$f) {
        return null;
    }
    $st = $bd->prepare('SELECT d.*, (SELECT c.T603Nombre FROM T603CONCEPTO c
            WHERE c.T603CodEmpresa = ? AND c.T603Codigo = d.T825CodConcepto
            ORDER BY c.T603CodTemporada LIMIT 1) AS nombre
        FROM T825FOLIODETALLE d WHERE d.T825NumFolio = ? ORDER BY CAST(d.T825Consecutivo AS UNSIGNED)' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$company, $folio]);
    $f['lineas'] = $st->fetchAll();
    $st = $bd->prepare('SELECT * FROM T626ABONO WHERE T626CodEmpresa = ? AND T626Folio = ? ORDER BY CAST(T626NumAbono AS UNSIGNED)' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$company, $folio]);
    $f['abonos'] = $st->fetchAll();
    $f['total_cargos'] = array_sum(array_map(static fn($l) => hotel_num($l['T825ValorTotal']), $f['lineas']));
    $f['total_abonos'] = array_sum(array_map(static fn($a) => hotel_num($a['T626Valor']), $f['abonos']));
    $f['saldo'] = $f['total_cargos'] - $f['total_abonos'];
    $f['abierto'] = $f['T824Estado'] === '1';
    return $f;
}

// One charge: price of the company default list (VAT included), or the given value if the concept allows changing it. Returns the amounts or ['error'].
function hotel_line(PDO $bd, string $company, string $concept, float $quantity, ?float $value): array
{
    $st = $bd->prepare(
        "SELECT c.T603ActivaValor AS libre, c.T603Imprimir AS activo, l.T630Valor AS valor, v.T630ValorIVA AS iva, v.T630CodTipoIVA AS iva_tipo
         FROM T603CONCEPTO c LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada
              AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = ?" . ITEM_VAT_JOIN . "
         WHERE c.T603CodEmpresa = ? AND c.T603Codigo = ? ORDER BY (c.T603Imprimir = 'N') LIMIT 1");
    $list = doc_line_options($bd, $company)['lista_predeterminada'];
    $st->execute([$list, $company, $concept]);
    $c = $st->fetch();
    if (!$c) {
        return ['error' => "Concepto no encontrado: $concept"];
    }
    if ($c['activo'] === 'N') {
        return ['error' => "El producto $concept está inactivo. Actívelo en Productos para usarlo."];
    }
    // Charged in cents, as the invoice does: an imported price may have more decimals
    $price = round((float) $c['valor'], 2);
    if ($value !== null && abs($value - $price) > 0.005) {
        if ($c['libre'] !== 'S') {
            return ['error' => "El concepto $concept no permite cambiar el valor. Use un concepto con valor libre."];
        }
        $price = $value;
    }
    if ($price <= 0) {
        return ['error' => "El concepto $concept no tiene valor."];
    }
    $rate = vat_rate($c['iva_tipo'], $c['iva']);
    $base = round($price / (1 + $rate / 100), 4);
    $vat = vat_in_price($quantity, $price, $base, $rate);
    return ['base' => $base, 'iva' => $vat, 'tarifa' => $rate, 'total' => round($quantity * $base + $vat, 2)];
}

// Add a charge to the open folio. $valor null = list price. Returns ['ok'] or ['error'].
function hotel_addcharge(PDO $bd, string $user, string $folio, string $concept, float $quantity, ?float $value, DateTimeImmutable $date, bool $once_per_day = false, string $request = ''): array
{
    $company = company_code($bd);
    $quantity = round($quantity, 2);
    if ($quantity <= 0 || $quantity > 999) {
        return ['error' => 'Cantidad no válida.'];
    }
    $stored_quantity = num_legacy($quantity, 2);
    if (strlen($stored_quantity) > 5) {
        return ['error' => 'La cantidad del cargo admite hasta 5 caracteres, por ejemplo 99.99 o 999.'];
    }
    $day = $date->format('d/m/Y');
    $bd->beginTransaction();
    try {
        $state = hotel_one($bd, 'SELECT T824Estado FROM T824FOLIO WHERE T824NumFolio = ? FOR UPDATE', [$folio]);
        if ($state !== '1') {
            $bd->rollBack();
            return ['error' => 'El folio no existe o ya está cerrado.'];
        }
        if ($once_per_day && hotel_one($bd, 'SELECT 1 FROM T825FOLIODETALLE WHERE T825NumFolio = ? AND T825CodConcepto = ? AND T825Fecha = ? LIMIT 1 FOR UPDATE', [$folio, $concept, $day]) !== null) {
            $bd->rollBack();
            return ['ya_cargado' => true, 'error' => "El folio $folio ya tiene el alojamiento del $day."];
        }
        $l = hotel_line($bd, $company, $concept, $quantity, $value);
        if (isset($l['error'])) {
            $bd->rollBack();
            return $l;
        }
        // The check-out invoice takes one price per product: a second price would leave the folio impossible to close
        if (hotel_one($bd, 'SELECT 1 FROM T825FOLIODETALLE WHERE T825NumFolio = ? AND T825CodConcepto = ? AND ABS(' . num_sql('T825Valor') . ' - ?) > 0.00001 LIMIT 1',
            [$folio, $concept, num_legacy($l['base'], 4)]) !== null) {
            $bd->rollBack();
            return ['error' => "El folio $folio ya tiene el producto $concept a otro precio. Use otro producto."];
        }
        $previous_quantity = (float) hotel_one($bd, 'SELECT COALESCE(SUM(' . num_sql('T825Cantidad') . '), 0) FROM T825FOLIODETALLE
            WHERE T825NumFolio = ? AND T825CodConcepto = ?', [$folio, $concept]);
        if (strlen(num_legacy(round($previous_quantity + $quantity, 2), 2)) > 5) {
            $bd->rollBack();
            return ['error' => "La cantidad acumulada del producto $concept supera los 5 caracteres de la factura."];
        }
        // Above the document limit the folio could not be invoiced
        $st = $bd->prepare('SELECT COUNT(*) AS lineas, COALESCE(SUM(' . num_sql('T825ValorTotal') . '), 0) AS total,
            COALESCE(SUM(' . num_sql('T825Cantidad') . ' * ' . num_sql('T825Valor') . "
                + CAST(COALESCE(NULLIF(TRIM(T825ValorIVA), ''), '0') AS DECIMAL(24,6))), 0) AS bruto
            FROM T825FOLIODETALLE WHERE T825NumFolio = ?");
        $st->execute([$folio]);
        $charges = $st->fetch(PDO::FETCH_ASSOC);
        if ((int) $charges['lineas'] >= DOCUMENT_MAX_LINES) {
            $bd->rollBack();
            return ['error' => "El folio $folio alcanzó el máximo de " . DOCUMENT_MAX_LINES . ' cargos por factura.'];
        }
        $previous_total = round((float) $charges['bruto'] + HALF_CENT, 2);
        $folio_total = round((float) $charges['bruto'] + $quantity * $l['base'] + $l['iva'] + HALF_CENT, 2);
        $l['total'] = round($folio_total - $previous_total, 2);
        if (round((float) $charges['total'] + $l['total'], 2) > MONEY_MAX) {
            $bd->rollBack();
            return ['error' => "El folio $folio pasaría de " . MONEY_LIMIT . '.'];
        }
        charge_request_once($bd, $request);
        $n = (string) hotel_one($bd, 'SELECT COALESCE(MAX(CAST(T825Consecutivo AS UNSIGNED)), 0) + 1 FROM T825FOLIODETALLE WHERE T825NumFolio = ? FOR UPDATE', [$folio]);
        $bd->prepare("INSERT INTO T825FOLIODETALLE (T825NumFolio, T825Consecutivo, T825Cantidad, T825CodConcepto, T825Valor, T825ValorIVA, T825Descuento, T825CodCentro, T825Digita, T825CodAmbiente, T825CodZona, T825CodMesa, T825NumCuenta, T825PorcIVA, T825ValorTotal, T825Fecha) VALUES (?, ?, ?, ?, ?, ?, '0', '00', ?, ' ', ' ', ' ', ' ', ?, ?, ?)")
            ->execute([$folio, $n, $stored_quantity, $concept, num_legacy($l['base'], 4), num_legacy($l['iva'], 6), substr($user, 0, 20), num_legacy($l['tarifa'], 2), num_legacy($l['total'], 2), $day]);
        hotel_foliototals($bd, $folio);
        audit($bd, $user, 'MODULO T825FOLIODETALLE', '1');
        $bd->commit();
    } catch (DocError $ex) {
        $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        $bd->rollBack();
        error_log('ERROR: [1/2] charge not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el cargo.'];
    }
    return ['ok' => 'El cargo quedó en el folio.'];
}

// Remove a wrong charge from an open folio. The rounding of the remaining lines is redone, so they still add up to the invoice.
function hotel_cancelcharge(PDO $bd, string $user, string $folio, string $line): array
{
    return in_transaction($bd, function () use ($bd, $user, $folio, $line): array {
        if (hotel_one($bd, 'SELECT T824Estado FROM T824FOLIO WHERE T824NumFolio = ? FOR UPDATE', [$folio]) !== '1') {
            return ['error' => 'El folio no existe o ya está cerrado.'];
        }
        $st = $bd->prepare('DELETE FROM T825FOLIODETALLE WHERE T825NumFolio = ? AND T825Consecutivo = ?');
        $st->execute([$folio, $line]);
        if ($st->rowCount() !== 1) {
            return ['error' => 'El cargo no existe.'];
        }
        $st = $bd->prepare('SELECT T825Consecutivo, T825Cantidad, T825Valor, T825ValorIVA FROM T825FOLIODETALLE WHERE T825NumFolio = ? ORDER BY CAST(T825Consecutivo AS UNSIGNED)');
        $st->execute([$folio]);
        $upd = $bd->prepare('UPDATE T825FOLIODETALLE SET T825ValorTotal = ? WHERE T825NumFolio = ? AND T825Consecutivo = ?');
        $gross = 0.0;
        $total = 0.0;
        foreach ($st->fetchAll() as $l) {
            $gross += hotel_num($l['T825Cantidad']) * hotel_num($l['T825Valor']) + hotel_num($l['T825ValorIVA']);
            $next = round($gross + HALF_CENT, 2);
            $upd->execute([num_legacy(round($next - $total, 2), 2), $folio, $l['T825Consecutivo']]);
            $total = $next;
        }
        hotel_foliototals($bd, $folio);
        audit($bd, $user, 'MODULO T825FOLIODETALLE', '3');
        return ['ok' => 'El cargo quedó anulado.'];
    }, 'No se pudo anular el cargo.');
}

// Cancel a prepayment of an open folio: it keeps its number with value zero and its entry is removed
function hotel_cancelprepay(PDO $bd, string $user, string $folio, string $prefix, string $num): array
{
    $company = company_code($bd);
    return in_transaction($bd, function () use ($bd, $user, $company, $folio, $prefix, $num): array {
        periods_lock($bd, $company);
        if (hotel_one($bd, 'SELECT T824Estado FROM T824FOLIO WHERE T824NumFolio = ? FOR UPDATE', [$folio]) !== '1') {
            return ['error' => 'El folio no existe o ya está cerrado.'];
        }
        $where = "T626CodEmpresa = ? AND T626Folio = ? AND T626PrefijoAbono = ? AND T626NumAbono = ? AND TRIM(T626NumFactura) = ''";
        $key = [$company, $folio, $prefix, $num];
        $st = $bd->prepare("SELECT * FROM T626ABONO WHERE $where FOR UPDATE");
        $st->execute($key);
        $a = $st->fetch();
        $value = $a ? round((float) $a['T626Valor'], 2) : 0.0;
        if ($value == 0.0) {
            return ['error' => 'El anticipo no existe o ya está anulado.'];
        }
        $date = hotel_date(trim((string) $a['T626Fecha']));
        if ($date === null) {
            return ['error' => 'La fecha del anticipo no es válida.'];
        }
        $locked = period_locked($bd, $company, $date);
        if ($locked !== null) {
            return ['error' => $locked];
        }
        $st = $bd->prepare("SELECT DISTINCT h.T104CodTipoDoc FROM T104DOCUMENTO h JOIN T106MOVIMIENTO m
                ON m.T106CodEmpresa = h.T104CodEmpresa AND m.T106Agno = h.T104Agno AND m.T106CodTipoDoc = h.T104CodTipoDoc AND m.T106NumeroDoc = h.T104NumeroDoc
            WHERE h.T104CodEmpresa = ? AND h.T104Agno = ? AND h.T104NumeroDoc = ? AND h.T104Aplicacion = 'FACTURACIO' AND h.T104Fecha = ?
                AND COALESCE(h.T104Anulado, 'N') <> 'S' AND TRIM(m.T106Nit) = ? AND TRIM(m.T106CodSubTipoDoc) = ''
                AND ? IN (" . num_sql('m.T106ValorDebito') . ', ' . num_sql('m.T106ValorCredito') . ")
                AND h.T104CodTipoDoc IN (SELECT TRIM(T620CodTipoDocContab) FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620CodProceso = '4' AND T620TipoTransaccion = ?)");
        $st->execute([$company, $date->format('Y'), $num, $date->format('d/m/Y'), trim((string) $a['T626CodTercero']), num_legacy(abs($value), 2), $company, $prefix]);
        $types = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($types) > 1) {
            return ['error' => 'No se pudo identificar el asiento del anticipo.'];
        }
        if ($types) {
            money_entry_void($bd, $company, $date->format('Y'), $types[0], $num);
        }
        $bd->prepare("UPDATE T626ABONO SET T626Valor = '0', T626Observacion = ? WHERE $where")
            ->execute([cancelled_note((string) $a['T626Observacion']), ...$key]);
        audit($bd, $user, "ANULADO ANTICIPO $prefix-$num FOLIO $folio", '3');
        return ['ok' => 'El anticipo quedó anulado.' . ($types ? '' : ' No se encontró su asiento: revise Contabilidad.')];
    }, 'No se pudo anular el anticipo.');
}

// Recompute the folio totals from its lines
function hotel_foliototals(PDO $bd, string $folio): void
{
    $st = $bd->prepare('SELECT COALESCE(SUM(' . num_sql('T825ValorTotal') . '), 0), COALESCE(SUM(' . num_sql('T825ValorIVA') . '), 0) FROM T825FOLIODETALLE WHERE T825NumFolio = ?');
    $st->execute([$folio]);
    [$total, $vat] = $st->fetch(PDO::FETCH_NUM);
    $bd->prepare('UPDATE T824FOLIO SET T824Total = ?, T824TotalIVA = ? WHERE T824NumFolio = ?')->execute([num_legacy((float) $total, 2), num_legacy((float) $vat, 2), $folio]);
}

// Lodging charge of one night: the night value of the check-in, with the given service concept
function hotel_chargestay(PDO $bd, string $user, string $folio, string $concept, DateTimeImmutable $date): array
{
    $f = hotel_readfolio($bd, $folio);
    if ($f === null || !$f['abierto']) {
        return ['error' => 'El folio no existe o ya está cerrado.'];
    }
    $arrival = hotel_date((string) $f['llegada']);
    if ($arrival === null || $date->format('Y-m-d') < $arrival->format('Y-m-d')) {
        return ['error' => 'La fecha del alojamiento es anterior a la llegada del huésped o la llegada no es válida.'];
    }
    return hotel_addcharge($bd, $user, $folio, $concept, 1.0, round(hotel_num($f['valor_noche']), 2), $date, true);
}

// Night audit: today's lodging charge to every open folio that does not have it yet. Returns how many it charged and the errors.
function hotel_nightaudit(PDO $bd, string $user, string $concept): array
{
    $today = new DateTimeImmutable('today');
    $loaded = 0;
    $skipped = 0;
    $errors = [];
    foreach ($bd->query("SELECT T824NumFolio FROM T824FOLIO WHERE T824Estado = '1'")->fetchAll(PDO::FETCH_COLUMN) as $folio) {
        $r = hotel_chargestay($bd, $user, (string) $folio, $concept, $today);
        if (isset($r['ok'])) {
            $loaded++;
        } elseif (isset($r['ya_cargado'])) {
            $skipped++;
        } else {
            $errors[] = $folio . ': ' . $r['error'];
        }
    }
    return ['cargados' => $loaded, 'ya_cargados' => $skipped, 'errores' => $errors];
}

// Prepayment: saved in T626ABONO with the folio and without invoice; at check-out it is crossed with the invoice.
function hotel_saveprepay(PDO $bd, string $user, string $folio, array $e): array
{
    $company = company_code($bd);
    $f = hotel_readfolio($bd, $folio);
    if ($f === null || !$f['abierto']) {
        return ['error' => 'El folio no existe o ya está cerrado.'];
    }
    $prefix = field($e['abono_prefijo'] ?? '');
    $account = field($e['cuenta'] ?? '');
    $obs = field($e['observacion'] ?? '');
    if (hotel_one($bd, 'SELECT 1 FROM T629PREFIJO WHERE T629Codigo = ?', [$prefix]) === null) {
        return ['error' => 'Prefijo no válido.'];
    }
    if (hotel_one($bd, "SELECT 1 FROM T627BANCO WHERE T627Codigo = ? AND T627Activo = 'S'", [$account]) === null) {
        return ['error' => 'Cuenta de pago no válida.'];
    }
    if (text_len($obs) > 255) {
        return ['error' => 'La observación es muy larga.'];
    }
    $value = money_pos(field($e['valor'] ?? ''));
    if ($value === null || round($value, 2) < 0.01) {
        return ['error' => 'Valor no válido.'];
    }
    $today = new DateTimeImmutable('today');
    $lock = number_lock($bd, 'abo', $company, $prefix);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $period = period_locked($bd, $company, $today);
        if ($period !== null) {
            $bd->rollBack();
            return ['error' => $period];
        }
        $st = $bd->prepare('SELECT T824Estado, T824CodTercero FROM T824FOLIO WHERE T824NumFolio = ? FOR UPDATE');
        $st->execute([$folio]);
        $current = $st->fetch(PDO::FETCH_ASSOC);
        if (!$current || $current['T824Estado'] !== '1') {
            $bd->rollBack();
            return ['error' => 'El folio no existe o ya está cerrado.'];
        }
        $holder = trim((string) $current['T824CodTercero']);
        if ($holder === '' || hotel_one($bd, 'SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company, $holder]) === null) {
            $bd->rollBack();
            return ['error' => 'El titular del folio no está identificado en Terceros.'];
        }
        charge_request_once($bd, field($e['solicitud'] ?? ''));
        $num = (string) hotel_one($bd, 'SELECT COALESCE(MAX(CAST(T626NumAbono AS UNSIGNED)), 0) + 1 FROM T626ABONO WHERE T626CodEmpresa = ? AND T626PrefijoAbono = ?', [$company, $prefix]);
        $num = (string) max((int) $num, payment_entry_last($bd, $company, $today->format('Y'), '4', $prefix) + 1);
        $row = [
            'T626CodEmpresa' => $company, 'T626NumAbono' => $num, 'T626Prefijo' => ' ', 'T626NumFactura' => ' ', 'T626Fecha' => $today->format('d/m/Y'),
            'T626Valor' => num_legacy($value, 2), 'T626CodBanco' => $account, 'T626NumDoc' => ' ', 'T626CodTercero' => $holder,
            'T626Observacion' => $obs === '' ? ' ' : $obs, 'T626TotalDescuentos' => '0', 'T626AgnoFactura' => ' ', 'T626ValorDeudaAnt' => '0',
            'T626ValorPagadoAnt' => '0', 'T626ValorSaloAnt' => '0', 'T626Digita' => substr($user, 0, 20), 'T626FechaVence' => '0',
            'T626Vendedor' => ' ', 'T626FormaPago' => 'ANTICIPO', 'T626Retencion' => '0', 'T626Multa' => '0', 'T626TipoAbono' => '0',
            'T626Folio' => $folio, 'T626RetencionICA' => '0', 'T626RetencionIVA' => '0', 'T626PrefijoAbono' => $prefix, 'T626Cobrador' => ' ',
            'T626Hora' => date('H:i'), 'T626RetencionOtro' => '0', 'T626PorcRetencion' => '0', 'T626Referencia' => ' ',
        ];
        $bd->prepare('INSERT INTO T626ABONO (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        // The customer account takes the money now; the check-out invoice is charged to the same account
        $online = (hotel_one($bd, 'SELECT T10ContabilidadAbono FROM T10EMPRESA WHERE T10CodEmpresa = ?', [$company]) ?: 'N') !== 'S';
        $notice = $online ? payment_post($bd, $company, $holder, ['prefijo' => ' ', 'numero' => ' '], $num, $prefix, $account, $today, $value) : null;
        audit($bd, $user, 'ANTICIPO ' . $prefix . '-' . $num . ' FOLIO ' . $folio);
        $bd->commit();
    } catch (DocError $ex) {
        $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] advance not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el anticipo.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['ok' => "El anticipo $prefix-$num quedó guardado." . ($notice === null ? '' : ' ' . $notice)];
}

// ---------------------------------------------------------------- Check-out

// Invoice data that comes from the folio, or ['error']
function hotel_checkoutdata(array $f, array $e): array
{
    $input = ['prefijo' => $e['prefijo'] ?? '', 'pago' => $e['pago'] ?? '', 'vendedor' => $e['vendedor'] ?? '', 'fecha' => date('d/m/Y'),
        'tercero' => $f['T824CodTercero'], 'detalle' => 'Folio ' . $f['T824NumFolio'] . ' habitación ' . trim((string) $f['habitacion']),
        'articulo' => [], 'cantidad' => [], 'valor' => [], 'descuento' => [], 'folio_hotel' => $f['T824NumFolio']];
    foreach ($f['lineas'] as $l) {
        $vat = hotel_num($l['T825PorcIVA']);
        $input['articulo'][] = trim($l['T825CodConcepto']);
        $input['cantidad'][] = trim($l['T825Cantidad']);
        $input['valor'][] = num_legacy(round(hotel_num($l['T825Valor']) * (1 + $vat / 100), 2), 2);
        $input['descuento'][] = '0';
    }
    return $input;
}

function hotel_invoice_vat_error(array $folio, float $invoice_vat): ?string
{
    $folio_vat = round(array_sum(array_map(static fn(array $line): float => hotel_num($line['T825ValorIVA']), $folio['lineas'])), 2);
    $invoice_vat = round($invoice_vat, 2);
    if ($folio_vat === $invoice_vat) {
        return null;
    }
    return 'El IVA del folio es ' . num_format($folio_vat, 2) . ' COP y el IVA de la factura es '
        . num_format($invoice_vat, 2) . ' COP. Revise los cargos antes de cerrar.';
}

// Close the folio with an invoice. Returns ['claves' => invoice] or ['error' => ...]
function hotel_checkout(PDO $bd, string $user, string $folio, array $e): array
{
    $company = company_code($bd);
    $f = hotel_readfolio($bd, $folio);
    if ($f === null || !$f['abierto']) {
        return ['error' => 'El folio no existe o ya está cerrado.'];
    }
    if (!$f['lineas']) {
        return ['error' => 'El folio no tiene cargos.'];
    }
    $input = hotel_checkoutdata($f, $e);
    $v = doc_validate($bd, $input, $company, quoted: agreed_prices($bd, $input));
    if (isset($v['error'])) {
        return $v;
    }
    if (round($v['total'], 2) !== round($f['total_cargos'], 2)) {
        return ['error' => 'El total de la factura (' . num_legacy($v['total'], 2) . ') no coincide con el del folio (' . num_legacy(round($f['total_cargos'], 2), 2) . '). Revise que los conceptos del folio permitan el valor cargado.'];
    }
    if (($vat_error = hotel_invoice_vat_error($f, $v['total_iva'])) !== null) {
        return ['error' => $vat_error];
    }
    if ($f['total_abonos'] > 0 && !$v['credito']) {
        return ['error' => 'El folio tiene anticipos: elija una forma de pago a crédito para cruzarlos con la factura.'];
    }
    $saved = invoice_save($bd, $user, $input);
    $excess = round($f['total_abonos'] - $v['total'], 2);
    if (isset($saved['claves']) && $excess > 0) {
        $saved['sobrante'] = $excess;
    }
    return $saved;
}

// Inside the invoice transaction: the folio closes with its number, prepayments move to the invoice and the room goes to cleaning
function hotel_invoice(PDO $bd, string $company, string $folio, string $prefix, string $invoice, string $payment, float $total, float $invoice_vat, bool $credit): void
{
    // Closing first locks the folio: only one invoice gets it, and the locked reads see the latest charges and prepayments
    $st = $bd->prepare("UPDATE T824FOLIO SET T824Estado = '2', T824NumFactura = ?, T824CodFormaPago = ? WHERE T824NumFolio = ? AND T824Estado = '1'");
    $st->execute([$prefix . '-' . $invoice, $payment, $folio]);
    $f = $st->rowCount() === 1 ? hotel_readfolio($bd, $folio, true) : null;
    if ($f === null) {
        throw new DocError('El folio no existe o ya está cerrado.');
    }
    if (round($total, 2) !== round($f['total_cargos'], 2)) {
        throw new DocError('El folio cambió mientras se facturaba. Revíselo e intente de nuevo.');
    }
    if (($vat_error = hotel_invoice_vat_error($f, $invoice_vat)) !== null) {
        throw new DocError($vat_error);
    }
    if ($f['total_abonos'] > 0 && !$credit) {
        throw new DocError('El folio tiene anticipos: elija una forma de pago a crédito para cruzarlos con la factura.');
    }
    $bd->prepare("UPDATE T626ABONO SET T626Prefijo = ?, T626NumFactura = ?, T626AgnoFactura = ? WHERE T626CodEmpresa = ? AND T626Folio = ? AND TRIM(T626NumFactura) = ''")->execute([$prefix, $invoice, date('Y'), $company, $folio]);
    if ($f['total_abonos'] > 0) {
        $bd->prepare('UPDATE T604FACTURA SET T604ValorPagado = ? WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?')
            ->execute([num_legacy($f['total_abonos'], 2), $company, $prefix, $invoice]);
    }
    $bd->prepare("UPDATE T806HABITACION SET T806CodEstado = '4', T806NumRegistro = ' ' WHERE T806Codigo = ?")->execute([$f['T824CodHabitacion']]);
}

// ---------------------------------------------------------------- Rack

// Rack of one month: what there is per room and day. Cell code: booking, check-in, check-out, cleaning, maintenance.
function hotel_rack(PDO $bd, DateTimeImmutable $start, int $days = 31): array
{
    $company = company_code($bd);
    $finish = $start->modify("+$days days");
    $day = static fn(DateTimeImmutable $d): string => $d->format('Y-m-d');
    $cells = [];
    $mark = static function (string $room, DateTimeImmutable $d1, DateTimeImmutable $d2, string $type, string $text) use (&$cells, $start, $finish, $day): void {
        for ($d = max($d1, $start); $d < min($d2, $finish); $d = $d->modify('+1 day')) {
            $key = $day($d);
            $existing = $cells[$room][$key] ?? null;
            if ($type === 'checkout' && $existing !== null && in_array($existing[0], ['reserva', 'ingreso'], true)) {
                $cells[$room][$key] = ['checkout-' . $existing[0], $text . ' · ' . $existing[1]];
            } else {
                $cells[$room][$key] = [$type, $text];
            }
        }
    };
    $st = $bd->prepare(
        "SELECT l.T823CodHabitacion AS hab, r.T822FechaLlegada AS llegada, r.T822FechaSalida AS salida, r.T822Numero AS numero, " . contact_name('t') . " AS cliente
         FROM T823RESERVAHABITACION l JOIN T822RESERVA r ON r.T822Numero = l.T823Numero LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = COALESCE(NULLIF(TRIM(r.T822Empresa), ''), ?) AND t.T12Nit = r.T822CodTercero
         WHERE r.T822Estado = '1' AND NOT EXISTS (SELECT 1 FROM T808REGISTRO g WHERE g.T808NumReserva = l.T823Numero AND g.T808CodHabitacion = l.T823CodHabitacion)
           AND STR_TO_DATE(r.T822FechaLlegada, '%d/%m/%Y') < ? AND STR_TO_DATE(r.T822FechaSalida, '%d/%m/%Y') > ?");
    $st->execute([$company, $day($finish), $day($start)]);
    foreach ($st->fetchAll() as $r) {
        $mark($r['hab'], hotel_date($r['llegada']) ?? $start, hotel_date($r['salida']) ?? $start, 'reserva', 'Reserva ' . $r['numero'] . ' ' . $r['cliente']);
    }
    $st = $bd->prepare(
        "SELECT g.T808CodHabitacion AS hab, g.T808FechaLlegada AS llegada, g.T808FechaSalida AS salida, f.T824NumFolio AS folio, " . contact_name('t') . " AS cliente
         FROM T808REGISTRO g JOIN T824FOLIO f ON f.T824NumRegistro = g.T808Numero LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = ? AND t.T12Nit = f.T824CodTercero
         WHERE f.T824Estado = '1' AND STR_TO_DATE(g.T808FechaLlegada, '%d/%m/%Y') < ? AND STR_TO_DATE(g.T808FechaSalida, '%d/%m/%Y') >= ?");
    $st->execute([$company, $day($finish), $day($start)]);
    $folios = $st->fetchAll();
    foreach ($folios as $r) {
        $d2 = hotel_date($r['salida']) ?? $start;
        $mark($r['hab'], hotel_date($r['llegada']) ?? $start, $d2, 'ingreso', 'Folio ' . $r['folio'] . ' ' . $r['cliente']);
    }
    foreach ($folios as $r) {
        $d2 = hotel_date($r['salida']) ?? $start;
        $mark($r['hab'], $d2, $d2->modify('+1 day'), 'checkout', 'Salida de ' . $r['cliente']);
    }
    // Cleaning and maintenance hold for today
    $today = new DateTimeImmutable('today');
    foreach ($bd->query("SELECT T806Codigo, T806CodEstado FROM T806HABITACION WHERE T806CodEstado IN ('4', '5')")->fetchAll(PDO::FETCH_NUM) as [$room, $state]) {
        $mark((string) $room, $today, $today->modify('+1 day'), $state === '4' ? 'cleaning' : 'maintenance', HOTEL_STATES[$state][0]);
    }
    return $cells;
}
