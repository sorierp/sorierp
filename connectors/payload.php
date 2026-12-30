<?php
// Build the normalized InvoicePayload of a saved invoice. SORI already computed every amount: nothing is recalculated here.
// A missing legal field is reported, never guessed, so no provider receives an incomplete document.
// FILE: connectors/payload.php
declare(strict_types=1);

// Text column of the previous database: trimmed, empty when blank
function payload_text(mixed $value): string
{
    return trim((string) $value);
}

// Number column of the previous database
function payload_number(mixed $value): float
{
    return (float) payload_text($value);
}

// Full name of a third party: company name or person names
function payload_party_name(array $party): string
{
    $company = payload_text($party['T12RazonSocial'] ?? '');
    if ($company !== '') {
        return $company;
    }
    return trim(implode(' ', array_filter([payload_text($party['T12Nombre'] ?? ''), payload_text($party['T12Nombre2'] ?? ''),
        payload_text($party['T12Apellido'] ?? ''), payload_text($party['T12Apellido2'] ?? '')], 'strlen')));
}

// How the invoice was paid, one entry per means with its DIAN code. The point of sale keeps each source; other invoices
// keep their payment methods in the header. A credit invoice has no means yet (1, not defined).
function payload_payments(PDO $bd, string $company_id, string $doc_prefix, string $num, array $invoice): array
{
    $total = payload_number($invoice['T604Total']);
    if (payload_text($invoice['T604CodFormaPagoFE']) === '1') {
        return [['means' => '1', 'amount' => $total]];
    }
    $sources = ['contado' => '10', 'nequi' => '47', 'bancolombia' => '47', 'daviplata' => '47', 'bbva' => '47', 'cuenta_corriente' => '47',
        'bre_b' => '47', 'tarjeta_credito' => '48', 'tarjeta_debito' => '49', 'bono' => '71'];
    $st = $bd->prepare('SELECT Fuente, Valor FROM SORI_POS_PAGO WHERE Empresa = ? AND Prefijo = ? AND Factura = ?');
    $st->execute([$company_id, $doc_prefix, $num]);
    $parts = [];
    foreach ($st->fetchAll() as $row) {
        $parts[] = [$sources[$row['Fuente']] ?? '1', payload_number($row['Valor'])];
    }
    if ($parts === []) {
        $methods = ['1' => '10', '5' => '48', '10' => '20', '51' => '47'];
        $st = $bd->prepare("SELECT T616Codigo FROM T616TIPOFORMAPAGO WHERE TRIM(T616Nombre) = 'BONO'");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $code) {
            $methods[payload_text($code)] = '71';
        }
        foreach ([['T604CodFormaPago', 'T604TotalFormaPago1'], ['T604CodFormaPago2', 'T604TotalFormaPago2']] as [$method, $value]) {
            if (payload_number($invoice[$value] ?? '') > 0) {
                $parts[] = [$methods[payload_text($invoice[$method] ?? '')] ?? '1', payload_number($invoice[$value])];
            }
        }
    }
    $payments = [];
    foreach ($parts as [$means, $amount]) {
        $payments[$means] = round(($payments[$means] ?? 0.0) + $amount, 2);
    }
    // The means must add up to the invoice; if they do not, the whole total goes without a defined means
    if (abs(array_sum($payments) - $total) > 0.005) {
        return [['means' => '1', 'amount' => $total]];
    }
    return array_map(static fn($means) => ['means' => (string) $means, 'amount' => $payments[$means]], array_keys($payments));
}

// Payload of invoice prefix-number; throws RuntimeException listing every missing legal field
function connector_payload(PDO $bd, string $company_id, string $doc_prefix, string $num): array
{
    $st = $bd->prepare('SELECT * FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?');
    $st->execute([$company_id, $doc_prefix, $num]);
    $invoice = $st->fetch();
    if (!$invoice) {
        throw new RuntimeException('Invoice not found');
    }
    if ($invoice['T604Cancelado'] === 'S') {
        throw new RuntimeException('The invoice is cancelled');
    }
    if (payload_text($invoice['T604CUFE']) !== '') {
        throw new RuntimeException('The invoice was already sent');
    }
    if (payload_text($invoice['T604Digita'] ?? '') === 'AGIL') {
        throw new RuntimeException('The invoice was imported from Agil');
    }
    $st = $bd->prepare('SELECT * FROM T10EMPRESA WHERE T10CodEmpresa = ? LIMIT 1');
    $st->execute([$company_id]);
    $company = $st->fetch() ?: [];
    $st = $bd->prepare('SELECT * FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ? LIMIT 1');
    $st->execute([$company_id, $invoice['T604CodTercero']]);
    $customer = $st->fetch() ?: [];
    $st = $bd->prepare(
        'SELECT d.*, (SELECT c.T603Nombre FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.T605CodEmpresa AND c.T603Codigo = d.T605CodConcepto LIMIT 1) AS nombre,
         (SELECT MAX(l.T630CodTipoIVA) FROM T630LISTAVALORES l WHERE l.T630CodEmpresa = d.T605CodEmpresa AND l.T630CodConcepto = d.T605CodConcepto) AS tipo_iva
         FROM T605FACTURADETALLE d WHERE d.T605CodEmpresa = ? AND d.T605Prefijo = ? AND d.T605NumFactura = ? ORDER BY CAST(d.T605Consecutivo AS UNSIGNED)'
    );
    $st->execute([$company_id, $doc_prefix, $num]);
    $rows = $st->fetchAll();
    // Prefer the resolution valid on the invoice date when numbering ranges overlap, as the printed invoice does
    $start = date_sql('T704FechaIni');
    $st = $bd->prepare('SELECT * FROM T704RANGOFACTURA WHERE T704CodEmpresa = ? AND T704CodPrefijo = ?
        ORDER BY (' . date_sql('?') . " BETWEEN $start AND " . date_sql('T704FechaFin') . ") DESC, $start DESC");
    $st->execute([$company_id, $doc_prefix, $invoice['T604Fecha']]);
    $resolution = [];
    foreach ($st->fetchAll() as $range) {
        if ((int) $num >= (int) payload_text($range['T704NumeroIni']) && (int) $num <= (int) payload_text($range['T704NumeroFin'])) {
            $resolution = [
                'number' => payload_text($range['T704Resolucion']), 'date_from' => payload_text($range['T704FechaIni']),
                'date_to' => payload_text($range['T704FechaFin']), 'range_from' => payload_text($range['T704NumeroIni']),
                'range_to' => payload_text($range['T704NumeroFin']),
            ];
            break;
        }
    }

    $payload = [
        'document' => [
            'prefix' => $doc_prefix, 'number' => $num, 'date' => payload_text($invoice['T604Fecha']),
            'due_date' => payload_text($invoice['T604FechaVence']), 'currency' => payload_text($invoice['T604Moneda']),
            'payment_form' => payload_text($invoice['T604CodFormaPagoFE']),
            'payments' => payload_payments($bd, $company_id, $doc_prefix, $num, $invoice),
            'notes' => payload_text($invoice['T604Detalle']),
        ],
        'resolution' => $resolution,
        'supplier' => [
            'nit' => payload_text($company['T10Nit'] ?? ''), 'name' => payload_text($company['T10Nombre'] ?? ''),
            'address' => payload_text($company['T10Direccion'] ?? ''), 'phone' => payload_text($company['T10Telefono'] ?? ''),
            'email' => payload_text($company['T10EMail'] ?? ''), 'state_code' => payload_text($company['T10CodDpto'] ?? ''),
            'city_code' => payload_text($company['T10CodCiudad'] ?? ''), 'person_type' => payload_text($company['T10TipoPersona'] ?? ''),
            'regime' => payload_text($company['T10TipoRegimen'] ?? ''),
        ],
        'customer' => [
            'nit' => payload_text($invoice['T604CodTercero']), 'check_digit' => payload_text($customer['T12Dv'] ?? ''),
            'document_type' => payload_text($customer['T12TipoDoc'] ?? ''), 'name' => payload_party_name($customer),
            'address' => payload_text($customer['T12Direccion'] ?? ''), 'phone' => payload_text($customer['T12Telefono'] ?? ''),
            'email' => payload_text($customer['T12EMail'] ?? ''), 'state_code' => payload_text($customer['T12CodDpto'] ?? ''),
            'city_code' => payload_text($customer['T12CodCiudad'] ?? ''), 'person_type' => payload_text($customer['T12TipoPersona'] ?? ''),
            'regime' => payload_text($customer['T12TipoRegimen'] ?? ''), 'tax' => payload_text($customer['T12Tributo'] ?? ''),
            'obligations' => array_values(array_filter([payload_text($customer['T12Obligacion1'] ?? ''), payload_text($customer['T12Obligacion2'] ?? '')], 'strlen')),
        ],
        'lines' => [],
        'totals' => [],
    ];
    $subtotal = 0.0;
    foreach ($rows as $row) {
        $line_base = payload_number($row['T605Cantidad']) * payload_number($row['T605Valor']) - payload_number($row['T605Descuento']);
        $subtotal += $line_base;
        $payload['lines'][] = [
            'code' => payload_text($row['T605CodConcepto']), 'description' => payload_text($row['nombre'] ?? ''),
            'quantity' => payload_number($row['T605Cantidad']), 'unit_value' => payload_number($row['T605Valor']),
            'discount' => payload_number($row['T605Descuento']), 'vat_rate' => payload_number($row['T605PorcIVA']),
            'vat_value' => payload_number($row['T605ValorIVA']), 'line_total' => $line_base,
            // Excluded from VAT is not the same as exempt (0 %): T641TIPOIVA code 2
            'vat_excluded' => payload_text($row['tipo_iva'] ?? '') === '2' && payload_number($row['T605PorcIVA']) == 0,
        ];
    }
    $payload['totals'] = [
        'subtotal' => $subtotal, 'vat' => payload_number($invoice['T604TotalIVA']), 'discount' => payload_number($invoice['T604TotalDescuento']),
        'withholding_income' => payload_number($invoice['T604Retencion']), 'withholding_vat' => payload_number($invoice['T604ReteIVA']),
        'withholding_ica' => payload_number($invoice['T604ReteICA']), 'total' => payload_number($invoice['T604Total']),
    ];

    $missing = [];
    foreach (['resolution' => ['number', 'date_from', 'date_to', 'range_from', 'range_to'], 'supplier' => ['nit', 'name', 'address', 'email', 'state_code', 'city_code'],
            'customer' => ['nit', 'document_type', 'name', 'address', 'email', 'state_code', 'city_code']] as $section => $keys) {
        foreach ($keys as $key) {
            if (($payload[$section][$key] ?? '') === '') {
                $missing[] = $section . '.' . $key;
            }
        }
    }
    if ($rows === []) {
        $missing[] = 'lines';
    }
    if ($missing !== []) {
        throw new RuntimeException('Missing data: ' . implode(', ', $missing));
    }
    return $payload;
}
