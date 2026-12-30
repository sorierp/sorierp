<?php
// SORI writes: create and edit a third party (customer, supplier, employee). It follows the previous program, checked against real data:
// the check digit uses the DIAN formula, empty values are a single space, money and withholding columns start
// at 0, a person is natural (four names) or legal (one company name), and the types live in their own table.
// FILE: app/contacts/contact.php
declare(strict_types=1);

// NIT check digit: weights 3,7,13,17,... from the right, remainder of 11
function contact_checkdigit(string $tax_id): string
{
    $pesos = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];
    $sum = 0;
    foreach (array_reverse(str_split($tax_id)) as $i => $d) {
        $sum += (int) $d * $pesos[$i];
    }
    $m = $sum % 11;
    return (string) ($m < 2 ? $m : 11 - $m);
}

// Lists the form needs
function contact_options(PDO $bd, string $current_seller = ''): array
{
    $q = static fn(string $sql): array => $bd->query($sql)->fetchAll();
    // Active sellers, plus the one the third party already has so that saving does not remove it
    $sellers = $bd->prepare("SELECT T625Codigo AS codigo, IF(T625Activo = 'S', T625Nombre, CONCAT(TRIM(T625Nombre), ' (inactivo)')) AS nombre
        FROM T625VENDEDOR WHERE T625Activo = 'S' OR T625Codigo = ? ORDER BY T625Nombre");
    $sellers->execute([$current_seller]);
    $company_id = $bd->query("SELECT T10CodDpto AS departamento, T10CodCiudad AS ciudad FROM T10EMPRESA LIMIT 1")->fetch() ?: ['departamento' => '', 'ciudad' => ''];
    return [
        'documento_tipos' => $q('SELECT T55Codigo AS codigo, T55Nombre AS nombre FROM T55TIPODOCUMENTO ORDER BY CAST(T55Codigo AS UNSIGNED)'),
        'departamentos' => $q('SELECT T19Codigo AS codigo, T19Nombre AS nombre FROM T19DPTO ORDER BY T19Nombre'),
        'ciudades' => $q('SELECT T20CodDpto AS departamento, T20Codigo AS codigo, T20Nombre AS nombre FROM T20CIUDAD ORDER BY T20Nombre'),
        'profesiones' => $q('SELECT T57Codigo AS codigo, T57Nombre AS nombre FROM T57PROFESION ORDER BY CAST(T57Codigo AS UNSIGNED)'),
        'calificaciones' => $q('SELECT T15Codigo AS codigo, T15Nombre AS nombre FROM T15CALIFTERCERO ORDER BY CAST(T15Codigo AS UNSIGNED)'),
        'tipos' => $q('SELECT T14Codigo AS codigo, T14Nombre AS nombre FROM T14TIPOTERCERO ORDER BY CAST(T14Codigo AS UNSIGNED)'),
        'pagos' => $q('SELECT T616Codigo AS codigo, T616Nombre AS nombre FROM T616TIPOFORMAPAGO ORDER BY CAST(T616Codigo AS UNSIGNED)'),
        'vendedores' => $sellers->fetchAll(),
        'empresa' => ['departamento' => trim((string) $company_id['departamento']), 'ciudad' => trim((string) $company_id['ciudad'])],
    ];
}

// A third party with its types, shaped like the form fields. Null if it does not exist.
function contact_read(PDO $bd, string $company_id, string $tax_id): ?array
{
    $st = $bd->prepare('SELECT * FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $tax_id]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $t = static fn(string $c): string => trim((string) $r[$c]);
    $st = $bd->prepare('SELECT T13CodTipoTer FROM T13TERCEROPORTIPO WHERE T13CodEmpresa = ? AND T13Nit = ?');
    $st->execute([$company_id, $tax_id]);
    // Older data holds companies with only their business name, as a natural person or without document type
    $company_only = $t('T12Nombre') === '' && $t('T12RazonSocial') !== '';
    $person_type = $company_only ? '1' : $t('T12TipoPersona');
    return [
        'nit' => $t('T12Nit'), 'digito_verificacion' => $t('T12Dv'),
        'documento_tipo' => $t('T12TipoDoc') !== '' ? $t('T12TipoDoc') : ($person_type === '1' ? '31' : '13'), 'tipo_persona' => $person_type,
        'nombre' => $t('T12Nombre'), 'segundo_nombre' => $t('T12Nombre2'), 'apellido' => $t('T12Apellido'), 'segundo_apellido' => $t('T12Apellido2'),
        'empresa_nombre' => $t('T12RazonSocial'), 'departamento' => $t('T12CodDpto'), 'ciudad' => $t('T12CodCiudad'), 'direccion' => $t('T12Direccion'),
        'telefono' => $t('T12Telefono'), 'celular' => $t('T12Celular1'), 'correo' => $t('T12EMail'), 'sexo' => $t('T12Sexo'),
        'fecha_nacimiento' => $t('T12FechaNace'), 'observacion' => $t('T12Observacion'), 'regimen' => $t('T12TipoRegimen'),
        'profesion' => $t('T12Profesion'), 'calificacion' => $t('T12CodCalifica'), 'credito_limite' => $t('T12Cupo'), 'factura_limite' => $t('T12CupoFacturas'),
        'pago' => $t('T12FormaPago'), 'vendedor' => $t('T12Vendedor'), 'pais' => $t('T12Pais'),
        'tipos' => array_map('trim', $st->fetchAll(PDO::FETCH_COLUMN)),
    ];
}

// Save a new third party or the changes of an existing one. One transaction.
// Returns ['claves' => [...]] or ['error' => message].
function contact_save(PDO $bd, string $typed_by, array $input, bool $fresh_item): array
{
    $company_id = company_code($bd);
    $tax_id = field($input['nit'] ?? '');
    $c = static fn(string $k): string => field($input[$k] ?? '');
    $row_exists = static function (string $sql, array $p) use ($bd): bool {
        $st = $bd->prepare($sql);
        $st->execute($p);
        return (bool) $st->fetchColumn();
    };

    // The rule is for new third parties only: an existing one, maybe imported with a hyphen or letters, is looked up below
    if ($fresh_item && !preg_match('/^[0-9]{3,15}$/D', $tax_id)) {
        return ['error' => 'Documento no válido: use entre 3 y 15 números, sin puntos ni guiones.'];
    }
    $document_type = $c('documento_tipo');
    if (!$row_exists('SELECT 1 FROM T55TIPODOCUMENTO WHERE T55Codigo = ?', [$document_type])) {
        return ['error' => 'Tipo de documento no válido.'];
    }
    $person_type = $c('tipo_persona');
    if ($person_type !== '0' && $person_type !== '1') {
        return ['error' => 'Tipo de persona no válido.'];
    }
    $fields = ['nombre' => 50, 'segundo_nombre' => 20, 'apellido' => 50, 'segundo_apellido' => 20, 'empresa_nombre' => 80, 'direccion' => 100, 'observacion' => 255, 'correo' => 50];
    foreach ($fields as $k => $max) {
        if (text_len($c($k)) > $max) {
            return ['error' => str_replace('{n}', (string) $max, 'Un texto supera los {n} caracteres.')];
        }
    }
    if ($person_type === '0') {
        if ($c('nombre') === '') {
            return ['error' => 'Indique el nombre.'];
        }
        $company_name = '';
    } else {
        if ($c('empresa_nombre') === '') {
            return ['error' => 'Indique la razón social.'];
        }
        $company_name = $c('empresa_nombre');
    }
    $department = $c('departamento');
    $city = $c('ciudad');
    $st = $bd->prepare('SELECT T20Nombre FROM T20CIUDAD WHERE T20CodDpto = ? AND T20Codigo = ?');
    $st->execute([$department, $city]);
    $city_name = $st->fetchColumn();
    // An existing third party may keep a city that is not in the list
    if ($city_name === false && !$fresh_item
        && $row_exists('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ? AND TRIM(T12CodDpto) = ? AND TRIM(T12CodCiudad) = ?', [$company_id, $tax_id, $department, $city])) {
        $city_name = '';
    }
    if ($city_name === false) {
        return ['error' => 'Departamento o ciudad no válidos.'];
    }
    // The address is required in tax reports; the previous program fills it with the city name
    $address = $c('direccion') === '' ? trim((string) $city_name) : $c('direccion');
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
    $birth_date = $c('fecha_nacimiento');
    if ($birth_date !== '') {
        $d = DateTimeImmutable::createFromFormat('!d/m/Y', $birth_date);
        if ($d === false || $d->format('d/m/Y') !== $birth_date || $d > new DateTimeImmutable('today')) {
            return ['error' => 'Fecha de nacimiento no válida.'];
        }
    }
    // Regime codes seen in the data: 0 none, 1 common, 2 simplified, 3 large taxpayer
    // A code from older data stays valid for the third party that already has it
    if (!in_array($c('regimen'), ['0', '1', '2', '3'], true)
        && ($fresh_item || !$row_exists('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ? AND TRIM(T12TipoRegimen) = ?', [$company_id, $tax_id, $c('regimen')]))) {
        return ['error' => 'Régimen no válido.'];
    }
    if ($c('profesion') !== '' && !$row_exists('SELECT 1 FROM T57PROFESION WHERE T57Codigo = ?', [$c('profesion')])) {
        return ['error' => 'Profesión no válida.'];
    }
    if ($c('calificacion') !== '' && !$row_exists('SELECT 1 FROM T15CALIFTERCERO WHERE T15Codigo = ?', [$c('calificacion')])) {
        return ['error' => 'Calificación no válida.'];
    }
    if ($c('pago') !== '' && !$row_exists('SELECT 1 FROM T616TIPOFORMAPAGO WHERE T616Codigo = ?', [$c('pago')])) {
        return ['error' => 'Forma de pago no válida.'];
    }
    // An inactive seller is accepted only if the third party already has it
    if ($c('vendedor') !== '' && !$row_exists("SELECT 1 FROM T625VENDEDOR WHERE T625Codigo = ? AND T625Activo = 'S'", [$c('vendedor')])
        && ($fresh_item || !$row_exists('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ? AND TRIM(T12Vendedor) = ?', [$company_id, $tax_id, $c('vendedor')]))) {
        return ['error' => 'Vendedor no válido.'];
    }
    $credit_limit = $c('credito_limite') === '' ? 0.0 : (preg_match('/^\d{1,12}(\.\d+)?$/D', $c('credito_limite')) && !thousands_point($c('credito_limite')) ? round((float) $c('credito_limite'), 2) : null);
    if ($credit_limit === null || $credit_limit > 999999999999) {
        return ['error' => 'Cupo no válido.'];
    }
    $invoice_limit = $c('factura_limite') === '' ? '0' : $c('factura_limite');
    if (!preg_match('/^(0|[1-9][0-9]{0,2})$/', $invoice_limit)) {
        return ['error' => 'Cupo de facturas no válido.'];
    }
    $country = strtoupper($c('pais') === '' ? 'CO' : $c('pais'));
    if (!preg_match('/^[A-Z]{2}$/', $country)) {
        return ['error' => 'País no válido: use el código de dos letras.'];
    }
    $types = [];
    foreach ((array) ($input['tipos'] ?? []) as $t) {
        $t = field($t);
        if (!$row_exists('SELECT 1 FROM T14TIPOTERCERO WHERE T14Codigo = ?', [$t])) {
            return ['error' => 'Tipo de tercero no válido.'];
        }
        $types[$t] = $t;
    }

    $empty_if_empty = static fn(string $v): string => $v === '' ? ' ' : $v;
    $data = [
        'T12TipoDoc' => $document_type, 'T12TipoPersona' => $person_type, 'T12Nombre' => $empty_if_empty($person_type === '0' ? $c('nombre') : ''),
        'T12Nombre2' => $empty_if_empty($person_type === '0' ? $c('segundo_nombre') : ''), 'T12Apellido' => $empty_if_empty($person_type === '0' ? $c('apellido') : ''),
        'T12Apellido2' => $empty_if_empty($person_type === '0' ? $c('segundo_apellido') : ''), 'T12RazonSocial' => $empty_if_empty($company_name),
        'T12CodDpto' => $empty_if_empty($department), 'T12CodCiudad' => $empty_if_empty($city), 'T12Direccion' => $empty_if_empty($address), 'T12Telefono' => $empty_if_empty($c('telefono')),
        'T12Celular1' => $empty_if_empty($c('celular')), 'T12EMail' => $empty_if_empty($c('correo')), 'T12Sexo' => $empty_if_empty($c('sexo')), 'T12FechaNace' => $empty_if_empty($birth_date),
        'T12Observacion' => $empty_if_empty($c('observacion')), 'T12TipoRegimen' => $c('regimen'), 'T12Profesion' => $empty_if_empty($c('profesion')),
        'T12CodCalifica' => $empty_if_empty($c('calificacion')), 'T12Cupo' => num_legacy($credit_limit, 2), 'T12CupoFacturas' => $invoice_limit,
        'T12FormaPago' => $empty_if_empty($c('pago')), 'T12Vendedor' => $empty_if_empty($c('vendedor')), 'T12Pais' => $country,
    ];

    try {
        $bd->beginTransaction();
        if ($fresh_item) {
            $registry_row = [];
            foreach ($bd->query('SHOW COLUMNS FROM T12TERCERO')->fetchAll() as $col) {
                $registry_row[$col['Field']] = ' ';
            }
            $today = date('d/m/Y');
            $registry_row = array_merge($registry_row, $data, [
                'T12CodEmpresa' => $company_id, 'T12Nit' => $tax_id, 'T12Dv' => contact_checkdigit($tax_id), 'T12FechaIngreso' => $today, 'T12Fax' => $today,
                'T12Saldo' => '0', 'T12ReteCompras' => '0', 'T12ReteVentas' => '0', 'T12ReteIVAComp' => '0', 'T12ReteICAComp' => '0',
                'T12ReteIVAVenta' => '0', 'T12ReteICAVenta' => '0',
            ]);
            $bd->prepare('INSERT INTO T12TERCERO (' . implode(', ', array_keys($registry_row)) . ') VALUES (' . implode(', ', array_fill(0, count($registry_row), '?')) . ')')
                ->execute(array_values($registry_row));
        } else {
            $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ? FOR UPDATE');
            $st->execute([$company_id, $tax_id]);
            if (!$st->fetchColumn()) {
                $bd->rollBack();
                return ['error' => 'Tercero no encontrado.'];
            }
            $sets = implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($data)));
            $bd->prepare("UPDATE T12TERCERO SET $sets WHERE T12CodEmpresa = ? AND T12Nit = ?")->execute([...array_values($data), $company_id, $tax_id]);
        }
        $bd->prepare('DELETE FROM T13TERCEROPORTIPO WHERE T13CodEmpresa = ? AND T13Nit = ?')->execute([$company_id, $tax_id]);
        $ins = $bd->prepare('INSERT INTO T13TERCEROPORTIPO (T13CodEmpresa, T13Nit, T13CodTipoTer) VALUES (?, ?, ?)');
        foreach ($types as $t) {
            $ins->execute([$company_id, $tax_id, $t]);
        }
        audit($bd, $typed_by, 'TERCERO ' . $tax_id);
        $bd->commit();
    } catch (PDOException $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        if ($ex->getCode() === '23000') {
            return ['error' => 'Ya existe un tercero con ese documento.'];
        }
        error_log('ERROR: [1/2] third party not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el tercero.'];
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $tax_id]];
}
