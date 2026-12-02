<?php
// SORI escribe: un pago hecho a un proveedor en una compra a crédito. Sigue el programa anterior, comprobado con datos reales:
// el pago es una fila de T628 que apunta a la compra por su tipo y número, se numera dentro de su prefijo de pago
// (el tipo de la compra), guarda la deuda, lo pagado y el saldo anterior y, cuando la empresa contabiliza en línea,
// el documento contable debita la cuenta del proveedor y acredita la cuenta del banco.
// FILE: aplicacion/pago_proveedor.php
declare(strict_types=1);

// Lo que se debe de una compra: total menos retenciones, menos pagos, menos las devoluciones al proveedor (también menos sus retenciones)
function compra_balance(PDO $bd, string $empresa_id, array $compra): array
{
    $deuda = (float) $compra['total'] - (float) trim((string) $compra['retencion_renta']) - (float) trim((string) $compra['retencion_iva']) - (float) trim((string) $compra['retencion_ica']);
    $st = $bd->prepare(
        "SELECT COALESCE(SUM(" . num_sql('T628Valor') . ' + ' . num_sql('T628TotalDescuentos') . "), 0) FROM T628ABONOCOMPRA
         WHERE T628CodEmpresa = ? AND T628TipoTransaccion = ? AND T628NumEntrada = ? AND T628AgnoFactura = ? AND T628TipoAbono = '0'"
    );
    $st->execute([$empresa_id, $compra['tipo'], $compra['numero'], $compra['documento_anio']]);
    $pagado = (float) $st->fetchColumn();
    $st = $bd->prepare(
        "SELECT COALESCE(SUM(" . num_sql('T611ValorTtFactura') . ' - ' . num_sql('T611ValorReteRenta') . ' - ' . num_sql('T611ValorReteIVA') . ' - ' . num_sql('T611ValorReteICA') . "), 0)
         FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611TipoTransaccion = '3' AND T611Anular <> 'S' AND T611Prefijo = ? AND T611NumFactura = ?"
    );
    $st->execute([$empresa_id, $compra['tipo'], $compra['numero']]);
    $devuelto = (float) $st->fetchColumn();
    return ['deuda' => $deuda, 'pagado' => $pagado, 'devuelto' => $devuelto, 'balance' => $deuda - $pagado - $devuelto];
}

// El documento contable de un pago: débito a la cuenta del proveedor, crédito a la cuenta del banco de la configuración.
// La fila se elige por año, grupo contable del primer artículo y prefijo de pago, que es el tipo de compra (proceso 3).
// Devuelve un aviso cuando no hay configuración; el pago se guarda sin documento, como hace el programa anterior.
function contabilizar_pago_proveedor(PDO $bd, string $empresa_id, array $compra, string $num, string $cuenta, DateTimeImmutable $d, float $valor): ?string
{
    $anio = $d->format('Y');
    $st = $bd->prepare(
        'SELECT g.T623CodGrupo FROM T612MOVIMIENTO l JOIN T623CONCEPTOxGRUPO g ON g.T623CodEmpresa = l.T612CodEmpresa AND g.T623CodConcepto = l.T612CodArticulo
         WHERE l.T612CodEmpresa = ? AND l.T612Agno = ? AND l.T612TipoTransaccion = ? AND l.T612NumeroDoc = ? ORDER BY CAST(l.T612Consecutivo AS UNSIGNED) LIMIT 1'
    );
    $st->execute([$empresa_id, $compra['documento_anio'], $compra['tipo'], $compra['numero']]);
    $grupo = $st->fetchColumn();
    $st = $bd->prepare("SELECT T620CodTipoDocContab, T620Caja, T620Banco, T620Cuenta1 FROM T620CONCEPTOCONTAB WHERE T620CodEmpresa = ? AND T620Agno = ? AND T620CodGrupo = ? AND T620CodProceso = '3' AND T620TipoTransaccion = ? LIMIT 1");
    $st->execute([$empresa_id, $anio, $grupo === false ? '1' : $grupo, $compra['tipo']]);
    $c = $st->fetch();
    if (!$c || trim((string) $c['T620CodTipoDocContab']) === '' || trim((string) $c['T620Cuenta1']) === '') {
        return 'El pago se guardó sin asiento: no hay configuración contable para los pagos a proveedores.';
    }
    $tipo = trim((string) $c['T620CodTipoDocContab']);
    // Pagado desde la cuenta de caja: efectivo. Cualquier otra cuenta: la cuenta del banco de la configuración.
    $credito_cuenta = $cuenta === trim((string) $c['T620Caja']) ? trim((string) $c['T620Caja']) : trim((string) $c['T620Banco']);
    if ($credito_cuenta === '') {
        throw new ErrorDocumento('El pago no tiene una cuenta contable de caja o banco configurada.');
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
    $ins->execute([$empresa_id, $anio, $tipo, $num, trim((string) $c['T620Cuenta1']), '0', $fecha, '00', $compra['proveedor'], '0', ' ', $v, '0', $compra['numero'], ' ', '01/01/1900', '', '']);
    $ins->execute([$empresa_id, $anio, $tipo, $num, $credito_cuenta, '1', $fecha, '00', $compra['proveedor'], ' ', ' ', '0', $v, ' ', ' ', '01/01/1900', '', '']);
    return null;
}

// Guarda un pago en una compra a crédito. Una sola transacción: si algo falla, no se guarda nada.
// Devuelve ['claves' => [...], 'aviso' => texto|null] o ['error' => mensaje].
function pago_proveedor_guardar(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $compra_tipo = campo($entrada['tipo'] ?? '');
    $compra_numero = campo($entrada['numero'] ?? '');
    $compra_anio = campo($entrada['anio'] ?? '');
    if (!preg_match('/^[0-9]{4}$/D', $compra_anio)) {
        return ['error' => 'Compra no encontrada.'];
    }
    $cuenta = campo($entrada['cuenta'] ?? '');
    $documento = campo($entrada['documento'] ?? '');
    $observacion_texto = campo($entrada['observacion'] ?? '');

    $st = $bd->prepare("SELECT COUNT(*) FROM T627BANCO WHERE T627Codigo = ? AND T627Activo = 'S'");
    $st->execute([$cuenta]);
    if ($cuenta === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Cuenta de pago no válida.'];
    }
    if (largo_texto($observacion_texto) > 255) {
        return ['error' => 'La observación es muy larga.'];
    }
    if (largo_texto($documento) > 5) {
        return ['error' => 'El número de documento es muy largo.'];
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

    $bloqueo = numero_bloquear($bd, 'pagoc', $empresa_id, $compra_tipo);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $compra = compra_documento($bd, $empresa_id, $compra_tipo, $compra_numero, $compra_anio);
        if ($compra === null) {
            $bd->rollBack();
            return ['error' => 'Compra no encontrada.'];
        }
        // La compra se bloquea, para que dos pagos no quepan ambos en el mismo saldo
        $st = $bd->prepare('SELECT 1 FROM T611DOCUMENTO WHERE T611CodEmpresa = ? AND T611Agno = ? AND T611TipoTransaccion = ? AND T611NumeroDoc = ? FOR UPDATE');
        $st->execute([$empresa_id, $compra['documento_anio'], $compra['tipo'], $compra['numero']]);
        if ($compra['anulado'] === 'S') {
            $bd->rollBack();
            return ['error' => 'La compra está anulada.'];
        }
        if ($compra['credito'] !== 'S') {
            $bd->rollBack();
            return ['error' => 'La compra no es a crédito: no recibe pagos.'];
        }
        $documento_fecha = DateTimeImmutable::createFromFormat('!d/m/Y', trim((string) $compra['fecha']));
        if ($documento_fecha !== false && $d < $documento_fecha) {
            $bd->rollBack();
            return ['error' => 'La fecha del pago es anterior a la de la compra.'];
        }
        $s = compra_balance($bd, $empresa_id, $compra);
        if (round($valor, 2) > round($s['balance'], 2)) {
            $bd->rollBack();
            return ['error' => 'El pago supera el saldo de la compra.'];
        }
        $bloqueo_mensaje = periodo_bloqueado($bd, $empresa_id, $d);
        if ($bloqueo_mensaje !== null) {
            $bd->rollBack();
            return ['error' => $bloqueo_mensaje];
        }

        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T628NumAbono AS UNSIGNED)), 0) + 1 FROM T628ABONOCOMPRA WHERE T628CodEmpresa = ? AND T628PrefijoAbono = ?');
        $st->execute([$empresa_id, $compra['tipo']]);
        $num = (string) $st->fetchColumn();

        $fila = [
            'T628CodEmpresa' => $empresa_id, 'T628NumAbono' => $num, 'T628NumEntrada' => $compra['numero'], 'T628TipoTransaccion' => $compra['tipo'],
            'T628Fecha' => $fecha, 'T628Valor' => num_heredado($valor, 2), 'T628CodBanco' => $cuenta, 'T628NumDoc' => $documento === '' ? ' ' : $documento,
            'T628CodTercero' => $compra['proveedor'], 'T628Observacion' => $observacion_texto === '' ? ' ' : $observacion_texto, 'T628TotalDescuentos' => '0',
            'T628AgnoFactura' => $compra['documento_anio'], 'T628ValorDeudaAnt' => num_heredado($s['deuda'], 2), 'T628ValorPagadoAnt' => num_heredado($s['pagado'], 2),
            'T628ValorSaloAnt' => num_heredado($s['deuda'] - $s['pagado'], 2), 'T628Digita' => $digitado_por, 'T628FechaVence' => '0', 'T628Vendedor' => $digitado_por,
            'T628FormaPago' => substr(trim((string) $compra['pago_nombre']), 0, 30), 'T628NumFactura' => $compra['factura'], 'T628Retencion' => '0',
            'T628TipoAbono' => '0', 'T628RetencionICA' => '0', 'T628RetencionIVA' => '0', 'T628PrefijoAbono' => $compra['tipo'],
            'T628PorcRetencion' => ' ', 'T628Referencia' => ' ',
        ];
        $bd->prepare('INSERT INTO T628ABONOCOMPRA (' . implode(', ', array_keys($fila)) . ') VALUES (' . implode(', ', array_fill(0, count($fila), '?')) . ')')
            ->execute(array_values($fila));

        $aviso = $en_linea ? contabilizar_pago_proveedor($bd, $empresa_id, $compra, $num, $cuenta, $d, $valor) : null;
        auditoria($bd, $digitado_por, 'PAGO ' . $compra['tipo'] . '-' . $num . ' COMPRA ' . $compra['tipo'] . '-' . $compra['numero']);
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
        error_log('sori: pago a proveedor no guardado: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar el pago.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $num, 'k2' => $compra['numero'], 'k3' => $compra['tipo'], 'k4' => $compra['tipo']], 'aviso' => $aviso];
}
