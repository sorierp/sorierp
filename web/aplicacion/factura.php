<?php
// SORI escribe: la factura de venta. Sigue las reglas del programa anterior, comprobadas con datos reales:
// numeración por prefijo y rango de resolución, meses y días bloqueados, cupo de crédito, facturas vencidas, costo,
// existencias, totales de existencias y, cuando la empresa contabiliza en línea, el documento contable.
// FILE: aplicacion/factura.php
declare(strict_types=1);

// Formas de pago con cuenta verificada: efectivo y tarjeta. Una forma a crédito (Cartera = S) usa la cuenta de crédito.
const PAGO_EFECTIVO = '1';
const PAGO_BANCO = '5';

// Un error pensado para el usuario: el mensaje ya viene en español
class ErrorDocumento extends RuntimeException
{
}

function bloquear_periodos_contables(PDO $bd, string $empresa_id): void
{
    $st = $bd->prepare('SELECT T10CodEmpresa FROM T10EMPRESA WHERE T10CodEmpresa = ? FOR UPDATE');
    $st->execute([$empresa_id]);
    $st->fetchAll(PDO::FETCH_COLUMN);
}

// Mensaje si el mes o el día de una fecha está bloqueado en la contabilidad, o null
function periodo_bloqueado(PDO $bd, string $empresa_id, DateTimeImmutable $d): ?string
{
    bloquear_periodos_contables($bd, $empresa_id);
    $anio = $d->format('Y');
    $st = $bd->prepare('SELECT 1 FROM T118MESBLOQUEADO WHERE T118CodEmpresa = ? AND T118Agno = ? AND CAST(T118Mes AS UNSIGNED) = ? LIMIT 1 FOR UPDATE');
    $st->execute([$empresa_id, $anio, (int) $d->format('n')]);
    if ((int) $st->fetchColumn()) {
        return 'El mes se encuentra bloqueado en contabilidad.';
    }
    $st = $bd->prepare('SELECT 1 FROM T154BLOQUEAFECHA WHERE T154CodEmpresa = ? AND T154Agno = ? AND T154Fecha = ? LIMIT 1 FOR UPDATE');
    $st->execute([$empresa_id, $anio, $d->format('d/m/Y')]);
    if ((int) $st->fetchColumn()) {
        return 'El día se encuentra bloqueado en contabilidad.';
    }
    return null;
}

// Verificaciones que no escriben nada. Devuelve un mensaje, o null si la factura se puede guardar.
function factura_verificar(PDO $bd, array $v, array $cfg, ?callable $desbloquear = null): ?string
{
    $empresa_id = $v['empresa_id'];

    $bloqueo_mensaje = periodo_bloqueado($bd, $empresa_id, $v['d']);
    if ($bloqueo_mensaje !== null) {
        return $bloqueo_mensaje;
    }

    // Crédito: las facturas abiertas del cliente, solo en formas de pago a crédito
    if ($v['credito']) {
        $abrir_filtro = 'FROM T604FACTURA f JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago '
            . "WHERE f.T604CodEmpresa = ? AND f.T604CodTercero = ? AND f.T604Cancelado <> 'S' AND p.T616Cartera = 'S'";
        $balance_sql = '(' . num_sql('f.T604Total') . ' - ' . num_sql('f.T604ValorPagado') . ' - ' . devuelto_sql('f') . ')';
        if (($cfg['T10ValidarCupo'] ?? 'N') === 'S') {
            $st = $bd->prepare('SELECT ' . num_sql('T12Cupo') . ' FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
            $st->execute([$empresa_id, $v['nit']]);
            $credito_limite = (float) $st->fetchColumn();
            $st = $bd->prepare("SELECT COALESCE(SUM($balance_sql), 0) $abrir_filtro");
            $st->execute([$empresa_id, $v['nit']]);
            if ((float) $st->fetchColumn() + $v['total'] > $credito_limite) {
                return 'El crédito del cliente no alcanza para pagar la factura.';
            }
        }
        if (($cfg['T10ValidarTiempo'] ?? 'N') === 'S') {
            $st = $bd->prepare("SELECT COUNT(*) $abrir_filtro AND $balance_sql > 0 AND STR_TO_DATE(f.T604FechaVence, '%d/%m/%Y') < CURDATE()");
            $st->execute([$empresa_id, $v['nit']]);
            // La clave de un usuario permite facturar igual a un cliente con facturas vencidas
            if ((int) $st->fetchColumn() && !($desbloquear !== null && $desbloquear())) {
                return $desbloquear !== null && campo($v['clave_desbloqueo'] ?? '') !== ''
                    ? 'El cliente tiene facturas vencidas y la clave no es válida.'
                    : 'El cliente tiene facturas vencidas.';
            }
        }
    }

    // Costo y existencias, artículo por artículo
    $solicitado = [];
    foreach ($v['articulos'] as $i => $it) {
        $n = (string) ($i + 1);
        if (($cfg['T10ValidarCosto'] ?? 'N') === 'S' && $it['costo'] > 0
            && ($it['cantidad'] * $it['base'] - $it['desc']) / $it['cantidad'] < $it['costo']) {
            return str_replace('{n}', $n, 'El valor del ítem {n} es menor al costo.');
        }
        if ($it['tipo'] === '1' && ($cfg['T10FacturaNegativo'] ?? 'N') !== 'S') {
            $clave_stock = $it['codigo_articulo'] . '|' . $it['bodega'];
            $solicitado[$clave_stock] = ($solicitado[$clave_stock] ?? 0.0) + $it['cantidad'];
            $st = $bd->prepare('SELECT ' . num_sql('T637CantEntrada') . ' - ' . num_sql('T637CantSalida')
                . " FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE");
            $st->execute([$empresa_id, $it['codigo_articulo'], $it['bodega']]);
            if ((float) $st->fetchColumn() < $solicitado[$clave_stock]) {
                return str_replace('{n}', $n, 'No hay existencias suficientes para el ítem {n}.');
            }
        }
    }
    return null;
}

// Siguiente número del prefijo. Si el prefijo tiene rangos de resolución, el número debe caer dentro de uno vigente.
// Devuelve [número, aviso o null].
function factura_numero(PDO $bd, string $empresa_id, string $prefijo_documento, DateTimeImmutable $d): array
{
    $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T604NumFactura AS UNSIGNED)), 0) FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ?');
    $st->execute([$empresa_id, $prefijo_documento]);
    $siguiente_numero = (int) $st->fetchColumn() + 1;

    $st = $bd->prepare('SELECT T704FechaIni, T704FechaFin, T704NumeroIni, T704NumeroFin, T704Avisar FROM T704RANGOFACTURA WHERE T704CodEmpresa = ? AND T704CodPrefijo = ?');
    $st->execute([$empresa_id, $prefijo_documento]);
    $rangos = $st->fetchAll();
    if (!$rangos) {
        return [(string) $siguiente_numero, null];
    }
    foreach ($rangos as $r) {
        $ini = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $r['T704FechaIni']));
        $fecha_fin = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $r['T704FechaFin']));
        if ($ini === false || $fecha_fin === false || $d < $ini || $d > $fecha_fin) {
            continue;
        }
        $n = max($siguiente_numero, (int) $r['T704NumeroIni']);
        $hasta = (int) $r['T704NumeroFin'];
        if ($n > $hasta) {
            continue;
        }
        $restante = $hasta - $n;
        $aviso = $restante <= (int) trim((string) $r['T704Avisar'])
            ? str_replace('{n}', (string) $restante, 'Quedan {n} números en el rango del prefijo.')
            : null;
        return [(string) $n, $aviso];
    }
    throw new ErrorDocumento('No hay un rango de numeración vigente para el prefijo.');
}

// Documento contable de una venta. La fila de configuración se elige por el año, el grupo contable de
// el artículo y el prefijo. El número del documento es el número de la factura.
function contabilizar_venta(PDO $bd, array $v, string $num): void
{
    $empresa_id = $v['empresa_id'];
    $anio = $v['d']->format('Y');
    $centro = '00';
    $grupo = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $registro = $bd->prepare("SELECT * FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '0' AND T620TipoTransaccion = ? LIMIT 1");

    $creditos = [];   // cuenta => monto, en el orden en que aparecen
    $costos = [];     // [cuenta débito, cuenta crédito] => monto
    $documento_tipo = null;
    $debito_cuenta = null;
    foreach ($v['articulos'] as $i => $it) {
        $n = (string) ($i + 1);
        $grupo->execute([$empresa_id, $it['codigo_articulo']]);
        $g = $grupo->fetchColumn();
        if ($g === false) {
            throw new ErrorDocumento(str_replace('{n}', $n, 'El ítem {n} no tiene grupo contable.'));
        }
        $registro->execute([$empresa_id, $anio, $g, $v['prefijo_documento']]);
        $c = $registro->fetch();
        if (!$c) {
            throw new ErrorDocumento(str_replace('{n}', $n, 'No hay configuración contable para el prefijo y el grupo del ítem {n}.'));
        }
        $td = trim((string) $c['T620CodTipoDocContab']);
        if ($td === '' || ($documento_tipo !== null && $documento_tipo !== $td)) {
            throw new ErrorDocumento('Los ítems usan tipos de documento contable distintos.');
        }
        $documento_tipo = $td;

        // La tarifa de impuesto del artículo elige las cuentas de ingreso, impuesto y costo: tarifas 1 a 4 de la fila
        $idx = null;
        for ($k = 1; $k <= 4; $k++) {
            if (trim((string) $c["T620Cuenta$k"]) !== '' && abs((float) $c["T620PorcIVA$k"] - $it['tarifa']) < 0.01) {
                $idx = $k;
                break;
            }
        }
        if ($idx === null) {
            throw new ErrorDocumento(str_replace('{n}', $n, 'No hay cuenta contable para el IVA del ítem {n}.'));
        }
        $neto = $it['cantidad'] * $it['base'] - $it['desc'];
        $creditos[trim((string) $c["T620Cuenta$idx"])] = ($creditos[trim((string) $c["T620Cuenta$idx"])] ?? 0.0) + $neto;
        if ($it['iva'] > 0) {
            $cuenta_impuesto = trim((string) $c["T620CuentaImp$idx"]);
            if ($cuenta_impuesto === '') {
                throw new ErrorDocumento(str_replace('{n}', $n, 'No hay cuenta contable para el IVA del ítem {n}.'));
            }
            $creditos[$cuenta_impuesto] = ($creditos[$cuenta_impuesto] ?? 0.0) + $it['iva'];
        }
        $costo = $it['cantidad'] * $it['costo'];
        if ($costo > 0) {
            $sufijo = $idx === 1 ? '' : (string) ($idx - 1);
            $debito_costo_cuenta = trim((string) $c["T620CostoDeb$sufijo"]);
            $credito_costo_cuenta = trim((string) $c["T620CostoCred$sufijo"]);
            if ($debito_costo_cuenta === '' || $credito_costo_cuenta === '') {
                throw new ErrorDocumento(str_replace('{n}', $n, 'No hay cuenta de costo para el ítem {n}.'));
            }
            $costos[$debito_costo_cuenta . '|' . $credito_costo_cuenta] = ($costos[$debito_costo_cuenta . '|' . $credito_costo_cuenta] ?? 0.0) + $costo;
        }

        // La cuenta que recibe el pago: crédito, tarjeta o efectivo
        $col = $v['credito'] ? 'T620Credito' : ($v['pago'] === PAGO_BANCO ? 'T620Banco' : ($v['pago'] === PAGO_EFECTIVO ? 'T620Caja' : null));
        $acct = $col === null ? '' : trim((string) $c[$col]);
        if ($acct === '' || ($debito_cuenta !== null && $debito_cuenta !== $acct)) {
            throw new ErrorDocumento('La forma de pago no tiene una cuenta contable verificada.');
        }
        $debito_cuenta = $acct;
    }

    // Líneas. Cada monto se redondea a pesos enteros y el débito es la suma de los créditos, para que el documento cuadre.
    $lineas = [];
    $total = 0.0;
    foreach ($creditos as $acct => $valor) {
        $r = round($valor, 0);
        if ($r != 0) {
            $lineas[] = [$acct, 0.0, $r, '0'];
            $total += $r;
        }
    }
    foreach ($costos as $pair => $valor) {
        [$debito_costo_cuenta, $credito_costo_cuenta] = explode('|', $pair);
        $r = round($valor, 0);
        if ($r != 0) {
            $lineas[] = [$debito_costo_cuenta, $r, 0.0, ' '];
            $lineas[] = [$credito_costo_cuenta, 0.0, $r, ' '];
        }
    }
    if (!$lineas) {
        return;
    }
    $lineas[] = [$debito_cuenta, $total, 0.0, ' ', $num];

    $st = $bd->prepare('SELECT COUNT(*) FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?');
    $st->execute([$empresa_id, $anio, $documento_tipo, $num]);
    if ((int) $st->fetchColumn()) {
        throw new ErrorDocumento(str_replace('{n}', $num, 'Ya existe el documento contable {n}.'));
    }
    $bd->prepare(
        'INSERT INTO T104DOCUMENTO (T104CodEmpresa, T104Agno, T104CodTipoDoc, T104NumeroDoc, T104Fecha, T104Concepto, T104Anulado,
            T104Aplicacion, T104ValorTotal, T104NombreCheque, NumeroAnterior, NuevoNumero, T104Bloqueado)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$empresa_id, $anio, $documento_tipo, $num, $v['fecha'], ' ', 'N', 'FACTURACIO', ' ', ' ', '', '', 'N']);

    $ins = $bd->prepare(
        'INSERT INTO T106MOVIMIENTO (T106CodEmpresa, T106Agno, T106CodTipoDoc, T106NumeroDoc, T106CodCta, T106ConsecCta, T106Fecha,
            T106CodCentro, T106Nit, T106Referencia, T106Detalle, T106ValorDebito, T106ValorCredito, T106CodSubTipoDoc,
            T106SubNumeroDoc, T106FechaConciliado, Anterior, Nuevo)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($lineas as $k => $l) {
        $ins->execute([
            $empresa_id, $anio, $documento_tipo, $num, $l[0], (string) $k, $v['fecha'], $centro, $v['nit'], $l[3], ' ',
            num_heredado((float) $l[1], 0), num_heredado((float) $l[2], 0), $l[4] ?? ' ',
            isset($l[4]) ? 'SORI:SALE:' . $v['prefijo_documento'] : ' ', '01/01/1900', '', '',
        ]);
    }
}

// Suma la cantidad vendida a los totales de existencias de cada artículo de bodega
function inventario_salida(PDO $bd, string $empresa_id, array $articulos): void
{
    $sel = $bd->prepare("SELECT T637CantSalida, T637TotalSalida FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE");
    $upd = $bd->prepare('UPDATE T637TOTALES SET T637CantSalida = ?, T637TotalSalida = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?');
    $ins = $bd->prepare("INSERT INTO T637TOTALES (T637CodEmpresa, T637CodConcepto, T637CodCentro, T637CantEntrada, T637TotalEntrada, T637CantSalida, T637TotalSalida) VALUES (?, ?, ?, '0', '0', ?, ?)");
    foreach ($articulos as $it) {
        if ($it['tipo'] !== '1') {
            continue;
        }
        $cantidad = $it['cantidad'];
        $valor = $it['cantidad'] * $it['costo'];
        $sel->execute([$empresa_id, $it['codigo_articulo'], $it['bodega']]);
        $r = $sel->fetch();
        if ($r) {
            $upd->execute([
                num_heredado((float) $r['T637CantSalida'] + $cantidad, 4), num_heredado((float) $r['T637TotalSalida'] + $valor, 4), $empresa_id, $it['codigo_articulo'], $it['bodega'],
            ]);
        } else {
            $ins->execute([$empresa_id, $it['codigo_articulo'], $it['bodega'], num_heredado($cantidad, 4), num_heredado($valor, 4)]);
        }
    }
}

// Guarda una factura de venta: encabezado, artículos, totales de existencias, documento contable cuando la empresa contabiliza en línea, y línea de auditoría.
// Una sola transacción: si algo falla, no se guarda nada. Devuelve ['claves' => [...], 'aviso' => texto|null] o ['error' => mensaje].
function factura_guardar(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $usuario_sori = $digitado_por;
    $digitado_por = substr($digitado_por, 0, 20);
    $v = documento_validate($bd, $entrada, $empresa_id);
    if (isset($v['error'])) {
        return $v;
    }
    $clave_desbloqueo = campo($entrada['clave_desbloqueo'] ?? '');
    $v['clave_desbloqueo'] = $clave_desbloqueo;
    $st = $bd->prepare('SELECT T10ValidarCupo, T10FacturaNegativo, T10ValidarCosto, T10ValidarTiempo, T10ContabilidadBloque FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$empresa_id]);
    $cfg = $st->fetch() ?: [];

    $bloqueo = numero_bloquear($bd, 'fac', $empresa_id, $v['prefijo_documento']);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        // Las verificaciones corren dentro del bloqueo y la transacción, así que las existencias y el crédito se leen cuando se usan
        $bd->beginTransaction();
        $error = factura_verificar($bd, $v, $cfg, static fn(): bool => clave_usuario_valida($usuario_sori, $clave_desbloqueo));
        if ($error !== null) {
            $bd->rollBack();
            return ['error' => $error];
        }
        [$num, $aviso] = factura_numero($bd, $empresa_id, $v['prefijo_documento'], $v['d']);
        $total = num_heredado($v['total'], 0);
        $credito = $v['credito'];

        $encabezado_fila = [
            'T604CodEmpresa' => $empresa_id, 'T604Prefijo' => $v['prefijo_documento'], 'T604NumFactura' => $num, 'T604Fecha' => $v['fecha'],
            'T604CodTercero' => $v['nit'], 'T604Total' => $total, 'T604TotalIVA' => num_heredado($v['total_iva'], 2),
            'T604TotalDescuento' => num_heredado($v['total_descuento'], 2), 'T604CodFormaPago' => $v['pago'],
            'T604Detalle' => $v['detalle'] === '' ? ' ' : $v['detalle'], 'T604Cancelado' => 'N', 'T604FechaIni' => ' ',
            'T604HoraIni' => date('H:i'), 'T604FechaFin' => ' ', 'T604HoraFin' => ' ', 'T604TiempoFactura' => ' ', 'T604Piso' => ' ',
            'T604Area' => ' ', 'T604Habitacion' => ' ', 'T604FechaVence' => $v['vencimiento'],
            'T604Vendedor' => $v['vendedor'] === '' ? ' ' : $v['vendedor'], 'T604Digita' => $digitado_por, 'T604PorcRetencion' => '0',
            'T604Retencion' => '0', 'T604Impresa' => 'N', 'T604PorcReteIVA' => '0', 'T604ReteIVA' => '0', 'T604PorcReteICA' => '0',
            'T604ReteICA' => '0', 'T604PorcAUIAdmon' => '0', 'T604AUIAdmon' => '0', 'T604PorcAUIImprevisto' => '0',
            'T604AUIImprevisto' => '0', 'T604PorcAUIUtilidad' => '0', 'T604AUIUtilidad' => '0', 'T604PorcAUIIVA' => '0',
            'T604AUIIVA' => '0', 'T604ValorPagado' => '0', 'T604DetalleLargo' => ' ', 'T604PorcOtrosDesc' => '0',
            'T604OtroDescuento' => '0', 'T604CodFormaPago2' => ' ', 'T604TotalFormaPago1' => $total, 'T604TotalFormaPago2' => '0',
            'T604OtroTercero' => ' ', 'T604NomOtroTercero' => ' ', 'T604ObservaOtroTercero' => ' ', 'T604NumAbono1' => '0',
            'T604NumAbono2' => '0', 'T604CUFE' => ' ', 'T604DesComercial' => '0', 'T604Placa' => ' ', 'T604Moneda' => 'COP',
            'T604CodFormaPagoFE' => $credito ? '1' : '0', 'T604MedioPagoFE' => '10',
        ];
        $bd->prepare('INSERT INTO T604FACTURA (' . implode(', ', array_keys($encabezado_fila)) . ') VALUES (' . implode(', ', array_fill(0, count($encabezado_fila), '?')) . ')')
            ->execute(array_values($encabezado_fila));

        foreach ($v['articulos'] as $i => $it) {
            $linea_fila = [
                'T605CodEmpresa' => $empresa_id, 'T605Prefijo' => $v['prefijo_documento'], 'T605NumFactura' => $num, 'T605Consecutivo' => (string) ($i + 1),
                'T605Cantidad' => num_heredado($it['cantidad'], 2), 'T605CodConcepto' => $it['codigo_articulo'], 'T605Valor' => num_heredado($it['base'], 4),
                'T605ValorIVA' => num_heredado($it['iva'], 2), 'T605SubCodConcepto' => ' ', 'T605Descuento' => num_heredado($it['desc'], 2),
                'T605CodCentro' => $it['bodega'], 'T605Digita' => $digitado_por, 'T605PorcIVA' => num_heredado($it['tarifa'], 2),
                'T605ValorCosto' => num_heredado($it['costo'], 4), 'T605ValorPagado' => '0', 'T605Observacion' => ' ',
                'T605Fecha' => ' ', 'T605Tercero' => ' ', 'T605FechaVence' => '01/01/1900', 'T605Lote' => ' ', 'T605PorcIVA2' => '0',
                'T605ValorIVA2' => '0', 'T605BaseImpAdic' => '0', 'T605ImpuestoAdic' => '-1', 'T605PorcImpAdic' => '0',
                'T605ValorImpAdic' => '0', 'T605TerceroAdic' => ' ',
            ];
            $bd->prepare('INSERT INTO T605FACTURADETALLE (' . implode(', ', array_keys($linea_fila)) . ') VALUES (' . implode(', ', array_fill(0, count($linea_fila), '?')) . ')')
                ->execute(array_values($linea_fila));
        }

        inventario_salida($bd, $empresa_id, $v['articulos']);
        // 'S' significa que la empresa contabiliza en un proceso por lotes del programa anterior; cualquier otro valor contabiliza con cada factura
        if (($cfg['T10ContabilidadBloque'] ?? 'N') !== 'S') {
            contabilizar_venta($bd, $v, $num);
        }
        auditoria($bd, $digitado_por, 'FACTURA ' . $v['prefijo_documento'] . '-' . $num);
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
        error_log('sori: factura no guardada: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar la factura.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $v['prefijo_documento'], 'k2' => $num], 'aviso' => $aviso];
}

// Devuelve a los totales de existencias lo que sacó una factura. El costo es el guardado en la línea.
function inventario_restituir(PDO $bd, string $empresa_id, array $lineas): void
{
    $sel = $bd->prepare('SELECT T637CantSalida, T637TotalSalida FROM T637TOTALES WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ? FOR UPDATE');
    $upd = $bd->prepare('UPDATE T637TOTALES SET T637CantSalida = ?, T637TotalSalida = ? WHERE T637CodEmpresa = ? AND T637CodConcepto = ? AND T637CodCentro = ?');
    foreach ($lineas as $l) {
        if (trim((string) $l['tipo']) !== '1') {
            continue;
        }
        $cantidad = (float) $l['cantidad'];
        $sel->execute([$empresa_id, $l['codigo_articulo'], $l['bodega']]);
        $r = $sel->fetch();
        if (!$r) {
            continue;
        }
        $upd->execute([
            num_heredado(max(0.0, (float) $r['T637CantSalida'] - $cantidad), 4),
            num_heredado(max(0.0, (float) $r['T637TotalSalida'] - $cantidad * (float) $l['costo']), 4),
            $empresa_id, $l['codigo_articulo'], $l['bodega'],
        ]);
    }
}

// Anula una factura de venta, como el programa anterior: la factura conserva sus líneas y su total,
// marcada como anulada; las existencias se devuelven y el documento contable de la venta se elimina.
// No se permite si la factura se envió electrónicamente, tiene abonos, o su mes o día está bloqueado.
// Devuelve ['claves' => [...], 'aviso' => texto] o ['error' => mensaje].
function factura_anular(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $prefijo_documento = campo($entrada['k1'] ?? '');
    $num = campo($entrada['k2'] ?? '');
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT T604Fecha, T604Cancelado, T604CUFE, T604ValorPagado, T604CodTercero FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? FOR UPDATE');
        $st->execute([$empresa_id, $prefijo_documento, $num]);
        $f = $st->fetch();
        if (!$f) {
            $bd->rollBack();
            return ['error' => 'Factura no encontrada.'];
        }
        if ($f['T604Cancelado'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La factura ya está anulada.'];
        }
        if (trim((string) $f['T604CUFE']) !== '') {
            $bd->rollBack();
            return ['error' => 'Una factura electrónica enviada no se anula: se corrige con una nota crédito.'];
        }
        $st = $bd->prepare('SELECT COUNT(*) FROM T626ABONO WHERE T626CodEmpresa = ? AND T626Prefijo = ? AND T626NumFactura = ?');
        $st->execute([$empresa_id, $prefijo_documento, $num]);
        if ((int) $st->fetchColumn() || (float) trim((string) $f['T604ValorPagado']) > 0) {
            $bd->rollBack();
            return ['error' => 'La factura tiene abonos y no se puede anular.'];
        }
        $st = $bd->prepare("SELECT COUNT(*) FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = '6' AND T611Anular <> 'S' AND T611Prefijo = ? AND T611NumFactura = ?");
        $st->execute([$empresa_id, $prefijo_documento, $num]);
        if ((int) $st->fetchColumn()) {
            $bd->rollBack();
            return ['error' => 'La factura tiene devoluciones y no se puede anular.'];
        }
        $d = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $f['T604Fecha']));
        if ($d === false) {
            $bd->rollBack();
            return ['error' => 'La factura tiene una fecha no válida.'];
        }
        $bloqueo_mensaje = periodo_bloqueado($bd, $empresa_id, $d);
        if ($bloqueo_mensaje !== null) {
            $bd->rollBack();
            return ['error' => $bloqueo_mensaje];
        }

        // Existencias: las líneas de la factura, con el costo guardado en cada una
        $st = $bd->prepare(
            'SELECT d.T605CodConcepto AS codigo_articulo, d.T605Cantidad AS cantidad, d.T605ValorCosto AS costo, TRIM(d.T605CodCentro) AS bodega,
                    (SELECT c.T603Tipo FROM T603CONCEPTO c WHERE c.T603CodEmpresa = d.T605CodEmpresa AND c.T603Codigo = d.T605CodConcepto LIMIT 1) AS tipo
             FROM T605FACTURADETALLE d WHERE d.T605CodEmpresa = ? AND d.T605Prefijo = ? AND d.T605NumFactura = ?'
        );
        $st->execute([$empresa_id, $prefijo_documento, $num]);
        inventario_restituir($bd, $empresa_id, $st->fetchAll());

        $anio = $d->format('Y');
        $st = $bd->prepare(
            "SELECT DISTINCT m.T106CodTipoDoc, m.T106SubNumeroDoc,
                    EXISTS (
                        SELECT 1 FROM T620CONCEPTOCONTAB c
                        WHERE c.T620CodEmpresa = m.T106CodEmpresa AND c.T620Agno = m.T106Agno
                          AND c.T620CodProceso = '0' AND c.T620TipoTransaccion = ?
                          AND c.T620CodTipoDocContab = m.T106CodTipoDoc
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM T620CONCEPTOCONTAB c
                        WHERE c.T620CodEmpresa = m.T106CodEmpresa AND c.T620Agno = m.T106Agno
                          AND c.T620CodTipoDocContab = m.T106CodTipoDoc AND c.T620CodProceso <> '0'
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM T604FACTURA f
                        JOIN T620CONCEPTOCONTAB c ON c.T620CodEmpresa = f.T604CodEmpresa
                          AND c.T620Agno = m.T106Agno AND c.T620CodProceso = '0'
                          AND c.T620TipoTransaccion = f.T604Prefijo AND c.T620CodTipoDocContab = m.T106CodTipoDoc
                        WHERE f.T604CodEmpresa = m.T106CodEmpresa AND f.T604NumFactura = m.T106NumeroDoc
                          AND f.T604Fecha = m.T106Fecha AND f.T604CodTercero = m.T106Nit AND f.T604Prefijo <> ?
                    ) AS configurado
             FROM T106MOVIMIENTO m
             JOIN T104DOCUMENTO h ON h.T104CodEmpresa = m.T106CodEmpresa AND h.T104Agno = m.T106Agno
                  AND h.T104CodTipoDoc = m.T106CodTipoDoc AND h.T104NumeroDoc = m.T106NumeroDoc
             WHERE m.T106CodEmpresa = ? AND m.T106Agno = ? AND m.T106NumeroDoc = ? AND m.T106CodSubTipoDoc = ?
                  AND m.T106Fecha = ? AND (m.T106SubNumeroDoc LIKE 'SORI:SALE:%' OR m.T106Nit = ?)
                  AND h.T104Aplicacion = 'FACTURACIO'"
        );
        $st->execute([$prefijo_documento, $prefijo_documento, $empresa_id, $anio, $num, $num, $d->format('d/m/Y'), $f['T604CodTercero']]);
        $contabilizado = [];
        $heredado = [];
        $tiene_heredado = false;
        $origen = 'SORI:SALE:' . $prefijo_documento;
        foreach ($st->fetchAll() as $asiento) {
            $marcador = trim((string) $asiento['T106SubNumeroDoc']);
            $tipo = $asiento['T106CodTipoDoc'];
            if (str_starts_with($marcador, 'SORI:SALE:') || str_starts_with($marcador, 'SORI:BUY:')) {
                if ($marcador === $origen) {
                    $contabilizado[$tipo] = $tipo;
                }
                continue;
            }
            $tiene_heredado = true;
            if ((int) $asiento['configurado']) {
                $heredado[$tipo] = $tipo;
            }
        }
        $coincidencias = $contabilizado ?: $heredado;
        if (count($coincidencias) > 1 || (!$coincidencias && $tiene_heredado)) {
            throw new ErrorDocumento('No se pudo identificar el asiento de la factura. La factura sigue activa.');
        }
        if ($coincidencias) {
            $clave = [$empresa_id, $anio, reset($coincidencias), $num];
            $bd->prepare('DELETE FROM T106MOVIMIENTO WHERE T106CodEmpresa = ? AND T106Agno = ? AND T106CodTipoDoc = ? AND T106NumeroDoc = ?')->execute($clave);
            $bd->prepare('DELETE FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?')->execute($clave);
        }

        $bd->prepare("UPDATE T604FACTURA SET T604Cancelado = 'S' WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?")
            ->execute([$empresa_id, $prefijo_documento, $num]);
        auditoria($bd, $digitado_por, 'ANULACION FACTURA ' . $prefijo_documento . '-' . $num, '3');
        $bd->commit();
    } catch (ErrorDocumento $ex) {
        $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: factura no anulada: ' . $ex->getMessage());
        return ['error' => 'No se pudo anular la factura.'];
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $prefijo_documento, 'k2' => $num], 'aviso' => 'La factura quedó anulada.'];
}
