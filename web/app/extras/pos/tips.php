<?php
// Voluntary tips: money received for the staff. Posted to a liability account, apart from the invoice.
// FILE: app/extras/pos/tips.php
declare(strict_types=1);

// The liability account of tips; '' means tips are off
function pos_tip_account(PDO $bd): string
{
    $st = $bd->prepare('SELECT CuentaPropina FROM SORI_POS_CONFIG WHERE Empresa = ?');
    $st->execute([company_code($bd)]);
    return trim((string) $st->fetchColumn());
}

// Liability accounts of the year that receive entries
function pos_tip_accounts(PDO $bd): array
{
    $st = $bd->prepare("SELECT TRIM(T100CodCta) AS codigo, TRIM(T100Nombre) AS nombre FROM T100CUENTA
        WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100Movimiento = 'S' AND T100CodCta LIKE '2%' ORDER BY T100CodCta");
    $st->execute([company_code($bd), date('Y')]);
    return $st->fetchAll();
}

function pos_tip_account_save(PDO $bd, string $account): ?string
{
    if ($account !== '' && !in_array($account, array_column(pos_tip_accounts($bd), 'codigo'), true)) {
        return 'La cuenta de propinas debe ser una cuenta de pasivo.';
    }
    $st = $bd->prepare('UPDATE SORI_POS_CONFIG SET CuentaPropina = ? WHERE Empresa = ?');
    $st->execute([$account, company_code($bd)]);
    return null;
}

// Inside the sale transaction: the money received and what is owed to the staff
function pos_tip_save(PDO $bd, string $prefix, string $number, string $shift, string $source, float $value, string $customer): void
{
    require_once __DIR__ . '/../../accounting/accounting.php';
    require_once __DIR__ . '/../../recaudos/recaudo.php';
    $company_id = company_code($bd);
    $year = date('Y');
    $account = pos_tip_account($bd);
    $money = pos_layaway_money_account($bd, $year, $prefix, $source);
    if ($money === '' || !expense_account_ok($bd, $year, $money)) {
        throw new DocError('La forma de pago de la propina no tiene una cuenta contable verificada.');
    }
    if ($account === '' || !expense_account_ok($bd, $year, $account)) {
        throw new DocError('La cuenta de propinas no existe en ' . $year . '.');
    }
    $type = (string) (recaudo_types($bd, $company_id)[0]['codigo'] ?? '');
    if ($type === '') {
        throw new DocError('Falta un tipo de documento de recibo de caja o recaudo activo.');
    }
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) + 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?');
    $st->execute([$company_id, $year, $type]);
    $document = (string) $st->fetchColumn();
    $text = num_legacy($value, 2);
    post_document($bd, $company_id, $year, $type, $document, date('d/m/Y'), 'PROPINA', 'Propina de la venta ' . $prefix . '-' . $number, $text, [
        ['cta' => $money, 'debit' => $text, 'credit' => '0', 'nit' => $customer],
        ['cta' => $account, 'debit' => '0', 'credit' => $text, 'nit' => $customer],
    ]);
    $bd->prepare('INSERT INTO SORI_POS_PROPINA (Empresa, Prefijo, Factura, Turno, Fuente, Valor, Agno, TipoDoc, Documento) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$company_id, $prefix, $number, $shift, $source, $text, $year, $type, $document]);
}

// Inside the annulment of a sale: its tip leaves the books and the shift
function pos_tip_cancel(PDO $bd, string $prefix, string $number): void
{
    $company_id = company_code($bd);
    $st = $bd->prepare('SELECT Agno, TipoDoc, Documento FROM SORI_POS_PROPINA WHERE Empresa = ? AND Prefijo = ? AND Factura = ? FOR UPDATE');
    $st->execute([$company_id, $prefix, $number]);
    $tip = $st->fetch();
    if (!$tip) {
        return;
    }
    $key = [$company_id, $tip['Agno'], $tip['TipoDoc'], $tip['Documento']];
    $bd->prepare("DELETE FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ?")->execute($key);
    $bd->prepare("DELETE FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ? AND T104Aplicacion = 'PROPINA'")->execute($key);
    $bd->prepare('DELETE FROM SORI_POS_PROPINA WHERE Empresa = ? AND Prefijo = ? AND Factura = ?')->execute([$company_id, $prefix, $number]);
}

function pos_tip_of(PDO $bd, string $prefix, string $number): ?array
{
    $st = $bd->prepare('SELECT Fuente, Valor FROM SORI_POS_PROPINA WHERE Empresa = ? AND Prefijo = ? AND Factura = ?');
    $st->execute([company_code($bd), $prefix, $number]);
    return $st->fetch() ?: null;
}

// Tips of a shift: cash and other sources
function pos_shift_tips(PDO $bd, string $shift): array
{
    $st = $bd->prepare("SELECT IF(Fuente = 'contado', 'contado', 'otros'), SUM(" . num_sql('Valor') . ') FROM SORI_POS_PROPINA WHERE Empresa = ? AND Turno = ? GROUP BY 1');
    $st->execute([company_code($bd), $shift]);
    $sums = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['contado' => round((float) ($sums['contado'] ?? 0), 2), 'otros' => round((float) ($sums['otros'] ?? 0), 2)];
}
