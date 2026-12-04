<?php
// Company data printed on invoices: read and save the single T10EMPRESA row.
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
    audit($bd, substr($typed_by, 0, 20), 'Datos de la empresa actualizados');
    return ['ok' => true];
}
