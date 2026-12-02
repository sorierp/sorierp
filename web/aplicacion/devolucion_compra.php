<?php
// SORI escribe: una devolución de mercancía a un proveedor. Sigue el programa anterior, comprobado con datos reales:
// la devolución es un documento de tipo 3 (T611 con líneas en T612) que apunta a la compra por su tipo y número,
// las cantidades devueltas salen de los totales de existencias y, cuando la empresa contabiliza en línea, el documento contable
// acredita las cuentas de existencias y el impuesto, y debita el medio de pago, menos la retención devuelta.
// FILE: aplicacion/devolucion_compra.php
declare(strict_types=1);

const TIPO_DEVOLUCION_PROVEEDOR = '3';

// Una compra con su proveedor y lo que ya se devolvió. Null si no existe.
function compra_documento(PDO $bd, string $empresa_id, string $tipo, string $num, string $anio = ''): ?array
{
    $st = $bd->prepare(
        "SELECT h.T611Agno AS documento_anio, h.T611TipoTransaccion AS tipo, h.T611NumeroDoc AS numero, h.T611Fecha AS fecha, h.T611CodProveedor AS proveedor,
                h.T611NumFactura AS factura, h.T611Anular AS anulado, h.T611PorcRenta AS retencion_porcentaje, h.T611ValorTtFactura AS total,
                h.T611ValorReteRenta AS retencion_renta, h.T611ValorReteIVA AS retencion_iva, h.T611ValorReteICA AS retencion_ica, h.T611FechaVence AS vencimiento,
                p.T616Cartera AS credito, p.T616Nombre AS pago_nombre, " . tercero_nombre('t') . " AS nombre
         FROM T611DOCUMENTO h
         LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = h.T611FormaPago
         JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
         LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T611CodEmpresa AND t.T12Nit = h.T611CodProveedor
         WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = ? AND h.T611NumeroDoc = ?
           AND (? = '' OR h.T611Agno = ?)
         ORDER BY h.T611Agno DESC LIMIT 1"
    );
    $st->execute([$empresa_id, $tipo, $num, $anio, $anio]);
    $c = $st->fetch();
    return $c ?: null;
}

// Las líneas de una compra con lo que queda por devolver de cada una
function devolucion_compra_lineas(PDO $bd, string $empresa_id, array $compra): array
{
    $st = $bd->prepare(
        'SELECT m.T612Consecutivo AS linea_no, m.T612CodArticulo AS codigo_articulo, m.T612Cantidad AS cantidad, m.T612ValorArticulo AS costo, m.T612PorcIVA AS tarifa,
                m.T612ValorDescuento AS descuento, TRIM(m.T612CodCentro) AS bodega,
                (SELECT c.T603Nombre FROM T603CONCEPTO c WHERE c.T603CodEmpresa = m.T612CodEmpresa AND c.T603Codigo = m.T612CodArticulo LIMIT 1) AS nombre,
                (SELECT TRIM(c.T603Tipo) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = m.T612CodEmpresa AND c.T603Codigo = m.T612CodArticulo LIMIT 1) AS articulo_tipo,
                (SELECT COALESCE(SUM(' . num_sql('r.T612Cantidad') . "), 0) FROM T612MOVIMIENTO r
                   JOIN T611DOCUMENTO h ON h.T611CodEmpresa = r.T612CodEmpresa AND h.T611Agno = r.T612Agno
                        AND h.T611TipoTransaccion = r.T612TipoTransaccion AND h.T611NumeroDoc = r.T612NumeroDoc
                  WHERE h.T611TipoTransaccion = '3' AND h.T611Anular <> 'S' AND h.T611CodEmpresa = m.T612CodEmpresa
                    AND h.T611Prefijo = m.T612TipoTransaccion AND h.T611NumFactura = m.T612NumeroDoc AND r.T612CodArticulo = m.T612CodArticulo) AS devuelto
         FROM T612MOVIMIENTO m WHERE m.T612CodEmpresa = ? AND m.T612Agno = ? AND m.T612TipoTransaccion = ? AND m.T612NumeroDoc = ?
         ORDER BY CAST(m.T612Consecutivo AS UNSIGNED)"
    );
    $st->execute([$empresa_id, $compra['documento_anio'], $compra['tipo'], $compra['numero']]);
    return $st->fetchAll();
}

// Documento contable de una devolución a un proveedor: el espejo de la compra, con su propia fila de configuración (proceso 2, tipo 3)
function contabilizar_devolucion_compra(PDO $bd, string $empresa_id, array $compra, array $lineas, string $num, string $pago, bool $credito, float $retencion_monto, DateTimeImmutable $d): void
{
    $anio = $d->format('Y');
    $fecha = $d->format('d/m/Y');
    $grupo = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $registro = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '2' AND T620TipoTransaccion = '3' LIMIT 1");
    $creditos = [];
    $documento_tipo = null;
    $debito_cuenta = null;
    $retencion_cuenta = '';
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
        $creditos[$acct] = ($creditos[$acct] ?? 0.0) + $l['cantidad'] * $l['costo'];
        if ($l['iva'] > 0) {
            $cuenta_impuesto = trim((string) $c["T620CuentaImp$idx"]);
            if ($cuenta_impuesto === '') {
                throw new ErrorDocumento(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
            }
            $creditos[$cuenta_impuesto] = ($creditos[$cuenta_impuesto] ?? 0.0) + $l['iva'];
        }
        $col = $credito ? 'T620Credito' : ($pago === PAGO_BANCO ? 'T620Banco' : ($pago === PAGO_EFECTIVO ? 'T620Caja' : null));
        $cuenta = $col === null ? '' : trim((string) $c[$col]);
        if ($cuenta === '' || ($debito_cuenta !== null && $debito_cuenta !== $cuenta)) {
            throw new ErrorDocumento('La forma de pago no tiene una cuenta contable verificada.');
        }
        $debito_cuenta = $cuenta;
        $retencion_cuenta = trim((string) $c['T620ReteRenta']);
    }
    $asiento_lineas = [];
    $total = 0.0;
    foreach ($creditos as $acct => $valor) {
        $r = round($valor, 0);
        if ($r != 0) {
            $asiento_lineas[] = [$acct, 0.0, $r, ' '];
            $total += $r;
        }
    }
    if (!$asiento_lineas) {
        return;
    }
    $retencion_redondeado = round($retencion_monto, 0);
    if ($retencion_redondeado > 0 && $retencion_cuenta === '') {
        throw new ErrorDocumento('No hay cuenta contable para la retención en la fuente.');
    }
    array_unshift($asiento_lineas, [$debito_cuenta, $total - $retencion_redondeado, 0.0, $num]);
    if ($retencion_redondeado > 0) {
        array_splice($asiento_lineas, 1, 0, [[$retencion_cuenta, $retencion_redondeado, 0.0, ' ']]);
    }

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
            $empresa_id, $anio, $documento_tipo, $num, $l[0], (string) $k, $fecha, $lineas[0]['bodega'], $compra['proveedor'], ' ', ' ',
            num_heredado((float) $l[1], 0), num_heredado((float) $l[2], 0), $l[3], ' ', '01/01/1900', '', '',
        ]);
    }
}

// Saca las cantidades devueltas de los totales de existencias de cada artículo de bodega
function inventario_salida_devolucion(PDO $bd, string $empresa_id, array $lineas): void
{
    $sel = $bd->prepare('SELECT T637CantEntrada, T637TotalEntrada, T637CantSalida, T637TotalSalida FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
    $upd = $bd->prepare('UPDATE T637TOTALES SET T637CantSalida = ?, T637TotalSalida = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?');
    // Primero la cantidad por artículo: dos líneas del mismo artículo toman de las mismas existencias
    $solicitado = [];
    foreach ($lineas as $l) {
        if ($l['tipo'] === '1') {
            $k = $l['codigo_articulo'] . '|' . $l['bodega'];
            $solicitado[$k] = ($solicitado[$k] ?? 0.0) + $l['cantidad'];
        }
    }
    foreach ($lineas as $l) {
        if ($l['tipo'] !== '1') {
            continue;
        }
        $sel->execute([$empresa_id, $l['codigo_articulo'], $l['bodega']]);
        $r = $sel->fetch();
        $disponible = $r ? (float) $r['T637CantEntrada'] - (float) $r['T637CantSalida'] : 0.0;
        if ($disponible + 0.0001 < $solicitado[$l['codigo_articulo'] . '|' . $l['bodega']]) {
            throw new ErrorDocumento(str_replace('{c}', $l['codigo_articulo'], 'No hay existencias suficientes de {c} para devolver.'));
        }
        $upd->execute([
            num_heredado((float) $r['T637CantSalida'] + $l['cantidad'], 4), num_heredado((float) $r['T637TotalSalida'] + $l['cantidad'] * $l['costo'], 4),
            $empresa_id, $l['codigo_articulo'], $l['bodega'],
        ]);
    }
}

// Guarda una devolución a un proveedor. Una sola transacción: si algo falla, no se guarda nada.
// $entrada['cantidad'] relaciona el número de línea de la compra con la cantidad devuelta.
function devolucion_compra_guardar(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $compra_tipo = campo($entrada['tipo'] ?? '');
    $compra_numero = campo($entrada['numero'] ?? '');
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

    $bloqueo = numero_bloquear($bd, 'devprov', $empresa_id, TIPO_DEVOLUCION_PROVEEDOR);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $compra = compra_documento($bd, $empresa_id, $compra_tipo, $compra_numero);
        if ($compra === null) {
            $bd->rollBack();
            return ['error' => 'Compra no encontrada.'];
        }
        // La compra se bloquea mientras se leen sus líneas, para que dos devoluciones no tomen la misma cantidad
        $st = $bd->prepare('SELECT 1 FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611Agno = ? AND T611TipoTransaccion = ? AND T611NumeroDoc = ? FOR UPDATE');
        $st->execute([$empresa_id, $compra['documento_anio'], $compra['tipo'], $compra['numero']]);
        if ($compra['anulado'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La compra está anulada.'];
        }
        $documento_fecha = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $compra['fecha']));
        if ($documento_fecha !== false && $d < $documento_fecha) {
            $bd->rollBack();
            return ['error' => 'La fecha de la devolución es anterior a la de la compra.'];
        }
        $bloqueo_mensaje = periodo_bloqueado($bd, $empresa_id, $d);
        if ($bloqueo_mensaje !== null) {
            $bd->rollBack();
            return ['error' => $bloqueo_mensaje];
        }

        $compra_lineas = devolucion_compra_lineas($bd, $empresa_id, $compra);
        // Lo que queda de cada artículo: comprado menos devuelto (lo devuelto es por artículo, igual en cada una de sus líneas)
        $restante = [];
        $devuelto = [];
        foreach ($compra_lineas as $l) {
            $restante[$l['codigo_articulo']] = ($restante[$l['codigo_articulo']] ?? 0.0) + (float) $l['cantidad'];
            $devuelto[$l['codigo_articulo']] = (float) $l['devuelto'];
        }
        foreach ($devuelto as $codigo_articulo => $v) {
            $restante[$codigo_articulo] -= $v;
        }
        $lineas = [];
        foreach ($compra_lineas as $n => $l) {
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
                return ['error' => str_replace('{n}', (string) ($n + 1), 'La cantidad del ítem {n} supera lo que se compró y no se ha devuelto.')];
            }
            $costo = (float) $l['costo'];
            $tarifa = (float) $l['tarifa'];
            $lineas[] = [
                'codigo_articulo' => $l['codigo_articulo'], 'cantidad' => $cantidad, 'costo' => $costo, 'tarifa' => $tarifa, 'iva' => round($cantidad * $costo * $tarifa / 100, 2),
                'bodega' => $l['bodega'] === '' ? '00' : $l['bodega'], 'tipo' => (string) $l['articulo_tipo'],
            ];
        }
        if (!$lineas) {
            $bd->rollBack();
            return ['error' => 'Indique la cantidad de al menos un ítem.'];
        }
        $base_total = 0.0;
        $iva_total = 0.0;
        foreach ($lineas as $l) {
            $base_total += $l['cantidad'] * $l['costo'];
            $iva_total += $l['iva'];
        }
        $retencion_porcentaje = (float) trim((string) $compra['retencion_porcentaje']);
        $retencion_monto = round($base_total * $retencion_porcentaje / 100, 2);

        $num = siguiente_numero_por_tipo($bd, $empresa_id, TIPO_DEVOLUCION_PROVEEDOR);
        $anio = $d->format('Y');
        $vencimiento = $d->modify('+' . (int) $pago_fila['T616DiasInc'] . ' days')->format('d/m/Y');
        $encabezado = [
            'T611CodEmpresa' => $empresa_id, 'T611Agno' => $anio, 'T611TipoTransaccion' => TIPO_DEVOLUCION_PROVEEDOR, 'T611NumeroDoc' => $num, 'T611Fecha' => $fecha,
            'T611CodProveedor' => $compra['proveedor'], 'T611ValorBase' => num_heredado($base_total, 4), 'T611ValorIVA' => num_heredado($iva_total, 2),
            'T611ValorDescuento' => '0', 'T611ValorTtFactura' => num_heredado($base_total + $iva_total, 4), 'T611FormaPago' => $pago,
            'T611FechaVence' => $vencimiento, 'T611Concepto' => ' ', 'T611Prefijo' => $compra['tipo'], 'T611NumFactura' => $compra['numero'], 'T611Anular' => 'N',
            'T611FechaPago' => ' ', 'T611ValorReteRenta' => num_heredado($retencion_monto, 2), 'T611ValorReteIVA' => '0', 'T611ValorReteICA' => '0',
            'T611PorcRenta' => num_heredado($retencion_porcentaje, 2), 'T611PorcIVA' => '0', 'T611PorcICA' => '0', 'T611Consecutivo' => ' ', 'T611Digita' => $digitado_por,
            'T611Impresa' => 'N', 'T611OtroDescuento' => '0', 'T611Hora' => date('H:i'), 'T611FechaDevol' => $fecha, 'T611Obra' => ' ',
            'T611Vendedor' => ' ', 'T611Conductor' => ' ', 'T611PorcOtro' => '0', 'T611CUFE' => ' ', 'T611PdfCufe' => ' ', 'T611PorcAUIAdmon' => '0',
            'T611AUIAdmon' => '0', 'T611PorcAUIImprevisto' => '0', 'T611AUIImprevisto' => '0', 'T611PorcAUIUtilidad' => '0', 'T611AUIUtilidad' => '0',
            'T611PorcAUIIVA' => '0', 'T611AUIIVA' => '0', 'T611DescuentoCom' => '0', 'T611Moneda' => 'COP',
        ];
        $bd->prepare('INSERT INTO T611DOCUMENTO (' . implode(', ', array_keys($encabezado)) . ') VALUES (' . implode(', ', array_fill(0, count($encabezado), '?')) . ')')
            ->execute(array_values($encabezado));
        foreach ($lineas as $i => $l) {
            $mov = [
                'T612CodEmpresa' => $empresa_id, 'T612Agno' => $anio, 'T612TipoTransaccion' => TIPO_DEVOLUCION_PROVEEDOR, 'T612NumeroDoc' => $num, 'T612CodArticulo' => $l['codigo_articulo'],
                'T612Cantidad' => num_heredado($l['cantidad'], 4), 'T612ValorArticulo' => num_heredado($l['costo'], 4), 'T612ValorDescuento' => '0',
                'T612ValorIVA' => num_heredado($l['iva'], 2), 'T612SubCodConcepto' => ' ', 'T612Consecutivo' => (string) ($i + 1),
                'T612CodCentro' => $l['bodega'], 'T612PorcIVA' => num_heredado($l['tarifa'], 2), 'T612Digita' => $digitado_por,
                'T612ValorVenta' => num_heredado($l['costo'], 4), 'T612CodMetro2' => ' ', 'T612NumMetro2' => ' ', 'T612ValorFlete' => '0',
                'T612ValorVentaAct' => '0', 'T612FechaVence' => '01/01/1900', 'T612Lote' => ' ', 'T612ValorBaseCafe' => '0',
                'T612BonificaCafe' => '0', 'T612PorcTara' => '0', 'T612PorcFR' => '0', 'T612PorcHumedad' => '0', 'T612PorcKgBruto' => '0',
                'T612BrocaBase' => '0', 'T612Broca' => '0', 'T612HumedBase' => '0', 'T612BaseFR' => '0', 'T612PorcIVA2' => '0', 'T612ValorIVA2' => '0',
            ];
            $bd->prepare('INSERT INTO T612MOVIMIENTO (' . implode(', ', array_keys($mov)) . ') VALUES (' . implode(', ', array_fill(0, count($mov), '?')) . ')')
                ->execute(array_values($mov));
        }
        inventario_salida_devolucion($bd, $empresa_id, $lineas);
        if ($en_linea) {
            contabilizar_devolucion_compra($bd, $empresa_id, $compra, $lineas, $num, $pago, $pago_fila['T616Cartera'] === 'S', $retencion_monto, $d);
        }
        auditoria($bd, $digitado_por, 'DEVOLUCION PROVEEDOR ' . $num . ' COMPRA ' . $compra['tipo'] . '-' . $compra['numero']);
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
        error_log('sori: devolución a proveedor no guardada: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar la devolución.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $anio, 'k2' => TIPO_DEVOLUCION_PROVEEDOR, 'k3' => $num], 'aviso' => null];
}
