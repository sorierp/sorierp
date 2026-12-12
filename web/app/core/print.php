<?php
// SORI prints: the sales invoice in three formats (letter, half letter and POS), with the cash register screen.
// It follows the previous program: the Print button asks for the amount received and shows the change when the company uses a cash register,
// marks the invoice as printed (T604Impresa = 'S') and saves an audit line of type 5 (Printed).
// FILE: app/core/print.php
declare(strict_types=1);

const INVOICE_FORMATS = ['post' => 'POST (tirilla de 80 mm)', 'media' => 'Media carta', 'carta' => 'Carta',
    'especial1' => 'Especial 1 (carta sin columna de IVA)', 'especial2' => 'Especial 2 (carta con firmas)'];

// The invoice with its company, customer, lines and resolution, ready to print. Null if it does not exist.
function invoice_forprint(PDO $bd, string $company_id, string $prefix, string $number): ?array
{
    $codes = bonus_payment_codes_sql();
    $st = $bd->prepare('SELECT f.*, TRIM(p.T616Nombre) AS forma_pago_nombre, TRIM(v.T625Nombre) AS vendedor_nombre,
            IF(f.T604CodFormaPago IN ' . $codes . ', ' . num_sql('f.T604TotalFormaPago1') . ', 0)
            + IF(f.T604CodFormaPago2 IN ' . $codes . ', ' . num_sql('f.T604TotalFormaPago2') . ', 0) AS bono_pagado
        FROM T604FACTURA f LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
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
    // Prefix resolution: the one that contains the number; if none, the most recent
    $st = $bd->prepare('SELECT T704Resolucion, T704FechaIni, T704FechaFin, T704NumeroIni, T704NumeroFin FROM T704RANGOFACTURA WHERE T704CodEmpresa = ? AND T704CodPrefijo = ?
        ORDER BY (CAST(T704NumeroIni AS UNSIGNED) <= ? AND CAST(T704NumeroFin AS UNSIGNED) >= ?) DESC, ' . date_sql('T704FechaIni') . ' DESC LIMIT 1');
    $st->execute([$company_id, $prefix, (int) $number, (int) $number]);
    $resolution = $st->fetch() ?: null;
    return ['factura' => $invoice, 'empresa' => $company, 'cliente' => $client, 'lineas' => $lines, 'resolucion' => $resolution];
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
    audit($bd, substr($user, 0, 20), 'FACTURA ' . $invoice['T604Prefijo'] . '-' . $invoice['T604NumFactura'], '5');
}
