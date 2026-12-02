<?php
// SORI escribe: una devolución de cliente en una factura de venta. Sigue el programa anterior, comprobado con datos reales:
// la devolución es un documento de tipo 6 (T611 con líneas en T612) que apunta a la factura, las cantidades
// devueltas vuelven a los totales de existencias y, cuando la empresa contabiliza en línea, el documento contable
// debita las cuentas de devoluciones en ventas y el impuesto, y acredita el medio de pago.
// FILE: aplicacion/devolucion_venta.php
declare(strict_types=1);

// SQL: lo que se ha devuelto de una factura, como monto. $alias es el alias de la tabla de facturas.
function devuelto_sql(string $alias): string
{
    return '(SELECT COALESCE(SUM(' . num_sql('h.T611ValorTtFactura') . "), 0) FROM T611DOCUMENTO h
             WHERE h.T611CodEmpresa = $alias.T604CodEmpresa AND h.T611TipoTransaccion = '6' AND h.T611Anular <> 'S'
               AND h.T611Prefijo = $alias.T604Prefijo AND h.T611NumFactura = $alias.T604NumFactura)";
}

// Las líneas de una factura con lo que queda por devolver de cada artículo. Los artículos se cuentan por código:
// el mismo artículo en dos líneas comparte lo vendido y lo devuelto.
function devolucion_venta_lineas(PDO $bd, string $empresa_id, string $prefijo_documento, string $num): array
{
    $st = $bd->prepare(
        'SELECT d.T605Consecutivo AS linea_no, d.T605CodConcepto AS codigo_articulo, d.T605Cantidad AS cantidad, d.T605Valor AS valor, d.T605ValorIVA AS iva,
                d.T605PorcIVA AS tarifa, d.T605Descuento AS descuento, d.T605ValorCosto AS costo, TRIM(d.T605CodCentro) AS bodega,
                (SELECT c.T603Nombre FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.T605CodEmpresa AND c.T603Codigo = d.T605CodConcepto LIMIT 1) AS nombre,
                (SELECT c.T603Tipo FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.T605CodEmpresa AND c.T603Codigo = d.T605CodConcepto LIMIT 1) AS tipo,
                (SELECT COALESCE(SUM(' . num_sql('m.T612Cantidad') . "), 0) FROM T612MOVIMIENTO m
                   JOIN T611DOCUMENTO h ON h.T611CodEmpresa = m.T612CodEmpresa AND h.T611Agno = m.T612Agno
                        AND h.T611TipoTransaccion = m.T612TipoTransaccion AND h.T611NumeroDoc = m.T612NumeroDoc
                  WHERE h.T611TipoTransaccion = '6' AND h.T611Anular <> 'S' AND h.T611CodEmpresa = d.T605CodEmpresa
                    AND h.T611Prefijo = d.T605Prefijo AND h.T611NumFactura = d.T605NumFactura AND m.T612CodArticulo = d.T605CodConcepto) AS devuelto
         FROM T605FACTURADETALLE d WHERE d.T605CodEmpresa = ? AND d.T605Prefijo = ? AND d.T605NumFactura = ?
         ORDER BY CAST(d.T605Consecutivo AS UNSIGNED)"
    );
    $st->execute([$empresa_id, $prefijo_documento, $num]);
    return $st->fetchAll();
}

// Documento contable de una devolución. La fila de configuración se elige por año, grupo contable y el prefijo de la
// devolución (proceso 1, transacción 6). El lado débito es la cuenta de devoluciones en ventas y el impuesto de cada tarifa;
// el lado crédito es el medio de pago, con el número de la devolución en la línea.
function contabilizar_devolucion_venta(PDO $bd, string $empresa_id, array $f, array $lineas, string $num, string $pago, bool $credito, DateTimeImmutable $d): void
{
    $anio = $d->format('Y');
    $fecha = $d->format('d/m/Y');
    $grupo = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $registro = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '1' AND T620TipoTransaccion = '6' LIMIT 1");
    $debitos = [];
    $documento_tipo = null;
    $credito_cuenta = null;
    foreach ($lineas as $n => $l) {
        $grupo->execute([$empresa_id, $l['codigo_articulo']]);
        $g = $grupo->fetchColumn();
        if ($g === false) {
            throw new ErrorDocumento(str_replace('{n}', (string) ($n + 1), 'El ítem {n} no tiene grupo contable.'));
        }
        $registro->execute([$empresa_id, $anio, $g]);
        $c = $registro->fetch();
        if (!$c) {
            throw new ErrorDocumento('No hay configuración contable para la devolución de este grupo.');
        }
        $td = trim((string) $c['T620CodTipoDocContab']);
        if ($td === '' || ($documento_tipo !== null && $documento_tipo !== $td)) {
            throw new ErrorDocumento('Los ítems usan tipos de documento contable distintos.');
        }
        $documento_tipo = $td;
        $idx = null;
        for ($k = 1; $k <= 4; $k++) {
            if (trim((string) $c["T620Cuenta$k"]) !== '' && abs((float) $c["T620PorcIVA$k"] - $l['tarifa']) < 0.01) {
                $idx = $k;
                break;
            }
        }
        if ($idx === null) {
            throw new ErrorDocumento(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
        }
        $acct = trim((string) $c["T620Cuenta$idx"]);
        $debitos[$acct] = ($debitos[$acct] ?? 0.0) + $l['cantidad'] * $l['base'];
        if ($l['iva'] > 0) {
            $cuenta_impuesto = trim((string) $c["T620CuentaImp$idx"]);
            if ($cuenta_impuesto === '') {
                throw new ErrorDocumento(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
            }
            $debitos[$cuenta_impuesto] = ($debitos[$cuenta_impuesto] ?? 0.0) + $l['iva'];
        }
        // La cuenta que devuelve el dinero: crédito, tarjeta o efectivo
        $col = $credito ? 'T620Credito' : ($pago === PAGO_BANCO ? 'T620Banco' : ($pago === PAGO_EFECTIVO ? 'T620Caja' : null));
        $cuenta = $col === null ? '' : trim((string) $c[$col]);
        if ($cuenta === '' || ($credito_cuenta !== null && $credito_cuenta !== $cuenta)) {
            throw new ErrorDocumento('La forma de pago no tiene una cuenta contable verificada.');
        }
        $credito_cuenta = $cuenta;
    }
    $asiento_lineas = [];
    $total = 0.0;
    foreach ($debitos as $acct => $valor) {
        $r = round($valor, 0);
        if ($r != 0) {
            $asiento_lineas[] = [$acct, $r, 0.0, ' ', ' '];
            $total += $r;
        }
    }
    if (!$asiento_lineas) {
        return;
    }
    $asiento_lineas[] = [$credito_cuenta, 0.0, $total, ' ', $num];

    $st = $bd->prepare('SELECT COUNT(*) FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?');
    $st->execute([$empresa_id, $anio, $documento_tipo, $num]);
    if ((int) $st->fetchColumn()) {
        throw new ErrorDocumento(str_replace('{n}', $num, 'Ya existe el documento contable {n}.'));
    }
    $bd->prepare(
        'INSERT INTO T104DOCUMENTO (T104CodEmpresa, T104Agno, T104CodTipoDoc, T104NumeroDoc, T104Fecha, T104Concepto, T104Anulado,
            T104Aplicacion, T104ValorTotal, T104NombreCheque, NumeroAnterior, NuevoNumero, T104Bloqueado)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$empresa_id, $anio, $documento_tipo, $num, $fecha, ' ', 'N', 'FACTURACIO', ' ', ' ', '', '', 'N']);
    $ins = $bd->prepare(
        'INSERT INTO T106MOVIMIENTO (T106CodEmpresa, T106Agno, T106CodTipoDoc, T106NumeroDoc, T106CodCta, T106ConsecCta, T106Fecha,
            T106CodCentro, T106Nit, T106Referencia, T106Detalle, T106ValorDebito, T106ValorCredito, T106CodSubTipoDoc,
            T106SubNumeroDoc, T106FechaConciliado, Anterior, Nuevo)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($asiento_lineas as $k => $l) {
        $ins->execute([
            $empresa_id, $anio, $documento_tipo, $num, $l[0], (string) $k, $fecha, '00', $f['tercero'], $l[3], ' ',
            num_heredado((float) $l[1], 0), num_heredado((float) $l[2], 0), $l[4], ' ', '01/01/1900', '', '',
        ]);
    }
}

// Guarda una devolución de cliente. Una sola transacción: si algo falla, no se guarda nada.
// $entrada['cantidad'] relaciona el número de línea de la factura con la cantidad devuelta.
// Devuelve ['claves' => [...], 'aviso' => texto|null] o ['error' => mensaje].
function devolucion_venta_guardar(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $prefijo_documento = campo($entrada['prefijo'] ?? '');
    $factura_num = campo($entrada['numero'] ?? '');
    $pago = campo($entrada['pago'] ?? '');
    $fecha = campo($entrada['fecha'] ?? '');
    $cantidades = $entrada['cantidad'] ?? null;
    if (!is_array($cantidades)) {
        return ['error' => 'Indique la cantidad de al menos un ítem.'];
    }
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $fecha);
    if ($d === false || $d->format('d/m/Y') !== $fecha) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    $st = $bd->prepare('SELECT T616DiasInc, T616Cartera FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?');
    $st->execute([$pago]);
    $pago_fila = $st->fetch();
    if ($pago === '' || !$pago_fila) {
        return ['error' => 'Forma de pago no válida.'];
    }
    $st = $bd->prepare('SELECT T10ContabilidadBloque FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$empresa_id]);
    $en_linea = ($st->fetchColumn() ?: 'N') !== 'S';

    $bloqueo = numero_bloquear($bd, 'devolucion_enlace', $empresa_id, '6');
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT T604CUFE, T604Vendedor FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? FOR UPDATE');
        $st->execute([$empresa_id, $prefijo_documento, $factura_num]);
        $encabezado_fila = $st->fetch();
        $f = $encabezado_fila ? factura_for_abono($bd, $empresa_id, $prefijo_documento, $factura_num) : null;
        if ($f === null) {
            $bd->rollBack();
            return ['error' => 'Factura no encontrada.'];
        }
        if ($f['anulado_flag'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La factura está anulada.'];
        }
        if (trim((string) $encabezado_fila['T604CUFE']) !== '') {
            $bd->rollBack();
            return ['error' => 'La factura se envió electrónicamente: su devolución es una nota crédito electrónica, que Sori aún no genera.'];
        }
        $documento_fecha = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $f['fecha']));
        if ($documento_fecha !== false && $d < $documento_fecha) {
            $bd->rollBack();
            return ['error' => 'La fecha de la devolución es anterior a la de la factura.'];
        }
        $bloqueo_mensaje = periodo_bloqueado($bd, $empresa_id, $d);
        if ($bloqueo_mensaje !== null) {
            $bd->rollBack();
            return ['error' => $bloqueo_mensaje];
        }

        // Lo devuelto, línea por línea. Un artículo no puede devolverse más de lo vendido que aún no se ha devuelto.
        $restante = [];
        $factura_lineas = devolucion_venta_lineas($bd, $empresa_id, $prefijo_documento, $factura_num);
        foreach ($factura_lineas as $l) {
            $restante[$l['codigo_articulo']] = ($restante[$l['codigo_articulo']] ?? 0.0) + (float) $l['cantidad'];
        }
        foreach ($factura_lineas as $l) {
            if (isset($restante[$l['codigo_articulo'] . '#dev'])) {
                continue;
            }
            $restante[$l['codigo_articulo'] . '#dev'] = (float) $l['devuelto'];
            $restante[$l['codigo_articulo']] -= (float) $l['devuelto'];
        }
        $lineas = [];
        foreach ($factura_lineas as $n => $l) {
            $c = campo($cantidades[trim((string) $l['linea_no'])] ?? '');
            if ($c === '' || (float) $c == 0.0) {
                continue;
            }
            $cantidad = decimal_positivo($c);
            if ($cantidad === null || $cantidad > 99999) {
                $bd->rollBack();
                return ['error' => str_replace('{n}', (string) ($n + 1), 'Cantidad no válida en el ítem {n}.')];
            }
            if ((float) $l['descuento'] > 0) {
                $bd->rollBack();
                return ['error' => str_replace('{n}', (string) ($n + 1), 'El ítem {n} tiene descuento: su devolución aún no está verificada.')];
            }
            $restante[$l['codigo_articulo']] -= $cantidad;
            if ($restante[$l['codigo_articulo']] < -0.0001) {
                $bd->rollBack();
                return ['error' => str_replace('{n}', (string) ($n + 1), 'La cantidad del ítem {n} supera lo que se vendió y no se ha devuelto.')];
            }
            $base = (float) $l['valor'];
            $tarifa = (float) $l['tarifa'];
            $lineas[] = [
                'codigo_articulo' => $l['codigo_articulo'], 'cantidad' => $cantidad, 'base' => $base, 'tarifa' => $tarifa, 'iva' => round($cantidad * $base * $tarifa / 100, 2),
                'costo' => max(0.0, (float) $l['costo']), 'bodega' => $l['bodega'] === '' ? '00' : $l['bodega'], 'tipo' => trim((string) $l['tipo']),
            ];
        }
        if (!$lineas) {
            $bd->rollBack();
            return ['error' => 'Indique la cantidad de al menos un ítem.'];
        }
        $base_total = 0.0;
        $iva_total = 0.0;
        foreach ($lineas as $l) {
            $base_total += $l['cantidad'] * $l['base'];
            $iva_total += $l['iva'];
        }

        // Número: el siguiente del tipo, después del contador del tipo y del documento más alto
        $num = siguiente_numero_por_tipo($bd, $empresa_id, '6');
        $anio = $d->format('Y');
        $vencimiento = $d->modify('+' . (int) $pago_fila['T616DiasInc'] . ' days')->format('d/m/Y');

        $encabezado = [
            'T611CodEmpresa' => $empresa_id, 'T611Agno' => $anio, 'T611TipoTransaccion' => '6', 'T611NumeroDoc' => $num, 'T611Fecha' => $fecha,
            'T611CodProveedor' => $f['tercero'], 'T611ValorBase' => num_heredado($base_total, 4), 'T611ValorIVA' => num_heredado($iva_total, 2),
            'T611ValorDescuento' => '0', 'T611ValorTtFactura' => num_heredado($base_total + $iva_total, 4), 'T611FormaPago' => $pago,
            'T611FechaVence' => $vencimiento, 'T611Concepto' => ' ', 'T611Prefijo' => $prefijo_documento, 'T611NumFactura' => $factura_num, 'T611Anular' => 'N',
            'T611FechaPago' => ' ', 'T611ValorReteRenta' => '0', 'T611ValorReteIVA' => '0', 'T611ValorReteICA' => '0', 'T611PorcRenta' => '0',
            'T611PorcIVA' => '0', 'T611PorcICA' => '0', 'T611Consecutivo' => ' ', 'T611Digita' => $digitado_por, 'T611Impresa' => 'N',
            'T611OtroDescuento' => '0', 'T611Hora' => date('H:i'), 'T611FechaDevol' => ' ', 'T611Obra' => ' ',
            'T611Vendedor' => trim((string) $encabezado_fila['T604Vendedor']) === '' ? ' ' : trim((string) $encabezado_fila['T604Vendedor']), 'T611Conductor' => ' ',
            'T611PorcOtro' => '0', 'T611CUFE' => ' ', 'T611PdfCufe' => ' ', 'T611PorcAUIAdmon' => '0', 'T611AUIAdmon' => '0',
            'T611PorcAUIImprevisto' => '0', 'T611AUIImprevisto' => '0', 'T611PorcAUIUtilidad' => '0', 'T611AUIUtilidad' => '0',
            'T611PorcAUIIVA' => '0', 'T611AUIIVA' => '0', 'T611DescuentoCom' => '0', 'T611Moneda' => 'COP',
        ];
        $bd->prepare('INSERT INTO T611DOCUMENTO (' . implode(', ', array_keys($encabezado)) . ') VALUES (' . implode(', ', array_fill(0, count($encabezado), '?')) . ')')
            ->execute(array_values($encabezado));

        foreach ($lineas as $i => $l) {
            $mov = [
                'T612CodEmpresa' => $empresa_id, 'T612Agno' => $anio, 'T612TipoTransaccion' => '6', 'T612NumeroDoc' => $num, 'T612CodArticulo' => $l['codigo_articulo'],
                'T612Cantidad' => num_heredado($l['cantidad'], 4), 'T612ValorArticulo' => num_heredado($l['costo'], 4), 'T612ValorDescuento' => '0',
                'T612ValorIVA' => num_heredado($l['iva'], 2), 'T612SubCodConcepto' => ' ', 'T612Consecutivo' => (string) ($i + 1),
                'T612CodCentro' => $l['bodega'], 'T612PorcIVA' => num_heredado($l['tarifa'], 2), 'T612Digita' => $digitado_por,
                'T612ValorVenta' => num_heredado($l['base'], 4), 'T612CodMetro2' => ' ', 'T612NumMetro2' => ' ', 'T612ValorFlete' => '0',
                'T612ValorVentaAct' => '0', 'T612FechaVence' => '01/01/1900', 'T612Lote' => ' ', 'T612ValorBaseCafe' => '0',
                'T612BonificaCafe' => '0', 'T612PorcTara' => '0', 'T612PorcFR' => '0', 'T612PorcHumedad' => '0', 'T612PorcKgBruto' => '0',
                'T612BrocaBase' => '0', 'T612Broca' => '0', 'T612HumedBase' => '0', 'T612BaseFR' => '0', 'T612PorcIVA2' => '0', 'T612ValorIVA2' => '0',
            ];
            $bd->prepare('INSERT INTO T612MOVIMIENTO (' . implode(', ', array_keys($mov)) . ') VALUES (' . implode(', ', array_fill(0, count($mov), '?')) . ')')
                ->execute(array_values($mov));
        }

        inventario_entrada($bd, $empresa_id, $lineas);
        $aviso = null;
        if ($en_linea) {
            contabilizar_devolucion_venta($bd, $empresa_id, $f, $lineas, $num, $pago, $pago_fila['T616Cartera'] === 'S', $d);
        }
        auditoria($bd, $digitado_por, 'DEVOLUCION CLIENTE ' . $num . ' FACTURA ' . $prefijo_documento . '-' . $factura_num);
        $bd->commit();
    } catch (ErrorDocumento $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: devolución no guardada: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar la devolución.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $anio, 'k2' => '6', 'k3' => $num], 'aviso' => $aviso];
}

// Suma la cantidad devuelta a las entradas de los totales de existencias de cada artículo de bodega
function inventario_entrada(PDO $bd, string $empresa_id, array $lineas): void
{
    $sel = $bd->prepare('SELECT T637CantEntrada, T637TotalEntrada FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
    $upd = $bd->prepare('UPDATE T637TOTALES SET T637CantEntrada = ?, T637TotalEntrada = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?');
    $ins = $bd->prepare("INSERT INTO T637TOTALES (T637CodEmpresa, T637CodConcepto, T637CodCentro, T637CantEntrada, T637TotalEntrada, T637CantSalida, T637TotalSalida) VALUES (?, ?, ?, ?, ?, '0', '0')");
    foreach ($lineas as $l) {
        if ($l['tipo'] !== '1') {
            continue;
        }
        $valor = $l['cantidad'] * $l['costo'];
        $sel->execute([$empresa_id, $l['codigo_articulo'], $l['bodega']]);
        $r = $sel->fetch();
        if ($r) {
            $upd->execute([num_heredado((float) $r['T637CantEntrada'] + $l['cantidad'], 4), num_heredado((float) $r['T637TotalEntrada'] + $valor, 4), $empresa_id, $l['codigo_articulo'], $l['bodega']]);
        } else {
            $ins->execute([$empresa_id, $l['codigo_articulo'], $l['bodega'], num_heredado($l['cantidad'], 4), num_heredado($valor, 4)]);
        }
    }
}
