<?php
// Workshop technicians: each earns a percentage of the service lines of the invoiced orders.
// The percentage agreed for an order stays with it, even if the usual one changes later.
// FILE: app/extras/service/technician.php
declare(strict_types=1);

function svctech_list(PDO $bd): array
{
    $st = $bd->prepare('SELECT s.Nit AS nit, s.Porcentaje AS porcentaje, s.Descuenta AS descuenta, ' . contact_name('t') . ' AS nombre FROM SORI_TECNICO s
        LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = s.Empresa AND t.T12Nit = s.Nit WHERE s.Empresa = ? ORDER BY nombre, s.Nit');
    $st->execute([company_code($bd)]);
    return $st->fetchAll();
}

// Above 0 and up to 100, two decimals at most; null if not
function svctech_percent(string $typed): ?float
{
    $typed = str_replace(',', '.', $typed);
    $value = preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $typed) ? (float) $typed : 0.0;
    return $value > 0 && $value <= 100 ? $value : null;
}

// Adds a technician or changes the usual percentage
function svctech_save(PDO $bd, string $user, string $tax_id, string $typed, bool $discount_returns = false): array
{
    $company_id = company_code($bd);
    $percent = svctech_percent($typed);
    if ($percent === null) {
        return ['error' => 'El porcentaje va de más de 0 hasta 100.'];
    }
    $st = $bd->prepare('SELECT COUNT(*) FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $tax_id]);
    if ($tax_id === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'No existe un tercero con ese documento.'];
    }
    return in_transaction($bd, static function () use ($bd, $user, $company_id, $tax_id, $percent, $discount_returns): array {
        $bd->prepare('REPLACE INTO SORI_TECNICO (Empresa, Nit, Porcentaje, Descuenta) VALUES (?, ?, ?, ?)')->execute([$company_id, $tax_id, num_legacy($percent, 2), $discount_returns ? 'S' : 'N']);
        audit($bd, $user, 'TALLER TECNICO ' . $tax_id);
        return ['ok' => 'El técnico quedó guardado.'];
    }, 'No se pudo guardar el técnico.');
}

// Takes a technician out of the list; orders already assigned keep theirs
function svctech_delete(PDO $bd, string $user, string $tax_id): array
{
    return in_transaction($bd, static function () use ($bd, $user, $tax_id): array {
        $bd->prepare('DELETE FROM SORI_TECNICO WHERE Empresa = ? AND Nit = ?')->execute([company_code($bd), $tax_id]);
        audit($bd, $user, 'TALLER TECNICO ' . $tax_id, '3');
        return ['ok' => 'El técnico quedó quitado de la lista.'];
    }, 'No se pudo quitar el técnico.');
}

// Technician and percentage of an order, or null
function svctech_order(PDO $bd, string $number): ?array
{
    $st = $bd->prepare('SELECT Nit AS nit, Porcentaje AS porcentaje, Descuenta AS descuenta FROM SORI_ORDEN_TECNICO WHERE Empresa = ? AND Orden = ?');
    $st->execute([company_code($bd), $number]);
    return $st->fetch() ?: null;
}

// What an order form asks for: [technician, percentage], [null, null] for none, or a message.
// An empty percentage takes the one already agreed for that technician, else the usual one.
function svctech_choose(PDO $bd, ?string $number, string $tax_id, string $typed): array|string
{
    if ($tax_id === '') {
        return [null, null, 'N'];
    }
    $current = $number === null ? null : svctech_order($bd, $number);
    $usual = array_column(svctech_list($bd), null, 'nit');
    $same = $current !== null && $current['nit'] === $tax_id;
    if (!$same && !isset($usual[$tax_id])) {
        return 'El técnico no está en la lista de técnicos.';
    }
    $percent = svctech_percent($typed !== '' ? $typed : (string) ($same ? $current['porcentaje'] : $usual[$tax_id]['porcentaje']));
    return $percent === null ? 'El porcentaje del técnico va de más de 0 hasta 100.' : [$tax_id, $percent, ($same ? $current : $usual[$tax_id])['descuenta']];
}

// Inside the order transaction
function svctech_assign(PDO $bd, string $number, ?string $tax_id, ?float $percent, string $discount_returns = 'N'): void
{
    $company_id = company_code($bd);
    $bd->prepare('DELETE FROM SORI_ORDEN_TECNICO WHERE Empresa = ? AND Orden = ?')->execute([$company_id, $number]);
    if ($tax_id !== null) {
        $bd->prepare('INSERT INTO SORI_ORDEN_TECNICO (Empresa, Orden, Nit, Porcentaje, Descuenta) VALUES (?, ?, ?, ?, ?)')
            ->execute([$company_id, $number, $tax_id, num_legacy($percent, 2), $discount_returns]);
    }
}

// Report: what each technician earned, by invoice date. The base is what the invoice billed for services,
// after discounts and before VAT, less what was returned when the agreement deducts returns. A cancelled invoice frees its order, so it leaves the report.
function svctech_report(PDO $bd, string $from, string $to, string $tax_id): array
{
    $company_id = company_code($bd);
    $service = static fn(string $item): string => "EXISTS (SELECT 1 FROM T603CONCEPTO p WHERE p.T603CodEmpresa = o.Empresa AND p.T603Codigo = $item AND TRIM(p.T603Tipo) = '2')";
    $net = num_sql('l.T605Cantidad') . ' * ' . num_sql('l.T605Valor');
    $returned = 'COALESCE(NULLIF(' . num_sql('m.T612ValorVenta') . ', 0), (SELECT ' . num_sql('rl.T605Valor') . ' FROM T605FACTURADETALLE rl
        WHERE rl.T605CodEmpresa = h.T611CodEmpresa AND rl.T605Prefijo = h.T611Prefijo AND rl.T605NumFactura = h.T611NumFactura
          AND TRIM(rl.T605CodConcepto) = TRIM(m.T612CodArticulo) LIMIT 1), 0)';
    $date = date_sql('f.T604Fecha');
    $st = $bd->prepare("SELECT o.Nit AS nit, " . contact_name('t') . " AS nombre, o.Orden AS orden, CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura) AS factura,
            f.T604Fecha AS fecha, o.Porcentaje AS porcentaje, o.Descuenta AS descuenta,
            (SELECT COALESCE(SUM($net - " . num_sql('l.T605Descuento') . "), 0) FROM T605FACTURADETALLE l
                WHERE l.T605CodEmpresa = o.Empresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura AND " . $service('l.T605CodConcepto') . ") AS facturado,
            (SELECT COALESCE(SUM(" . num_sql('m.T612Cantidad') . " * $returned - " . num_sql('m.T612ValorDescuento') . "), 0) FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa
                    AND m.T612Agno = h.T611Agno AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                WHERE h.T611CodEmpresa = o.Empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                    AND h.T611Prefijo = f.T604Prefijo AND h.T611NumFactura = f.T604NumFactura AND " . $service('m.T612CodArticulo') . ") AS devuelto
        FROM SORI_ORDEN_TECNICO o
        JOIN T646ORDENTRABAJO w ON w.T646CodEmpresa = o.Empresa AND w.T646OrdenTrabajo = o.Orden
        JOIN T604FACTURA f ON f.T604CodEmpresa = o.Empresa AND CONCAT(f.T604Prefijo, '-', f.T604NumFactura) = w.T646NumFactura AND COALESCE(f.T604Cancelado, 'N') <> 'S'
        LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = o.Empresa AND t.T12Nit = o.Nit
        WHERE o.Empresa = ? AND $date BETWEEN ? AND ? AND (? = '' OR o.Nit = ?)
        ORDER BY nombre, o.Nit, $date, CAST(o.Orden AS UNSIGNED)");
    $st->execute([$company_id, $from, $to, $tax_id, $tax_id]);
    $by_technician = [];
    foreach ($st->fetchAll() as $r) {
        $by_technician[$r['nit']][] = $r;
    }
    $rows = [];
    foreach ($by_technician as $nit => $orders) {
        $name = $nit . ' · ' . $orders[0]['nombre'];
        $base_total = $earned_total = 0.0;
        foreach ($orders as $r) {
            $base = round((float) $r['facturado'] - ($r['descuenta'] === 'S' ? (float) $r['devuelto'] : 0.0), 2);
            $earned = round($base * (float) $r['porcentaje'] / 100, 2);
            $base_total += $base;
            $earned_total += $earned;
            $rows[] = [$name, $r['orden'], $r['factura'], $r['fecha'], $base, (float) $r['porcentaje'], $earned];
        }
        $rows[] = ['Total ' . $name, '', '', '', $base_total, null, $earned_total];
    }
    return ['columnas' => [['Técnico'], ['Orden'], ['Factura'], ['Fecha', 'fecha'], ['Servicios sin IVA', 'numero'], ['%', 'numero'], ['Ganado', 'numero']],
        'filas' => $rows, 'nota' => 'Órdenes con factura vigente, por fecha de factura. Base: líneas de tipo Servicio, con descuentos aplicados, sin IVA. Lo devuelto se resta solo si el acuerdo descuenta devoluciones.'];
}
