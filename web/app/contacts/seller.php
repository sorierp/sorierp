<?php
// SORI writes: create and edit a seller. A seller is never deleted because invoices keep its code; it is deactivated.
// FILE: app/contacts/seller.php
declare(strict_types=1);

function seller_read(PDO $bd, string $code): ?array
{
    $st = $bd->prepare("SELECT TRIM(T625Codigo) AS codigo, TRIM(COALESCE(T625Nombre, '')) AS nombre, TRIM(COALESCE(T625Documento, '')) AS documento,
            COALESCE(T625Activo, 'N') AS activo
        FROM T625VENDEDOR WHERE T625Codigo = ?");
    $st->execute([$code]);
    return $st->fetch() ?: null;
}

// Returns ['claves' => [...]] or ['error' => message]. The code of an existing seller is not changed.
function seller_save(PDO $bd, string $typed_by, array $input, bool $new): array
{
    $code = field($input['codigo'] ?? '');
    $name = field($input['nombre'] ?? '');
    $document = field($input['documento'] ?? '');
    $active = field($input['activo'] ?? '') === 'S' ? 'S' : 'N';
    if ($new && !preg_match('/^[0-9A-Za-z]{1,5}$/', $code)) {
        return ['error' => 'El código admite de 1 a 5 letras o números.'];
    }
    if ($name === '' || text_len($name) > 30) {
        return ['error' => 'Escriba el nombre, de máximo 30 caracteres.'];
    }
    if (text_len($document) > 20) {
        return ['error' => 'El documento admite máximo 20 caracteres.'];
    }
    $values = [$name, $document === '' ? ' ' : $document, $active, $code];
    if (!$new) {
        $bd->prepare('UPDATE T625VENDEDOR SET T625Nombre = ?, T625Documento = ?, T625Activo = ? WHERE T625Codigo = ?')->execute($values);
    } else {
        try {
            $bd->prepare('INSERT INTO T625VENDEDOR (T625Nombre, T625Documento, T625Activo, T625Codigo) VALUES (?, ?, ?, ?)')->execute($values);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            return ['error' => 'Ya existe un vendedor con ese código.'];
        }
    }
    audit($bd, substr($typed_by, 0, 20), ($new ? 'Vendedor creado ' : 'Vendedor actualizado ') . $code);
    return ['claves' => ['k0' => $code]];
}
