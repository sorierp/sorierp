<?php
// SORI escribe: quién puede escribir, consultas para los formularios, la verificación común de cotizaciones y facturas, y el guardado de cotizaciones.
// Las tablas del programa anterior se escriben tal cual, con sus formatos de texto:
// números con punto y sin separador de miles, fechas dd/mm/aaaa, vacío = un espacio.
// FILE: aplicacion/escritura.php
declare(strict_types=1);

// Largo en caracteres de un texto UTF-8, sin la extensión mbstring. Un UTF-8 inválido cuenta como demasiado largo.
function largo_texto(string $s): int
{
    $n = preg_match_all('/./su', $s);
    return $n === false ? PHP_INT_MAX : $n;
}

// Los primeros $n caracteres de un texto UTF-8, sin la extensión mbstring
function recortar_texto(string $s, int $n): string
{
    return preg_match('/^.{0,' . $n . '}/su', $s, $m) === 1 ? $m[0] : '';
}

// Un valor de formulario como texto sin espacios sobrantes. Lo que no sea un valor simple cuenta como vacío.
function campo(mixed $v): string
{
    return is_scalar($v) ? trim((string) $v) : '';
}

// Número como lo guarda la base de datos anterior: 4950000, 48275.86, 301724.1379
function num_heredado(float $n, int $decimales): string
{
    $s = number_format($n, $decimales, '.', '');
    if (str_contains($s, '.')) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return $s === '-0' || $s === '' ? '0' : $s;
}

// Una columna de texto del programa anterior que puede tener un número, un vacío o un espacio, como número
function num_sql(string $col): string
{
    return "CAST(COALESCE(NULLIF(TRIM($col), ''), '0') AS DECIMAL(20,4))";
}

// Código de la empresa de la base de datos del cliente. Un cliente tiene una empresa.
function empresa_codigo(PDO $bd): string
{
    $v = $bd->query('SELECT T10CodEmpresa FROM T10EMPRESA ORDER BY T10CodEmpresa LIMIT 1')->fetchColumn();
    return $v === false ? '1' : (string) $v;
}

// Porcentaje de IVA de una fila de la lista de precios: solo lo cobra un artículo gravado (tipo 0)
function iva_tarifa(?string $tipo, ?string $valor): float
{
    return trim((string) $tipo) === '0' ? max(0.0, (float) $valor) : 0.0;
}

// Artículos encontrados por código o nombre, con el precio de la lista 1 (IVA incluido)
function buscar_articulos(PDO $bd, string $q, string $lista = '1'): array
{
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $st = $bd->prepare(
        "SELECT c.T603Codigo AS codigo, c.T603Nombre AS nombre, c.T603ActivaValor AS precio_libre,
                c.T603ActivaDescuento AS descuento_libre, l.T630Valor AS valor, l.T630ValorIVA AS iva, l.T630CodTipoIVA AS iva_tipo
         FROM T603CONCEPTO c
         LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada
              AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = ?
         WHERE c.T603CodEmpresa = ? AND c.T603Imprimir <> 'N' AND (c.T603Codigo LIKE ? OR c.T603Nombre LIKE ?)
         ORDER BY (c.T603Codigo = ?) DESC, c.T603Nombre LIMIT 20"
    );
    $st->execute([$lista, empresa_codigo($bd), $like, $like, $q]);
    $salida = [];
    foreach ($st->fetchAll() as $r) {
        $salida[] = [
            'codigo' => trim($r['codigo']),
            'nombre' => trim($r['nombre']),
            'precio' => (float) $r['valor'],
            'iva' => iva_tarifa($r['iva_tipo'], $r['iva']),
            'precio_libre' => $r['precio_libre'] === 'S',
            'descuento_libre' => $r['descuento_libre'] === 'S',
        ];
    }
    return $salida;
}

// Terceros encontrados por documento o nombre
function buscar_terceros(PDO $bd, string $q): array
{
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $st = $bd->prepare(
        'SELECT t.T12Nit AS nit, ' . tercero_nombre('t') . ' AS nombre
         FROM T12TERCERO t
         WHERE t.T12CodEmpresa = ? AND (t.T12Nit LIKE ? OR t.T12RazonSocial LIKE ? OR t.T12Nombre LIKE ? OR t.T12Apellido LIKE ?)
         ORDER BY nombre LIMIT 20'
    );
    $st->execute([empresa_codigo($bd), $like, $like, $like, $like]);
    return array_map(static fn($r) => ['nit' => trim($r['nit']), 'nombre' => $r['nombre']], $st->fetchAll());
}

// Opciones del formulario de cotización y factura. $tabla_nombre y $col son nombres fijos del código, nunca datos del usuario.
function documento_opciones(PDO $bd, string $tabla, string $col): array
{
    return [
        'prefijos' => $bd->query('SELECT T629Codigo AS codigo, T629Nombre AS nombre FROM T629PREFIJO ORDER BY CAST(T629Codigo AS UNSIGNED)')->fetchAll(),
        'pagos' => $bd->query('SELECT T616Codigo AS codigo, T616Nombre AS nombre FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED)')->fetchAll(),
        'vendedores' => $bd->query("SELECT T625Codigo AS codigo, T625Nombre AS nombre FROM T625VENDEDOR WHERE T625Activo = 'S' ORDER BY T625Nombre")->fetchAll(),
        'bodegas' => $bd->query("SELECT T24CodCentro AS codigo, T24Nombre AS nombre FROM T24CENTROCOSTO WHERE T24EsBodega = 'S' ORDER BY T24CodCentro")->fetchAll(),
        'listas' => $bd->query('SELECT DISTINCT T630Codigo AS codigo FROM T630LISTAVALORES ORDER BY CAST(T630Codigo AS UNSIGNED)')->fetchAll(),
        'ultimo_prefijo' => (string) $bd->query("SELECT $col FROM $tabla ORDER BY CAST(" . str_replace('Prefijo', 'NumFactura', $col) . ' AS UNSIGNED) DESC LIMIT 1')->fetchColumn(),
    ];
}

// Decimal positivo digitado en un formulario, o null
function decimal_positivo(mixed $v, bool $permite_cero = false): ?float
{
    $v = trim((string) $v);
    if (!preg_match('/^\d{1,9}(\.\d{1,4})?$/', $v)) {
        return null;
    }
    $n = (float) $v;
    return ($n > 0 || ($permite_cero && $n == 0)) ? $n : null;
}

// Verifica el formulario de una cotización o factura y calcula sus artículos y totales.
// Devuelve ['error' => mensaje] o los datos por guardar. Del navegador solo se toman las elecciones:
// los totales, impuestos y precios salen de la base de datos y de los artículos.
function documento_validate(PDO $bd, array $entrada, string $empresa_id, string $modulo = 'facturas'): array
{
    $prefijo_documento = campo($entrada['prefijo'] ?? '');
    $st = $bd->prepare('SELECT COUNT(*) FROM T629PREFIJO WHERE T629Codigo = ?');
    $st->execute([$prefijo_documento]);
    if ($prefijo_documento === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Prefijo no válido.'];
    }

    $nit = campo($entrada['tercero'] ?? '');
    $st = $bd->prepare('SELECT COUNT(*) FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$empresa_id, $nit]);
    if ($nit === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Tercero no encontrado.'];
    }

    $pago = campo($entrada['pago'] ?? '');
    $st = $bd->prepare('SELECT T616DiasInc, T616Cartera FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?');
    $st->execute([$pago]);
    $f = $st->fetch();
    if ($pago === '' || !$f) {
        return ['error' => 'Forma de pago no válida.'];
    }

    $vendedor = campo($entrada['vendedor'] ?? '');
    if ($vendedor !== '') {
        $st = $bd->prepare("SELECT COUNT(*) FROM T625VENDEDOR WHERE T625Codigo = ? AND T625Activo = 'S'");
        $st->execute([$vendedor]);
        if (!(int) $st->fetchColumn()) {
            return ['error' => 'Vendedor no válido.'];
        }
    }

    $fecha = campo($entrada['fecha'] ?? '');
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $fecha);
    if ($d === false || $d->format('d/m/Y') !== $fecha) {
        return ['error' => 'Fecha no válida.'];
    }
    if ($d > new DateTimeImmutable('today')) {
        return ['error' => 'La fecha no puede ser futura.'];
    }
    $vencimiento = $d->modify('+' . (int) $f['T616DiasInc'] . ' days')->format('d/m/Y');

    $detalle = campo($entrada['detalle'] ?? '');
    if (largo_texto($detalle) > 100) {
        return ['error' => 'El detalle es muy largo.'];
    }

    // Los campos del artículo son listas. No se acepta un valor suelto en su lugar.
    foreach (['articulo', 'cantidad', 'valor', 'descuento'] as $campo_lista) {
        if (!isset($entrada[$campo_lista]) || !is_array($entrada[$campo_lista])) {
            return ['error' => 'Agregue al menos un ítem.'];
        }
        $entrada[$campo_lista] = array_values($entrada[$campo_lista]);
    }
    // Bodega y lista de precios de cada línea; sin elegir, la bodega general (00) y la lista 1
    $bodegas = array_map('trim', $bd->query("SELECT T24CodCentro FROM T24CENTROCOSTO WHERE T24EsBodega = 'S'")->fetchAll(PDO::FETCH_COLUMN));
    $listas = array_map('trim', $bd->query('SELECT DISTINCT T630Codigo FROM T630LISTAVALORES')->fetchAll(PDO::FETCH_COLUMN));
    $codigos = $entrada['articulo'];
    if (!$codigos) {
        return ['error' => 'Agregue al menos un ítem.'];
    }
    if (count($codigos) > 200) {
        return ['error' => 'Demasiados ítems.'];
    }
    $linea = $bd->prepare(
        "SELECT c.T603Codigo AS codigo, c.T603ActivaValor AS precio_libre, c.T603ActivaDescuento AS descuento_libre,
                c.T603Tipo AS tipo, c.T603CostoPromedio AS costo,
                l.T630Valor AS valor, l.T630ValorIVA AS iva, l.T630CodTipoIVA AS iva_tipo
         FROM T603CONCEPTO c
         LEFT JOIN T630LISTAVALORES l ON l.T630CodEmpresa = c.T603CodEmpresa AND l.T630CodTemporada = c.T603CodTemporada
              AND l.T630CodConcepto = c.T603Codigo AND l.T630Codigo = ?
         WHERE c.T603CodEmpresa = ? AND c.T603Codigo = ? AND c.T603Imprimir <> 'N' LIMIT 1"
    );
    $articulos = [];
    $total = 0.0;
    $total_iva = 0.0;
    $total_descuento = 0.0;
    foreach ($codigos as $i => $codigo_articulo) {
        $n = $i + 1;
        $codigo_articulo = campo($codigo_articulo);
        // Sin permiso para cambiar la bodega o la lista, se usan la bodega general y la lista 1
        $bodega = permiso($modulo, 'bodega') ? (campo($entrada['bodega'][$i] ?? '') ?: '00') : '00';
        if (!in_array($bodega, $bodegas, true)) {
            return ['error' => str_replace('{n}', (string) $n, 'Bodega no válida en el ítem {n}.')];
        }
        $lista = permiso($modulo, 'lista') ? (campo($entrada['lista'][$i] ?? '') ?: '1') : '1';
        if (!in_array($lista, $listas, true)) {
            return ['error' => str_replace('{n}', (string) $n, 'Lista de precios no válida en el ítem {n}.')];
        }
        $linea->execute([$lista, $empresa_id, $codigo_articulo]);
        $c = $linea->fetch();
        if (!$c) {
            return ['error' => str_replace('{c}', $codigo_articulo, 'Concepto no encontrado: {c}')];
        }
        $cantidad = decimal_positivo(campo($entrada['cantidad'][$i] ?? ''));
        if ($cantidad === null || $cantidad !== round($cantidad, 2) || strlen(num_heredado($cantidad, 2)) > 5) {
            return ['error' => str_replace('{n}', (string) $n, 'Cantidad no válida en el ítem {n}.')];
        }
        $tarifa = iva_tarifa($c['iva_tipo'], $c['iva']);
        // El precio de la lista, IVA incluido. Cambia solo cuando el artículo lo permite.
        $precio = (float) $c['valor'];
        if ($c['precio_libre'] === 'S') {
            $precio = decimal_positivo(campo($entrada['valor'][$i] ?? ''), true) ?? -1.0;
        }
        if ($precio < 0 || ($precio == 0 && $c['precio_libre'] !== 'S')) {
            return ['error' => str_replace('{n}', (string) $n, 'Valor no válido en el ítem {n}.')];
        }
        $desc = decimal_positivo(campo($entrada['descuento'][$i] ?? '') === '' ? '0' : campo($entrada['descuento'][$i]), true);
        if ($desc === null) {
            return ['error' => str_replace('{n}', (string) $n, 'Descuento no válido en el ítem {n}.')];
        }
        if ($desc > 0 && $c['descuento_libre'] !== 'S') {
            return ['error' => str_replace('{n}', (string) $n, 'El ítem {n} no permite descuento.')];
        }
        // El valor guardado no tiene IVA: base con 4 decimales, IVA con 2
        $base = round($precio / (1 + $tarifa / 100), 4);
        $iva = round($cantidad * $base * $tarifa / 100, 2);
        $bruto = $cantidad * $base + $iva;
        if ($desc > $bruto) {
            return ['error' => str_replace('{n}', (string) $n, 'El descuento supera el valor del ítem {n}.')];
        }
        $articulos[] = [
            'linea_no' => $i, 'codigo_articulo' => $codigo_articulo, 'cantidad' => $cantidad, 'base' => $base, 'iva' => $iva, 'desc' => $desc, 'tarifa' => $tarifa,
            'tipo' => trim((string) $c['tipo']), 'costo' => max(0.0, (float) $c['costo']), 'bodega' => $bodega, 'lista' => $lista,
        ];
        $total += $bruto - $desc;
        $total_iva += $iva;
        $total_descuento += $desc;
    }
    return [
        'empresa_id' => $empresa_id, 'prefijo_documento' => $prefijo_documento, 'nit' => $nit, 'pago' => $pago, 'credito' => $f['T616Cartera'] === 'S',
        'vendedor' => $vendedor, 'fecha' => $fecha, 'd' => $d, 'vencimiento' => $vencimiento, 'detalle' => $detalle, 'articulos' => $articulos,
        'total' => round($total, 0), 'total_iva' => $total_iva, 'total_descuento' => $total_descuento,
    ];
}

// Toma el bloqueo que evita que dos usuarios obtengan el mismo número. Devuelve el nombre del bloqueo, o null.
function numero_bloquear(PDO $bd, string $clase, string $empresa_id, string $prefijo_documento): ?string
{
    $dbname = (string) $bd->query('SELECT DATABASE()')->fetchColumn();
    $bloqueo = 'sori_' . $clase . '_' . md5($dbname . '|' . $empresa_id . '|' . $prefijo_documento);
    $st = $bd->prepare('SELECT GET_LOCK(?, 5)');
    $st->execute([$bloqueo]);
    return (int) $st->fetchColumn() === 1 ? $bloqueo : null;
}

function numero_desbloquear(PDO $bd, string $bloqueo): void
{
    $bd->prepare('SELECT RELEASE_LOCK(?)')->execute([$bloqueo]);
}

// Guarda una cotización: encabezado, artículos y línea de auditoría, en una sola transacción.
// Devuelve ['claves' => [...]] para abrir el registro, o ['error' => mensaje].
function cotizacion_guardar(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $v = documento_validate($bd, $entrada, $empresa_id, 'cotizaciones');
    if (isset($v['error'])) {
        return $v;
    }

    $bloqueo = numero_bloquear($bd, 'cot', $empresa_id, $v['prefijo_documento']);
    if ($bloqueo === null) {
        return ['error' => 'No se pudo asignar el número. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(T638NumFactura AS UNSIGNED)), 0) + 1 FROM T638COTIZACION WHERE T638CodEmpresa = ? AND T638Prefijo = ?');
        $st->execute([$empresa_id, $v['prefijo_documento']]);
        $siguiente = (int) $st->fetchColumn();
        $marcador = 'BORRADO COTIZACION ' . $empresa_id . '/' . $v['prefijo_documento'] . '/';
        $st = $bd->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING(Detalle, CHAR_LENGTH(?) + 1) AS UNSIGNED)), 0)
            FROM CAUDITORIA WHERE TipoAuditoria = '3' AND INSTR(Detalle, ?) = 1");
        $st->execute([$marcador, $marcador]);
        $num = (string) max($siguiente, (int) $st->fetchColumn() + 1);

        $bd->prepare(
            'INSERT INTO T638COTIZACION (T638CodEmpresa, T638Prefijo, T638NumFactura, T638Fecha, T638CodTercero, T638Total,
                T638TotalIVA, T638TotalDescuento, T638CodFormaPago, T638Detalle, T638Cancelado, T638FechaIni, T638HoraIni,
                T638FechaFin, T638HoraFin, T638TiempoFactura, T638Piso, T638Area, T638Habitacion, T638FechaVence,
                T638Vendedor, T638Digita, T638PorcRetencion, T638Retencion)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $empresa_id, $v['prefijo_documento'], $num, $v['fecha'], $v['nit'], num_heredado($v['total'], 0), num_heredado($v['total_iva'], 2),
            num_heredado($v['total_descuento'], 2), $v['pago'], $v['detalle'] === '' ? ' ' : $v['detalle'], 'N', ' ', date('H:i'),
            ' ', ' ', ' ', ' ', ' ', ' ', $v['vencimiento'], $v['vendedor'] === '' ? ' ' : $v['vendedor'], $digitado_por, '0', '0',
        ]);

        $ins = $bd->prepare(
            'INSERT INTO T639CONTIZADETALLE (T639CodEmpresa, T639Prefijo, T639NumFactura, T639Consecutivo, T639Cantidad,
                T639CodConcepto, T639Valor, T639ValorIVA, T639SubCodConcepto, T639Descuento, T639CodCentro, T639Digita,
                T639PorcIVA, T639Observacion, T639FechaVence, T639Lote)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($v['articulos'] as $it) {
            $ins->execute([
                $empresa_id, $v['prefijo_documento'], $num, (string) $it['linea_no'], num_heredado($it['cantidad'], 2), $it['codigo_articulo'], num_heredado($it['base'], 4),
                num_heredado($it['iva'], 2), '1', num_heredado($it['desc'], 2), $it['bodega'], $digitado_por, num_heredado($it['tarifa'], 2), ' ',
                '01/01/1900', ' ',
            ]);
        }

        auditoria($bd, $digitado_por, 'COTIZACION ' . $v['prefijo_documento'] . '-' . $num);
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: cotización no guardada: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar la cotización.'];
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $v['prefijo_documento'], 'k2' => $num, 'k3' => $digitado_por]];
}

// Una línea de la tabla de auditoría: el tipo 2 es "guardado", el tipo 3 es "eliminado"
function auditoria(PDO $bd, string $usuario, string $detalle, string $tipo = '2'): void
{
    $bd->prepare('INSERT INTO CAUDITORIA (Fecha, Hora, Usuario, TipoAuditoria, Detalle) VALUES (?, ?, ?, ?, ?)')
        ->execute([date('d/m/Y'), date('H:i:s'), $usuario, $tipo, $detalle]);
}

// Anula una cotización: se marca la columna T638Cancelado. Ningún dato real muestra el efecto (ninguna cotización está anulada en ninguna copia),
// así que la cotización conserva sus líneas y su total y no cambia nada más.
// Devuelve ['claves' => [...], 'aviso' => texto] o ['error' => mensaje, 'falta' => true cuando la cotización no existe].
function cotizacion_anular(PDO $bd, string $digitado_por, array $entrada): array
{
    $empresa_id = empresa_codigo($bd);
    $prefijo_documento = campo($entrada['k1'] ?? '');
    $num = campo($entrada['k2'] ?? '');
    $propietario = campo($entrada['k3'] ?? '');
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT T638Cancelado FROM T638COTIZACION WHERE T638CodEmpresa = ? AND T638Prefijo = ? AND T638NumFactura = ? AND T638Digita = ? FOR UPDATE');
        $st->execute([$empresa_id, $prefijo_documento, $num, $propietario]);
        $q = $st->fetch();
        if (!$q) {
            $bd->rollBack();
            return ['error' => 'Cotización no encontrada.', 'falta' => true];
        }
        if (trim((string) $q['T638Cancelado']) === 'S') {
            $bd->rollBack();
            return ['error' => 'La cotización ya está anulada.'];
        }
        $bd->prepare("UPDATE T638COTIZACION SET T638Cancelado = 'S' WHERE T638CodEmpresa = ? AND T638Prefijo = ? AND T638NumFactura = ? AND T638Digita = ?")
            ->execute([$empresa_id, $prefijo_documento, $num, $propietario]);
        auditoria($bd, substr($digitado_por, 0, 20), 'ANULACION COTIZACION ' . $prefijo_documento . '-' . $num, '3');
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: cotización no anulada: ' . $ex->getMessage());
        return ['error' => 'No se pudo anular la cotización.'];
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $prefijo_documento, 'k2' => $num, 'k3' => $propietario], 'aviso' => 'La cotización quedó anulada.'];
}

function cotizacion_eliminar(PDO $bd, string $usuario, array $entrada): string
{
    $empresa = empresa_codigo($bd);
    $prefijo = campo($entrada['k1'] ?? '');
    $numero = campo($entrada['k2'] ?? '');
    $propietario = campo($entrada['k3'] ?? '');
    $bloqueo = numero_bloquear($bd, 'cot', $empresa, $prefijo);
    if ($bloqueo === null) {
        return 'No se pudo borrar la cotización. Intente de nuevo.';
    }
    $clave = [$empresa, $prefijo, $numero, $propietario];
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('DELETE FROM T638COTIZACION WHERE T638CodEmpresa = ? AND T638Prefijo = ? AND T638NumFactura = ? AND T638Digita = ?');
        $st->execute($clave);
        if ($st->rowCount() === 0) {
            $bd->rollBack();
            return 'Cotización no encontrada.';
        }
        $bd->prepare('DELETE FROM T639CONTIZADETALLE WHERE T639CodEmpresa = ? AND T639Prefijo = ? AND T639NumFactura = ? AND T639Digita = ?')
            ->execute($clave);
        auditoria($bd, substr($usuario, 0, 20), "BORRADO COTIZACION $empresa/$prefijo/$numero", '3');
        $bd->commit();
        return 'La cotización quedó borrada.';
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: cotización no eliminada: ' . $e->getMessage());
        return 'No se pudo borrar la cotización. Intente de nuevo.';
    } finally {
        numero_desbloquear($bd, $bloqueo);
    }
}
