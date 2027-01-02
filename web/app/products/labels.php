<?php
// Barcode labels of 50 x 30 mm: the form and the printable sheet. A complete document, without the application layout.
// FILE: app/products/labels.php
declare(strict_types=1);

const LABEL_LIMIT = 500;

// Code 128 bar and space widths, indexed by symbol value
const CODE128 = ['212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
    '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
    '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
    '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
    '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
    '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
    '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
    '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
    '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
    '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
    '114131', '311141', '411131', '211412', '211214', '211232', '2331112'];

// Code 128 as SVG; null when the text has characters outside printable ASCII or is too long for the label.
// Digits go in pairs (set C), so numeric codes take half the width.
function code128_svg(string $text): ?string
{
    if (!preg_match('/^[\x20-\x7e]+$/D', $text)) {
        return null;
    }
    if (strlen($text) >= 4 && ctype_digit($text)) {
        $values = array_merge([105], array_map('intval', str_split(substr($text, 0, strlen($text) - strlen($text) % 2), 2)));
        if (strlen($text) % 2 === 1) {
            array_push($values, 100, ord(substr($text, -1)) - 32);
        }
    } else {
        $values = [104];
        foreach (str_split($text) as $char) {
            $values[] = ord($char) - 32;
        }
    }
    $checksum = $values[0];
    foreach (array_slice($values, 1) as $position => $value) {
        $checksum += ($position + 1) * $value;
    }
    $values[] = $checksum % 103;
    $values[] = 106;
    // Ten empty modules on each side so the scanner finds the start of the code
    $x = 10;
    $bars = '';
    foreach ($values as $value) {
        foreach (str_split(CODE128[$value]) as $index => $width) {
            if ($index % 2 === 0) {
                $bars .= '<rect x="' . $x . '" width="' . $width . '" height="40"/>';
            }
            $x += (int) $width;
        }
    }
    $total = $x + 10;
    // Each module is a whole number of dots of a 203 dpi printer (0.125 mm); under two dots a scanner fails
    $dots = intdiv(368, $total);
    if ($dots < 2) {
        return null;
    }
    return '<svg viewBox="0 0 ' . $total . ' 40" width="' . ($total * $dots / 8) . 'mm" preserveAspectRatio="none" aria-hidden="true">' . $bars . '</svg>';
}

// Lines "code quantity" into the labels to print, or the message to show
function labels_build(PDO $bd, string $request): array
{
    $labels = [];
    foreach (preg_split('/\R/', $request) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (!preg_match('/^(\S+)(?:\s+(\d{1,3}))?$/D', $line, $m) || (int) ($m[2] ?? 1) < 1) {
            return ['error' => 'Línea no válida: ' . $line];
        }
        $item = null;
        foreach (find_items($bd, $m[1]) as $found) {
            if ($found['codigo'] === $m[1]) {
                $item = $found;
                break;
            }
        }
        if ($item === null) {
            return ['error' => 'Producto no encontrado: ' . $m[1]];
        }
        // The first barcode of the product; its code when it has none
        $st = $bd->prepare('SELECT T603Detalle FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND T603Codigo = ? LIMIT 1');
        $st->execute([company_code($bd), $item['codigo']]);
        $first = trim(explode(',', (string) $st->fetchColumn())[0]);
        $barcode = preg_match('/^(?=.*\d)[0-9A-Za-z-]{3,20}$/D', $first) ? $first : $item['codigo'];
        $svg = code128_svg($barcode);
        if ($svg === null) {
            return ['error' => 'El código de ' . $item['codigo'] . ' es demasiado largo o tiene caracteres que no caben en barras.'];
        }
        if (count($labels) + (int) ($m[2] ?? 1) > LABEL_LIMIT) {
            return ['error' => 'Máximo ' . LABEL_LIMIT . ' etiquetas por impresión.'];
        }
        for ($i = 0; $i < (int) ($m[2] ?? 1); $i++) {
            $labels[] = ['nombre' => $item['nombre'], 'precio' => $item['precio'], 'codigo' => $barcode, 'svg' => $svg];
        }
    }
    return ['labels' => $labels];
}

function labels_page(PDO $bd): void
{
    $request = is_string($_GET['lineas'] ?? null) ? $_GET['lineas'] : '';
    $result = labels_build($bd, $request);
    $labels = $result['labels'] ?? [];
    ?><!DOCTYPE html>
<html lang="es-CO">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e('Etiquetas') ?></title>
<link rel="stylesheet" href="/resources/print.css?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/print.css') ?>">
</head>
<body class="format-labels">
<div class="print-bar">
    <?php if ($labels): ?><button type="button" id="imprimir"><?= e('Imprimir ' . count($labels) . ' etiquetas') ?></button><?php endif; ?>
    <a href="/modulo/productos"><?= e('Volver a Productos') ?></a>
    <?php if (isset($result['error'])): ?><p class="mail-notice" role="alert"><?= e($result['error']) ?></p><?php endif; ?>
    <form method="get" action="/modulo/productos/etiquetas">
        <label for="lineas"><?= e('Un producto por línea: código y cantidad. Etiquetas de 50 x 30 mm.') ?></label><br>
        <textarea id="lineas" name="lineas" rows="6" cols="30" placeholder="1004 10" required><?= e($request) ?></textarea><br>
        <button type="submit"><?= e('Preparar etiquetas') ?></button>
    </form>
</div>
<?php foreach ($labels as $label): ?>
    <div class="label">
        <p class="label-name"><?= e($label['nombre']) ?></p>
        <?= $label['svg'] ?>
        <p><?= e($label['codigo']) ?></p>
        <?php if ($label['precio'] > 0): ?><p class="label-price"><?= e('$ ' . num_format($label['precio'], 2)) ?></p><?php endif; ?>
    </div>
<?php endforeach; ?>
<?php if ($labels): ?><script src="/resources/print.js?v=<?= (int) @filemtime(__DIR__ . '/../../public/resources/print.js') ?>"></script><?php endif; ?>
</body>
</html>
<?php
}
