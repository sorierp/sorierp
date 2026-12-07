<?php
// Send a saved invoice through the selected provider and keep its CUFE. The only entry point the web code calls.
// FILE: connectors/send.php
declare(strict_types=1);

// Provider selected in connectors.env; empty when electronic invoicing is off or the file cannot be read
function connector_enabled(): bool
{
    try {
        return connector_name() !== '';
    } catch (Throwable $ex) {
        return false;
    }
}

function connector_error_prefix(string $company, string $prefix, string $number): string
{
    return 'FACTURA ELECTRONICA ERROR ' . implode('/', array_map('rawurlencode', [$company, $prefix, $number])) . ' ';
}

function connector_invoice_error(PDO $bd, string $company, string $prefix, string $number): ?string
{
    $key = connector_error_prefix($company, $prefix, $number);
    $st = $bd->prepare('SELECT Detalle FROM CAUDITORIA WHERE INSTR(Detalle, ?) = 1 ORDER BY Detalle DESC LIMIT 1');
    $st->execute([$key]);
    $detail = $st->fetchColumn();
    return $detail === false ? null : explode(' ', substr($detail, strlen($key)), 2)[1] ?? null;
}

function connector_log_invoice_error(PDO $bd, string $user, string $company, string $prefix, string $number, string $message): array
{
    try {
        $st = $bd->prepare("SELECT 1 FROM T604FACTURA
            WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?
                AND COALESCE(TRIM(T604CUFE), '') = '' AND COALESCE(TRIM(T604Cancelado), '') <> 'S'
                AND COALESCE(TRIM(T604Digita), '') <> 'AGIL'");
        $st->execute([$company, $prefix, $number]);
        if ($st->fetchColumn() !== false) {
            audit($bd, substr($user, 0, 20),
                connector_error_prefix($company, $prefix, $number) . sprintf('%020.6F', microtime(true)) . ' ' . $message);
        }
    } catch (Throwable $ex) {
        error_log('sori: could not save electronic invoice error: ' . $ex->getMessage());
        return ['error' => $message . ' No se pudo guardar el motivo del fallo.'];
    }
    return ['error' => $message];
}

// Returns ['aviso' => text] or ['error' => text]; input holds the invoice keys k1 (prefix) and k2 (number)
function connector_invoice_send(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $doc_prefix = field($input['k1'] ?? '');
    $num = field($input['k2'] ?? '');
    try {
        $payload = connector_payload($bd, $company_id, $doc_prefix, $num);
    } catch (Throwable $ex) {
        error_log('sori: could not prepare electronic invoice: ' . $ex->getMessage());
        $reason = $ex->getMessage();
        $message = preg_match('/^Missing data: [a-z_., ]+$/D', $reason)
            ? 'Faltan datos para enviar la factura electrónica: ' . substr($reason, strlen('Missing data: '))
            : 'No se pudo preparar la factura electrónica. Revise los datos y el estado de la factura.';
        return connector_log_invoice_error($bd, $typed_by, $company_id, $doc_prefix, $num, $message);
    }
    try {
        $result = connector_send($payload);
    } catch (Throwable $ex) {
        error_log('sori: electronic invoice not sent: ' . $ex->getMessage());
        $message = 'No se pudo completar el envío electrónico. Revise la conexión y la configuración del proveedor.';
        return connector_log_invoice_error($bd, $typed_by, $company_id, $doc_prefix, $num, $message);
    }
    if ($result['status'] === 'rejected' || $result['cufe'] === '') {
        error_log('sori: electronic invoice rejected: ' . substr($result['raw_response'], 0, 1000));
        $message = $result['status'] === 'rejected'
            ? 'El proveedor rechazó la factura. Revise los datos de la factura y del cliente.'
            : 'El proveedor respondió sin CUFE. Revise el estado de la factura con el proveedor antes de reintentar.';
        return connector_log_invoice_error($bd, $typed_by, $company_id, $doc_prefix, $num, $message);
    }
    $st = $bd->prepare("UPDATE T604FACTURA SET T604CUFE = ? WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? AND T604Cancelado <> 'S'");
    $st->execute([$result['cufe'], $company_id, $doc_prefix, $num]);
    audit($bd, substr($typed_by, 0, 20), 'FACTURA ELECTRONICA ' . $doc_prefix . '-' . $num);
    return ['aviso' => $result['status'] === 'validated'
        ? 'La factura electrónica fue validada por la DIAN. CUFE: ' . $result['cufe']
        : 'La factura electrónica fue enviada y está pendiente de validación. CUFE: ' . $result['cufe']];
}
