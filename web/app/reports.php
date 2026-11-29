<?php
// Read-only sales, receivables, inventory and supplier reports.
// FILE: app/reports.php
declare(strict_types=1);

const REPORT_ROW_LIMIT = 30000;

function report_options(): array
{
    return [
        'sales' => 'Ventas por período',
        'customers' => 'Ventas por cliente',
        'items' => 'Ventas por producto',
        'collections' => 'Recaudos',
        'receivables' => 'Cartera de clientes',
        'inventory' => 'Existencias',
        'movements' => 'Kardex por producto',
        'payables' => 'Cuentas por pagar',
        'voucher_balances' => 'Bonos con saldo',
        'bank_review' => 'Movimientos para conciliación',
        'ledger' => 'Libro auxiliar',
        'trial' => 'Balance de prueba',
        'balance' => 'Balance general',
    ];
}

function report_date(string $s): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $s)) {
        return false;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $date !== false && $date->format('Y-m-d') === $s;
}

function report_data(PDO $db, string $kind, string $from, string $to, string $code, array $filters = []): array
{
    $company = company_code($db);
    $source = '';
    $params = [$company, $from, $to, $code];
    $invoice_date = date_sql('f.T604Fecha');
    $purchase_date = date_sql('h.T611Fecha');
    $journal_date = date_sql('h.T104Fecha');
    $invoice_total = sql_num('f.T604Total');
    $product_name = "(SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = c.company AND p.T603Codigo = l.T605CodConcepto ORDER BY p.T603CodTemporada LIMIT 1)";
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $note = '';
    switch ($kind) {
        case 'sales':
        case 'customers':
            $group = $kind === 'sales' ? $invoice_date : 'f.T604CodTercero, name';
            $label = $kind === 'sales' ? 'Fecha' : 'Cliente';
            $select = $kind === 'sales' ? $invoice_date : "CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . party_name('t') . ", ''))";
            $columns = [[$label], ['Facturas', 'number'], ['Total facturado', 'number']];
            $source = "SELECT $select AS name, COUNT(*), SUM($invoice_total)
                FROM T604FACTURA f CROSS JOIN c
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.company AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $invoice_date BETWEEN c.date_from AND c.date_to
                  AND (c.code = '' OR f.T604CodTercero = c.code)
                GROUP BY $group ORDER BY 1";
            break;
        case 'items':
            $qty = sql_num('l.T605Cantidad');
            $base = sql_num('l.T605Valor');
            $vat = sql_num('l.T605ValorIVA');
            $discount = sql_num('l.T605Descuento');
            $columns = [['Código'], ['Producto'], ['Cantidad', 'number'], ['Total de líneas', 'number']];
            $note = 'Los totales por producto incluyen el IVA y el descuento de cada línea.';
            $source = "SELECT l.T605CodConcepto, $product_name, SUM($qty), SUM($qty * $base + $vat - $discount)
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                  AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura
                CROSS JOIN c
                WHERE f.T604CodEmpresa = c.company AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $invoice_date BETWEEN c.date_from AND c.date_to
                  AND (c.code = '' OR l.T605CodConcepto = c.code)
                GROUP BY c.company, l.T605CodConcepto ORDER BY 2, 1";
            break;
        case 'collections':
            $date = date_sql('a.T626Fecha');
            $value = sql_num('a.T626Valor');
            $withholding = sql_num('a.T626Retencion');
            $columns = [['Fecha'], ['Abono'], ['Factura'], ['Cliente'], ['Vendedor'],
                ['Valor', 'number'], ['Retención', 'number'], ['Observación']];
            $source = "SELECT $date, CONCAT_WS('-', a.T626PrefijoAbono, a.T626NumAbono),
                    CONCAT_WS('-', a.T626Prefijo, a.T626NumFactura),
                    CONCAT_WS(' · ', a.T626CodTercero, NULLIF(" . party_name('t') . ", '')),
                    f.T604Vendedor, $value, $withholding, a.T626Observacion
                FROM T626ABONO a CROSS JOIN c
                JOIN T604FACTURA f ON f.T604CodEmpresa = a.T626CodEmpresa
                  AND f.T604Prefijo = a.T626Prefijo AND f.T604NumFactura = a.T626NumFactura
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = a.T626CodEmpresa AND t.T12Nit = a.T626CodTercero
                WHERE a.T626CodEmpresa = c.company AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $date BETWEEN c.date_from AND c.date_to
                  AND (c.code = '' OR a.T626CodTercero = c.code)";
            foreach (['seller' => 'f.T604Vendedor', 'department' => 't.T12CodDpto', 'city' => 't.T12CodCiudad'] as $key => $column) {
                if (($filters[$key] ?? '') !== '') {
                    $source .= " AND $column = ?";
                    $params[] = $filters[$key];
                }
            }
            $source .= ' ORDER BY 1, 2, 3';
            break;
        case 'receivables':
            $paid = sql_num('f.T604ValorPagado');
            $returned = returned_sql('f');
            $due = date_sql('f.T604FechaVence');
            $columns = [['Factura'], ['Cliente'], ['Fecha'], ['Vence'], ['Total', 'number'], ['Pagado', 'number'],
                ['Devuelto', 'number'], ['Saldo', 'number'], ['Estado']];
            $source = "SELECT CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura),
                    CONCAT_WS(' · ', f.T604CodTercero, NULLIF(" . party_name('t') . ", '')),
                    f.T604Fecha, f.T604FechaVence, $invoice_total, $paid, $returned AS returned,
                    ($invoice_total - $paid - $returned) AS balance,
                    CASE WHEN $due < '$today' THEN 'Vencida' ELSE 'Abierta' END
                FROM T604FACTURA f CROSS JOIN c
                JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago AND p.T616Cartera = 'S'
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
                WHERE f.T604CodEmpresa = c.company AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND (c.code = '' OR f.T604CodTercero = c.code)
                HAVING balance > 0 ORDER BY 2, $due, 1";
            break;
        case 'inventory':
            $qty_in = sql_num('s.T637CantEntrada');
            $qty_out = sql_num('s.T637CantSalida');
            $columns = [['Código'], ['Producto'], ['Bodega'], ['Entradas', 'number'], ['Salidas', 'number'], ['Existencias', 'number']];
            $source = "SELECT s.T637CodConcepto,
                    (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = s.T637CodEmpresa
                      AND p.T603Codigo = s.T637CodConcepto ORDER BY p.T603CodTemporada LIMIT 1),
                    s.T637CodCentro, $qty_in, $qty_out, $qty_in - $qty_out
                FROM T637TOTALES s CROSS JOIN c WHERE s.T637CodEmpresa = c.company
                  AND (c.code = '' OR s.T637CodConcepto = c.code)
                ORDER BY 1, 3";
            break;
        case 'movements':
            $sale_qty = sql_num('l.T605Cantidad');
            $stock_qty = sql_num('m.T612Cantidad');
            $columns = [['Fecha'], ['Documento'], ['Movimiento'], ['Bodega'], ['Entradas', 'number'], ['Salidas', 'number']];
            $note = 'El kardex muestra los movimientos disponibles para el producto en el período.';
            $source = "SELECT $invoice_date, CONCAT_WS('-', f.T604Prefijo, f.T604NumFactura), 'Factura de venta', l.T605CodCentro, 0, $sale_qty
                FROM T604FACTURA f JOIN T605FACTURADETALLE l ON l.T605CodEmpresa = f.T604CodEmpresa
                  AND l.T605Prefijo = f.T604Prefijo AND l.T605NumFactura = f.T604NumFactura CROSS JOIN c
                WHERE f.T604CodEmpresa = c.company AND COALESCE(f.T604Cancelado, 'N') <> 'S'
                  AND $invoice_date BETWEEN c.date_from AND c.date_to AND l.T605CodConcepto = c.code
                UNION ALL
                SELECT $purchase_date, CONCAT_WS('-', h.T611TipoTransaccion, h.T611NumeroDoc), x.T617Nombre,
                    m.T612CodCentro, IF(x.T617Tipo IN ('E','D'), $stock_qty, 0), IF(x.T617Tipo IN ('S','B'), $stock_qty, 0)
                FROM T611DOCUMENTO h JOIN T612MOVIMIENTO m ON m.T612CodEmpresa = h.T611CodEmpresa
                  AND m.T612Agno = h.T611Agno AND m.T612TipoTransaccion = h.T611TipoTransaccion AND m.T612NumeroDoc = h.T611NumeroDoc
                JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo IN ('E','D','S','B')
                CROSS JOIN c
                WHERE h.T611CodEmpresa = c.company AND COALESCE(h.T611Anular, 'N') <> 'S'
                  AND $purchase_date BETWEEN c.date_from AND c.date_to AND m.T612CodArticulo = c.code
                ORDER BY 1, 2, 4";
            break;
        case 'payables':
            $sum_net = static fn(string $a): string => implode(' - ', array_map(
                static fn(string $f): string => sql_num($a . '.T611' . $f),
                ['ValorTtFactura', 'ValorReteRenta', 'ValorReteIVA', 'ValorReteICA']
            ));
            $net = $sum_net('h');
            $ret = $sum_net('r');
            $paid = sql_num('a.T628Valor') . ' + ' . sql_num('a.T628TotalDescuentos');
            $rdate = date_sql('r.T611Fecha');
            $old_date = date_sql('other.T611Fecha');
            $columns = [['Compra'], ['Proveedor'], ['Fecha'], ['Vence'], ['Valor neto', 'number'], ['Pagado', 'number'],
                ['Devuelto', 'number'], ['Saldo', 'number'], ['Devoluciones por conciliar', 'number']];
            $note = 'Las devoluciones con más de una compra posible se muestran por conciliar.';
            $source = ", purchases AS (
                    SELECT h.*, $purchase_date AS doc_date, $net AS net
                    FROM T611DOCUMENTO h JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion
                       AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
                    CROSS JOIN c WHERE h.T611CodEmpresa = c.company AND COALESCE(h.T611Anular, 'N') <> 'S'
                ), return_matches AS (
                    SELECT r.T611Agno, r.T611NumeroDoc, $ret AS value,
                        COUNT(*) AS candidates, MIN(other.T611Agno) AS purchase_year,
                        r.T611Prefijo, r.T611NumFactura, r.T611CodProveedor
                    FROM T611DOCUMENTO r JOIN purchases other ON other.T611CodEmpresa = r.T611CodEmpresa
                      AND other.T611TipoTransaccion = r.T611Prefijo AND other.T611NumeroDoc = r.T611NumFactura
                      AND other.T611CodProveedor = r.T611CodProveedor AND $old_date <= $rdate
                    WHERE r.T611TipoTransaccion = '3' AND COALESCE(r.T611Anular, 'N') <> 'S'
                    GROUP BY r.T611Agno, r.T611NumeroDoc, value, r.T611Prefijo, r.T611NumFactura, r.T611CodProveedor
                ), paid AS (
                    SELECT a.T628TipoTransaccion AS type, a.T628NumEntrada AS purchase, a.T628AgnoFactura AS purchase_year,
                           SUM($paid) AS value
                    FROM T628ABONOCOMPRA a CROSS JOIN c
                    WHERE a.T628CodEmpresa = c.company AND a.T628TipoAbono = '0'
                    GROUP BY type, purchase, purchase_year
                ), amounts AS (
                    SELECT h.*, COALESCE(p.value, 0) AS paid_amount,
                      COALESCE((SELECT SUM(r.value) FROM return_matches r
                        WHERE r.candidates = 1 AND r.purchase_year = h.T611Agno
                          AND r.T611Prefijo = h.T611TipoTransaccion AND r.T611NumFactura = h.T611NumeroDoc
                          AND r.T611CodProveedor = h.T611CodProveedor), 0) AS returned_amount,
                      (SELECT COUNT(*) FROM return_matches r WHERE r.candidates > 1
                        AND r.T611Prefijo = h.T611TipoTransaccion AND r.T611NumFactura = h.T611NumeroDoc
                        AND r.T611CodProveedor = h.T611CodProveedor) AS uncertain
                    FROM purchases h CROSS JOIN c
                    JOIN T616TIPOFORMAPAGO f ON f.T616Codigo = h.T611FormaPago AND f.T616Cartera = 'S'
                    LEFT JOIN paid p ON p.type = h.T611TipoTransaccion AND p.purchase = h.T611NumeroDoc AND p.purchase_year = h.T611Agno
                    WHERE c.code = '' OR h.T611CodProveedor = c.code
                )
                SELECT CONCAT_WS('-', h.T611Agno, h.T611TipoTransaccion, h.T611NumeroDoc),
                    CONCAT_WS(' · ', h.T611CodProveedor, NULLIF(" . party_name('t') . ", '')),
                    h.T611Fecha, h.T611FechaVence, h.net, h.paid_amount, h.returned_amount,
                    IF(h.uncertain > 0, NULL, h.net - h.paid_amount - h.returned_amount) AS balance, h.uncertain
                FROM amounts h LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
                HAVING balance > 0 OR h.uncertain > 0 ORDER BY 2, h.doc_date, 1";
            break;
        case 'voucher_balances':
            $value = sql_num('b.T709Valor');
            $paid = "(SELECT COALESCE(SUM(CASE WHEN f.T604NumAbono1 = b.T709Numero THEN " . sql_num('f.T604TotalFormaPago1') . " ELSE 0 END
                + CASE WHEN f.T604NumAbono2 = b.T709Numero THEN " . sql_num('f.T604TotalFormaPago2') . " ELSE 0 END), 0)
                FROM T604FACTURA f WHERE f.T604CodEmpresa = b.T709CodEmpresa AND f.T604Cancelado = 'N'
                AND (f.T604NumAbono1 = b.T709Numero OR f.T604NumAbono2 = b.T709Numero))";
            $columns = [['Número'], ['Fecha'], ['Tipo'], ['Cliente'], ['Valor', 'number'], ['Aplicado', 'number'], ['Saldo', 'number']];
            $source = "SELECT b.T709Numero, b.T709Fecha, b.T709Tipo,
                    CONCAT_WS(' · ', b.T709CodCliente, NULLIF(" . party_name('t') . ", '')),
                    $value, $paid AS paid, $value - $paid AS balance
                FROM T709BONO b CROSS JOIN c
                LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = b.T709CodEmpresa AND t.T12Nit = b.T709CodCliente
                WHERE b.T709CodEmpresa = c.company AND (c.code = '' OR b.T709CodCliente = c.code)
                HAVING balance <> 0 ORDER BY " . date_sql('b.T709Fecha') . ", CAST(b.T709Numero AS UNSIGNED)";
            break;
        case 'bank_review':
            $date = date_sql('m.T106Fecha');
            $cleared = date_sql('m.T106FechaConciliado');
            $debit = sql_num('m.T106ValorDebito');
            $credit = sql_num('m.T106ValorCredito');
            $columns = [['Fecha'], ['Comprobante'], ['Referencia'], ['Detalle'], ['Débito', 'number'],
                ['Crédito', 'number'], ['Fecha de conciliación']];
            $source = "SELECT $date, CONCAT_WS('-', m.T106Agno, m.T106CodTipoDoc, m.T106NumeroDoc),
                    m.T106Referencia, m.T106Detalle, $debit, $credit,
                    CASE WHEN $cleared BETWEEN '1900-01-02' AND c.date_to THEN $cleared ELSE NULL END
                FROM T106MOVIMIENTO m CROSS JOIN c
                WHERE m.T106CodEmpresa = c.company AND m.T106CodCta = c.code
                  AND $date BETWEEN c.date_from AND c.date_to";
            if (($filters['status'] ?? '') === 'cleared') {
                $source .= " AND $cleared BETWEEN '1900-01-02' AND c.date_to";
            } elseif (($filters['status'] ?? '') === 'pending') {
                $source .= " AND ($cleared IS NULL OR $cleared <= '1900-01-01' OR $cleared > c.date_to)";
            }
            $source .= ' ORDER BY 1, 2, CAST(m.T106ConsecCta AS UNSIGNED)';
            break;
        case 'ledger':
        case 'trial':
        case 'balance':
            $deb = sql_num('m.T106ValorDebito');
            $cre = sql_num('m.T106ValorCredito');
            $join = "FROM T106MOVIMIENTO m JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa
                        AND h.T104Agno = m.T106Agno AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
                     CROSS JOIN c
                     LEFT JOIN T100CUENTA a ON a.T100CodEmpresa = m.T106CodEmpresa AND a.T100Agno = m.T106Agno
                        AND a.T100CodCta = m.T106CodCta
                     WHERE m.T106CodEmpresa = c.company AND COALESCE(h.T104Anulado, 'N') <> 'S'
                        AND (c.code = '' OR LEFT(m.T106CodCta, CHAR_LENGTH(c.code)) = c.code)";
            if ($kind === 'ledger') {
                $columns = [['Fecha'], ['Documento'], ['Cuenta'], ['Nombre de la cuenta'], ['Tercero'], ['Detalle'],
                    ['Débito', 'number'], ['Crédito', 'number']];
                $source = "SELECT h.T104Fecha, CONCAT_WS('-', h.T104CodTipoDoc, h.T104NumeroDoc), m.T106CodCta, a.T100Nombre,
                              m.T106Nit, m.T106Detalle, $deb, $cre $join
                           AND $journal_date BETWEEN c.date_from AND c.date_to
                           ORDER BY m.T106CodCta, $journal_date, m.T106CodTipoDoc, m.T106NumeroDoc, m.T106ConsecCta";
            } elseif ($kind === 'trial') {
                $columns = [['Cuenta'], ['Nombre de la cuenta'], ['Saldo inicial', 'number'], ['Débito', 'number'],
                    ['Crédito', 'number'], ['Saldo final', 'number']];
                $source = "SELECT m.T106CodCta, MAX(a.T100Nombre),
                           SUM(IF($journal_date < c.date_from, $deb - $cre, 0)),
                           SUM(IF($journal_date >= c.date_from, $deb, 0)), SUM(IF($journal_date >= c.date_from, $cre, 0)),
                           SUM($deb - $cre)
                           $join AND $journal_date <= c.date_to AND m.T106Agno = YEAR(c.date_to)
                           GROUP BY m.T106CodCta ORDER BY 1";
            } else {
                $columns = [['Cuenta'], ['Nombre de la cuenta'], ['Saldo', 'number']];
                $note = 'Saldos de activos, pasivos y patrimonio del ejercicio seleccionado.';
                $result_label = t('Resultado del ejercicio');
                $source = "SELECT m.T106CodCta, MAX(a.T100Nombre),
                           SUM(IF(LEFT(m.T106CodCta, 1) = '1', $deb - $cre, $cre - $deb))
                           $join AND $journal_date <= c.date_to AND m.T106Agno = YEAR(c.date_to)
                           AND LEFT(m.T106CodCta, 1) IN ('1','2','3')
                           GROUP BY m.T106CodCta
                           UNION ALL
                           SELECT '3-RESULT', ?, SUM($cre - $deb) $join
                           AND $journal_date <= c.date_to AND m.T106Agno = YEAR(c.date_to)
                           AND LEFT(m.T106CodCta, 1) IN ('4','5','6','7')
                           HAVING COUNT(*) > 0 ORDER BY 1";
                $params[] = $result_label;
            }
            break;
    }

    $with = 'WITH c AS (SELECT ? AS company, CAST(? AS DATE) AS date_from, CAST(? AS DATE) AS date_to, ? AS code)';
    $st = $db->prepare("$with $source LIMIT " . (REPORT_ROW_LIMIT + 1));
    $st->execute($params);
    return ['columns' => $columns, 'rows' => $st->fetchAll(PDO::FETCH_NUM), 'note' => $note];
}
