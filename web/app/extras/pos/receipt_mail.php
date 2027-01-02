<?php
// POS sale receipt as an HTML email body: inline styles and tables only, no external files.
// The logo is referenced as cid:logo-tirilla; the component that sends the email attaches it with that id.
// FILE: app/extras/pos/receipt_mail.php

const POS_MAIL_LOGO_CID = 'logo-tirilla';

// $data comes from invoice_forprint(), $payments from pos_payments(). $pos_customer is the POS default customer id.
function pos_receipt_mail_html(array $data, array $payments, bool $with_logo, string $pos_customer, ?array $tip = null): string
{
    $n = static fn($v): float => (float) (trim((string) $v) === '' ? 0 : $v);
    $money = static fn(float $v): string => num_format($v, 2);
    $cell = 'padding:2px 0;font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#000;';
    // Tables do not inherit the font in many email clients, so every cell carries it
    $row = static fn(string $left, string $right, string $extra = '') => '<tr><td style="' . $cell . $extra . '">' . e($left)
        . '</td><td align="right" style="' . $cell . $extra . 'white-space:nowrap;">' . e($right) . '</td></tr>';
    $line = static fn(string $text, string $style = '') => '<p style="margin:2px 0;' . $style . '">' . e($text) . '</p>';

    $company = $data['empresa'];
    $invoice = $data['factura'];
    $total = $n($invoice['T604Total']);
    $center = 'text-align:center;';

    $html = '<div style="max-width:420px;margin:0 auto;padding:12px;background:#fff;' . $cell . '">';
    if ($with_logo) {
        $html .= '<p style="' . $center . 'margin:0 0 6px;"><img src="cid:' . POS_MAIL_LOGO_CID . '" alt="" style="max-width:100%;max-height:90px;"></p>';
    }
    $html .= '<p style="' . $center . 'margin:0;font-size:17px;font-weight:bold;">' . e(trim((string) ($company['T10Nombre'] ?? ''))) . '</p>';
    $html .= $line('NIT ' . trim((string) ($company['T10Nit'] ?? '')), $center);
    foreach (['T10Direccion', 'T10Telefono'] as $company_field) {
        if (trim((string) ($company[$company_field] ?? '')) !== '') {
            $html .= $line(trim((string) $company[$company_field]), $center);
        }
    }
    if ($data['resolucion']) {
        $html .= $line(invoice_resolution_text($data['resolucion']), $center);
    }
    $html .= '<p style="' . $center . 'margin:10px 0 2px;font-weight:bold;">' . e('Venta POS ' . trim((string) $invoice['T604Prefijo']) . '-' . trim((string) $invoice['T604NumFactura'])) . '</p>';
    $html .= $line(trim((string) $invoice['T604Fecha']) . ' ' . trim((string) $invoice['T604HoraIni']), $center);
    if (trim((string) $data['cliente']['T12Nit']) !== trim($pos_customer)) {
        $html .= $line('Cliente: ' . $data['cliente']['nombre'] . ' · ' . trim((string) $data['cliente']['T12Nit']), $center);
    }

    $html .= '<table width="100%" cellspacing="0" cellpadding="0" style="margin-top:8px;border-top:1px solid #999;border-collapse:collapse;">';
    foreach ($data['lineas'] as $l) {
        $line_total = $n($l['cantidad']) * $n($l['valor']) + $n($l['iva']) - $n($l['descuento']);
        $html .= '<tr><td colspan="2" style="' . $cell . 'padding-top:4px;">' . e(trim((string) $l['codigo']) . ' ' . $l['nombre']) . '</td></tr>';
        $html .= $row(num_format($n($l['cantidad']), 2) . ' x ' . $money($n($l['valor']) * (1 + $n($l['tarifa']) / 100)), $money($line_total), 'border-bottom:1px solid #ddd;');
        if ($n($l['descuento']) > 0) {
            $html .= $row('Descuento incluido', $money(discount_with_vat($n($l['cantidad']), $n($l['valor']), $n($l['tarifa']), $n($l['iva']), $n($l['descuento']))));
        }
    }
    $html .= $row('IVA', $money($n($invoice['T604TotalIVA'])), 'padding-top:6px;');
    $html .= $row('Total', $money($total), 'font-size:15px;font-weight:bold;');
    $html .= '</table>';
    $html .= $line('Son: ' . invoice_total_words($total, (string) ($invoice['T604Moneda'] ?? '')), 'margin-top:6px;');
    if (trim((string) ($invoice['T604CUFE'] ?? '')) !== '') {
        $html .= $line('CUFE: ' . trim((string) $invoice['T604CUFE']), 'word-break:break-all;');
    }
    if (!empty($tip)) {
        $html .= '<table width="100%" cellspacing="0" cellpadding="0">' . $row('Propina voluntaria (' . (POS_LABELS[$tip['Fuente']] ?? $tip['Fuente']) . ')', $money($n($tip['Valor'])))
            . $row('Total a pagar', $money($total + $n($tip['Valor'])), 'font-weight:bold;') . '</table>';
    }

    $html .= '<p style="margin:10px 0 2px;font-weight:bold;">' . e('Fuente de pago') . '</p><table width="100%" cellspacing="0" cellpadding="0">';
    foreach ($payments as $p) {
        $html .= $row(POS_LABELS[$p['Fuente']] ?? $p['Fuente'], $money($n($p['Valor'])));
        if ($p['Fuente'] === 'contado' || $n($p['Recibido']) > 0) {
            $html .= $row('Recibido en efectivo', $money($n($p['Recibido']))) . $row('Cambio', $money($n($p['Cambio'])));
        }
    }
    $html .= '</table>';
    if (($payments[0]['Fuente'] ?? '') === 'credito') {
        $html .= $line('Vence: ' . trim((string) $invoice['T604FechaVence']));
    }
    $footers = array_filter([trim((string) ($company['T10ObservacionFact1'] ?? '')), trim((string) ($company['T10ObservacionFact2'] ?? ''))]);
    foreach ($footers ?: ['Gracias por su compra'] as $footer_text) {
        $html .= $line($footer_text, $center . 'margin-top:12px;');
    }
    $html .= '</div>';
    return $html;
}
