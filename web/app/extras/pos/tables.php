<?php
// Restaurant table orders: the cart saved per table, and what the kitchen still has to be told.
// FILE: app/extras/pos/tables.php
declare(strict_types=1);

// Tables of the company with their name, marking those with an open order. Key: room|zone|code
function pos_tables(PDO $bd): array
{
    $st = $bd->prepare('SELECT Mesa FROM SORI_POS_PEDIDO WHERE Empresa = ? AND Abierto = 1');
    $st->execute([company_code($bd)]);
    $open = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    $tables = [];
    foreach ($bd->query('SELECT TRIM(T817CodAmbiente) AS a, TRIM(T817CodZona) AS z, TRIM(T817Codigo) AS c, TRIM(T817Nombre) AS n FROM T817MESA ORDER BY T817CodAmbiente, T817CodZona, T817Codigo')->fetchAll() as $r) {
        $key = $r['a'] . '|' . $r['z'] . '|' . $r['c'];
        $tables[$key] = ['nombre' => $r['n'] !== '' ? $r['n'] : 'Mesa ' . $r['c'], 'ocupada' => isset($open[$key])];
    }
    // A table deleted while it had an order stays visible until the order is closed
    foreach (array_diff_key($open, $tables) as $key => $unused) {
        $tables[$key] = ['nombre' => 'Mesa ' . $key, 'ocupada' => true];
    }
    return $tables;
}

function pos_table_order(PDO $bd, string $table, bool $lock = false): ?array
{
    $st = $bd->prepare('SELECT * FROM SORI_POS_PEDIDO WHERE Empresa = ? AND Mesa = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([company_code($bd), $table]);
    return $st->fetch() ?: null;
}

// Old tabs can hold a version from before closed orders kept their version.
function pos_table_version(string $token): int
{
    return preg_match('/^v([0-9]{1,10})$/D', $token, $parts) ? (int) $parts[1] : -1;
}

// Cart sent by the screen, with the name of each product read again; null when it is not valid
function pos_table_lines(PDO $bd, string $json): ?array
{
    $sent = json_decode($json, true);
    if (!is_array($sent) || count($sent) > 100) {
        return null;
    }
    $name = $bd->prepare('SELECT TRIM(T603Nombre) FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? LIMIT 1');
    $lines = [];
    foreach ($sent as $l) {
        if (!is_array($l) || !is_string($l['codigo'] ?? null) || !is_numeric($l['cantidad'] ?? null) || !is_numeric($l['precio'] ?? null)
            || !is_numeric($l['descuento'] ?? null) || !is_string($l['lista'] ?? null) || text_len($l['lista']) > 10
            || !is_finite((float) $l['cantidad']) || !is_finite((float) $l['precio']) || !is_finite((float) $l['descuento'])
            || $l['cantidad'] <= 0 || $l['cantidad'] > 999999 || $l['precio'] < 0 || $l['descuento'] < 0) {
            return null;
        }
        $name->execute([company_code($bd), $l['codigo']]);
        $found = $name->fetchColumn();
        if ($found === false) {
            return null;
        }
        $lines[] = ['codigo' => $l['codigo'], 'nombre' => $found, 'cantidad' => (float) $l['cantidad'], 'precio' => (float) $l['precio'],
            'descuento' => (float) $l['descuento'], 'lista' => $l['lista']];
    }
    return $lines;
}

// The version survives closing an order, including when the table becomes free.
// With $kitchen, returns in 'comanda' what changed since the last ticket and marks it as sent.
function pos_table_save(PDO $bd, string $user, string $table, int $version, array $lines, string $customer, string $seller, bool $kitchen): array
{
    if (!isset(pos_tables($bd)[$table])) {
        return ['error' => 'La mesa no existe.'];
    }
    $company_id = company_code($bd);
    $changed = ['error' => 'La mesa cambió desde que la abrió. Ábrala de nuevo.'];
    try {
        $bd->beginTransaction();
        $order = pos_table_order($bd, $table, true);
        if (($order === null ? 0 : (int) $order['Version']) !== $version) {
            $bd->rollBack();
            return $changed;
        }
        $saved = $order === null ? [] : (json_decode($order['Lineas'], true) ?: []);
        $default_list = doc_line_options($bd)['lista_predeterminada'];
        foreach ($lines as $i => $l) {
            $lines[$i]['lista'] = pos_line_list($l['codigo'], $l['lista'], $saved, $default_list);
        }
        $denied = pos_authority_error($bd, array_map(static fn($l) => [$l['codigo'], (string) $l['cantidad'], (string) $l['precio'], (string) $l['descuento'], $l['lista']], $lines), $saved);
        if ($denied !== null) {
            $bd->rollBack();
            return ['error' => $denied];
        }
        $sent = $order === null ? [] : (json_decode($order['Cocina'], true) ?: []);
        $ticket = [];
        if ($kitchen) {
            $now = [];
            foreach ($lines as $l) {
                $now[$l['codigo']] = ['nombre' => $l['nombre'], 'cantidad' => round(($now[$l['codigo']]['cantidad'] ?? 0) + $l['cantidad'], 2)];
            }
            foreach ($now + $sent as $code => $item) {
                $difference = round(($now[$code]['cantidad'] ?? 0) - ($sent[$code]['cantidad'] ?? 0), 2);
                if ($difference != 0) {
                    $ticket[] = ['nombre' => $item['nombre'], 'cantidad' => $difference];
                }
            }
            $sent = $now;
        }
        $open = $lines || $sent;
        if ($open || $order !== null) {
            $values = [json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), json_encode((object) $sent, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $open ? $customer : '', $open ? $seller : '', $open ? $user : '', (int) $open, $company_id, $table];
            $bd->prepare($order === null
                ? 'INSERT INTO SORI_POS_PEDIDO (Lineas, Cocina, Cliente, Vendedor, Usuario, Abierto, Empresa, Mesa) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                : 'UPDATE SORI_POS_PEDIDO SET Lineas = ?, Cocina = ?, Cliente = ?, Vendedor = ?, Usuario = ?, Abierto = ?, Version = Version + 1 WHERE Empresa = ? AND Mesa = ?')->execute($values);
        }
        $bd->commit();
        return ['ok' => true, 'comanda' => $ticket];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        // Two devices opening the same free table at once
        if ($ex instanceof PDOException && $ex->getCode() === '23000') {
            return $changed;
        }
        error_log('ERROR: [1/2] table order not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar. Intente de nuevo.'];
    }
}

// Consume this version inside the sale transaction, even for an order charged without saving it.
function pos_table_close(PDO $bd, string $table, int $version): void
{
    $company = company_code($bd);
    if ($version === 0 && pos_table_order($bd, $table, true) === null) {
        $bd->prepare("INSERT INTO SORI_POS_PEDIDO (Empresa, Mesa, Lineas, Cocina, Usuario, Abierto) VALUES (?, ?, '[]', '{}', '', 0)")
            ->execute([$company, $table]);
        return;
    }
    $st = $bd->prepare("UPDATE SORI_POS_PEDIDO SET Lineas = '[]', Cocina = '{}', Cliente = '', Vendedor = '', Usuario = '',
        Abierto = 0, Version = Version + 1 WHERE Empresa = ? AND Mesa = ? AND Version = ?");
    $st->execute([$company, $table, $version]);
    if ($st->rowCount() !== 1) {
        throw new DocError('La mesa cambió desde que la abrió. La venta no se guardó; abra la mesa de nuevo.');
    }
}

// Kitchen ticket, or with $bill the check the customer sees before paying: a complete document for the receipt printer
function pos_table_print(string $table_name, string $waiter, array $items, bool $bill): void
{
    $title = $bill ? 'Cuenta previa' : 'Comanda';
    $total = 0.0;
    ?><!DOCTYPE html>
<html lang="es-CO">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?></title>
<link rel="stylesheet" href="/resources/print.css?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/print.css') ?>">
</head>
<body class="format-post">
<div class="print-bar">
    <button type="button" id="imprimir"><?= e('Imprimir') ?></button>
    <a href="/modulo/pos"><?= e('Volver al POS') ?></a>
</div>
<main class="invoice">
    <header><h1><?= e($table_name) ?></h1></header>
    <h2><?= e($title) ?></h2>
    <?php if ($bill): ?><p class="void"><?= e('NO ES UNA FACTURA') ?></p><?php endif; ?>
    <p><?= e(date('d/m/Y H:i') . ' · ' . $waiter) ?></p>
    <?php foreach ($items as $item): $label = value_format((string) abs($item['cantidad']), 'dinero') . ' x ' . $item['nombre']; ?>
        <?php if ($bill): $value = $item['cantidad'] * $item['precio'] - $item['descuento']; $total += $value; ?>
            <p><?= e($item['nombre']) ?></p>
            <dl class="totals"><dt><?= e(value_format((string) $item['cantidad'], 'dinero') . ' x ' . num_format($item['precio'], 2)) ?></dt><dd><?= e(num_format($value, 2)) ?></dd></dl>
        <?php else: ?>
            <p><strong><?= e(($item['cantidad'] < 0 ? 'ANULAR ' : '') . $label) ?></strong></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($bill): ?><dl class="totals"><dt class="total"><?= e('Total') ?></dt><dd class="total"><?= e(num_format(round($total + 1e-7, 2), 2)) ?></dd></dl><?php endif; ?>
</main>
<script src="/resources/print.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/print.js') ?>"></script>
<script src="/resources/pos_receipt.js?v=<?= (int) @filemtime(__DIR__ . '/../../../public/resources/pos_receipt.js') ?>"></script>
</body>
</html>
<?php
}
