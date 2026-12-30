<?php
// Prepaid vouchers are issued against a payment and an explicit liability account.
// FILE: app/bonos/bono.php
declare(strict_types=1);

// Customer advances: what the business owes a customer who left a balance
const CUSTOMER_BALANCE_ACCOUNT = '280505';

// The first account of customer advances that takes movements in that year, or null
function customer_balance_account(PDO $bd, string $company, string $year): ?string
{
    $st = $bd->prepare("SELECT T100CodCta FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta LIKE ? AND T100Movimiento = 'S' ORDER BY T100CodCta LIMIT 1");
    $st->execute([$company, $year, CUSTOMER_BALANCE_ACCOUNT . '%']);
    $account = $st->fetchColumn();
    return $account === false ? null : (string) $account;
}

function bonus_issue(PDO $bd, string $user, array $input): array
{
    $company = company_code($bd);
    [$day, $error] = expense_checkbase($bd, $company, $input, true);
    if ($error !== null) {
        return ['error' => $error];
    }
    $year = $day->format('Y');
    $date = $day->format('d/m/Y');
    $customer = field($input['tercero'] ?? '');
    if (text_len($customer) > 15 || expense_one($bd, "SELECT 1 FROM T13TERCEROPORTIPO
        WHERE T13CodEmpresa = ? AND T13Nit = ? AND T13CodTipoTer = '1'", [$company, $customer]) === null) {
        return ['error' => 'Elija un cliente registrado.'];
    }
    $type = field($input['tipo'] ?? '');
    if (!in_array($type, array_column(recaudo_types($bd, $company), 'codigo'), true)) {
        return ['error' => 'Elija un tipo activo de recibo de caja o recaudo.'];
    }
    $bank = field($input['cuenta'] ?? '');
    $liability = field($input['pasivo'] ?? '');
    $center = field($input['centro'] ?? '');
    $center = $center === '' ? '00' : $center;
    if (!str_starts_with($bank, '11') || !expense_account_ok($bd, $year, $bank)
        || !str_starts_with($liability, '2') || !expense_account_ok($bd, $year, $liability)) {
        return ['error' => 'Indique cuentas de movimiento válidas de caja o banco y de pasivo.'];
    }
    if (text_len($center) > 6 || expense_one($bd,
        'SELECT 1 FROM T24CENTROCOSTO WHERE T24CodEmpresa = ? AND T24CodCentro = ?', [$company, $center]) === null) {
        return ['error' => 'Centro de costo no válido.'];
    }
    $cents = accounting_cents(field($input['valor'] ?? ''));
    if ($cents === null || $cents <= 0) {
        return ['error' => 'Indique un valor mayor que cero con hasta dos decimales.'];
    }
    if ($cents > MONEY_MAX * 100) {
        return ['error' => 'El valor del bono supera ' . MONEY_LIMIT . '.'];
    }
    $value = num_legacy($cents / 100, 2);
    $audit_user = $user;
    $user = substr($user, 0, 20);
    return in_transaction($bd, function () use ($bd, $user, $audit_user, $company, $day, $year, $date, $customer, $type, $bank, $liability, $center, $value, $input): array {
        $closed = period_locked($bd, $company, $day);
        if ($closed !== null) {
            return ['error' => $closed];
        }
        charge_request_once($bd, field($input['solicitud'] ?? ''));
        $last = (int) expense_one($bd, 'SELECT MAX(CAST(T709Numero AS UNSIGNED)) FROM T709BONO WHERE T709CodEmpresa = ?', [$company]);
        $last_entry = (int) expense_one($bd, 'SELECT MAX(CAST(T104NumeroDoc AS UNSIGNED)) FROM T104DOCUMENTO
            WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?', [$company, $year, $type]);
        $number = (string) (max($last, $last_entry) + 1);
        if (strlen($number) > 5) {
            return ['error' => 'Se agotó la numeración de bonos.'];
        }
        $bd->prepare("INSERT INTO T709BONO
            (T709CodEmpresa,T709Numero,T709Fecha,T709Hora,T709Tipo,T709Valor,T709Usuario,T709CodCliente)
            VALUES (?,?,?,?,'PREPAGADO',?,?,?)")->execute([$company, $number, $date, date('H:i:s'), $value, $user, $customer]);
        $detail = "Emisión bono $number";
        post_document($bd, $company, $year, $type, $number, $date, 'BONO', $detail, $value, [
            ['cta' => $bank, 'debit' => $value, 'credit' => '0', 'nit' => $customer, 'center' => $center],
            ['cta' => $liability, 'debit' => '0', 'credit' => $value, 'nit' => $customer, 'center' => $center],
        ]);
        audit($bd, $audit_user, "BONO $number ASIENTO $year-$type-$number");
        return ['claves' => ['k0' => $company, 'k1' => $number]];
    }, 'No se pudo emitir el bono.');
}

function bonus_payment_codes_sql(): string
{
    return "(SELECT T616Codigo FROM T616TIPOFORMAPAGO WHERE TRIM(T616Nombre) = 'BONO')";
}

function bonus_applied_sql(): string
{
    $codes = bonus_payment_codes_sql();
    $first = num_sql('f.T604TotalFormaPago1');
    $second = num_sql('f.T604TotalFormaPago2');
    return "((SELECT COALESCE(SUM(CASE WHEN f.T604NumAbono1 = b.T709Numero AND f.T604CodFormaPago IN $codes
                THEN $first ELSE 0 END
                + CASE WHEN f.T604NumAbono2 = b.T709Numero AND f.T604CodFormaPago2 IN $codes
                THEN $second ELSE 0 END), 0)
        FROM T604FACTURA f WHERE f.T604CodEmpresa = b.T709CodEmpresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
        AND (f.T604NumAbono1 = b.T709Numero OR f.T604NumAbono2 = b.T709Numero))
        - (SELECT COALESCE(SUM(r.Importe), 0) FROM SORI_BONOREINTEGRO r
           JOIN T611DOCUMENTO h ON h.T611CodEmpresa = r.Empresa AND h.T611Agno = r.Agno
             AND h.T611NumeroDoc = r.Numero AND h.T611TipoTransaccion = '6'
           WHERE r.Empresa = b.T709CodEmpresa AND r.Bono = b.T709Numero AND COALESCE(h.T611Anular, 'N') <> 'S'))";
}

// The invoice transaction is open and has locked the company's posting period.
function bonus_for_invoice(PDO $bd, array $invoice, string $number, string $input_value): array
{
    if (!preg_match('/^\d{1,12}(?:\.\d+)?$/D', $input_value) || thousands_point($input_value) || round((float) $input_value, 2) < 0.01
        || round((float) $input_value, 2) > $invoice['total']) {
        throw new DocError('El valor del bono debe ser mayor que cero y menor o igual al total de la factura.');
    }
    if (!preg_match('/^\d{1,5}$/D', $number) || !in_array($invoice['pago'], [PAY_CASH, PAY_BANK], true) || $invoice['credito']) {
        throw new DocError('Indique el bono y seleccione efectivo o banco para el importe restante.');
    }
    if ($invoice['retencion'] > 0) {
        throw new DocError('Por ahora el bono solo se aplica a facturas sin retenciones.');
    }
    $codes = $bd->query('SELECT T616Codigo FROM T616TIPOFORMAPAGO WHERE T616Codigo IN ' . bonus_payment_codes_sql()
        . " AND T616Cartera = 'N' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    if (count($codes) !== 1) {
        throw new DocError('Configure una sola forma de pago BONO sin cartera.');
    }
    $st = $bd->prepare("SELECT T709CodCliente,T709Tipo,T709Fecha,T709Valor FROM T709BONO
        WHERE T709CodEmpresa = ? AND T709Numero = ? FOR UPDATE");
    $st->execute([$invoice['empresa_id'], $number]);
    $bonus = $st->fetch();
    $issued = $bonus ? expense_date(field($bonus['T709Fecha'])) : null;
    if (!$bonus || $bonus['T709Tipo'] !== 'PREPAGADO' || field($bonus['T709CodCliente']) !== $invoice['nit']
        || $issued === null || $issued > $invoice['d']) {
        throw new DocError('El bono prepagado no está disponible para el cliente y la fecha de la factura.');
    }
    $st = $bd->prepare('SELECT ' . bonus_applied_sql() . ' FROM T709BONO b WHERE b.T709CodEmpresa = ? AND b.T709Numero = ?');
    $st->execute([$invoice['empresa_id'], $number]);
    $value = round((float) $input_value, 2);
    if (round((float) $bonus['T709Valor'] - (float) $st->fetchColumn(), 2) < $value) {
        throw new DocError('El saldo disponible del bono es insuficiente.');
    }
    // A voucher left by a return records its account; an issued one is read from its own document
    $st = $bd->prepare('SELECT Cuenta FROM SORI_BONOSALDO WHERE Empresa = ? AND Bono = ?');
    $st->execute([$invoice['empresa_id'], $number]);
    $accounts = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$accounts) {
        $st = $bd->prepare("SELECT m.T106CodCta FROM T104DOCUMENTO h JOIN T106MOVIMIENTO m
            ON m.T106CodEmpresa = h.T104CodEmpresa AND m.T106Agno = h.T104Agno
            AND m.T106CodTipoDoc = h.T104CodTipoDoc AND m.T106NumeroDoc = h.T104NumeroDoc
            WHERE h.T104CodEmpresa = ? AND h.T104Agno = ? AND h.T104NumeroDoc = ?
            AND h.T104Aplicacion = 'BONO' AND h.T104Anulado = 'N' AND m.T106CodCta LIKE '2%'
            AND " . num_sql('m.T106ValorCredito') . ' = ? LIMIT 2');
        $st->execute([$invoice['empresa_id'], $issued->format('Y'), $number, $bonus['T709Valor']]);
        $accounts = $st->fetchAll(PDO::FETCH_COLUMN);
    }
    if (count($accounts) !== 1 || !expense_account_ok($bd, $invoice['d']->format('Y'), $accounts[0])) {
        throw new DocError('La cuenta de pasivo del bono no está disponible para este ejercicio.');
    }
    return ['numero' => $number, 'importe' => $value, 'cuenta' => $accounts[0], 'forma' => $codes[0],
        'restante' => round($invoice['total'] - $value, 2)];
}

function bonus_invoice_refund(PDO $bd, string $company, string $prefix, string $number, array $invoice, DateTimeImmutable $date, float $value): array
{
    $first = !empty($invoice['bono_primario']);
    $bonus_number = field($invoice[$first ? 'T604NumAbono1' : 'T604NumAbono2']);
    $amount = (float) $invoice[$first ? 'T604TotalFormaPago1' : 'T604TotalFormaPago2'];
    $remaining = $first ? 0.0 : (float) $invoice['T604TotalFormaPago1'];
    $payment = field($invoice['T604CodFormaPago']);
    $total = (float) $invoice['T604Total'];
    if ($amount <= 0 || $remaining < 0 || round($amount + $remaining, 2) !== $total
        || (!$first && !in_array($payment, [PAY_CASH, PAY_BANK], true))) {
        throw new DocError('No se pudo identificar el pago original de la factura con bono.');
    }
    $sale_date = expense_date(field($invoice['T604Fecha']));
    $st = $bd->prepare("SELECT 1 FROM T709BONO WHERE T709CodEmpresa = ? AND T709Numero = ?
        AND T709Tipo = 'PREPAGADO' AND T709CodCliente = ? FOR UPDATE");
    $st->execute([$company, $bonus_number, $invoice['T604CodTercero']]);
    if ($sale_date === null || !$st->fetchColumn()) {
        throw new DocError('La devolución requiere un bono prepagado registrado por Sori.');
    }
    $st = $bd->prepare("SELECT TRIM(m.T106Referencia) AS referencia, m.T106CodCta AS cuenta, " . num_sql('m.T106ValorDebito') . " AS valor
        FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno
        AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
        WHERE m.T106CodEmpresa = ? AND m.T106Agno = ? AND m.T106NumeroDoc = ? AND m.T106SubNumeroDoc = ?
          AND m.T106Nit = ? AND h.T104Fecha = ? AND h.T104Aplicacion = 'FACTURACIO' AND h.T104Anulado = 'N'");
    $st->execute([$company, $sale_date->format('Y'), $number, 'SORI:SALE:' . $prefix, $invoice['T604CodTercero'], $invoice['T604Fecha']]);
    $entries = $st->fetchAll();
    $accounts = [];
    foreach (['bono' => [$bonus_number, $amount], 'dinero' => ['', $remaining]] as $key => [$reference, $paid]) {
        if ($paid === 0.0) {
            continue;
        }
        $match = array_values(array_filter($entries, static fn(array $line): bool =>
            $line['referencia'] === $reference && (float) $line['valor'] === $paid));
        if (count($match) !== 1 || !expense_account_ok($bd, $date->format('Y'), $match[0]['cuenta'])) {
            throw new DocError('Las cuentas del asiento original no están disponibles para el reintegro.');
        }
        $accounts[$key] = $match[0]['cuenta'];
    }
    $return_total = num_sql('h.T611ValorTtFactura');
    $st = $bd->prepare("SELECT COUNT(*) AS notas, COUNT(r.Numero) AS reintegros,
            COALESCE(SUM($return_total), 0) AS total,
            COALESCE(SUM(r.Importe), 0) AS bono
        FROM T611DOCUMENTO h LEFT JOIN SORI_BONOREINTEGRO r ON r.Empresa = h.T611CodEmpresa
            AND r.Agno = h.T611Agno AND r.Numero = h.T611NumeroDoc AND r.Bono = ?
        WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
            AND h.T611Prefijo = ? AND h.T611NumFactura = ?");
    $st->execute([$bonus_number, $company, $prefix, $number]);
    $prior = $st->fetch();
    $previous_bonus = (float) $prior['bono'];
    $previous_total = (float) $prior['total'];
    $previous_cash = round($previous_total - $previous_bonus, 2);
    $accumulated = round($previous_total + $value, 2);
    if ((int) $prior['notas'] !== (int) $prior['reintegros'] || $value <= 0 || $accumulated > $total
        || $previous_bonus < 0 || $previous_bonus > $amount || $previous_cash < 0 || $previous_cash > $remaining) {
        throw new DocError('El reintegro supera lo pagado o tiene devoluciones previas sin conciliar.');
    }
    // Prorate the cumulative refund in cents. Integer division implements rounding up at half a cent.
    $st = $bd->prepare('SELECT (2 * CAST(? AS DECIMAL(20,0)) * CAST(? AS DECIMAL(20,0)) + CAST(? AS DECIMAL(20,0)))
        DIV (2 * CAST(? AS DECIMAL(20,0)))');
    $cents = static fn(float $pesos): string => str_replace('.', '', number_format($pesos, 2, '.', ''));
    $total_cents = $cents($total);
    $st->execute([$cents($accumulated), $cents($amount), $total_cents, $total_cents]);
    $bonus_refund = round((int) $st->fetchColumn() / 100 - $previous_bonus, 2);
    $cash_refund = round($value - $bonus_refund, 2);
    if ($bonus_refund < 0 || $cash_refund < 0 || round($previous_bonus + $bonus_refund, 2) > $amount
        || round($previous_cash + $cash_refund, 2) > $remaining) {
        throw new DocError('El reintegro supera el importe original de un medio de pago.');
    }
    return ['numero' => $bonus_number, 'importe' => $bonus_refund, 'restante' => $cash_refund,
        'cuentas' => $accounts, 'pago' => $payment, 'total' => $value];
}

// Cancel a voucher that nobody has used: it keeps its number with value zero and its entry is removed
function bonus_cancel(PDO $bd, string $user, array $input): array
{
    $company = company_code($bd);
    $number = field($input['k1'] ?? '');
    return in_transaction($bd, static function () use ($bd, $user, $company, $number): array {
        periods_lock($bd, $company);
        $st = $bd->prepare('SELECT * FROM T709BONO WHERE T709CodEmpresa = ? AND T709Numero = ? FOR UPDATE');
        $st->execute([$company, $number]);
        $b = $st->fetch();
        if (!$b) {
            return ['error' => 'El bono no existe.'];
        }
        if ($b['T709Tipo'] === 'ANULADO') {
            return ['error' => 'El bono ya está anulado.'];
        }
        $st = $bd->prepare('SELECT 1 FROM SORI_BONOSALDO WHERE Empresa = ? AND Bono = ?');
        $st->execute([$company, $number]);
        if ($b['T709Tipo'] !== 'PREPAGADO' || $st->fetchColumn()) {
            return ['error' => 'Solo se anula un bono prepagado. Un saldo a favor de una devolución no se anula.'];
        }
        $st = $bd->prepare('SELECT ' . bonus_applied_sql() . ' FROM T709BONO b WHERE b.T709CodEmpresa = ? AND b.T709Numero = ?');
        $st->execute([$company, $number]);
        if (round((float) $st->fetchColumn(), 2) != 0.0) {
            return ['error' => 'El bono ya se usó en una factura y no se puede anular.'];
        }
        $date = expense_date(trim((string) $b['T709Fecha']));
        if ($date === null) {
            return ['error' => 'La fecha del bono no es válida.'];
        }
        $locked = period_locked($bd, $company, $date);
        if ($locked !== null) {
            return ['error' => $locked];
        }
        $st = $bd->prepare("SELECT T104CodTipoDoc FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104NumeroDoc = ?
            AND T104Aplicacion = 'BONO' AND COALESCE(T104Anulado, 'N') <> 'S' FOR UPDATE");
        $st->execute([$company, $date->format('Y'), $number]);
        $types = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($types) > 1) {
            return ['error' => 'No se pudo identificar el asiento del bono.'];
        }
        if ($types) {
            money_entry_void($bd, $company, $date->format('Y'), $types[0], $number);
        }
        $bd->prepare("UPDATE T709BONO SET T709Tipo = 'ANULADO', T709Valor = '0' WHERE T709CodEmpresa = ? AND T709Numero = ?")->execute([$company, $number]);
        audit($bd, $user, "ANULADO BONO $number");
        return ['aviso' => 'El bono quedó anulado.' . ($types ? '' : ' No se encontró su asiento: revise Contabilidad.')];
    }, 'No se pudo anular el bono.');
}
