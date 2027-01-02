<?php
// SORI writes: who can write, form queries, the shared check of quotes and invoices, and saving quotes.
// The tables of the previous program are written as they are, with their text formats:
// numbers with a dot and no thousands separator, dates dd/mm/yyyy, empty = a space.
// FILE: app/core/write.php
declare(strict_types=1);

// Largest amount of money in a field or a document
const MONEY_MAX = 999999999999.99;
const MONEY_LIMIT = '999.999.999.999,99';

// Length in characters of a UTF-8 text, without the mbstring extension. Invalid UTF-8 counts as too long.
function text_len(string $s): int
{
    $n = preg_match_all('/./su', $s);
    return $n === false ? PHP_INT_MAX : $n;
}

// The first $n characters of a UTF-8 text, without the mbstring extension
function text_cut(string $s, int $n): string
{
    return preg_match('/^.{0,' . $n . '}/su', $s, $m) === 1 ? $m[0] : '';
}

// A form value as text without extra spaces. Anything that is not a simple value counts as empty.
function field(mixed $v): string
{
    return is_scalar($v) ? trim(str_replace("\0", '', (string) $v)) : '';
}

// Number as the previous database stores it: 4950000, 48275.86, 301724.1379
// Put an account the plan does not list into it, so reports show its name. It takes the flags of an account of its family
// and the name of its parent, plus the suffix. False when the family has no account to copy.
function account_ensure(PDO $bd, string $company, string $year, string $code, string $suffix = ''): bool
{
    $listed = $bd->prepare('SELECT COUNT(*) FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ?');
    $listed->execute([$company, $year, $code]);
    if ((int) $listed->fetchColumn()) {
        return true;
    }
    foreach ([6, 4] as $length) {
        $parent = substr($code, 0, $length);
        $st = $bd->prepare('SELECT * FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta LIKE ? AND LENGTH(T100CodCta) > ? ORDER BY LENGTH(T100CodCta) = ? DESC, LENGTH(T100CodCta) DESC, T100CodCta LIMIT 1');
        $st->execute([$company, $year, $parent . '%', $length, strlen($code)]);
        $account = $st->fetch();
        if (!$account) {
            continue;
        }
        $name = $bd->prepare('SELECT T100Nombre FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ?');
        $name->execute([$company, $year, $parent]);
        $account['T100Nombre'] = trim(trim((string) ($name->fetchColumn() ?: $account['T100Nombre'])) . ' ' . $suffix);
        $account['T100CodCta'] = $code;
        $account['T100Movimiento'] = 'S';
        // Budget and the other codes belong to the copied account only
        foreach (['T100Presupuesto' => '0', 'T100CodAlterno' => ' ', 'T100NombreNIIF' => ' ', 'T100CodigoNIIF' => ' ', 'T100Nit' => ' '] as $column => $blank) {
            $account[$column] = $blank;
        }
        $bd->prepare('INSERT IGNORE INTO T100CUENTA (`' . implode('`, `', array_keys($account)) . '`) VALUES (' . implode(', ', array_fill(0, count($account), '?')) . ')')
            ->execute(array_values($account));
        return true;
    }
    return false;
}

// Where a tax rate is booked in a setup row: [slot 1 to 4, tax account], or null. A rate the row does not have (5% in
// the sample setup) takes the income, inventory and cost accounts of its highest rate and its own tax account beside it.
function vat_slot(PDO $bd, string $company, string $year, array $row, float $rate): ?array
{
    $top = null;
    for ($k = 1; $k <= 4; $k++) {
        if (trim((string) $row["T620Cuenta$k"]) === '') {
            continue;
        }
        $configured = (float) $row["T620PorcIVA$k"];
        if (abs($configured - $rate) < 0.01) {
            return [$k, trim((string) $row["T620CuentaImp$k"])];
        }
        if (trim((string) $row["T620CuentaImp$k"]) !== '' && ($top === null || $configured > (float) $row["T620PorcIVA$top"])) {
            $top = $k;
        }
    }
    if ($top === null || $rate < 1 || $rate > 99 || floor($rate) !== $rate) {
        return null;
    }
    $parent = substr(trim((string) $row["T620CuentaImp$top"]), 0, 6);
    $code = $parent . sprintf('%02d', $rate);
    if (!account_ensure($bd, $company, $year, $code, (int) $rate . '%')) {
        return null;
    }
    return [$top, $code];
}

function num_legacy(float $n, int $decimals): string
{
    $s = number_format($n, $decimals, '.', '');
    // Money columns hold 15 characters: spare decimals give way to the whole digits, and a longer number is not saved.
    // Documents are limited to MONEY_MAX by their own checks; running totals may pass it.
    $whole = strlen(explode('.', ltrim($s, '-'))[0]) + (int) str_starts_with($s, '-');
    if ($whole > 15) {
        throw new DocError('Un importe acumulado no cabe en la base de datos.');
    }
    if (strlen($s) > 15) {
        $s = number_format($n, max(0, 14 - $whole), '.', '');
    }
    if (str_contains($s, '.')) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    if (!is_finite($n) || strlen($s) > 15) {
        throw new DocError('Un importe acumulado no cabe en la base de datos.');
    }
    return $s === '-0' || $s === '' ? '0' : $s;
}

// A text column of the previous program that may hold a number, an empty value or a space, as a number
function num_sql(string $col): string
{
    return "CAST(COALESCE(NULLIF(TRIM($col), ''), '0') AS DECIMAL(20,4))";
}

// Withholdings recorded on the receipt, separate from cash and from invoice withholdings.
function receipt_withheld_sql(string $alias): string
{
    return '(CASE WHEN ' . num_sql("$alias.T626Valor") . ' > 0 THEN '
        . num_sql("$alias.T626Retencion") . ' + ' . num_sql("$alias.T626RetencionIVA") . ' + '
        . num_sql("$alias.T626RetencionICA") . ' + ' . num_sql("$alias.T626RetencionOtro") . ' ELSE 0 END)';
}

function customer_paid_sql(string $alias): string
{
    return '(' . num_sql("$alias.T604ValorPagado") . ' + (SELECT COALESCE(SUM(' . receipt_withheld_sql('a') . "), 0)
        FROM T626ABONO a WHERE a.T626CodEmpresa = $alias.T604CodEmpresa
          AND a.T626Prefijo = $alias.T604Prefijo AND a.T626NumFactura = $alias.T604NumFactura
          AND a.T626CodTercero = $alias.T604CodTercero))";
}

// Company code of the client database. A client has one company.
function company_code(PDO $bd): string
{
    $v = $bd->query('SELECT T10CodEmpresa FROM T10EMPRESA ORDER BY T10CodEmpresa LIMIT 1')->fetchColumn();
    return $v === false ? '1' : (string) $v;
}

// VAT percentage of a price list row: only a taxed item (type 0) charges it
function vat_rate(?string $type, ?string $value): float
{
    return trim((string) $type) === '0' ? max(0.0, (float) $value) : 0.0;
}

// Joins as v the price list row with the tax of item c: the chosen list l or, when the item has no price in it, its first list
const ITEM_VAT_JOIN = ' LEFT JOIN T630LISTAVALORES v ON v.T630CodEmpresa = c.T603CodEmpresa AND v.T630CodTemporada = c.T603CodTemporada
    AND v.T630CodConcepto = c.T603Codigo AND v.T630Codigo = COALESCE(l.T630Codigo, (SELECT f.T630Codigo FROM T630LISTAVALORES f
        WHERE f.T630CodEmpresa = c.T603CodEmpresa AND f.T630CodTemporada = c.T603CodTemporada AND f.T630CodConcepto = c.T603Codigo
        ORDER BY CAST(f.T630Codigo AS UNSIGNED), f.T630Codigo LIMIT 1)) ';

// Items found by code or name, with the selected or default price (VAT included)
function find_items(PDO $bd, string $q, string $list = '', string $warehouse = '', string $category = ''): array
{
    $company_id = company_code($bd);
    $list = $list === '' ? doc_line_options($bd, $company_id)['lista_predeterminada'] : $list;
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $st = $bd->prepare(
        "SELECT c.T603Codigo AS codigo, c.T603Nombre AS nombre, c.T603Detalle AS detalle, c.T603ActivaValor AS precio_libre,
                c.T603ActivaDescuento AS descuento_libre, l.T630Valor AS valor, v.T630ValorIVA AS iva, v.T630CodTipoIVA AS iva_tipo,
                (SELECT SUM(" . num_sql('s.T637CantEntrada') . ' - ' . num_sql('s.T637CantSalida') . ") FROM T637TOTALES s
                  WHERE s.T637CodEmpresa = c.T603CodEmpresa AND s.T637CodConcepto = c.T603Codigo AND s.T637CodCentro = ?) AS existencia,
                (SELECT " . contact_name('t') . " FROM T612MOVIMIENTO m
                  JOIN T611DOCUMENTO h ON h.T611CodEmpresa = m.T612CodEmpresa AND h.T611Agno = m.T612Agno AND h.T611TipoTransaccion = m.T612TipoTransaccion AND h.T611NumeroDoc = m.T612NumeroDoc
                  JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
                  LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
                  WHERE m.T612CodEmpresa = c.T603CodEmpresa AND m.T612CodArticulo = c.T603Codigo AND COALESCE(h.T611Anular, 'N') <> 'S'
                  ORDER BY " . date_sql('h.T611Fecha') . " DESC, h.T611NumeroDoc DESC LIMIT 1) AS proveedor
         FROM T603CONCEPTO c
         LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada
              AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = ?" . ITEM_VAT_JOIN . "
         WHERE c.T603CodEmpresa = ? AND c.T603Imprimir <> 'N' AND (c.T603Codigo LIKE ? OR c.T603Nombre LIKE ? OR c.T603Detalle LIKE ?)"
        . ($category === '' ? '' : ' AND EXISTS (SELECT 1 FROM SORI_POS_PRODUCTO_CAT pc WHERE pc.Empresa = c.T603CodEmpresa AND pc.Concepto = c.T603Codigo AND pc.Categoria = ?)')
        . ' ORDER BY (c.T603Codigo = ?) DESC, ' . barcode_sql('c.T603Detalle') . ' DESC, c.T603Nombre LIMIT 20'
    );
    $st->execute(array_merge([$warehouse, $list, $company_id, $like, $like, $like], $category === '' ? [] : [$category], [$q, $q]));
    $output = [];
    foreach ($st->fetchAll() as $r) {
        $output[] = [
            'codigo' => trim($r['codigo']),
            'nombre' => trim($r['nombre']),
            'precio' => $r['precio_libre'] === 'S' ? round((float) $r['valor'], 2) : (float) $r['valor'],
            'iva' => vat_rate($r['iva_tipo'], $r['iva']),
            'precio_libre' => $r['precio_libre'] === 'S',
            'descuento_libre' => $r['descuento_libre'] === 'S',
            'coincide_barra' => in_array($q, array_map('trim', explode(',', (string) $r['detalle'])), true),
            'existencia' => $r['existencia'] === null ? null : (float) $r['existencia'],
            'proveedor' => trim((string) $r['proveedor']),
        ];
    }
    return $output;
}

// Third parties found by document or name
function find_contacts(PDO $bd, string $q): array
{
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $st = $bd->prepare(
        'SELECT t.T12Nit AS nit, ' . contact_name('t') . ' AS nombre
         FROM T12TERCERO t
         WHERE t.T12CodEmpresa = ? AND (t.T12Nit LIKE ? OR ' . contact_name('t') . ' LIKE ?)
         ORDER BY (t.T12Nit = ?) DESC, nombre LIMIT 20'
    );
    $st->execute([company_code($bd), $like, $like, $q]);
    return array_map(static fn($r) => ['nit' => trim($r['nit']), 'nombre' => $r['nombre']], $st->fetchAll());
}

function doc_line_options(PDO $bd, ?string $company_id = null): array
{
    $st = $bd->prepare("SELECT TRIM(T24CodCentro) AS codigo, T24Nombre AS nombre FROM T24CENTROCOSTO
        WHERE T24CodEmpresa = ? AND T24EsBodega = 'S' ORDER BY T24CodCentro");
    $company_id ??= company_code($bd);
    $st->execute([$company_id]);
    $warehouses = $st->fetchAll();
    $st = $bd->prepare('SELECT DISTINCT TRIM(T630Codigo) AS codigo FROM T630LISTAVALORES
        WHERE T630CodEmpresa = ? ORDER BY CAST(codigo AS UNSIGNED), codigo');
    $st->execute([$company_id]);
    $lists = $st->fetchAll();
    return [
        'bodegas' => $warehouses,
        'listas' => $lists,
        'bodega_predeterminada' => in_array('00', array_column($warehouses, 'codigo'), true) ? '00' : ($warehouses[0]['codigo'] ?? ''),
        'lista_predeterminada' => in_array('1', array_column($lists, 'codigo'), true) ? '1' : ($lists[0]['codigo'] ?? ''),
    ];
}

// Options of the quote and invoice form. $tabla_nombre and $col are fixed names in the code, never user data.
function doc_options(PDO $bd, string $table, string $col): array
{
    return [
        'prefijos' => $bd->query('SELECT T629Codigo AS codigo, T629Nombre AS nombre FROM T629PREFIJO ORDER BY CAST(T629Codigo AS UNSIGNED)')->fetchAll(),
        'pagos' => $bd->query('SELECT T616Codigo AS codigo, T616Nombre AS nombre, T616Cartera AS cartera FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED)')->fetchAll(),
        'vendedores' => $bd->query("SELECT T625Codigo AS codigo, T625Nombre AS nombre FROM T625VENDEDOR WHERE T625Activo = 'S' ORDER BY T625Nombre")->fetchAll(),
        ...doc_line_options($bd),
        'ultimo_prefijo' => (string) $bd->query("SELECT $col FROM $table ORDER BY CAST(" . str_replace('Prefijo', 'NumFactura', $col) . ' AS UNSIGNED) DESC LIMIT 1')->fetchColumn(),
    ];
}

// Positive decimal typed in a form, or null
function money_pos(mixed $v, bool $allow_zero = false, bool $exact = false): ?float
{
    $n = decimal_pos($v, $allow_zero, 12, exact: $exact);
    return $n !== null && $n <= MONEY_MAX ? $n : null;
}

// Whether a typed number carries a thousands point: 950.000 or 1.500. A field with up to 2 decimals never takes three.
function thousands_point(string $v, int $decimals = 2): bool
{
    return preg_match('/^[1-9]\d{0,2}\.\d{3}$/D', $v) === 1 && ($decimals < 3 || str_ends_with($v, '0'));
}

function decimal_pos(mixed $v, bool $allow_zero = false, int $digits = 9, int $decimals = 2, bool $exact = false): ?float
{
    $v = trim((string) $v);
    if (!preg_match('/^\d{1,' . $digits . '}(\.\d+)?$/D', $v) || thousands_point($v, $decimals)) {
        return null;
    }
    if ($exact && strlen(rtrim(explode('.', $v, 2)[1] ?? '', '0')) > $decimals) {
        return null;
    }
    $n = round((float) $v, $decimals);
    return ($n > 0 || ($allow_zero && $n == 0)) ? $n : null;
}

function return_quantity(string $text): ?float
{
    if ($text === '') {
        return 0.0;
    }
    return decimal_pos($text, true, exact: true);
}

// Added before rounding money, so half a cent goes up as it does on screen
const HALF_CENT = 0.0000001;

const DOCUMENT_MAX_LINES = 200;

// VAT of a line whose price includes it: what the price has left over the stored base, so the line adds up to the price
function vat_in_price(float $quantity, float $price, float $base, float $rate): float
{
    return $rate > 0 ? round($quantity * $price - $quantity * $base, 6) : 0.0;
}

// Split a discount typed with VAT: the line VAT left after it and the discount without VAT. The line total stays the same.
function discount_split(float $base, float $vat, float $rate, float $typed): array
{
    if ($rate <= 0) {
        return ['iva' => $vat, 'desc' => $typed];
    }
    $net = min($base, max($typed - $vat, round($typed / (1 + $rate / 100), 4)));
    return ['iva' => max(0.0, round($vat - ($typed - $net), 6)), 'desc' => $net];
}

// The discount of a stored line with its VAT, as the forms and receipts show it
function discount_with_vat(float $quantity, float $base, float $rate, float $vat, float $discount): float
{
    if ($rate === 0.0 && $vat === 0.0) {
        return max(0.0, $discount);
    }
    $price = round($base * (1 + $rate / 100), 2);
    return $discount > 0 ? max(0.0, round($quantity * $price - ($quantity * $base + $vat - $discount), 2)) : 0.0;
}

// Check the quote or invoice form and compute its items and totals.
// Returns ['error' => message] or the data to save. Only the choices are taken from the browser:
// totals, taxes and prices come from the database and the items. With $own_lists the server chose the price lists.
function doc_validate(PDO $bd, array $input, string $company_id, string $module = 'facturas', bool $from_remission = false, bool $agreed = false, array $quoted = [], bool $own_lists = false): array
{
    $doc_prefix = field($input['prefijo'] ?? '');
    $st = $bd->prepare('SELECT COUNT(*) FROM T629PREFIJO WHERE T629Codigo = ?');
    $st->execute([$doc_prefix]);
    if ($doc_prefix === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Prefijo no válido.'];
    }

    $tax_id = field($input['tercero'] ?? '');
    $st = $bd->prepare('SELECT COUNT(*) FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $tax_id]);
    if ($tax_id === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Tercero no encontrado.'];
    }

    $payment = field($input['pago'] ?? '');
    $st = $bd->prepare('SELECT T616DiasInc, T616Cartera, TRIM(T616Nombre) AS nombre FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?');
    $st->execute([$payment]);
    $f = $st->fetch();
    if ($payment === '' || !$f) {
        return ['error' => 'Forma de pago no válida.'];
    }

    $seller = field($input['vendedor'] ?? '');
    if ($seller !== '') {
        $st = $bd->prepare("SELECT COUNT(*) FROM T625VENDEDOR WHERE T625Codigo = ? AND T625Activo = 'S'");
        $st->execute([$seller]);
        if (!(int) $st->fetchColumn()) {
            return ['error' => 'Vendedor no válido.'];
        }
    }

    $date = field($input['fecha'] ?? '');
    if ($module === 'facturas' && report_date($date)) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $date)->format('d/m/Y');
    }
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $date);
    if ($d === false || $d->format('d/m/Y') !== $date) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    $due = $d->modify('+' . (int) $f['T616DiasInc'] . ' days')->format('d/m/Y');

    $detail = field($input['detalle'] ?? '');
    if (text_len($detail) > 100) {
        return ['error' => 'El detalle es muy largo.'];
    }

    // The item fields are lists. A single value is not accepted in their place.
    $required_lists = $from_remission ? ['articulo', 'cantidad'] : ['articulo', 'cantidad', 'valor', 'descuento'];
    foreach ($required_lists as $list_field) {
        if (!isset($input[$list_field]) || !is_array($input[$list_field])) {
            return ['error' => 'Agregue al menos un ítem.'];
        }
        $input[$list_field] = array_values($input[$list_field]);
    }
    $line_options = doc_line_options($bd, $company_id);
    $warehouses = array_column($line_options['bodegas'], 'codigo');
    $lists = array_column($line_options['listas'], 'codigo');
    $codes = $input['articulo'];
    if (!$from_remission && count($codes) > 1) {
        $last = count($codes) - 1;
        if ($codes[$last] === '' && ($input['cantidad'][$last] ?? null) === '1'
            && ($input['valor'][$last] ?? null) === '' && ($input['descuento'][$last] ?? null) === '0') {
            array_pop($codes);
        }
    }
    if (!$codes) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    if (count($codes) > DOCUMENT_MAX_LINES) {
        return ['error' => 'Demasiados ítems.'];
    }
    $line = $bd->prepare(
        "SELECT c.T603Codigo AS codigo, c.T603ActivaValor AS precio_libre, c.T603ActivaDescuento AS descuento_libre,
                c.T603Tipo AS tipo, c.T603CostoPromedio AS costo, c.T603Imprimir AS activo,
                l.T630Valor AS valor, v.T630ValorIVA AS iva, v.T630CodTipoIVA AS iva_tipo
         FROM T603CONCEPTO c
         LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada
              AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = ?" . ITEM_VAT_JOIN . "
         WHERE c.T603CodEmpresa = ? AND c.T603Codigo = ? ORDER BY (c.T603Imprimir = 'N') LIMIT 1"
    );
    $items = [];
    $total = 0.0;
    $total_vat = 0.0;
    $total_discount = 0.0;
    foreach ($codes as $i => $item_code) {
        $n = $i + 1;
        $item_code = field($item_code);
        $quantity = decimal_pos(field($input['cantidad'][$i] ?? ''), exact: true);
        if ($quantity === null) {
            return ['error' => str_replace('{n}', (string) $n, 'Cantidad no válida en el ítem {n}.')];
        }
        if (strlen(num_legacy($quantity, 2)) > 5) {
            return ['error' => str_replace('{n}', (string) $n, 'La cantidad del ítem {n} admite hasta 5 caracteres, por ejemplo 99.99 o 12345.')];
        }
        if ($from_remission) {
            $items[] = ['codigo_articulo' => $item_code, 'cantidad' => $quantity];
            continue;
        }
        $warehouse = perm($module, 'bodega') ? field($input['bodega'][$i] ?? '') : '';
        $warehouse = $warehouse === '' ? $line_options['bodega_predeterminada'] : $warehouse;
        if ($warehouse === '' || !in_array($warehouse, $warehouses, true)) {
            return ['error' => str_replace('{n}', (string) $n, 'Bodega no válida en el ítem {n}.')];
        }
        $list = $agreed || $own_lists || perm($module, 'lista') ? field($input['lista'][$i] ?? '') : '';
        $list = $list === '' ? $line_options['lista_predeterminada'] : $list;
        if ($list === '' || !in_array($list, $lists, true)) {
            return ['error' => str_replace('{n}', (string) $n, 'Lista de precios no válida en el ítem {n}.')];
        }
        $line->execute([$list, $company_id, $item_code]);
        $c = $line->fetch();
        if (!$c) {
            return ['error' => str_replace('{c}', $item_code, 'Concepto no encontrado: {c}')];
        }
        if ($c['activo'] === 'N') {
            return ['error' => str_replace('{c}', $item_code, 'El producto {c} está inactivo. Actívelo en Productos para usarlo.')];
        }
        $item_code = trim((string) $c['codigo']);
        $rate = vat_rate($c['iva_tipo'], $c['iva']);
        // The list price, VAT included. It changes only when the item allows it.
        $price = round((float) $c['valor'], 4);
        // An agreed price (layaway) stays, whatever the list says today
        if ($agreed) {
            // Saved with the layaway, up to 4 decimals: it is not typed text
            $price = (float) field($input['valor'][$i] ?? '');
        } elseif ($c['precio_libre'] === 'S') {
            // The list price sent back unchanged is not typed text, even with 3 decimals
            $typed = field($input['valor'][$i] ?? '');
            $price = is_numeric($typed) && ((float) $typed === $price || (float) $typed === ($quoted[$item_code] ?? null))
                ? (float) $typed : money_pos($typed, true) ?? -1.0;
        } elseif (($quoted[$item_code] ?? 0) > 0) {
            $price = $quoted[$item_code];
        }
        if ($price < 0 || ($price == 0 && $c['precio_libre'] !== 'S')) {
            return ['error' => str_replace('{n}', (string) $n, 'Valor no válido en el ítem {n}.')];
        }
        $desc = money_pos(field($input['descuento'][$i] ?? '') === '' ? '0' : field($input['descuento'][$i]), true);
        if ($desc === null) {
            return ['error' => str_replace('{n}', (string) $n, 'Descuento no válido en el ítem {n}.')];
        }
        if ($desc > 0 && !$agreed && $c['descuento_libre'] !== 'S') {
            return ['error' => str_replace('{n}', (string) $n, 'El ítem {n} no permite descuento.')];
        }
        // The stored value has no VAT: base with 4 decimals
        $base = round($price / (1 + $rate / 100), 4);
        $vat = vat_in_price($quantity, $price, $base, $rate);
        $gross = round($quantity * $base + $vat, 6);
        if ($desc > $gross) {
            return ['error' => str_replace('{n}', (string) $n, 'El descuento supera el valor del ítem {n}.')];
        }
        // One product has one price in a document; repeated lines of the same warehouse become one
        foreach ($items as $k => $other) {
            if ($other['codigo_articulo'] !== $item_code) {
                continue;
            }
            if (abs($other['base'] - $base) > 0.00001) {
                return ['error' => str_replace('{c}', $item_code, 'El producto {c} está repetido con precios distintos.')];
            }
            if ($other['bodega'] === $warehouse) {
                $quantity = round($other['cantidad'] + $quantity, 2);
                if (strlen(num_legacy($quantity, 2)) > 5) {
                    return ['error' => str_replace('{n}', (string) $n, 'La cantidad del ítem {n} admite hasta 5 caracteres, por ejemplo 99.99 o 12345.')];
                }
                $items[$k]['cantidad'] = $quantity;
                $items[$k]['iva'] = vat_in_price($quantity, $price, $base, $rate);
                $items[$k]['desc'] += $desc;
                continue 2;
            }
        }
        $items[] = [
            'linea_no' => $i, 'precio' => $price, 'codigo_articulo' => $item_code, 'cantidad' => $quantity, 'base' => $base, 'iva' => $vat, 'desc' => $desc, 'tarifa' => $rate,
            'tipo' => trim((string) $c['tipo']), 'costo' => max(0.0, (float) $c['costo']), 'bodega' => $warehouse, 'lista' => $list,
        ];
    }
    foreach ($from_remission ? [] : $items as $k => $it) {
        $it = $items[$k] = [...$it, 'desc_con_iva' => $it['desc'], ...discount_split($it['cantidad'] * $it['base'], $it['iva'], $it['tarifa'], $it['desc'])];
        $total += $it['cantidad'] * $it['base'] + $it['iva'] - $it['desc'];
        $total_vat += $it['iva'];
        $total_discount += $it['desc'];
    }
    // Every line, tax and discount is part of these two sums
    if (round($total, 2) > MONEY_MAX || round($total + $total_discount, 2) > MONEY_MAX) {
        return ['error' => 'El total del documento supera ' . MONEY_LIMIT . '.'];
    }
    return [
        'empresa_id' => $company_id, 'prefijo_documento' => $doc_prefix, 'nit' => $tax_id, 'pago' => $payment, 'credito' => $f['T616Cartera'] === 'S', 'pago_es_bono' => strcasecmp($f['nombre'] ?? '', 'BONO') === 0,
        'vendedor' => $seller, 'fecha' => $date, 'd' => $d, 'vencimiento' => $due, 'detalle' => $detail, 'articulos' => $items,
        'total' => round($total + HALF_CENT, 2), 'total_iva' => $total_vat, 'total_descuento' => $total_discount,
    ];
}

// Take the lock that keeps two users from getting the same number. Returns the lock name, or null.
function number_lock(PDO $bd, string $kind, string $company_id, string $doc_prefix): ?string
{
    $dbname = (string) $bd->query('SELECT DATABASE()')->fetchColumn();
    $lock = 'sori_' . $kind . '_' . md5($dbname . '|' . $company_id . '|' . $doc_prefix);
    $st = $bd->prepare('SELECT GET_LOCK(?, 5)');
    $st->execute([$lock]);
    return (int) $st->fetchColumn() === 1 ? $lock : null;
}

function number_unlock(PDO $bd, string $lock): void
{
    $bd->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
}

// Before cancelling or returning an invoice: it is not being sent, and the provider does not have it without Sori knowing.
// The lock lasts until the request ends. Returns the error text, or null.
function invoice_send_check(PDO $bd, string $company_id, string $doc_prefix, string $num): ?string
{
    if (number_lock($bd, 'envio', $company_id, $doc_prefix . '-' . $num) === null) {
        return 'La factura se está enviando electrónicamente. Espere unos segundos e intente de nuevo.';
    }
    require_once __DIR__ . '/../../connectors/contract.php';
    require_once __DIR__ . '/../../connectors/send.php';
    if (!connector_enabled() || !connector_invoice_unconfirmed($bd, $company_id, $doc_prefix, $num)) {
        return null;
    }
    try {
        return connector_issued($doc_prefix, $num) ? 'El proveedor ya recibió esta factura. Envíela de nuevo para guardar su CUFE.' : null;
    } catch (Throwable $ex) {
        error_log('ERROR: [1/2] could not check the invoice with the provider');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return 'No se pudo comprobar si el proveedor ya recibió esta factura. Intente de nuevo más tarde.';
    }
}

// Data to fill the invoice form from a quote. The quote stays as it is; the customer is the one of the quote.
// The invoice of a quote that is not annulled, or null. $lock reads what other users have just saved
function quote_invoice(PDO $bd, string $doc_prefix, string $number, bool $lock = false): ?array
{
    $st = $bd->prepare("SELECT l.FacturaPrefijo AS prefijo, l.FacturaNumero AS numero FROM SORI_COTIZACION_FACTURA l
        JOIN T604FACTURA f ON f.T604CodEmpresa = l.Empresa AND f.T604Prefijo = l.FacturaPrefijo AND f.T604NumFactura = l.FacturaNumero
        WHERE l.Empresa = ? AND l.Prefijo = ? AND l.Numero = ? AND COALESCE(f.T604Cancelado, 'N') <> 'S' LIMIT 1" . ($lock ? ' LOCK IN SHARE MODE' : ''));
    $st->execute([company_code($bd), $doc_prefix, $number]);
    return $st->fetch() ?: null;
}

// Inside the invoice transaction: the quote row is locked, so two users cannot invoice it at once
function quote_link(PDO $bd, string $quote, string $invoice_prefix, string $invoice_number): void
{
    if (!perm('cotizaciones')) {
        throw new DocError('No tiene permiso para facturar cotizaciones.');
    }
    [$doc_prefix, $number] = array_pad(explode('-', $quote, 2), 2, '');
    $company_id = company_code($bd);
    $st = $bd->prepare('SELECT T638Cancelado FROM T638COTIZACION WHERE T638CodEmpresa = ? AND T638Prefijo = ? AND T638NumFactura = ? LIMIT 2 FOR UPDATE');
    $st->execute([$company_id, $doc_prefix, $number]);
    $quotes = $st->fetchAll(PDO::FETCH_COLUMN);
    if (count($quotes) > 1) {
        throw new DocError('Hay varias cotizaciones con ese prefijo y número. No se puede identificar cuál facturar.');
    }
    if (!$quotes || trim((string) $quotes[0]) === 'S') {
        throw new DocError('La cotización no existe o está anulada.');
    }
    $invoice = quote_invoice($bd, $doc_prefix, $number, true);
    if ($invoice !== null) {
        throw new DocError('La cotización ya se facturó en ' . trim($invoice['prefijo']) . '-' . trim($invoice['numero']) . '. No se guardó otra factura.');
    }
    $bd->prepare('INSERT INTO SORI_COTIZACION_FACTURA (Empresa, Prefijo, Numero, FacturaPrefijo, FacturaNumero) VALUES (?, ?, ?, ?, ?)')
        ->execute([$company_id, $doc_prefix, $number, $invoice_prefix, $invoice_number]);
}

function quote_forinvoice(PDO $bd, string $doc_prefix, string $number): array
{
    $company_id = company_code($bd);
    $st = $bd->prepare("SELECT T638CodTercero, T638Cancelado, T638Vendedor, T638CodFormaPago FROM T638COTIZACION WHERE T638CodEmpresa = ? AND T638Prefijo = ? AND T638NumFactura = ? LIMIT 2");
    $st->execute([$company_id, $doc_prefix, $number]);
    $quotes = $st->fetchAll();
    if (count($quotes) > 1) {
        return ['error' => 'Hay varias cotizaciones con ese prefijo y número. No se puede identificar cuál facturar.'];
    }
    $q = $quotes[0] ?? null;
    if (!$q || trim((string) $q['T638Cancelado']) === 'S') {
        return ['error' => 'La cotización no existe o está anulada.'];
    }
    $invoice = quote_invoice($bd, $doc_prefix, $number);
    if ($invoice !== null) {
        return ['error' => 'La cotización ya se facturó en ' . trim($invoice['prefijo']) . '-' . trim($invoice['numero']) . '.'];
    }
    $st = $bd->prepare('SELECT T639CodConcepto, T639Cantidad, T639Valor, T639PorcIVA, T639ValorIVA, T639Descuento, T639CodCentro FROM T639CONTIZADETALLE
        WHERE T639CodEmpresa = ? AND T639Prefijo = ? AND T639NumFactura = ? ORDER BY CAST(T639Consecutivo AS UNSIGNED)');
    $st->execute([$company_id, $doc_prefix, $number]);
    $form = ['cotizacion' => $doc_prefix . '-' . $number, 'tercero' => $q['T638CodTercero'],
        'pago' => trim((string) $q['T638CodFormaPago']), 'vendedor' => trim((string) $q['T638Vendedor']), 'detalle' => 'Cotización ' . $doc_prefix . '-' . $number,
        'articulo' => [], 'cantidad' => [], 'valor' => [], 'descuento' => [], 'bodega' => [], 'lista' => []];
    if ($form['pago'] === '') {
        unset($form['pago']);
    }
    $lists = quote_lists($bd, $form['cotizacion']);
    foreach ($st->fetchAll() as $l) {
        $form['articulo'][] = trim((string) $l['T639CodConcepto']);
        $form['cantidad'][] = trim((string) $l['T639Cantidad']);
        $form['valor'][] = num_legacy(quote_line_price($l), 4);
        $form['descuento'][] = num_legacy(discount_with_vat((float) $l['T639Cantidad'], (float) $l['T639Valor'], (float) $l['T639PorcIVA'], (float) $l['T639ValorIVA'], (float) $l['T639Descuento']), 2);
        $warehouse = trim((string) $l['T639CodCentro']);
        $form['bodega'][] = $warehouse === '' ? '00' : $warehouse;
        $form['lista'][] = $lists[trim((string) $l['T639CodConcepto'])] ?? '';
    }
    return $form['articulo'] ? ['anterior' => $form] : ['error' => 'La cotización no tiene ítems.'];
}

// Prices by item, VAT included, of the quote, work order or hotel folio being invoiced: the invoice keeps them
function agreed_prices(PDO $bd, array $input): array
{
    if (($quote = field($input['cotizacion'] ?? '')) !== '') {
        return quote_prices($bd, $quote);
    }
    $prices = [];
    if (extra_enabled('taller') && ($order = field($input['orden_trabajo'] ?? '')) !== '') {
        foreach (svcorder_read($bd, company_code($bd), $order)['lineas'] ?? [] as $l) {
            $prices[trim((string) $l['T647CodConcepto'])] = round((float) $l['T647Valor'], 2);
        }
    } elseif (extra_enabled('hotel') && ($folio = field($input['folio_hotel'] ?? '')) !== '') {
        foreach (hotel_readfolio($bd, $folio)['lineas'] ?? [] as $l) {
            $prices[trim((string) $l['T825CodConcepto'])] = round(hotel_num($l['T825Valor']) * (1 + hotel_num($l['T825PorcIVA']) / 100), 2);
        }
    }
    return $prices;
}

function quote_prices(PDO $bd, string $quote): array
{
    [$doc_prefix, $number] = array_pad(explode('-', $quote, 2), 2, '');
    $st = $bd->prepare('SELECT TRIM(T639CodConcepto) AS codigo, T639Cantidad, T639Valor, T639PorcIVA, T639ValorIVA, T639Descuento FROM T639CONTIZADETALLE
        WHERE T639CodEmpresa = ? AND T639Prefijo = ? AND T639NumFactura = ?');
    $st->execute([company_code($bd), $doc_prefix, $number]);
    $prices = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $prices[$line['codigo']] = quote_line_price($line);
    }
    return $prices;
}

// Price list of each quoted item. The quote keeps only the VAT rate, so it is the default list when its rate is
// the quoted one, or else the list of that rate with the nearest price. Items with no such list are left out.
function quote_lists(PDO $bd, string $quote): array
{
    [$doc_prefix, $number] = array_pad(explode('-', $quote, 2), 2, '');
    $company_id = company_code($bd);
    $st = $bd->prepare('SELECT TRIM(d.T639CodConcepto) AS codigo, d.T639PorcIVA AS tarifa, TRIM(l.T630Codigo) AS lista, l.T630ValorIVA AS iva, l.T630CodTipoIVA AS iva_tipo
        FROM T639CONTIZADETALLE d
        JOIN T603CONCEPTO c ON c.T603CodEmpresa = d.T639CodEmpresa AND c.T603Codigo = d.T639CodConcepto
        JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada AND l.T630CodConcepto = c.T603Codigo
        WHERE d.T639CodEmpresa = ? AND d.T639Prefijo = ? AND d.T639NumFactura = ?
        ORDER BY (TRIM(l.T630Codigo) = ?) DESC, ABS(' . num_sql('l.T630Valor') . ' - ' . num_sql('d.T639Valor') . ' * (1 + ' . num_sql('d.T639PorcIVA') . ' / 100)), CAST(l.T630Codigo AS UNSIGNED)');
    $st->execute([$company_id, $doc_prefix, $number, doc_line_options($bd, $company_id)['lista_predeterminada']]);
    $lists = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!isset($lists[$r['codigo']]) && abs(vat_rate($r['iva_tipo'], $r['iva']) - (float) $r['tarifa']) < 0.005) {
            $lists[$r['codigo']] = $r['lista'];
        }
    }
    return $lists;
}

function quote_line_price(array $line): float
{
    $base = (float) $line['T639Valor'];
    $quantity = (float) $line['T639Cantidad'];
    if ($quantity > 0 && (float) $line['T639Descuento'] === 0.0) {
        return round($base + (float) $line['T639ValorIVA'] / $quantity, 4);
    }
    $rate = (float) $line['T639PorcIVA'];
    return $rate === 0.0 ? round($base, 4) : round($base * (1 + $rate / 100), 2);
}

// Save a quote: header, items and audit line, in a single transaction.
// Returns ['claves' => [...]] to open the record, or ['error' => message].
function quote_save(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $audit_user = $typed_by;
    $typed_by = substr($typed_by, 0, 20);
    $v = doc_validate($bd, $input, $company_id, 'cotizaciones');
    if (isset($v['error'])) {
        return $v;
    }

    $lock = number_lock($bd, 'cot', $company_id, $v['prefijo_documento']);
    if ($lock === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T638NumFactura AS UNSIGNED)), 0) + 1 FROM T638COTIZACION WHERE T638CodEmpresa = ? AND T638Prefijo = ?');
        $st->execute([$company_id, $v['prefijo_documento']]);
        $next = (int) $st->fetchColumn();
        $marker = 'BORRADO COTIZACION ' . $company_id . '/' . $v['prefijo_documento'] . '/';
        $st = $bd->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING(Detalle, CHAR_LENGTH(?) + 1) AS UNSIGNED)), 0)
            FROM CAUDITORIA WHERE TipoAuditoria = '3' AND INSTR(Detalle, ?) = 1");
        $st->execute([$marker, $marker]);
        $num = (string) max($next, (int) $st->fetchColumn() + 1);

        $bd->prepare(
            'INSERT INTO T638COTIZACION (T638CodEmpresa, T638Prefijo, T638NumFactura, T638Fecha, T638CodTercero, T638Total,
                T638TotalIVA, T638TotalDescuento, T638CodFormaPago, T638Detalle, T638Cancelado, T638FechaIni, T638HoraIni,
                T638FechaFin, T638HoraFin, T638TiempoFactura, T638Piso, T638Area, T638Habitacion, T638FechaVence,
                T638Vendedor, T638Digita, T638PorcRetencion, T638Retencion)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $company_id, $v['prefijo_documento'], $num, $v['fecha'], $v['nit'], num_legacy($v['total'], 2), num_legacy($v['total_iva'], 2),
            num_legacy($v['total_descuento'], 2), $v['pago'], $v['detalle'] === '' ? ' ' : $v['detalle'], 'N', ' ', date('H:i'),
            ' ', ' ', ' ', ' ', ' ', ' ', $v['vencimiento'], $v['vendedor'] === '' ? ' ' : $v['vendedor'], $typed_by, '0', '0',
        ]);

        $ins = $bd->prepare(
            'INSERT INTO T639CONTIZADETALLE (T639CodEmpresa, T639Prefijo, T639NumFactura, T639Consecutivo, T639Cantidad,
                T639CodConcepto, T639Valor, T639ValorIVA, T639SubCodConcepto, T639Descuento, T639CodCentro, T639Digita,
                T639PorcIVA, T639Observacion, T639FechaVence, T639Lote)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($v['articulos'] as $it) {
            $ins->execute([
                $company_id, $v['prefijo_documento'], $num, (string) $it['linea_no'], num_legacy($it['cantidad'], 2), $it['codigo_articulo'], num_legacy($it['base'], 4),
                num_legacy($it['iva'], 6), '1', num_legacy($it['desc'], 4), $it['bodega'], $typed_by, num_legacy($it['tarifa'], 2), ' ',
                '01/01/1900', ' ',
            ]);
        }

        audit($bd, $audit_user, 'COTIZACION ' . $v['prefijo_documento'] . '-' . $num);
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] quote not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la cotización.'];
    } finally {
        number_unlock($bd, $lock);
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $v['prefijo_documento'], 'k2' => $num, 'k3' => $typed_by]];
}

function charge_request_valid(string $token): bool
{
    return preg_match('/^[a-f0-9]{32}$/D', $token) === 1;
}

function charge_request_token(string $prior = ''): string
{
    return charge_request_valid($prior) ? $prior : bin2hex(random_bytes(16));
}

// Claim a submitted payment inside the same transaction as the payment.
function charge_request_once(PDO $bd, string $request): void
{
    if ($request === '') {
        return;
    }
    try {
        $bd->prepare('INSERT INTO SORI_POS_COBRO (Empresa, Solicitud) VALUES (?, ?)')->execute([company_code($bd), $request]);
    } catch (PDOException $ex) {
        if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
            throw new DocError('Esta solicitud de cobro ya se registró.');
        }
        throw $ex;
    }
}

// A line of the audit table: type 2 is "saved", type 3 is "deleted"
// Run $work in one transaction. It returns the answer array of $work. A DocError (a message for the user) or an error answer rolls back and is returned;
// any other failure is logged and answered with $failure.
function in_transaction(PDO $bd, callable $work, string $failure): array
{
    try {
        $bd->beginTransaction();
        $answer = $work();
        if (isset($answer['error'])) {
            $bd->rollBack();
            return $answer;
        }
        $bd->commit();
        return $answer;
    } catch (DocError $ex) {
        $bd->inTransaction() && $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        $bd->inTransaction() && $bd->rollBack();
        error_log('ERROR: [1/2] transaction not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => $failure];
    }
}

// The chart of accounts and the accounting setup are kept per year. The first use of a year copies them from the latest earlier year.
// The budget is not copied.
function year_open(PDO $bd, string $year): void
{
    $missing = "(NOT EXISTS (SELECT 1 FROM %1\$s WHERE %2\$sCodEmpresa = ? AND %2\$sAgno = ?) AND EXISTS (SELECT 1 FROM %1\$s WHERE %2\$sCodEmpresa = ? AND %2\$sAgno < ?))";
    $pending = $bd->prepare('SELECT ' . sprintf($missing, 'T620CONCEPTOCONTAB', 'T620') . ' OR ' . sprintf($missing, 'T100CUENTA', 'T100'));
    try {
        $company = company_code($bd);
        $keys = [$company, $year, $company, $year, $company, $year, $company, $year];
        $pending->execute($keys);
        if (!(int) $pending->fetchColumn()) {
            return;
        }
        $bd->beginTransaction();
        periods_lock($bd, $company);
        $pending->execute($keys);
        if ((int) $pending->fetchColumn()) {
            foreach (['T100CUENTA', 'T620CONCEPTOCONTAB', 'T122CPTOCONTAB', 'T123CONCEPTO', 'T124DESCUENTO', 'T128PARAMETRIZACION'] as $table) {
                $p = substr($table, 0, 4);
                $st = $bd->prepare("SELECT MAX({$p}Agno), COALESCE(MAX({$p}Agno = ?), 0) FROM $table WHERE {$p}CodEmpresa = ? AND {$p}Agno <= ?");
                $st->execute([$year, $company, $year]);
                $has_year = (int) $st->fetch(PDO::FETCH_NUM)[1] === 1;
                // Accounts already saved for the year stay, and the missing ones are added
                if ($has_year && $table !== 'T100CUENTA') {
                    continue;
                }
                $columns = array_column($bd->query("SHOW COLUMNS FROM $table")->fetchAll(), 'Field');
                $values = array_map(static fn(string $c): string => $c === "{$p}Agno" ? '?' : ($c === 'T100Presupuesto' ? "'0'" : "`$c`"), $columns);
                $bd->prepare("INSERT IGNORE INTO $table (`" . implode('`, `', $columns) . '`) SELECT ' . implode(', ', $values)
                    . " FROM $table WHERE {$p}CodEmpresa = ? AND {$p}Agno = (SELECT MAX(y.{$p}Agno) FROM $table y WHERE y.{$p}CodEmpresa = ? AND y.{$p}Agno < ?)")
                    ->execute([$year, $company, $company, $year]);
            }
            audit($bd, 'SORI', 'APERTURA CONTABLE ' . $year);
        }
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] accounting year not opened');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
    }
}

// First year whose movements make up the balances of $year: the latest one that starts with an opening balance document, or the oldest
function ledger_start(PDO $bd, string $company_id, string $year): string
{
    $st = $bd->prepare("SELECT h.T104Agno FROM T104DOCUMENTO h
            JOIN T26TIPODOCUMENTOCIA t ON t.T26CodEmpresa = h.T104CodEmpresa AND t.T26Codigo = h.T104CodTipoDoc AND t.T26Nombre LIKE '%INICIAL%'
            JOIN T106MOVIMIENTO m ON m.T106CodEmpresa = h.T104CodEmpresa AND m.T106Agno = h.T104Agno AND m.T106CodTipoDoc = h.T104CodTipoDoc AND m.T106NumeroDoc = h.T104NumeroDoc
        WHERE h.T104CodEmpresa = ? AND h.T104Agno <= ? AND h.T104Fecha = CONCAT('01/01/', h.T104Agno) AND COALESCE(h.T104Anulado, 'N') <> 'S'
          AND COALESCE(h.T104Aplicacion, '') NOT IN ('FACTURACIO', 'RECAUDO', 'BONO', 'VALE', 'APARTADO', 'PROPINA', 'NOMINA')
        GROUP BY h.T104Agno, h.T104CodTipoDoc, h.T104NumeroDoc
        HAVING SUM(" . num_sql('m.T106ValorDebito') . ") > 0 AND SUM(LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7')) = 0
        ORDER BY h.T104Agno DESC LIMIT 1");
    $st->execute([$company_id, $year]);
    return (string) ($st->fetchColumn() ?: '0000');
}

// Whether a prefix or purchase type has accounts in the setup of a year for the group of any of these items.
// Without them the document is saved with no entry, as the previous program does. An item with no group checks the prefix alone, and posting reports it.
function posting_setup(PDO $bd, string $company_id, string $year, string $process, string $kind, array $items = []): bool
{
    $st = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $groups = [];
    foreach ($items as $item) {
        $st->execute([$company_id, $item]);
        $group = $st->fetchColumn();
        if ($group === false) {
            $groups = [];
            break;
        }
        $groups[] = $group;
    }
    $st = $bd->prepare('SELECT 1 FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodProceso = ? AND T620TipoTransaccion = ?'
        . ($groups ? ' AND T620CodGrupo IN (' . implode(', ', array_fill(0, count($groups), '?')) . ')' : '') . ' LIMIT 1');
    $st->execute([$company_id, $year, $process, $kind, ...$groups]);
    return $st->fetchColumn() !== false;
}

// Write an accounting document: the header (T104) and its lines (T106). The caller has already checked that debits equal credits.
// Line: ['cta' => account, 'debit' => text, 'credit' => text, 'nit' => third party] and, if needed, 'center', 'ref', 'detail', 'sub', 'subnum'.
function post_document(PDO $bd, string $company_id, string $year, string $type, string $number, string $date, string $application,
    string $concept, string $total, array $lines, int $first = 0): void
{
    $st = $bd->prepare('SELECT COUNT(*) FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?');
    $st->execute([$company_id, $year, $type, $number]);
    if ((int) $st->fetchColumn()) {
        throw new DocError(str_replace('{n}', $number, 'Ya existe el documento contable {n}.'));
    }
    $bd->prepare('INSERT INTO T104DOCUMENTO (T104CodEmpresa, T104Agno, T104CodTipoDoc, T104NumeroDoc, T104Fecha, T104Concepto, T104Anulado, T104Aplicacion,
            T104ValorTotal, T104NombreCheque, NumeroAnterior, NuevoNumero, T104Bloqueado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$company_id, $year, $type, $number, $date, $concept, 'N', $application, $total, ' ', '', '', 'N']);
    $ins = $bd->prepare('INSERT INTO T106MOVIMIENTO (T106CodEmpresa, T106Agno, T106CodTipoDoc, T106NumeroDoc, T106CodCta, T106ConsecCta, T106Fecha, T106CodCentro,
            T106Nit, T106Referencia, T106Detalle, T106ValorDebito, T106ValorCredito, T106CodSubTipoDoc, T106SubNumeroDoc, T106FechaConciliado, Anterior, Nuevo)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach (array_unique(array_column($lines, 'cta')) as $account) {
        account_ensure($bd, $company_id, $year, (string) $account);
    }
    foreach (array_values($lines) as $i => $l) {
        $ins->execute([$company_id, $year, $type, $number, $l['cta'], (string) ($first + $i), $date, $l['center'] ?? '00', $l['nit'], $l['ref'] ?? ' ', $l['detail'] ?? ' ',
            $l['debit'], $l['credit'], $l['sub'] ?? ' ', $l['subnum'] ?? ' ', '01/01/1900', '', '']);
    }
}

function audit(PDO $bd, string $user, string $detail, string $type = '2'): void
{
    $bd->prepare('INSERT INTO CAUDITORIA (Fecha, Hora, Usuario, TipoAuditoria, Detalle) VALUES (?, ?, ?, ?, ?)')
        ->execute([date('d/m/Y'), date('H:i:s'), $user, $type, $detail]);
}

// Cancel a quote: the T638Cancelado column is set. No real data shows the effect (no quote is cancelled in any copy),
// so the quote keeps its lines and total and nothing else changes.
// Returns ['claves' => [...], 'aviso' => text] or ['error' => message, 'falta' => true when the quote does not exist].
function quote_cancel(PDO $bd, string $typed_by, array $input): array
{
    $company_id = company_code($bd);
    $doc_prefix = field($input['k1'] ?? '');
    $num = field($input['k2'] ?? '');
    $owner = field($input['k3'] ?? '');
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT T638Cancelado FROM T638COTIZACION WHERE T638CodEmpresa = ? AND T638Prefijo = ? AND T638NumFactura = ? AND T638Digita = ? FOR UPDATE');
        $st->execute([$company_id, $doc_prefix, $num, $owner]);
        $q = $st->fetch();
        if (!$q) {
            $bd->rollBack();
            return ['error' => 'Cotización no encontrada.', 'falta' => true];
        }
        if (trim((string) $q['T638Cancelado']) === 'S') {
            $bd->rollBack();
            return ['error' => 'La cotización ya está anulada.'];
        }
        $invoice = quote_invoice($bd, $doc_prefix, $num, true);
        if ($invoice !== null) {
            $bd->rollBack();
            return ['error' => 'La cotización tiene la factura vigente ' . trim($invoice['prefijo']) . '-' . trim($invoice['numero']) . '. Anule primero la factura.'];
        }
        $bd->prepare("UPDATE T638COTIZACION SET T638Cancelado = 'S' WHERE T638CodEmpresa = ? AND T638Prefijo = ? AND T638NumFactura = ? AND T638Digita = ?")
            ->execute([$company_id, $doc_prefix, $num, $owner]);
        audit($bd, $typed_by, 'ANULACION COTIZACION ' . $doc_prefix . '-' . $num, '3');
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] quote not cancelled');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo anular la cotización.'];
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $doc_prefix, 'k2' => $num, 'k3' => $owner], 'aviso' => 'La cotización quedó anulada.'];
}

function quote_delete(PDO $bd, string $user, array $input): string
{
    $company = company_code($bd);
    $prefix = field($input['k1'] ?? '');
    $number = field($input['k2'] ?? '');
    $owner = field($input['k3'] ?? '');
    $lock = number_lock($bd, 'cot', $company, $prefix);
    if ($lock === null) {
        return 'No se pudo borrar la cotización. Intente de nuevo.';
    }
    $clave = [$company, $prefix, $number, $owner];
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('DELETE FROM T638COTIZACION WHERE T638CodEmpresa = ? AND T638Prefijo = ? AND T638NumFactura = ? AND T638Digita = ?');
        $st->execute($clave);
        if ($st->rowCount() === 0) {
            $bd->rollBack();
            return 'Cotización no encontrada.';
        }
        $invoice = quote_invoice($bd, $prefix, $number, true);
        if ($invoice !== null) {
            $bd->rollBack();
            return 'La cotización tiene la factura vigente ' . trim($invoice['prefijo']) . '-' . trim($invoice['numero']) . '. Anule primero la factura.';
        }
        $bd->prepare('DELETE FROM T639CONTIZADETALLE WHERE T639CodEmpresa = ? AND T639Prefijo = ? AND T639NumFactura = ? AND T639Digita = ?')
            ->execute($clave);
        // A later quote may reuse the number
        $bd->prepare('DELETE FROM SORI_COTIZACION_FACTURA WHERE Empresa = ? AND Prefijo = ? AND Numero = ?')->execute([$company, $prefix, $number]);
        audit($bd, $user, "BORRADO COTIZACION $company/$prefix/$number", '3');
        $bd->commit();
        return 'La cotización quedó borrada.';
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] quote not deleted');
        error_log('ERROR: [2/2] ' . $e->getMessage() . ' -abort');
        return 'No se pudo borrar la cotización. Intente de nuevo.';
    } finally {
        number_unlock($bd, $lock);
    }
}
