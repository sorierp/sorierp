<?php
// SORI escribe: crear y editar un producto o servicio (un "concepto"). Sigue el programa anterior, comprobado con datos reales:
// el artículo tiene un tipo (artículo de bodega o servicio), un grupo contable (una fila en T623), hasta cinco listas de precios
// (T630, el precio incluye el impuesto) y empieza con costo 0. El costo lo mantienen las compras.
// FILE: aplicacion/producto.php
declare(strict_types=1);

const TEMPORADA_GENERAL = '1';
const LISTAS_PRECIOS = ['1', '2', '3', '4', '5'];

// Listas que necesita el formulario
function producto_opciones(PDO $bd): array
{
    return [
        'grupos' => $bd->query('SELECT T621Codigo AS codigo, T621Nombre AS nombre FROM T621GRUPOCONTAB ORDER BY CAST(T621Codigo AS UNSIGNED)')->fetchAll(),
        'iva_tipos' => $bd->query('SELECT T641Codigo AS codigo, T641Nombre AS nombre FROM T641TIPOIVA ORDER BY CAST(T641Codigo AS UNSIGNED)')->fetchAll(),
    ];
}

// Un producto con sus precios, con la forma de los campos del formulario. Null si no existe.
function producto_leer(PDO $bd, string $empresa_id, string $codigo): ?array
{
    $st = $bd->prepare('SELECT * FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? AND T603CodTemporada = ?');
    $st->execute([$empresa_id, $codigo, TEMPORADA_GENERAL]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $st = $bd->prepare('SELECT T630Codigo AS lista_precios, T630Valor AS valor, T630ValorIVA AS iva, T630CodTipoIVA AS tipo FROM T630LISTAVALORES WHERE T630CodEmpresa = ? AND T630CodTemporada = ? AND T630CodConcepto = ? ORDER BY T630Codigo');
    $st->execute([$empresa_id, TEMPORADA_GENERAL, $codigo]);
    $precios = [];
    $iva_tipo = '0';
    $iva_porcentaje = '0';
    foreach ($st->fetchAll() as $p) {
        $precios[trim($p['lista_precios'])] = trim($p['valor']);
        $iva_tipo = trim($p['tipo']);
        $iva_porcentaje = trim($p['iva']);
    }
    $st = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $st->execute([$empresa_id, $codigo]);
    return [
        'codigo' => trim($r['T603Codigo']), 'nombre' => trim($r['T603Nombre']), 'tipo' => trim($r['T603Tipo']), 'grupo' => trim((string) $st->fetchColumn()),
        'activo' => trim($r['T603Imprimir']), 'precio_libre' => trim($r['T603ActivaValor']), 'allows_descuento' => trim($r['T603ActivaDescuento']),
        'iva_tipo' => $iva_tipo, 'iva_porcentaje' => $iva_porcentaje, 'precio' => $precios,
    ];
}

// Guarda un producto nuevo o los cambios de uno existente. Una sola transacción.
// Devuelve ['claves' => [...]] o ['error' => mensaje].
function producto_guardar(PDO $bd, string $digitado_por, array $entrada, bool $nuevo): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $c = static fn(string $k): string => campo($entrada[$k] ?? '');
    $fila_existe = static function (string $sql, array $p) use ($bd): bool {
        $st = $bd->prepare($sql);
        $st->execute($p);
        return (bool) $st->fetchColumn();
    };

    $codigo = $c('codigo');
    if (!preg_match('/^[A-Za-z0-9._-]{1,20}$/', $codigo)) {
        return ['error' => 'Código no válido: use hasta 20 letras, números, punto, guion o guion bajo.'];
    }
    if ($c('nombre') === '') {
        return ['error' => 'Indique el nombre.'];
    }
    if (largo_texto($c('nombre')) > 255) {
        return ['error' => str_replace('{n}', '255', 'Un texto supera los {n} caracteres.')];
    }
    $tipo = $c('tipo');
    if ($tipo !== '1' && $tipo !== '2') {
        return ['error' => 'Tipo no válido.'];
    }
    $grupo = $c('grupo');
    if (!$fila_existe('SELECT 1 FROM T621GRUPOCONTAB WHERE T621Codigo = ?', [$grupo])) {
        return ['error' => 'Grupo contable no válido.'];
    }
    $iva_tipo = $c('iva_tipo');
    if (!$fila_existe('SELECT 1 FROM T641TIPOIVA WHERE T641Codigo = ?', [$iva_tipo])) {
        return ['error' => 'Tipo de IVA no válido.'];
    }
    // La tarifa se aplica solo a los artículos gravados
    $tarifa = '0';
    if ($iva_tipo === '0') {
        $p = decimal_positivo($c('iva_porcentaje') === '' ? '0' : $c('iva_porcentaje'), true);
        if ($p === null || $p > 100) {
            return ['error' => 'Porcentaje de IVA no válido.'];
        }
        $tarifa = num_heredado($p, 2);
    }
    $precios = [];
    foreach (LISTAS_PRECIOS as $lista_precios) {
        $v = campo($entrada['precio'][$lista_precios] ?? '');
        if ($v === '') {
            continue;
        }
        $n = decimal_positivo($v, true);
        if ($n === null || $n > 999999999999) {
            return ['error' => str_replace('{n}', $lista_precios, 'Precio no válido en la lista {n}.')];
        }
        $precios[$lista_precios] = num_heredado($n, 2);
    }
    if (!isset($precios['1'])) {
        return ['error' => 'Indique el precio de la lista 1.'];
    }
    $si_no = static fn(string $k): string => isset($entrada[$k]) && $entrada[$k] === 'S' ? 'S' : 'N';

    $impuesto_cambio = true;
    try {
        $bd->beginTransaction();
        if ($nuevo) {
            $registro = [];
            foreach ($bd->query('SHOW COLUMNS FROM T603CONCEPTO')->fetchAll() as $col) {
                $registro[$col['Field']] = ' ';
            }
            $registro = array_merge($registro, [
                'T603CodEmpresa' => $empresa_id, 'T603Codigo' => $codigo, 'T603CodTemporada' => TEMPORADA_GENERAL, 'T603Nombre' => $c('nombre'),
                'T603CobroAut' => 'N', 'T603Imprimir' => $si_no('activo'), 'T603Tipo' => $tipo, 'T603Operacion' => '1', 'T603Peso' => '0',
                'T603ActivaValor' => $si_no('precio_libre'), 'T603ActivaDescuento' => $si_no('allows_descuento'), 'T603UltValorCompra' => '0',
                'T603CostoPromedio' => '0', 'T603CostoDigitado' => '0', 'T603UnidadMedida' => '94', 'T603BaseInteres' => 'N', 'T603GrupoCC' => '-1',
                'T603UltFlete' => '0', 'T603UltFlete1' => '0', 'T603UltFlete2' => '0',
            ]);
            $bd->prepare('INSERT INTO T603CONCEPTO (' . implode(', ', array_keys($registro)) . ') VALUES (' . implode(', ', array_fill(0, count($registro), '?')) . ')')
                ->execute(array_values($registro));
        } else {
            $st = $bd->prepare('SELECT 1 FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? AND T603CodTemporada = ? FOR UPDATE');
            $st->execute([$empresa_id, $codigo, TEMPORADA_GENERAL]);
            if (!$st->fetchColumn()) {
                $bd->rollBack();
                return ['error' => 'Producto no encontrado.'];
            }
            $anterior = producto_leer($bd, $empresa_id, $codigo);
            $impuesto_cambio = $anterior['iva_tipo'] !== $iva_tipo || (float) $anterior['iva_porcentaje'] !== (float) $tarifa;
            // El tipo no cambia: los movimientos del artículo se hicieron con él
            $bd->prepare('UPDATE T603CONCEPTO SET T603Nombre = ?, T603Imprimir = ?, T603ActivaValor = ?, T603ActivaDescuento = ? WHERE T603CodEmpresa = ? AND T603Codigo = ? AND T603CodTemporada = ?')
                ->execute([$c('nombre'), $si_no('activo'), $si_no('precio_libre'), $si_no('allows_descuento'), $empresa_id, $codigo, TEMPORADA_GENERAL]);
        }
        // Solo se reemplazan las cinco listas del formulario; cualquier otra lista del artículo se conserva
        $quitado = array_diff(LISTAS_PRECIOS, array_keys($precios));
        foreach ($quitado as $lista_precios) {
            $bd->prepare('DELETE FROM T630LISTAVALORES WHERE T630CodEmpresa = ? AND T630CodTemporada = ? AND T630CodConcepto = ? AND T630Codigo = ?')
                ->execute([$empresa_id, TEMPORADA_GENERAL, $codigo, $lista_precios]);
        }
        $impuesto_actualizar = $impuesto_cambio ? ', T630ValorIVA = VALUES(T630ValorIVA), T630CodTipoIVA = VALUES(T630CodTipoIVA)' : '';
        $ins = $bd->prepare("INSERT INTO T630LISTAVALORES (T630CodEmpresa, T630CodTemporada, T630CodConcepto, T630Codigo, T630Valor, T630ValorIVA, T630CodTipoIVA, T630PorcInc, T630PorcDec, T630PorcRentab, T630ValorIPCO) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE T630Valor = VALUES(T630Valor)$impuesto_actualizar");
        foreach ($precios as $lista_precios => $valor) {
            $ins->execute([$empresa_id, TEMPORADA_GENERAL, $codigo, $lista_precios, $valor, $tarifa, $iva_tipo, '0', '0', '0', ' ']);
        }
        $bd->prepare('DELETE FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ?')->execute([$empresa_id, $codigo]);
        $bd->prepare('INSERT INTO T623CONCEPTOxGRUPO (T623CodEmpresa, T623CodConcepto, T623CodGrupo) VALUES (?, ?, ?)')->execute([$empresa_id, $codigo, $grupo]);
        auditoria($bd, $digitado_por, 'PRODUCTO ' . $codigo);
        $bd->commit();
    } catch (PDOException $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        if ($ex->getCode() === '23000') {
            return ['error' => 'Ya existe un producto con ese código.'];
        }
        error_log('sori: producto no guardado: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar el producto.'];
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $codigo, 'k2' => TEMPORADA_GENERAL]];
}
