<?php

declare(strict_types=1);

/**
 * Zero-dependency XLSX (OOXML) and PDF 1.4 export utilities.
 * Uses PHP ZipArchive (for .xlsx) and native PDF 1.4 streams (for .pdf).
 */

function report_export_xml_escape(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function report_export_col_letter(int $index): string
{
    $letter = '';
    $n = $index + 1;
    while ($n > 0) {
        $rem = ($n - 1) % 26;
        $letter = chr(65 + $rem) . $letter;
        $n = intdiv($n - 1, 26);
    }

    return $letter;
}

function report_export_safe_sheet_name(string $name): string
{
    $clean = preg_replace('/[:\\\\\/\?\*\[\]]/', ' ', $name) ?? 'Laporan';
    $clean = trim($clean);
    if ($clean === '') {
        $clean = 'Laporan';
    }

    return mb_substr($clean, 0, 31, 'UTF-8');
}

function report_export_build_xlsx(array $sheets): string
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia untuk membuat file Excel (.xlsx).');
    }

    $tmpPath = tempnam(sys_get_temp_dir(), 'rekap_xlsx_');
    if ($tmpPath === false) {
        throw new RuntimeException('Gagal membuat berkas sementara untuk ekspor Excel.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpPath, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
        @unlink($tmpPath);
        throw new RuntimeException('Gagal membuka arsip XLSX sementara.');
    }

    $sheetXmlList = [];
    $sheetNames = [];
    foreach ($sheets as $sheet) {
        $sheetNames[] = report_export_safe_sheet_name((string) ($sheet['title'] ?? 'Sheet'));
        $rows = $sheet['rows'] ?? [];
        $widths = $sheet['widths'] ?? [];

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        if ($widths !== []) {
            $xml .= '<cols>';
            foreach ($widths as $i => $w) {
                $colNum = $i + 1;
                $xml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . (float) $w . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }
        $xml .= '<sheetData>';
        foreach ($rows as $rowIndex => $row) {
            $rNum = $rowIndex + 1;
            $styleAttr = !empty($row['style']) ? (int) $row['style'] : 0;
            $cells = $row['cells'] ?? $row;
            $xml .= '<row r="' . $rNum . '">';
            foreach (array_values($cells) as $colIndex => $val) {
                $ref = report_export_col_letter($colIndex) . $rNum;
                $s = $styleAttr > 0 ? ' s="' . $styleAttr . '"' : '';
                if (is_int($val) || is_float($val)) {
                    $xml .= '<c r="' . $ref . '"' . $s . '><v>' . $val . '</v></c>';
                } else {
                    $text = report_export_xml_escape((string) ($val ?? ''));
                    $xml .= '<c r="' . $ref . '" t="inlineStr"' . $s . '><is><t xml:space="preserve">' . $text . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';
        $sheetXmlList[] = $xml;
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    foreach ($sheetXmlList as $i => $_) {
        $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $contentTypes .= '</Types>';

    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach ($sheetNames as $i => $sheetName) {
        $num = $i + 1;
        $workbookXml .= '<sheet name="' . report_export_xml_escape($sheetName) . '" sheetId="' . $num . '" r:id="rId' . $num . '"/>';
        $wbRels .= '<Relationship Id="rId' . $num . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $num . '.xml"/>';
    }
    $stylesRid = count($sheetNames) + 1;
    $wbRels .= '<Relationship Id="rId' . $stylesRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    $workbookXml .= '</sheets></workbook>';
    $wbRels .= '</Relationships>';

    // Style 0: default, Style 1: bold navy title, Style 2: table header (#103B80 bg, white bold), Style 3: bold summary
    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="4">'
        . '<font><sz val="10"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="13"/><color rgb="FF103B80"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FF172B4D"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF103B80"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFE2E8F0"/></left><right style="thin"><color rgb="FFE2E8F0"/></right><top style="thin"><color rgb="FFE2E8F0"/></top><bottom style="thin"><color rgb="FFE2E8F0"/></bottom><diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="4">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>'
        . '</cellXfs></styleSheet>';

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    foreach ($sheetXmlList as $i => $xml) {
        $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $xml);
    }

    $zip->close();
    $bytes = file_get_contents($tmpPath);
    @unlink($tmpPath);
    if ($bytes === false) {
        throw new RuntimeException('Gagal membaca berkas Excel yang dihasilkan.');
    }

    return $bytes;
}

function report_export_pdf_escape(string $text): string
{
    $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
    if ($converted === false) {
        $converted = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    }
    return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $converted);
}

function report_export_pdf_truncate(string $text, int $maxChars): string
{
    if (mb_strlen($text, 'UTF-8') <= $maxChars) {
        return $text;
    }

    return mb_substr($text, 0, max(1, $maxChars - 1), 'UTF-8') . '.';
}

/**
 * Generates a clean landscape A4 PDF 1.4 document with multiple tabular sections.
 *
 * @param array{title:string,subtitle:string,meta:array<string,string>,sections:array<int,array{heading:string,columns:array<int,array{label:string,width:float,align?:string}>,rows:array<int,array<int,string>>}>} $doc
 */
function report_export_build_pdf(array $doc): string
{
    // A4 Landscape: 841.89 x 595.28 pt
    $pageW = 841.89;
    $pageH = 595.28;
    $marginX = 34.0;
    $marginTop = 36.0;
    $marginBottom = 36.0;
    $usableW = $pageW - ($marginX * 2);

    $pages = [];
    $current = '';
    $y = $pageH - $marginTop;

    $addText = static function (string &$stream, float $x, float $yPos, string $text, float $size = 8.5, bool $bold = false, string $rgb = '0.09 0.17 0.30'): void {
        $font = $bold ? '/F2' : '/F1';
        $stream .= sprintf(
            "BT %s %.2f Tf %s rg %.2f %.2f Td (%s) Tj ET\n",
            $font,
            $size,
            $rgb,
            $x,
            $yPos,
            report_export_pdf_escape($text)
        );
    };

    $addRect = static function (string &$stream, float $x, float $yBottom, float $w, float $h, string $fillRgb): void {
        $stream .= sprintf("%s rg %.2f %.2f %.2f %.2f re f\n", $fillRgb, $x, $yBottom, $w, $h);
    };

    $addLine = static function (string &$stream, float $x1, float $y1, float $x2, float $y2, string $strokeRgb = '0.88 0.91 0.94', float $lw = 0.6): void {
        $stream .= sprintf("%s RG %.2f w %.2f %.2f m %.2f %.2f l S\n", $strokeRgb, $lw, $x1, $y1, $x2, $y2);
    };

    $startPage = static function (bool $isFirst) use (&$pages, &$current, &$y, $pageH, $pageW, $marginX, $marginTop, $usableW, $addText, $addRect, $addLine, $doc): void {
        if ($current !== '') {
            $pages[] = $current;
        }
        $current = '';
        $y = $pageH - $marginTop;

        if ($isFirst) {
            $addRect($current, $marginX, $y - 44, $usableW, 44, '0.063 0.231 0.502'); // #103B80
            $addText($current, $marginX + 14, $y - 19, 'SMPN 1 BARAT  -  ' . (string) $doc['title'], 13.0, true, '1 1 1');
            $addText($current, $marginX + 14, $y - 34, (string) $doc['subtitle'], 8.5, false, '0.86 0.91 0.99');
            $y -= 56;

            $metaParts = [];
            foreach ($doc['meta'] as $k => $v) {
                $metaParts[] = $k . ': ' . $v;
            }
            $metaLine = implode('   |   ', $metaParts);
            $addText($current, $marginX, $y, $metaLine, 8.0, false, '0.39 0.45 0.55');
            $y -= 10;
            $addLine($current, $marginX, $y, $pageW - $marginX, $y, '0.80 0.85 0.91', 0.8);
            $y -= 16;
        } else {
            $addText($current, $marginX, $y - 6, 'SMPN 1 BARAT  -  ' . (string) $doc['title'] . ' (lanjutan)', 9.5, true, '0.063 0.231 0.502');
            $y -= 14;
            $addLine($current, $marginX, $y, $pageW - $marginX, $y, '0.80 0.85 0.91', 0.7);
            $y -= 14;
        }
    };

    $startPage(true);

    foreach ($doc['sections'] as $section) {
        $columns = $section['columns'];
        $rows = $section['rows'];

        $totalWeight = 0.0;
        foreach ($columns as $col) {
            $totalWeight += (float) $col['width'];
        }
        $colWidths = [];
        foreach ($columns as $col) {
            $colWidths[] = ((float) $col['width'] / max(1.0, $totalWeight)) * $usableW;
        }

        if ($y < $marginBottom + 58) {
            $startPage(false);
        }

        $addText($current, $marginX, $y, (string) $section['heading'], 10.5, true, '0.09 0.17 0.30');
        $y -= 16;

        $drawHeader = static function () use (&$current, &$y, $marginX, $usableW, $columns, $colWidths, $addRect, $addText): void {
            $addRect($current, $marginX, $y - 16, $usableW, 18, '0.957 0.973 1.000'); // #F4F8FF
            $x = $marginX;
            foreach ($columns as $i => $col) {
                $addText($current, $x + 5, $y - 10.5, (string) $col['label'], 7.6, true, '0.39 0.45 0.55');
                $x += $colWidths[$i];
            }
            $y -= 18;
        };

        $drawHeader();

        if ($rows === []) {
            $addText($current, $marginX + 6, $y - 12, 'Tidak ada data pada periode dan filter yang dipilih.', 8.0, false, '0.39 0.45 0.55');
            $y -= 24;
            continue;
        }

        foreach ($rows as $rowIndex => $row) {
            if ($y < $marginBottom + 22) {
                $startPage(false);
                $addText($current, $marginX, $y, (string) $section['heading'] . ' (lanjutan)', 9.5, true, '0.09 0.17 0.30');
                $y -= 14;
                $drawHeader();
            }

            if ($rowIndex % 2 === 1) {
                $addRect($current, $marginX, $y - 14, $usableW, 16, '0.985 0.990 1.000');
            }
            $x = $marginX;
            foreach ($columns as $i => $col) {
                $w = $colWidths[$i];
                $maxChars = max(6, (int) floor(($w - 8) / 4.2));
                $text = report_export_pdf_truncate((string) ($row[$i] ?? ''), $maxChars);
                $addText($current, $x + 5, $y - 9.5, $text, 7.6, false, '0.09 0.17 0.30');
                $x += $w;
            }
            $addLine($current, $marginX, $y - 14, $pageW - $marginX, $y - 14, '0.90 0.92 0.95', 0.4);
            $y -= 16;
        }

        $y -= 14;
    }

    if ($current !== '') {
        $pages[] = $current;
    }

    $totalPages = count($pages);
    foreach ($pages as $idx => &$stream) {
        $addLine($stream, $marginX, 26, $pageW - $marginX, 26, '0.88 0.91 0.94', 0.5);
        $addText(
            $stream,
            $marginX,
            15,
            'Dicetak dari Sistem Informasi Presensi Siswa SMPN 1 Barat  |  Zona waktu: Asia/Jakarta (WIB)',
            7.2,
            false,
            '0.39 0.45 0.55'
        );
        $addText(
            $stream,
            $pageW - $marginX - 68,
            15,
            'Halaman ' . ($idx + 1) . ' / ' . $totalPages,
            7.2,
            false,
            '0.39 0.45 0.55'
        );
    }
    unset($stream);

    // Build PDF objects
    $objects = [];
    // 1: Catalog, 2: Pages, 3: Helvetica, 4: Helvetica-Bold
    $pageObjIds = [];
    $nextId = 5;
    foreach ($pages as $stream) {
        $contentId = $nextId++;
        $pageId = $nextId++;
        $pageObjIds[] = $pageId;
        $objects[$contentId] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        $objects[$pageId] = sprintf(
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
            $pageW,
            $pageH,
            $contentId
        );
    }

    $kids = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageObjIds));
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2] = '<< /Type /Pages /Kids [' . $kids . '] /Count ' . count($pageObjIds) . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0 => 0];
    foreach ($objects as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $count = max(array_keys($objects)) + 1;
    $pdf .= "xref\n0 " . $count . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($id = 1; $id < $count; $id++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
    }
    $pdf .= "trailer\n<< /Size " . $count . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";

    return $pdf;
}
