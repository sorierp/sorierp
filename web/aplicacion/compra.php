<?php
// SORI escribe: una compra a un proveedor. Sigue el programa anterior, comprobado con datos reales:
// la compra es un documento de un tipo de entrada (T611 con líneas en T612), las cantidades entran a los
// totales de existencias y, cuando la empresa contabiliza en línea, el documento contable debita las cuentas de existencias por tarifa
// y el impuesto, y acredita el medio de pago menos la retención de renta.
// No se admiten descuentos, fletes ni las demás retenciones: el formulario no los ofrece.
// FILE: aplicacion/compra.php
declare(strict_types=1);

// Tipos de compra que ofrece el formulario: tipos de entrada con nombre de compra
function compra_opciones(PDO $bd): array
{
    return [
        'tipos' => $bd->query("SELECT T617Codigo AS codigo, T617Nombre AS nombre FROM T617TIPOTRANSACCION WHERE T617Tipo = 'E' AND T617Nombre LIKE 'COMPRA%' ORDER BY CAST(T617Codigo AS UNSIGNED)")->fetchAll(),
        'pagos' => $bd->query('SELECT T616Codigo AS codigo, T616Nombre AS nombre FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED)')->fetchAll(),
        'listas' => $bd->query('SELECT DISTINCT T630Codigo AS codigo FROM T630LISTAVALORES ORDER BY CAST(T630Codigo AS UNSIGNED)')->fetchAll(),
    ];
}

// Siguiente número de un tipo de documento: después del contador del tipo y del documento más alto del tipo
function siguiente_numero_por_tipo(PDO $bd, string $empresa_id, string $tipo): string
{
    $st = $bd->prepare('SELECT T617Consecutivo FROM T617TIPOTRANSACCION WHERE T617Codigo = ? FOR UPDATE');
    $st->execute([$tipo]);
    $consec = $st->fetchColumn();
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T611NumeroDoc AS UNSIGNED)), 0) FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = ?');
    $st->execute([$empresa_id, $tipo]);
    $num = (string) (max((int) ($consec === false ? 0 : $consec), (int) $st->fetchColumn()) + 1);
    if ($consec !== false) {
        $bd->prepare('UPDATE T617TIPOTRANSACCION SET T617Consecutivo = ? WHERE T617Codigo = ?')->execute([$num, $tipo]);
    }
    return $num;
}

// Documento contable de una compra. La fila de configuración se elige por año, grupo contable y tipo (proceso 1).
function contabilizar_compra(PDO $bd, string $empresa_id, string $tipo, string $proveedor, array $lineas, string $num, string $pago, bool $credito, float $retencion_monto, DateTimeImmutable $d): void
{
    $anio = $d->format('Y');
    $fecha = $d->format('d/m/Y');
    $grupo = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $registro = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '1' AND T620TipoTransaccion = ? LIMIT 1");
    $debitos = [];
    $documento_tipo = null;
    $credito_cuenta = null;
    $retencion_cuenta = '';
    foreach ($lineas as $n => $l) {
        $grupo->execute([$empresa_id, $l['codigo_articulo']]);
        $g = $grupo->fetchColumn();
        if ($g === false) {
            throw new ErrorDocumento(str_replace('{n}', (string) ($n + 1), 'El ítem {n} no tiene grupo contable.'));
        }
        $registro->execute([$empresa_id, $anio, $g, $tipo]);
        $c = $registro->fetch();
        if (!$c) {
            throw new ErrorDocumento('No hay configuración contable para la compra de este grupo.');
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
        $debitos[$acct] = ($debitos[$acct] ?? 0.0) + $l['cantidad'] * $l['costo'];
        if ($l['iva'] > 0) {
            $cuenta_impuesto = trim((string) $c["T620CuentaImp$idx"]);
            if ($cuenta_impuesto === '') {
                throw new ErrorDocumento(str_replace('{n}', (string) ($n + 1), 'No hay cuenta contable para el IVA del ítem {n}.'));
            }
            $debitos[$cuenta_impuesto] = ($debitos[$cuenta_impuesto] ?? 0.0) + $l['iva'];
        }
        $col = $credito ? 'T620Credito' : ($pago === PAGO_BANCO ? 'T620Banco' : ($pago === PAGO_EFECTIVO ? 'T620Caja' : null));
        $cuenta = $col === null ? '' : trim((string) $c[$col]);
        if ($cuenta === '' || ($credito_cuenta !== null && $credito_cuenta !== $cuenta)) {
            throw new ErrorDocumento('La forma de pago no tiene una cuenta contable verificada.');
        }
        $credito_cuenta = $cuenta;
        $retencion_cuenta = trim((string) $c['T620ReteRenta']);
    }
    $asiento_lineas = [];
    $total = 0.0;
    foreach ($debitos as $acct => $valor) {
        $r = round($valor, 0);
        if ($r != 0) {
            $asiento_lineas[] = [$acct, $r, 0.0, ' '];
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
    $asiento_lineas[] = [$credito_cuenta, 0.0, $total - $retencion_redondeado, $num];
    if ($retencion_redondeado > 0) {
        $asiento_lineas[] = [$retencion_cuenta, 0.0, $retencion_redondeado, ' '];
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
            $empresa_id, $anio, $documento_tipo, $num, $l[0], (string) $k, $fecha, $lineas[0]['bodega'], $proveedor, ' ', ' ',
            num_heredado((float) $l[1], 0), num_heredado((float) $l[2], 0), $l[3],
            $l[3] === $num ? 'SORI:BUY:' . $tipo : ' ', '01/01/1900', '', '',
        ]);
    }
}

function compra_lineas(PDO $bd, string $empresa_id, array $entrada): array
{
    foreach (['articulo', 'cantidad', 'valor', 'iva'] as $clave) {
        if (!isset($entrada[$clave]) || !is_array($entrada[$clave])) {
            return ['error' => 'Agregue al menos un ítem.'];
        }
    }
    $lineas = [];
    $codigos_articulo = array_values($entrada['articulo']);
    if (!$codigos_articulo || count($codigos_articulo) > 200) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    $sel = $bd->prepare('SELECT TRIM(T603Tipo) AS tipo FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ?');
    $existe_lista = $bd->prepare('SELECT 1 FROM T630LISTAVALORES l JOIN T603CONCEPTO c ON c.T603CodEmpresa = l.T630CodEmpresa AND c.T603CodTemporada = l.T630CodTemporada AND c.T603Codigo = l.T630CodConcepto WHERE l.T630CodEmpresa = ? AND l.T630CodConcepto = ? AND l.T630Codigo = ? LIMIT 1');
    foreach ($codigos_articulo as $i => $codigo_articulo) {
        $n = $i + 1;
        $codigo_articulo = campo($codigo_articulo);
        if ($codigo_articulo === '' && campo($entrada['cantidad'][$i] ?? '') === '' && campo($entrada['valor'][$i] ?? '') === '') {
            continue;
        }
        $sel->execute([$empresa_id, $codigo_articulo]);
        $t = $sel->fetchColumn();
        if ($codigo_articulo === '' || $t === false) {
            return ['error' => str_replace('{c}', $codigo_articulo, 'Concepto no encontrado: {c}')];
        }
        $cantidad = decimal_positivo($entrada['cantidad'][$i] ?? null);
        $costo = decimal_positivo($entrada['valor'][$i] ?? null);
        $tarifa = decimal_positivo($entrada['iva'][$i] ?? '0', true);
        if ($cantidad === null || $cantidad > 99999 || $costo === null || $costo > 999999999 || $tarifa === null || $tarifa > 100) {
            return ['error' => str_replace('{n}', (string) $n, 'Cantidad, valor o IVA no válido en el ítem {n}.')];
        }
        // Precio de venta opcional: actualiza el valor de una lista del artículo (IVA incluido), sin cambiar su impuesto
        $lista_venta = campo($entrada['lista_venta'][$i] ?? '');
        $precio_venta = null;
        if ($lista_venta !== '' || campo($entrada['precio_venta'][$i] ?? '') !== '') {
            $precio_venta = decimal_positivo($entrada['precio_venta'][$i] ?? null);
            if ($lista_venta === '' || $precio_venta === null) {
                return ['error' => str_replace('{n}', (string) $n, 'Indique la lista y un precio de venta válido en el ítem {n}.')];
            }
            $existe_lista->execute([$empresa_id, $codigo_articulo, $lista_venta]);
            if (!$existe_lista->fetchColumn()) {
                return ['error' => str_replace('{n}', (string) $n, 'El artículo del ítem {n} no tiene esa lista de precios.')];
            }
        }
        $lineas[] = [
            'codigo_articulo' => $codigo_articulo, 'cantidad' => $cantidad, 'costo' => $costo, 'tarifa' => $tarifa, 'iva' => round($cantidad * $costo * $tarifa / 100, 2),
            'bodega' => '00', 'tipo' => (string) $t, 'lista_venta' => $lista_venta, 'precio_venta' => $precio_venta,
        ];
    }
    if (!$lineas) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    return ['lineas' => $lineas];
}

// Guarda una compra. Una sola transacción: si algo falla, no se guarda nada.
// Devuelve ['claves' => [...], 'aviso' => texto|null] o ['error' => mensaje].
function compra_guardar(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $tipo = campo($entrada['tipo'] ?? '');
    $nit = campo($entrada['proveedor'] ?? '');
    $factura = campo($entrada['factura'] ?? '');
    $pago = campo($entrada['pago'] ?? '');
    $fecha = campo($entrada['fecha'] ?? '');
    $retencion_porcentaje = campo($entrada['retencion_porcentaje'] ?? '');
    foreach (['articulo', 'cantidad', 'valor', 'iva'] as $k) {
        if (!isset($entrada[$k]) || !is_array($entrada[$k])) {
            return ['error' => 'Agregue al menos un ítem.'];
        }
    }
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $fecha);
    if ($d === false || $d->format('d/m/Y') !== $fecha) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    if ($factura === '' || largo_texto($factura) > 15) {
        return ['error' => 'Indique el número de la factura del proveedor.'];
    }
    $retencion = 0.0;
    if ($retencion_porcentaje !== '') {
        $retencion = decimal_positivo($retencion_porcentaje, true) ?? -1.0;
        if ($retencion < 0 || $retencion > 100) {
            return ['error' => 'Porcentaje de retención no válido.'];
        }
    }
    $st = $bd->prepare("SELECT 1 FROM T617TIPOTRANSACCION WHERE T617Codigo = ? AND T617Tipo = 'E' AND T617Nombre LIKE 'COMPRA%'");
    $st->execute([$tipo]);
    if (!$st->fetchColumn()) {
        return ['error' => 'Tipo de compra no válido.'];
    }
    $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$empresa_id, $nit]);
    if ($nit === '' || !$st->fetchColumn()) {
        return ['error' => 'Proveedor no válido.'];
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

    $articulos = compra_lineas($bd, $empresa_id, $entrada);
    if (isset($articulos['error'])) {
        return $articulos;
    }
    $lineas = $articulos['lineas'];
    $base_total = 0.0;
    $iva_total = 0.0;
    foreach ($lineas as $l) {
        $base_total += $l['cantidad'] * $l['costo'];
        $iva_total += $l['iva'];
    }
    $retencion_monto = round($base_total * $retencion / 100, 2);

    $bloqueo = numero_bloquear($bd, 'compra', $empresa_id, $tipo);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $bloqueo_mensaje = periodo_bloqueado($bd, $empresa_id, $d);
        if ($bloqueo_mensaje !== null) {
            $bd->rollBack();
            return ['error' => $bloqueo_mensaje];
        }
        // La misma factura de un proveedor no se registra dos veces
        $st = $bd->prepare("SELECT COUNT(*) FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = ? AND T611CodProveedor = ? AND T611NumFactura = ? AND T611Anular <> 'S'");
        $st->execute([$empresa_id, $tipo, $nit, $factura]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'Esa factura del proveedor ya está registrada.'];
        }
        $num = siguiente_numero_por_tipo($bd, $empresa_id, $tipo);
        $anio = $d->format('Y');
        $vencimiento = $d->modify('+' . (int) $pago_fila['T616DiasInc'] . ' days')->format('d/m/Y');
        $encabezado = [
            'T611CodEmpresa' => $empresa_id, 'T611Agno' => $anio, 'T611TipoTransaccion' => $tipo, 'T611NumeroDoc' => $num, 'T611Fecha' => $fecha,
            'T611CodProveedor' => $nit, 'T611ValorBase' => num_heredado($base_total, 4), 'T611ValorIVA' => num_heredado($iva_total, 2),
            'T611ValorDescuento' => '0', 'T611ValorTtFactura' => num_heredado($base_total + $iva_total, 4), 'T611FormaPago' => $pago,
            'T611FechaVence' => $vencimiento, 'T611Concepto' => ' ', 'T611Prefijo' => ' ', 'T611NumFactura' => $factura, 'T611Anular' => 'N',
            'T611FechaPago' => ' ', 'T611ValorReteRenta' => num_heredado($retencion_monto, 2), 'T611ValorReteIVA' => '0', 'T611ValorReteICA' => '0',
            'T611PorcRenta' => num_heredado($retencion, 2), 'T611PorcIVA' => '0', 'T611PorcICA' => '0', 'T611Consecutivo' => ' ', 'T611Digita' => $digitado_por,
            'T611Impresa' => 'N', 'T611OtroDescuento' => '0', 'T611Hora' => date('H:i'), 'T611FechaDevol' => ' ', 'T611Obra' => ' ',
            'T611Vendedor' => ' ', 'T611Conductor' => ' ', 'T611PorcOtro' => '0', 'T611CUFE' => ' ', 'T611PdfCufe' => ' ', 'T611PorcAUIAdmon' => '0',
            'T611AUIAdmon' => '0', 'T611PorcAUIImprevisto' => '0', 'T611AUIImprevisto' => '0', 'T611PorcAUIUtilidad' => '0', 'T611AUIUtilidad' => '0',
            'T611PorcAUIIVA' => '0', 'T611AUIIVA' => '0', 'T611DescuentoCom' => '0', 'T611Moneda' => 'COP',
        ];
        $bd->prepare('INSERT INTO T611DOCUMENTO (' . implode(', ', array_keys($encabezado)) . ') VALUES (' . implode(', ', array_fill(0, count($encabezado), '?')) . ')')
            ->execute(array_values($encabezado));
        $ultimo_costo = $bd->prepare('UPDATE T603CONCEPTO SET T603UltValorCompra = ? WHERE T603CodEmpresa = ? AND T603Codigo = ?');
        foreach ($lineas as $i => $l) {
            $mov = [
                'T612CodEmpresa' => $empresa_id, 'T612Agno' => $anio, 'T612TipoTransaccion' => $tipo, 'T612NumeroDoc' => $num, 'T612CodArticulo' => $l['codigo_articulo'],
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
            if ($l['tipo'] === '1') {
                $ultimo_costo->execute([num_heredado($l['costo'], 4), $empresa_id, $l['codigo_articulo']]);
            }
        }
        inventario_entrada($bd, $empresa_id, $lineas);
        $neto_cantidad = num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida');
        $neto_valor = num_sql('T637TotalEntrada') . ' - ' . num_sql('T637TotalSalida');
        $leer_costo = $bd->prepare("SELECT ROUND(($neto_valor) / NULLIF(($neto_cantidad), 0), 2)
            FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?
              AND ($neto_cantidad) > 0 FOR UPDATE");
        $guardar_costo = $bd->prepare('UPDATE T603CONCEPTO SET T603CostoPromedio = ? WHERE T603CodEmpresa = ? AND T603Codigo = ?');
        foreach ($lineas as $l) {
            if ($l['tipo'] !== '1') {
                continue;
            }
            $leer_costo->execute([$empresa_id, $l['codigo_articulo'], $l['bodega']]);
            $costo = $leer_costo->fetchColumn();
            if ($costo !== false && $costo !== null) {
                $guardar_costo->execute([num_heredado((float) $costo, 2), $empresa_id, $l['codigo_articulo']]);
            }
        }
        $actualizar_precio = $bd->prepare('UPDATE T630LISTAVALORES l JOIN T603CONCEPTO c ON c.T603CodEmpresa = l.T630CodEmpresa AND c.T603CodTemporada = l.T630CodTemporada AND c.T603Codigo = l.T630CodConcepto
            SET l.T630Valor = ? WHERE l.T630CodEmpresa = ? AND l.T630CodConcepto = ? AND l.T630Codigo = ?');
        foreach ($lineas as $l) {
            if ($l['precio_venta'] !== null) {
                $actualizar_precio->execute([num_heredado($l['precio_venta'], 4), $empresa_id, $l['codigo_articulo'], $l['lista_venta']]);
            }
        }
        if ($en_linea) {
            contabilizar_compra($bd, $empresa_id, $tipo, $nit, $lineas, $num, $pago, $pago_fila['T616Cartera'] === 'S', $retencion_monto, $d);
        }
        auditoria($bd, $digitado_por, 'COMPRA ' . $tipo . '-' . $num . ' FACTURA ' . $factura);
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
        error_log('sori: compra no guardada: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar la compra.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $anio, 'k2' => $tipo, 'k3' => $num], 'aviso' => null];
}

// Anula una compra, como el programa anterior: la compra conserva sus líneas y su total, marcada como anulada,
// y su entrada sale de los totales de existencias (comprobado con datos reales: las entradas de existencias igualan la suma de las compras no anuladas).
// El documento contable se elimina solo cuando se puede atribuir a la compra.
// No se permite con pagos, devoluciones, existencias ya vendidas o un período bloqueado.
// Devuelve ['claves' => [...], 'aviso' => texto] o ['error' => mensaje, 'falta' => true cuando la compra no existe].
function compra_anular(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $anio = campo($entrada['k1'] ?? '');
    $tipo = campo($entrada['k2'] ?? '');
    $num = campo($entrada['k3'] ?? '');
    try {
        $bd->beginTransaction();
        $st = $bd->prepare(
            "SELECT h.T611Fecha, h.T611Anular, h.T611CodProveedor FROM T611DOCUMENTO h
             JOIN T617TIPOTRANSACCION x ON x.T617Codigo = h.T611TipoTransaccion AND x.T617Tipo = 'E' AND x.T617Nombre LIKE 'COMPRA%'
             WHERE h.T611CodEmpresa = ? AND h.T611Agno = ? AND h.T611TipoTransaccion = ? AND h.T611NumeroDoc = ? FOR UPDATE"
        );
        $st->execute([$empresa_id, $anio, $tipo, $num]);
        $p = $st->fetch();
        if (!$p) {
            $bd->rollBack();
            return ['error' => 'Compra no encontrada.', 'falta' => true];
        }
        if ($p['T611Anular'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La compra ya está anulada.'];
        }
        $st = $bd->prepare("SELECT COUNT(*) FROM T628ABONOCOMPRA WHERE T628CodEmpresa = ? AND T628TipoTransaccion = ? AND T628NumEntrada = ? AND T628AgnoFactura = ?");
        $st->execute([$empresa_id, $tipo, $num, $anio]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'La compra tiene pagos y no se puede anular.'];
        }
        $st = $bd->prepare("SELECT COUNT(*) FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = '3' AND T611Anular <> 'S' AND T611Prefijo = ? AND T611NumFactura = ?");
        $st->execute([$empresa_id, $tipo, $num]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'La compra tiene devoluciones y no se puede anular.'];
        }
        $d = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $p['T611Fecha']));
        if ($d === false) {
            $bd->rollBack();
            return ['error' => 'La compra tiene una fecha no válida.'];
        }
        $bloqueo_mensaje = periodo_bloqueado($bd, $empresa_id, $d);
        if ($bloqueo_mensaje !== null) {
            $bd->rollBack();
            return ['error' => $bloqueo_mensaje];
        }

        // Existencias: lo que trajo la compra debe seguir ahí
        $st = $bd->prepare(
            'SELECT m.T612CodArticulo AS codigo_articulo, m.T612Cantidad AS cantidad, m.T612ValorArticulo AS costo, TRIM(m.T612CodCentro) AS bodega, m.T612PorcIVA AS tarifa,
                    (SELECT TRIM(c.T603Tipo) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = m.T612CodEmpresa AND c.T603Codigo = m.T612CodArticulo LIMIT 1) AS articulo_tipo
             FROM T612MOVIMIENTO m WHERE m.T612CodEmpresa = ? AND m.T612Agno = ? AND m.T612TipoTransaccion = ? AND m.T612NumeroDoc = ?
             ORDER BY CAST(m.T612Consecutivo AS UNSIGNED)'
        );
        $st->execute([$empresa_id, $anio, $tipo, $num]);
        $lineas = $st->fetchAll();
        $necesita = [];
        foreach ($lineas as $l) {
            if ($l['articulo_tipo'] === '1') {
                $k = $l['codigo_articulo'] . '|' . ($l['bodega'] === '' ? '00' : $l['bodega']);
                $necesita[$k] = ($necesita[$k] ?? 0.0) + (float) $l['cantidad'];
            }
        }
        $sel = $bd->prepare('SELECT T637CantEntrada, T637TotalEntrada, T637CantSalida FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
        $upd = $bd->prepare('UPDATE T637TOTALES SET T637CantEntrada = ?, T637TotalEntrada = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?');
        foreach ($necesita as $k => $cantidad) {
            [$articulo, $centro] = explode('|', (string) $k);
            $sel->execute([$empresa_id, $articulo, $centro]);
            $r = $sel->fetch();
            if (!$r || (float) $r['T637CantEntrada'] - (float) $r['T637CantSalida'] + 0.0001 < $cantidad) {
                throw new ErrorDocumento(str_replace('{c}', (string) $articulo, 'No se puede anular: las existencias de {c} ya salieron.'));
            }
        }
        foreach ($lineas as $l) {
            if ($l['articulo_tipo'] !== '1') {
                continue;
            }
            $centro = $l['bodega'] === '' ? '00' : $l['bodega'];
            $sel->execute([$empresa_id, $l['codigo_articulo'], $centro]);
            $r = $sel->fetch();
            $upd->execute([
                num_heredado(max(0.0, (float) $r['T637CantEntrada'] - (float) $l['cantidad']), 4),
                num_heredado(max(0.0, (float) $r['T637TotalEntrada'] - (float) $l['cantidad'] * (float) $l['costo']), 4),
                $empresa_id, $l['codigo_articulo'], $centro,
            ]);
        }

        $st = $bd->prepare(
            "SELECT DISTINCT m.T106CodTipoDoc, m.T106SubNumeroDoc,
                    EXISTS (
                        SELECT 1 FROM T620CONCEPTOCONTAB c
                        WHERE c.T620CodEmpresa = m.T106CodEmpresa AND c.T620Agno = m.T106Agno
                          AND c.T620CodTipoDocContab = m.T106CodTipoDoc
                          AND c.T620CodProceso = '1' AND c.T620TipoTransaccion = ?
                    ) AND NOT EXISTS (
                        SELECT 1 FROM T620CONCEPTOCONTAB c
                        WHERE c.T620CodEmpresa = m.T106CodEmpresa AND c.T620Agno = m.T106Agno
                          AND c.T620CodTipoDocContab = m.T106CodTipoDoc
                          AND (c.T620CodProceso <> '1' OR c.T620TipoTransaccion <> ?)
                    ) AS configurado
             FROM T106MOVIMIENTO m
             JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno
               AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
             WHERE m.T106CodEmpresa = ? AND m.T106Agno = ? AND m.T106NumeroDoc = ? AND m.T106CodSubTipoDoc = ?
               AND m.T106Fecha = ? AND (m.T106SubNumeroDoc LIKE 'SORI:%' OR m.T106Nit = ?)
               AND h.T104Aplicacion = 'FACTURACIO'"
        );
        $st->execute([$tipo, $tipo, $empresa_id, $anio, $num, $num, $d->format('d/m/Y'), $p['T611CodProveedor']]);
        $contabilizado = [];
        $heredado = [];
        $tiene_heredado = false;
        $origen = 'SORI:BUY:' . $tipo;
        foreach ($st->fetchAll() as $asiento) {
            $marcador = trim((string) $asiento['T106SubNumeroDoc']);
            $asiento_tipo = $asiento['T106CodTipoDoc'];
            if (str_starts_with($marcador, 'SORI:BUY:') || str_starts_with($marcador, 'SORI:SALE:')) {
                if ($marcador === $origen) {
                    $contabilizado[$asiento_tipo] = $asiento_tipo;
                }
                continue;
            }
            $tiene_heredado = true;
            if ((int) $asiento['configurado']) {
                $heredado[$asiento_tipo] = $asiento_tipo;
            }
        }
        $coincidencias = $contabilizado ?: $heredado;
        if (count($coincidencias) > 1 || (!$coincidencias && $tiene_heredado)) {
            throw new ErrorDocumento('No se pudo identificar el asiento de la compra. La compra sigue activa.');
        }
        if ($coincidencias) {
            $clave = [$empresa_id, $anio, reset($coincidencias), $num];
            $bd->prepare('DELETE FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ?')->execute($clave);
            $bd->prepare('DELETE FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?')->execute($clave);
        }

        $bd->prepare("UPDATE T611DOCUMENTO SET T611Anular = 'S' WHERE T611CodEmpresa = ? AND T611Agno = ? AND T611TipoTransaccion = ? AND T611NumeroDoc = ?")
            ->execute([$empresa_id, $anio, $tipo, $num]);
        auditoria($bd, $digitado_por, 'ANULACION COMPRA ' . $tipo . '-' . $num, '3');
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
        error_log('sori: compra no anulada: ' . $ex->getMessage());
        return ['error' => 'No se pudo anular la compra.'];
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $anio, 'k2' => $tipo, 'k3' => $num], 'aviso' => 'La compra quedó anulada.'];
}
