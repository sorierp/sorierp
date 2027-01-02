<?php
// Price requests store suppliers and quotes without posting stock or accounting.
// FILE: app/purchases/price_request.php
declare(strict_types=1);

function price_request_save(PDO $bd, string $user, array $input): array
{
    $company = company_code($bd);
    $date = field($input['fecha'] ?? '');
    $concept = field($input['concepto'] ?? '');
    $day = preg_match('/^\d{2}\/\d{2}\/\d{4}$/D', $date) ? DateTimeImmutable::createFromFormat('!d/m/Y', $date) : false;
    if ($day === false || $day->format('d/m/Y') !== $date || $day > new DateTimeImmutable('today')) {
        return ['error' => 'Fecha no válida.'];
    }
    if (text_len($concept) > 255) {
        return ['error' => 'El concepto supera 255 caracteres.'];
    }

    $check_supplier = $bd->prepare("SELECT 1 FROM T13TERCEROPORTIPO WHERE T13CodEmpresa = ? AND T13Nit = ? AND T13CodTipoTer = '2'");
    $suppliers = [];
    for ($slot = 0; $slot <= 4; $slot++) {
        $supplier = field($slot === 0 ? ($input['proveedor'] ?? '') : (($input['proveedores'][$slot] ?? '')));
        if ($supplier !== '') {
            $check_supplier->execute([$company, $supplier]);
            if (!$check_supplier->fetchColumn()) {
                return ['error' => 'Elija proveedores registrados en el catálogo.'];
            }
        }
        $suppliers[$slot] = $supplier;
    }
    $alternatives = array_filter(array_slice($suppliers, 1));
    if (count($alternatives) !== count(array_unique($alternatives))) {
        return ['error' => 'Cada proveedor alternativo debe ser distinto.'];
    }
    $items = $input['items'] ?? null;
    if (!is_array($items) || count($items) > 50) {
        return ['error' => 'Ingrese entre 1 y 50 ítems.'];
    }
    $products = $bd->prepare('SELECT T603Codigo FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? LIMIT 1');
    $lines = [];
    $base = 0.0;
    $vat = 0.0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            return ['error' => 'Ítem no válido.'];
        }
        $code = field($item['codigo'] ?? '');
        $quantity = field($item['cantidad'] ?? '');
        $estimate = field($item['valor'] ?? '');
        $rate = field($item['iva'] ?? '');
        $quotes = array_map(static fn(int $slot): string => field($item['alternativas'][$slot] ?? ''), range(1, 4));
        if ($code === '' && $quantity === '' && $estimate === '' && $rate === '' && !array_filter($quotes, 'strlen')) {
            continue;
        }
        $products->execute([$company, $code]);
        $code = $products->fetchColumn();
        $units = decimal_pos($quantity, exact: true);
        $value = money_pos($estimate === '' ? '0' : $estimate, true, exact: true);
        $tax_rate = decimal_pos($rate === '' ? '0' : $rate, true, exact: true);
        if ($code === false || $units === null || $units > 99999 || $value === null || $tax_rate === null || $tax_rate > 100) {
            return ['error' => 'Revise el artículo, la cantidad, el valor estimado y el IVA.'];
        }
        foreach ($quotes as $index => $quote) {
            if ($quote === '') {
                continue;
            }
            $price = money_pos($quote, true, exact: true);
            if ($suppliers[$index + 1] === '' || $price === null) {
                return ['error' => 'Indique un proveedor y un precio válido para cada alternativa.'];
            }
            $quotes[$index] = num_legacy($price, 2);
        }
        $subtotal = round($units * $value, 4);
        $tax = round($subtotal * $tax_rate / 100, 2);
        $base += $subtotal;
        $vat += $tax;
        if (round($base + $vat, 2) > MONEY_MAX) {
            return ['error' => 'El total del documento supera ' . MONEY_LIMIT . '.'];
        }
        $line = [$code, num_legacy($units, 4), num_legacy($value, 4), num_legacy($tax, 2), num_legacy($tax_rate, 4), ...$quotes];
        $lines[] = $line;
    }
    if (!$lines) {
        return ['error' => 'Ingrese entre 1 y 50 ítems.'];
    }
    $totals = [num_legacy($base, 4), num_legacy($vat, 2), num_legacy($base + $vat, 4)];
    $year = $day->format('Y');
    $lock = number_lock($bd, 'solicitud', $company, $year);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar un número a la solicitud. Intente de nuevo.'];
    }
    try {
        return in_transaction($bd, function () use ($bd, $company, $year, $date, $concept, $totals, $suppliers, $lines, $user): array {
            $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T693NumeroDoc AS UNSIGNED)), 0) + 1
                FROM T693SOLICITACOSTO WHERE T693CodEmpresa = ? AND T693Agno = ?');
            $st->execute([$company, $year]);
            $number = (string) $st->fetchColumn();
            if (strlen($number) > 5) {
                return ['error' => 'Se agotó la numeración de solicitudes para el año.'];
            }
            $bd->prepare("INSERT INTO T693SOLICITACOSTO
                (T693CodEmpresa,T693Agno,T693NumeroDoc,T693Fecha,T693Concepto,T693ValorBase,T693ValorIVA,
                 T693ValorTtFactura,T693ValorDescuento,T693CodProveedor,T693CodProveedor1,T693CodProveedor2,T693CodProveedor3,T693CodProveedor4)
                VALUES (?,?,?,?,?,?,?,?,'0',?,?,?,?,?)")
                ->execute([$company, $year, $number, $date, $concept, ...$totals, ...$suppliers]);
            $st = $bd->prepare("INSERT INTO T694SOLICITACOSTOMOV
                (T694CodEmpresa,T694Agno,T694NumeroDoc,T694Consecutivo,T694CodArticulo,T694Cantidad,T694ValorArticulo,T694ValorIVA,
                 T694PorcIVA,T694ValorDescuento,T694ValorArticulo1,T694ValorArticulo2,T694ValorArticulo3,T694ValorArticulo4)
                VALUES (?,?,?,?,?,?,?,?,?,'0',?,?,?,?)");
            foreach ($lines as $index => $line) {
                $st->execute([$company, $year, $number, (string) ($index + 1), ...$line]);
            }
            audit($bd, $user, "SOLICITUD $year-$number");
            return ['claves' => ['k0' => $company, 'k1' => $year, 'k2' => $number]];
        }, 'No se pudo guardar la solicitud.');
    } finally {
        number_unlock($bd, $lock);
    }
}

function price_request_header(PDO $bd, string $company, string $year, string $number, bool $lock = false): ?array
{
    $st = $bd->prepare('SELECT * FROM T693SOLICITACOSTO WHERE T693CodEmpresa = ? AND T693Agno = ? AND T693NumeroDoc = ?'
        . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$company, $year, $number]);
    return $st->fetch() ?: null;
}

function price_request_has_link(array $header): bool
{
    return field($header['T693TipoTransaccion'] ?? '') !== '' || field($header['T693NumEntrada'] ?? '') !== '';
}

// A request whose purchase was annulled can be bought again
function price_request_linked(PDO $bd, array $header): bool
{
    return price_request_has_link($header) && (price_request_linked_purchase($bd, $header)['anulada'] ?? '') !== 'S';
}

function price_request_linked_purchase(PDO $bd, array $header): ?array
{
    $st = $bd->prepare("SELECT h.T611Agno AS anio, h.T611Anular AS anulada
        FROM T611DOCUMENTO h JOIN T617TIPOTRANSACCION t ON t.T617Codigo = h.T611TipoTransaccion
        AND t.T617Tipo = 'E' AND t.T617Nombre LIKE 'COMPRA%'
        WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = ? AND h.T611NumeroDoc = ? LIMIT 2");
    $st->execute([$header['T693CodEmpresa'], $header['T693TipoTransaccion'], $header['T693NumEntrada']]);
    $matches = $st->fetchAll();
    return count($matches) === 1 ? $matches[0] : null;
}

function price_request_suppliers(array $header): array
{
    $suppliers = [];
    for ($slot = 0; $slot <= 4; $slot++) {
        $code = field($header['T693CodProveedor' . ($slot ?: '')] ?? '');
        if ($code !== '') {
            $suppliers[$slot] = $code;
        }
    }
    return $suppliers;
}

function price_request_purchase_values(PDO $bd, array $header, string $slot): array
{
    $values = [
        'solicitud' => $header['T693NumeroDoc'], 'solicitud_anio' => $header['T693Agno'], 'solicitud_proveedor' => $slot,
        'proveedor' => price_request_suppliers($header)[$slot],
    ];
    $st = $bd->prepare('SELECT * FROM T694SOLICITACOSTOMOV WHERE T694CodEmpresa = ? AND T694Agno = ? AND T694NumeroDoc = ?
        ORDER BY CAST(T694Consecutivo AS UNSIGNED), T694CodArticulo');
    $st->execute([$header['T693CodEmpresa'], $header['T693Agno'], $header['T693NumeroDoc']]);
    foreach ($st->fetchAll() as $line) {
        $values['articulo'][] = field($line['T694CodArticulo']);
        $values['cantidad'][] = str_replace(',', '.', field($line['T694Cantidad']));
        $values['valor'][] = str_replace(',', '.', field($line['T694ValorArticulo' . ($slot === '0' ? '' : $slot)]));
        $values['iva'][] = str_replace(',', '.', field($line['T694PorcIVA'])) ?: '0';
    }
    return $values;
}
