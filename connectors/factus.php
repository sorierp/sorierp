<?php
// Factus connector (https://developers.factus.com.co): creates and validates the invoice in one call, then downloads its XML and PDF.
// Keys in connectors.env: FACTUS_ENV=sandbox|production, FACTUS_CLIENT_ID, FACTUS_CLIENT_SECRET, FACTUS_USER, FACTUS_PASSWORD (FACTUS_URL only for tests).
// FILE: connectors/factus.php
declare(strict_types=1);

// Base URL of the selected Factus environment
function factus_base(array $env): string
{
    if (($env['FACTUS_URL'] ?? '') !== '') {
        return rtrim($env['FACTUS_URL'], '/');
    }
    return ($env['FACTUS_ENV'] ?? '') === 'production' ? 'https://api.factus.com.co' : 'https://api-sandbox.factus.com.co';
}

// Access token (password grant); it lasts about an hour, so it is requested once per run
function factus_token(array $env): string
{
    static $token = null;
    if ($token !== null) {
        return $token;
    }
    foreach (['FACTUS_CLIENT_ID', 'FACTUS_CLIENT_SECRET', 'FACTUS_USER', 'FACTUS_PASSWORD'] as $key) {
        if (($env[$key] ?? '') === '') {
            throw new RuntimeException('connectors.env has no ' . $key);
        }
    }
    $answer = connector_http('POST', factus_base($env) . '/oauth/token', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'password', 'client_id' => $env['FACTUS_CLIENT_ID'], 'client_secret' => $env['FACTUS_CLIENT_SECRET'],
            'username' => $env['FACTUS_USER'], 'password' => $env['FACTUS_PASSWORD']]));
    if ($answer['status'] !== 200 || !isset($answer['json']['access_token'])) {
        throw new RuntimeException('Factus refused the login (HTTP ' . $answer['status'] . ')');
    }
    return $token = (string) $answer['json']['access_token'];
}

// Date dd/mm/yyyy of the previous database to yyyy-mm-dd
function factus_date(string $date): string
{
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $date);
    if ($d === false || DateTimeImmutable::getLastErrors() !== false) {
        throw new RuntimeException('Invalid due date: ' . $date);
    }
    return $d->format('Y-m-d');
}

// Factus body of one normalized payload (see payload.php)
function factus_body(array $payload): array
{
    $doc = $payload['document'];
    $customer = $payload['customer'];
    $credit = $doc['payment_form'] === '1';
    if (!in_array($customer['document_type'], ['11', '12', '13', '21', '22', '31', '41', '42', '47', '48', '50', '91'], true)) {
        throw new RuntimeException('The customer document type is not a DIAN code: ' . $customer['document_type']);
    }
    $legal = $customer['document_type'] === '31';
    $payment = ['payment_form' => $credit ? '2' : '1', 'payment_method_code' => $doc['payment_means'], 'amount' => number_format($payload['totals']['total'], 2, '.', '')];
    if ($credit) {
        $payment['due_date'] = factus_date($doc['due_date']);
    }
    $body = [
        'reference_code' => $doc['prefix'] . '-' . $doc['number'], 'observation' => substr($doc['notes'], 0, 500), 'payment_details' => [$payment],
        'customer' => [
            'identification_document_code' => $customer['document_type'], 'identification' => preg_replace('/\D/', '', $customer['nit']),
            'legal_organization_code' => $legal ? '1' : '2', 'tribute_code' => $customer['tax'] === '01' ? '01' : 'ZZ', 'address' => $customer['address'],
            'email' => $customer['email'], 'phone' => $customer['phone'], 'country_code' => 'CO',
            'municipality_code' => str_pad($customer['state_code'], 2, '0', STR_PAD_LEFT) . str_pad($customer['city_code'], 3, '0', STR_PAD_LEFT),
        ],
        'items' => [],
    ];
    if ($customer['check_digit'] !== '') {
        $body['customer']['dv'] = $customer['check_digit'];
    }
    $body['customer'][$legal ? 'company' : 'names'] = $customer['name'];
    foreach ($payload['lines'] as $line) {
        $body['items'][] = [
            'code_reference' => $line['code'], 'name' => $line['description'] === '' ? $line['code'] : $line['description'],
            'quantity' => number_format($line['quantity'], 2, '.', ''), 'price' => number_format($line['unit_value'], 2, '.', ''),
            'discount_amount' => number_format($line['discount'], 2, '.', ''), 'unit_measure_code' => '94', 'standard_code' => '999',
            'taxes' => [['code' => '01', 'rate' => number_format($line['vat_rate'], 2, '.', '')]],
        ];
    }
    return $body;
}

// Match the Factus range to the local resolution, prefix and invoice number.
function factus_numbering_range(string $base, array $headers, array $payload): array
{
    $resolution = $payload['resolution']['number'];
    $prefix = $payload['document']['prefix'];
    $number = (int) $payload['document']['number'];
    $filters = ['document' => '01', 'resolution_number' => $resolution, 'is_active' => '1'];
    $matches = [];
    $page = 1;
    do {
        $query = http_build_query(['filter' => $filters, 'page' => $page]);
        $answer = connector_http('GET', $base . '/v2/numbering-ranges?' . $query, $headers);
        $data = $answer['json']['data'] ?? null;
        if ($answer['status'] !== 200 || !is_array($data)) {
            throw new RuntimeException('Factus numbering ranges could not be checked (HTTP ' . $answer['status'] . ')');
        }
        foreach ($data as $range) {
            if ((string) ($range['resolution_number'] ?? '') === $resolution && ($range['prefix'] ?? null) === $prefix
                && ($range['is_active'] ?? false) && ($range['deleted_at'] ?? null) === null
                && $number >= (int) ($range['from'] ?? 0) && $number <= (int) ($range['to'] ?? 0)
                && (int) ($range['id'] ?? 0) > 0) {
                $matches[(int) $range['id']] = $range;
            }
        }
        $last_page = (int) ($answer['json']['pagination']['last_page'] ?? 1);
    } while (++$page <= $last_page);

    if (count($matches) !== 1) {
        throw new RuntimeException('Factus needs exactly one active range for resolution ' . $resolution . ' and prefix ' . $prefix);
    }
    return reset($matches);
}

// Send one invoice; returns the normalized result of contract.php
function connector_factus_send(array $payload): array
{
    $env = connectors_env();
    $base = factus_base($env);
    $body = factus_body($payload);
    $doc = $payload['document'];
    if (($payload['resolution']['number'] ?? '') === '' || !ctype_digit($doc['number']) || (int) $doc['number'] < 1) {
        throw new RuntimeException('A local resolution and a valid invoice number are required to send to Factus');
    }
    $headers = ['Authorization: Bearer ' . factus_token($env), 'Accept: application/json'];
    $range = factus_numbering_range($base, $headers, $payload);
    $body['numbering_range_id'] = (int) $range['id'];
    $local_number = $doc['prefix'] . (int) $doc['number'];
    if ((int) ($range['current'] ?? 0) === (int) $doc['number'] && empty($range['is_expired'])) {
        $created = connector_http('POST', $base . '/v2/bills/validate', array_merge($headers, ['Content-Type: application/json']),
            json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (!in_array($created['status'], [200, 201], true)) {
            throw new RuntimeException('Factus answered HTTP ' . $created['status'] . ': ' . substr((string) ($created['json']['message'] ?? $created['text']), 0, 300));
        }
    } else {
        // Recover an accepted invoice when the first response was lost.
        $created = connector_http('GET', $base . '/v2/bills/' . rawurlencode($local_number), $headers);
        if ($created['status'] !== 200) {
            throw new RuntimeException('Factus has no matching invoice to recover and the range cannot issue local invoice ' . $body['reference_code']);
        }
    }
    $data = $created['json']['data'] ?? [];
    $number = (string) ($data['number'] ?? '');
    $cufe = (string) ($data['cufe'] ?? '');
    $errors = $data['errors'] ?? [];
    $validated = ($data['is_validated'] ?? false) === true;
    if (($validated || $cufe !== '') && ($number !== $local_number || ($data['reference_code'] ?? null) !== $body['reference_code']
        || (string) ($data['numbering_range']['resolution_number'] ?? '') !== $payload['resolution']['number'])) {
        throw new RuntimeException('Factus returned invoice ' . ($number === '' ? '(without number)' : $number)
            . ' for local invoice ' . $body['reference_code'] . ' with a mismatched number, reference or resolution. Check Factus before retrying');
    }
    $rejected = !$validated && strpos(json_encode($errors), 'Rechazo') !== false;
    $files = ['xml_base64' => '', 'pdf_base64' => ''];
    if ($validated && $number !== '') {
        foreach (['xml_base64' => ['download-xml', 'xml_base_64_encoded'], 'pdf_base64' => ['download-pdf', 'pdf_base_64_encoded']] as $key => [$route, $field]) {
            $file = connector_http('GET', $base . '/v2/bills/' . rawurlencode($number) . '/' . $route, $headers);
            if ($file['status'] === 200) {
                $files[$key] = (string) ($file['json']['data'][$field] ?? $file['json'][$field] ?? '');
            }
        }
    }
    return ['status' => $validated ? 'validated' : ($rejected ? 'rejected' : 'pending'), 'cufe' => $cufe,
        'xml_base64' => $files['xml_base64'], 'pdf_base64' => $files['pdf_base64'], 'raw_response' => $created['text']];
}
