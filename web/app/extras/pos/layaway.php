<?php
// Layaway: products reserved for a customer and paid in parts. Each payment is an advance in the books; the invoice is made when fully paid.
// FILE: app/extras/pos/layaway.php
declare(strict_types=1);

// Chart account "customer advances" of the Colombian PUC
const POS_ADVANCE_ACCOUNT = '280505';

// Cash and bank accounts of a sale with the POS prefix, or '' when the books have none
function pos_layaway_money_account(PDO $bd, string $year, string $prefix, string $source): string
{
    $column = $source === 'contado' ? 'T620Caja' : 'T620Banco';
    $st = $bd->prepare("SELECT TRIM($column) FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodProceso = '0'
        AND T620TipoTransaccion = ? AND TRIM(COALESCE($column, '')) <> '' ORDER BY T620CodGrupo LIMIT 1");
    $st->execute([company_code($bd), $year, $prefix]);
    return (string) $st->fetchColumn();
}

// The accounting document of one payment (or of giving it back), numbered after the last one of its type
function pos_layaway_entry(PDO $bd, array $layaway, string $source, float $value, ?string $original_account = null): array
{
    // The receipt types leave out the closing type, defined by accounting
    require_once __DIR__ . '/../../accounting/accounting.php';
    require_once __DIR__ . '/../../recaudos/recaudo.php';
    $company_id = company_code($bd);
    $year = date('Y');
    $money = $original_account;
    if ($money === null) {
        $config = pos_config($bd);
        $money = $config === null ? '' : pos_layaway_money_account($bd, $year, $config['prefijo'], $source);
    }
    if ($money === '') {
        throw new DocError('La forma de pago no tiene una cuenta contable verificada.');
    }
    if (!expense_account_ok($bd, $year, $money)) {
        throw new DocError('La cuenta de caja o banco «' . $money . '» no existe en ' . $year . ' o no recibe movimiento.');
    }
    if (!expense_account_ok($bd, $year, $layaway['Cuenta'])) {
        throw new DocError('Falta la cuenta ' . $layaway['Cuenta'] . ' (anticipos de clientes) en el plan de cuentas de ' . $year . '.');
    }
    $type = (string) (recaudo_types($bd, $company_id)[0]['codigo'] ?? '');
    if ($type === '') {
        throw new DocError('Falta un tipo de documento de recibo de caja o recaudo activo.');
    }
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) + 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?');
    $st->execute([$company_id, $year, $type]);
    $number = (string) $st->fetchColumn();
    $text = num_legacy(abs($value), 2);
    [$debit, $credit] = $value > 0 ? [$money, $layaway['Cuenta']] : [$layaway['Cuenta'], $money];
    $nit = trim((string) $layaway['Cliente']);
    post_document($bd, $company_id, $year, $type, $number, date('d/m/Y'), 'APARTADO', ($value > 0 ? 'Abono' : 'Devolución') . ' apartado ' . $layaway['Numero'], $text, [
        ['cta' => $debit, 'debit' => $text, 'credit' => '0', 'nit' => $nit],
        ['cta' => $credit, 'debit' => '0', 'credit' => $text, 'nit' => $nit],
    ]);
    return [$year, $type, $number];
}

// Save one payment row of a layaway on the shift, with its accounting document
function pos_layaway_movement(PDO $bd, string $user, array $layaway, array $shift, string $source, float $value, ?string $original_account = null): void
{
    [$year, $type, $document] = pos_layaway_entry($bd, $layaway, $source, $value, $original_account);
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Consecutivo AS UNSIGNED)), 0) + 1 FROM SORI_POS_ABONO WHERE Empresa = ? AND Apartado = ?');
    $st->execute([company_code($bd), $layaway['Numero']]);
    $bd->prepare('INSERT INTO SORI_POS_ABONO (Empresa, Apartado, Consecutivo, Turno, Fecha, Hora, Fuente, Valor, Agno, TipoDoc, Documento, Usuario) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([company_code($bd), $layaway['Numero'], (string) $st->fetchColumn(), $shift['Numero'], date('d/m/Y'), date('H:i:s'), $source,
            num_legacy($value, 2), $year, $type, $document, $user]);
}

function pos_layaway_paid(PDO $bd, string $number): float
{
    $st = $bd->prepare('SELECT COALESCE(SUM(' . num_sql('Valor') . '), 0) FROM SORI_POS_ABONO WHERE Empresa = ? AND Apartado = ?');
    $st->execute([company_code($bd), $number]);
    return round((float) $st->fetchColumn(), 2);
}

// The caller resolves the company before the transaction to avoid an early snapshot of the drawer.
// The row of an active layaway is locked until the transaction ends.
function pos_layaway_lock(PDO $bd, string $company_id, string $number): array
{
    $st = $bd->prepare('SELECT * FROM SORI_POS_APARTADO WHERE Empresa = ? AND Numero = ? FOR UPDATE');
    $st->execute([$company_id, $number]);
    $layaway = $st->fetch();
    if (!$layaway || $layaway['Estado'] !== 'A') {
        throw new DocError('El apartado no existe o ya se cerró.');
    }
    return $layaway;
}

// Value typed for a payment: an error message or null
function pos_layaway_amount(string $source, string $text, ?float &$value): ?string
{
    $value = money_pos(field($text));
    if (!isset(POS_SOURCES[$source])) {
        return 'La fuente de pago no es válida.';
    }
    return $value === null || $value <= 0 ? 'El valor del abono no es válido.' : null;
}

// $items as in pos_sale: [code, quantity, price, line discount, price list]
function pos_layaway_create(PDO $bd, string $user, array $items, string $customer, string $seller, string $source, string $value_text, string $request = ''): array
{
    $config = pos_config($bd);
    $shift = pos_shift_current($bd, $user);
    if ($config === null || $shift === null) {
        return ['error' => 'Abra un turno antes de apartar.'];
    }
    if ($customer === '' || $customer === $config['tercero']) {
        return ['error' => 'Para apartar elija un cliente.'];
    }
    $error = pos_layaway_amount($source, $value_text, $value);
    if ($error !== null) {
        return ['error' => $error];
    }
    $denied = pos_authority_error($bd, $items);
    if ($denied !== null) {
        return ['error' => $denied];
    }
    $company_id = company_code($bd);
    $input = ['prefijo' => $config['prefijo'], 'tercero' => $customer, 'vendedor' => $seller, 'fecha' => date('d/m/Y'), 'detalle' => 'POS', 'pago' => PAY_CASH,
        'articulo' => [], 'cantidad' => [], 'valor' => [], 'descuento' => [], 'lista' => []];
    foreach ($items as [$code, $quantity, $price, $discount, $list]) {
        $input['articulo'][] = field($code);
        $input['cantidad'][] = field($quantity);
        $input['valor'][] = field($price);
        $input['descuento'][] = field($discount);
        $input['lista'][] = field($list);
    }
    $v = doc_validate($bd, $input, $company_id, 'facturas');
    if (isset($v['error'])) {
        return $v;
    }
    $total = (float) $v['total'];
    if ($value > $total + 0.005) {
        return ['error' => 'El abono supera el total: ' . num_format($total, 2) . '.'];
    }
    $st = $bd->prepare('SELECT T10ValidarCupo, T10ValidarCosto, T10ValidarTiempo, T10ContabilidadBloque FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $cfg = $st->fetch() ?: [];
    if (($cfg['T10ContabilidadBloque'] ?? 'N') === 'S') {
        return ['error' => 'Los apartados requieren contabilización en línea.'];
    }
    $st = $bd->prepare("SELECT T100CodCta FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta LIKE ? AND T100Movimiento = 'S' ORDER BY T100CodCta LIMIT 1");
    $st->execute([$company_id, date('Y'), POS_ADVANCE_ACCOUNT . '%']);
    $account = (string) $st->fetchColumn();
    if ($account === '') {
        return ['error' => 'Falta la cuenta ' . POS_ADVANCE_ACCOUNT . ' (anticipos de clientes) en el plan de cuentas.'];
    }
    return in_transaction($bd, function () use ($bd, $user, $company_id, $v, $cfg, $shift, $seller, $source, $value, $total, $account, $request): array {
        // The company lock goes before any plain read, or the transaction would not see what the tills just saved
        periods_lock($bd, $company_id);
        $error = invoice_verify($bd, $v, $cfg);
        if ($error !== null) {
            return ['error' => $error];
        }
        if (!pos_shift_lock($bd, $shift)) {
            return ['error' => 'El turno ya estaba cerrado.'];
        }
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Numero AS UNSIGNED)), 0) + 1 FROM SORI_POS_APARTADO WHERE Empresa = ?');
        $st->execute([$company_id]);
        $number = (string) $st->fetchColumn();
        charge_request_once($bd, $request);
        $layaway = ['Numero' => $number, 'Cliente' => $v['nit'], 'Cuenta' => $account];
        $bd->prepare("INSERT INTO SORI_POS_APARTADO (Empresa, Numero, Fecha, Hora, Cliente, Vendedor, Total, Cuenta, Estado, Usuario) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'A', ?)")
            ->execute([$company_id, $number, date('d/m/Y'), date('H:i:s'), $v['nit'], $seller, num_legacy($total, 2), $account, $user]);
        $row = $bd->prepare('INSERT INTO SORI_POS_APARTADO_LINEA (Empresa, Numero, Consecutivo, Concepto, Bodega, Lista, Cantidad, Precio, Descuento) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($v['articulos'] as $i => $it) {
            $row->execute([$company_id, $number, (string) ($i + 1), $it['codigo_articulo'], $it['bodega'], $it['lista'],
                num_legacy($it['cantidad'], 2), num_legacy($it['precio'], 4), num_legacy($it['desc_con_iva'], 2)]);
        }
        pos_layaway_movement($bd, $user, $layaway, $shift, $source, min($value, $total));
        audit($bd, $user, 'APARTADO ' . $number . ' CREADO');
        return ['ok' => $number];
    }, 'No se pudo guardar el apartado.');
}

function pos_layaway_pay(PDO $bd, string $user, string $number, string $source, string $value_text, string $request = ''): array
{
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'Abra un turno antes de recibir un abono.'];
    }
    $error = pos_layaway_amount($source, $value_text, $value);
    if ($error !== null) {
        return ['error' => $error];
    }
    $company_id = company_code($bd);
    return in_transaction($bd, function () use ($bd, $user, $company_id, $number, $shift, $source, $value, $request): array {
        $closed = period_locked($bd, $company_id, new DateTimeImmutable('today'));
        if ($closed !== null) {
            return ['error' => $closed];
        }
        $layaway = pos_layaway_lock($bd, $company_id, $number);
        if (!pos_shift_lock($bd, $shift)) {
            return ['error' => 'El turno ya estaba cerrado.'];
        }
        charge_request_once($bd, $request);
        $balance = round((float) $layaway['Total'] - pos_layaway_paid($bd, $number), 2);
        if ($value > $balance + 0.005) {
            return ['error' => 'El abono supera el saldo: ' . num_format($balance, 2) . '.'];
        }
        pos_layaway_movement($bd, $user, $layaway, $shift, $source, min($value, $balance));
        audit($bd, $user, 'APARTADO ' . $number . ' ABONO');
        return ['ok' => $number];
    }, 'No se pudo guardar el abono.');
}

// The customer gives up: every payment goes back through the same source, out of the open shift
function pos_layaway_cancel(PDO $bd, string $user, string $number): array
{
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'Abra un turno antes de anular un apartado.'];
    }
    $company_id = company_code($bd);
    return in_transaction($bd, function () use ($bd, $user, $company_id, $number, $shift): array {
        $closed = period_locked($bd, $company_id, new DateTimeImmutable('today'));
        if ($closed !== null) {
            return ['error' => $closed];
        }
        $layaway = pos_layaway_lock($bd, $company_id, $number);
        if (!pos_shift_lock($bd, $shift)) {
            return ['error' => 'El turno ya estaba cerrado.'];
        }
        $paid = num_sql('p.Valor');
        $st = $bd->prepare("SELECT p.Fuente, $paid AS Valor,
                (SELECT MIN(TRIM(m.T106CodCta)) FROM T104DOCUMENTO h JOIN T106MOVIMIENTO m
                   ON m.T106CodEmpresa = h.T104CodEmpresa AND m.T106Agno = h.T104Agno
                  AND m.T106CodTipoDoc = h.T104CodTipoDoc AND m.T106NumeroDoc = h.T104NumeroDoc
                 WHERE h.T104CodEmpresa = p.Empresa AND h.T104Agno = p.Agno AND h.T104CodTipoDoc = p.TipoDoc
                   AND h.T104NumeroDoc = p.Documento AND h.T104Aplicacion = 'APARTADO' AND h.T104Anulado = 'N'
                   AND " . num_sql('m.T106ValorDebito') . " = $paid
                 HAVING COUNT(*) = 1) AS Cuenta
            FROM SORI_POS_ABONO p WHERE p.Empresa = ? AND p.Apartado = ? AND $paid > 0
            ORDER BY CAST(p.Consecutivo AS UNSIGNED)");
        $st->execute([$company_id, $number]);
        $payments = $st->fetchAll();
        $cash = 0.0;
        foreach ($payments as $payment) {
            if ($payment['Fuente'] === 'contado') {
                $cash += (float) $payment['Valor'];
            }
        }
        if ($cash > 0) {
            $expected = pos_shift_expected($bd, $shift);
            if (round($cash, 2) > $expected + 0.005) {
                return ['error' => 'La devolución del apartado supera el efectivo del cajón: ' . num_format($expected, 2) . '.'];
            }
        }
        foreach ($payments as $payment) {
            if ($payment['Cuenta'] === null || $payment['Cuenta'] === '') {
                throw new DocError('No se pudo identificar la cuenta del asiento original del abono.');
            }
            pos_layaway_movement($bd, $user, $layaway, $shift, $payment['Fuente'], -round((float) $payment['Valor'], 2), $payment['Cuenta']);
        }
        $bd->prepare("UPDATE SORI_POS_APARTADO SET Estado = 'X' WHERE Empresa = ? AND Numero = ?")->execute([company_code($bd), $number]);
        audit($bd, $user, 'APARTADO ' . $number . ' ANULADO');
        return ['ok' => $number];
    }, 'No se pudo anular el apartado.');
}

// Invoice a fully paid layaway at the agreed prices. The advances pay it and the products leave the stock.
function pos_layaway_finish(PDO $bd, string $user, string $number): array
{
    $config = pos_config($bd);
    $shift = pos_shift_current($bd, $user);
    if ($config === null || $shift === null) {
        return ['error' => 'Abra un turno antes de facturar.'];
    }
    $layaway = pos_layaway_get($bd, $number);
    if ($layaway === null || $layaway['Estado'] !== 'A') {
        return ['error' => 'El apartado no existe o ya se cerró.'];
    }
    $total = (float) $layaway['Total'];
    if (abs($total - $layaway['abonado']) > 0.005) {
        return ['error' => 'El apartado todavía tiene saldo: ' . num_format($total - $layaway['abonado'], 2) . '.'];
    }
    $st = $bd->prepare("SELECT COUNT(*) FROM T625VENDEDOR WHERE T625Codigo = ? AND T625Activo = 'S'");
    $st->execute([trim((string) $layaway['Vendedor'])]);
    $input = ['prefijo' => $config['prefijo'], 'tercero' => trim((string) $layaway['Cliente']), 'vendedor' => (int) $st->fetchColumn() ? trim((string) $layaway['Vendedor']) : '',
        'fecha' => date('d/m/Y'), 'detalle' => 'POS APARTADO ' . $number, 'pago' => PAY_CASH,
        'articulo' => [], 'cantidad' => [], 'valor' => [], 'descuento' => [], 'lista' => [], 'bodega' => []];
    foreach ($layaway['lineas'] as $line) {
        $input['articulo'][] = $line['Concepto'];
        $input['cantidad'][] = (string) (float) $line['Cantidad'];
        $input['valor'][] = num_legacy((float) $line['Precio'], 4);
        $input['descuento'][] = num_legacy((float) $line['Descuento'], 2);
        $input['lista'][] = $line['Lista'];
        $input['bodega'][] = $line['Bodega'];
    }
    $invoice = '';
    $after = static function (PDO $bd, string $num) use ($user, $number, $shift, $config, $total, &$invoice): void {
        $st = $bd->prepare("UPDATE SORI_POS_APARTADO SET Estado = 'F', Prefijo = ?, Factura = ? WHERE Empresa = ? AND Numero = ? AND Estado = 'A'");
        $st->execute([$config['prefijo'], $num, company_code($bd), $number]);
        if ($st->rowCount() !== 1) {
            throw new DocError('El apartado ya se había cerrado. La factura no se guardó.');
        }
        if (!pos_shift_lock($bd, $shift)) {
            throw new DocError('El turno ya estaba cerrado. La factura no se guardó.');
        }
        $bd->prepare("INSERT INTO SORI_POS_PAGO (Empresa, Prefijo, Factura, Consecutivo, Turno, Fuente, Valor, Recibido, Cambio) VALUES (?, ?, ?, '1', ?, 'apartado', ?, '0', '0')")
            ->execute([company_code($bd), $config['prefijo'], $num, $shift['Numero'], num_legacy($total, 2)]);
        audit($bd, $user, 'APARTADO ' . $number . ' FACTURADO ' . $config['prefijo'] . '-' . $num);
        $invoice = $num;
    };
    $r = invoice_save($bd, $user, $input, ['after' => $after, 'agreed' => true,
        'advance' => ['cuenta' => $layaway['Cuenta'], 'importe' => $total, 'apartado' => $number]]);
    return isset($r['error']) ? $r : ['ok' => ['prefijo' => $config['prefijo'], 'numero' => $r['claves']['k2']], 'aviso' => $r['aviso']];
}

// One layaway with its customer name, lines, payments and amount paid
function pos_layaway_get(PDO $bd, string $number): ?array
{
    $company_id = company_code($bd);
    $st = $bd->prepare('SELECT a.*, ' . contact_name('t') . ' AS nombre FROM SORI_POS_APARTADO a
        LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = a.Empresa AND t.T12Nit = a.Cliente WHERE a.Empresa = ? AND a.Numero = ?');
    $st->execute([$company_id, $number]);
    $layaway = $st->fetch();
    if (!$layaway) {
        return null;
    }
    $st = $bd->prepare('SELECT l.*, (SELECT TRIM(c.T603Nombre) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = l.Empresa AND c.T603Codigo = l.Concepto ORDER BY c.T603CodTemporada LIMIT 1) AS nombre
        FROM SORI_POS_APARTADO_LINEA l WHERE l.Empresa = ? AND l.Numero = ? ORDER BY CAST(l.Consecutivo AS UNSIGNED)');
    $st->execute([$company_id, $number]);
    $layaway['lineas'] = $st->fetchAll();
    $st = $bd->prepare('SELECT * FROM SORI_POS_ABONO WHERE Empresa = ? AND Apartado = ? ORDER BY CAST(Consecutivo AS UNSIGNED)');
    $st->execute([$company_id, $number]);
    $layaway['abonos'] = $st->fetchAll();
    $layaway['abonado'] = pos_layaway_paid($bd, $number);
    return $layaway;
}

// Every active layaway first, then the last 200 closed ones
function pos_layaway_list(PDO $bd): array
{
    $active = $bd->prepare("SELECT COUNT(*) FROM SORI_POS_APARTADO WHERE Empresa = ? AND Estado = 'A'");
    $active->execute([company_code($bd)]);
    $st = $bd->prepare('SELECT a.Numero, a.Fecha, a.Cliente, a.Total, a.Estado, a.Prefijo, a.Factura, ' . contact_name('t') . ' AS nombre,
            (SELECT COALESCE(SUM(' . num_sql('p.Valor') . '), 0) FROM SORI_POS_ABONO p WHERE p.Empresa = a.Empresa AND p.Apartado = a.Numero) AS abonado
        FROM SORI_POS_APARTADO a LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = a.Empresa AND t.T12Nit = a.Cliente
        WHERE a.Empresa = ? ORDER BY a.Estado = \'A\' DESC, CAST(a.Numero AS UNSIGNED) DESC LIMIT ' . ((int) $active->fetchColumn() + 200));
    $st->execute([company_code($bd)]);
    return $st->fetchAll();
}

// Layaway money of a shift, net of what was given back: cash and other sources
function pos_shift_layaway(PDO $bd, string $shift): array
{
    $st = $bd->prepare("SELECT IF(Fuente = 'contado', 'contado', 'otros'), SUM(" . num_sql('Valor') . ') FROM SORI_POS_ABONO WHERE Empresa = ? AND Turno = ? GROUP BY 1');
    $st->execute([company_code($bd), $shift]);
    $sums = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['contado' => round((float) ($sums['contado'] ?? 0), 2), 'otros' => round((float) ($sums['otros'] ?? 0), 2)];
}
