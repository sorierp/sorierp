<?php
// Company data printed on invoices: read and save the single T10EMPRESA row.
// Numbering resolutions of a prefix: read and save T704RANGOFACTURA.
// FILE: app/core/company.php

const COMPANY_FIELDS = [
    'T10Nombre' => 100, 'T10Nit' => 20, 'T10Direccion' => 100, 'T10Telefono' => 30, 'T10EMail' => 50,
    'T10WebSite' => 50, 'T10Resolucion' => 255, 'T10ObservacionFact1' => 255, 'T10ObservacionFact2' => 255,
];

function company_read(PDO $bd, string $company_id): ?array
{
    $st = $bd->prepare('SELECT * FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st->execute([$company_id]);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

// Save the company data. Returns ['ok' => true] or ['error' => message].
function company_save(PDO $bd, string $company_id, string $typed_by, array $input): array
{
    $values = [];
    foreach (COMPANY_FIELDS as $column => $max) {
        $values[$column] = field($input[$column] ?? '');
        if (text_len($values[$column]) > $max) {
            return ['error' => 'Un dato es demasiado largo.'];
        }
    }
    if ($values['T10Nombre'] === '') {
        return ['error' => 'Escriba el nombre de la empresa.'];
    }
    if (!preg_match('/^[0-9A-Za-z.-]{3,20}$/', $values['T10Nit'])) {
        return ['error' => 'El NIT no es válido.'];
    }
    if ($values['T10EMail'] !== '' && !filter_var($values['T10EMail'], FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'El correo no es válido.'];
    }
    $set = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($values)));
    $st = $bd->prepare("UPDATE T10EMPRESA SET $set WHERE T10CodEmpresa = ?");
    $st->execute([...array_values($values), $company_id]);
    $saved = company_read($bd, $company_id);
    foreach ($values as $column => $value) {
        if ($saved === null || trim((string) $saved[$column]) !== $value) {
            return ['error' => 'No se pudo guardar. Los datos no cambiaron.'];
        }
    }
    audit($bd, $typed_by, 'Datos de la empresa actualizados');
    return ['ok' => true];
}

// One resolution of a prefix, or null
function resolution_read(PDO $bd, string $prefix, string $number): ?array
{
    $st = $bd->prepare('SELECT * FROM T704RANGOFACTURA WHERE T704CodEmpresa = ? AND T704CodPrefijo = ? AND T704Resolucion = ?');
    $st->execute([company_code($bd), $prefix, $number]);
    return $st->fetch() ?: null;
}

// Save a resolution. 'actual' is the number of the one being corrected, empty for a new one.
// Returns ['ok' => true] or ['error' => message].
function resolution_save(PDO $bd, string $typed_by, string $prefix, array $input): array
{
    $current = field($input['actual'] ?? '');
    $values = [];
    foreach (['T704Resolucion' => 100, 'T704FechaIni' => 10, 'T704FechaFin' => 10, 'T704NumeroIni' => 10, 'T704NumeroFin' => 10, 'T704Avisar' => 10, 'T704Observacion' => 255] as $column => $max) {
        $values[$column] = field($input[$column] ?? '');
        if (text_len($values[$column]) > $max) {
            return ['error' => 'Un dato es demasiado largo.'];
        }
    }
    if ($values['T704Resolucion'] === '') {
        return ['error' => 'Escriba el número de la resolución.'];
    }
    $dates = [];
    foreach (['T704FechaIni', 'T704FechaFin'] as $column) {
        $date = DateTimeImmutable::createFromFormat('!d/m/Y', $values[$column]);
        if (!$date || $date->format('d/m/Y') !== $values[$column]) {
            return ['error' => 'Fecha no válida: use dd/mm/aaaa.'];
        }
        $dates[] = $date;
    }
    if ($dates[1] < $dates[0]) {
        return ['error' => 'La fecha final no puede ser anterior a la inicial.'];
    }
    $values['T704Avisar'] = $values['T704Avisar'] === '' ? '0' : $values['T704Avisar'];
    foreach (['T704NumeroIni', 'T704NumeroFin', 'T704Avisar'] as $column) {
        if (!preg_match('/^[0-9]+$/D', $values[$column])) {
            return ['error' => 'Los números del rango y del aviso deben ser enteros.'];
        }
        $values[$column] = (string) (int) $values[$column];
    }
    if ((int) $values['T704NumeroIni'] < 1 || (int) $values['T704NumeroFin'] < (int) $values['T704NumeroIni']) {
        return ['error' => 'El número final no puede ser menor que el inicial, y el inicial debe ser 1 o más.'];
    }
    $values['T704Observacion'] = $values['T704Observacion'] === '' ? ' ' : $values['T704Observacion'];
    $st = $bd->prepare('SELECT 1 FROM T629PREFIJO WHERE T629Codigo = ?');
    $st->execute([$prefix]);
    if (!$st->fetchColumn() || ($current !== '' && resolution_read($bd, $prefix, $current) === null)) {
        return ['error' => 'El registro no existe.'];
    }
    $row = $values + ['T704CodEmpresa' => company_code($bd), 'T704CodPrefijo' => $prefix];
    $set = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($row)));
    try {
        if ($current === '') {
            $bd->prepare("INSERT INTO T704RANGOFACTURA SET $set")->execute(array_values($row));
        } else {
            $bd->prepare("UPDATE T704RANGOFACTURA SET $set WHERE T704CodEmpresa = ? AND T704CodPrefijo = ? AND T704Resolucion = ?")
                ->execute([...array_values($row), $row['T704CodEmpresa'], $prefix, $current]);
        }
    } catch (PDOException $ex) {
        if ($ex->getCode() !== '23000') {
            throw $ex;
        }
        return ['error' => 'Ese prefijo ya tiene una resolución con ese número.'];
    }
    audit($bd, $typed_by, 'Resolución ' . $values['T704Resolucion'] . ' del prefijo ' . $prefix, $current === '' ? '1' : '2');
    return ['ok' => true];
}
