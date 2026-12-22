<?php
// Bring Your Own Provider: one contract for every electronic invoicing provider.
// SORI computes taxes and totals and builds one normalized payload; a connector only translates it and returns a normalized result.
// FILE: connectors/contract.php
declare(strict_types=1);

const CONNECTORS_ENVFILE = '/etc/sori/connectors.env';
// Exception code of a sent invoice whose answer never arrived: the provider may have it
const CONNECTOR_UNCONFIRMED = 1;
// Exception code of an invoice the provider did not accept: the message is its reason, shown to the user
const CONNECTOR_REFUSED = 2;

// The reasons of a provider answer as one short line
function connector_reasons(mixed $reasons): string
{
    $texts = [];
    if (is_array($reasons)) {
        array_walk_recursive($reasons, static function ($text) use (&$texts): void {
            if (is_string($text) && trim($text) !== '') {
                $texts[] = trim($text);
            }
        });
    }
    return mb_substr(implode(' · ', array_unique($texts)), 0, 300);
}

// Read connectors.env (PROVIDER=factus plus the keys of that provider; facture and comfiar are pending). Any malformed line aborts.
function connectors_env(): array
{
    static $environment = null;
    if ($environment !== null) {
        return $environment;
    }
    $lines = @file(getenv('SORI_CONNECTORS') ?: CONNECTORS_ENVFILE, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException('Cannot read connectors.env');
    }
    $environment = [];
    foreach ($lines as $line) {
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m) || $m[2] !== trim($m[2], " \t\"'")) {
            throw new RuntimeException('Malformed line in connectors.env');
        }
        $environment[$m[1]] = $m[2];
    }
    return $environment;
}

// One HTTPS call for a connector: returns the status code and the decoded JSON body. Network failures throw.
function connector_http(string $method, string $url, array $headers, ?string $body = null): array
{
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '',
        'ignore_errors' => true, 'timeout' => 30]]);
    $text = @file_get_contents($url, false, $context);
    if ($text === false || !isset($http_response_header[0]) || !preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0], $m)) {
        throw new RuntimeException('The provider did not answer');
    }
    $json = json_decode($text, true);
    return ['status' => (int) $m[1], 'json' => is_array($json) ? $json : [], 'text' => $text];
}

// Selected provider; empty means electronic invoicing is off
function connector_name(): string
{
    return connectors_env()['PROVIDER'] ?? '';
}

// Load the file of the selected provider and return its name
function connector_load(): string
{
    $name = connector_name();
    if ($name === '') {
        throw new RuntimeException('Electronic invoicing is not enabled');
    }
    if (!preg_match('/^[a-z]+$/', $name) || !is_file(__DIR__ . '/' . $name . '.php')) {
        throw new RuntimeException('Unknown electronic invoicing provider: ' . $name);
    }
    require_once __DIR__ . '/' . $name . '.php';
    return $name;
}

// Does the provider have this invoice? Each provider file defines connector_<name>_issued(string $prefix, string $number): bool
function connector_issued(string $prefix, string $number): bool
{
    return ('connector_' . connector_load() . '_issued')($prefix, $number);
}

// Send one invoice payload through the selected provider; each provider file defines connector_<name>_send(array $payload): array
function connector_send(array $payload): array
{
    $name = connector_load();
    $result = ('connector_' . $name . '_send')($payload);
    foreach (['status', 'cufe', 'xml_base64', 'pdf_base64', 'raw_response'] as $key) {
        if (!array_key_exists($key, $result)) {
            throw new RuntimeException('Provider ' . $name . ' returned no ' . $key);
        }
    }
    return $result;
}

// Mail Worker settings from connectors.env (MAIL_URL, MAIL_KEY); null when sending by email is not set up.
// Plain http is accepted only for the local machine.
function connector_mail_config(): ?array
{
    try {
        $environment = connectors_env();
    } catch (RuntimeException) {
        return null;
    }
    $url = $environment['MAIL_URL'] ?? '';
    $key = $environment['MAIL_KEY'] ?? '';
    return preg_match('#^(https://|http://(127\.0\.0\.1|localhost)[:/])#', $url) && $key !== '' ? ['url' => $url, 'key' => $key] : null;
}
