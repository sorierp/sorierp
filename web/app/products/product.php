<?php
// SORI writes: create and edit a product or service (a "concept"). It follows the previous program, checked against real data:
// the item has a type (warehouse item or service), an accounting group (a row in T623), up to five price lists
// (T630, the price includes tax) and starts with cost 0. Purchases maintain the cost.
// FILE: app/products/product.php
declare(strict_types=1);

const SEASON_GENERAL = '1';
const PRICE_LISTS = ['1', '2', '3', '4', '5'];

// Lists the form needs
function product_options(PDO $bd): array
{
    return [
        'grupos' => $bd->query('SELECT T621Codigo AS codigo, T621Nombre AS nombre FROM T621GRUPOCONTAB ORDER BY CAST(T621Codigo AS UNSIGNED)')->fetchAll(),
        'iva_tipos' => $bd->query('SELECT T641Codigo AS codigo, T641Nombre AS nombre FROM T641TIPOIVA ORDER BY CAST(T641Codigo AS UNSIGNED)')->fetchAll(),
    ];
}

// A product with its prices, shaped like the form fields. Null if it does not exist.
function product_read(PDO $bd, string $company_id, string $code): ?array
{
    $st = $bd->prepare('SELECT * FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? AND T603CodTemporada = ?');
    $st->execute([$company_id, $code, SEASON_GENERAL]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $st = $bd->prepare('SELECT T630Codigo AS lista_precios, T630Valor AS valor, T630ValorIVA AS iva, T630CodTipoIVA AS tipo FROM T630LISTAVALORES WHERE T630CodEmpresa = ? AND T630CodTemporada = ? AND T630CodConcepto = ? ORDER BY CAST(T630Codigo AS UNSIGNED), T630Codigo');
    $st->execute([$company_id, SEASON_GENERAL, $code]);
    $prices = [];
    $vat_type = '0';
    $vat_percent = '0';
    foreach ($st->fetchAll() as $p) {
        // The tax shown is the one of list 1, or of the first list of the item
        if (!$prices) {
            $vat_type = trim($p['tipo']);
            $vat_percent = trim($p['iva']);
        }
        $prices[trim($p['lista_precios'])] = trim($p['valor']);
    }
    $st = $bd->prepare('SELECT T623CodGrupo FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ? ORDER BY T623CodGrupo LIMIT 1');
    $st->execute([$company_id, $code]);
    return [
        'codigo' => trim($r['T603Codigo']), 'nombre' => trim($r['T603Nombre']), 'tipo' => trim($r['T603Tipo']), 'grupo' => trim((string) $st->fetchColumn()),
        'activo' => trim($r['T603Imprimir']), 'precio_libre' => trim($r['T603ActivaValor']), 'allows_descuento' => trim($r['T603ActivaDescuento']),
        'iva_tipo' => $vat_type, 'iva_porcentaje' => $vat_percent, 'precio' => $prices,
    ];
}

// Save a new product or the changes of an existing one. One transaction.
// Returns ['claves' => [...]] or ['error' => message].
function product_save(PDO $bd, string $typed_by, array $input, bool $fresh_item): array
{
    $company_id = company_code($bd);
    $c = static fn(string $k): string => field($input[$k] ?? '');
    $row_exists = static function (string $sql, array $p) use ($bd): bool {
        $st = $bd->prepare($sql);
        $st->execute($p);
        return (bool) $st->fetchColumn();
    };

    $code = $c('codigo');
    // The rule is for new codes only: an existing item, maybe imported with other characters, is looked up below
    if ($fresh_item && !preg_match('/^[A-Za-z0-9._-]{1,20}$/', $code)) {
        return ['error' => 'Código no válido: use hasta 20 letras, números, punto, guion o guion bajo.'];
    }
    if ($c('nombre') === '') {
        return ['error' => 'Indique el nombre.'];
    }
    if (text_len($c('nombre')) > 255) {
        return ['error' => str_replace('{n}', '255', 'Un texto supera los {n} caracteres.')];
    }
    $type = $c('tipo');
    if ($type !== '1' && $type !== '2') {
        return ['error' => 'Tipo no válido.'];
    }
    $group = $c('grupo');
    if (!$row_exists('SELECT 1 FROM T621GRUPOCONTAB WHERE T621Codigo = ?', [$group])) {
        return ['error' => 'Grupo contable no válido.'];
    }
    $vat_type = $c('iva_tipo');
    if (!$row_exists('SELECT 1 FROM T641TIPOIVA WHERE T641Codigo = ?', [$vat_type])) {
        return ['error' => 'Tipo de IVA no válido.'];
    }
    // The rate applies only to taxed items
    $rate = '0';
    if ($vat_type === '0') {
        $p = decimal_pos($c('iva_porcentaje') === '' ? '0' : $c('iva_porcentaje'), true);
        if ($p === null || $p > 100) {
            return ['error' => 'Porcentaje de IVA no válido.'];
        }
        $rate = num_legacy($p, 2);
    }
    $prices = [];
    $stored = $fresh_item ? [] : (product_read($bd, $company_id, $code)['precio'] ?? []);
    foreach (PRICE_LISTS as $price_list) {
        $v = field($input['precio'][$price_list] ?? '');
        if ($v === '') {
            continue;
        }
        // An imported price may have more decimals than a typed one: unchanged, it stays as it is
        if (isset($stored[$price_list]) && is_numeric($v) && (float) $v === (float) $stored[$price_list]) {
            $prices[$price_list] = $stored[$price_list];
            continue;
        }
        $n = money_pos($v, true);
        if ($n === null) {
            return ['error' => str_replace('{n}', $price_list, 'Precio no válido en la lista {n}.')];
        }
        $prices[$price_list] = num_legacy($n, 2);
    }
    if (!isset($prices['1'])) {
        return ['error' => 'Indique el precio de la lista 1.'];
    }
    $yes_no = static fn(string $k): string => isset($input[$k]) && $input[$k] === 'S' ? 'S' : 'N';

    try {
        $bd->beginTransaction();
        if ($fresh_item) {
            $registry_row = [];
            foreach ($bd->query('SHOW COLUMNS FROM T603CONCEPTO')->fetchAll() as $col) {
                $registry_row[$col['Field']] = ' ';
            }
            $registry_row = array_merge($registry_row, [
                'T603CodEmpresa' => $company_id, 'T603Codigo' => $code, 'T603CodTemporada' => SEASON_GENERAL, 'T603Nombre' => $c('nombre'),
                'T603CobroAut' => 'N', 'T603Imprimir' => $yes_no('activo'), 'T603Tipo' => $type, 'T603Operacion' => '1', 'T603Peso' => '0',
                'T603ActivaValor' => $yes_no('precio_libre'), 'T603ActivaDescuento' => $yes_no('allows_descuento'), 'T603UltValorCompra' => '0',
                'T603CostoPromedio' => '0', 'T603CostoDigitado' => '0', 'T603UnidadMedida' => '94', 'T603BaseInteres' => 'N', 'T603GrupoCC' => '-1',
                'T603UltFlete' => '0', 'T603UltFlete1' => '0', 'T603UltFlete2' => '0',
            ]);
            $bd->prepare('INSERT INTO T603CONCEPTO (' . implode(', ', array_keys($registry_row)) . ') VALUES (' . implode(', ', array_fill(0, count($registry_row), '?')) . ')')
                ->execute(array_values($registry_row));
        } else {
            $st = $bd->prepare('SELECT 1 FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? AND T603CodTemporada = ? FOR UPDATE');
            $st->execute([$company_id, $code, SEASON_GENERAL]);
            if (!$st->fetchColumn()) {
                $bd->rollBack();
                return ['error' => 'Producto no encontrado.'];
            }
            $prior = product_read($bd, $company_id, $code);
            // A list may have its own tax, such as a price without VAT: only the lists with the tax shown change
            if ($prior['iva_tipo'] !== $vat_type || (float) $prior['iva_porcentaje'] !== (float) $rate) {
                $bd->prepare("UPDATE T630LISTAVALORES SET T630ValorIVA = ?, T630CodTipoIVA = ? WHERE T630CodEmpresa = ? AND T630CodTemporada = ? AND T630CodConcepto = ?
                    AND TRIM(T630CodTipoIVA) = ? AND (TRIM(T630CodTipoIVA) <> '0' OR " . num_sql('T630ValorIVA') . ' = ?)')
                    ->execute([$rate, $vat_type, $company_id, SEASON_GENERAL, $code, $prior['iva_tipo'], (float) $prior['iva_porcentaje']]);
            }
            // The type does not change: the item movements were made with it
            $bd->prepare('UPDATE T603CONCEPTO SET T603Nombre = ?, T603Imprimir = ?, T603ActivaValor = ?, T603ActivaDescuento = ? WHERE T603CodEmpresa = ? AND T603Codigo = ? AND T603CodTemporada = ?')
                ->execute([$c('nombre'), $yes_no('activo'), $yes_no('precio_libre'), $yes_no('allows_descuento'), $company_id, $code, SEASON_GENERAL]);
        }
        // Only the five lists of the form are replaced; any other list of the item is kept
        $removed = array_diff(PRICE_LISTS, array_keys($prices));
        foreach ($removed as $price_list) {
            $bd->prepare('DELETE FROM T630LISTAVALORES WHERE T630CodEmpresa = ? AND T630CodTemporada = ? AND T630CodConcepto = ? AND T630Codigo = ?')
                ->execute([$company_id, SEASON_GENERAL, $code, $price_list]);
        }
        $ins = $bd->prepare("INSERT INTO T630LISTAVALORES (T630CodEmpresa, T630CodTemporada, T630CodConcepto, T630Codigo, T630Valor, T630ValorIVA, T630CodTipoIVA, T630PorcInc, T630PorcDec, T630PorcRentab, T630ValorIPCO) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE T630Valor = VALUES(T630Valor)");
        foreach ($prices as $price_list => $value) {
            $ins->execute([$company_id, SEASON_GENERAL, $code, $price_list, $value, $rate, $vat_type, '0', '0', '0', ' ']);
        }
        $bd->prepare('DELETE FROM T623CONCEPTOxGRUPO WHERE T623CodEmpresa = ? AND T623CodConcepto = ?')->execute([$company_id, $code]);
        $bd->prepare('INSERT INTO T623CONCEPTOxGRUPO (T623CodEmpresa, T623CodConcepto, T623CodGrupo) VALUES (?, ?, ?)')->execute([$company_id, $code, $group]);
        audit($bd, $typed_by, 'PRODUCTO ' . $code);
        $bd->commit();
    } catch (PDOException $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        if ($ex->getCode() === '23000') {
            return ['error' => 'Ya existe un producto con ese código.'];
        }
        error_log('ERROR: [1/2] product not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar el producto.'];
    }
    return ['claves' => ['k0' => $company_id, 'k1' => $code, 'k2' => SEASON_GENERAL]];
}

// Change the prices of a price list by a percentage. Without $apply it only shows what would change.
// Prices keep their VAT included, as the list stores them. Returns ['count' => n, 'preview' => rows] or ['ok' => text], or ['error' => text].
function price_change(PDO $bd, string $typed_by, array $input, bool $apply): array
{
    $company_id = company_code($bd);
    $list = field($input['lista'] ?? '');
    $prefix = field($input['prefijo_codigo'] ?? '');
    $step = (int) field($input['redondeo'] ?? '1');
    $percent = (float) str_replace(',', '.', field($input['porcentaje'] ?? ''));
    if (!in_array($step, [1, 10, 100, 1000], true)) {
        return ['error' => 'Redondeo no válido.'];
    }
    if (!preg_match('/^-?[0-9]{1,3}([.,][0-9]{1,2})?$/D', field($input['porcentaje'] ?? '')) || $percent == 0 || $percent < -90 || $percent > 500) {
        return ['error' => 'Indique un porcentaje distinto de cero, entre -90 y 500.'];
    }
    if (!preg_match('/^[A-Za-z0-9._-]{0,20}$/D', $prefix)) {
        return ['error' => 'El prefijo del código admite hasta 20 letras, números, puntos, guiones o guiones bajos.'];
    }
    $st = $bd->prepare('SELECT 1 FROM T630LISTAVALORES WHERE T630CodEmpresa = ? AND T630Codigo = ? LIMIT 1');
    $st->execute([$company_id, $list]);
    if (!$st->fetchColumn()) {
        return ['error' => 'Lista de precios no válida.'];
    }
    $st = $bd->prepare('SELECT l.T630CodTemporada AS season, l.T630CodConcepto AS code, l.T630Valor AS price,
            (SELECT TRIM(c.T603Nombre) FROM T603CONCEPTO c WHERE c.T603CodEmpresa = l.T630CodEmpresa AND c.T603Codigo = l.T630CodConcepto LIMIT 1) AS name
        FROM T630LISTAVALORES l WHERE l.T630CodEmpresa = ? AND l.T630Codigo = ? AND l.T630CodConcepto LIKE ? ESCAPE \'!\' ORDER BY l.T630CodConcepto');
    $st->execute([$company_id, $list, str_replace('_', '!_', $prefix) . '%']);
    $changes = [];
    foreach ($st->fetchAll() as $r) {
        $old = (float) $r['price'];
        $new = round($old * (1 + $percent / 100) / $step) * $step;
        if ($new > MONEY_MAX && $new != $old) {
            return ['error' => 'El precio del producto ' . trim((string) $r['code']) . ' pasaría de ' . MONEY_LIMIT . '. No cambió ningún precio.'];
        }
        if ($old > 0 && $new <= 0) {
            return ['error' => 'El redondeo dejaría en cero el precio del producto ' . trim((string) $r['code']) . '. Ajuste el porcentaje o el redondeo.'];
        }
        if ($old > 0 && $new != $old) {
            $changes[] = ['raw' => $r['price'], 'season' => $r['season'], 'code' => $r['code'], 'name' => (string) $r['name'], 'old' => $old, 'new' => (float) $new];
        }
    }
    if (!$changes) {
        return ['error' => 'Ningún precio cambia con esos datos.'];
    }
    // Apply only what the preview showed: if a field changed after it, show the new preview instead
    $seen = md5(json_encode([$list, $percent, $step, $prefix, $changes], JSON_INVALID_UTF8_SUBSTITUTE));
    if (!$apply || field($input['visto'] ?? '') !== $seen) {
        return ['count' => count($changes), 'preview' => array_slice($changes, 0, 30), 'seen' => $seen]
            + ($apply ? ['error' => 'Los datos cambiaron. Revise la vista y aplique de nuevo.'] : []);
    }
    return in_transaction($bd, function () use ($bd, $company_id, $list, $changes, $percent, $typed_by) {
        $upd = $bd->prepare('UPDATE T630LISTAVALORES SET T630Valor = ? WHERE T630CodEmpresa = ? AND T630CodTemporada = ? AND T630CodConcepto = ? AND T630Codigo = ? AND T630Valor = ?');
        foreach ($changes as $c) {
            $upd->execute([num_legacy($c['new'], 2), $company_id, $c['season'], $c['code'], $list, $c['raw']]);
            if ($upd->rowCount() === 0) {
                throw new DocError('Un precio cambió mientras se aplicaba. No cambió ningún precio. Revise la vista de nuevo.');
            }
        }
        audit($bd, $typed_by, 'PRECIOS LISTA ' . $list . ' ' . ($percent > 0 ? '+' : '') . $percent . '%');
        return ['ok' => 'Cambiaron ' . count($changes) . ' precios de la lista ' . $list . '.'];
    }, 'No se pudieron cambiar los precios.');
}
