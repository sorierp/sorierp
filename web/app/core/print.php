<?php
// SORI prints: the sales invoice in three formats (letter, half letter and POS), with the cash register screen.
// It follows the previous program: the Print button asks for the amount received and shows the change when the company uses a cash register,
// marks the invoice as printed (T604Impresa = 'S') and saves an audit line of type 5 (Printed).
// FILE: app/core/print.php
declare(strict_types=1);

require_once __DIR__ . '/../extras/pos/payment_sources.php';

const INVOICE_FORMATS = ['post' => 'POST (tirilla de 80 mm)', 'media' => 'Media carta', 'carta' => 'Carta',
    'especial1' => 'Especial 1 (carta sin columna de IVA)', 'especial2' => 'Especial 2 (carta con firmas)'];

// The invoice with its company, customer, lines and resolution, ready to print. Null if it does not exist.
function invoice_forprint(PDO $bd, string $company_id, string $prefix, string $number): ?array
{
    $codes = bonus_payment_codes_sql();
    $st = $bd->prepare('SELECT f.*, TRIM(p.T616Nombre) AS forma_pago_nombre, TRIM(p2.T616Nombre) AS forma_pago2_nombre, TRIM(v.T625Nombre) AS vendedor_nombre,
            IF(f.T604CodFormaPago IN ' . $codes . ', ' . num_sql('f.T604TotalFormaPago1') . ', 0)
            + IF(f.T604CodFormaPago2 IN ' . $codes . ', ' . num_sql('f.T604TotalFormaPago2') . ', 0) AS bono_pagado
        FROM T604FACTURA f LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago LEFT JOIN T616TIPOFORMAPAGO p2 ON p2.T616Codigo = f.T604CodFormaPago2 LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
        WHERE f.T604CodEmpresa = ? AND f.T604Prefijo = ? AND f.T604NumFactura = ?');
    $st->execute([$company_id, $prefix, $number]);
    $invoice = $st->fetch();
    if (!$invoice) {
        return null;
    }
    $st = $bd->prepare('SELECT * FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $company = $st->fetch() ?: [];
    $st = $bd->prepare('SELECT T12Nit, ' . contact_name('t') . ' AS nombre, TRIM(T12Direccion) AS direccion, TRIM(T12Telefono) AS telefono, TRIM(T12EMail) AS correo FROM T12TERCERO t WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $invoice['T604CodTercero']]);
    $client = $st->fetch() ?: ['T12Nit' => $invoice['T604CodTercero'], 'nombre' => '', 'direccion' => '', 'telefono' => '', 'correo' => ''];
    $st = $bd->prepare("SELECT l.T605CodConcepto AS codigo, l.T605Cantidad AS cantidad, l.T605Valor AS valor, l.T605ValorIVA AS iva, l.T605Descuento AS descuento, l.T605PorcIVA AS tarifa,
            (SELECT TRIM(c.T603Nombre) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = l.T605CodEmpresa AND c.T603Codigo = l.T605CodConcepto ORDER BY c.T603CodTemporada LIMIT 1) AS nombre
        FROM T605FACTURADETALLE l WHERE l.T605CodEmpresa = ? AND l.T605Prefijo = ? AND l.T605NumFactura = ? ORDER BY CAST(l.T605Consecutivo AS UNSIGNED)");
    $st->execute([$company_id, $prefix, $number]);
    $lines = $st->fetchAll();
    // Only a resolution whose range covers the number; if several do, the one valid on the invoice date.
    $start = date_sql('T704FechaIni');
    $end = date_sql('T704FechaFin');
    $issued = date_sql('?');
    $st = $bd->prepare("SELECT T704Resolucion, T704FechaIni, T704FechaFin, T704NumeroIni, T704NumeroFin FROM T704RANGOFACTURA WHERE T704CodEmpresa = ? AND T704CodPrefijo = ?
        AND CAST(T704NumeroIni AS UNSIGNED) <= ? AND CAST(T704NumeroFin AS UNSIGNED) >= ?
        ORDER BY ($issued BETWEEN $start AND $end) DESC, $start DESC LIMIT 1");
    $st->execute([$company_id, $prefix, (int) $number, (int) $number, $invoice['T604Fecha']]);
    $resolution = $st->fetch() ?: null;
    return ['factura' => $invoice, 'empresa' => $company, 'cliente' => $client, 'lineas' => $lines, 'resolucion' => $resolution,
        'pagos_pos' => pos_payments($bd, $prefix, $number, $company_id),
        'propina_pos' => pos_tip_of($bd, $prefix, $number, $company_id)];
}

// Number, validity and range of a numbering resolution, as invoices and POS receipts print it
function invoice_resolution_text(array $resolution): string
{
    $end = trim((string) $resolution['T704FechaFin']);
    return 'Resolución N. ' . trim((string) $resolution['T704Resolucion']) . ' de Fecha: ' . trim((string) $resolution['T704FechaIni'])
        . ($end !== '' ? ', vigente hasta ' . $end : '') . '. Numeración del ' . trim((string) $resolution['T704NumeroIni'])
        . ' al ' . trim((string) $resolution['T704NumeroFin']);
}

// Cash received and change already registered during a POS sale.
function invoice_pos_cash(array $data): ?array
{
    foreach ($data['pagos_pos'] ?? [] as $payment) {
        if ($payment['Fuente'] === 'contado' || (float) $payment['Recibido'] > 0) {
            return ['received' => (float) $payment['Recibido'], 'change' => (float) $payment['Cambio']];
        }
    }
    return null;
}

// Keep the line table and append the invoice identification and payment summary.
function invoice_excel_rows(array $data, ?float $received): array
{
    $f = $data['factura'];
    $rows = array_map(static fn($l): array => [trim((string) $l['codigo']), (string) $l['nombre'], (float) $l['cantidad'], (float) $l['valor'],
        (float) $l['tarifa'], (float) $l['cantidad'] * (float) $l['valor'] + (float) $l['iva'] - (float) $l['descuento']], $data['lineas']);
    $rows[] = [];
    $rows[] = ['Factura', trim((string) $f['T604Prefijo']) . '-' . trim((string) $f['T604NumFactura'])];
    $rows[] = ['Estado', ($f['T604Cancelado'] ?? 'N') === 'S' ? 'ANULADA' : 'Activa'];
    $rows[] = ['Fecha', trim((string) $f['T604Fecha'])];
    $rows[] = ['Empresa', trim((string) ($data['empresa']['T10Nombre'] ?? ''))];
    $rows[] = ['NIT empresa', trim((string) ($data['empresa']['T10Nit'] ?? ''))];
    $rows[] = ['Cliente', trim((string) $data['cliente']['nombre'])];
    $rows[] = ['NIT / CC', trim((string) $data['cliente']['T12Nit'])];
    $rows[] = ['Moneda', trim((string) $f['T604Moneda'])];
    if (!empty($data['pagos_pos'])) {
        $rows[] = ['Formas de pago', 'POS'];
        foreach ($data['pagos_pos'] as $payment) {
            $rows[] = ['', POS_LABELS[$payment['Fuente']] ?? $payment['Fuente'], '', '', '', (float) $payment['Valor']];
        }
    } else {
        $rows[] = ['Forma de pago', trim((string) $f['forma_pago_nombre'])];
    }
    if (empty($data['pagos_pos']) && (float) $f['T604TotalFormaPago2'] > 0 && trim((string) $f['T604CodFormaPago2']) !== '') {
        $rows[] = ['', trim((string) $f['forma_pago_nombre']), '', '', '', (float) $f['T604TotalFormaPago1']];
        $rows[] = ['', trim((string) $f['forma_pago2_nombre']) ?: trim((string) $f['T604CodFormaPago2']), '', '', '', (float) $f['T604TotalFormaPago2']];
    }
    $rows[] = ['', 'Subtotal', '', '', '', array_sum(array_map(static fn($l): float => (float) $l['cantidad'] * (float) $l['valor'], $data['lineas']))];
    foreach (['T604TotalDescuento' => 'Descuentos', 'T604TotalIVA' => 'IVA', 'T604Retencion' => 'Retención en la fuente',
              'T604ReteIVA' => 'Retención de IVA', 'T604ReteICA' => 'Retención de ICA', 'T604Total' => 'Total', 'bono_pagado' => 'Bono aplicado'] as $field => $label) {
        $amount = (float) $f[$field];
        if ($amount != 0.0 || in_array($field, ['T604TotalIVA', 'T604Total'], true)) {
            $rows[] = ['', $label, '', '', '', $amount];
        }
    }
    $due = invoice_due($f);
    if ($due < (float) $f['T604Total']) {
        $rows[] = ['', 'A pagar', '', '', '', $due];
    }
    $tip = $data['propina_pos'] ?? null;
    if ($tip && (float) $tip['Valor'] > 0) {
        $rows[] = ['', 'Propina voluntaria (' . (POS_LABELS[$tip['Fuente']] ?? $tip['Fuente']) . ')', '', '', '', (float) $tip['Valor']];
        $rows[] = ['', 'A pagar con propina', '', '', '', round($due + (float) $tip['Valor'], 2)];
    }
    $cash = invoice_pos_cash($data);
    if ($cash !== null) {
        $rows[] = ['', 'Recibido en efectivo', '', '', '', $cash['received']];
        $rows[] = ['', 'Cambio', '', '', '', $cash['change']];
    } elseif (empty($data['pagos_pos']) && $received !== null) {
        $rows[] = ['', 'Recibido', '', '', '', $received];
        $change = invoice_change($due, $received);
        if ($change !== null) {
            $rows[] = ['', 'Cambio', '', '', '', $change];
        }
    }
    return $rows;
}

// Spanish cardinal for a nonnegative amount before a masculine noun, such as peso.
function invoice_integer_words(int $value): string
{
    $small = [
        'cero', 'un', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve',
        'diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve',
        'veinte', 'veintiún', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete', 'veintiocho', 'veintinueve',
    ];
    if ($value < 30) {
        return $small[$value];
    }
    if ($value < 100) {
        $tens = [3 => 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta', 'ochenta', 'noventa'];
        $units = $value % 10;
        return $tens[intdiv($value, 10)] . ($units ? ' y ' . $small[$units] : '');
    }
    if ($value < 1000) {
        if ($value === 100) {
            return 'cien';
        }
        $hundreds = [1 => 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos', 'seiscientos', 'setecientos', 'ochocientos', 'novecientos'];
        $rest = $value % 100;
        return $hundreds[intdiv($value, 100)] . ($rest ? ' ' . invoice_integer_words($rest) : '');
    }
    foreach ([1000000000000 => ['un billón', 'billones'], 1000000 => ['un millón', 'millones']] as $scale => [$singular, $plural]) {
        if ($value >= $scale) {
            $group = intdiv($value, $scale);
            $rest = $value % $scale;
            $prefix = $group === 1 ? $singular : invoice_integer_words($group) . ' ' . $plural;
            return $prefix . ($rest ? ' ' . invoice_integer_words($rest) : '');
        }
    }
    $group = intdiv($value, 1000);
    $rest = $value % 1000;
    $prefix = $group === 1 ? 'mil' : invoice_integer_words($group) . ' mil';
    return $prefix . ($rest ? ' ' . invoice_integer_words($rest) : '');
}

// The print template displays the total rounded to whole units.
function invoice_total_words(float $total, string $currency): string
{
    $in_cents = (int) round($total * 100);
    $value = intdiv(abs($in_cents), 100);
    $cents = abs($in_cents) % 100;
    $words = ($in_cents < 0 ? 'menos ' : '') . invoice_integer_words($value);
    $tail = $cents === 0 ? '' : ' con ' . invoice_integer_words($cents) . ($cents === 1 ? ' centavo' : ' centavos');
    $currency = strtoupper(trim($currency));
    if ($currency !== '' && $currency !== 'COP') {
        return $words . $tail . ' (' . $currency . ')';
    }
    if ($value === 1) {
        return $words . ' peso' . $tail;
    }
    return $words . ($value >= 1000000 && $value % 1000000 === 0 ? ' de pesos' : ' pesos') . $tail;
}

// What the customer hands over: the total less the amounts withheld and the part paid with a bonus
function invoice_due(array $invoice): float
{
    return round((float) $invoice['T604Total'] - (float) $invoice['T604Retencion'] - (float) $invoice['T604ReteIVA'] - (float) $invoice['T604ReteICA'] - (float) $invoice['bono_pagado'], 2);
}

// Change of a sale: amount received minus the amount due, or null if the amount is short or was not typed
function invoice_change(float $total, ?float $received): ?float
{
    return $received !== null && $received + 0.00001 >= $total ? round($received - $total, 2) : null;
}

// Mark the invoice as printed and leave the audit line. Only the first time and only if active.
function invoice_markprinted(PDO $bd, string $user, array $invoice): void
{
    if (($invoice['T604Cancelado'] ?? 'N') === 'S' || ($invoice['T604Impresa'] ?? 'N') === 'S') {
        return;
    }
    $st = $bd->prepare("UPDATE T604FACTURA SET T604Impresa = 'S' WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? AND COALESCE(T604Impresa, 'N') <> 'S'");
    $st->execute([$invoice['T604CodEmpresa'], $invoice['T604Prefijo'], $invoice['T604NumFactura']]);
    if ($st->rowCount() === 0) {
        return;
    }
    audit($bd, $user, 'FACTURA ' . $invoice['T604Prefijo'] . '-' . $invoice['T604NumFactura'], '5');
}
