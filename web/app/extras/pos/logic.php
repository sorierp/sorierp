<?php
// POS (point of sale): cashier shift, cash or credit sale, payment sources, closing count and receipt data.
// FILE: app/extras/pos/logic.php
declare(strict_types=1);

require_once __DIR__ . '/payment_sources.php';
require_once __DIR__ . '/layaway.php';
require_once __DIR__ . '/tips.php';
require_once __DIR__ . '/../../../connectors/contract.php';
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
    $st->execute([company_code($bd), $user]);
    return $st->fetch() ?: null;
}

function pos_shift_open(PDO $bd, string $user, string $base_text, string $request = ''): array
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
        return in_transaction($bd, static function () use ($bd, $user, $base, $company_id, $request): array {
            if (pos_shift_current($bd, $user) !== null) {
                return ['error' => 'Ya tiene un turno abierto.'];
            }
            charge_request_once($bd, $request);
            $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Numero AS UNSIGNED)), 0) + 1 FROM SORI_POS_TURNO WHERE Empresa = ?');
            $st->execute([$company_id]);
            $number = (string) $st->fetchColumn();
            $bd->prepare('INSERT INTO SORI_POS_TURNO (Empresa, Numero, Cajero, Fecha, Hora, Base, Estado) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$company_id, $number, $user, date('d/m/Y'), date('H:i:s'), num_legacy($base, 2), 'A']);
            audit($bd, $user, 'POS TURNO ' . $number . ' ABIERTO');
            return ['ok' => $number];
        }, 'No se pudo abrir el turno. Intente de nuevo.');
    } finally {
        number_unlock($bd, $lock);
    }
}

// Sales of a shift by payment source, leaving out cancelled invoices
function pos_shift_totals(PDO $bd, string $shift): array
{
    $st = $bd->prepare("SELECT p.Fuente, SUM(" . num_sql('p.Valor') . ') AS valor, COUNT(DISTINCT p.Prefijo, p.Factura) AS ventas
        FROM SORI_POS_PAGO p JOIN T604FACTURA f ON f.T604CodEmpresa = p.Empresa AND f.T604Prefijo = p.Prefijo AND f.T604NumFactura = p.Factura
        WHERE p.Empresa = ? AND p.Turno = ? AND COALESCE(f.T604Cancelado, \'N\') <> \'S\' GROUP BY p.Fuente');
    $st->execute([company_code($bd), $shift]);
    $by_source = [];
    $total = 0.0;
    foreach ($st->fetchAll() as $r) {
        $by_source[$r['Fuente']] = (float) $r['valor'];
        $total += (float) $r['valor'];
    }
    $st = $bd->prepare("SELECT COUNT(*) FROM SORI_POS_PAGO p JOIN T604FACTURA f ON f.T604CodEmpresa = p.Empresa AND f.T604Prefijo = p.Prefijo AND f.T604NumFactura = p.Factura
        WHERE p.Empresa = ? AND p.Turno = ? AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND p.Consecutivo = '1'");
    $st->execute([company_code($bd), $shift]);
    return ['fuentes' => $by_source, 'total' => round($total, 2), 'ventas' => (int) $st->fetchColumn()];
}

// Cash given back during the shift: the cash returns of POS sales saved with this shift number.
function pos_shift_returned(PDO $bd, array $shift): float
{
    $st = $bd->prepare('SELECT COALESCE(SUM(ROUND(' . num_sql('h.T611ValorTtFactura') . ", 2) - COALESCE(r.Importe, 0)), 0) FROM T611DOCUMENTO h
        JOIN SORI_POS_DEVOLUCION d ON d.Empresa = h.T611CodEmpresa AND d.Agno = h.T611Agno AND d.Numero = h.T611NumeroDoc
        LEFT JOIN SORI_BONOREINTEGRO r ON r.Empresa = h.T611CodEmpresa AND r.Agno = h.T611Agno AND r.Numero = h.T611NumeroDoc
        WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S' AND h.T611FormaPago = ? AND d.Turno = ?");
    $st->execute([company_code($bd), PAY_CASH, $shift['Numero']]);
    return round((float) $st->fetchColumn(), 2);
}

// Valid cash entries (E) and withdrawals (S) of a shift
function pos_shift_moves(PDO $bd, string $shift): array
{
    $st = $bd->prepare('SELECT Tipo, SUM(' . num_sql('Valor') . ") FROM SORI_POS_VALE WHERE Empresa = ? AND Turno = ? AND Estado = 'A' GROUP BY Tipo");
    $st->execute([company_code($bd), $shift]);
    $by_type = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['E' => round((float) ($by_type['E'] ?? 0), 2), 'S' => round((float) ($by_type['S'] ?? 0), 2)];
}

function pos_cash_total(float $value): string
{
    $text = number_format($value, 2, '.', '');
    if (strlen($text) > 20) {
        throw new DocError('El importe no cabe en la base de datos.');
    }
    return rtrim(rtrim($text, '0'), '.');
}

// Cash expected in the drawer: opening base plus cash sales, layaway payments and cash entries, less cash returned and withdrawn
function pos_shift_expected(PDO $bd, array $shift): float
{
    $totals = pos_shift_totals($bd, (string) $shift['Numero']);
    $moves = pos_shift_moves($bd, (string) $shift['Numero']);
    return round((float) $shift['Base'] + ($totals['fuentes']['contado'] ?? 0.0) - pos_shift_returned($bd, $shift) + $moves['E'] - $moves['S']
        + pos_shift_layaway($bd, (string) $shift['Numero'])['contado'] + pos_shift_tips($bd, (string) $shift['Numero'])['contado'], 2);
}

// Cash counted by denomination: the total and the "denomination:count" text that is saved
function pos_count(array $counts): array
{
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
    return ['total' => (float) $counted, 'texto' => $parts ? implode(',', $parts) : ' '];
}

// Lock the shift row until the transaction ends: a closing never misses what is being saved. False when it is closed.
function pos_shift_lock(PDO $bd, array $shift): bool
{
    $st = $bd->prepare('SELECT Estado FROM SORI_POS_TURNO WHERE Empresa = ? AND Numero = ? FOR UPDATE');
    $st->execute([$shift['Empresa'], $shift['Numero']]);
    return $st->fetchColumn() === 'A';
}

// Run a write on the open shift of the cashier, numbered and inside one transaction
function pos_shift_write(PDO $bd, string $user, string $kind, callable $write, ?string $shift_number = null): array
{
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'No tiene un turno abierto.'];
    }
    if ($shift_number !== null && (string) $shift['Numero'] !== $shift_number) {
        return ['error' => 'El formulario pertenece a otro turno. Vuelva a abrirlo.'];
    }
    $lock = number_lock($bd, $kind, company_code($bd), 'N');
    if ($lock === null) {
        return ['error' => 'No se pudo guardar. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $r = pos_shift_lock($bd, $shift) ? $write($shift) : ['error' => 'El turno ya estaba cerrado.'];
        isset($r['error']) ? $bd->rollBack() : $bd->commit();
        return $r;
    } catch (DocError $ex) {
        $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] pos ' . $kind . ' not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar. Intente de nuevo.'];
    } finally {
        number_unlock($bd, $lock);
    }
}

// Next number of a POS table; the caller holds the named lock
function pos_next_number(PDO $bd, string $table): string
{
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Numero AS UNSIGNED)), 0) + 1 FROM ' . $table . ' WHERE Empresa = ?');
    $st->execute([company_code($bd)]);
    return (string) $st->fetchColumn();
}

// Cash entry (E) or withdrawal (S) without a sale
function pos_vale_save(PDO $bd, string $user, string $type, string $person, string $reason, string $value_text, string $request = '', ?string $shift_number = null): array
{
    if ($type !== 'E' && $type !== 'S') {
        return ['error' => 'El tipo de vale no es válido.'];
    }
    if ($person === '' || text_len($person) > 60) {
        return ['error' => 'Escriba a quién se emite el vale, hasta 60 caracteres.'];
    }
    if ($reason === '' || text_len($reason) > 100) {
        return ['error' => 'Escriba el motivo del vale, hasta 100 caracteres.'];
    }
    $value = money_pos($value_text);
    if ($value === null) {
        return ['error' => 'El valor del vale no es válido.'];
    }
    return pos_shift_write($bd, $user, 'posvale', static function (array $shift) use ($bd, $user, $type, $person, $reason, $value, $request): array {
        $expected = pos_shift_expected($bd, $shift);
        if ($type === 'S' && $value > $expected + 0.005) {
            return ['error' => 'La salida supera el efectivo del cajón: ' . num_format($expected, 2) . '.'];
        }
        charge_request_once($bd, $request);
        $number = pos_next_number($bd, 'SORI_POS_VALE');
        $bd->prepare("INSERT INTO SORI_POS_VALE (Empresa, Numero, Turno, Tipo, Fecha, Hora, Persona, Motivo, Valor, Estado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'A')")
            ->execute([$shift['Empresa'], $number, $shift['Numero'], $type, date('d/m/Y'), date('H:i:s'), $person, $reason, num_legacy($value, 2)]);
        audit($bd, $user, 'POS VALE ' . $number . ' CREADO');
        return ['ok' => $number];
    }, $shift_number);
}

// Annul a voucher of the open shift of the cashier; it stays listed
function pos_vale_annul(PDO $bd, string $user, string $number): array
{
    return pos_shift_write($bd, $user, 'posvale', static function (array $shift) use ($bd, $user, $number): array {
        $vale = pos_vale_get($bd, $number);
        if ($vale === null || $vale['Turno'] !== $shift['Numero'] || $vale['Estado'] !== 'A') {
            return ['error' => 'El vale no se puede anular: debe ser de su turno abierto y estar vigente.'];
        }
        if ($vale['Tipo'] === 'E' && (float) $vale['Valor'] > pos_shift_expected($bd, $shift) + 0.005) {
            return ['error' => 'No se puede anular: el cajón quedaría en negativo.'];
        }
        $bd->prepare("UPDATE SORI_POS_VALE SET Estado = 'X' WHERE Empresa = ? AND Numero = ?")->execute([$shift['Empresa'], $vale['Numero']]);
        audit($bd, $user, 'POS VALE ' . $vale['Numero'] . ' ANULADO');
        return ['ok' => $vale['Numero']];
    });
}

// A voucher with the cashier of its shift
function pos_vale_get(PDO $bd, string $number): ?array
{
    $st = $bd->prepare('SELECT v.*, t.Cajero FROM SORI_POS_VALE v JOIN SORI_POS_TURNO t ON t.Empresa = v.Empresa AND t.Numero = v.Turno WHERE v.Empresa = ? AND v.Numero = ?');
    $st->execute([company_code($bd), $number]);
    return $st->fetch() ?: null;
}

function pos_vales(PDO $bd, string $shift): array
{
    $st = $bd->prepare('SELECT * FROM SORI_POS_VALE WHERE Empresa = ? AND Turno = ? ORDER BY CAST(Numero AS UNSIGNED) DESC');
    $st->execute([company_code($bd), $shift]);
    return $st->fetchAll();
}

// Count of the drawer without closing the shift
function pos_arqueo_save(PDO $bd, string $user, array $counts, string $note, string $request = '', ?string $shift_number = null): array
{
    $count = pos_count($counts);
    if (isset($count['error'])) {
        return $count;
    }
    if (text_len($note) > 100) {
        return ['error' => 'La nota admite hasta 100 caracteres.'];
    }
    return pos_shift_write($bd, $user, 'posarqueo', static function (array $shift) use ($bd, $user, $count, $note, $request): array {
        charge_request_once($bd, $request);
        $expected = pos_shift_expected($bd, $shift);
        $number = pos_next_number($bd, 'SORI_POS_ARQUEO');
        $bd->prepare('INSERT INTO SORI_POS_ARQUEO (Empresa, Numero, Turno, Fecha, Hora, Esperado, Contado, Diferencia, Conteo, Nota) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$shift['Empresa'], $number, $shift['Numero'], date('d/m/Y'), date('H:i:s'), pos_cash_total($expected), pos_cash_total($count['total']),
                pos_cash_total(round($count['total'] - $expected, 2)), $count['texto'], $note === '' ? ' ' : $note]);
        audit($bd, $user, 'POS ARQUEO ' . $number . ' TURNO ' . $shift['Numero']);
        return ['ok' => $number];
    }, $shift_number);
}

function pos_arqueo_get(PDO $bd, string $number): ?array
{
    $st = $bd->prepare('SELECT a.*, t.Cajero FROM SORI_POS_ARQUEO a JOIN SORI_POS_TURNO t ON t.Empresa = a.Empresa AND t.Numero = a.Turno WHERE a.Empresa = ? AND a.Numero = ?');
    $st->execute([company_code($bd), $number]);
    return $st->fetch() ?: null;
}

// The latest closed shifts and cash counts, to reprint them
function pos_history(PDO $bd): array
{
    $shifts = $bd->prepare("SELECT * FROM SORI_POS_TURNO WHERE Empresa = ? AND Estado = 'C' ORDER BY CAST(Numero AS UNSIGNED) DESC LIMIT 100");
    $shifts->execute([company_code($bd)]);
    $counts = $bd->prepare('SELECT a.*, t.Cajero FROM SORI_POS_ARQUEO a JOIN SORI_POS_TURNO t ON t.Empresa = a.Empresa AND t.Numero = a.Turno
        WHERE a.Empresa = ? ORDER BY CAST(a.Numero AS UNSIGNED) DESC LIMIT 100');
    $counts->execute([company_code($bd)]);
    return ['turnos' => $shifts->fetchAll(), 'arqueos' => $counts->fetchAll()];
}

function pos_shift_close(PDO $bd, string $user, array $counts, ?string $shift_number = null): array
{
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'No tiene un turno abierto.'];
    }
    if ($shift_number !== null && (string) $shift['Numero'] !== $shift_number) {
        return ['error' => 'El formulario pertenece a otro turno. Vuelva a abrir el cierre.'];
    }
    $count = pos_count($counts);
    if (isset($count['error'])) {
        return $count;
    }
    $counted = $count['total'];
    $bd->beginTransaction();
    try {
        // Same row lock as an annulment and a voucher: the totals below never miss one saved meanwhile
        pos_shift_lock($bd, $shift);
        $expected = pos_shift_expected($bd, $shift);
        $st = $bd->prepare("UPDATE SORI_POS_TURNO SET Estado = 'C', FechaCierre = ?, HoraCierre = ?, Esperado = ?, Contado = ?, Diferencia = ?, Conteo = ?
            WHERE Empresa = ? AND Numero = ? AND Estado = 'A'");
        $st->execute([date('d/m/Y'), date('H:i:s'), pos_cash_total($expected), pos_cash_total($counted), pos_cash_total(round($counted - $expected, 2)),
            $count['texto'], $shift['Empresa'], $shift['Numero']]);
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
        error_log('ERROR: [1/2] pos shift not closed');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo cerrar el turno. Intente de nuevo.'];
    }
    return ['ok' => (string) $shift['Numero']];
}

// Price list of a line: the one sent, when the user may choose it or the saved table order has it for that product
function pos_line_list(string $code, string $list, array $saved, string $default): string
{
    if ($list !== '' && perm('facturas', 'lista')) {
        return $list;
    }
    foreach ($saved as $l) {
        if ((string) $l['codigo'] === $code && (string) $l['lista'] === $list) {
            return $list;
        }
    }
    return $default;
}

// A price other than the list price, or a discount, needs the group permission.
// $saved holds the lines of a table order: what an authorized user left there stays valid.
function pos_authority_error(PDO $bd, array $items, array $saved = []): ?string
{
    $may_price = perm('pos', 'precio');
    $may_discount = perm('pos', 'descuento');
    $default = doc_line_options($bd)['lista_predeterminada'];
    $product = $bd->prepare('SELECT TRIM(c.T603Nombre) AS nombre, c.T603ActivaValor AS libre, l.T630Valor AS valor FROM T603CONCEPTO c
        LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada
             AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = ?
        WHERE c.T603CodEmpresa = ? AND c.T603Codigo = ? LIMIT 1');
    $agreed = [];
    foreach ($saved as $l) {
        $code = (string) $l['codigo'];
        $agreed[$code]['prices'][] = (float) $l['precio'];
        $agreed[$code]['quantity'] = ($agreed[$code]['quantity'] ?? 0) + (float) $l['cantidad'];
        $agreed[$code]['discount'] = ($agreed[$code]['discount'] ?? 0) + (float) $l['descuento'];
    }
    $sent = [];
    foreach ($items as [$code, $quantity, $price, $discount, $list]) {
        $code = field($code);
        $list = pos_line_list($code, field($list), $saved, $default);
        $product->execute([$list, company_code($bd), $code]);
        $p = $product->fetch();
        if (!$p) {
            continue; // the document validation names the missing product
        }
        $sent[$code]['name'] = $p['nombre'];
        $sent[$code]['quantity'] = ($sent[$code]['quantity'] ?? 0) + (float) $quantity;
        $sent[$code]['discount'] = ($sent[$code]['discount'] ?? 0) + (float) $discount;
        if ($may_price && $p['libre'] === 'S') {
            continue;
        }
        $price = (float) $price;
        $listed = (float) $p['valor'];
        $kept = array_filter($agreed[$code]['prices'] ?? [], static fn($x) => abs($x - $price) < 0.005);
        // The screen shows the list price in cents: 1.005 comes back as 1.01
        if (!$kept && ((abs($price - $listed) >= 0.005 && abs($price - round($listed, 2)) >= 0.001) || $listed <= 0)) {
            return 'No puede cambiar el precio de ' . $p['nombre'] . '.';
        }
    }
    if ($may_discount) {
        return null;
    }
    foreach ($sent as $code => $line) {
        // A saved discount stays while the quantity is not reduced
        if ($line['discount'] >= 0.005 && ($line['discount'] > ($agreed[$code]['discount'] ?? 0) + 0.005
            || $line['quantity'] + 0.001 < ($agreed[$code]['quantity'] ?? 0))) {
            return 'No puede dar descuento en ' . $line['name'] . '.';
        }
    }
    return null;
}

// Cash or credit sale. $items is a list of [code, quantity, price, line discount, price list]; $payments is a list of [source, value]; $received_text is the cash given.
// An empty customer is the configured final consumer. A credit payment method in $term makes it a credit sale: it needs a customer and takes no payments.
function pos_sale(PDO $bd, string $user, array $items, array $payments, string $received_text, string $customer = '', string $seller = '', string $term = '', string $bonus_number = '', string $bonus_text = '', string $table = '', int $table_version = 0, string $tip_text = '', string $tip_source = 'contado', string $request = ''): array
{
    $config = pos_config($bd);
    if ($config === null) {
        return ['error' => 'Falta configurar el prefijo y el consumidor final del POS.'];
    }
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'Abra un turno antes de vender.'];
    }
    $input = ['prefijo' => $config['prefijo'], 'tercero' => $customer === '' ? $config['tercero'] : $customer, 'vendedor' => $seller, 'fecha' => date('d/m/Y'), 'detalle' => 'POS',
        'articulo' => [], 'cantidad' => [], 'valor' => [], 'descuento' => [], 'lista' => []];
    $order = $table !== '' && $table_version > 0 ? pos_table_order($bd, $table) : null;
    $saved = $order !== null && (int) $order['Version'] === $table_version ? (json_decode($order['Lineas'], true) ?: []) : [];
    $denied = pos_authority_error($bd, $items, $saved);
    if ($denied !== null) {
        return ['error' => $denied];
    }
    $default_list = doc_line_options($bd)['lista_predeterminada'];
    foreach ($items as [$code, $quantity, $price, $discount, $list]) {
        $input['articulo'][] = field($code);
        $input['cantidad'][] = field($quantity);
        $input['valor'][] = field($price);
        $input['descuento'][] = field($discount);
        $input['lista'][] = pos_line_list(field($code), field($list), $saved, $default_list);
    }
    $input['pago'] = PAY_CASH;
    if ($term !== '') {
        if (!in_array($term, array_column(pos_terms($bd), 'codigo'), true)) {
            return ['error' => 'El plazo no es válido.'];
        }
        if ($customer === '' || $customer === $config['tercero']) {
            return ['error' => 'Para vender a crédito elija un cliente.'];
        }
        $input['pago'] = $term;
        $payments = [];
    }
    $bonus = 0.0;
    if ($bonus_number !== '' || $bonus_text !== '') {
        if ($term !== '') {
            return ['error' => 'El bono no se usa en ventas a crédito.'];
        }
        $bonus = money_pos($bonus_text);
        if ($bonus_number === '' || $bonus === null) {
            return ['error' => 'Indique el número y el valor del bono.'];
        }
        $input['bono'] = $bonus_number;
        $input['valor_bono'] = num_legacy($bonus, 2);
    }
    $v = doc_validate($bd, $input, company_code($bd), 'facturas', own_lists: true);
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
    if ($term !== '') {
        $by_source = ['credito' => $total];
    }
    if ((!$by_source && $bonus === 0.0) || abs(array_sum($by_source) + $bonus - $total) > 0.005) {
        return ['error' => $bonus > 0 ? 'El bono y los pagos deben sumar el total de la venta: ' . num_format($total, 2) . '.'
            : 'Los pagos deben sumar el total de la venta: ' . num_format($total, 2) . '.'];
    }
    if ($bonus > 0 && count($by_source) > 1) {
        return ['error' => 'Con bono, el resto se paga con una sola fuente.'];
    }
    $tip = 0.0;
    if ($tip_text !== '') {
        $tip = money_pos($tip_text, true);
        if ($tip === null) {
            return ['error' => 'El valor de la propina no es válido.'];
        }
    }
    if ($tip > 0) {
        if (pos_tip_account($bd) === '') {
            return ['error' => 'Las propinas no están activas.'];
        }
        if (!isset(POS_SOURCES[$tip_source])) {
            return ['error' => 'La fuente de la propina no es válida.'];
        }
        if ($term !== '') {
            return ['error' => 'La propina no se usa en ventas a crédito.'];
        }
    }
    $cash = $by_source['contado'] ?? 0.0;
    // What must be received in cash: the cash part of the sale and a tip paid in cash
    $cash_due = round($cash + ($tip_source === 'contado' ? $tip : 0.0), 2);
    $received = $cash_due > 0 ? money_pos($received_text === '' ? (string) $cash_due : $received_text, true) : 0.0;
    if ($received === null) {
        return ['error' => 'El valor recibido no es válido.'];
    }
    if ($received + 0.005 < $cash_due) {
        return ['error' => 'El valor recibido en efectivo es menor que el pago en efectivo.'];
    }
    $split = [];
    if ($bonus > 0) {
        // The voucher invoice posts one money line, so the rest has a single source
        $input['pago'] = !$by_source || $cash > 0 ? PAY_CASH : PAY_BANK;
        $by_source['bono'] = $bonus;
    } elseif ($term === '') {
        foreach ($by_source as $source => $amount) {
            $split[] = [$source === 'contado' ? 'cash' : 'bank', POS_SOURCES[$source], $amount];
        }
        $input['pago'] = $cash * 2 >= $total ? PAY_CASH : PAY_BANK;
    }
    $number = '';
    $after = static function (PDO $bd, string $num) use ($by_source, $shift, $cash, $received, $config, $table, $table_version, $tip, $tip_source, $cash_due, $input, $request, &$number): void {
        // The shift can be closed while the sale is being saved: locked and checked here, the whole sale rolls back
        if (!pos_shift_lock($bd, $shift)) {
            throw new DocError('El turno ya estaba cerrado. La venta no se guardó.');
        }
        charge_request_once($bd, $request);
        $row = $bd->prepare('INSERT INTO SORI_POS_PAGO (Empresa, Prefijo, Factura, Consecutivo, Turno, Fuente, Valor, Recibido, Cambio) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $n = 0;
        foreach ($by_source as $source => $amount) {
            $n++;
            $has_cash_details = $source === 'contado' || ($n === 1 && $cash === 0.0 && $cash_due > 0);
            $row->execute([company_code($bd), $config['prefijo'], $num, (string) $n, $shift['Numero'], $source, num_legacy($amount, 2),
                $has_cash_details ? num_legacy($received, 2) : '0', $has_cash_details ? num_legacy(round($received - $cash_due, 2), 2) : '0']);
        }
        if ($table !== '') {
            pos_table_close($bd, $table, $table_version);
        }
        if ($tip > 0) {
            pos_tip_save($bd, $config['prefijo'], $num, (string) $shift['Numero'], $tip_source, $tip, (string) $input['tercero']);
        }
        $number = $num;
    };
    $r = invoice_save($bd, $user, $input, ['split' => $split ?: null, 'after' => $after, 'lists' => true]);
    if (isset($r['error'])) {
        return $r;
    }
    return ['ok' => ['prefijo' => $config['prefijo'], 'numero' => $r['claves']['k2']], 'aviso' => $r['aviso']];
}

// Payments of a POS invoice, in order
// Credit payment methods, the shortest term first
function pos_terms(PDO $bd): array
{
    return $bd->query("SELECT TRIM(T616Codigo) AS codigo, TRIM(T616Nombre) AS nombre FROM T616TIPOFORMAPAGO WHERE T616Cartera = 'S' ORDER BY CAST(T616DiasInc AS UNSIGNED), T616Codigo")->fetchAll();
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

function pos_category_exists(PDO $bd, string $code, bool $lock = false): bool
{
    $st = $bd->prepare('SELECT Codigo FROM SORI_POS_CATEGORIA WHERE Empresa = ? AND Codigo = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([company_code($bd), $code]);
    return $st->fetchColumn() !== false;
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
        return in_transaction($bd, static function () use ($bd, $user, $company_id, $name): array {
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
            return ['ok' => $code];
        }, 'No se pudo crear la categoría. Intente de nuevo.');
    } finally {
        number_unlock($bd, $lock);
    }
}

// Remove the products of a category, or the category itself with its products
function pos_category_clear(PDO $bd, string $user, string $code, bool $delete): array
{
    return in_transaction($bd, static function () use ($bd, $user, $code, $delete): array {
        if (!pos_category_exists($bd, $code, true)) {
            return ['error' => 'La categoría no existe.'];
        }
        $company_id = company_code($bd);
        $bd->prepare('DELETE FROM SORI_POS_PRODUCTO_CAT WHERE Empresa = ? AND Categoria = ?')->execute([$company_id, $code]);
        if ($delete) {
            $bd->prepare('DELETE FROM SORI_POS_CATEGORIA WHERE Empresa = ? AND Codigo = ?')->execute([$company_id, $code]);
        }
        audit($bd, $user, 'POS CATEGORIA ' . $code . ($delete ? ' BORRADA' : ' VACIADA'));
        return ['ok' => true];
    }, 'No se pudo cambiar la categoría.');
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
    return in_transaction($bd, static function () use ($bd, $user, $company_id, $category, $product): array {
        if (!pos_category_exists($bd, $category, true)) {
            return ['error' => 'La categoría no existe.'];
        }
        $bd->prepare('INSERT INTO SORI_POS_PRODUCTO_CAT (Empresa, Concepto, Categoria) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE Categoria = VALUES(Categoria)')
            ->execute([$company_id, $product, $category]);
        audit($bd, $user, 'POS CATEGORIA ' . $category . ' PRODUCTO ' . $product);
        return ['ok' => true];
    }, 'No se pudo asignar el producto a la categoría.');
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
    $st = $bd->prepare("SELECT COUNT(DISTINCT c.T603Codigo), COUNT(DISTINCT CASE WHEN p.Categoria <> ? THEN c.T603Codigo END)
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
    return in_transaction($bd, static function () use ($bd, $user, $company_id, $category, $preview): array {
        if (!pos_category_exists($bd, $category, true)) {
            return ['error' => 'La categoría no existe.'];
        }
        $st = $bd->prepare("INSERT INTO SORI_POS_PRODUCTO_CAT (Empresa, Concepto, Categoria)
            SELECT DISTINCT T603CodEmpresa, T603Codigo, ? FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Imprimir <> 'N' AND T603Nombre LIKE ?
            ON DUPLICATE KEY UPDATE Categoria = VALUES(Categoria)");
        $st->execute([$category, $company_id, '%' . addcslashes($preview['texto'], '%_\\') . '%']);
        audit($bd, $user, 'POS CATEGORIA ' . $category . ' MASIVA ' . $preview['total']);
        return ['ok' => $preview['total']];
    }, 'No se pudo guardar la asignación masiva.');
}

// Receipt logo: one PNG or JPEG per client, up to 200 KB and 1000 x 1000 pixels
const POS_LOGO_MAX = 200000;

function pos_logo_has(int $client_id): bool
{
    $st = db()->prepare('SELECT 1 FROM sori_logos WHERE cliente_id = ?');
    $st->execute([$client_id]);
    return (bool) $st->fetchColumn();
}

function pos_logo_get(int $client_id): ?array
{
    $st = db()->prepare('SELECT tipo, datos FROM sori_logos WHERE cliente_id = ?');
    $st->execute([$client_id]);
    return $st->fetch() ?: null;
}

// Save the uploaded logo. Returns an error message or null.
function pos_logo_save(int $client_id, array $file): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
        return 'Elija una imagen PNG o JPG de hasta 200 KB.';
    }
    if ((int) $file['size'] > POS_LOGO_MAX) {
        return 'La imagen pesa más de 200 KB.';
    }
    $bytes = (string) file_get_contents((string) $file['tmp_name']);
    $info = @getimagesizefromstring($bytes);
    if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
        return 'La imagen debe ser PNG o JPG.';
    }
    if ($info[0] > 1000 || $info[1] > 1000) {
        return 'La imagen mide más de 1000 x 1000 píxeles.';
    }
    db()->prepare('INSERT INTO sori_logos (cliente_id, tipo, datos) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE tipo = VALUES(tipo), datos = VALUES(datos)')
        ->execute([$client_id, $info['mime'], $bytes]);
    return null;
}

// Send the receipt of a sale to one address through the mail Worker. Returns an error message or null.
function pos_mail_send(PDO $bd, array $mail, string $prefix, string $number, string $to, int $client_id): ?string
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || strlen($to) > 100) {
        return 'Escriba un correo válido.';
    }
    $payments = pos_payments($bd, $prefix, $number);
    $data = $payments ? invoice_forprint($bd, company_code($bd), $prefix, $number) : null;
    if ($data === null) {
        return 'Venta no encontrada.';
    }
    if (($data['factura']['T604Cancelado'] ?? 'N') === 'S') {
        return 'La venta está anulada.';
    }
    require_once __DIR__ . '/receipt_mail.php';
    $logo = pos_logo_get($client_id);
    $company_name = trim((string) ($data['empresa']['T10Nombre'] ?? ''));
    $body = ['para' => $to, 'asunto' => mb_substr('Tirilla ' . $prefix . '-' . $number . ($company_name !== '' ? ' · ' . $company_name : ''), 0, 150),
        'html' => pos_receipt_mail_html($data, $payments, $logo !== null, (string) (pos_config($bd)['tercero'] ?? ''), pos_tip_of($bd, $prefix, $number))];
    if ($logo !== null) {
        $body['logo'] = base64_encode($logo['datos']);
        $body['logo_tipo'] = $logo['tipo'] === 'image/jpeg' ? 'jpg' : 'png';
    }
    try {
        $answer = connector_http('POST', $mail['url'], ['Content-Type: application/json', 'X-Sori-Key: ' . $mail['key']], json_encode($body, JSON_UNESCAPED_UNICODE));
    } catch (RuntimeException) {
        return 'No se pudo conectar con el servicio de correo.';
    }
    return $answer['status'] === 200 ? null : 'El servicio de correo rechazó el envío (' . $answer['status'] . ').';
}
