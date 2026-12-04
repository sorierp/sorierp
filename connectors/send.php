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

// Returns ['aviso' => text] or ['error' => text]; input holds the invoice keys k1 (prefix) and k2 (number)
function connector_invoice_send(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $doc_prefix = field($input['k1'] ?? '');
    $num = field($input['k2'] ?? '');
    try {
        $result = connector_send(connector_payload($bd, $company_id, $doc_prefix, $num));
    } catch (Throwable $ex) {
        error_log('sori: electronic invoice not sent: ' . $ex->getMessage());
        return ['error' => 'No se pudo enviar la factura electrónica: ' . $ex->getMessage()];
    }
    if ($result['status'] === 'rejected' || $result['cufe'] === '') {
        error_log('sori: electronic invoice rejected: ' . substr($result['raw_response'], 0, 1000));
        return ['error' => 'El proveedor no aceptó la factura (' . $result['status'] . '). Revise los datos de la factura y del cliente.'];
    }
    $st = $bd->prepare("UPDATE T604FACTURA SET T604CUFE = ? WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? AND T604Cancelado <> 'S'");
    $st->execute([$result['cufe'], $company_id, $doc_prefix, $num]);
    audit($bd, substr($typed_by, 0, 20), 'FACTURA ELECTRONICA ' . $doc_prefix . '-' . $num);
    return ['aviso' => $result['status'] === 'validated'
        ? 'La factura electrónica fue validada por la DIAN. CUFE: ' . $result['cufe']
        : 'La factura electrónica fue enviada y está pendiente de validación. CUFE: ' . $result['cufe']];
}
