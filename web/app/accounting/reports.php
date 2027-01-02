<?php
// Read-only reports of sales, receivables, inventory and suppliers.
// FILE: app/accounting/reports.php
declare(strict_types=1);

require_once __DIR__ . '/../bonos/bono.php';

const REPORT_ROWS = 30000;

function report_cell_date(mixed $value): ?DateTimeImmutable
{
    if (!is_string($value) || str_contains($value, "\0")) {
        return null;
    }
    $format = str_contains($value, '/') ? 'd/m/Y' : 'Y-m-d';
    $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
    return $date !== false && $date->format($format) === $value ? $date : null;
}

function report_number_decimals(float $value): int
{
    if ($value === round($value)) {
        return 0;
    }
    return $value === round($value, 2) ? 2 : 4;
}

function report_display_cell(mixed $value, string $type): string
{
    return match ($type) {
        'fecha' => report_cell_date($value)?->format('d/m/Y') ?? (string) $value,
        'numero' => $value === null ? '—' : num_format((float) $value, report_number_decimals((float) $value)),
        default => (string) $value,
    };
}

function report_options(): array
{
    return [
        'ventas' => 'Ventas por período',
        'clientes' => 'Ventas por cliente',
        'articulos' => 'Ventas por producto',
        'recaudos' => 'Abonos de facturas',
        'recaudos_tesoreria' => 'Recaudos de tesorería',
        'cobros' => 'Cartera de clientes',
        'cartera_edades' => 'Edades de cartera',
        'estado_cuenta' => 'Estado de cuenta de un cliente',
        'utilidad_producto' => 'Utilidad por producto',
        'utilidad_cliente' => 'Utilidad por cliente',
        'utilidad_vendedor' => 'Utilidad por vendedor',
        'utilidad_factura' => 'Utilidad por factura',
        'no_vendidos' => 'Productos que no se venden',
        'docs_descuadrados' => 'Documentos contables descuadrados',
        'docs_sin_tercero' => 'Movimientos sin tercero',
        'docs_sin_centro' => 'Movimientos sin centro de costo',
        'docs_anulados' => 'Documentos contables anulados',
        'compras_grupo' => 'Compras por grupo contable',
        'compras_producto' => 'Compras por producto',
        'compras_proveedor' => 'Compras por proveedor',
        'cxp_edades' => 'Edades de cuentas por pagar',
        'saldos_proveedores' => 'Saldos a favor con proveedores',
        'gastos_pagados' => 'Gastos pagados',
        'ventas_ciudad' => 'Ventas por ciudad',
        'remisiones_pendientes' => 'Remisiones pendientes',
        'auditoria' => 'Auditoría de documentos',
        'inventario' => 'Existencias',
        'hoja_conteo' => 'Hoja de conteo de inventario',
        'movimientos' => 'Kardex por producto',
        'entradas_salidas' => 'Entradas y salidas de inventario',
        'pagos' => 'Cuentas por pagar',
        'bonos_saldos' => 'Bonos con saldo',
        'banco_revision' => 'Movimientos para conciliación',
        'libro' => 'Libro auxiliar',
        'prueba' => 'Balance de prueba',
        'balance' => 'Balance general',
        'ventas_vendedor' => 'Ventas por vendedor',
        'ventas_tipo' => 'Ventas por tipo de producto',
        'ventas_vendedor_tipo' => 'Ventas por vendedor y tipo de producto',
        'facturas_resumen' => 'Resumen de ventas por factura',
        'impacto' => 'Impacto por producto',
        'cargue' => 'Cargue de facturas',
        'rotacion' => 'Rotación de productos',
        'iva_ventas' => 'Total de ventas con IVA',
        'ventas_forma_pago' => 'Ventas por forma de pago',
        'cierre_caja' => 'Cierre de caja',
        'diario' => 'Informe diario',
        'devoluciones_clientes' => 'Devoluciones de clientes',
        'comision_contado' => 'Comisión por ventas de contado',
        'comision_credito' => 'Comisión por ventas a crédito',
        'comision_recaudo' => 'Comisión por recaudo',
        'comision_articulo' => 'Comisión por producto',
        ...(extra_enabled('taller') ? ['comision_tecnicos' => 'Estimación de comisiones de técnicos'] : []),
        'compras_fecha' => 'Relación de compras por fecha',
        'plan_cuentas' => 'Plan de cuentas',
        'mayor' => 'Libro diario mayor',
        'presupuesto_ejecucion' => 'Ejecución presupuestal',
        'ingresos_gastos' => 'Ingresos vs gastos',
        'resultados' => 'Estado de ganancias y pérdidas',
        'patrimonio' => 'Cambios en el patrimonio',
        'situacion' => 'Cambios en la situación financiera',
        'flujo_efectivo' => 'Flujo de efectivo',
        'numeracion' => 'Consecutivos de facturas',
        'consecutivos' => 'Consecutivos de documentos contables',
        'libro_comparativo' => 'Libro auxiliar comparativo (movimientos)',
        'libro_comparativo_saldos' => 'Libro auxiliar comparativo (saldos)',
        'comparativo' => 'Balance comparativo',
        'libro_inventario' => 'Libro de inventario y balance',
        'comprobante_resumen' => 'Libro comprobante resumen',
        'relacion_terceros' => 'Relación de terceros',
        'retencion_fuente' => 'Certificado de retención en la fuente',
        'retencion_iva' => 'Certificado de retención de IVA',
        'retencion_ica' => 'Certificado de retención de ICA',
    ];
}

// Optional seller condition: adds the parameter and returns the SQL fragment
function report_seller(string $column, array $filters, array &$params): string
{
    return report_condition($column, 'vendedor', $filters, $params);
}

function report_condition(string $column, string $clave, array $filters, array &$params): string
{
    if (($filters[$clave] ?? '') === '') {
        return '';
    }
    $params[] = $filters[$clave];
    return " AND $column = ?";
}

function report_data(PDO $bd, string $kind, string $from, string $to, string $code, array $filters = []): array
{
    $company = company_code($bd);
    $source = '';
    $params = [$company, $from, $to, $code];
    $invoice_date = date_sql('f.T604Fecha');
    $purchase_date = date_sql('h.T611Fecha');
    $journal_date = date_sql('h.T104Fecha');
    // Balances add up from the first year of the ledger to the year of the end date
    $year = sprintf('%04d', (int) substr($to, 0, 4));
    $ledger_years = "m.T106Agno BETWEEN '" . ledger_start($bd, $company, $year) . "' AND '$year'";
    $invoice_total = num_sql('f.T604Total');
    $product_name = "(SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1)";
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $note = '';
    // A customer return keeps the cost in the line value and the sale value in the sale value column
    $return_value = 'COALESCE(NULLIF(' . num_sql('m.T612ValorVenta') . ', 0), (SELECT ' . num_sql('rl.T605Valor') . ' FROM T605FACTURADETALLE rl WHERE rl.T605CodEmpresa = h.T611CodEmpresa
        AND rl.T605Prefijo = h.T611Prefijo AND rl.T605NumFactura = h.T611NumFactura AND TRIM(rl.T605CodConcepto) = TRIM(m.T612CodArticulo) LIMIT 1), '
        . num_sql('m.T612ValorArticulo') . ')';
    $return_base = '(' . num_sql('m.T612Cantidad') . ' * ' . $return_value . ' - ' . num_sql('m.T612ValorDescuento') . ')';
    if ($kind === 'comision_tecnicos') {
        return svctech_report($bd, $from, $to, $code);
    }
    if ($kind === 'cxp_edades') {
        // The open purchases of the payables report, grouped by supplier and by the days they are overdue today
        $payables = report_data($bd, 'pagos', $from, $to, $code, $filters);
        if (count($payables['filas']) > REPORT_ROWS) {
            return ['columnas' => [], 'filas' => [], 'nota' => '', 'limite_origen' => true];
        }
        $by_supplier = [];
        foreach ($payables['filas'] as $r) {
            $balance = (float) $r[7];
            $due = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $r[3]));
            if ($balance <= 0) {
                continue;
            }
            $days = $due === false ? 0 : (int) $due->diff(new DateTimeImmutable('today'))->format('%r%a');
            $bucket = $days <= 0 ? 2 : ($days <= 30 ? 3 : ($days <= 60 ? 4 : ($days <= 90 ? 5 : 6)));
            $by_supplier[$r[1]] ??= [$r[1], 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
            $by_supplier[$r[1]][$bucket - 1] += $balance;
            $by_supplier[$r[1]][6] += $balance;
        }
        ksort($by_supplier);
        return ['columnas' => [['Proveedor'], ['Al día', 'numero'], ['1 a 30 días', 'numero'], ['31 a 60 días', 'numero'], ['61 a 90 días', 'numero'], ['Más de 90 días', 'numero'], ['Total', 'numero']],
            'filas' => array_values($by_supplier), 'nota' => 'Saldo de las compras abiertas por los días que lleva vencida cada una a hoy. Es el mismo saldo de Cuentas por pagar.'];
    }
    // Keep historical movements without a catalogue row, but exclude known non-stock items.
    $stock_movement = "(NOT EXISTS (SELECT 1 FROM T603CONCEPTO p WHERE p.T603CodEmpresa = m.T612CodEmpresa
        AND p.T603Codigo = m.T612CodArticulo) OR EXISTS (SELECT 1 FROM T603CONCEPTO p WHERE p.T603CodEmpresa = m.T612CodEmpresa
        AND p.T603Codigo = m.T612CodArticulo AND TRIM(p.T603Tipo) = '1'))";
    switch ($kind) {
        case 'ventas':
        case 'clientes':
            $group = $kind === 'ventas' ? $invoice_date : 'f.T604CodTercero, nombre';
            $label = $kind === 'ventas' ? 'Fecha' : 'Cliente';
            $select = $kind === 'ventas' ? $invoice_date : "CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . contact_name('t') . ", ''))";
            $columns = [[$label, $kind === 'ventas' ? 'fecha' : 'texto'], ['Facturas', 'numero'], ['Total facturado', 'numero']];
            $source = "SELECT $select AS nombre, COUNT(*), SUM($invoice_total)
                FROM T604FACTURA f CROSS JOIN c
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo)
                GROUP BY $group ORDER BY 1";
            break;
        case 'articulos':
            $quantity = num_sql('l.T605Cantidad');
            $base = num_sql('l.T605Valor');
            $vat = num_sql('l.T605ValorIVA');
            $discount = num_sql('l.T605Descuento');
            $columns = [['Código'], ['Producto'], ['Cantidad', 'numero'], ['Total de líneas', 'numero']];
            $note = 'Los totales por producto incluyen el IVA y el descuento de cada línea.';
            $source = "SELECT l.T605CodConcepto, $product_name, SUM($quantity), SUM($quantity * $base + $vat - $discount)
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                  AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR l.T605CodConcepto = c.codigo)
                GROUP BY c.empresa, l.T605CodConcepto ORDER BY 2, 1";
            break;
        case 'recaudos_tesoreria':
            $date = date_sql('r.T132Fecha');
            $columns = [['Fecha', 'fecha'], ['Recaudo'], ['Tercero'], ['Cuenta de caja o banco'], ['Valor', 'numero'], ['Observación']];
            $source = "SELECT $date, CONCAT_WS('-', r.T132Agno, r.T132Prefijo, r.T132Numero),
                    CONCAT_WS(' · ', r.T132Nit, NULLIF(" . contact_name('t') . ", '')),
                    r.T132CuentaBanco, " . num_sql('r.T132Valor') . ", r.T132Observacion
                FROM T132RECAUDO r CROSS JOIN c
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = r.T132CodEmpresa AND t.T12Nit = r.T132Nit
                WHERE r.T132CodEmpresa = c.empresa AND $date BETWEEN c.fecha_desde AND c.fecha_hasta
                    AND (c.codigo = '' OR r.T132Nit = c.codigo)
                    AND NOT EXISTS (
                        SELECT 1 FROM T104DOCUMENTO h
                        WHERE h.T104CodEmpresa = r.T132CodEmpresa AND h.T104Agno = r.T132Agno
                          AND h.T104CodTipoDoc = r.T132Prefijo AND h.T104NumeroDoc = r.T132Numero
                          AND h.T104Aplicacion = 'RECAUDO' AND h.T104Anulado = 'S'
                    )
                ORDER BY 1, r.T132Prefijo, CAST(r.T132Numero AS UNSIGNED)";
            break;
        case 'recaudos':
            $date = date_sql('a.T626Fecha');
            $value = num_sql('a.T626Valor');
            $withholding = num_sql('a.T626Retencion');
            $columns = [['Fecha', 'fecha'], ['Abono'], ['Factura'], ['Cliente'], ['Vendedor'],
                ['Valor', 'numero'], ['Retención', 'numero'], ['Observación']];
            $source = "SELECT $date, CONCAT_WS('-', a.T626PrefijoAbono, a.T626NumAbono),
                    CONCAT_WS('-', a.T626Prefijo, a.T626NumFactura),
                    CONCAT_WS(' · ', a.T626CodTercero, NULLIF(" . contact_name('t') . ", '')),
                    CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), $value, $withholding, a.T626Observacion
                FROM T626ABONO a CROSS JOIN c
                JOIN T604FACTURA f ON f.T604CodEmpresa = a.T626CodEmpresa
                  AND f.T604Prefijo = a.T626Prefijo AND f.T604NumFactura = a.T626NumFactura AND f.T604CodTercero = a.T626CodTercero
                JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = a.T626CodEmpresa AND t.T12Nit = a.T626CodTercero
                LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE a.T626CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR a.T626CodTercero = c.codigo)";
            foreach (['vendedor' => 'f.T604Vendedor', 'departamento' => 't.T12CodDpto', 'ciudad' => 't.T12CodCiudad'] as $clave => $column) {
                if (($filters[$clave] ?? '') !== '') {
                    $source .= " AND $column = ?";
                    $params[] = $filters[$clave];
                }
            }
            $source .= ' ORDER BY 1, 2, 3';
            break;
        case 'cobros':
            $paid = customer_paid_sql('f');
            $returned_amount = returned_sql('f');
            $due = date_sql('f.T604FechaVence');
            $columns = [['Factura'], ['Cliente'], ['Fecha', 'fecha'], ['Vence', 'fecha'], ['Total', 'numero'], ['Pagado', 'numero'],
                ['Devuelto', 'numero'], ['Saldo', 'numero'], ['Estado']];
            $source = "SELECT CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura),
                    CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . contact_name('t') . ", '')),
                    f.T604Fecha, f.T604FechaVence, $invoice_total, $paid, $returned_amount AS devuelto,
                    ($invoice_total - $paid - $returned_amount) AS balance,
                    CASE WHEN $invoice_total - $paid - $returned_amount < 0 THEN 'A favor del cliente' WHEN $due < '$today' THEN 'Vencida' ELSE 'Abierta' END
                FROM T604FACTURA f CROSS JOIN c
                JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo)
                HAVING balance <> 0 ORDER BY 2, $due, 1";
            break;
        case 'utilidad_producto':
        case 'utilidad_cliente':
        case 'utilidad_vendedor':
        case 'utilidad_factura':
            $qty = num_sql('l.T605Cantidad');
            $base = "($qty * " . num_sql('l.T605Valor') . ')';
            $discount = num_sql('l.T605Descuento');
            $net = "($base - $discount)";
            $cost = "($qty * " . num_sql('l.T605ValorCosto') . ')';
            $no_cost = "IF(" . num_sql('l.T605ValorCosto') . " = 0, 1, 0)";
            $returned_qty = num_sql('m.T612Cantidad');
            $margin = "IF(SUM(f.neto) > 0, ROUND((SUM(f.neto) - SUM(f.costo)) * 100 / SUM(f.neto), 1), NULL)";
            $measures = "SUM(f.neto), SUM(f.costo), SUM(f.neto) - SUM(f.costo), $margin, SUM(f.sin_costo)";
            $tail = [['Venta sin IVA', 'numero'], ['Costo', 'numero'], ['Utilidad', 'numero'], ['Margen %', 'numero'], ['Líneas sin costo', 'numero']];
            $note = 'Venta sin IVA y con el descuento proporcional sin IVA, menos cantidad por costo unitario de cada línea. Las devoluciones de clientes del período restan con la venta y el costo devueltos. Una línea sin costo registrado cuenta como utilidad completa: revise la última columna.';
            // Sold lines of the period, and the returns of the period with a negative sign, under the invoice they return
            $header = 'f.T604CodEmpresa, f.T604Prefijo, f.T604NumFactura, f.T604Fecha, f.T604CodTercero, f.T604Vendedor';
            $from_sql = "FROM (SELECT $header, l.T605CodConcepto, $qty AS cantidad, $net AS neto, $cost AS costo, $no_cost AS sin_costo
                    FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                      AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                      AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                    UNION ALL
                    SELECT $header, m.T612CodArticulo, -$returned_qty, -$return_base, -($returned_qty * " . num_sql('m.T612ValorArticulo') . "), 0
                    FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno
                      AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                    JOIN T604FACTURA f ON f.T604CodEmpresa = h.T611CodEmpresa AND f.T604Prefijo = h.T611Prefijo AND f.T604NumFactura = h.T611NumFactura
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                      AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $purchase_date BETWEEN c.fecha_desde AND c.fecha_hasta
                ) f
                CROSS JOIN c LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE 1 = 1";
            if ($kind === 'utilidad_producto') {
                $columns = [['Código'], ['Producto'], ['Cantidad', 'numero'], ...$tail];
                $source = "SELECT f.T605CodConcepto, " . str_replace(['c.empresa', 'l.T605CodConcepto'], ['f.T604CodEmpresa', 'f.T605CodConcepto'], $product_name) . ", SUM(f.cantidad), $measures $from_sql
                  AND (c.codigo = '' OR f.T605CodConcepto = c.codigo) GROUP BY f.T604CodEmpresa, f.T605CodConcepto ORDER BY 2, 1";
            } elseif ($kind === 'utilidad_cliente') {
                $columns = [['Cliente'], ...$tail];
                $source = "SELECT CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . contact_name('t') . ", '')) AS nombre, $measures $from_sql
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo) GROUP BY f.T604CodTercero, nombre ORDER BY 1";
            } elseif ($kind === 'utilidad_vendedor') {
                $columns = [['Vendedor'], ...$tail];
                $source = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')) AS vendedor, $measures $from_sql GROUP BY vendedor ORDER BY 1";
            } else {
                $columns = [['Factura'], ['Fecha', 'fecha'], ['Cliente'], ...$tail];
                $source = "SELECT CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura) AS factura, f.T604Fecha,
                    CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . contact_name('t') . ", '')) AS nombre, $measures $from_sql
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo)
                  GROUP BY f.T604Prefijo, f.T604NumFactura, f.T604Fecha, f.T604CodTercero, nombre ORDER BY MIN($invoice_date), 1";
            }
            break;
        case 'cartera_edades':
            $paid = customer_paid_sql('f');
            $returned_amount = returned_sql('f');
            $due = date_sql('f.T604FechaVence');
            $columns = [['Cliente'], ['Al día', 'numero'], ['1 a 30 días', 'numero'], ['31 a 60 días', 'numero'], ['61 a 90 días', 'numero'], ['Más de 90 días', 'numero'], ['Total', 'numero']];
            $note = 'Saldo abierto de facturas a crédito, por los días que lleva vencida cada una a hoy. Un saldo a favor del cliente resta en Al día. Es el mismo saldo de Cartera de clientes.';
            $source = "SELECT cliente,
                    SUM(IF(dias IS NULL OR dias <= 0 OR saldo < 0, saldo, 0)), SUM(IF(dias BETWEEN 1 AND 30 AND saldo > 0, saldo, 0)), SUM(IF(dias BETWEEN 31 AND 60 AND saldo > 0, saldo, 0)),
                    SUM(IF(dias BETWEEN 61 AND 90 AND saldo > 0, saldo, 0)), SUM(IF(dias > 90 AND saldo > 0, saldo, 0)), SUM(saldo)
                FROM (SELECT CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . contact_name('t') . ", '')) AS cliente, f.T604CodTercero AS nit,
                        DATEDIFF('$today', $due) AS dias, ($invoice_total - $paid - $returned_amount) AS saldo
                    FROM T604FACTURA f CROSS JOIN c
                    JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                    LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                    WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                      AND (c.codigo = '' OR f.T604CodTercero = c.codigo)
                    HAVING saldo <> 0) x GROUP BY nit, cliente ORDER BY 1";
            break;
        case 'estado_cuenta':
            $columns = [['Fecha', 'fecha'], ['Documento'], ['Detalle'], ['Cargo', 'numero'], ['Abono', 'numero'], ['Saldo del período', 'numero']];
            $note = 'El período incluye facturas a crédito, abonos con sus descuentos y retenciones, retenciones de factura y devoluciones. El saldo acumula desde la fecha inicial.';
            $cash_sql = num_sql('a.T626Valor');
            $paid_sql = "$cash_sql + CASE WHEN $cash_sql <> 0 THEN " . num_sql('a.T626TotalDescuentos')
                . ' ELSE 0 END + ' . receipt_withheld_sql('a');
            $withheld_sql = '(' . num_sql('f.T604Retencion') . ' + ' . num_sql('f.T604ReteIVA') . ' + ' . num_sql('f.T604ReteICA') . ')';
            $source = "SELECT fecha, documento, detalle, cargo, abono, SUM(cargo - abono) OVER (ORDER BY fecha_d, orden, documento, detalle ROWS UNBOUNDED PRECEDING) AS saldo FROM (
                    SELECT 1 AS orden, $invoice_date AS fecha_d, f.T604Fecha AS fecha, CONCAT('Factura ', f.T604Prefijo, '-', f.T604NumFactura) AS documento,
                        'Factura a crédito' AS detalle, $invoice_total AS cargo, 0 AS abono
                    FROM T604FACTURA f CROSS JOIN c
                    JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                    WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND f.T604CodTercero = c.codigo
                      AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                    UNION ALL
                    SELECT 2, $invoice_date, f.T604Fecha, CONCAT('Retención ', f.T604Prefijo, '-', f.T604NumFactura),
                        'Retención que descuenta el cliente', 0, $withheld_sql
                    FROM T604FACTURA f CROSS JOIN c
                    JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                    WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND f.T604CodTercero = c.codigo
                      AND $withheld_sql > 0 AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                    UNION ALL
                    SELECT 2, " . date_sql('a.T626Fecha') . ", a.T626Fecha, CONCAT('Abono ', a.T626PrefijoAbono, '-', a.T626NumAbono),
                        CONCAT('Abono a la factura ', a.T626Prefijo, '-', a.T626NumFactura), 0, $paid_sql
                    FROM T626ABONO a CROSS JOIN c JOIN T604FACTURA f ON f.T604CodEmpresa = a.T626CodEmpresa
                      AND f.T604Prefijo = a.T626Prefijo AND f.T604NumFactura = a.T626NumFactura
                    JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                    WHERE a.T626CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                      AND f.T604CodTercero = c.codigo AND a.T626CodTercero = c.codigo
                      AND " . date_sql('a.T626Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta
                    UNION ALL
                    SELECT 3, " . date_sql('h.T611Fecha') . ", h.T611Fecha, CONCAT('Devolución ', h.T611NumeroDoc),
                        CONCAT('Devolución de la factura ', h.T611Prefijo, '-', h.T611NumFactura), 0, " . return_net_sql('h') . "
                    FROM T611DOCUMENTO h CROSS JOIN c JOIN T604FACTURA f ON f.T604CodEmpresa = h.T611CodEmpresa
                      AND f.T604Prefijo = h.T611Prefijo AND f.T604NumFactura = h.T611NumFactura
                    JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                    WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                      AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND f.T604CodTercero = c.codigo
                      AND " . date_sql('h.T611Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta
                ) m ORDER BY fecha_d, orden, documento, detalle";
            break;
        case 'no_vendidos':
            $columns = [['Código'], ['Producto'], ['Última venta', 'fecha']];
            $note = 'Productos sin ninguna venta en el período. La última venta mira todo el historial; Nunca vendido es un producto sin facturas.';
            $source = "SELECT p.T603Codigo, MIN(TRIM(p.T603Nombre)), COALESCE(DATE_FORMAT(MAX(u.ult), '%d/%m/%Y'), 'Nunca vendido')
                FROM T603CONCEPTO p CROSS JOIN c
                LEFT JOIN (SELECT l.T605CodEmpresa AS emp, l.T605CodConcepto AS cod, MAX($invoice_date) AS ult,
                        SUM($invoice_date BETWEEN c2.fecha_desde AND c2.fecha_hasta) AS en_periodo
                    FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                      AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c c2 WHERE COALESCE(f.T604Cancelado, 'N') <> 'S' GROUP BY l.T605CodEmpresa, l.T605CodConcepto) u
                  ON u.emp = p.T603CodEmpresa AND u.cod = p.T603Codigo
                WHERE p.T603CodEmpresa = c.empresa AND COALESCE(u.en_periodo, 0) = 0
                  AND (c.codigo = '' OR p.T603Codigo = c.codigo)
                GROUP BY p.T603Codigo ORDER BY MAX(u.ult) DESC, 2, p.T603Codigo";
            break;
        case 'remisiones_pendientes':
            $quantity = num_sql('d.Cantidad');
            $open = "($quantity - " . num_sql('d.Facturado') . ' - ' . num_sql('d.Devuelto') . ')';
            $portion = "($open / NULLIF($quantity, 0))";
            $vat = "ROUND(CAST(COALESCE(NULLIF(TRIM(d.ValorIVA), ''), '0') AS DECIMAL(22,6)) * $portion, 6)";
            $discount = 'ROUND(' . num_sql('d.Descuento') . " * $portion, 4)";
            $columns = [['Remisión'], ['Fecha', 'fecha'], ['Tercero'], ['Código'], ['Producto'], ['Pendiente', 'numero'], ['Valor pendiente', 'numero']];
            $note = 'Lo que salió de la bodega con remisión y todavía no se factura ni se devuelve. No usa el período: muestra lo pendiente hoy.';
            $source = "SELECT d.Numero, r.Fecha, " . contact_name('t') . ", d.Concepto,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = d.Empresa AND p.T603Codigo = d.Concepto ORDER BY p.T603CodTemporada LIMIT 1),
                    $open, ROUND($open * " . num_sql('d.Valor') . " + $vat - $discount, 2)
                FROM SORI_REMISIONDET d CROSS JOIN c
                JOIN SORI_REMISION r ON r.Empresa = d.Empresa AND r.Numero = d.Numero AND r.Anulada <> 'S'
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = r.Empresa AND t.T12Nit = r.Tercero
                WHERE d.Empresa = c.empresa AND $open > 0 AND (c.codigo = '' OR r.Tercero = c.codigo)
                ORDER BY " . date_sql('r.Fecha') . ", CAST(d.Numero AS UNSIGNED), CAST(d.Consecutivo AS UNSIGNED)";
            break;
        case 'docs_descuadrados':
        case 'docs_sin_tercero':
        case 'docs_sin_centro':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $from_lines = "FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                JOIN c ON 1 = 1 LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = m.T106CodCta
                WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $journal_date BETWEEN c.fecha_desde AND c.fecha_hasta";
            if ($kind === 'docs_descuadrados') {
                $columns = [['Tipo'], ['Número'], ['Fecha', 'fecha'], ['Débito', 'numero'], ['Crédito', 'numero'], ['Diferencia', 'numero']];
                $note = 'Documentos contables del período con una diferencia superior a 0,50 entre débitos y créditos.';
                $source = "SELECT m.T106CodTipoDoc, m.T106NumeroDoc, DATE_FORMAT(MIN($journal_date), '%d/%m/%Y'), SUM($deb), SUM($cre), SUM($deb - $cre) $from_lines
                    GROUP BY m.T106CodEmpresa, m.T106Agno, m.T106CodTipoDoc, m.T106NumeroDoc HAVING ABS(SUM($deb - $cre)) > 0.5 ORDER BY 1, CAST(m.T106NumeroDoc AS UNSIGNED)";
            } else {
                $missing = $kind === 'docs_sin_tercero' ? "a.T100Tercero = 'S' AND TRIM(COALESCE(m.T106Nit, '')) = ''" : "a.T100CentroCosto = 'S' AND TRIM(COALESCE(m.T106CodCentro, '')) = ''";
                $columns = [['Tipo'], ['Número'], ['Fecha', 'fecha'], ['Cuenta'], ['Débito', 'numero'], ['Crédito', 'numero']];
                $note = $kind === 'docs_sin_tercero' ? 'Movimientos de cuentas que exigen tercero y no lo tienen.' : 'Movimientos de cuentas que exigen centro de costo y no lo tienen.';
                $source = "SELECT m.T106CodTipoDoc, m.T106NumeroDoc, DATE_FORMAT($journal_date, '%d/%m/%Y'), m.T106CodCta, $deb, $cre $from_lines AND $missing
                    ORDER BY 1, CAST(m.T106NumeroDoc AS UNSIGNED), CAST(m.T106ConsecCta AS UNSIGNED)";
            }
            break;
        case 'gastos_pagados':
            $payment_nit = expense_payment_nit_sql();
            $columns = [['Pago'], ['Fecha', 'fecha'], ['Tercero'], ['Cuenta'], ['Causación'], ['Valor', 'numero']];
            $note = 'Pagos de gastos del período, sin los anulados: lo que salió de caja y bancos por gastos diarios.';
            $source = "SELECT CONCAT_WS('-', g.T129Agno, NULLIF(TRIM(g.T129TipoDoc), ''), g.T129Numero), g.T129Fecha, COALESCE($payment_nit, 'Sin registrar'), g.T129CuentaBanco,
                    COALESCE((SELECT GROUP_CONCAT(CONCAT(p.T130AgnoCausacion, '-', p.T130NumCausacion)
                        ORDER BY p.T130AgnoCausacion, CAST(p.T130NumCausacion AS UNSIGNED), p.T130NumCausacion SEPARATOR ', ')
                     FROM T130PAGOCAUSACION p WHERE p.T130CodEmpresa = g.T129CodEmpresa AND p.T130Agno = g.T129Agno
                       AND p.T130Numero = g.T129Numero AND p.T130Prefijo = g.T129TipoDoc), 'Directo'),
                    " . num_sql('g.T129ValorNeto') . "
                FROM T129PAGO g CROSS JOIN c WHERE g.T129CodEmpresa = c.empresa AND COALESCE(g.T129Anulado, 'N') <> 'S' AND " . date_sql('g.T129Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR $payment_nit = c.codigo) ORDER BY " . date_sql('g.T129Fecha') . ", CAST(g.T129Numero AS UNSIGNED), g.T129Numero, g.T129TipoDoc";
            break;
        case 'docs_anulados':
            $columns = [['Tipo'], ['Número'], ['Fecha', 'fecha'], ['Concepto'], ['Aplicación']];
            $note = 'Documentos contables marcados como anulados en el período.';
            $source = "SELECT h.T104CodTipoDoc, h.T104NumeroDoc, h.T104Fecha, TRIM(h.T104Concepto), TRIM(h.T104Aplicacion) FROM T104DOCUMENTO h CROSS JOIN c
                WHERE h.T104CodEmpresa = c.empresa AND h.T104Anulado = 'S' AND " . date_sql('h.T104Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta
                ORDER BY h.T104CodTipoDoc, CAST(h.T104NumeroDoc AS UNSIGNED)";
            break;
        case 'compras_grupo':
        case 'compras_producto':
            $quantity = num_sql('m.T612Cantidad');
            $cost = num_sql('m.T612ValorArticulo');
            $vat = num_sql('m.T612ValorIVA');
            $by_group = $kind === 'compras_grupo';
            $code = $by_group ? "COALESCE(g.T621Codigo, '')" : 'TRIM(m.T612CodArticulo)';
            $name = $by_group ? "COALESCE(g.T621Nombre, 'Sin grupo contable')" :
                "(SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = h.T611CodEmpresa
                  AND p.T603Codigo = $code ORDER BY p.T603CodTemporada LIMIT 1)";
            $group_join = $by_group ? "LEFT JOIN T621GRUPOCONTAB g ON g.T621Codigo = (
                SELECT xg.T623CodGrupo FROM T623CONCEPTOxGRUPO xg WHERE xg.T623CodEmpresa = m.T612CodEmpresa
                  AND xg.T623CodConcepto = TRIM(m.T612CodArticulo) ORDER BY xg.T623CodGrupo LIMIT 1)" : '';
            $measure = $by_group ? 'COUNT(*)' : "SUM($quantity)";
            $columns = [['Código'], [$by_group ? 'Grupo contable' : 'Producto'],
                [$by_group ? 'Líneas' : 'Cantidad', 'numero'], ['Base bruta', 'numero'], ['IVA registrado', 'numero']];
            $note = 'Compras vigentes del período. La base bruta excluye el IVA y se calcula antes de descuentos.';
            $source = "SELECT $code, $name, $measure, SUM($quantity * $cost), SUM($vat)
                FROM T611DOCUMENTO h JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion
                  AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
                JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno
                  AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                $group_join CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S'
                  AND " . date_sql('h.T611Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR $code = c.codigo)
                GROUP BY h.T611CodEmpresa, $code, " . ($by_group ? $name : $code) . " ORDER BY 4 DESC, 1";
            break;
        case 'compras_proveedor':
            $columns = [['Proveedor'], ['Nombre'], ['Compras', 'numero'], ['Base', 'numero'], ['IVA', 'numero'], ['Descuentos', 'numero'], ['Total', 'numero']];
            $note = 'Compras del período por proveedor, sin las anuladas.';
            $source = "SELECT h.T611CodProveedor, " . contact_name('t') . ", COUNT(*), SUM(" . num_sql('h.T611ValorBase') . "), SUM(" . num_sql('h.T611ValorIVA') . "), SUM(" . num_sql('h.T611ValorDescuento') . "), SUM(" . num_sql('h.T611ValorTtFactura') . ")
                FROM T611DOCUMENTO h JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
                CROSS JOIN c LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
                WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S' AND " . date_sql('h.T611Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR h.T611CodProveedor = c.codigo)
                GROUP BY h.T611CodProveedor, h.T611CodEmpresa, " . contact_name('t') . " ORDER BY 7 DESC";
            break;
        case 'auditoria':
            $columns = [['Fecha', 'fecha'], ['Hora'], ['Usuario'], ['Tipo'], ['Detalle']];
            $note = 'Registro de lo que cada usuario guardó o borró en los documentos.';
            $source = "SELECT a.Fecha, a.Hora, a.Usuario, COALESCE(NULLIF(TRIM(ty.Nombre), ''), a.TipoAuditoria), a.Detalle
                FROM CAUDITORIA a CROSS JOIN c LEFT JOIN CTIPOAUDITORIA ty ON ty.Codigo = a.TipoAuditoria
                WHERE " . date_sql('a.Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR a.Usuario = c.codigo)
                ORDER BY " . date_sql('a.Fecha') . ", a.Hora";
            break;
        case 'inventario':
            $qty_in = num_sql('s.T637CantEntrada');
            $qty_out = num_sql('s.T637CantSalida');
            $columns = [['Código'], ['Producto'], ['Bodega'], ['Entradas', 'numero'], ['Salidas', 'numero'], ['Existencias', 'numero']];
            $source = "SELECT s.T637CodConcepto,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = s.T637CodEmpresa
                      AND p.T603Codigo = s.T637CodConcepto ORDER BY p.T603CodTemporada LIMIT 1),
                    s.T637CodCentro, $qty_in, $qty_out, $qty_in - $qty_out
                FROM T637TOTALES s CROSS JOIN c WHERE s.T637CodEmpresa = c.empresa
                  AND (c.codigo = '' OR s.T637CodConcepto = c.codigo)
                ORDER BY 1, 3";
            break;
        case 'hoja_conteo':
            $qty_in = num_sql('s.T637CantEntrada');
            $qty_out = num_sql('s.T637CantSalida');
            $columns = [['Código'], ['Producto'], ['Bodega'], ['Existencias', 'numero'], ['Conteo'], ['Diferencia']];
            $note = 'Imprima la hoja, anote el conteo físico y la diferencia. Para corregir una diferencia grabe un ajuste en Inventario.';
            $source = "SELECT s.T637CodConcepto,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = s.T637CodEmpresa
                      AND p.T603Codigo = s.T637CodConcepto ORDER BY p.T603CodTemporada LIMIT 1),
                    s.T637CodCentro, $qty_in - $qty_out, '', ''
                FROM T637TOTALES s CROSS JOIN c WHERE s.T637CodEmpresa = c.empresa
                  AND (c.codigo = '' OR s.T637CodConcepto = c.codigo)
                ORDER BY 1, 3";
            break;
        case 'movimientos':
            $sale_qty = num_sql('l.T605Cantidad');
            $stock_qty = num_sql('m.T612Cantidad');
            $remission_date = date_sql('r.Fecha');
            $remission_qty = num_sql('d.Cantidad');
            $columns = [['Fecha', 'fecha'], ['Documento'], ['Movimiento'], ['Bodega'], ['Entradas', 'numero'], ['Salidas', 'numero']];
            $note = 'El kardex muestra los movimientos disponibles para el producto en el período.';
            $source = "SELECT fecha, documento, movimiento, bodega, entradas, salidas FROM (
                SELECT fecha, documento, 'Factura de venta' AS movimiento, bodega, 0 AS entradas,
                    IF(remitido = 0, cantidad, LEAST(cantidad, acumulado - remitido)) AS salidas, 'Factura' AS origen, serie, numero
                FROM (SELECT $invoice_date AS fecha, CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura) AS documento, l.T605CodCentro AS bodega,
                    f.T604Prefijo AS serie, f.T604NumFactura AS numero, $sale_qty AS cantidad,
                    SUM($sale_qty) OVER (PARTITION BY f.T604Prefijo, f.T604NumFactura ORDER BY CAST(l.T605Consecutivo AS UNSIGNED), l.T605Digita) AS acumulado,
                    (SELECT COALESCE(SUM(" . num_sql('rf.Cantidad') . "), 0) FROM SORI_REMISIONFAC rf
                      JOIN SORI_REMISIONDET rd ON rd.Empresa = rf.Empresa AND rd.Numero = rf.Numero AND rd.Consecutivo = rf.Consecutivo
                      WHERE rf.Empresa = f.T604CodEmpresa AND rf.Prefijo = f.T604Prefijo AND rf.NumFactura = f.T604NumFactura
                        AND rd.Concepto = l.T605CodConcepto) AS remitido
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                  AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura CROSS JOIN c
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta AND l.T605CodConcepto = c.codigo
                  AND EXISTS (SELECT 1 FROM T603CONCEPTO p WHERE p.T603CodEmpresa = l.T605CodEmpresa
                    AND p.T603Codigo = l.T605CodConcepto AND TRIM(p.T603Tipo) = '1')
                ) ventas WHERE remitido = 0 OR acumulado > remitido
                UNION ALL
                SELECT $remission_date, CONCAT('Remisión ', r.Numero), 'Remisión', d.Bodega, 0, $remission_qty, 'Remisión', '', r.Numero
                FROM SORI_REMISION r JOIN SORI_REMISIONDET d ON d.Empresa = r.Empresa AND d.Numero = r.Numero
                CROSS JOIN c
                WHERE r.Empresa = c.empresa AND r.Anulada <> 'S' AND d.Concepto = c.codigo
                  AND $remission_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND EXISTS (SELECT 1 FROM T603CONCEPTO p WHERE p.T603CodEmpresa = d.Empresa
                    AND p.T603Codigo = d.Concepto AND TRIM(p.T603Tipo) = '1')
                UNION ALL
                SELECT d.Fecha, CONCAT('Remisión ', d.Numero), 'Devolución de remisión', d.Bodega, d.Cantidad, 0, 'Remisión', '', d.Numero
                FROM SORI_REMISIONDEV d CROSS JOIN c
                WHERE d.Empresa = c.empresa AND d.Concepto = c.codigo AND d.Fecha BETWEEN c.fecha_desde AND c.fecha_hasta
                UNION ALL
                SELECT $purchase_date, CONCAT_WS('-', h.T611TipoTransaccion, h.T611NumeroDoc), x.T617Nombre,
                    m.T612CodCentro, IF(x.T617Tipo IN ('E','D'), $stock_qty, 0), IF(x.T617Tipo IN ('S','B'), $stock_qty, 0), 'Inventario', h.T611TipoTransaccion, h.T611NumeroDoc
                FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa
                  AND m.T612Agno = h.T611Agno AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo IN ('E','D','S','B')
                CROSS JOIN c
                WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S' AND $stock_movement
                  AND $purchase_date BETWEEN c.fecha_desde AND c.fecha_hasta AND m.T612CodArticulo = c.codigo
                ) kardex ORDER BY fecha, origen, serie, CAST(numero AS UNSIGNED), documento, bodega, entradas, salidas";
            break;
        case 'pagos':
            $net_sum = static fn(string $a): string => implode(' - ', array_map(
                static fn(string $f): string => num_sql($a . '.T611' . $f),
                ['ValorTtFactura', 'ValorReteRenta', 'ValorReteIVA', 'ValorReteICA']
            ));
            $net = $net_sum('h');
            $ret = $net_sum('r') . ' - COALESCE(sf.Importe, 0)';
            $paid = num_sql('a.T628Valor') . ' + ' . num_sql('a.T628TotalDescuentos');
            $rdate = date_sql('r.T611Fecha');
            $prior_date = date_sql('other.T611Fecha');
            $columns = [['Compra'], ['Proveedor'], ['Fecha', 'fecha'], ['Vence', 'fecha'], ['Valor neto', 'numero'], ['Pagado', 'numero'],
                ['Devuelto', 'numero'], ['Saldo', 'numero'], ['Devoluciones por conciliar', 'numero']];
            $note = 'Las devoluciones con más de una compra posible se muestran por conciliar.';
            $source = ", purchases AS (
                    SELECT h.*, $purchase_date AS documento_fecha, $net AS neto
                    FROM T611DOCUMENTO h JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion
                       AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S'
                ), devolucion_coincidencias AS (
                    SELECT r.T611Agno, r.T611NumeroDoc, $ret AS valor,
                        COUNT(*) OVER (PARTITION BY r.T611CodEmpresa, r.T611Agno, r.T611NumeroDoc) AS candidatos,
                        other.T611Agno AS compra_anio,
                        r.T611Prefijo, r.T611NumFactura, r.T611CodProveedor
                    FROM T611DOCUMENTO r JOIN purchases other ON other.T611CodEmpresa = r.T611CodEmpresa
                      AND other.T611TipoTransaccion = r.T611Prefijo AND other.T611NumeroDoc = r.T611NumFactura
                      AND other.T611CodProveedor = r.T611CodProveedor
                      AND (EXISTS (SELECT 1 FROM SORI_DEVCOMPRADET ref WHERE ref.Empresa = r.T611CodEmpresa
                             AND ref.AgnoDevolucion = r.T611Agno AND ref.Devolucion = r.T611NumeroDoc AND ref.AgnoCompra = other.T611Agno)
                        OR (COALESCE(NULLIF($prior_date, '0000-00-00') <= NULLIF($rdate, '0000-00-00'), 1)
                            AND NOT EXISTS (SELECT 1 FROM SORI_DEVCOMPRADET ref
                             WHERE ref.Empresa = r.T611CodEmpresa AND ref.AgnoDevolucion = r.T611Agno AND ref.Devolucion = r.T611NumeroDoc)))
                    LEFT JOIN SORI_DEVCOMPRAFAVOR sf ON sf.Empresa = r.T611CodEmpresa
                      AND sf.Agno = r.T611Agno AND sf.Devolucion = r.T611NumeroDoc
                    WHERE r.T611TipoTransaccion = '3' AND COALESCE(r.T611Anular, 'N') <> 'S'
                ), paid AS (
                    SELECT a.T628TipoTransaccion AS tipo, a.T628NumEntrada AS compra, a.T628AgnoFactura AS compra_anio,
                           SUM($paid) AS valor
                    FROM T628ABONOCOMPRA a CROSS JOIN c
                    WHERE a.T628CodEmpresa = c.empresa AND a.T628TipoAbono = '0'
                    GROUP BY tipo, compra, compra_anio
                ), amounts AS (
                    SELECT h.*, COALESCE(p.valor, 0) AS pagado_monto,
                      COALESCE((SELECT SUM(r.valor) FROM devolucion_coincidencias r
                        WHERE r.candidatos = 1 AND r.compra_anio = h.T611Agno
                          AND r.T611Prefijo = h.T611TipoTransaccion AND r.T611NumFactura = h.T611NumeroDoc
                          AND r.T611CodProveedor = h.T611CodProveedor), 0) AS devuelto_monto,
                      (SELECT COUNT(*) FROM devolucion_coincidencias r WHERE r.candidatos > 1 AND r.compra_anio = h.T611Agno
                        AND r.T611Prefijo = h.T611TipoTransaccion AND r.T611NumFactura = h.T611NumeroDoc
                        AND r.T611CodProveedor = h.T611CodProveedor) AS uncertain
                    FROM purchases h CROSS JOIN c
                    JOIN T616TIPOFORMAPAGO f ON f.T616Codigo = h.T611FormaPago AND f.T616Cartera = 'S'
                    LEFT JOIN paid p ON p.tipo = h.T611TipoTransaccion AND p.compra = h.T611NumeroDoc AND p.compra_anio = h.T611Agno
                    WHERE c.codigo = '' OR h.T611CodProveedor = c.codigo
                )
                SELECT CONCAT_WS('-', h.T611Agno, h.T611TipoTransaccion, h.T611NumeroDoc),
                    CONCAT_WS(' · ', h.T611CodProveedor, NULLIF(" . contact_name('t') . ", '')),
                    h.T611Fecha, h.T611FechaVence, h.neto, h.pagado_monto, h.devuelto_monto,
                    IF(h.uncertain > 0, NULL, h.neto - h.pagado_monto - h.devuelto_monto) AS balance, h.uncertain
                FROM amounts h LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
                HAVING balance > 0 OR h.uncertain > 0 ORDER BY 2, h.documento_fecha, 1";
            break;
        case 'saldos_proveedores':
            $columns = [['Proveedor'], ['Devolución'], ['Compra'], ['Fecha', 'fecha'], ['Saldo a favor', 'numero']];
            $source = "SELECT CONCAT_WS(' · ', h.T611CodProveedor, NULLIF(" . contact_name('t') . ", '')),
                    CONCAT_WS('-', s.Agno, h.T611TipoTransaccion, s.Devolucion),
                    CONCAT_WS('-', (SELECT MIN(ref.AgnoCompra) FROM SORI_DEVCOMPRADET ref
                        WHERE ref.Empresa = s.Empresa AND ref.AgnoDevolucion = s.Agno AND ref.Devolucion = s.Devolucion),
                        h.T611Prefijo, h.T611NumFactura), h.T611Fecha, s.Importe
                FROM SORI_DEVCOMPRAFAVOR s CROSS JOIN c
                JOIN T611DOCUMENTO h ON h.T611CodEmpresa = s.Empresa AND h.T611Agno = s.Agno
                    AND h.T611TipoTransaccion = '3' AND h.T611NumeroDoc = s.Devolucion
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
                WHERE s.Empresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S'
                  AND s.Importe > 0 AND (c.codigo = '' OR h.T611CodProveedor = c.codigo)
                ORDER BY 1, " . date_sql('h.T611Fecha') . ", 2";
            break;
        case 'bonos_saldos':
            $value = num_sql('b.T709Valor');
            $paid = bonus_applied_sql();
            $columns = [['Número'], ['Fecha', 'fecha'], ['Tipo'], ['Cliente'], ['Valor', 'numero'], ['Aplicado', 'numero'], ['Saldo', 'numero']];
            $source = "SELECT b.T709Numero, b.T709Fecha, b.T709Tipo,
                    CONCAT_WS(' · ', b.T709CodCliente, NULLIF(" . contact_name('t') . ", '')),
                    $value, $paid AS pagado, $value - $paid AS balance
                FROM T709BONO b CROSS JOIN c
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = b.T709CodEmpresa AND t.T12Nit = b.T709CodCliente
                WHERE b.T709CodEmpresa = c.empresa AND (c.codigo = '' OR b.T709CodCliente = c.codigo)
                HAVING balance <> 0 ORDER BY " . date_sql('b.T709Fecha') . ", CAST(b.T709Numero AS UNSIGNED)";
            break;
        case 'banco_revision':
            $date = date_sql('m.T106Fecha');
            $reconciled = reconciled_date_sql('m.T106FechaConciliado', 'm.T106Fecha');
            $debit = num_sql('m.T106ValorDebito');
            $credit = num_sql('m.T106ValorCredito');
            $columns = [['Fecha', 'fecha'], ['Comprobante'], ['Referencia'], ['Detalle'], ['Débito', 'numero'],
                ['Crédito', 'numero'], ['Fecha de conciliación', 'fecha']];
            $source = "SELECT $date, CONCAT_WS('-', m.T106Agno, m.T106CodTipoDoc, m.T106NumeroDoc),
                    m.T106Referencia, m.T106Detalle, $debit, $credit,
                    CASE WHEN $reconciled BETWEEN '1900-01-02' AND c.fecha_hasta THEN $reconciled ELSE NULL END
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa
                    AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c
                WHERE m.T106CodEmpresa = c.empresa AND m.T106CodCta = c.codigo AND COALESCE(h.T104Anulado, 'N') <> 'S'
                  AND $date BETWEEN c.fecha_desde AND c.fecha_hasta";
            if (($filters['estado'] ?? '') === 'conciliado') {
                $source .= " AND $reconciled BETWEEN '1900-01-02' AND c.fecha_hasta";
            } elseif (($filters['estado'] ?? '') === 'pendiente') {
                $source .= " AND ($reconciled IS NULL OR $reconciled <= '1900-01-01' OR $reconciled > c.fecha_hasta)";
            }
            $source .= ' ORDER BY 1, 2, CAST(m.T106ConsecCta AS UNSIGNED)';
            break;
        case 'libro':
        case 'prueba':
        case 'balance':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $join = "FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa
                        AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                     CROSS JOIN c
                     LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno
                        AND a.T100CodCta = m.T106CodCta
                     WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S'";
            $account_filter = "AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)";
            // The result of earlier years that were not closed is one equity line
            $ledger_account = "IF(m.T106Agno < '$year' AND LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7'), '3-ANTERIOR', m.T106CodCta)";
            $ledger_name = "IF($ledger_account = '3-ANTERIOR', 'Resultado de ejercicios anteriores sin cerrar', MAX(a.T100Nombre))";
            $ledger_filter = "AND (c.codigo = '' OR LEFT($ledger_account, CHAR_LENGTH(c.codigo)) = c.codigo)";
            $ledger_having = "HAVING SUM(m.T106Agno = '$year') > 0 OR ABS(SUM($deb - $cre)) > 0.004";
            if ($kind === 'libro') {
                $columns = [['Fecha', 'fecha'], ['Documento'], ['Cuenta'], ['Nombre de la cuenta'], ['Tercero'], ['Detalle'],
                    ['Débito', 'numero'], ['Crédito', 'numero']];
                $source = "SELECT h.T104Fecha, CONCAT_WS('-', h.T104CodTipoDoc, h.T104NumeroDoc), m.T106CodCta, a.T100Nombre,
                              m.T106Nit, m.T106Detalle, $deb, $cre $join $account_filter
                           AND $journal_date BETWEEN c.fecha_desde AND c.fecha_hasta
                           ORDER BY m.T106CodCta, $journal_date, m.T106CodTipoDoc,
                               CAST(m.T106NumeroDoc AS UNSIGNED), m.T106NumeroDoc,
                               CAST(m.T106ConsecCta AS UNSIGNED), m.T106ConsecCta";
            } elseif ($kind === 'prueba') {
                $columns = [['Cuenta'], ['Nombre de la cuenta'], ['Saldo inicial', 'numero'], ['Débito', 'numero'],
                    ['Crédito', 'numero'], ['Saldo final', 'numero']];
                $source = "SELECT $ledger_account, $ledger_name,
                           SUM(IF($journal_date < c.fecha_desde, $deb - $cre, 0)),
                           SUM(IF($journal_date >= c.fecha_desde, $deb, 0)), SUM(IF($journal_date >= c.fecha_desde, $cre, 0)),
                           SUM($deb - $cre)
                           $join $ledger_filter AND $journal_date <= c.fecha_hasta AND $ledger_years
                           GROUP BY $ledger_account $ledger_having ORDER BY 1";
            } else {
                $columns = [['Cuenta'], ['Nombre de la cuenta'], ['Saldo', 'numero']];
                $note = 'Saldos de activos, pasivos y patrimonio a la fecha final, con los de años anteriores.';
                $result_label = 'Resultado del ejercicio';
                $source = "SELECT $ledger_account, $ledger_name,
                           SUM(IF(LEFT(m.T106CodCta, 1) = '1', $deb - $cre, $cre - $deb))
                           $join $ledger_filter AND $journal_date <= c.fecha_hasta AND $ledger_years
                           AND LEFT($ledger_account, 1) IN ('1','2','3')
                           GROUP BY $ledger_account $ledger_having
                           UNION ALL
                           SELECT '3-RESULT', ?, SUM($cre - $deb) $join
                           AND $journal_date <= c.fecha_hasta AND m.T106Agno = YEAR(c.fecha_hasta)
                           AND LEFT(m.T106CodCta, 1) IN ('4','5','6','7')
                           AND (c.codigo = '' OR LEFT('3-RESULT', CHAR_LENGTH(c.codigo)) = c.codigo)
                           HAVING COUNT(*) > 0 ORDER BY 1";
                $params[] = $result_label;
            }
            break;
        // ---- PuntoFactura reports (F6). The seller is an optional filter; sales exclude cancelled invoices.
        case 'ventas_vendedor':
            $columns = [['Vendedor'], ['Facturas', 'numero'], ['Total facturado', 'numero']];
            $source = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), COUNT(*), SUM($invoice_total)
                FROM T604FACTURA f CROSS JOIN c LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params) . '
                GROUP BY f.T604Vendedor, v.T625Nombre ORDER BY 1';
            break;
        case 'ventas_ciudad':
            $columns = [['Departamento'], ['Ciudad'], ['Facturas', 'numero'], ['Total facturado', 'numero']];
            $note = 'Ventas del período por la ciudad del cliente, sin las facturas anuladas. «Sin ciudad» agrupa los clientes que no la tienen.';
            $source = "SELECT COALESCE(NULLIF(TRIM(d.T19Nombre), ''), 'Sin departamento'), COALESCE(NULLIF(TRIM(y.T20Nombre), ''), 'Sin ciudad'), COUNT(*), SUM($invoice_total)
                FROM T604FACTURA f CROSS JOIN c LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                LEFT JOIN T20CIUDAD y ON y.T20Codigo = t.T12CodCiudad AND y.T20CodDpto = t.T12CodDpto LEFT JOIN T19DPTO d ON d.T19Codigo = t.T12CodDpto
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo)
                GROUP BY d.T19Nombre, y.T20Nombre ORDER BY 4 DESC";
            break;
        case 'ventas_tipo':
        case 'ventas_vendedor_tipo':
            $line_qty = num_sql('l.T605Cantidad');
            $line_base = num_sql('l.T605Valor');
            $line_vat = num_sql('l.T605ValorIVA');
            $line_discount = num_sql('l.T605Descuento');
            $product_type = "(SELECT TRIM(p.T603Tipo) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = l.T605CodEmpresa AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1)";
            $type_name = "CASE $product_type WHEN '1' THEN 'Artículo de bodega' WHEN '2' THEN 'Servicio' ELSE 'Sin tipo' END";
            $per_seller = $kind === 'ventas_vendedor_tipo';
            $columns = array_merge($per_seller ? [['Vendedor']] : [], [['Tipo de producto'], ['Ventas sin IVA', 'numero'], ['IVA', 'numero'], ['Descuentos', 'numero'], ['Total', 'numero']]);
            $note = 'Ventas sin IVA es cantidad por valor base. El descuento va sin IVA y el IVA ya lo tiene restado.';
            $source = 'SELECT ' . ($per_seller ? "CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), " : '')
                . "$type_name, SUM($line_qty * $line_base), SUM($line_vat), SUM($line_discount), SUM($line_qty * $line_base + $line_vat - $line_discount)
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params)
                . ($per_seller ? ' GROUP BY f.T604Vendedor, v.T625Nombre, 2 ORDER BY 1, 2' : ' GROUP BY 1 ORDER BY 1');
            break;
        case 'facturas_resumen':
            $invoice_vat = num_sql('f.T604TotalIVA');
            $invoice_discount = num_sql('f.T604TotalDescuento');
            $second_value = num_sql('f.T604TotalFormaPago2');
            $columns = [['Forma de pago'], ['Factura'], ['Fecha', 'fecha'], ['Cliente'], ['Valor sin IVA', 'numero'], ['Descuentos', 'numero'],
                ['Sin IVA menos descuentos', 'numero'], ['IVA', 'numero'], ['Total', 'numero'], ['Estado']];
            $note = 'Incluye las facturas anuladas, marcadas en la columna Estado.';
            $source = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(p.T616Nombre), ''), NULLIF(TRIM(p2.T616Nombre), '')), CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura), f.T604Fecha,
                    CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . contact_name('t') . ", '')),
                    $invoice_total - $invoice_vat + $invoice_discount, $invoice_discount, $invoice_total - $invoice_vat, $invoice_vat, $invoice_total,
                    IF(COALESCE(f.T604Cancelado, 'N') = 'S', 'Anulada', 'Activa')
                FROM T604FACTURA f CROSS JOIN c
                LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago
                LEFT JOIN T616TIPOFORMAPAGO p2 ON p2.T616Codigo = f.T604CodFormaPago2 AND $second_value > 0
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.empresa AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR f.T604CodTercero = c.codigo)";
            if (($filters['forma'] ?? '') !== '') {
                $source .= " AND ? IN (f.T604CodFormaPago, IF($second_value > 0, f.T604CodFormaPago2, NULL))";
                $params[] = $filters['forma'];
            }
            $source .= ' ORDER BY 1, ' . $invoice_date . ', CAST(f.T604NumFactura AS UNSIGNED)';
            break;
        case 'impacto':
            $line_qty = num_sql('l.T605Cantidad');
            $columns = [['Cliente'], ['Veces que compró', 'numero'], ['Cantidad', 'numero'], ['Primera compra', 'fecha'], ['Última compra', 'fecha']];
            $note = 'Cuenta las facturas activas del período en las que cada cliente compró el producto.';
            $source = "SELECT CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . contact_name('t') . ", '')), COUNT(DISTINCT f.T604Prefijo, f.T604NumFactura),
                    SUM($line_qty), DATE_FORMAT(MIN($invoice_date), '%d/%m/%Y'), DATE_FORMAT(MAX($invoice_date), '%d/%m/%Y')
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND l.T605CodConcepto = c.codigo
                  AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params) . '
                GROUP BY f.T604CodTercero, t.T12RazonSocial, t.T12Nombre, t.T12Nombre2, t.T12Apellido, t.T12Apellido2 ORDER BY 2 DESC, 1';
            break;
        case 'rotacion':
            $line_qty = num_sql('l.T605Cantidad');
            $returned = num_sql('m.T612Cantidad');
            $columns = [['Código'], ['Producto'], ['Vendido', 'numero'], ['Devuelto', 'numero'], ['Neto', 'numero']];
            $note = 'Vendido: facturas activas. Devuelto: devoluciones de clientes del período. Sin código se listan todos los productos con movimiento.';
            $x_name = '(SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = x.empresa AND p.T603Codigo = x.codigo ORDER BY p.T603CodTemporada LIMIT 1)';
            $source = "SELECT x.codigo, $x_name, SUM(x.vendido), SUM(x.devuelto), SUM(x.vendido) - SUM(x.devuelto)
                FROM (
                    SELECT l.T605CodConcepto AS codigo, $line_qty AS vendido, 0 AS devuelto, c.empresa AS empresa
                    FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                      AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR l.T605CodConcepto = c.codigo)
                    UNION ALL
                    SELECT m.T612CodArticulo, 0, $returned, c.empresa
                    FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno
                      AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                      AND $purchase_date BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR m.T612CodArticulo = c.codigo)
                ) x GROUP BY x.empresa, x.codigo ORDER BY 2, 1";
            break;
        case 'iva_ventas':
            $columns = [['Prefijo'], ['% IVA', 'numero'], ['Base ventas', 'numero'], ['IVA ventas', 'numero'], ['Descuentos', 'numero'], ['Base devoluciones', 'numero'],
                ['IVA devoluciones', 'numero'], ['Base neta', 'numero'], ['Total neto con IVA', 'numero']];
            $note = 'Agrupa por prefijo de la factura y porcentaje de IVA. Las devoluciones se asignan al prefijo de su factura. El descuento va sin IVA y se resta de la base neta.';
            $source = "SELECT x.prefijo, x.porc, SUM(x.base_v), SUM(x.iva_v), SUM(x.desc_v), SUM(x.base_d), SUM(x.iva_d), SUM(x.base_v) - SUM(x.desc_v) - SUM(x.base_d), SUM(x.base_v + x.iva_v - x.desc_v - x.base_d - x.iva_d)
                FROM (
                    SELECT f.T604Prefijo AS prefijo, " . num_sql('l.T605PorcIVA') . " AS porc, " . num_sql('l.T605Cantidad') . ' * ' . num_sql('l.T605Valor') . " AS base_v,
                        " . num_sql('l.T605ValorIVA') . " AS iva_v, " . num_sql('l.T605Descuento') . " AS desc_v, 0 AS base_d, 0 AS iva_d
                    FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                    UNION ALL
                    SELECT h.T611Prefijo, " . num_sql('m.T612PorcIVA') . ", 0, 0, 0, " . $return_base . ", " . num_sql('m.T612ValorIVA') . "
                    FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno
                      AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                      AND $purchase_date BETWEEN c.fecha_desde AND c.fecha_hasta
                ) x GROUP BY x.prefijo, x.porc ORDER BY 1, 2";
            break;
        case 'ventas_forma_pago':
            require_once __DIR__ . '/../extras/pos/logic.php';
            $columns = [['Forma de pago'], ['Facturas', 'numero'], ['Total', 'numero']];
            $note = 'Facturas no anuladas del período, sin restar devoluciones. Una factura con dos formas de pago cuenta en ambas.';
            $sources = '';
            foreach (POS_SOURCES as $key => $label) {
                if ($key !== 'contado') {
                    $sources .= " WHEN '$key' THEN '$label'";
                }
            }
            $sources .= " WHEN 'bono' THEN 'BONO' WHEN 'apartado' THEN 'APARTADO'";
            $invoice_key = "CONCAT(f.T604Prefijo, '-', f.T604NumFactura)";
            $second_value = num_sql('f.T604TotalFormaPago2');
            $period = "f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta";
            $pos_match = 'p.Empresa = f.T604CodEmpresa AND p.Prefijo = f.T604Prefijo AND p.Factura = f.T604NumFactura';
            // A POS sale keeps its real payment sources apart; the invoice header holds only one of them
            $source = "SELECT z.forma, z.facturas, z.total FROM (
                    SELECT x.forma, COUNT(DISTINCT x.factura) AS facturas, SUM(x.valor) AS total FROM (
                        SELECT CASE p.Fuente WHEN 'contado' THEN 'CONTADO' WHEN 'credito' THEN TRIM(t.T616Nombre)$sources ELSE p.Fuente END AS forma, $invoice_key AS factura, " . num_sql('p.Valor') . " AS valor
                        FROM T604FACTURA f CROSS JOIN c JOIN SORI_POS_PAGO p ON $pos_match LEFT JOIN T616TIPOFORMAPAGO t ON t.T616Codigo = f.T604CodFormaPago WHERE $period
                        UNION ALL
                        SELECT TRIM(t.T616Nombre), $invoice_key, IF($second_value > 0, " . num_sql('f.T604TotalFormaPago1') . ", $invoice_total)
                        FROM T604FACTURA f CROSS JOIN c LEFT JOIN T616TIPOFORMAPAGO t ON t.T616Codigo = f.T604CodFormaPago WHERE $period AND NOT EXISTS (SELECT 1 FROM SORI_POS_PAGO p WHERE $pos_match)
                        UNION ALL
                        SELECT TRIM(t.T616Nombre), $invoice_key, $second_value
                        FROM T604FACTURA f CROSS JOIN c LEFT JOIN T616TIPOFORMAPAGO t ON t.T616Codigo = f.T604CodFormaPago2 WHERE $period AND $second_value > 0 AND NOT EXISTS (SELECT 1 FROM SORI_POS_PAGO p WHERE $pos_match)
                    ) x GROUP BY x.forma
                    UNION ALL
                    SELECT 'TOTAL', COUNT(*), SUM($invoice_total) FROM T604FACTURA f CROSS JOIN c WHERE $period HAVING COUNT(*) > 0
                ) z ORDER BY z.forma = 'TOTAL', z.forma";
            break;
        case 'entradas_salidas':
            $stock_qty = num_sql('m.T612Cantidad');
            $columns = [['Fecha', 'fecha'], ['Documento'], ['Movimiento'], ['Código'], ['Producto'], ['Bodega'], ['Entradas', 'numero'], ['Salidas', 'numero']];
            $note = 'Compras, devoluciones, ajustes, traslados y bajas del período. Las ventas facturadas no se incluyen: véalas en Kardex por producto.';
            $source = "SELECT $purchase_date, CONCAT_WS('-', h.T611TipoTransaccion, h.T611NumeroDoc), x.T617Nombre, m.T612CodArticulo,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = m.T612CodArticulo ORDER BY p.T603CodTemporada LIMIT 1),
                    m.T612CodCentro, IF(x.T617Tipo IN ('E','D'), $stock_qty, 0), IF(x.T617Tipo IN ('S','B'), $stock_qty, 0)
                FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa
                  AND m.T612Agno = h.T611Agno AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo IN ('E','D','S','B')
                CROSS JOIN c
                WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S' AND $stock_movement
                  AND $purchase_date BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR m.T612CodArticulo = c.codigo)
                ORDER BY 1, h.T611TipoTransaccion, CAST(h.T611NumeroDoc AS UNSIGNED), h.T611NumeroDoc,
                    m.T612CodArticulo, CAST(m.T612Consecutivo AS UNSIGNED), m.T612Consecutivo";
            break;
        case 'cierre_caja':
            $columns = [['Vendedor'], ['Efectivo', 'numero'], ['Otros medios de pago', 'numero'], ['Crédito', 'numero'], ['Bonos', 'numero'], ['Apartados', 'numero'], ['Total ventas', 'numero'], ['Abonos recibidos', 'numero'], ['Reintegros de apartados', 'numero'], ['Devoluciones en efectivo', 'numero']];
            $note = 'Las ventas del POS se distribuyen por sus fuentes de pago. Las demás ventas se distribuyen por las formas de pago de la factura. El código 1 se cuenta como efectivo. «Apartados» son ventas pagadas antes con abonos, que cuentan como «Abonos recibidos» el día en que entran. Los anticipos de folios de hotel, aunque el folio siga abierto, y los bonos prepagados vendidos también cuentan en «Abonos recibidos» el día en que entra el dinero. Los reintegros de apartados se muestran en su propia columna. «Devoluciones en efectivo» es el dinero entregado por devoluciones de clientes en el período y se resta del efectivo al cuadrar la caja. Los gastos del día no se incluyen.';
            $layaway_amount = num_sql('ab.Valor');
            $payment_date = date_sql('a.T626Fecha');
            $bonus_payments = bonus_payment_codes_sql();
            $second_value = num_sql('f.T604TotalFormaPago2');
            $payment_code = "COALESCE(IF(m.posicion = 1, f.T604CodFormaPago, f.T604CodFormaPago2), '')";
            $payment_value = "IF(m.posicion = 2, $second_value, IF($second_value > 0, " . num_sql('f.T604TotalFormaPago1') . ", $invoice_total))";
            $is_bonus = "$payment_code IN $bonus_payments";
            $pos_match = 'pp.Empresa = f.T604CodEmpresa AND pp.Prefijo = f.T604Prefijo AND pp.Factura = f.T604NumFactura';
            $pos_value = num_sql('pp.Valor');
            $period = "f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta";
            $source = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(x.vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), SUM(x.efectivo), SUM(x.otros), SUM(x.credito),
                    SUM(x.bonos), SUM(x.apartados), SUM(x.efectivo + x.otros + x.credito + x.bonos + x.apartados), SUM(x.abonos), SUM(x.reintegros), SUM(x.devuelto)
                FROM (
                    SELECT f.T604Vendedor AS vendedor,
                        IF(NOT ($is_bonus) AND COALESCE(p.T616Cartera, 'N') <> 'S' AND $payment_code = '1', $payment_value, 0) AS efectivo,
                        IF(NOT ($is_bonus) AND COALESCE(p.T616Cartera, 'N') <> 'S' AND $payment_code <> '1', $payment_value, 0) AS otros,
                        IF(NOT ($is_bonus) AND p.T616Cartera = 'S', $payment_value, 0) AS credito,
                        IF($is_bonus, $payment_value, 0) AS bonos, 0 AS apartados, 0 AS abonos, 0 AS reintegros, 0 AS devuelto
                    FROM T604FACTURA f CROSS JOIN c CROSS JOIN (SELECT 1 AS posicion UNION ALL SELECT 2) m
                    LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = $payment_code
                    WHERE $period AND (m.posicion = 1 OR $second_value > 0)
                      AND NOT EXISTS (SELECT 1 FROM SORI_POS_PAGO pp WHERE $pos_match)" . report_seller('f.T604Vendedor', $filters, $params) . "
                    UNION ALL
                    SELECT f.T604Vendedor, IF(pp.Fuente = 'contado', $pos_value, 0),
                        IF(pp.Fuente NOT IN ('contado', 'credito', 'bono', 'apartado'), $pos_value, 0),
                        IF(pp.Fuente = 'credito', $pos_value, 0), IF(pp.Fuente = 'bono', $pos_value, 0), IF(pp.Fuente = 'apartado', $pos_value, 0), 0, 0, 0
                    FROM T604FACTURA f CROSS JOIN c JOIN SORI_POS_PAGO pp ON $pos_match
                    WHERE $period" . report_seller('f.T604Vendedor', $filters, $params) . "
                    UNION ALL
                    SELECT f.T604Vendedor, 0, 0, 0, 0, 0, " . num_sql('a.T626Valor') . ", 0, 0
                    FROM T626ABONO a JOIN T604FACTURA f ON f.T604CodEmpresa = a.T626CodEmpresa
                        AND f.T604Prefijo = a.T626Prefijo AND f.T604NumFactura = a.T626NumFactura AND f.T604CodTercero = a.T626CodTercero
                    JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                    CROSS JOIN c WHERE a.T626CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $payment_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params) . "
                    UNION ALL
                    SELECT a.T626Vendedor, 0, 0, 0, 0, 0, " . num_sql('a.T626Valor') . ", 0, 0
                    FROM T626ABONO a CROSS JOIN c WHERE a.T626CodEmpresa = c.empresa AND TRIM(a.T626NumFactura) = '' AND TRIM(a.T626Folio) NOT IN ('', '0')
                        AND " . num_sql('a.T626Valor') . " <> 0 AND $payment_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('a.T626Vendedor', $filters, $params) . "
                    UNION ALL
                    SELECT ' ', 0, 0, 0, 0, 0, " . num_sql('b.T709Valor') . ", 0, 0
                    FROM T709BONO b CROSS JOIN c WHERE b.T709CodEmpresa = c.empresa AND b.T709Tipo = 'PREPAGADO'
                        AND NOT EXISTS (SELECT 1 FROM SORI_BONOSALDO s WHERE s.Empresa = b.T709CodEmpresa AND s.Bono = b.T709Numero)
                        AND " . date_sql('b.T709Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller("' '", $filters, $params) . "
                    UNION ALL
                    SELECT ap.Vendedor, 0, 0, 0, 0, 0, GREATEST($layaway_amount, 0), GREATEST(-($layaway_amount), 0), 0
                    FROM SORI_POS_ABONO ab JOIN SORI_POS_APARTADO ap ON ap.Empresa = ab.Empresa AND ap.Numero = ab.Apartado
                    CROSS JOIN c WHERE ab.Empresa = c.empresa AND " . date_sql('ab.Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('ap.Vendedor', $filters, $params) . "
                    UNION ALL
                    SELECT h.T611Vendedor, 0, 0, 0, 0, 0, 0, 0, " . return_net_sql('h') . " - COALESCE(br.Importe, 0)
                    FROM T611DOCUMENTO h CROSS JOIN c LEFT JOIN SORI_BONOREINTEGRO br ON br.Empresa = h.T611CodEmpresa AND br.Agno = h.T611Agno AND br.Numero = h.T611NumeroDoc
                    WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S' AND h.T611FormaPago = '1'
                      AND " . date_sql('h.T611Fecha') . " BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('h.T611Vendedor', $filters, $params) . "
                ) x LEFT JOIN T625VENDEDOR v ON v.T625Codigo = x.vendedor GROUP BY x.vendedor, v.T625Nombre ORDER BY 1";
            break;
        case 'diario':
            $line_qty = num_sql('l.T605Cantidad');
            $line_base = num_sql('l.T605Valor');
            $line_vat = num_sql('l.T605ValorIVA');
            $line_discount = num_sql('l.T605Descuento');
            $line_rate = num_sql('l.T605PorcIVA');
            $columns = [['Fecha', 'fecha'], ['Prefijo'], ['Factura inicial'], ['Factura final'], ['Facturas', 'numero'], ['Ventas gravadas', 'numero'], ['Ventas sin IVA', 'numero'], ['IVA', 'numero'], ['Descuentos', 'numero'], ['Total', 'numero']];
            $note = 'Informe diario por prefijo. Gravadas son las líneas con IVA; sin IVA son las exentas o excluidas. Los descuentos van sin IVA.';
            $source = "SELECT DATE_FORMAT(x.fecha, '%d/%m/%Y'), x.prefijo, MIN(x.numero), MAX(x.numero), COUNT(*),
                    SUM(x.gravadas), SUM(x.sin_iva), SUM(x.iva), SUM(x.descuentos), SUM(x.total)
                FROM (
                    SELECT $invoice_date AS fecha, f.T604Prefijo AS prefijo, CAST(f.T604NumFactura AS UNSIGNED) AS numero,
                        SUM(IF($line_rate > 0, $line_qty * $line_base, 0)) AS gravadas,
                        SUM(IF($line_rate > 0, 0, $line_qty * $line_base)) AS sin_iva,
                        SUM($line_vat) AS iva, SUM($line_discount) AS descuentos, MAX($invoice_total) AS total
                    FROM T604FACTURA f LEFT JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                      AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                      AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params) . "
                    GROUP BY $invoice_date, f.T604Prefijo, f.T604NumFactura
                ) x GROUP BY x.fecha, x.prefijo ORDER BY x.fecha, 2";
            break;
        case 'devoluciones_clientes':
            $columns = [['Fecha', 'fecha'], ['Devolución'], ['Código'], ['Producto'], ['Cantidad', 'numero'], ['Valor unitario sin IVA', 'numero'], ['Descuento sin IVA', 'numero'], ['IVA', 'numero'], ['Total con IVA', 'numero']];
            $source = "SELECT h.T611Fecha, CONCAT_WS('-', h.T611TipoTransaccion, h.T611NumeroDoc), m.T612CodArticulo,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = h.T611CodEmpresa AND p.T603Codigo = m.T612CodArticulo ORDER BY p.T603CodTemporada LIMIT 1),
                    " . num_sql('m.T612Cantidad') . ", " . $return_value . ", " . num_sql('m.T612ValorDescuento') . ", " . num_sql('m.T612ValorIVA') . ",
                    " . $return_base . ' + ' . num_sql('m.T612ValorIVA') . "
                FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno
                  AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S'
                  AND $purchase_date BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR m.T612CodArticulo = c.codigo)
                ORDER BY $purchase_date, CAST(h.T611NumeroDoc AS UNSIGNED), h.T611NumeroDoc,
                    CAST(m.T612Consecutivo AS UNSIGNED), m.T612Consecutivo, m.T612CodArticulo";
            break;
        case 'comision_contado':
        case 'comision_credito':
            $credit = $kind === 'comision_credito';
            $invoice_vat = num_sql('f.T604TotalIVA');
            $invoice_discount = num_sql('f.T604TotalDescuento');
            $invoice_returns = 'COALESCE(r.base, 0)';
            $returns_by_invoice = '(SELECT d.T611CodEmpresa AS empresa, d.T611Prefijo AS prefijo, d.T611NumFactura AS factura, SUM(' . num_sql('d.T611ValorBase') . ' - ' . num_sql('d.T611ValorDescuento') . ") AS base
                FROM T611DOCUMENTO d WHERE d.T611TipoTransaccion = '6' AND COALESCE(d.T611Anular, 'N') <> 'S'
                GROUP BY d.T611CodEmpresa, d.T611Prefijo, d.T611NumFactura)";
            $percent = '(SELECT ' . num_sql($credit ? 'e.T10ComisionCredito' : 'e.T10ComisionContado') . ' FROM T10EMPRESA e WHERE e.T10CodEmpresa = c.empresa)';
            $columns = [['Vendedor'], ['Factura'], ['Fecha', 'fecha'], ['Total', 'numero'], ['IVA después del descuento', 'numero'], ['Descuento', 'numero'], ['Devoluciones sin IVA', 'numero'], ['Base', 'numero'], ['% comisión', 'numero'], ['Comisión', 'numero']];
            $note = 'Base: total de la factura menos el IVA después del descuento y menos las devoluciones sin IVA. El porcentaje sale de la empresa.';
            $source = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura), f.T604Fecha,
                    $invoice_total, $invoice_vat, $invoice_discount, $invoice_returns, $invoice_total - $invoice_vat - $invoice_returns, $percent,
                    ROUND(($invoice_total - $invoice_vat - $invoice_returns) * $percent / 100, 2)
                FROM T604FACTURA f CROSS JOIN c JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = '" . ($credit ? 'S' : 'N') . "'
                LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                LEFT JOIN $returns_by_invoice r ON r.empresa = f.T604CodEmpresa AND r.prefijo = f.T604Prefijo AND r.factura = f.T604NumFactura
                WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params) . "
                ORDER BY 1, $invoice_date, CAST(f.T604NumFactura AS UNSIGNED)";
            break;
        case 'comision_recaudo':
            $payment_date = date_sql('a.T626Fecha');
            $value = num_sql('a.T626Valor');
            $invoice_vat = num_sql('f.T604TotalIVA');
            $vat_payment = "IF($invoice_total > 0, $value * $invoice_vat / $invoice_total, 0)";
            $percent = '(SELECT ' . num_sql('e.T10ComisionRecaudo') . ' FROM T10EMPRESA e WHERE e.T10CodEmpresa = c.empresa)';
            $columns = [['Vendedor'], ['Factura'], ['Abono'], ['Fecha', 'fecha'], ['Recaudo', 'numero'], ['IVA del recaudo', 'numero'], ['Base', 'numero'], ['% comisión', 'numero'], ['Comisión', 'numero']];
            $note = 'El IVA del recaudo es proporcional al IVA de la factura después del descuento. Base: recaudo menos su IVA.';
            $source = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(f.T604Vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura),
                    CONCAT_WS('-', a.T626PrefijoAbono, a.T626NumAbono), a.T626Fecha, $value, $vat_payment, $value - $vat_payment, $percent, ROUND(($value - $vat_payment) * $percent / 100, 2)
                FROM T626ABONO a JOIN T604FACTURA f ON f.T604CodEmpresa = a.T626CodEmpresa AND f.T604Prefijo = a.T626Prefijo AND f.T604NumFactura = a.T626NumFactura
                JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                CROSS JOIN c LEFT JOIN T625VENDEDOR v ON v.T625Codigo = f.T604Vendedor
                WHERE a.T626CodEmpresa = c.empresa AND a.T626CodTercero = f.T604CodTercero AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $payment_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params) . "
                ORDER BY 1, $payment_date, 3";
            break;
        case 'comision_articulo':
            $line_qty = num_sql('l.T605Cantidad');
            $line_base = '(' . $line_qty . ' * ' . num_sql('l.T605Valor') . ')';
            $line_vat = num_sql('l.T605ValorIVA');
            $line_discount = num_sql('l.T605Descuento');
            $columns = [['Vendedor'], ['Código'], ['Producto'], ['Cantidad', 'numero'], ['Ventas sin IVA', 'numero'], ['IVA', 'numero'], ['Descuento sin IVA', 'numero'], ['Devoluciones sin IVA', 'numero'], ['% comisión', 'numero'], ['Base', 'numero'], ['Comisión', 'numero']];
            $note = 'Base: ventas sin IVA menos el descuento sin IVA y las devoluciones sin IVA. El porcentaje sale de cada producto.';
            $source = "SELECT CONCAT_WS(' · ', NULLIF(TRIM(z.vendedor), ''), NULLIF(TRIM(v.T625Nombre), '')), z.codigo,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = z.empresa AND p.T603Codigo = z.codigo ORDER BY p.T603CodTemporada LIMIT 1),
                    SUM(z.cantidad), SUM(z.base), SUM(z.iva), SUM(z.descuento), SUM(z.devolucion), z.porc,
                    SUM(z.base - z.descuento - z.devolucion), ROUND(SUM(z.base - z.descuento - z.devolucion) * z.porc / 100, 2)
                FROM (
                    SELECT f.T604Vendedor AS vendedor, l.T605CodConcepto AS codigo, c.empresa AS empresa, $line_qty AS cantidad, $line_base AS base,
                        $line_vat AS iva, $line_discount AS descuento, 0 AS devolucion,
                        (SELECT " . num_sql('p.T603PorcComision') . " FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1) AS porc
                    FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                    CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params) . "
                    UNION ALL
                    SELECT f.T604Vendedor, m.T612CodArticulo, c.empresa, 0, 0, 0, 0, " . $return_base . ",
                        (SELECT " . num_sql('p.T603PorcComision') . " FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = m.T612CodArticulo ORDER BY p.T603CodTemporada LIMIT 1)
                    FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa AND m.T612Agno = h.T611Agno AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                    JOIN T604FACTURA f ON f.T604CodEmpresa = h.T611CodEmpresa AND f.T604Prefijo = h.T611Prefijo AND f.T604NumFactura = h.T611NumFactura
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.empresa AND h.T611TipoTransaccion = '6' AND COALESCE(h.T611Anular, 'N') <> 'S' AND $purchase_date BETWEEN c.fecha_desde AND c.fecha_hasta" . report_seller('f.T604Vendedor', $filters, $params) . "
                ) z LEFT JOIN T625VENDEDOR v ON v.T625Codigo = z.vendedor GROUP BY z.vendedor, v.T625Nombre, z.codigo, z.empresa, z.porc ORDER BY 1, 3";
            break;
        case 'compras_fecha':
            $columns = [['Documento'], ['Fecha', 'fecha'], ['Factura del proveedor'], ['Proveedor'], ['Subtotal', 'numero'], ['IVA', 'numero'], ['Descuentos', 'numero'], ['Total', 'numero']];
            $source = "SELECT CONCAT_WS('-', h.T611TipoTransaccion, h.T611NumeroDoc), h.T611Fecha, h.T611NumFactura,
                    CONCAT_WS(' · ', h.T611CodProveedor, NULLIF(" . contact_name('t') . ", '')), " . num_sql('h.T611ValorBase') . ', ' . num_sql('h.T611ValorIVA') . ', ' . num_sql('h.T611ValorDescuento') . ', ' . num_sql('h.T611ValorTtFactura') . "
                FROM T611DOCUMENTO h JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
                CROSS JOIN c LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
                WHERE h.T611CodEmpresa = c.empresa AND COALESCE(h.T611Anular, 'N') <> 'S' AND $purchase_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR h.T611CodProveedor = c.codigo)
                ORDER BY $purchase_date, CAST(h.T611NumeroDoc AS UNSIGNED)";
            break;
        case 'cargue':
            if (!preg_match('/^([A-Za-z0-9]{1,5})-(\d{1,10})-(\d{1,10})$/', $code, $m)) {
                throw new InvalidArgumentException('Use prefijo-factura inicial-factura final, por ejemplo 1-100-120.');
            }
            $line_qty = num_sql('l.T605Cantidad');
            $columns = [['Código'], ['Producto'], ['Cantidad', 'numero']];
            $note = 'Suma de los productos de las facturas activas del prefijo, de la factura inicial a la final.';
            $params = [$company, $from, $to, '', $m[1], (int) $m[2], (int) $m[3]];
            $source = "SELECT l.T605CodConcepto, (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.empresa AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1),
                    SUM($line_qty)
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c WHERE f.T604CodEmpresa = c.empresa AND COALESCE(f.T604Cancelado, 'N') <> 'S' AND f.T604Prefijo = ?
                  AND CAST(f.T604NumFactura AS UNSIGNED) BETWEEN ? AND ?
                GROUP BY c.empresa, l.T605CodConcepto ORDER BY 2, 1";
            break;
        // ---- PuntoCont accounting reports (F9): chart of accounts, general ledger, financial statements and withholding certificates.
        case 'plan_cuentas':
            $columns = [['Cuenta'], ['Nombre'], ['Nivel', 'numero'], ['Naturaleza'], ['Movimiento']];
            $note = 'Plan de cuentas del ejercicio de la fecha final. Sin prefijo se listan todas las cuentas.';
            $source = "SELECT a.T100CodCta, TRIM(a.T100Nombre), " . num_sql('a.T100Nivel') . ", IF(TRIM(a.T100Naturaleza) = '1', 'Débito', 'Crédito'), IF(a.T100Movimiento = 'S', 'Sí', 'No')
                FROM T100CUENTA a CROSS JOIN c
                WHERE a.T100CodEmpresa = c.empresa AND a.T100Agno = YEAR(c.fecha_hasta) AND (c.codigo = '' OR LEFT(a.T100CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                ORDER BY a.T100CodCta";
            break;
        case 'mayor':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columns = [['Mes'], ['Cuenta'], ['Nombre de la cuenta'], ['Débito', 'numero'], ['Crédito', 'numero'], ['Saldo del mes', 'numero']];
            $note = 'Libro diario mayor: movimiento de cada mes por cuenta de cuatro dígitos. El saldo es débito menos crédito.';
            $source = "SELECT DATE_FORMAT($journal_date, '%Y-%m'), LEFT(m.T106CodCta, 4),
                    (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = LEFT(m.T106CodCta, 4) LIMIT 1),
                    SUM($deb), SUM($cre), SUM($deb - $cre)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $journal_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                GROUP BY 1, 2, m.T106CodEmpresa, m.T106Agno, LEFT(m.T106CodCta, 4) ORDER BY 1, 2";
            break;
        case 'presupuesto_ejecucion':
            $budget = num_sql('a.T100Presupuesto');
            $debit = num_sql('m.T106ValorDebito');
            $credit = num_sql('m.T106ValorCredito');
            $columns = [['Cuenta'], ['Nombre'], ['Presupuesto anual', 'numero'], ['Ejecutado al corte', 'numero'], ['Diferencia', 'numero']];
            $note = 'El ejecutado acumula movimientos vigentes del ejercicio hasta el corte, según la naturaleza de la cuenta. Excluye el cierre anual.';
            $source = ", execution AS (
                    SELECT m.T106CodCta AS cuenta, SUM($debit - $credit) AS neto
                    FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno
                        AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                    CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND m.T106Agno = YEAR(c.fecha_hasta)
                      AND $journal_date BETWEEN MAKEDATE(YEAR(c.fecha_hasta), 1) AND c.fecha_hasta
                      AND (h.T104CodTipoDoc <> '99' OR h.T104Aplicacion IN ('RECAUDO', 'BONO')) AND COALESCE(h.T104Anulado, 'N') <> 'S'
                    GROUP BY m.T106CodCta
                ), amounts AS (
                    SELECT a.T100CodCta AS cuenta, a.T100Nombre AS nombre, $budget AS presupuesto,
                      COALESCE(IF(a.T100Naturaleza = '2', -e.neto, e.neto), 0) AS ejecutado
                    FROM T100CUENTA a CROSS JOIN c LEFT JOIN execution e ON e.cuenta = a.T100CodCta
                    WHERE a.T100CodEmpresa = c.empresa AND a.T100Agno = YEAR(c.fecha_hasta)
                      AND a.T100Movimiento = 'S' AND (c.codigo = '' OR LEFT(a.T100CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                )
                SELECT cuenta, nombre, presupuesto, ejecutado, presupuesto - ejecutado
                FROM amounts WHERE presupuesto <> 0 OR ejecutado <> 0 ORDER BY cuenta";
            break;
        case 'ingresos_gastos':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columns = [['Mes'], ['Ingresos', 'numero'], ['Costos', 'numero'], ['Gastos', 'numero'], ['Utilidad (pérdida)', 'numero']];
            $note = 'Movimientos contabilizados por mes: ingresos (4), costos de ventas y producción (6 y 7) y gastos (5). El total coincide con el Estado de ganancias y pérdidas.';
            $sums = "SUM(IF(LEFT(m.T106CodCta, 1) = '4', $cre - $deb, 0)), SUM(IF(LEFT(m.T106CodCta, 1) IN ('6', '7'), $deb - $cre, 0)),
                SUM(IF(LEFT(m.T106CodCta, 1) = '5', $deb - $cre, 0)), SUM($cre - $deb)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c
                WHERE m.T106CodEmpresa = c.empresa AND (h.T104CodTipoDoc <> '99' OR h.T104Aplicacion IN ('RECAUDO', 'BONO')) AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $journal_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7')";
            $source = "SELECT DATE_FORMAT($journal_date, '%Y-%m'), $sums GROUP BY 1
                UNION ALL
                SELECT 'TOTAL', $sums HAVING COUNT(*) > 0
                ORDER BY 1";
            break;
        case 'resultados':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columns = [['Cuenta'], ['Nombre'], ['Valor', 'numero']];
            $note = 'Estado de ganancias y pérdidas del período. Ingresos (4) menos gastos (5), costos de ventas (6) y costos de producción (7).';
            $detail = "FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = m.T106CodCta
                WHERE m.T106CodEmpresa = c.empresa AND (h.T104CodTipoDoc <> '99' OR h.T104Aplicacion IN ('RECAUDO', 'BONO')) AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $journal_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7') AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)";
            $value_account = "IF(LEFT(m.T106CodCta, 1) = '4', $cre - $deb, $deb - $cre)";
            $source = "SELECT m.T106CodCta, MAX(TRIM(a.T100Nombre)), SUM($value_account) $detail GROUP BY m.T106CodCta
                UNION ALL
                SELECT LEFT(m.T106CodCta, 1), CASE LEFT(m.T106CodCta, 1) WHEN '4' THEN 'TOTAL INGRESOS' WHEN '5' THEN 'TOTAL GASTOS' WHEN '6' THEN 'TOTAL COSTOS DE VENTAS' ELSE 'TOTAL COSTOS DE PRODUCCIÓN' END, SUM($value_account) $detail GROUP BY LEFT(m.T106CodCta, 1)
                UNION ALL
                SELECT '9', 'UTILIDAD (PÉRDIDA) DEL PERÍODO', SUM($cre - $deb) $detail HAVING COUNT(*) > 0
                ORDER BY 1";
            break;
        case 'patrimonio':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columns = [['Cuenta'], ['Nombre'], ['Saldo inicial', 'numero'], ['Aumentos', 'numero'], ['Disminuciones', 'numero'], ['Saldo final', 'numero']];
            $note = 'Cambios en el patrimonio (clase 3) por cuenta de dos dígitos. El saldo inicial incluye los años anteriores. El resultado de un año no se incluye hasta su cierre.';
            $source = "SELECT LEFT(m.T106CodCta, 2),
                    (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100CodCta = LEFT(m.T106CodCta, 2) ORDER BY a.T100Agno DESC LIMIT 1),
                    SUM(IF($journal_date < c.fecha_desde, $cre - $deb, 0)), SUM(IF($journal_date >= c.fecha_desde, $cre, 0)), SUM(IF($journal_date >= c.fecha_desde, $deb, 0)), SUM($cre - $deb)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $ledger_years AND $journal_date <= c.fecha_hasta
                  AND LEFT(m.T106CodCta, 1) = '3' AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                GROUP BY m.T106CodEmpresa, LEFT(m.T106CodCta, 2) ORDER BY 1";
            break;
        case 'situacion':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columns = [['Cuenta'], ['Nombre'], ['Saldo inicial', 'numero'], ['Saldo final', 'numero'], ['Variación', 'numero'], ['Origen de fondos', 'numero'], ['Aplicación de fondos', 'numero']];
            $note = 'Cambios en la situación financiera: variación de activos, pasivos y patrimonio por cuenta de dos dígitos. El aumento de un activo aplica fondos; el aumento de un pasivo o del patrimonio los origina. El resultado del período incluye solo las cuentas de las clases 4 a 7 que coinciden con el prefijo indicado.';
            $balance = "IF(LEFT(m.T106CodCta, 1) = '1', $deb - $cre, $cre - $deb)";
            $source = "SELECT x.cuenta, x.nombre, x.inicial, x.final, x.final - x.inicial,
                    IF(x.clase = '1', IF(x.final - x.inicial < 0, x.inicial - x.final, 0), IF(x.final - x.inicial > 0, x.final - x.inicial, 0)),
                    IF(x.clase = '1', IF(x.final - x.inicial > 0, x.final - x.inicial, 0), IF(x.final - x.inicial < 0, x.inicial - x.final, 0))
                FROM (
                    SELECT LEFT(m.T106CodCta, 2) AS cuenta, LEFT(m.T106CodCta, 1) AS clase,
                        (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100CodCta = LEFT(m.T106CodCta, 2) ORDER BY a.T100Agno DESC LIMIT 1) AS nombre,
                        SUM(IF($journal_date < c.fecha_desde, $balance, 0)) AS inicial, SUM($balance) AS final
                    FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                    CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $ledger_years AND $journal_date <= c.fecha_hasta
                      AND LEFT(m.T106CodCta, 1) IN ('1', '2', '3') AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                    GROUP BY m.T106CodEmpresa, LEFT(m.T106CodCta, 2), LEFT(m.T106CodCta, 1)
                ) x
                UNION ALL
                SELECT '9', 'RESULTADO DEL PERÍODO', 0, SUM($cre - $deb), SUM($cre - $deb), IF(SUM($cre - $deb) > 0, SUM($cre - $deb), 0), IF(SUM($cre - $deb) < 0, -SUM($cre - $deb), 0)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $ledger_years AND $journal_date <= c.fecha_hasta
                  AND $journal_date >= c.fecha_desde AND LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7')
                  AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                HAVING COUNT(*) > 0
                UNION ALL
                SELECT '3-ANTERIOR', 'Resultado anterior al período sin cerrar', SUM($cre - $deb), SUM($cre - $deb), 0, 0, 0
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $ledger_years AND $journal_date < c.fecha_desde
                  AND LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7') AND (c.codigo = '' OR LEFT('3-ANTERIOR', CHAR_LENGTH(c.codigo)) = c.codigo)
                HAVING ABS(SUM($cre - $deb)) > 0.004
                ORDER BY 1";
            break;
        case 'flujo_efectivo':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columns = [['Cuenta'], ['Nombre'], ['Saldo inicial', 'numero'], ['Entradas', 'numero'], ['Salidas', 'numero'], ['Saldo final', 'numero']];
            $note = 'Flujo de efectivo: movimiento de las cuentas de caja y bancos (clase 11) por cuenta de cuatro dígitos. Entradas son los débitos y salidas los créditos del período.';
            $source = "SELECT LEFT(m.T106CodCta, 4),
                    (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100CodCta = LEFT(m.T106CodCta, 4) ORDER BY a.T100Agno DESC LIMIT 1),
                    SUM(IF($journal_date < c.fecha_desde, $deb - $cre, 0)), SUM(IF($journal_date >= c.fecha_desde, $deb, 0)), SUM(IF($journal_date >= c.fecha_desde, $cre, 0)), SUM($deb - $cre)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $ledger_years AND $journal_date <= c.fecha_hasta
                  AND LEFT(m.T106CodCta, 2) = '11' AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                GROUP BY m.T106CodEmpresa, LEFT(m.T106CodCta, 4) ORDER BY 1";
            break;
        case 'numeracion':
            $columns = [['Prefijo'], ['Primera', 'numero'], ['Última', 'numero'], ['Emitidas', 'numero'], ['Anuladas', 'numero'], ['Faltantes', 'numero']];
            $note = 'Numeración de facturas por prefijo en el período. Faltantes son los números entre la primera y la última que no existen en el sistema.';
            $source = "SELECT r.prefijo, r.primera, r.ultima, r.emitidas, r.anuladas, r.ultima - r.primera + 1 - (
                    SELECT COUNT(DISTINCT CAST(a.T604NumFactura AS UNSIGNED)) FROM T604FACTURA a
                    WHERE a.T604CodEmpresa = r.empresa AND TRIM(a.T604Prefijo) = r.prefijo
                      AND CAST(a.T604NumFactura AS UNSIGNED) BETWEEN r.primera AND r.ultima
                )
                FROM (
                    SELECT f.T604CodEmpresa AS empresa, TRIM(f.T604Prefijo) AS prefijo,
                        MIN(CAST(f.T604NumFactura AS UNSIGNED)) AS primera, MAX(CAST(f.T604NumFactura AS UNSIGNED)) AS ultima,
                        COUNT(*) AS emitidas, SUM(COALESCE(f.T604Cancelado, 'N') = 'S') AS anuladas
                    FROM T604FACTURA f CROSS JOIN c
                    WHERE f.T604CodEmpresa = c.empresa AND $invoice_date BETWEEN c.fecha_desde AND c.fecha_hasta
                    GROUP BY f.T604CodEmpresa, TRIM(f.T604Prefijo)
                ) r ORDER BY r.prefijo";
            break;
        case 'comparativo':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $prior_year = (string) ((int) $year - 1);
            $prior_start = ledger_start($bd, company_code($bd), $prior_year);
            $columns = [['Cuenta'], ['Nombre'], ['Año anterior', 'numero'], ['Año actual', 'numero'], ['Variación', 'numero'], ['Variación %', 'numero']];
            $note = 'Balance comparativo por cuenta de dos dígitos (activo, pasivo y patrimonio): saldo al corte contra el mismo corte del año anterior. El resultado de los años sin cerrar va en la línea 3-RESULT.';
            $balance = "IF(LEFT(m.T106CodCta, 1) = '1', $deb - $cre, $cre - $deb)";
            $source = "SELECT x.cuenta, x.nombre, x.anterior, x.actual, x.actual - x.anterior, IF(x.anterior <> 0, ROUND((x.actual - x.anterior) * 100 / ABS(x.anterior), 2), NULL)
                FROM (
                    SELECT IF(LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7'), '3-RESULT', LEFT(m.T106CodCta, 2)) AS cuenta,
                        IF(LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7'), 'Resultado sin cerrar',
                            (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100CodCta = LEFT(m.T106CodCta, 2) ORDER BY a.T100Agno DESC LIMIT 1)) AS nombre,
                        SUM(IF(m.T106Agno BETWEEN '$prior_start' AND '$prior_year' AND $journal_date <= DATE_SUB(c.fecha_hasta, INTERVAL 1 YEAR), $balance, 0)) AS anterior,
                        SUM(IF($ledger_years AND $journal_date <= c.fecha_hasta, $balance, 0)) AS actual
                    FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                    CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND m.T106Agno BETWEEN '$prior_start' AND '$year'
                      AND LEFT(m.T106CodCta, 1) IN ('1', '2', '3', '4', '5', '6', '7') AND (c.codigo = '' OR LEFT(IF(LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7'), '3-RESULT', m.T106CodCta), CHAR_LENGTH(c.codigo)) = c.codigo)
                    GROUP BY m.T106CodEmpresa, 1
                ) x WHERE x.cuenta <> '3-RESULT' OR x.anterior <> 0 OR x.actual <> 0 ORDER BY 1";
            break;
        case 'libro_inventario':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $natural = "IF(LEFT(m.T106CodCta, 1) = '1', $deb - $cre, $cre - $deb)";
            $columns = [['Cuenta'], ['Nombre'], ['Saldo de años anteriores', 'numero'], ['Débito', 'numero'], ['Crédito', 'numero'], ['Saldo', 'numero']];
            $note = 'Libro de inventario y balance: cuentas de activo (1), pasivo (2) y patrimonio (3) a cuatro dígitos, con el saldo de años anteriores, el débito y el crédito del año y el saldo a la fecha final. El saldo de pasivo y patrimonio es crédito menos débito. El resultado de los años sin cerrar va en la línea 3-RESULT.';
            $source = "SELECT IF(LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7'), '3-RESULT', LEFT(m.T106CodCta, 4)),
                    IF(LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7'), 'Resultado sin cerrar',
                        (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100CodCta = LEFT(m.T106CodCta, 4) ORDER BY a.T100Agno DESC LIMIT 1)),
                    SUM(IF(m.T106Agno < '$year', $natural, 0)), SUM(IF(m.T106Agno = '$year', $deb, 0)), SUM(IF(m.T106Agno = '$year', $cre, 0)), SUM($natural)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $ledger_years AND $journal_date <= c.fecha_hasta
                  AND LEFT(m.T106CodCta, 1) IN ('1', '2', '3', '4', '5', '6', '7') AND (c.codigo = '' OR LEFT(IF(LEFT(m.T106CodCta, 1) IN ('4', '5', '6', '7'), '3-RESULT', m.T106CodCta), CHAR_LENGTH(c.codigo)) = c.codigo)
                GROUP BY m.T106CodEmpresa, 1 HAVING SUM(IF(m.T106Agno = '$year', $deb + $cre, 0)) <> 0 OR ABS(SUM($natural)) > 0.004 ORDER BY 1";
            break;
        case 'comprobante_resumen':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $columns = [['Cuenta'], ['Nombre'], ['Débito', 'numero'], ['Crédito', 'numero']];
            $note = 'Libro comprobante resumen: cada cuenta con el débito y el crédito de sus movimientos entre las fechas indicadas, sin los documentos anulados.';
            $source = "SELECT m.T106CodCta,
                    (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100CodCta = m.T106CodCta ORDER BY a.T100Agno DESC LIMIT 1),
                    SUM($deb), SUM($cre)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $journal_date BETWEEN c.fecha_desde AND c.fecha_hasta
                  AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                GROUP BY m.T106CodEmpresa, m.T106CodCta HAVING SUM($deb) + SUM($cre) <> 0 ORDER BY 1";
            break;
        case 'consecutivos':
            $columns = [['Año'], ['Tipo de comprobante'], ['Falta desde', 'numero'], ['Falta hasta', 'numero'], ['Cantidad', 'numero']];
            $note = 'Consecutivos que faltan en los comprobantes contables de cada año y tipo de comprobante entre las fechas indicadas, desde el primero hasta el último que existe. Sirve para ver cuáles se borraron o no pasaron de facturación a contabilidad. Sin filas, no falta ninguno. Con documento se limita a un tipo.';
            $source = "SELECT g.anio, g.tipo, g.numero + 1, g.siguiente - 1, g.siguiente - g.numero - 1
                FROM (
                    SELECT r.anio, r.tipo, CAST(d.T104NumeroDoc AS UNSIGNED) AS numero,
                        LEAD(CAST(d.T104NumeroDoc AS UNSIGNED)) OVER (PARTITION BY r.anio, r.tipo ORDER BY CAST(d.T104NumeroDoc AS UNSIGNED)) AS siguiente
                    FROM (
                        SELECT h.T104CodEmpresa AS empresa, h.T104Agno AS anio, TRIM(h.T104CodTipoDoc) AS tipo,
                            MIN(CAST(h.T104NumeroDoc AS UNSIGNED)) AS primero, MAX(CAST(h.T104NumeroDoc AS UNSIGNED)) AS ultimo
                        FROM T104DOCUMENTO h CROSS JOIN c
                        WHERE h.T104CodEmpresa = c.empresa AND $journal_date BETWEEN c.fecha_desde AND c.fecha_hasta
                          AND TRIM(h.T104CodTipoDoc) <> '' AND (c.codigo = '' OR TRIM(h.T104CodTipoDoc) = c.codigo)
                          AND TRIM(h.T104NumeroDoc) REGEXP '^[0-9]+$'
                        GROUP BY h.T104CodEmpresa, h.T104Agno, TRIM(h.T104CodTipoDoc)
                    ) r JOIN T104DOCUMENTO d ON d.T104CodEmpresa = r.empresa AND d.T104Agno = r.anio
                      AND TRIM(d.T104CodTipoDoc) = r.tipo AND TRIM(d.T104NumeroDoc) REGEXP '^[0-9]+$'
                      AND CAST(d.T104NumeroDoc AS UNSIGNED) BETWEEN r.primero AND r.ultimo
                ) g WHERE g.siguiente - g.numero > 1 ORDER BY 1, 2, 3";
            break;
        case 'libro_comparativo':
        case 'libro_comparativo_saldos':
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $semester_start = (int) substr($to, 5, 2) <= 6 ? 1 : 7;
            $month_names = [1 => 'Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
            $columns = [['Cuenta'], ['Nombre']];
            $cells = '';
            $balances = $kind === 'libro_comparativo_saldos';
            $natural = "IF(LEFT(m.T106CodCta, 1) IN ('1', '5', '6', '7', '8'), $deb - $cre, $cre - $deb)";
            // Balance and memorandum accounts carry earlier years; the result accounts start every year at zero
            $years = $balances ? "$ledger_years AND (m.T106Agno = '$year' OR LEFT(m.T106CodCta, 1) NOT IN ('4', '5', '6', '7'))" : "m.T106Agno = '$year'";
            for ($month = $semester_start; $month < $semester_start + 6; $month++) {
                $columns[] = [$month_names[$month], 'numero'];
                // A month after the end date has no balance yet
                $cells .= $balances && $month > (int) substr($to, 5, 2) ? ', NULL'
                    : ', SUM(IF(' . ($balances ? "m.T106Agno < '$year' OR MONTH($journal_date) <= $month" : "MONTH($journal_date) = $month") . ", $natural, 0))";
            }
            $note = 'Libro auxiliar comparativo del semestre de la fecha final (' . ($semester_start === 1 ? 'enero a junio' : 'julio a diciembre') . '), mes por mes, de cada cuenta a cuatro dígitos. '
                . ($balances ? 'Muestra el saldo acumulado al cierre de cada mes.' : 'Muestra el movimiento de cada mes.') . ' Con prefijo de cuenta se limita a esas cuentas.';
            $source = "SELECT LEFT(m.T106CodCta, 4),
                    (SELECT TRIM(a.T100Nombre) FROM T100CUENTA a WHERE a.T100CodEmpresa = m.T106CodEmpresa AND a.T100CodCta = LEFT(m.T106CodCta, 4) ORDER BY a.T100Agno DESC LIMIT 1)$cells
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND $years AND $journal_date <= c.fecha_hasta
                  AND (c.codigo = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.codigo)) = c.codigo)
                GROUP BY m.T106CodEmpresa, LEFT(m.T106CodCta, 4) HAVING SUM(m.T106Agno = '$year') > 0 OR ABS(SUM($natural)) > 0.004 ORDER BY 1";
            break;
        case 'relacion_terceros':
            $columns = [['Documento'], ['Nombre'], ['Dirección'], ['Ciudad'], ['Teléfono'], ['Tipos']];
            $note = 'Terceros del cliente con sus tipos: cliente (1), proveedor (2) y empleado (3). Sin documento se listan todos.';
            $source = "SELECT t.T12Nit, " . contact_name('t') . ", TRIM(t.T12Direccion),
                    (SELECT TRIM(y.T20Nombre) FROM T20CIUDAD y WHERE y.T20CodDpto = t.T12CodDpto AND y.T20Codigo = t.T12CodCiudad LIMIT 1), TRIM(t.T12Telefono),
                    (SELECT GROUP_CONCAT(CASE TRIM(p.T13CodTipoTer) WHEN '1' THEN 'Cliente' WHEN '2' THEN 'Proveedor' WHEN '3' THEN 'Empleado' ELSE TRIM(p.T13CodTipoTer) END ORDER BY p.T13CodTipoTer SEPARATOR ', ')
                       FROM T13TERCEROPORTIPO p WHERE p.T13CodEmpresa = t.T12CodEmpresa AND p.T13Nit = t.T12Nit)
                FROM T12TERCERO t CROSS JOIN c WHERE t.T12CodEmpresa = c.empresa AND (c.codigo = '' OR t.T12Nit = c.codigo) ORDER BY 2, 1";
            break;
        case 'retencion_fuente':
        case 'retencion_iva':
        case 'retencion_ica':
            $prefix_account = ['retencion_fuente' => '2365', 'retencion_iva' => '2367', 'retencion_ica' => '2368'][$kind];
            $deb = num_sql('m.T106ValorDebito');
            $cre = num_sql('m.T106ValorCredito');
            $percent = num_sql('a.T100PorcRetencion');
            $columns = [['Tercero'], ['Cuenta'], ['Concepto'], ['% retención', 'numero'], ['Base estimada', 'numero'], ['Valor retenido', 'numero']];
            $note = "Certificado de retenciones practicadas, cuentas $prefix_account, en el período. La base se estima con el porcentaje de la cuenta; sin porcentaje queda vacía.";
            $source = "SELECT CONCAT_WS(' · ', m.T106Nit, NULLIF(" . contact_name('t') . ", '')), m.T106CodCta, TRIM(a.T100Nombre), $percent,
                    IF($percent > 0, ROUND(SUM($cre - $deb) * 100 / $percent, 2), NULL), SUM($cre - $deb)
                FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                CROSS JOIN c LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno AND a.T100CodCta = m.T106CodCta
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = m.T106CodEmpresa AND t.T12Nit = m.T106Nit
                WHERE m.T106CodEmpresa = c.empresa AND COALESCE(h.T104Anulado, 'N') <> 'S' AND LEFT(m.T106CodCta, 4) = '$prefix_account'
                  AND $journal_date BETWEEN c.fecha_desde AND c.fecha_hasta AND (c.codigo = '' OR m.T106Nit = c.codigo)
                GROUP BY m.T106Nit, m.T106CodCta, a.T100Nombre, a.T100PorcRetencion, t.T12RazonSocial, t.T12Nombre, t.T12Nombre2, t.T12Apellido, t.T12Apellido2
                HAVING SUM($cre - $deb) <> 0 ORDER BY 1, 2";
            break;
    }

    $with = 'WITH c AS (SELECT ? AS empresa, CAST(? AS DATE) AS fecha_desde, CAST(? AS DATE) AS fecha_hasta, ? AS codigo)';
    $st = $bd->prepare("$with $source LIMIT " . (REPORT_ROWS + 1));
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_NUM);
    $seller_column = array_search('Vendedor', array_column($columns, 0), true);
    if ($seller_column !== false) {
        foreach ($rows as $index => $row) {
            if (trim((string) $row[$seller_column]) === '') {
                $rows[$index][$seller_column] = 'Sin vendedor';
            }
        }
    }
    // Prices without VAT keep four decimals in the database: money is shown in cents, rates and quantities as they are
    foreach ($columns as $j => $column) {
        if (($column[1] ?? '') !== 'numero' || str_starts_with($column[0], '%') || in_array($column[0], ['Cantidad', 'Entradas', 'Salidas', 'Existencias', 'Vendido', 'Devuelto', 'Neto'], true)) {
            continue;
        }
        foreach ($rows as $index => $row) {
            if ($row[$j] !== null) {
                $rows[$index][$j] = round((float) $row[$j], 2);
            }
        }
    }
    return ['columnas' => $columns, 'filas' => $rows, 'nota' => $note];
}

// Report kinds that ask for a date range
function report_uses_from(string $kind): bool
{
    return in_array($kind, ['entradas_salidas', 'ventas_forma_pago', 'ventas_ciudad', 'gastos_pagados', 'docs_descuadrados', 'docs_sin_tercero', 'docs_sin_centro', 'docs_anulados', 'compras_proveedor', 'compras_grupo', 'compras_producto', 'no_vendidos', 'auditoria', 'utilidad_producto', 'utilidad_cliente', 'utilidad_vendedor', 'utilidad_factura', 'estado_cuenta', 'ventas', 'clientes', 'articulos', 'recaudos', 'recaudos_tesoreria', 'movimientos', 'banco_revision', 'libro', 'prueba', 'ventas_vendedor', 'ventas_tipo', 'ventas_vendedor_tipo', 'facturas_resumen', 'impacto', 'rotacion', 'iva_ventas', 'cierre_caja', 'diario', 'devoluciones_clientes', 'comision_contado', 'comision_credito', 'comision_recaudo', 'comision_articulo', 'comision_tecnicos', 'compras_fecha', 'mayor', 'ingresos_gastos', 'resultados', 'patrimonio', 'situacion', 'flujo_efectivo', 'numeracion', 'comparativo', 'libro_inventario', 'comprobante_resumen', 'consecutivos', 'libro_comparativo', 'libro_comparativo_saldos', 'retencion_fuente', 'retencion_iva', 'retencion_ica'], true);
}

// Report kinds that ask for an account or document code
function report_uses_code(string $kind): bool
{
    return !in_array($kind, ['docs_descuadrados', 'docs_sin_tercero', 'docs_sin_centro', 'docs_anulados', 'ventas_forma_pago', 'ingresos_gastos', 'utilidad_vendedor', 'ventas_vendedor', 'ventas_tipo', 'ventas_vendedor_tipo', 'iva_ventas', 'numeracion', 'cierre_caja', 'diario', 'comision_contado', 'comision_credito', 'comision_recaudo', 'comision_articulo'], true);
}
