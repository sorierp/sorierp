<?php
// Payment reminder: the overdue credit invoices of a customer, sent by email through the mail Worker.
// FILE: app/accounting/reminder.php
declare(strict_types=1);

require_once __DIR__ . '/../../connectors/contract.php';

// Overdue balance per invoice, as the receivables aging report counts it
function reminder_overdue(PDO $bd, string $nit): array
{
    $due = date_sql('f.T604FechaVence');
    $balance = '(' . num_sql('f.T604Total') . ' - ' . num_sql('f.T604ValorPagado') . ' - ' . returned_sql('f') . ')';
    $st = $bd->prepare("SELECT CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura) AS factura, f.T604Fecha AS fecha, f.T604FechaVence AS vence,
            DATEDIFF(?, $due) AS dias, $balance AS saldo
        FROM T604FACTURA f JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
        WHERE f.T604CodEmpresa = ? AND f.T604CodTercero = ? AND COALESCE(f.T604Cancelado, 'N') <> 'S'
        HAVING dias > 0 AND saldo > 0.004 ORDER BY dias DESC, factura");
    $st->execute([date('Y-m-d'), company_code($bd), $nit]);
    return $st->fetchAll();
}

function reminder_customer(PDO $bd, string $nit): array
{
    $st = $bd->prepare('SELECT ' . contact_name('t') . ' AS nombre, TRIM(t.T12EMail) AS correo FROM T12TERCERO t WHERE t.T12CodEmpresa = ? AND t.T12Nit = ? LIMIT 1');
    $st->execute([company_code($bd), $nit]);
    return $st->fetch() ?: ['nombre' => $nit, 'correo' => ''];
}

// Email body: inline styles and a table only, no external files
function reminder_html(array $company, string $customer, array $rows): string
{
    $cell = 'padding:4px 8px;border-bottom:1px solid #ccc;font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#000;';
    $line = static fn(string $text) => '<p style="margin:6px 0;font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#000;">' . e($text) . '</p>';
    $row = static function (array $values, string $extra = '') use ($cell): string {
        $html = '<tr>';
        foreach ($values as $i => $value) {
            $html .= '<td' . ($i === 4 ? ' align="right"' : '') . ' style="' . $cell . $extra . '">' . e($value) . '</td>';
        }
        return $html . '</tr>';
    };
    $name = trim((string) ($company['T10Nombre'] ?? ''));
    $html = '<div style="max-width:560px;margin:0 auto;padding:12px;background:#fff;">' . $line('Señor(a) ' . $customer . ':')
        . $line('Le recordamos que las siguientes facturas están vencidas.')
        . '<table width="100%" cellspacing="0" cellpadding="0">' . $row(['Factura', 'Fecha', 'Vence', 'Días vencida', 'Saldo'], 'font-weight:bold;');
    foreach ($rows as $r) {
        $html .= $row([(string) $r['factura'], trim((string) $r['fecha']), trim((string) $r['vence']), (string) $r['dias'], num_format((float) $r['saldo'], 2)]);
    }
    $html .= $row(['Total vencido', '', '', '', num_format(array_sum(array_column($rows, 'saldo')), 2)], 'font-weight:bold;') . '</table>'
        . $line('Si ya realizó el pago, por favor omita este mensaje.') . $line($name);
    foreach (['T10Nit' => 'NIT ', 'T10Telefono' => 'Teléfono '] as $column => $label) {
        if (trim((string) ($company[$column] ?? '')) !== '') {
            $html .= $line($label . trim((string) $company[$column]));
        }
    }
    return $html . '</div>';
}

// Returns an error message or null
function reminder_send(PDO $bd, array $mail, string $nit, string $to): ?string
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || strlen($to) > 100) {
        return 'Escriba un correo válido.';
    }
    $rows = reminder_overdue($bd, $nit);
    if (!$rows) {
        return 'El cliente no tiene facturas vencidas.';
    }
    $st = $bd->prepare('SELECT T10Nombre, T10Nit, T10Telefono FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([company_code($bd)]);
    $company = $st->fetch() ?: [];
    $company_name = trim((string) ($company['T10Nombre'] ?? ''));
    $body = ['para' => $to, 'asunto' => mb_substr('Recordatorio de pago' . ($company_name !== '' ? ' · ' . $company_name : ''), 0, 150),
        'html' => reminder_html($company, reminder_customer($bd, $nit)['nombre'], $rows)];
    try {
        $answer = connector_http('POST', $mail['url'], ['Content-Type: application/json', 'X-Sori-Key: ' . $mail['key']], json_encode($body, JSON_UNESCAPED_UNICODE));
    } catch (RuntimeException) {
        return 'No se pudo conectar con el servicio de correo.';
    }
    return $answer['status'] === 200 ? null : 'El servicio de correo rechazó el envío (' . $answer['status'] . ').';
}
