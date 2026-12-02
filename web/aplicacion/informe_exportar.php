<?php
// Descargas en hoja de cálculo y PDF de las tablas de informes.
// FILE: aplicacion/informe_exportar.php
declare(strict_types=1);

function informe_xlsx(array $encabezados, array $filas, array $columnas): string
{
    $xml = static function (string $s): string {
        $valido = preg_replace('/[^\x09\x0a\x0d\x20-\x{d7ff}\x{e000}-\x{fffd}\x{10000}-\x{10ffff}]/u', '', $s);
        return htmlspecialchars($valido ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    };
    $hoja_calculo = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $paquete = 'http://schemas.openxmlformats.org/package/2006';
    $hoja = '<worksheet xmlns="' . $hoja_calculo . '"><sheetData>';
    foreach ([$encabezados, ...$filas] as $i => $fila) {
        $hoja .= '<row r="' . ($i + 1) . '">';
        foreach ($fila as $j => $valor) {
            $celda = chr(65 + $j) . ($i + 1);
            if ($i > 0 && ($columnas[$j][1] ?? '') === 'numero' && is_numeric($valor)) {
                $hoja .= '<c r="' . $celda . '"><v>' . $xml((string) $valor) . '</v></c>';
            } else {
                $hoja .= '<c r="' . $celda . '" t="inlineStr"><is><t xml:space="preserve">'
                    . $xml((string) $valor) . '</t></is></c>';
            }
        }
        $hoja .= '</row>';
    }
    $archivos = [
        '[Content_Types].xml' => '<Types xmlns="' . $paquete . '/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
        '_rels/.rels' => '<Relationships xmlns="' . $paquete . '/relationships"><Relationship Id="rId1" Type="'
            . $office . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<workbook xmlns="' . $hoja_calculo . '" xmlns:r="' . $office
            . '"><sheets><sheet name="Sori" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="' . $paquete
            . '/relationships"><Relationship Id="rId1" Type="' . $office . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => $hoja . '</sheetData></worksheet>',
    ];
    $dir = sys_get_temp_dir() . '/sori-' . bin2hex(random_bytes(12));
    if (!mkdir($dir, 0700)) {
        throw new RuntimeException('No se pudo crear la carpeta de la hoja de cálculo.');
    }
    try {
        foreach (['_rels', 'xl', 'xl/_rels', 'xl/worksheets'] as $subcarpeta) {
            if (!mkdir("$dir/$subcarpeta", 0700)) {
                throw new RuntimeException('No se pudo crear la carpeta de la hoja de cálculo.');
            }
        }
        foreach ($archivos as $ruta => $contenido) {
            if (file_put_contents("$dir/$ruta", $contenido) !== strlen($contenido)) {
                throw new RuntimeException('No se pudo escribir la hoja de cálculo.');
            }
        }
        $p = proc_open(['zip', '-q', "$dir/report.xlsx", ...array_keys($archivos)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias, $dir);
        if (!is_resource($p) || proc_close($p) !== 0) {
            throw new RuntimeException('No se pudo comprimir la hoja de cálculo.');
        }
        $descarga = file_get_contents("$dir/report.xlsx");
        if ($descarga === false) {
            throw new RuntimeException('No se pudo leer la hoja de cálculo.');
        }
        return $descarga;
    } finally {
        foreach ([...array_keys($archivos), 'report.xlsx'] as $ruta) {
            if (is_file("$dir/$ruta")) {
                unlink("$dir/$ruta");
            }
        }
        foreach (['xl/worksheets', 'xl/_rels', 'xl', '_rels'] as $subcarpeta) {
            if (is_dir("$dir/$subcarpeta")) {
                rmdir("$dir/$subcarpeta");
            }
        }
        rmdir($dir);
    }
}

function informe_pdf(string $titulo, string $context, array $encabezados, array $filas): string
{
    $simple = static function (string $s): string {
        $s = preg_replace('/\s+/u', ' ', $s) ?? '';
        return iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s) ?: $s;
    };
    $ancho = intdiv(156 - (count($encabezados) - 1) * 2, count($encabezados));
    $format = static function (array $celdas) use ($simple, $ancho): array {
        $campos = array_map(static fn($celda): array => explode("\n", wordwrap($simple((string) $celda), $ancho, "\n", true)), $celdas);
        $lineas = [];
        for ($i = 0; $i < max(array_map('count', $campos)); $i++) {
            $lineas[] = rtrim(implode('  ', array_map(static fn($celda): string => str_pad($celda[$i] ?? '', $ancho), $campos)));
        }
        return $lineas;
    };
    $titulo_lineas = [$simple($titulo), $simple($context), '', ...$format($encabezados), str_repeat('-', 156)];
    $objetos = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>'];
    $paginas = [];
    $guardar_pagina = static function (array $lineas) use (&$objetos, &$paginas): void {
        $id = count($objetos) + 1;
        $flujo = "BT /F1 8 Tf 11 TL 28 559 Td\n";
        foreach ($lineas as $linea) {
            $escapado = preg_replace_callback('/[\x00-\x1f\x7f-\xff]/', static fn($m): string => sprintf('\\%03o', ord($m[0])),
                strtr($linea, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']));
            $flujo .= "($escapado) Tj T*\n";
        }
        $flujo .= 'ET';
        $paginas[] = "$id 0 R";
        $objetos[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595]'
            . ' /Resources << /Font << /F1 3 0 R >> >> /Contents ' . ($id + 1) . ' 0 R >>';
        $objetos[$id + 1] = "<< /Length " . strlen($flujo) . " >>\nstream\n$flujo\nendstream";
    };
    $pagina = $titulo_lineas;
    foreach ($filas as $fila) {
        $lineas = $format($fila);
        if (count($pagina) + count($lineas) > 48 && count($pagina) > count($titulo_lineas)) {
            $guardar_pagina($pagina);
            $pagina = $titulo_lineas;
        }
        foreach ($lineas as $linea) {
            if (count($pagina) >= 48) {
                $guardar_pagina($pagina);
                $pagina = $titulo_lineas;
            }
            $pagina[] = $linea;
        }
    }
    $guardar_pagina($pagina);
    $objetos[2] = '<< /Type /Pages /Count ' . count($paginas) . ' /Kids [' . implode(' ', $paginas) . '] >>';
    $pdf = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
    $xref = '';
    foreach ($objetos as $id => $objeto) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= "$id 0 obj\n$objeto\nendobj\n";
    }
    $desplazamiento = strlen($pdf);
    $conteo = count($objetos) + 1;
    return $pdf . "xref\n0 $conteo\n0000000000 65535 f \n$xref"
        . "trailer\n<< /Size $conteo /Root 1 0 R >>\nstartxref\n$desplazamiento\n%%EOF\n";
}
