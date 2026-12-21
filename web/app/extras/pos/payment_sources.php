<?php
// Shared payment sources and stored POS payments.
// FILE: app/extras/pos/payment_sources.php
declare(strict_types=1);

const POS_SOURCES = ['contado' => 'Contado', 'nequi' => 'Nequi', 'bancolombia' => 'Bancolombia', 'daviplata' => 'Daviplata', 'bbva' => 'BBVA',
    'cuenta_corriente' => 'Cuenta corriente', 'tarjeta_credito' => 'Tarjeta crédito', 'tarjeta_debito' => 'Tarjeta débito', 'bre_b' => 'Bre-B', 'otros' => 'Otros'];
// Names printed on the receipt and the closing report: the payment sources plus the credit sale, which is not a source
const POS_LABELS = POS_SOURCES + ['credito' => 'Crédito', 'bono' => 'Bono', 'apartado' => 'Apartado'];
function pos_payments(PDO $bd, string $prefix, string $number, ?string $company = null): array
{
    $st = $bd->prepare('SELECT Fuente, Valor, Recibido, Cambio, Turno FROM SORI_POS_PAGO WHERE Empresa = ? AND Prefijo = ? AND Factura = ? ORDER BY CAST(Consecutivo AS UNSIGNED)');
    $st->execute([$company ?? company_code($bd), $prefix, $number]);
    return $st->fetchAll();
}

function pos_tip_of(PDO $bd, string $prefix, string $number, ?string $company = null): ?array
{
    $st = $bd->prepare('SELECT Fuente, Valor FROM SORI_POS_PROPINA WHERE Empresa = ? AND Prefijo = ? AND Factura = ?');
    $st->execute([$company ?? company_code($bd), $prefix, $number]);
    return $st->fetch() ?: null;
}
