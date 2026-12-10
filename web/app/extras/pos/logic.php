<?php
// POS (point of sale): cashier shift, cash sale without customer, payment sources, closing count and receipt data.
// FILE: app/extras/pos/logic.php
declare(strict_types=1);

const POS_SOURCES = ['contado' => 'Contado', 'nequi' => 'Nequi', 'bancolombia' => 'Bancolombia', 'daviplata' => 'Daviplata', 'bbva' => 'BBVA',
    'cuenta_corriente' => 'Cuenta corriente', 'tarjeta_credito' => 'Tarjeta crédito', 'tarjeta_debito' => 'Tarjeta débito', 'bre_b' => 'Bre-B', 'otros' => 'Otros'];
// Document of the final consumer, the default customer of the POS
const POS_FINAL_CONSUMER = '222222222222';
// Colombian peso bills and coins, for the closing count
const POS_DENOMINATIONS = [100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50];

function pos_config(PDO $bd): ?array
{
    $st = $bd->prepare('SELECT Prefijo, Tercero FROM SORI_POS_CONFIG WHERE Empresa = ?');
    $st->execute([company_code($bd)]);
    $c = $st->fetch();
    return $c && trim((string) $c['Prefijo']) !== '' && trim((string) $c['Tercero']) !== '' ? ['prefijo' => trim($c['Prefijo']), 'tercero' => trim($c['Tercero'])] : null;
}

function pos_config_save(PDO $bd, string $prefix, string $tax_id): ?string
{
    $company_id = company_code($bd);
    $tax_id = $tax_id === '' ? POS_FINAL_CONSUMER : $tax_id;
    $st = $bd->prepare('SELECT COUNT(*) FROM T629PREFIJO WHERE T629Codigo = ?');
    $st->execute([$prefix]);
    if ($prefix === '' || !(int) $st->fetchColumn()) {
        return 'Prefijo no válido.';
    }
    $st = $bd->prepare('SELECT COUNT(*) FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $tax_id]);
    if ($tax_id === '' || !(int) $st->fetchColumn()) {
        return 'Tercero no encontrado. Créelo antes como consumidor final.';
    }
    $bd->prepare('INSERT INTO SORI_POS_CONFIG (Empresa, Prefijo, Tercero) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE Prefijo = VALUES(Prefijo), Tercero = VALUES(Tercero)')
        ->execute([$company_id, $prefix, $tax_id]);
    return null;
}

function pos_shift_current(PDO $bd, string $user): ?array
{
    $st = $bd->prepare("SELECT * FROM SORI_POS_TURNO WHERE Empresa = ? AND Cajero = ? AND Estado = 'A' LIMIT 1");
    $st->execute([company_code($bd), substr($user, 0, 20)]);
    return $st->fetch() ?: null;
}

function pos_shift_open(PDO $bd, string $user, string $base_text): array
{
    $base = money_pos($base_text === '' ? '0' : $base_text, true);
    if ($base === null) {
        return ['error' => 'La base inicial no es válida.'];
    }
    $company_id = company_code($bd);
    $lock = number_lock($bd, 'pos', $company_id, 'T');
    if ($lock === null) {
        return ['error' => 'No se pudo abrir el turno. Intente de nuevo.'];
    }
    try {
        if (pos_shift_current($bd, $user) !== null) {
            return ['error' => 'Ya tiene un turno abierto.'];
        }
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Numero AS UNSIGNED)), 0) + 1 FROM SORI_POS_TURNO WHERE Empresa = ?');
        $st->execute([$company_id]);
        $number = (string) $st->fetchColumn();
        $bd->prepare('INSERT INTO SORI_POS_TURNO (Empresa, Numero, Cajero, Fecha, Hora, Base, Estado) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$company_id, $number, substr($user, 0, 20), date('d/m/Y'), date('H:i:s'), num_legacy($base, 2), 'A']);
        audit($bd, $user, 'POS TURNO ' . $number . ' ABIERTO');
    } finally {
        number_unlock($bd, $lock);
    }
    return ['ok' => $number];
}

// Sales of a shift by payment source, leaving out cancelled invoices
function pos_shift_totals(PDO $bd, string $shift): array
{
    $st = $bd->prepare("SELECT p.Fuente, SUM(" . num_sql('p.Valor') . ') AS valor, COUNT(DISTINCT p.Prefijo, p.Factura) AS ventas
        FROM SORI_POS_PAGO p JOIN T604FACTURA f ON f.T604CodEmpresa = p.Empresa AND f.T604Prefijo = p.Prefijo AND f.T604NumFactura = p.Factura
        WHERE p.Empresa = ? AND p.Turno = ? AND f.T604Cancelado <> \'S\' GROUP BY p.Fuente');
    $st->execute([company_code($bd), $shift]);
    $by_source = [];
    $total = 0.0;
    foreach ($st->fetchAll() as $r) {
        $by_source[$r['Fuente']] = (float) $r['valor'];
        $total += (float) $r['valor'];
    }
    $st = $bd->prepare("SELECT COUNT(*) FROM SORI_POS_PAGO p JOIN T604FACTURA f ON f.T604CodEmpresa = p.Empresa AND f.T604Prefijo = p.Prefijo AND f.T604NumFactura = p.Factura
        WHERE p.Empresa = ? AND p.Turno = ? AND f.T604Cancelado <> 'S' AND p.Consecutivo = '1'");
    $st->execute([company_code($bd), $shift]);
    return ['fuentes' => $by_source, 'total' => round($total, 2), 'ventas' => (int) $st->fetchColumn()];
}

// Cash given back during the shift: cash returns of POS sales entered by its cashier. The return keeps the time to the minute.
function pos_shift_returned(PDO $bd, array $shift): float
{
    $moment = static fn(string $date, string $time): string => "STR_TO_DATE(CONCAT($date, ' ', $time), '%d/%m/%Y %H:%i')";
    $open = [(string) $shift['Fecha'], substr((string) $shift['Hora'], 0, 5)];
    $close = trim((string) ($shift['FechaCierre'] ?? '')) === '' ? [date('d/m/Y'), date('H:i')]
        : [(string) $shift['FechaCierre'], substr((string) $shift['HoraCierre'], 0, 5)];
    $st = $bd->prepare('SELECT COALESCE(SUM(' . num_sql('h.T611ValorTtFactura') . "), 0) FROM T611DOCUMENTO h
        WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = '6' AND h.T611Anular <> 'S' AND h.T611FormaPago = ? AND h.T611Digita = ?
          AND " . $moment('h.T611Fecha', 'h.T611Hora') . ' BETWEEN ' . $moment('?', '?') . ' AND ' . $moment('?', '?') . '
          AND EXISTS (SELECT 1 FROM SORI_POS_PAGO p WHERE p.Empresa = h.T611CodEmpresa AND p.Prefijo = h.T611Prefijo AND p.Factura = h.T611NumFactura)');
    $st->execute([company_code($bd), PAY_CASH, $shift['Cajero'], ...$open, ...$close]);
    return round((float) $st->fetchColumn(), 2);
}

// Cash expected in the drawer: opening base plus the cash sales of the shift, less the cash returned
function pos_shift_expected(PDO $bd, array $shift): float
{
    $totals = pos_shift_totals($bd, (string) $shift['Numero']);
    return round((float) $shift['Base'] + ($totals['fuentes']['contado'] ?? 0.0) - pos_shift_returned($bd, $shift), 2);
}

function pos_shift_close(PDO $bd, string $user, array $counts): array
{
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'No tiene un turno abierto.'];
    }
    $counted = 0.0;
    $parts = [];
    foreach (POS_DENOMINATIONS as $denomination) {
        $text = field($counts[(string) $denomination] ?? '');
        if ($text === '') {
            continue;
        }
        if (!preg_match('/^(0|[1-9][0-9]{0,5})$/D', $text)) {
            return ['error' => 'La cantidad de ' . num_format((float) $denomination, 0) . ' no es válida.'];
        }
        $counted += $denomination * (int) $text;
        $parts[] = $denomination . ':' . $text;
    }
    $bd->beginTransaction();
    try {
        $expected = pos_shift_expected($bd, $shift);
        $st = $bd->prepare("UPDATE SORI_POS_TURNO SET Estado = 'C', FechaCierre = ?, HoraCierre = ?, Esperado = ?, Contado = ?, Diferencia = ?, Conteo = ?
            WHERE Empresa = ? AND Numero = ? AND Estado = 'A'");
        $st->execute([date('d/m/Y'), date('H:i:s'), num_legacy($expected, 2), num_legacy($counted, 2), num_legacy(round($counted - $expected, 2), 2),
            $parts ? implode(',', $parts) : ' ', $shift['Empresa'], $shift['Numero']]);
        if ($st->rowCount() === 0) {
            $bd->rollBack();
            return ['error' => 'El turno ya estaba cerrado.'];
        }
        audit($bd, $user, 'POS TURNO ' . $shift['Numero'] . ' CERRADO');
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: pos shift not closed: ' . $ex->getMessage());
        return ['error' => 'No se pudo cerrar el turno. Intente de nuevo.'];
    }
    return ['ok' => (string) $shift['Numero']];
}

// Cash sale to the final consumer. $items is a list of [code, quantity]; $payments is a list of [source, value]; $received is the cash given.
function pos_sale(PDO $bd, string $user, array $items, array $payments, string $received_text): array
{
    $config = pos_config($bd);
    if ($config === null) {
        return ['error' => 'Falta configurar el prefijo y el consumidor final del POS.'];
    }
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'Abra un turno antes de vender.'];
    }
    $input = ['prefijo' => $config['prefijo'], 'tercero' => $config['tercero'], 'vendedor' => '', 'fecha' => date('d/m/Y'), 'detalle' => 'POS',
        'articulo' => [], 'cantidad' => [], 'valor' => [], 'descuento' => []];
    foreach ($items as [$code, $quantity, $price]) {
        $input['articulo'][] = field($code);
        $input['cantidad'][] = field($quantity);
        $input['valor'][] = field($price);
        $input['descuento'][] = '0';
    }
    $input['pago'] = PAY_CASH;
    $v = doc_validate($bd, $input, company_code($bd), 'facturas');
    if (isset($v['error'])) {
        return $v;
    }
    $total = (float) $v['total'];
    $by_source = [];
    foreach ($payments as [$source, $value_text]) {
        $source = field($source);
        if (!isset(POS_SOURCES[$source])) {
            return ['error' => 'La fuente de pago no es válida.'];
        }
        $value = money_pos(field($value_text), true);
        if ($value === null) {
            return ['error' => 'El valor de pago no es válido.'];
        }
        if ($value > 0) {
            $by_source[$source] = round(($by_source[$source] ?? 0.0) + $value, 2);
        }
    }
    if (!$by_source || abs(array_sum($by_source) - $total) > 0.005) {
        return ['error' => 'Los pagos deben sumar el total de la venta: ' . num_format($total, 2) . '.'];
    }
    $cash = $by_source['contado'] ?? 0.0;
    $received = $cash > 0 ? money_pos($received_text === '' ? (string) $cash : $received_text, true) : 0.0;
    if ($received === null || $received + 0.005 < $cash) {
        return ['error' => 'El valor recibido en efectivo es menor que el pago en efectivo.'];
    }
    $split = [];
    foreach ($by_source as $source => $amount) {
        $split[] = [$source === 'contado' ? 'cash' : 'bank', POS_SOURCES[$source], $amount];
    }
    $input['pago'] = $cash * 2 >= $total ? PAY_CASH : PAY_BANK;
    $number = '';
    $after = static function (PDO $bd, string $num) use ($by_source, $shift, $cash, $received, $config, &$number): void {
        $row = $bd->prepare('INSERT INTO SORI_POS_PAGO (Empresa, Prefijo, Factura, Consecutivo, Turno, Fuente, Valor, Recibido, Cambio) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $n = 0;
        foreach ($by_source as $source => $amount) {
            $n++;
            $is_cash = $source === 'contado';
            $row->execute([company_code($bd), $config['prefijo'], $num, (string) $n, $shift['Numero'], $source, num_legacy($amount, 2),
                $is_cash ? num_legacy($received, 2) : '0', $is_cash ? num_legacy(round($received - $cash, 2), 2) : '0']);
        }
        $number = $num;
    };
    $r = invoice_save($bd, $user, $input, ['split' => $split, 'after' => $after]);
    if (isset($r['error'])) {
        return $r;
    }
    return ['ok' => ['prefijo' => $config['prefijo'], 'numero' => $r['claves']['k2']]];
}

// Payments of a POS invoice, in order
function pos_payments(PDO $bd, string $prefix, string $number): array
{
    $st = $bd->prepare('SELECT Fuente, Valor, Recibido, Cambio, Turno FROM SORI_POS_PAGO WHERE Empresa = ? AND Prefijo = ? AND Factura = ? ORDER BY CAST(Consecutivo AS UNSIGNED)');
    $st->execute([company_code($bd), $prefix, $number]);
    return $st->fetchAll();
}

function pos_shift_get(PDO $bd, string $number): ?array
{
    $st = $bd->prepare('SELECT * FROM SORI_POS_TURNO WHERE Empresa = ? AND Numero = ?');
    $st->execute([company_code($bd), $number]);
    return $st->fetch() ?: null;
}

// Categories of the POS, with the number of products of each
function pos_categories(PDO $bd): array
{
    $st = $bd->prepare('SELECT c.Codigo, c.Nombre, (SELECT COUNT(*) FROM SORI_POS_PRODUCTO_CAT p WHERE p.Empresa = c.Empresa AND p.Categoria = c.Codigo) AS productos
        FROM SORI_POS_CATEGORIA c WHERE c.Empresa = ? ORDER BY c.Nombre');
    $st->execute([company_code($bd)]);
    return $st->fetchAll();
}

function pos_category_exists(PDO $bd, string $code): bool
{
    $st = $bd->prepare('SELECT COUNT(*) FROM SORI_POS_CATEGORIA WHERE Empresa = ? AND Codigo = ?');
    $st->execute([company_code($bd), $code]);
    return (int) $st->fetchColumn() > 0;
}

function pos_category_create(PDO $bd, string $user, string $name): array
{
    $name = field($name);
    if ($name === '' || text_len($name) > 40) {
        return ['error' => 'El nombre de la categoría debe tener entre 1 y 40 caracteres.'];
    }
    $company_id = company_code($bd);
    $lock = number_lock($bd, 'poscat', $company_id, 'C');
    if ($lock === null) {
        return ['error' => 'No se pudo crear la categoría. Intente de nuevo.'];
    }
    try {
        $st = $bd->prepare('SELECT COUNT(*) FROM SORI_POS_CATEGORIA WHERE Empresa = ? AND Nombre = ?');
        $st->execute([$company_id, $name]);
        if ((int) $st->fetchColumn() > 0) {
            return ['error' => 'Ya existe una categoría con ese nombre.'];
        }
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Codigo AS UNSIGNED)), 0) + 1 FROM SORI_POS_CATEGORIA WHERE Empresa = ?');
        $st->execute([$company_id]);
        $code = (string) $st->fetchColumn();
        if (strlen($code) > 5) {
            return ['error' => 'No se pueden crear más categorías.'];
        }
        $bd->prepare('INSERT INTO SORI_POS_CATEGORIA (Empresa, Codigo, Nombre) VALUES (?, ?, ?)')->execute([$company_id, $code, $name]);
        audit($bd, $user, 'POS CATEGORIA ' . $code . ' CREADA');
    } finally {
        number_unlock($bd, $lock);
    }
    return ['ok' => $code];
}

// Remove the products of a category, or the category itself with its products
function pos_category_clear(PDO $bd, string $user, string $code, bool $delete): array
{
    if (!pos_category_exists($bd, $code)) {
        return ['error' => 'La categoría no existe.'];
    }
    $company_id = company_code($bd);
    $bd->beginTransaction();
    try {
        $bd->prepare('DELETE FROM SORI_POS_PRODUCTO_CAT WHERE Empresa = ? AND Categoria = ?')->execute([$company_id, $code]);
        if ($delete) {
            $bd->prepare('DELETE FROM SORI_POS_CATEGORIA WHERE Empresa = ? AND Codigo = ?')->execute([$company_id, $code]);
        }
        audit($bd, $user, 'POS CATEGORIA ' . $code . ($delete ? ' BORRADA' : ' VACIADA'));
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: pos category not changed: ' . $ex->getMessage());
        return ['error' => 'No se pudo cambiar la categoría.'];
    }
    return ['ok' => true];
}

// Put one product in a category. A product has one category: the new one replaces the old.
function pos_category_assign(PDO $bd, string $user, string $category, string $product): array
{
    if (!pos_category_exists($bd, $category)) {
        return ['error' => 'La categoría no existe.'];
    }
    $company_id = company_code($bd);
    $st = $bd->prepare("SELECT COUNT(*) FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? AND T603Imprimir <> 'N'");
    $st->execute([$company_id, $product]);
    if ($product === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Producto no encontrado.'];
    }
    $bd->prepare('INSERT INTO SORI_POS_PRODUCTO_CAT (Empresa, Concepto, Categoria) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE Categoria = VALUES(Categoria)')
        ->execute([$company_id, $product, $category]);
    audit($bd, $user, 'POS CATEGORIA ' . $category . ' PRODUCTO ' . $product);
    return ['ok' => true];
}

// Products whose name contains the text, and how many are already in another category
function pos_bulk_preview(PDO $bd, string $category, string $text): array
{
    $text = field($text);
    if (!pos_category_exists($bd, $category)) {
        return ['error' => 'La categoría no existe.'];
    }
    if (text_len($text) < 3 || text_len($text) > 40) {
        return ['error' => 'Escriba entre 3 y 40 caracteres para buscar por nombre.'];
    }
    $st = $bd->prepare("SELECT COUNT(*), SUM(p.Categoria IS NOT NULL AND p.Categoria <> ?)
        FROM T603CONCEPTO c LEFT JOIN SORI_POS_PRODUCTO_CAT p ON p.Empresa = c.T603CodEmpresa AND p.Concepto = c.T603Codigo
        WHERE c.T603CodEmpresa = ? AND c.T603Imprimir <> 'N' AND c.T603Nombre LIKE ?");
    $st->execute([$category, company_code($bd), '%' . addcslashes($text, '%_\\') . '%']);
    [$total, $moved] = $st->fetch(PDO::FETCH_NUM);
    return ['total' => (int) $total, 'otra_categoria' => (int) $moved, 'texto' => $text];
}

function pos_bulk_assign(PDO $bd, string $user, string $category, string $text): array
{
    $preview = pos_bulk_preview($bd, $category, $text);
    if (isset($preview['error'])) {
        return $preview;
    }
    $company_id = company_code($bd);
    $st = $bd->prepare("INSERT INTO SORI_POS_PRODUCTO_CAT (Empresa, Concepto, Categoria)
        SELECT T603CodEmpresa, T603Codigo, ? FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Imprimir <> 'N' AND T603Nombre LIKE ?
        ON DUPLICATE KEY UPDATE Categoria = VALUES(Categoria)");
    $st->execute([$category, $company_id, '%' . addcslashes($preview['texto'], '%_\\') . '%']);
    audit($bd, $user, 'POS CATEGORIA ' . $category . ' MASIVA ' . $preview['total']);
    return ['ok' => $preview['total']];
}
