<?php
// SORI writes: the recipe of a product, the list of input items it is made of.
// It only stores the recipe; it does not move stock.
// FILE: app/products/recipe.php
declare(strict_types=1);

// The input lines of a product
function recipe_list(PDO $bd, string $company_id, string $code): array
{
    $st = $bd->prepare('SELECT r.T655ConceptoReceta AS insumo, r.T655Cantidad AS cantidad, r.T655Observacion AS observacion,
            (SELECT TRIM(p.T603Nombre) FROM T603CONCEPTO p WHERE p.T603CodEmpresa = r.T655CodEmpresa AND p.T603Codigo = r.T655ConceptoReceta
              ORDER BY p.T603CodTemporada LIMIT 1) AS nombre
        FROM T655CONCEPTORECETA r WHERE r.T655CodEmpresa = ? AND r.T655CodConcepto = ? ORDER BY r.T655ConceptoReceta');
    $st->execute([$company_id, $code]);
    return $st->fetchAll();
}

// Add or change one input line. Returns ['ok' => true] or ['error' => message].
function recipe_add(PDO $bd, string $typed_by, string $code, array $input): array
{
    $company_id = company_code($bd);
    $item = field($input['insumo'] ?? '');
    $qty = decimal_pos(field($input['cantidad'] ?? ''), exact: true);
    $note = field($input['observacion'] ?? '');
    $lookup = $bd->prepare('SELECT T603Codigo FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? LIMIT 1');
    $lookup->execute([$company_id, $code]);
    $code = $lookup->fetchColumn();
    if ($code === false) {
        return ['error' => 'Producto no encontrado.'];
    }
    $lookup->execute([$company_id, $item]);
    $item = $lookup->fetchColumn();
    if ($item === false || $item === '') {
        return ['error' => 'El insumo no existe. Escriba el código de un producto.'];
    }
    if ($item === $code) {
        return ['error' => 'Un producto no puede ser insumo de sí mismo.'];
    }
    if ($qty === null || $qty > 999999) {
        return ['error' => 'Indique una cantidad positiva de hasta 999999 con máximo dos decimales.'];
    }
    if (text_len($note) > 255) {
        return ['error' => 'La observación supera los 255 caracteres.'];
    }
    $bd->prepare('INSERT INTO T655CONCEPTORECETA (T655CodEmpresa, T655CodConcepto, T655ConceptoReceta, T655Cantidad, T655Valor, T655Observacion) VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE T655Cantidad = VALUES(T655Cantidad), T655Valor = VALUES(T655Valor), T655Observacion = VALUES(T655Observacion)')
        ->execute([$company_id, $code, $item, num_legacy($qty, 2), '0', $note === '' ? ' ' : $note]);
    audit($bd, $typed_by, 'RECETA ' . $code . ' INSUMO ' . $item);
    return ['ok' => true];
}

// Remove one input line
function recipe_remove(PDO $bd, string $typed_by, string $code, string $item): void
{
    $bd->prepare('DELETE FROM T655CONCEPTORECETA WHERE T655CodEmpresa = ? AND T655CodConcepto = ? AND T655ConceptoReceta = ?')
        ->execute([company_code($bd), $code, $item]);
    audit($bd, $typed_by, 'BORRADO RECETA ' . $code . ' INSUMO ' . $item, '3');
}
