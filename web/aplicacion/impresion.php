<?php
// SORI imprime: la factura de venta en tres formatos (carta, media carta y POST), con la pantalla de la registradora.
// Sigue el programa anterior: el botón Imprimir pregunta el valor recibido y muestra el cambio cuando la empresa maneja registradora,
// marca la factura como impresa (T604Impresa = 'S') y guarda una línea de auditoría de tipo 5 (Imprimió).
// FILE: aplicacion/impresion.php
declare(strict_types=1);

const FORMATOS_FACTURA = ['post' => 'POST (tirilla de 80 mm)', 'media' => 'Media carta', 'carta' => 'Carta'];

// La factura con su empresa, cliente, líneas y resolución, lista para imprimir. Null si no existe.
function factura_para_imprimir(PDO $bd, string $empresa_id, string $prefijo, string $numero): ?array
{
    $st = $bd->prepare('SELECT f.*, TRIM(p.T616Nombre) AS forma_pago_nombre, TRIM(v.T625Nombre) AS vendedor_nombre
        FROM T604FACTURA f LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
        WHERE f.T604CodEmpresa = ? AND f.T604Prefijo = ? AND f.T604NumFactura = ?');
    $st->execute([$empresa_id, $prefijo, $numero]);
    $factura = $st->fetch();
    if (!$factura) {
        return null;
    }
    $st = $bd->prepare('SELECT * FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$empresa_id]);
    $empresa = $st->fetch() ?: [];
    $st = $bd->prepare('SELECT T12Nit, ' . tercero_nombre('t') . ' AS nombre, TRIM(T12Direccion) AS direccion, TRIM(T12Telefono) AS telefono FROM T12TERCERO t WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$empresa_id, $factura['T604CodTercero']]);
    $cliente = $st->fetch() ?: ['T12Nit' => $factura['T604CodTercero'], 'nombre' => '', 'direccion' => '', 'telefono' => ''];
    $st = $bd->prepare("SELECT l.T605CodConcepto AS codigo, l.T605Cantidad AS cantidad, l.T605Valor AS valor, l.T605ValorIVA AS iva, l.T605Descuento AS descuento, l.T605PorcIVA AS tarifa,
            (SELECT TRIM(c.T603Nombre) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = l.T605CodEmpresa AND c.T603Codigo = l.T605CodConcepto ORDER BY c.T603CodTemporada LIMIT 1) AS nombre
        FROM T605FACTURADETALLE l WHERE l.T605CodEmpresa = ? AND l.T605Prefijo = ? AND l.T605NumFactura = ? ORDER BY CAST(l.T605Consecutivo AS UNSIGNED)");
    $st->execute([$empresa_id, $prefijo, $numero]);
    $lineas = $st->fetchAll();
    // Resolución del prefijo: la que contiene el número; si ninguna, la más reciente
    $st = $bd->prepare('SELECT T704Resolucion, T704FechaIni, T704FechaFin, T704NumeroIni, T704NumeroFin FROM T704RANGOFACTURA WHERE T704CodEmpresa = ? AND T704CodPrefijo = ?
        ORDER BY (CAST(T704NumeroIni AS UNSIGNED) <= ? AND CAST(T704NumeroFin AS UNSIGNED) >= ?) DESC, ' . fecha_sql('T704FechaIni') . ' DESC LIMIT 1');
    $st->execute([$empresa_id, $prefijo, (int) $numero, (int) $numero]);
    $resolucion = $st->fetch() ?: null;
    return compact('factura', 'empresa', 'cliente', 'lineas', 'resolucion');
}

// Cambio de una venta: lo recibido menos el total, o null si lo recibido no alcanza o no se digitó
function factura_cambio(float $total, ?float $recibido): ?float
{
    return $recibido !== null && $recibido + 0.00001 >= $total ? round($recibido - $total, 2) : null;
}

// Marca la factura como impresa y deja la línea de auditoría. Solo la primera vez y solo si está activa.
function factura_marcar_impresa(PDO $bd, string $usuario, array $factura): void
{
    if (($factura['T604Cancelado'] ?? 'N') === 'S' || ($factura['T604Impresa'] ?? 'N') === 'S') {
        return;
    }
    $bd->prepare("UPDATE T604FACTURA SET T604Impresa = 'S' WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?")
        ->execute([$factura['T604CodEmpresa'], $factura['T604Prefijo'], $factura['T604NumFactura']]);
    auditoria($bd, substr($usuario, 0, 20), 'FACTURA ' . $factura['T604Prefijo'] . '-' . $factura['T604NumFactura'], '5');
}
