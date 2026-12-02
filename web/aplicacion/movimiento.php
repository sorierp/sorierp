<?php
// SORI escribe: movimientos de inventario sin contabilidad. Siguen el programa anterior, comprobado con datos reales:
// la entrada (saldos iniciales, ajuste) y la salida (baja) son un documento T611 con líneas en T612 que mueve los totales T637 de la bodega;
// el traslado son dos documentos con el mismo número (tipo de salida y tipo de entrada) y una fila T633. Ninguno de estos tipos tiene configuración contable.
// FILE: aplicacion/movimiento.php
declare(strict_types=1);

// Tipos de documento que ofrece cada clase: los de entrada o salida que no son compra, traslado ni paquete, y sin prefijo propio
function movimiento_tipos(PDO $bd, string $clase): array
{
    $st = $bd->prepare("SELECT T617Codigo AS codigo, T617Nombre AS nombre FROM T617TIPOTRANSACCION
        WHERE T617Tipo = ? AND T617Activo = 'S' AND TRIM(T617Prefijo) = '' AND T617Nombre NOT LIKE 'COMPRA%'
          AND T617Nombre NOT LIKE '%TRASLADO%' AND T617Nombre NOT LIKE '%PAQUETE%' ORDER BY CAST(T617Codigo AS UNSIGNED)");
    $st->execute([$clase === 'entrada' ? 'E' : 'S']);
    return $st->fetchAll();
}

function movimiento_opciones(PDO $bd): array
{
    return [
        'tipos_entrada' => movimiento_tipos($bd, 'entrada'),
        'tipos_salida' => movimiento_tipos($bd, 'salida'),
        'bodegas' => $bd->query("SELECT T24CodCentro AS codigo, T24Nombre AS nombre FROM T24CENTROCOSTO WHERE T24EsBodega = 'S' ORDER BY T24CodCentro")->fetchAll(),
    ];
}

// Lee y valida las líneas. Entrada: costo digitado. Salida y traslado: costo promedio del artículo.
// Solo se mueven artículos de bodega (tipo 1). Devuelve ['lineas' => [...]] o ['error' => mensaje].
function movimiento_lineas(PDO $bd, string $empresa_id, array $entrada, string $clase, ?string $bodega_fija = null): array
{
    foreach (['articulo', 'cantidad'] as $k) {
        if (!isset($entrada[$k]) || !is_array($entrada[$k])) {
            return ['error' => 'Agregue al menos un ítem.'];
        }
    }
    $codigos = array_values($entrada['articulo']);
    if (!$codigos || count($codigos) > 200) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    $bodegas = array_map('trim', $bd->query("SELECT T24CodCentro FROM T24CENTROCOSTO WHERE T24EsBodega = 'S'")->fetchAll(PDO::FETCH_COLUMN));
    $sel = $bd->prepare("SELECT TRIM(c.T603Tipo) AS tipo, c.T603CostoPromedio AS costo_promedio, l.T630CodTipoIVA AS iva_tipo, l.T630ValorIVA AS iva
        FROM T603CONCEPTO c LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada
             AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = '1'
        WHERE c.T603CodEmpresa = ? AND c.T603Codigo = ? LIMIT 1");
    $lineas = [];
    foreach ($codigos as $i => $codigo_articulo) {
        $n = $i + 1;
        $codigo_articulo = campo($codigo_articulo);
        if ($codigo_articulo === '' && campo($entrada['cantidad'][$i] ?? '') === '') {
            continue;
        }
        $sel->execute([$empresa_id, $codigo_articulo]);
        $c = $sel->fetch();
        if (!$c) {
            return ['error' => str_replace('{c}', $codigo_articulo, 'Concepto no encontrado: {c}')];
        }
        if ($c['tipo'] !== '1') {
            return ['error' => str_replace('{n}', (string) $n, 'El ítem {n} no es un artículo de bodega.')];
        }
        $cantidad = decimal_positivo($entrada['cantidad'][$i] ?? null);
        if ($cantidad === null || $cantidad > 99999) {
            return ['error' => str_replace('{n}', (string) $n, 'Cantidad no válida en el ítem {n}.')];
        }
        $bodega = $bodega_fija ?? (campo($entrada['bodega'][$i] ?? '') ?: '00');
        if (!in_array($bodega, $bodegas, true)) {
            return ['error' => str_replace('{n}', (string) $n, 'Bodega no válida en el ítem {n}.')];
        }
        if ($clase === 'entrada') {
            $costo = decimal_positivo($entrada['valor'][$i] ?? '', true);
            if ($costo === null || $costo > 999999999) {
                return ['error' => str_replace('{n}', (string) $n, 'Valor no válido en el ítem {n}.')];
            }
        } else {
            $costo = max(0.0, (float) $c['costo_promedio']);
        }
        // El traslado no lleva impuesto; la entrada y la salida lo calculan con la tarifa del artículo
        $tarifa = $clase === 'traslado' ? 0.0 : iva_tarifa($c['iva_tipo'], $c['iva']);
        $lineas[] = [
            'codigo_articulo' => $codigo_articulo, 'cantidad' => $cantidad, 'costo' => $costo, 'tarifa' => $tarifa,
            'iva' => round($cantidad * $costo * $tarifa / 100, 2), 'bodega' => $bodega, 'tipo' => '1',
        ];
    }
    if (!$lineas) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    return ['lineas' => $lineas];
}

// Mensaje si alguna bodega no tiene existencias para las salidas, o null. Dos líneas del mismo artículo y bodega suman.
function movimiento_existencias(PDO $bd, string $empresa_id, array $lineas): ?string
{
    $st = $bd->prepare('SELECT ' . num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida')
        . ' FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
    $pedido = [];
    foreach ($lineas as $i => $l) {
        $k = $l['codigo_articulo'] . '|' . $l['bodega'];
        $pedido[$k] = ($pedido[$k] ?? 0.0) + $l['cantidad'];
        $st->execute([$empresa_id, $l['codigo_articulo'], $l['bodega']]);
        if ((float) $st->fetchColumn() + 0.0001 < $pedido[$k]) {
            return str_replace('{n}', (string) ($i + 1), 'No hay existencias suficientes para el ítem {n}.');
        }
    }
    return null;
}

// Encabezado T611 de un movimiento: sin vencimiento, retenciones ni pago. $num_factura es el número del traslado o '0'.
function movimiento_documento(PDO $bd, string $empresa_id, string $tipo, string $num, string $fecha, string $nit, array $lineas, string $concepto, string $num_factura, string $digitado_por): void
{
    $base = 0.0;
    $iva = 0.0;
    foreach ($lineas as $l) {
        $base += $l['cantidad'] * $l['costo'];
        $iva += $l['iva'];
    }
    $encabezado = [
        'T611CodEmpresa' => $empresa_id, 'T611Agno' => substr($fecha, 6, 4), 'T611TipoTransaccion' => $tipo, 'T611NumeroDoc' => $num, 'T611Fecha' => $fecha,
        'T611CodProveedor' => $nit, 'T611ValorBase' => num_heredado($base, 4), 'T611ValorIVA' => num_heredado($iva, 2), 'T611ValorDescuento' => '0',
        'T611ValorTtFactura' => num_heredado($base + $iva, 4), 'T611FormaPago' => '1', 'T611FechaVence' => $fecha, 'T611Concepto' => $concepto === '' ? ' ' : $concepto,
        'T611Prefijo' => ' ', 'T611NumFactura' => $num_factura, 'T611Anular' => 'N', 'T611FechaPago' => ' ', 'T611ValorReteRenta' => '0',
        'T611ValorReteIVA' => '0', 'T611ValorReteICA' => '0', 'T611PorcRenta' => '0', 'T611PorcIVA' => '0', 'T611PorcICA' => '0', 'T611Consecutivo' => ' ',
        'T611Digita' => $digitado_por, 'T611Impresa' => 'N', 'T611OtroDescuento' => '0', 'T611Hora' => date('H:i'), 'T611FechaDevol' => ' ', 'T611Obra' => ' ',
        'T611Vendedor' => ' ', 'T611Conductor' => ' ', 'T611PorcOtro' => '0', 'T611CUFE' => ' ', 'T611PdfCufe' => ' ', 'T611PorcAUIAdmon' => '0',
        'T611AUIAdmon' => '0', 'T611PorcAUIImprevisto' => '0', 'T611AUIImprevisto' => '0', 'T611PorcAUIUtilidad' => '0', 'T611AUIUtilidad' => '0',
        'T611PorcAUIIVA' => '0', 'T611AUIIVA' => '0', 'T611DescuentoCom' => '0', 'T611Moneda' => 'COP',
    ];
    $bd->prepare('INSERT INTO T611DOCUMENTO (' . implode(', ', array_keys($encabezado)) . ') VALUES (' . implode(', ', array_fill(0, count($encabezado), '?')) . ')')
        ->execute(array_values($encabezado));
    $ins = $bd->prepare("INSERT INTO T612MOVIMIENTO (T612CodEmpresa, T612Agno, T612TipoTransaccion, T612NumeroDoc, T612CodArticulo, T612Cantidad, T612ValorArticulo,
            T612ValorDescuento, T612ValorIVA, T612SubCodConcepto, T612Consecutivo, T612CodCentro, T612PorcIVA, T612Digita, T612ValorVenta, T612CodMetro2, T612NumMetro2,
            T612ValorFlete, T612ValorVentaAct, T612FechaVence, T612Lote, T612ValorBaseCafe, T612BonificaCafe, T612PorcTara, T612PorcFR, T612PorcHumedad, T612PorcKgBruto,
            T612BrocaBase, T612Broca, T612HumedBase, T612BaseFR, T612PorcIVA2, T612ValorIVA2)
        VALUES (?, ?, ?, ?, ?, ?, ?, '0', ?, ' ', ?, ?, ?, ?, ?, ' ', ' ', '0', '0', '01/01/1900', ' ', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0', '0')");
    foreach ($lineas as $i => $l) {
        $ins->execute([
            $empresa_id, substr($fecha, 6, 4), $tipo, $num, $l['codigo_articulo'], num_heredado($l['cantidad'], 4), num_heredado($l['costo'], 4),
            num_heredado($l['iva'], 2), (string) ($i + 1), $l['bodega'], num_heredado($l['tarifa'], 2), $digitado_por, num_heredado($l['costo'], 4),
        ]);
    }
}

// Fecha dd/mm/aaaa válida y no futura, o un mensaje de error
function movimiento_fecha(string $fecha): DateTimeImmutable|string
{
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $fecha);
    if ($d === false || $d->format('d/m/Y') !== $fecha) {
        return 'Fecha no válida.';
    }
    return $d > new DateTimeImmutable('today') ? 'La fecha no puede ser futura.' : $d;
}

// Guarda una entrada o una salida de inventario. Una sola transacción: si algo falla, no se guarda nada.
// Devuelve ['claves' => ['tipo' => ..., 'numero' => ...], 'aviso' => texto] o ['error' => mensaje].
function movimiento_guardar(PDO $bd, string $digitado_por, array $entrada, string $clase): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $tipo = campo($entrada['tipo'] ?? '');
    if (!in_array($tipo, array_column(movimiento_tipos($bd, $clase), 'codigo'), true)) {
        return ['error' => 'Tipo de documento no válido.'];
    }
    $nit = campo($entrada['tercero'] ?? '');
    $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$empresa_id, $nit]);
    if ($nit === '' || !$st->fetchColumn()) {
        return ['error' => 'Tercero no encontrado.'];
    }
    $d = movimiento_fecha(campo($entrada['fecha'] ?? ''));
    if (is_string($d)) {
        return ['error' => $d];
    }
    $concepto = campo($entrada['concepto'] ?? '');
    if (largo_texto($concepto) > 255) {
        return ['error' => 'El concepto es muy largo.'];
    }
    $r = movimiento_lineas($bd, $empresa_id, $entrada, $clase);
    if (isset($r['error'])) {
        return $r;
    }
    $lineas = $r['lineas'];

    $bloqueo = numero_bloquear($bd, 'mov', $empresa_id, $tipo);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $mensaje = periodo_bloqueado($bd, $empresa_id, $d);
        if ($mensaje === null && $clase === 'salida') {
            $mensaje = movimiento_existencias($bd, $empresa_id, $lineas);
        }
        if ($mensaje !== null) {
            $bd->rollBack();
            return ['error' => $mensaje];
        }
        $num = siguiente_numero_por_tipo($bd, $empresa_id, $tipo);
        movimiento_documento($bd, $empresa_id, $tipo, $num, $d->format('d/m/Y'), $nit, $lineas, $concepto, '0', $digitado_por);
        if ($clase === 'entrada') {
            inventario_entrada($bd, $empresa_id, $lineas);
            // Como en la compra: el costo promedio sale de los totales de la bodega 00 y el último costo es el de la línea
            $neto_cantidad = num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida');
            $neto_valor = num_sql('T637TotalEntrada') . ' - ' . num_sql('T637TotalSalida');
            $leer_costo = $bd->prepare("SELECT ROUND(($neto_valor) / NULLIF(($neto_cantidad), 0), 2) FROM T637TOTALES
                WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? AND ($neto_cantidad) > 0 FOR UPDATE");
            $guardar_costo = $bd->prepare('UPDATE T603CONCEPTO SET T603UltValorCompra = ?, T603CostoPromedio = COALESCE(?, T603CostoPromedio) WHERE T603CodEmpresa = ? AND T603Codigo = ?');
            foreach ($lineas as $l) {
                $leer_costo->execute([$empresa_id, $l['codigo_articulo'], $l['bodega']]);
                $costo = $leer_costo->fetchColumn();
                $guardar_costo->execute([
                    num_heredado($l['costo'], 4), $costo === false || $costo === null ? null : num_heredado((float) $costo, 2), $empresa_id, $l['codigo_articulo'],
                ]);
            }
        } else {
            inventario_salida($bd, $empresa_id, $lineas);
        }
        auditoria($bd, $digitado_por, 'MOVIMIENTO ' . $tipo . '-' . $num);
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: movimiento no guardado: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar el movimiento.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['tipo' => $tipo, 'numero' => $num], 'aviso' => str_replace('{n}', $num, 'Movimiento {n} guardado.')];
}

// Guarda un traslado entre bodegas: documento de salida y de entrada con el mismo número, y la fila T633. Una sola transacción.
// Devuelve ['claves' => ['k0' => ..., 'k1' => año, 'k2' => número], 'aviso' => texto] o ['error' => mensaje].
function traslado_guardar(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $st = $bd->query("SELECT T617Codigo, T617Tipo FROM T617TIPOTRANSACCION WHERE T617Nombre LIKE '%TRASLADO%' AND T617Activo = 'S'");
    $tipos = ['E' => null, 'S' => null];
    foreach ($st->fetchAll() as $t) {
        $tipos[$t['T617Tipo']] ??= $t['T617Codigo'];
    }
    if ($tipos['E'] === null || $tipos['S'] === null) {
        return ['error' => 'La empresa no tiene los tipos de entrada y salida por traslado.'];
    }
    $nit = campo($entrada['tercero'] ?? '');
    $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$empresa_id, $nit]);
    if ($nit === '' || !$st->fetchColumn()) {
        return ['error' => 'Tercero no encontrado.'];
    }
    $d = movimiento_fecha(campo($entrada['fecha'] ?? ''));
    if (is_string($d)) {
        return ['error' => $d];
    }
    $concepto = campo($entrada['concepto'] ?? '');
    if (largo_texto($concepto) > 255) {
        return ['error' => 'El concepto es muy largo.'];
    }
    $origen = campo($entrada['origen'] ?? '');
    $destino = campo($entrada['destino'] ?? '');
    $bodegas = array_map('trim', $bd->query("SELECT T24CodCentro FROM T24CENTROCOSTO WHERE T24EsBodega = 'S'")->fetchAll(PDO::FETCH_COLUMN));
    if (!in_array($origen, $bodegas, true) || !in_array($destino, $bodegas, true) || $origen === $destino) {
        return ['error' => 'Elija dos bodegas distintas.'];
    }
    $r = movimiento_lineas($bd, $empresa_id, $entrada, 'traslado', $origen);
    if (isset($r['error'])) {
        return $r;
    }
    $salida = $r['lineas'];
    $entradas = array_map(static fn(array $l): array => ['bodega' => $destino] + $l, $salida);

    $bloqueo = numero_bloquear($bd, 'tras', $empresa_id, $tipos['S']);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $mensaje = periodo_bloqueado($bd, $empresa_id, $d) ?? movimiento_existencias($bd, $empresa_id, $salida);
        if ($mensaje !== null) {
            $bd->rollBack();
            return ['error' => $mensaje];
        }
        // Los dos tipos comparten número: el siguiente de los dos contadores y de los documentos ya guardados
        $mayor = 0;
        foreach ($tipos as $tipo) {
            $st = $bd->prepare('SELECT T617Consecutivo FROM T617TIPOTRANSACCION WHERE T617Codigo = ? FOR UPDATE');
            $st->execute([$tipo]);
            $mayor = max($mayor, (int) $st->fetchColumn());
            $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T611NumeroDoc AS UNSIGNED)), 0) FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = ?');
            $st->execute([$empresa_id, $tipo]);
            $mayor = max($mayor, (int) $st->fetchColumn());
        }
        $num = (string) ($mayor + 1);
        foreach ($tipos as $tipo) {
            $bd->prepare('UPDATE T617TIPOTRANSACCION SET T617Consecutivo = ? WHERE T617Codigo = ?')->execute([$num, $tipo]);
        }
        $anio = $d->format('Y');
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T633Numero AS UNSIGNED)), 0) + 1 FROM T633TRASLADO WHERE T633CodEmpresa = ? AND T633Agno = ? FOR UPDATE');
        $st->execute([$empresa_id, $anio]);
        $numero_traslado = (string) (int) $st->fetchColumn();
        $fecha = $d->format('d/m/Y');
        movimiento_documento($bd, $empresa_id, $tipos['S'], $num, $fecha, $nit, $salida, $concepto, $numero_traslado, $digitado_por);
        inventario_salida($bd, $empresa_id, $salida);
        movimiento_documento($bd, $empresa_id, $tipos['E'], $num, $fecha, $nit, $entradas, $concepto, $numero_traslado, $digitado_por);
        inventario_entrada($bd, $empresa_id, $entradas);
        $bd->prepare("INSERT INTO T633TRASLADO (T633CodEmpresa, T633Agno, T633Numero, T633Fecha, T633ValorTotal, T633Anular, T633Concepto, T633NumEntrada, T633NumSalida,
                T633Digita, T634NumEnvio, T634NumConfirmacion, T633CodTercero) VALUES (?, ?, ?, ?, '0', 'N', ?, ?, ?, ?, ' ', ' ', ?)")
            ->execute([$empresa_id, $anio, $numero_traslado, $fecha, $concepto === '' ? ' ' : $concepto, $num, $num, $digitado_por, $nit]);
        auditoria($bd, $digitado_por, 'TRASLADO ' . $anio . '-' . $numero_traslado);
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: traslado no guardado: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar el traslado.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $anio, 'k2' => $numero_traslado], 'aviso' => str_replace('{n}', $numero_traslado, 'Traslado {n} guardado.')];
}
