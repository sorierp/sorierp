<?php
// POS (point of sale): cashier shift, cash or credit sale, payment sources, closing count and receipt data.
// FILE: app/extras/pos/logic.php
declare(strict_types=1);

const POS_SOURCES = ['contado' => 'Contado', 'nequi' => 'Nequi', 'bancolombia' => 'Bancolombia', 'daviplata' => 'Daviplata', 'bbva' => 'BBVA',
    'cuenta_corriente' => 'Cuenta corriente', 'tarjeta_credito' => 'Tarjeta crédito', 'tarjeta_debito' => 'Tarjeta débito', 'bre_b' => 'Bre-B', 'otros' => 'Otros'];
// Names printed on the receipt and the closing report: the payment sources plus the credit sale, which is not a source
const POS_LABELS = POS_SOURCES + ['credito' => 'Crédito'];
// Document of the final consumer, the default customer of the POS
const POS_FINAL_CONSUMER = '222222222222';
// Colombian peso bills and coins, for the closing count
const POS_DENOMINATIONS = [100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50];

function pos_config(PDO $bd): ?array
{
    $st = $bd->prepare('SELECT Prefijo, Tercero FROM SORI_POS_CONFIG WHERE Empresa = ?');
    $st->execute([company_code($bd)]);
    $c = $st->fetch();
    return $c && trim((string) $c['Prefijo']) !== '' && trim((string) $c['Tercero']) !== '' ? ['prefijo' => trim($c['Prefijo']), 'tercero' => trim($c['Tercero'])] : null;
}

function pos_config_save(PDO $bd, string $prefix, string $tax_id): ?string
{
    $company_id = company_code($bd);
    $tax_id = $tax_id === '' ? POS_FINAL_CONSUMER : $tax_id;
    $st = $bd->prepare('SELECT COUNT(*) FROM T629PREFIJO WHERE T629Codigo = ?');
    $st->execute([$prefix]);
    if ($prefix === '' || !(int) $st->fetchColumn()) {
        return 'Prefijo no válido.';
    }
    $st = $bd->prepare('SELECT COUNT(*) FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
    $st->execute([$company_id, $tax_id]);
    if ($tax_id === '' || !(int) $st->fetchColumn()) {
        return 'Tercero no encontrado. Créelo antes como consumidor final.';
    }
    $bd->prepare('INSERT INTO SORI_POS_CONFIG (Empresa, Prefijo, Tercero) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE Prefijo = VALUES(Prefijo), Tercero = VALUES(Tercero)')
        ->execute([$company_id, $prefix, $tax_id]);
    return null;
}

function pos_shift_current(PDO $bd, string $user): ?array
{
    $st = $bd->prepare("SELECT * FROM SORI_POS_TURNO WHERE Empresa = ? AND Cajero = ? AND Estado = 'A' LIMIT 1");
    $st->execute([company_code($bd), substr($user, 0, 20)]);
    return $st->fetch() ?: null;
}

function pos_shift_open(PDO $bd, string $user, string $base_text): array
{
    $base = money_pos($base_text === '' ? '0' : $base_text, true);
    if ($base === null) {
        return ['error' => 'La base inicial no es válida.'];
    }
    $company_id = company_code($bd);
    $lock = number_lock($bd, 'pos', $company_id, 'T');
    if ($lock === null) {
        return ['error' => 'No se pudo abrir el turno. Intente de nuevo.'];
    }
    try {
        if (pos_shift_current($bd, $user) !== null) {
            return ['error' => 'Ya tiene un turno abierto.'];
        }
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Numero AS UNSIGNED)), 0) + 1 FROM SORI_POS_TURNO WHERE Empresa = ?');
        $st->execute([$company_id]);
        $number = (string) $st->fetchColumn();
        $bd->prepare('INSERT INTO SORI_POS_TURNO (Empresa, Numero, Cajero, Fecha, Hora, Base, Estado) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$company_id, $number, substr($user, 0, 20), date('d/m/Y'), date('H:i:s'), num_legacy($base, 2), 'A']);
        audit($bd, $user, 'POS TURNO ' . $number . ' ABIERTO');
    } finally {
        number_unlock($bd, $lock);
    }
    return ['ok' => $number];
}

// Sales of a shift by payment source, leaving out cancelled invoices
function pos_shift_totals(PDO $bd, string $shift): array
{
    $st = $bd->prepare("SELECT p.Fuente, SUM(" . num_sql('p.Valor') . ') AS valor, COUNT(DISTINCT p.Prefijo, p.Factura) AS ventas
        FROM SORI_POS_PAGO p JOIN T604FACTURA f ON f.T604CodEmpresa = p.Empresa AND f.T604Prefijo = p.Prefijo AND f.T604NumFactura = p.Factura
        WHERE p.Empresa = ? AND p.Turno = ? AND f.T604Cancelado <> \'S\' GROUP BY p.Fuente');
    $st->execute([company_code($bd), $shift]);
    $by_source = [];
    $total = 0.0;
    foreach ($st->fetchAll() as $r) {
        $by_source[$r['Fuente']] = (float) $r['valor'];
        $total += (float) $r['valor'];
    }
    $st = $bd->prepare("SELECT COUNT(*) FROM SORI_POS_PAGO p JOIN T604FACTURA f ON f.T604CodEmpresa = p.Empresa AND f.T604Prefijo = p.Prefijo AND f.T604NumFactura = p.Factura
        WHERE p.Empresa = ? AND p.Turno = ? AND f.T604Cancelado <> 'S' AND p.Consecutivo = '1'");
    $st->execute([company_code($bd), $shift]);
    return ['fuentes' => $by_source, 'total' => round($total, 2), 'ventas' => (int) $st->fetchColumn()];
}

// Cash given back during the shift: the cash returns of POS sales saved with this shift number.
function pos_shift_returned(PDO $bd, array $shift): float
{
    $st = $bd->prepare('SELECT COALESCE(SUM(' . num_sql('h.T611ValorTtFactura') . "), 0) FROM T611DOCUMENTO h
        JOIN SORI_POS_DEVOLUCION d ON d.Empresa = h.T611CodEmpresa AND d.Agno = h.T611Agno AND d.Numero = h.T611NumeroDoc
        WHERE h.T611CodEmpresa = ? AND h.T611TipoTransaccion = '6' AND h.T611Anular <> 'S' AND h.T611FormaPago = ? AND d.Turno = ?");
    $st->execute([company_code($bd), PAY_CASH, $shift['Numero']]);
    return round((float) $st->fetchColumn(), 2);
}

// Cash expected in the drawer: opening base plus the cash sales of the shift, less the cash returned
function pos_shift_expected(PDO $bd, array $shift): float
{
    $totals = pos_shift_totals($bd, (string) $shift['Numero']);
    return round((float) $shift['Base'] + ($totals['fuentes']['contado'] ?? 0.0) - pos_shift_returned($bd, $shift), 2);
}

function pos_shift_close(PDO $bd, string $user, array $counts): array
{
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'No tiene un turno abierto.'];
    }
    $counted = 0.0;
    $parts = [];
    foreach (POS_DENOMINATIONS as $denomination) {
        $text = field($counts[(string) $denomination] ?? '');
        if ($text === '') {
            continue;
        }
        if (!preg_match('/^(0|[1-9][0-9]{0,5})$/D', $text)) {
            return ['error' => 'La cantidad de ' . num_format((float) $denomination, 0) . ' no es válida.'];
        }
        $counted += $denomination * (int) $text;
        $parts[] = $denomination . ':' . $text;
    }
    $bd->beginTransaction();
    try {
        // Same row lock as an annulment: the totals below never miss a sale annulled meanwhile
        $st = $bd->prepare('SELECT Numero FROM SORI_POS_TURNO WHERE Empresa = ? AND Numero = ? FOR UPDATE');
        $st->execute([$shift['Empresa'], $shift['Numero']]);
        $expected = pos_shift_expected($bd, $shift);
        $st = $bd->prepare("UPDATE SORI_POS_TURNO SET Estado = 'C', FechaCierre = ?, HoraCierre = ?, Esperado = ?, Contado = ?, Diferencia = ?, Conteo = ?
            WHERE Empresa = ? AND Numero = ? AND Estado = 'A'");
        $st->execute([date('d/m/Y'), date('H:i:s'), num_legacy($expected, 2), num_legacy($counted, 2), num_legacy(round($counted - $expected, 2), 2),
            $parts ? implode(',', $parts) : ' ', $shift['Empresa'], $shift['Numero']]);
        if ($st->rowCount() === 0) {
            $bd->rollBack();
            return ['error' => 'El turno ya estaba cerrado.'];
        }
        audit($bd, $user, 'POS TURNO ' . $shift['Numero'] . ' CERRADO');
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: pos shift not closed: ' . $ex->getMessage());
        return ['error' => 'No se pudo cerrar el turno. Intente de nuevo.'];
    }
    return ['ok' => (string) $shift['Numero']];
}

// Cash or credit sale. $items is a list of [code, quantity, price]; $payments is a list of [source, value]; $received_text is the cash given.
// An empty customer is the configured final consumer. A credit payment method in $term makes it a credit sale: it needs a customer and takes no payments.
function pos_sale(PDO $bd, string $user, array $items, array $payments, string $received_text, string $customer = '', string $seller = '', string $term = ''): array
{
    $config = pos_config($bd);
    if ($config === null) {
        return ['error' => 'Falta configurar el prefijo y el consumidor final del POS.'];
    }
    $shift = pos_shift_current($bd, $user);
    if ($shift === null) {
        return ['error' => 'Abra un turno antes de vender.'];
    }
    $input = ['prefijo' => $config['prefijo'], 'tercero' => $customer === '' ? $config['tercero'] : $customer, 'vendedor' => $seller, 'fecha' => date('d/m/Y'), 'detalle' => 'POS',
        'articulo' => [], 'cantidad' => [], 'valor' => [], 'descuento' => []];
    foreach ($items as [$code, $quantity, $price]) {
        $input['articulo'][] = field($code);
        $input['cantidad'][] = field($quantity);
        $input['valor'][] = field($price);
        $input['descuento'][] = '0';
    }
    $input['pago'] = PAY_CASH;
    if ($term !== '') {
        if (!in_array($term, array_column(pos_terms($bd), 'codigo'), true)) {
            return ['error' => 'El plazo no es válido.'];
        }
        if ($customer === '' || $customer === $config['tercero']) {
            return ['error' => 'Para vender a crédito elija un cliente.'];
        }
        $input['pago'] = $term;
        $payments = [];
    }
    $v = doc_validate($bd, $input, company_code($bd), 'facturas');
    if (isset($v['error'])) {
        return $v;
    }
    $total = (float) $v['total'];
    $by_source = [];
    foreach ($payments as [$source, $value_text]) {
        $source = field($source);
        if (!isset(POS_SOURCES[$source])) {
            return ['error' => 'La fuente de pago no es válida.'];
        }
        $value = money_pos(field($value_text), true);
        if ($value === null) {
            return ['error' => 'El valor de pago no es válido.'];
        }
        if ($value > 0) {
            $by_source[$source] = round(($by_source[$source] ?? 0.0) + $value, 2);
        }
    }
    if ($term !== '') {
        $by_source = ['credito' => $total];
    }
    if (!$by_source || abs(array_sum($by_source) - $total) > 0.005) {
        return ['error' => 'Los pagos deben sumar el total de la venta: ' . num_format($total, 2) . '.'];
    }
    $cash = $by_source['contado'] ?? 0.0;
    $received = $cash > 0 ? money_pos($received_text === '' ? (string) $cash : $received_text, true) : 0.0;
    if ($received === null) {
        return ['error' => 'El valor recibido no es válido.'];
    }
    if ($received + 0.005 < $cash) {
        return ['error' => 'El valor recibido en efectivo es menor que el pago en efectivo.'];
    }
    $split = [];
    if ($term === '') {
        foreach ($by_source as $source => $amount) {
            $split[] = [$source === 'contado' ? 'cash' : 'bank', POS_SOURCES[$source], $amount];
        }
        $input['pago'] = $cash * 2 >= $total ? PAY_CASH : PAY_BANK;
    }
    $number = '';
    $after = static function (PDO $bd, string $num) use ($by_source, $shift, $cash, $received, $config, &$number): void {
        $row = $bd->prepare('INSERT INTO SORI_POS_PAGO (Empresa, Prefijo, Factura, Consecutivo, Turno, Fuente, Valor, Recibido, Cambio) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $n = 0;
        foreach ($by_source as $source => $amount) {
            $n++;
            $is_cash = $source === 'contado';
            $row->execute([company_code($bd), $config['prefijo'], $num, (string) $n, $shift['Numero'], $source, num_legacy($amount, 2),
                $is_cash ? num_legacy($received, 2) : '0', $is_cash ? num_legacy(round($received - $cash, 2), 2) : '0']);
        }
        $number = $num;
    };
    $r = invoice_save($bd, $user, $input, ['split' => $split ?: null, 'after' => $after]);
    if (isset($r['error'])) {
        return $r;
    }
    return ['ok' => ['prefijo' => $config['prefijo'], 'numero' => $r['claves']['k2']]];
}

// Payments of a POS invoice, in order
// Credit payment methods, the shortest term first
function pos_terms(PDO $bd): array
{
    return $bd->query("SELECT TRIM(T616Codigo) AS codigo, TRIM(T616Nombre) AS nombre FROM T616TIPOFORMAPAGO WHERE T616Cartera = 'S' ORDER BY CAST(T616DiasInc AS UNSIGNED), T616Codigo")->fetchAll();
}

function pos_payments(PDO $bd, string $prefix, string $number): array
{
    $st = $bd->prepare('SELECT Fuente, Valor, Recibido, Cambio, Turno FROM SORI_POS_PAGO WHERE Empresa = ? AND Prefijo = ? AND Factura = ? ORDER BY CAST(Consecutivo AS UNSIGNED)');
    $st->execute([company_code($bd), $prefix, $number]);
    return $st->fetchAll();
}

function pos_shift_get(PDO $bd, string $number): ?array
{
    $st = $bd->prepare('SELECT * FROM SORI_POS_TURNO WHERE Empresa = ? AND Numero = ?');
    $st->execute([company_code($bd), $number]);
    return $st->fetch() ?: null;
}

// Categories of the POS, with the number of products of each
function pos_categories(PDO $bd): array
{
    $st = $bd->prepare('SELECT c.Codigo, c.Nombre, (SELECT COUNT(*) FROM SORI_POS_PRODUCTO_CAT p WHERE p.Empresa = c.Empresa AND p.Categoria = c.Codigo) AS productos
        FROM SORI_POS_CATEGORIA c WHERE c.Empresa = ? ORDER BY c.Nombre');
    $st->execute([company_code($bd)]);
    return $st->fetchAll();
}

function pos_category_exists(PDO $bd, string $code): bool
{
    $st = $bd->prepare('SELECT COUNT(*) FROM SORI_POS_CATEGORIA WHERE Empresa = ? AND Codigo = ?');
    $st->execute([company_code($bd), $code]);
    return (int) $st->fetchColumn() > 0;
}

function pos_category_create(PDO $bd, string $user, string $name): array
{
    $name = field($name);
    if ($name === '' || text_len($name) > 40) {
        return ['error' => 'El nombre de la categoría debe tener entre 1 y 40 caracteres.'];
    }
    $company_id = company_code($bd);
    $lock = number_lock($bd, 'poscat', $company_id, 'C');
    if ($lock === null) {
        return ['error' => 'No se pudo crear la categoría. Intente de nuevo.'];
    }
    try {
        $st = $bd->prepare('SELECT COUNT(*) FROM SORI_POS_CATEGORIA WHERE Empresa = ? AND Nombre = ?');
        $st->execute([$company_id, $name]);
        if ((int) $st->fetchColumn() > 0) {
            return ['error' => 'Ya existe una categoría con ese nombre.'];
        }
        $st = $bd->prepare('SELECT COALESCE(MAX(CAST(Codigo AS UNSIGNED)), 0) + 1 FROM SORI_POS_CATEGORIA WHERE Empresa = ?');
        $st->execute([$company_id]);
        $code = (string) $st->fetchColumn();
        if (strlen($code) > 5) {
            return ['error' => 'No se pueden crear más categorías.'];
        }
        $bd->prepare('INSERT INTO SORI_POS_CATEGORIA (Empresa, Codigo, Nombre) VALUES (?, ?, ?)')->execute([$company_id, $code, $name]);
        audit($bd, $user, 'POS CATEGORIA ' . $code . ' CREADA');
    } finally {
        number_unlock($bd, $lock);
    }
    return ['ok' => $code];
}

// Remove the products of a category, or the category itself with its products
function pos_category_clear(PDO $bd, string $user, string $code, bool $delete): array
{
    if (!pos_category_exists($bd, $code)) {
        return ['error' => 'La categoría no existe.'];
    }
    $company_id = company_code($bd);
    $bd->beginTransaction();
    try {
        $bd->prepare('DELETE FROM SORI_POS_PRODUCTO_CAT WHERE Empresa = ? AND Categoria = ?')->execute([$company_id, $code]);
        if ($delete) {
            $bd->prepare('DELETE FROM SORI_POS_CATEGORIA WHERE Empresa = ? AND Codigo = ?')->execute([$company_id, $code]);
        }
        audit($bd, $user, 'POS CATEGORIA ' . $code . ($delete ? ' BORRADA' : ' VACIADA'));
        $bd->commit();
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('sori: pos category not changed: ' . $ex->getMessage());
        return ['error' => 'No se pudo cambiar la categoría.'];
    }
    return ['ok' => true];
}

// Put one product in a category. A product has one category: the new one replaces the old.
function pos_category_assign(PDO $bd, string $user, string $category, string $product): array
{
    if (!pos_category_exists($bd, $category)) {
        return ['error' => 'La categoría no existe.'];
    }
    $company_id = company_code($bd);
    $st = $bd->prepare("SELECT COUNT(*) FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? AND T603Imprimir <> 'N'");
    $st->execute([$company_id, $product]);
    if ($product === '' || !(int) $st->fetchColumn()) {
        return ['error' => 'Producto no encontrado.'];
    }
    $bd->prepare('INSERT INTO SORI_POS_PRODUCTO_CAT (Empresa, Concepto, Categoria) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE Categoria = VALUES(Categoria)')
        ->execute([$company_id, $product, $category]);
    audit($bd, $user, 'POS CATEGORIA ' . $category . ' PRODUCTO ' . $product);
    return ['ok' => true];
}

// Products whose name contains the text, and how many are already in another category
function pos_bulk_preview(PDO $bd, string $category, string $text): array
{
    $text = field($text);
    if (!pos_category_exists($bd, $category)) {
        return ['error' => 'La categoría no existe.'];
    }
    if (text_len($text) < 3 || text_len($text) > 40) {
        return ['error' => 'Escriba entre 3 y 40 caracteres para buscar por nombre.'];
    }
    $st = $bd->prepare("SELECT COUNT(*), SUM(p.Categoria IS NOT NULL AND p.Categoria <> ?)
        FROM T603CONCEPTO c LEFT JOIN SORI_POS_PRODUCTO_CAT p ON p.Empresa = c.T603CodEmpresa AND p.Concepto = c.T603Codigo
        WHERE c.T603CodEmpresa = ? AND c.T603Imprimir <> 'N' AND c.T603Nombre LIKE ?");
    $st->execute([$category, company_code($bd), '%' . addcslashes($text, '%_\\') . '%']);
    [$total, $moved] = $st->fetch(PDO::FETCH_NUM);
    return ['total' => (int) $total, 'otra_categoria' => (int) $moved, 'texto' => $text];
}

function pos_bulk_assign(PDO $bd, string $user, string $category, string $text): array
{
    $preview = pos_bulk_preview($bd, $category, $text);
    if (isset($preview['error'])) {
        return $preview;
    }
    $company_id = company_code($bd);
    $st = $bd->prepare("INSERT INTO SORI_POS_PRODUCTO_CAT (Empresa, Concepto, Categoria)
        SELECT T603CodEmpresa, T603Codigo, ? FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Imprimir <> 'N' AND T603Nombre LIKE ?
        ON DUPLICATE KEY UPDATE Categoria = VALUES(Categoria)");
    $st->execute([$category, $company_id, '%' . addcslashes($preview['texto'], '%_\\') . '%']);
    audit($bd, $user, 'POS CATEGORIA ' . $category . ' MASIVA ' . $preview['total']);
    return ['ok' => $preview['total']];
}

// Receipt logo: one PNG or JPEG per client, up to 200 KB and 1000 x 1000 pixels
const POS_LOGO_MAX = 200000;

function pos_logo_has(int $client_id): bool
{
    $st = db()->prepare('SELECT 1 FROM sori_logos WHERE cliente_id = ?');
    $st->execute([$client_id]);
    return (bool) $st->fetchColumn();
}

function pos_logo_get(int $client_id): ?array
{
    $st = db()->prepare('SELECT tipo, datos FROM sori_logos WHERE cliente_id = ?');
    $st->execute([$client_id]);
    return $st->fetch() ?: null;
}

// Save the uploaded logo. Returns an error message or null.
function pos_logo_save(int $client_id, array $file): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
        return 'Elija una imagen PNG o JPG de hasta 200 KB.';
    }
    if ((int) $file['size'] > POS_LOGO_MAX) {
        return 'La imagen pesa más de 200 KB.';
    }
    $bytes = (string) file_get_contents((string) $file['tmp_name']);
    $info = @getimagesizefromstring($bytes);
    if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
        return 'La imagen debe ser PNG o JPG.';
    }
    if ($info[0] > 1000 || $info[1] > 1000) {
        return 'La imagen mide más de 1000 x 1000 píxeles.';
    }
    db()->prepare('INSERT INTO sori_logos (cliente_id, tipo, datos) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE tipo = VALUES(tipo), datos = VALUES(datos)')
        ->execute([$client_id, $info['mime'], $bytes]);
    return null;
}

// Mail Worker settings from connectors.env (MAIL_URL, MAIL_KEY); null when sending by email is not set up.
// Plain http is accepted only for the local machine.
function pos_mail_config(): ?array
{
    require_once __DIR__ . '/../../../connectors/contract.php';
    try {
        $environment = connectors_env();
    } catch (RuntimeException) {
        return null;
    }
    $url = $environment['MAIL_URL'] ?? '';
    $key = $environment['MAIL_KEY'] ?? '';
    return preg_match('#^(https://|http://(127\.0\.0\.1|localhost)[:/])#', $url) && $key !== '' ? ['url' => $url, 'key' => $key] : null;
}

// Send the receipt of a sale to one address through the mail Worker. Returns an error message or null.
function pos_mail_send(PDO $bd, array $mail, string $prefix, string $number, string $to, int $client_id): ?string
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || strlen($to) > 100) {
        return 'Escriba un correo válido.';
    }
    $payments = pos_payments($bd, $prefix, $number);
    $data = $payments ? invoice_forprint($bd, company_code($bd), $prefix, $number) : null;
    if ($data === null) {
        return 'Venta no encontrada.';
    }
    if (($data['factura']['T604Cancelado'] ?? 'N') === 'S') {
        return 'La venta está anulada.';
    }
    require_once __DIR__ . '/receipt_mail.php';
    $logo = pos_logo_get($client_id);
    $company_name = trim((string) ($data['empresa']['T10Nombre'] ?? ''));
    $body = ['para' => $to, 'asunto' => mb_substr('Tirilla ' . $prefix . '-' . $number . ($company_name !== '' ? ' · ' . $company_name : ''), 0, 150),
        'html' => pos_receipt_mail_html($data, $payments, $logo !== null, (string) (pos_config($bd)['tercero'] ?? ''))];
    if ($logo !== null) {
        $body['logo'] = base64_encode($logo['datos']);
        $body['logo_tipo'] = $logo['tipo'] === 'image/jpeg' ? 'jpg' : 'png';
    }
    try {
        $answer = connector_http('POST', $mail['url'], ['Content-Type: application/json', 'X-Sori-Key: ' . $mail['key']], json_encode($body, JSON_UNESCAPED_UNICODE));
    } catch (RuntimeException) {
        return 'No se pudo conectar con el servicio de correo.';
    }
    return $answer['status'] === 200 ? null : 'El servicio de correo rechazó el envío (' . $answer['status'] . ').';
}
