<?php
// SORI escribe: crear y editar un tercero (cliente, proveedor, empleado). Sigue el programa anterior, comprobado con datos reales:
// el dígito de verificación se calcula con la fórmula de la DIAN, los vacíos son un solo espacio, las columnas de dinero y retención empiezan
// en 0, la persona es natural (cuatro nombres) o jurídica (una razón social), y los tipos van en su propia tabla.
// FILE: aplicacion/tercero.php
declare(strict_types=1);

// Dígito de verificación de un NIT: pesos 3,7,13,17,... desde la derecha, residuo de 11
function nit_digito_verificacion(string $nit): string
{
    $pesos = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];
    $suma = 0;
    foreach (array_reverse(str_split($nit)) as $i => $d) {
        $suma += (int) $d * $pesos[$i];
    }
    $m = $suma % 11;
    return (string) ($m < 2 ? $m : 11 - $m);
}

// Listas que necesita el formulario
function tercero_opciones(PDO $bd): array
{
    $q = static fn(string $sql): array => $bd->query($sql)->fetchAll();
    $empresa_id = $bd->query("SELECT T10CodDpto AS departamento, T10CodCiudad AS ciudad FROM T10EMPRESA LIMIT 1")->fetch() ?: ['departamento' => '', 'ciudad' => ''];
    return [
        'documento_tipos' => $q('SELECT T55Codigo AS codigo, T55Nombre AS nombre FROM T55TIPODOCUMENTO ORDER BY CAST(T55Codigo AS UNSIGNED)'),
        'departamentos' => $q('SELECT T19Codigo AS codigo, T19Nombre AS nombre FROM T19DPTO ORDER BY T19Nombre'),
        'ciudades' => $q('SELECT T20CodDpto AS departamento, T20Codigo AS codigo, T20Nombre AS nombre FROM T20CIUDAD ORDER BY T20Nombre'),
        'profesiones' => $q('SELECT T57Codigo AS codigo, T57Nombre AS nombre FROM T57PROFESION ORDER BY CAST(T57Codigo AS UNSIGNED)'),
        'calificaciones' => $q('SELECT T15Codigo AS codigo, T15Nombre AS nombre FROM T15CALIFTERCERO ORDER BY CAST(T15Codigo AS UNSIGNED)'),
        'tipos' => $q('SELECT T14Codigo AS codigo, T14Nombre AS nombre FROM T14TIPOTERCERO ORDER BY CAST(T14Codigo AS UNSIGNED)'),
        'pagos' => $q('SELECT T616Codigo AS codigo, T616Nombre AS nombre FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED)'),
        'vendedores' => $q("SELECT T625Codigo AS codigo, T625Nombre AS nombre FROM T625VENDEDOR WHERE T625Activo = 'S' ORDER BY T625Nombre"),
        'empresa' => ['departamento' => trim((string) $empresa_id['departamento']), 'ciudad' => trim((string) $empresa_id['ciudad'])],
    ];
}

// Un tercero con sus tipos, con la forma de los campos del formulario. Null si no existe.
function tercero_leer(PDO $bd, string $empresa_id, string $nit): ?array
{
    $st = $bd->prepare('SELECT * FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$empresa_id, $nit]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $t = static fn(string $c): string => trim((string) $r[$c]);
    $st = $bd->prepare('SELECT T13CodTipoTer FROM T13TERCEROPORTIPO WHERE T13CodEmpresa = ? AND T13Nit = ?');
    $st->execute([$empresa_id, $nit]);
    return [
        'nit' => $t('T12Nit'), 'digito_verificacion' => $t('T12Dv'), 'documento_tipo' => $t('T12TipoDoc'), 'tipo_persona' => $t('T12TipoPersona'),
        'nombre' => $t('T12Nombre'), 'segundo_nombre' => $t('T12Nombre2'), 'apellido' => $t('T12Apellido'), 'segundo_apellido' => $t('T12Apellido2'),
        'empresa_nombre' => $t('T12RazonSocial'), 'departamento' => $t('T12CodDpto'), 'ciudad' => $t('T12CodCiudad'), 'direccion' => $t('T12Direccion'),
        'telefono' => $t('T12Telefono'), 'celular' => $t('T12Celular1'), 'correo' => $t('T12EMail'), 'sexo' => $t('T12Sexo'),
        'fecha_nacimiento' => $t('T12FechaNace'), 'observacion' => $t('T12Observacion'), 'regimen' => $t('T12TipoRegimen'),
        'profesion' => $t('T12Profesion'), 'calificacion' => $t('T12CodCalifica'), 'credito_limite' => $t('T12Cupo'), 'factura_limite' => $t('T12CupoFacturas'),
        'pago' => $t('T12FormaPago'), 'vendedor' => $t('T12Vendedor'), 'pais' => $t('T12Pais'),
        'tipos' => array_map('trim', $st->fetchAll(PDO::FETCH_COLUMN)),
    ];
}

// Guarda un tercero nuevo o los cambios de uno existente. Una sola transacción.
// Devuelve ['claves' => [...]] o ['error' => mensaje].
function tercero_guardar(PDO $bd, string $digitado_por, array $entrada, bool $nuevo): array
{
    $empresa_id = empresa_codigo($bd);
    $digitado_por = substr($digitado_por, 0, 20);
    $nit = campo($entrada['nit'] ?? '');
    $c = static fn(string $k): string => campo($entrada[$k] ?? '');
    $fila_existe = static function (string $sql, array $p) use ($bd): bool {
        $st = $bd->prepare($sql);
        $st->execute($p);
        return (bool) $st->fetchColumn();
    };

    if (!preg_match('/^[0-9]{3,15}$/', $nit)) {
        return ['error' => 'Documento no válido: use entre 3 y 15 números, sin puntos ni guiones.'];
    }
    $documento_tipo = $c('documento_tipo');
    if (!$fila_existe('SELECT 1 FROM T55TIPODOCUMENTO WHERE T55Codigo = ?', [$documento_tipo])) {
        return ['error' => 'Tipo de documento no válido.'];
    }
    $tipo_persona = $c('tipo_persona');
    if ($tipo_persona !== '0' && $tipo_persona !== '1') {
        return ['error' => 'Tipo de persona no válido.'];
    }
    $campos = ['nombre' => 50, 'segundo_nombre' => 20, 'apellido' => 50, 'segundo_apellido' => 20, 'empresa_nombre' => 80, 'direccion' => 100, 'observacion' => 255, 'correo' => 50];
    foreach ($campos as $k => $max) {
        if (largo_texto($c($k)) > $max) {
            return ['error' => str_replace('{n}', (string) $max, 'Un texto supera los {n} caracteres.')];
        }
    }
    if ($tipo_persona === '0') {
        if ($c('nombre') === '') {
            return ['error' => 'Indique el nombre.'];
        }
        $empresa_nombre = '';
    } else {
        if ($c('empresa_nombre') === '') {
            return ['error' => 'Indique la razón social.'];
        }
        $empresa_nombre = $c('empresa_nombre');
    }
    $departamento = $c('departamento');
    $ciudad = $c('ciudad');
    $st = $bd->prepare('SELECT T20Nombre FROM T20CIUDAD WHERE T20CodDpto = ? AND T20Codigo = ?');
    $st->execute([$departamento, $ciudad]);
    $ciudad_nombre = $st->fetchColumn();
    if ($ciudad_nombre === false) {
        return ['error' => 'Departamento o ciudad no válidos.'];
    }
    // La dirección es obligatoria en los informes tributarios; el programa anterior la llena con el nombre de la ciudad
    $direccion = $c('direccion') === '' ? trim((string) $ciudad_nombre) : $c('direccion');
    foreach (['telefono', 'celular'] as $k) {
        if ($c($k) !== '' && !preg_match('/^[0-9 +()-]{1,30}$/', $c($k))) {
            return ['error' => 'Teléfono no válido.'];
        }
    }
    if ($c('correo') !== '' && !filter_var($c('correo'), FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'Correo no válido.'];
    }
    if ($c('sexo') !== '' && $c('sexo') !== '1' && $c('sexo') !== '2') {
        return ['error' => 'Sexo no válido.'];
    }
    $fecha_nacimiento = $c('fecha_nacimiento');
    if ($fecha_nacimiento !== '') {
        $d = DateTimeImmutable::createFromFormat('!d/m/Y', $fecha_nacimiento);
        if ($d === false || $d->format('d/m/Y') !== $fecha_nacimiento || $d > new DateTimeImmutable('today')) {
            return ['error' => 'Fecha de nacimiento no válida.'];
        }
    }
    // Códigos de régimen vistos en los datos: 0 ninguno, 1 común, 2 simplificado, 3 gran contribuyente
    if (!in_array($c('regimen'), ['0', '1', '2', '3'], true)) {
        return ['error' => 'Régimen no válido.'];
    }
    if ($c('profesion') !== '' && !$fila_existe('SELECT 1 FROM T57PROFESION WHERE T57Codigo = ?', [$c('profesion')])) {
        return ['error' => 'Profesión no válida.'];
    }
    if ($c('calificacion') !== '' && !$fila_existe('SELECT 1 FROM T15CALIFTERCERO WHERE T15Codigo = ?', [$c('calificacion')])) {
        return ['error' => 'Calificación no válida.'];
    }
    if ($c('pago') !== '' && !$fila_existe('SELECT 1 FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?', [$c('pago')])) {
        return ['error' => 'Forma de pago no válida.'];
    }
    if ($c('vendedor') !== '' && !$fila_existe("SELECT 1 FROM T625VENDEDOR WHERE T625Codigo = ? AND T625Activo = 'S'", [$c('vendedor')])) {
        return ['error' => 'Vendedor no válido.'];
    }
    $credito_limite = $c('credito_limite') === '' ? 0.0 : decimal_positivo($c('credito_limite'), true);
    if ($credito_limite === null || $credito_limite > 999999999999) {
        return ['error' => 'Cupo no válido.'];
    }
    $factura_limite = $c('factura_limite') === '' ? '0' : $c('factura_limite');
    if (!preg_match('/^(0|[1-9][0-9]{0,2})$/', $factura_limite)) {
        return ['error' => 'Cupo de facturas no válido.'];
    }
    $pais = strtoupper($c('pais') === '' ? 'CO' : $c('pais'));
    if (!preg_match('/^[A-Z]{2}$/', $pais)) {
        return ['error' => 'País no válido: use el código de dos letras.'];
    }
    $tipos = [];
    foreach ((array) ($entrada['tipos'] ?? []) as $t) {
        $t = campo($t);
        if (!$fila_existe('SELECT 1 FROM T14TIPOTERCERO WHERE T14Codigo = ?', [$t])) {
            return ['error' => 'Tipo de tercero no válido.'];
        }
        $tipos[$t] = $t;
    }

    $vacio_si_vacio = static fn(string $v): string => $v === '' ? ' ' : $v;
    $datos = [
        'T12TipoDoc' => $documento_tipo, 'T12TipoPersona' => $tipo_persona, 'T12Nombre' => $vacio_si_vacio($tipo_persona === '0' ? $c('nombre') : ''),
        'T12Nombre2' => $vacio_si_vacio($tipo_persona === '0' ? $c('segundo_nombre') : ''), 'T12Apellido' => $vacio_si_vacio($tipo_persona === '0' ? $c('apellido') : ''),
        'T12Apellido2' => $vacio_si_vacio($tipo_persona === '0' ? $c('segundo_apellido') : ''), 'T12RazonSocial' => $vacio_si_vacio($empresa_nombre),
        'T12CodDpto' => $departamento, 'T12CodCiudad' => $ciudad, 'T12Direccion' => $direccion, 'T12Telefono' => $vacio_si_vacio($c('telefono')),
        'T12Celular1' => $vacio_si_vacio($c('celular')), 'T12EMail' => $vacio_si_vacio($c('correo')), 'T12Sexo' => $vacio_si_vacio($c('sexo')), 'T12FechaNace' => $vacio_si_vacio($fecha_nacimiento),
        'T12Observacion' => $vacio_si_vacio($c('observacion')), 'T12TipoRegimen' => $c('regimen'), 'T12Profesion' => $vacio_si_vacio($c('profesion')),
        'T12CodCalifica' => $vacio_si_vacio($c('calificacion')), 'T12Cupo' => num_heredado($credito_limite, 0), 'T12CupoFacturas' => $factura_limite,
        'T12FormaPago' => $vacio_si_vacio($c('pago')), 'T12Vendedor' => $vacio_si_vacio($c('vendedor')), 'T12Pais' => $pais,
    ];

    try {
        $bd->beginTransaction();
        if ($nuevo) {
            $registro = [];
            foreach ($bd->query('SHOW COLUMNS FROM T12TERCERO')->fetchAll() as $col) {
                $registro[$col['Field']] = ' ';
            }
            $hoy = date('d/m/Y');
            $registro = array_merge($registro, $datos, [
                'T12CodEmpresa' => $empresa_id, 'T12Nit' => $nit, 'T12Dv' => nit_digito_verificacion($nit), 'T12FechaIngreso' => $hoy, 'T12Fax' => $hoy,
                'T12Saldo' => '0', 'T12ReteCompras' => '0', 'T12ReteVentas' => '0', 'T12ReteIVAComp' => '0', 'T12ReteICAComp' => '0',
                'T12ReteIVAVenta' => '0', 'T12ReteICAVenta' => '0',
            ]);
            $bd->prepare('INSERT INTO T12TERCERO (' . implode(', ', array_keys($registro)) . ') VALUES (' . implode(', ', array_fill(0, count($registro), '?')) . ')')
                ->execute(array_values($registro));
        } else {
            $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ? FOR UPDATE');
            $st->execute([$empresa_id, $nit]);
            if (!$st->fetchColumn()) {
                $bd->rollBack();
                return ['error' => 'Tercero no encontrado.'];
            }
            $conjuntos = implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($datos)));
            $bd->prepare("UPDATE T12TERCERO SET $conjuntos WHERE T12CodEmpresa = ? AND T12Nit = ?")->execute([...array_values($datos), $empresa_id, $nit]);
        }
        $bd->prepare('DELETE FROM T13TERCEROPORTIPO WHERE T13CodEmpresa = ? AND T13Nit = ?')->execute([$empresa_id, $nit]);
        $ins = $bd->prepare('INSERT INTO T13TERCEROPORTIPO (T13CodEmpresa, T13Nit, T13CodTipoTer) VALUES (?, ?, ?)');
        foreach ($tipos as $t) {
            $ins->execute([$empresa_id, $nit, $t]);
        }
        auditoria($bd, $digitado_por, 'TERCERO ' . $nit);
        $bd->commit();
    } catch (PDOException $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        if ($ex->getCode() === '23000') {
            return ['error' => 'Ya existe un tercero con ese documento.'];
        }
        error_log('sori: tercero no guardado: ' . $ex->getMessage());
        return ['error' => 'No se pudo guardar el tercero.'];
    }
    return ['claves' => ['k0' => $empresa_id, 'k1' => $nit]];
}
