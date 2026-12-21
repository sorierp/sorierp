<?php
// Single-table modules: Tables, Schedules and Maintenance. Create, edit and delete with the same logic.
// FILE: app/extras/registry/registry.php

// Each field: [column, label, length, class]. Class: clave, texto, opcional, num, fecha, fecha_opcional, tercero, consecutivo, suma,
// an options list, or automatic (empresa, hoy, ahora, hora). Keys are: clave, empresa, tercero, hoy, ahora and consecutivo.
const REGISTRY = [
    'tablas' => [
        'tabla' => 'T817MESA', 'titulo' => 'mesa',
        'campos' => [
            ['T817CodAmbiente', 'Ambiente', 5, 'clave'], ['T817CodZona', 'Zona', 5, 'clave'],
            ['T817Codigo', 'Código', 5, 'clave'], ['T817Nombre', 'Nombre', 255, 'texto'],
        ],
    ],
    'horarios' => [
        'tabla' => 'T640CONTROLHORARIO', 'titulo' => 'registro de horario', 'sin_editar' => true,
        'campos' => [
            ['T640CodEmpresa', 'Empresa', 5, 'empresa'], ['T640Nit', 'Documento del empleado', 15, 'tercero'],
            ['T640Fecha', 'Fecha', 10, 'hoy'], ['T640Hora', 'Hora', 10, 'ahora'],
            ['T640Evento', 'Evento', 100, ['ENTRADA', 'SALIDA']],
        ],
    ],
    'mantenimiento' => [
        'tabla' => 'T683ORDENMANTENIM', 'titulo' => 'orden de mantenimiento', 'suma' => ['T683ValorTotal', 'T683ValorManoInt', 'T683ValorMaterial'],
        'campos' => [
            ['T683CodEmpresa', 'Empresa', 5, 'empresa'], ['T683Numero', 'Número', 10, 'consecutivo'],
            ['T683Fecha', 'Fecha', 10, 'fecha'], ['T683Hora', 'Hora', 10, 'hora'],
            ['T683CodArea', 'Área', 10, 'opcional'], ['T683CodCentro', 'Centro', 20, 'opcional'], ['T683CodConcepto', 'Equipo o concepto', 20, 'opcional'],
            ['T683CodSolicita', 'Solicitado por', 20, 'opcional'], ['T683CodTecnico1', 'Técnico', 20, 'opcional'],
            ['T683Estado', 'Estado', 20, 'opcional'], ['T683Observacion', 'Observación', 255, 'opcional'],
            ['T683ObservacionTecnico', 'Observación del técnico', 255, 'opcional'], ['T683FechaEntrega', 'Fecha de entrega', 10, 'fecha_opcional'],
            ['T683ValorManoInt', 'Mano de obra', 20, 'num'], ['T683ValorMaterial', 'Materiales', 20, 'num'], ['T683ValorTotal', 'Total', 20, 'suma'],
        ],
    ],
];

// Current row by its keys, or null
function registry_read(PDO $bd, string $module, array $keys): ?array
{
    $def = REGISTRY[$module];
    $where = [];
    $values = [];
    foreach (registry_keys($def) as $i => $col) {
        $where[] = "$col = ?";
        $values[] = $keys[$i] ?? '';
    }
    $st = $bd->prepare("SELECT * FROM {$def['tabla']} WHERE " . implode(' AND ', $where));
    $st->execute($values);
    return $st->fetch() ?: null;
}

// Columns that identify the row: those of class clave, empresa, tercero, hoy, ahora and consecutivo
function registry_keys(array $def): array
{
    return array_column(array_filter($def['campos'], static fn($c): bool => in_array($c[3], ['clave', 'empresa', 'tercero', 'hoy', 'ahora', 'consecutivo'], true)), 0);
}

function registry_save(PDO $bd, string $user, string $module, array $input, bool $fresh_item): array
{
    $def = REGISTRY[$module];
    $company = company_code($bd);
    $row = [];
    foreach ($def['campos'] as [$col, $label, $length, $kind]) {
        $value = field($input[$col] ?? '');
        $row[$col] = match (true) {
            $kind === 'empresa' => $company,
            $kind === 'hoy' => date('d/m/Y'),
            $kind === 'ahora', $kind === 'hora' => date('H:i:s'),
            $kind === 'consecutivo' => $fresh_item ? '' : $value,
            $kind === 'suma' => '',
            $kind === 'fecha_opcional' && $value === '' => ' ',
            default => $value,
        };
        if (in_array($kind, ['clave', 'texto', 'tercero', 'fecha'], true) && $row[$col] === '') {
            return ['error' => "Indique: $label."];
        }
        if ($kind === 'consecutivo' && !$fresh_item && $row[$col] === '') {
            return ['error' => 'Falta el número del registro.'];
        }
        if (is_array($kind) && !in_array($row[$col], $kind, true)) {
            return ['error' => "$label no válido."];
        }
        if (text_len($row[$col]) > $length) {
            return ['error' => "$label supera los $length caracteres."];
        }
        if ($kind === 'clave' && !preg_match('/^[A-Za-z0-9]+$/', $row[$col])) {
            return ['error' => "$label: use solo letras y números."];
        }
        if (($kind === 'fecha' || ($kind === 'fecha_opcional' && trim($row[$col]) !== ''))
            && (($f = DateTime::createFromFormat('d/m/Y', $row[$col])) === false || $f->format('d/m/Y') !== $row[$col])) {
            return ['error' => "$label no válida: use dd/mm/aaaa."];
        }
        if ($kind === 'num') {
            $number = money_pos($value === '' ? '0' : $value, true);
            if ($number === null) {
                return ['error' => "$label no válido."];
            }
            $row[$col] = num_legacy($number, 2);
        }
        if ($kind === 'tercero') {
            $st = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
            $st->execute([$company, $row[$col]]);
            if (!$st->fetchColumn()) {
                return ['error' => 'No existe un tercero con ese documento.'];
            }
        }
    }
    if ($module === 'mantenimiento' && trim($row['T683FechaEntrega']) !== '') {
        $start = DateTimeImmutable::createFromFormat('!d/m/Y', $row['T683Fecha']);
        $delivery = DateTimeImmutable::createFromFormat('!d/m/Y', $row['T683FechaEntrega']);
        if ($delivery < $start) {
            return ['error' => 'La fecha de entrega no puede ser anterior a la fecha de la orden.'];
        }
    }
    if (isset($def['suma'])) {
        [$total, $a, $b] = $def['suma'];
        $amount = round((float) $row[$a] + (float) $row[$b], 2);
        if ($amount > MONEY_MAX) {
            return ['error' => 'El total de la orden supera ' . MONEY_LIMIT . '.'];
        }
        $row[$total] = num_legacy($amount, 2);
    }
    $keys = registry_keys($def);
    // A new number is computed and saved under the same lock, so two people do not take the same one
    if ((int) $bd->query("SELECT GET_LOCK('sori_registro', 5)")->fetchColumn() !== 1) {
        return ['error' => 'No se pudo bloquear el registro. Intente de nuevo.'];
    }
    try {
        foreach ($def['campos'] as [$col, , , $kind]) {
            if ($kind === 'consecutivo' && $fresh_item) {
                $row[$col] = (string) $bd->query("SELECT COALESCE(MAX(CAST($col AS UNSIGNED)), 0) + 1 FROM {$def['tabla']}")->fetchColumn();
            }
        }
        $exists = registry_read($bd, $module, array_map(static fn($c) => $row[$c], $keys)) !== null;
        if ($fresh_item && $exists) {
            return ['error' => 'Ya existe un registro con esos datos.'];
        }
        if (!$fresh_item && !$exists) {
            return ['error' => 'El registro no existe.'];
        }
        if ($fresh_item) {
            $st = $bd->prepare("INSERT INTO {$def['tabla']} (" . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')');
            $st->execute(array_values($row));
        } else {
            // The time of creation stays
            $created = array_column(array_filter($def['campos'], static fn($c): bool => $c[3] === 'hora'), 0);
            $changes = array_diff_key($row, array_flip([...$keys, ...$created]));
            $st = $bd->prepare("UPDATE {$def['tabla']} SET " . implode(',', array_map(static fn($c) => "$c = ?", array_keys($changes)))
                . ' WHERE ' . implode(' AND ', array_map(static fn($c) => "$c = ?", $keys)));
            $st->execute([...array_values($changes), ...array_map(static fn($c) => $row[$c], $keys)]);
        }
    } finally {
        $bd->query("SELECT RELEASE_LOCK('sori_registro')")->fetchColumn();
    }
    audit($bd, $user, 'MODULO ' . $def['tabla'], $fresh_item ? '1' : '2');
    $k = [];
    foreach ($keys as $i => $c) {
        $k["k$i"] = $row[$c];
    }
    return ['claves' => $k];
}

function registry_delete(PDO $bd, string $user, string $module, array $keys): bool
{
    $def = REGISTRY[$module];
    $cols = registry_keys($def);
    $st = $bd->prepare("DELETE FROM {$def['tabla']} WHERE " . implode(' AND ', array_map(static fn($c) => "$c = ?", $cols)));
    $st->execute(array_map(static fn($i) => $keys[$i] ?? '', array_keys($cols)));
    if ($st->rowCount() === 0) {
        return false;
    }
    audit($bd, $user, 'MODULO ' . $def['tabla'], '4');
    return true;
}
