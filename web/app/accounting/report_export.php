<?php
// Spreadsheet and PDF downloads of the report tables.
// FILE: app/accounting/report_export.php
declare(strict_types=1);

function report_xlsx(array $headers, array $rows, array $columns, bool $format_report = false): string
{
    $xml = static function (string $s): string {
        $valid = preg_replace('/[^\x09\x0a\x0d\x20-\x{d7ff}\x{e000}-\x{fffd}\x{10000}-\x{10ffff}]/u', '', $s);
        return htmlspecialchars($valid ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    };
    $spreadsheet = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $package = 'http://schemas.openxmlformats.org/package/2006';
    $sheet = '<worksheet xmlns="' . $spreadsheet . '"><sheetData>';
    foreach ([$headers, ...$rows] as $i => $row) {
        $sheet .= '<row r="' . ($i + 1) . '">';
        foreach ($row as $j => $value) {
            $cell = chr(65 + $j) . ($i + 1);
            $type = $i > 0 ? ($columns[$j][1] ?? 'texto') : 'texto';
            $date = $format_report && $type === 'fecha' ? report_cell_date($value) : null;
            if ($date !== null && $date->format('Y-m-d') >= '1900-01-01') {
                // Excel includes the fictitious 29 February 1900 in its date serials.
                $serial = (int) $date->diff(new DateTimeImmutable('1899-12-31', $date->getTimezone()))->days;
                $serial += $date->format('Y-m-d') >= '1900-03-01' ? 1 : 0;
                $sheet .= '<c r="' . $cell . '" s="1"><v>' . $serial . '</v></c>';
            } elseif ($type === 'numero' && is_numeric($value)) {
                $style = '';
                if ($format_report) {
                    $style_index = match (report_number_decimals((float) $value)) {
                        0 => 2,
                        2 => 4,
                        4 => 3,
                    };
                    $style = ' s="' . $style_index . '"';
                }
                $sheet .= '<c r="' . $cell . '"' . $style . '><v>' . $xml((string) $value) . '</v></c>';
            } else {
                $text = $format_report && $type === 'fecha' ? report_display_cell($value, $type) : (string) $value;
                $sheet .= '<c r="' . $cell . '" t="inlineStr"><is><t xml:space="preserve">'
                    . $xml($text) . '</t></is></c>';
            }
        }
        $sheet .= '</row>';
    }
    $files = [
        '[Content_Types].xml' => '<Types xmlns="' . $package . '/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
        '_rels/.rels' => '<Relationships xmlns="' . $package . '/relationships"><Relationship Id="rId1" Type="'
            . $office . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<workbook xmlns="' . $spreadsheet . '" xmlns:r="' . $office
            . '"><sheets><sheet name="Sori" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="' . $package
            . '/relationships"><Relationship Id="rId1" Type="' . $office . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => $sheet . '</sheetData></worksheet>',
    ];
    if ($format_report) {
        $files['[Content_Types].xml'] = str_replace('</Types>',
            '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            $files['[Content_Types].xml']);
        $files['xl/_rels/workbook.xml.rels'] = str_replace('</Relationships>',
            '<Relationship Id="rId2" Type="' . $office . '/styles" Target="styles.xml"/></Relationships>',
            $files['xl/_rels/workbook.xml.rels']);
        $files['xl/styles.xml'] = '<styleSheet xmlns="' . $spreadsheet . '">'
            . '<numFmts count="2"><numFmt numFmtId="164" formatCode="dd&quot;/&quot;mm&quot;/&quot;yyyy"/><numFmt numFmtId="165" formatCode="#,##0.0000"/></numFmts>'
            . '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
    $dir = sys_get_temp_dir() . '/sori-' . bin2hex(random_bytes(12));
    if (!mkdir($dir, 0700)) {
        throw new RuntimeException('No se pudo crear la carpeta de la hoja de cálculo.');
    }
    try {
        foreach (['_rels', 'xl', 'xl/_rels', 'xl/worksheets'] as $subfolder) {
            if (!mkdir("$dir/$subfolder", 0700)) {
                throw new RuntimeException('No se pudo crear la carpeta de la hoja de cálculo.');
            }
        }
        foreach ($files as $route => $content) {
            if (file_put_contents("$dir/$route", $content) !== strlen($content)) {
                throw new RuntimeException('No se pudo escribir la hoja de cálculo.');
            }
        }
        $p = proc_open(['zip', '-q', "$dir/report.xlsx", ...array_keys($files)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir);
        if (!is_resource($p) || proc_close($p) !== 0) {
            throw new RuntimeException('No se pudo comprimir la hoja de cálculo.');
        }
        $download = file_get_contents("$dir/report.xlsx");
        if ($download === false) {
            throw new RuntimeException('No se pudo leer la hoja de cálculo.');
        }
        return $download;
    } finally {
        foreach ([...array_keys($files), 'report.xlsx'] as $route) {
            if (is_file("$dir/$route")) {
                unlink("$dir/$route");
            }
        }
        foreach (['xl/worksheets', 'xl/_rels', 'xl', '_rels'] as $subfolder) {
            if (is_dir("$dir/$subfolder")) {
                rmdir("$dir/$subfolder");
            }
        }
        rmdir($dir);
    }
}

function report_pdf(string $title, string $context, array $headers, array $rows): string
{
    $simple = static function (string $s): string {
        $s = preg_replace('/\s+/u', ' ', $s) ?? '';
        return iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s) ?: $s;
    };
    $ancho = intdiv(156 - (count($headers) - 1) * 2, count($headers));
    // A figure is never split: the columns widen to the longest one and the font shrinks to keep the page width
    foreach ($rows as $row) {
        foreach ($row as $cell) {
            if (preg_match('/^-?\d[\d.,\/]{0,19}$/D', (string) $cell)) {
                $ancho = max($ancho, strlen((string) $cell));
            }
        }
    }
    $page_width = max(156, count($headers) * ($ancho + 2) - 2);
    $font = round(8 * 156 / $page_width, 2);
    $format = static function (array $cells) use ($simple, $ancho): array {
        $fields = array_map(static fn($cell): array => explode("\n", wordwrap($simple((string) $cell), $ancho, "\n", true)), $cells);
        $lines = [];
        for ($i = 0; $i < max(array_map('count', $fields)); $i++) {
            $lines[] = rtrim(implode('  ', array_map(static fn($cell): string => str_pad($cell[$i] ?? '', $ancho), $fields)));
        }
        return $lines;
    };
    $context_lines = explode("\n", wordwrap($simple($context), 156, "\n", true));
    $title_lines = [$simple($title), ...$context_lines, '', ...$format($headers), str_repeat('-', $page_width)];
    $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>'];
    $pages = [];
    $save_page = static function (array $lines) use (&$objects, &$pages, $font): void {
        $id = count($objects) + 1;
        $flow = "BT /F1 $font Tf 11 TL 28 559 Td\n";
        foreach ($lines as $line) {
            $escaped = preg_replace_callback('/[\x00-\x1f\x7f-\xff]/', static fn($m): string => sprintf('\\%03o', ord($m[0])),
                strtr($line, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']));
            $flow .= "($escaped) Tj T*\n";
        }
        $flow .= 'ET';
        $pages[] = "$id 0 R";
        $objects[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595]'
            . ' /Resources << /Font << /F1 3 0 R >> >> /Contents ' . ($id + 1) . ' 0 R >>';
        $objects[$id + 1] = "<< /Length " . strlen($flow) . " >>\nstream\n$flow\nendstream";
    };
    $page = $title_lines;
    foreach ($rows as $row) {
        $lines = $format($row);
        if (count($page) + count($lines) > 48 && count($page) > count($title_lines)) {
            $save_page($page);
            $page = $title_lines;
        }
        foreach ($lines as $line) {
            if (count($page) >= 48) {
                $save_page($page);
                $page = $title_lines;
            }
            $page[] = $line;
        }
    }
    $save_page($page);
    $objects[2] = '<< /Type /Pages /Count ' . count($pages) . ' /Kids [' . implode(' ', $pages) . '] >>';
    $pdf = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
    $xref = '';
    foreach ($objects as $id => $object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= "$id 0 obj\n$object\nendobj\n";
    }
    $offset = strlen($pdf);
    $counts = count($objects) + 1;
    return $pdf . "xref\n0 $counts\n0000000000 65535 f \n$xref"
        . "trailer\n<< /Size $counts /Root 1 0 R >>\nstartxref\n$offset\n%%EOF\n";
}
