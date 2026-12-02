<?php
// Comprobantes contables manuales y bloqueos de mes en las tablas contables de la empresa.
// FILE: aplicacion/contabilidad.php
declare(strict_types=1);

function manual_contabilidad_tipos(PDO $bd, string $empresa, string $anio): array
{
    $st = $bd->prepare(
        "SELECT d.T26Codigo AS codigo, d.T26Nombre AS nombre FROM T26TIPODOCUMENTOCIA d
         WHERE d.T26CodEmpresa = ? AND d.T26Activo = 'S'
           AND NOT EXISTS (SELECT 1 FROM T620CONCEPTOCONTAB c WHERE c.T620CodEmpresa = d.T26CodEmpresa
                           AND c.T620Agno = ? AND c.T620CodTipoDocContab = d.T26Codigo)
         ORDER BY d.T26Nombre, d.T26Codigo"
    );
    $st->execute([$empresa, $anio]);
    return $st->fetchAll();
}

function contabilidad_centavos(string $valor): ?int
{
    if ($valor === '') {
        return 0;
    }
    if (!preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $valor)) {
        return null;
    }
    [$entero, $fraccion] = array_pad(explode('.', $valor, 2), 2, '');
    return (int) $entero * 100 + (int) str_pad($fraccion, 2, '0');
}

function manual_contabilidad_guardar(PDO $bd, string $usuario, array $entrada): array
{
    $empresa = empresa_codigo($bd);
    $fecha = campo($entrada['fecha'] ?? '');
    $tipo = campo($entrada['tipo'] ?? '');
    $descripcion = campo($entrada['descripcion'] ?? '');
    if (!informe_fecha($fecha)) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($descripcion === '' || largo_texto($descripcion) > 255) {
        return ['error' => 'Indique un concepto de hasta 255 caracteres.'];
    }
    $d = new DateTimeImmutable($fecha);
    $anio = $d->format('Y');
    $heredado_fecha = $d->format('d/m/Y');
    $diario = $entrada['lineas'] ?? [];
    if (!is_array($diario) || count($diario) > 100) {
        return ['error' => 'Indique los movimientos del comprobante.'];
    }

    try {
        $bd->beginTransaction();
        $bloqueado = periodo_bloqueado($bd, $empresa, $d);
        if ($bloqueado !== null) {
            throw new ErrorDocumento($bloqueado);
        }
        if (!in_array($tipo, array_map('strval', array_column(manual_contabilidad_tipos($bd, $empresa, $anio), 'codigo')), true)) {
            throw new ErrorDocumento('Tipo de comprobante manual no válido.');
        }
        $cuenta = $bd->prepare("SELECT T100Tercero, T100CentroCosto FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ? AND T100Movimiento = 'S'");
        $tercero = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
        $centro_existe = $bd->prepare('SELECT 1 FROM T24CENTROCOSTO WHERE T24CodEmpresa = ? AND T24CodCentro = ?');
        $debito_suma = 0;
        $credito_suma = 0;
        $filas = [];
        foreach ($diario as $i => $linea) {
            $codigo = campo($linea['cuenta'] ?? '');
            $nit = campo($linea['tercero'] ?? '');
            $centro_costo = campo($linea['centro'] ?? '');
            $detalle = campo($linea['detalle'] ?? '');
            $debito = contabilidad_centavos(campo($linea['debito'] ?? ''));
            $credito = contabilidad_centavos(campo($linea['credito'] ?? ''));
            if ($codigo === '' && $nit === '' && $centro_costo === '' && $detalle === '' && $debito === 0 && $credito === 0) {
                continue;
            }
            $problema = str_replace('{n}', (string) ((int) $i + 1), 'Revise la cuenta, el tercero, el centro o el valor de la línea {n}.');
            if ($codigo === '' || largo_texto($nit) > 15 || largo_texto($detalle) > 100
                || $debito === null || $credito === null || ($debito > 0) === ($credito > 0)) {
                throw new ErrorDocumento($problema);
            }
            $cuenta->execute([$empresa, $anio, $codigo]);
            $flags = $cuenta->fetch();
            if (!$flags || ($flags['T100Tercero'] === 'S' && $nit === '') || ($flags['T100CentroCosto'] === 'S' && $centro_costo === '')) {
                throw new ErrorDocumento($problema);
            }
            if ($nit !== '') {
                $tercero->execute([$empresa, $nit]);
                if (!$tercero->fetchColumn()) {
                    throw new ErrorDocumento($problema);
                }
            }
            if ($centro_costo !== '') {
                $centro_existe->execute([$empresa, $centro_costo]);
                if (!$centro_existe->fetchColumn()) {
                    throw new ErrorDocumento($problema);
                }
            }
            $debito_suma += $debito;
            $credito_suma += $credito;
            $filas[] = [$codigo, $nit, $centro_costo, $detalle, $debito, $credito];
        }
        if ($debito_suma === 0 || $debito_suma !== $credito_suma) {
            throw new ErrorDocumento('Los débitos y créditos deben ser iguales y mayores que cero.');
        }
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T104NumeroDoc AS UNSIGNED)), 0) + 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ?');
        $st->execute([$empresa, $anio, $tipo]);
        $numero = (string) $st->fetchColumn();
        $bd->prepare("INSERT INTO T104DOCUMENTO
            (T104CodEmpresa,T104Agno,T104CodTipoDoc,T104NumeroDoc,T104Fecha,T104Concepto,T104Anulado,T104Aplicacion,T104ValorTotal,T104Bloqueado)
            VALUES (?, ?, ?, ?, ?, ?, 'N', 'CONTABILID', ?, 'N')")
            ->execute([$empresa, $anio, $tipo, $numero, $heredado_fecha, $descripcion, num_heredado($debito_suma / 100, 2)]);
        $st = $bd->prepare("INSERT INTO T106MOVIMIENTO
            (T106CodEmpresa,T106Agno,T106CodTipoDoc,T106NumeroDoc,T106CodCta,T106ConsecCta,T106Fecha,T106CodCentro,T106Nit,
             T106Referencia,T106Detalle,T106ValorDebito,T106ValorCredito,T106CodSubTipoDoc,T106SubNumeroDoc,T106FechaConciliado,Anterior,Nuevo)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ' ', ?, ?, ?, ' ', ' ', '01/01/1900', '', '')");
        foreach ($filas as $i => [$codigo, $nit, $centro_costo, $detalle, $debito, $credito]) {
            $st->execute([$empresa, $anio, $tipo, $numero, $codigo, (string) ($i + 1), $heredado_fecha,
                $centro_costo ?: ' ', $nit ?: ' ', $detalle ?: ' ', num_heredado($debito / 100, 2), num_heredado($credito / 100, 2)]);
        }
        auditoria($bd, substr($usuario, 0, 20), "COMPROBANTE $anio-$tipo-$numero");
        $bd->commit();
        return ['claves' => ['k0' => $empresa, 'k1' => $anio, 'k2' => $tipo, 'k3' => $numero]];
    } catch (ErrorDocumento $e) {
        $bd->rollBack();
        return ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: comprobante manual no guardado: ' . $e->getMessage());
        return ['error' => 'No se pudo guardar el comprobante.'];
    }
}

function contabilidad_meses(PDO $bd, string $empresa): array
{
    $st = $bd->prepare('SELECT DISTINCT T118Agno AS anio, CAST(T118Mes AS UNSIGNED) AS mes FROM T118MESBLOQUEADO WHERE T118CodEmpresa = ? ORDER BY 1 DESC, 2 DESC');
    $st->execute([$empresa]);
    return $st->fetchAll();
}

function contabilidad_dias(PDO $bd, string $empresa): array
{
    $st = $bd->prepare('SELECT T154Fecha FROM T154BLOQUEAFECHA WHERE T154CodEmpresa = ? ORDER BY '
        . fecha_sql('T154Fecha') . ' DESC');
    $st->execute([$empresa]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function contabilidad_periodo_fijar(PDO $bd, string $usuario, string $periodo, string $alcance, string $accion): ?string
{
    $dia = $alcance === 'dia';
    if (!in_array($alcance, ['mes', 'dia'], true) || !in_array($accion, ['cerrar', 'abrir'], true)
        || ($dia ? !informe_fecha($periodo) : !preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $periodo))) {
        return 'Período no válido.';
    }
    $empresa = empresa_codigo($bd);
    $anio = substr($periodo, 0, 4);
    $valor = $dia ? (new DateTimeImmutable($periodo))->format('d/m/Y') : (int) substr($periodo, 5);
    $clave = [$empresa, $anio, $valor];
    $tabla = $dia ? 'T154BLOQUEAFECHA' : 'T118MESBLOQUEADO';
    $cols = $dia ? 'T154CodEmpresa, T154Agno, T154Fecha' : 'T118CodEmpresa, T118Agno, T118Mes';
    $donde = $dia ? 'T154CodEmpresa = ? AND T154Agno = ? AND T154Fecha = ?'
        : 'T118CodEmpresa = ? AND T118Agno = ? AND CAST(T118Mes AS UNSIGNED) = ?';
    try {
        $bd->beginTransaction();
        bloquear_periodos_contables($bd, $empresa);
        $verificar = $bd->prepare("SELECT 1 FROM $tabla WHERE $donde LIMIT 1 FOR UPDATE");
        $verificar->execute($clave);
        $cerrado = (bool) $verificar->fetchColumn();
        if ($accion === 'cerrar' && !$cerrado) {
            $bd->prepare("INSERT INTO $tabla ($cols) VALUES (?, ?, ?)")->execute($clave);
            auditoria($bd, substr($usuario, 0, 20), "CIERRE CONTABLE $periodo");
        }
        if ($accion === 'abrir' && $cerrado) {
            $bd->prepare("DELETE FROM $tabla WHERE $donde")->execute($clave);
            auditoria($bd, substr($usuario, 0, 20), "REAPERTURA CONTABLE $periodo");
        }
        $bd->commit();
        return null;
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: período contable no guardado: ' . $e->getMessage());
        return 'No se pudo actualizar el período.';
    }
}
