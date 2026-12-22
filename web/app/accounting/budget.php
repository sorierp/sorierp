<?php
// FILE: app/accounting/budget.php
declare(strict_types=1);

function budget_account(PDO $bd, string $company, string $year, string $account, bool $lock = false): ?array
{
    $st = $bd->prepare("SELECT T100Nombre, T100Presupuesto FROM T100CUENTA
        WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ? AND T100Movimiento = 'S'" . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$company, $year, $account]);
    return $st->fetch() ?: null;
}

function budget_save(PDO $bd, string $user, string $year, string $account, string $amount): ?string
{
    if (!preg_match('/^\d{1,15}(?:\.\d+)?$/D', $amount) || thousands_point($amount)) {
        return 'Indique un importe igual o mayor que cero.';
    }
    try {
        $amount = num_legacy(round((float) $amount, 2), 2);
    } catch (DocError $ex) {
        return $ex->getMessage();
    }
    $company = company_code($bd);
    $result = in_transaction($bd, function () use ($bd, $company, $year, $account, $amount, $user): array {
        if (budget_account($bd, $company, $year, $account, true) === null) {
            return ['error' => 'La cuenta de movimiento no existe en ese ejercicio.'];
        }
        $bd->prepare('UPDATE T100CUENTA SET T100Presupuesto = ?
              WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ?')
            ->execute([$amount, $company, $year, $account]);
        audit($bd, $user, "PRESUPUESTO $year $account $amount");
        return ['ok' => true];
    }, 'No se pudo guardar el presupuesto.');
    return $result['error'] ?? null;
}
