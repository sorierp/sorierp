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
        'SELECT d.*, (SELECT c.T603Nombre FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.T605CodEmpresa AND c.T603Codigo = d.T605CodConcepto LIMIT 1) AS nombre
         FROM T605FACTURADETALLE d WHERE d.T605CodEmpresa = ? AND d.T605Prefijo = ? AND d.T605NumFactura = ? ORDER BY CAST(d.T605Consecutivo AS UNSIGNED)'
    );
    $st->execute([$company_id, $doc_prefix, $num]);
    $rows = $st->fetchAll();
    $st = $bd->prepare('SELECT * FROM T704RANGOFACTURA WHERE T704CodEmpresa = ? AND T704CodPrefijo = ?');
    $st->execute([$company_id, $doc_prefix]);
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
            'payment_form' => payload_text($invoice['T604CodFormaPagoFE']), 'payment_means' => payload_text($invoice['T604MedioPagoFE']),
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
