<?php
// SORI escribe: un abono recibido en una factura a crédito. Sigue el programa anterior, comprobado con datos reales:
// el valor pagado de la factura crece con el abono, el número del abono es el siguiente de su prefijo de pago y,
// cuando la empresa contabiliza en línea y el prefijo tiene configuración, el documento contable lleva el número del abono.
// FILE: aplicacion/abono.php
declare(strict_types=1);

// La factura a la que iría un abono, con lo pagado y lo que queda. Null si no existe.
function factura_for_abono(PDO $bd, string $empresa_id, string $prefijo_documento, string $num): ?array
{
    $st = $bd->prepare(
        'SELECT f.T604Prefijo AS prefijo, f.T604NumFactura AS numero, f.T604Fecha AS fecha, f.T604FechaVence AS vencimiento,
                f.T604Total AS total, f.T604ValorPagado AS pagado, f.T604Cancelado AS anulado_flag, f.T604CodTercero AS tercero,
                p.T616Cartera AS credito, p.T616Nombre AS pago, ' . tercero_nombre('t') . ' AS nombre
         FROM T604FACTURA f
         LEFT JOIN T616TIPOFORMAPAGO p ON p.T616Codigo = f.T604CodFormaPago
         LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
         WHERE f.T604CodEmpresa = ? AND f.T604Prefijo = ? AND f.T604NumFactura = ?'
    );
    $st->execute([$empresa_id, $prefijo_documento, $num]);
    $f = $st->fetch();
    if (!$f) {
        return null;
    }
    $st = $bd->prepare("SELECT COALESCE(SUM(" . num_sql('T611ValorTtFactura') . "), 0) FROM T611DOCUMENTO
        WHERE T611CodEmpresa = ? AND T611TipoTransaccion = '6' AND T611Anular <> 'S' AND T611Prefijo = ? AND T611NumFactura = ?");
    $st->execute([$empresa_id, $prefijo_documento, $num]);
    $f['devuelto'] = (float) $st->fetchColumn();
    $f['balance'] = (float) $f['total'] - (float) trim((string) $f['pagado']) - $f['devuelto'];
    return $f;
}

// Opciones de la forma de pago
function abono_opciones(PDO $bd): array
{
    return [
        'accounts' => $bd->query("SELECT T627Codigo AS codigo, T627Nombre AS nombre FROM T627BANCO WHERE T627Activo = 'S' ORDER BY T627Nombre")->fetchAll(),
        'prefijos' => $bd->query('SELECT T629Codigo AS codigo, T629Nombre AS nombre FROM T629PREFIJO ORDER BY CAST(T629Codigo AS UNSIGNED)')->fetchAll(),
        'ultimo_prefijo' => (string) $bd->query('SELECT T626PrefijoAbono FROM T626ABONO ORDER BY CAST(T626NumAbono AS UNSIGNED) DESC LIMIT 1')->fetchColumn(),
    ];
}

// El documento contable de un abono: crédito a la cuenta por cobrar, débito a caja o banco.
// La fila de configuración se elige por año, grupo contable de la factura y prefijo de pago (proceso 4).
// Devuelve un aviso cuando el prefijo no tiene configuración; el abono se guarda sin documento, como hace el programa anterior.
function contabilizar_abono(PDO $bd, string $empresa_id, string $nit, array $f, string $num, string $abono_prefijo, string $cuenta, DateTimeImmutable $d, float $valor): ?string
{
    $anio = $d->format('Y');
    $st = $bd->prepare(
        'SELECT g.T623CodGrupo FROM T605FACTURADETALLE l JOIN T623CONCEPTOxGRUPO g ON g.T623CodEmpresa = l.T605CodEmpresa AND g.T623CodConcepto = l.T605CodConcepto
         WHERE l.T605CodEmpresa = ? AND l.T605Prefijo = ? AND l.T605NumFactura = ? ORDER BY l.T605Consecutivo LIMIT 1'
    );
    $st->execute([$empresa_id, $f['prefijo'], $f['numero']]);
    $grupo = $st->fetchColumn();
    $st = $bd->prepare("SELECT T620CodTipoDocContab, T620Caja, T620Banco, T620Cuenta1 FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '4' AND T620TipoTransaccion = ? LIMIT 1");
    $st->execute([$empresa_id, $anio, $grupo === false ? '1' : $grupo, $abono_prefijo]);
    $c = $st->fetch();
    if (!$c || trim((string) $c['T620CodTipoDocContab']) === '' || trim((string) $c['T620Cuenta1']) === '') {
        return 'El abono se guardó sin asiento: el prefijo de abono no tiene configuración contable.';
    }
    $tipo = trim((string) $c['T620CodTipoDocContab']);
    // Pagado en la cuenta de caja: efectivo. Cualquier otra cuenta: la cuenta del banco de la configuración.
    $debito_cuenta = $cuenta === trim((string) $c['T620Caja']) ? trim((string) $c['T620Caja']) : trim((string) $c['T620Banco']);
    if ($debito_cuenta === '') {
        throw new ErrorDocumento('El abono no tiene una cuenta contable de caja o banco configurada.');
    }
    $st = $bd->prepare('SELECT COUNT(*) FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ?');
    $st->execute([$empresa_id, $anio, $tipo, $num]);
    if ((int) $st->fetchColumn()) {
        throw new ErrorDocumento(str_replace('{n}', $num, 'Ya existe el documento contable {n}.'));
    }
    $fecha = $d->format('d/m/Y');
    $bd->prepare(
        'INSERT INTO T104DOCUMENTO (T104CodEmpresa, T104Agno, T104CodTipoDoc, T104NumeroDoc, T104Fecha, T104Concepto, T104Anulado,
            T104Aplicacion, T104ValorTotal, T104NombreCheque, NumeroAnterior, NuevoNumero, T104Bloqueado)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$empresa_id, $anio, $tipo, $num, $fecha, ' ', 'N', 'FACTURACIO', ' ', ' ', '', '', 'N']);
    $ins = $bd->prepare(
        'INSERT INTO T106MOVIMIENTO (T106CodEmpresa, T106Agno, T106CodTipoDoc, T106NumeroDoc, T106CodCta, T106ConsecCta, T106Fecha,
            T106CodCentro, T106Nit, T106Referencia, T106Detalle, T106ValorDebito, T106ValorCredito, T106CodSubTipoDoc,
            T106SubNumeroDoc, T106FechaConciliado, Anterior, Nuevo)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $v = num_heredado($valor, 0);
    $ins->execute([$empresa_id, $anio, $tipo, $num, trim((string) $c['T620Cuenta1']), '0', $fecha, '00', $nit, '0', ' ', '0', $v, $f['numero'], ' ', '01/01/1900', '', '']);
    $ins->execute([$empresa_id, $anio, $tipo, $num, $debito_cuenta, '1', $fecha, '00', $nit, ' ', ' ', $v, '0', ' ', ' ', '01/01/1900', '', '']);
    return null;
}

// Guarda un abono en una factura a crédito. Una sola transacción: si algo falla, no se guarda nada.
// Devuelve ['claves' => [...], 'aviso' => texto|null] o ['error' => mensaje].
function abono_guardar(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $prefijo_documento = campo($entrada['prefijo'] ?? '');
    $factura_num = campo($entrada['numero'] ?? '');
    $abono_prefijo = campo($entrada['abono_prefijo'] ?? '');
    $cuenta = campo($entrada['cuenta'] ?? '');
    $observacion_texto = campo($entrada['observacion'] ?? '');

    $st = $bd->prepare('SELECT COUNT(*) FROM T629PREFIJO WHERE T629Codigo = ?');
    $st->execute([$abono_prefijo]);
    if ($abono_prefijo === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Prefijo no válido.'];
    }
    $st = $bd->prepare("SELECT COUNT(*) FROM T627BANCO WHERE T627Codigo = ? AND T627Activo = 'S'");
    $st->execute([$cuenta]);
    if ($cuenta === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Cuenta de pago no válida.'];
    }
    if (largo_texto($observacion_texto) > 255) {
        return ['error' => 'La observación es muy larga.'];
    }
    $fecha = campo($entrada['fecha'] ?? '');
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $fecha);
    if ($d === false || $d->format('d/m/Y') !== $fecha) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    $valor = decimal_positivo(campo($entrada['valor'] ?? ''));
    if ($valor === null || ($valor = round($valor, 2)) <= 0) {
        return ['error' => 'Valor no válido.'];
    }

    $st = $bd->prepare('SELECT T10ContabilidadAbono FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$empresa_id]);
    $en_linea = ($st->fetchColumn() ?: 'N') !== 'S';

    $bloqueo = numero_bloquear($bd, 'abo', $empresa_id, $abono_prefijo);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        // La factura se lee con bloqueo, para que dos abonos no quepan ambos en el mismo saldo
        $st = $bd->prepare('SELECT T604NumFactura FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ? FOR UPDATE');
        $st->execute([$empresa_id, $prefijo_documento, $factura_num]);
        $f = $st->fetchColumn() === false ? null : factura_for_abono($bd, $empresa_id, $prefijo_documento, $factura_num);
        if ($f === null) {
            $bd->rollBack();
            return ['error' => 'Factura no encontrada.'];
        }
        if ($f['anulado_flag'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La factura está anulada.'];
        }
        if ($f['credito'] !== 'S') {
            $bd->rollBack();
            return ['error' => 'La factura no es de crédito: no recibe abonos.'];
        }
        $documento_fecha = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $f['fecha']));
        if ($documento_fecha !== false && $d < $documento_fecha) {
            $bd->rollBack();
            return ['error' => 'La fecha del abono es anterior a la de la factura.'];
        }
        if (round($valor, 2) > round($f['balance'], 2)) {
            $bd->rollBack();
            return ['error' => 'El abono supera el saldo de la factura.'];
        }
        $bloqueo_mensaje = periodo_bloqueado($bd, $empresa_id, $d);
        if ($bloqueo_mensaje !== null) {
            $bd->rollBack();
            return ['error' => $bloqueo_mensaje];
        }

        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T626NumAbono AS UNSIGNED)), 0) + 1 FROM T626ABONO WHERE T626CodEmpresa = ? AND T626PrefijoAbono = ?');
        $st->execute([$empresa_id, $abono_prefijo]);
        $num = (string) $st->fetchColumn();

        // Días de mora si es positivo, días de anticipo si es negativo: fecha del pago menos el vencimiento de la factura
        $vencimiento_fecha = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $f['vencimiento']));
        $dias = $vencimiento_fecha === false ? 0 : (int) round(($d->getTimestamp() - $vencimiento_fecha->getTimestamp()) / 86400);
        $fila = [
            'T626CodEmpresa' => $empresa_id, 'T626NumAbono' => $num, 'T626Prefijo' => $prefijo_documento, 'T626NumFactura' => $factura_num,
            'T626Fecha' => $fecha, 'T626Valor' => num_heredado($valor, 2), 'T626CodBanco' => $cuenta, 'T626NumDoc' => ' ',
            'T626CodTercero' => $f['tercero'], 'T626Observacion' => $observacion_texto === '' ? ' ' : $observacion_texto, 'T626TotalDescuentos' => '0',
            'T626AgnoFactura' => $documento_fecha === false ? ' ' : $documento_fecha->format('Y'), 'T626ValorDeudaAnt' => num_heredado((float) $f['total'], 2),
            'T626ValorPagadoAnt' => num_heredado((float) trim((string) $f['pagado']), 2), 'T626ValorSaloAnt' => num_heredado($f['balance'], 2),
            'T626Digita' => $digitado_por, 'T626FechaVence' => (string) $dias,
            'T626Vendedor' => ' ', 'T626FormaPago' => substr(trim((string) $f['pago']), 0, 30), 'T626Retencion' => '0', 'T626Multa' => '0',
            'T626TipoAbono' => '0', 'T626Folio' => ' ', 'T626RetencionICA' => '0', 'T626RetencionIVA' => '0', 'T626PrefijoAbono' => $abono_prefijo,
            'T626Cobrador' => ' ', 'T626Hora' => date('H:i'), 'T626RetencionOtro' => '0', 'T626PorcRetencion' => '0', 'T626Referencia' => ' ',
        ];
        $bd->prepare('INSERT INTO T626ABONO (' . implode(', ', array_keys($fila)) . ') VALUES (' . implode(', ', array_fill(0, count($fila), '?')) . ')')
            ->execute(array_values($fila));
        $bd->prepare('UPDATE T604FACTURA SET T604ValorPagado = ? WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?')
            ->execute([num_heredado((float) trim((string) $f['pagado']) + $valor, 2), $empresa_id, $prefijo_documento, $factura_num]);

        $aviso = $en_linea ? contabilizar_abono($bd, $empresa_id, $f['tercero'], $f, $num, $abono_prefijo, $cuenta, $d, $valor) : null;
        auditoria($bd, $digitado_por, 'ABONO ' . $abono_prefijo . '-' . $num . ' FACTURA ' . $prefijo_documento . '-' . $factura_num);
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
        error_log('sori: abono no guardado: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar el abono.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $num, 'k2' => $prefijo_documento, 'k3' => $factura_num, 'k4' => $abono_prefijo], 'aviso' => $aviso];
}
