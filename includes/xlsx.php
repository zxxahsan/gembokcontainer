<?php
/**
 * Pure PHP XLSX Reader & Writer (ZipArchive + SimpleXML)
 * Compatible with Webill / Excel / PhpSpreadsheet without external Composer dependencies.
 */

function xlsxColIndexToLetter($index) {
    $letter = '';
    $n = (int)$index;
    while ($n >= 0) {
        $letter = chr(($n % 26) + 65) . $letter;
        $n = intdiv($n, 26) - 1;
    }
    return $letter;
}

function xlsxCellRefToColIndex($cellRef) {
    if (!preg_match('/^([A-Z]+)[0-9]+$/i', trim((string)$cellRef), $m)) {
        return null;
    }
    $letters = strtoupper($m[1]);
    $index = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $index = $index * 26 + (ord($letters[$i]) - 64);
    }
    return $index - 1;
}

function xlsxEscapeXml($value) {
    $str = (string)$value;
    // Strip XML 1.0 invalid control characters
    $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $str);
    return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * Generate a real .xlsx file with frozen header row, teal header fill, and text (@) cell formatting.
 */
function buildXlsxBinary($sheetName, array $headers, array $rows, $headerFillArgb = 'FF0E7490') {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Ekstensi PHP ZipArchive (php-zip) belum aktif.');
    }

    $tmpFile = tempnam(sys_get_temp_dir(), 'gembok_xlsx_');
    if ($tmpFile === false) {
        throw new RuntimeException('Gagal membuat file temporary untuk XLSX.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
        @unlink($tmpFile);
        throw new RuntimeException('Gagal membuka arsip XLSX.');
    }

    $safeSheetName = substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '', $sheetName) ?: 'Sheet1', 0, 31);
    $colCount = count($headers);

    // Calculate reasonable column widths
    $colWidths = [];
    foreach ($headers as $cIdx => $h) {
        $maxLen = function_exists('mb_strlen') ? mb_strlen((string)$h) : strlen((string)$h);
        foreach ($rows as $row) {
            $val = (string)($row[$cIdx] ?? '');
            $len = function_exists('mb_strlen') ? mb_strlen($val) : strlen($val);
            if ($len > $maxLen) {
                $maxLen = $len;
            }
        }
        $colWidths[$cIdx] = min(48, max(12, $maxLen + 4));
    }

    $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rootRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . xlsxEscapeXml($safeSheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    // Style index 0: default, 1: header (bold white, fill #FF0E7490, text @), 2: body (text @)
    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="' . xlsxEscapeXml($headerFillArgb) . '"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFD1D5DB"/></left><right style="thin"><color rgb="FFD1D5DB"/></right><top style="thin"><color rgb="FFD1D5DB"/></top><bottom style="thin"><color rgb="FFD1D5DB"/></bottom><diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="3">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="49" fontId="1" fillId="2" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
        . '<xf numFmtId="49" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    $colsXml = '<cols>';
    for ($c = 0; $c < $colCount; $c++) {
        $colNum = $c + 1;
        $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $colWidths[$c] . '" customWidth="1"/>';
    }
    $colsXml .= '</cols>';

    $sheetDataXml = '<sheetData>';
    // Row 1: Header
    $sheetDataXml .= '<row r="1" ht="24" customHeight="1">';
    foreach ($headers as $cIdx => $h) {
        $ref = xlsxColIndexToLetter($cIdx) . '1';
        $sheetDataXml .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t xml:space="preserve">' . xlsxEscapeXml($h) . '</t></is></c>';
    }
    $sheetDataXml .= '</row>';

    // Data rows
    $rowNum = 2;
    foreach ($rows as $row) {
        $sheetDataXml .= '<row r="' . $rowNum . '">';
        for ($cIdx = 0; $cIdx < $colCount; $cIdx++) {
            $ref = xlsxColIndexToLetter($cIdx) . $rowNum;
            $val = isset($row[$cIdx]) ? (string)$row[$cIdx] : '';
            $sheetDataXml .= '<c r="' . $ref . '" s="2" t="inlineStr"><is><t xml:space="preserve">' . xlsxEscapeXml($val) . '</t></is></c>';
        }
        $sheetDataXml .= '</row>';
        $rowNum++;
    }
    $sheetDataXml .= '</sheetData>';

    $lastCol = xlsxColIndexToLetter(max(0, $colCount - 1));
    $lastRow = max(1, count($rows) + 1);
    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<dimension ref="A1:' . $lastCol . $lastRow . '"/>'
        . '<sheetViews><sheetView tabSelected="1" workbookViewId="0">'
        . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="18"/>'
        . $colsXml
        . $sheetDataXml
        . '</worksheet>';

    $zip->addFromString('[Content_Types].xml', $contentTypesXml);
    $zip->addFromString('_rels/.rels', $rootRelsXml);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRelsXml);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();

    $binary = file_get_contents($tmpFile);
    @unlink($tmpFile);

    if ($binary === false) {
        throw new RuntimeException('Gagal membaca hasil file XLSX.');
    }
    return $binary;
}

/**
 * Parse the first worksheet of an .xlsx file into a 2D array (row 0 = header row).
 * Preserves exact column indices using cell references (e.g. "K3") so blank cells never shift columns.
 */
function parseXlsxRows($filePath) {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Ekstensi PHP ZipArchive (php-zip) belum aktif untuk membaca file .xlsx.');
    }

    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        throw new RuntimeException('Gagal membuka file .xlsx. Pastikan file valid dan tidak terenkripsi.');
    }

    // Load shared strings if present
    $sharedStrings = [];
    $sstContent = $zip->getFromName('xl/sharedStrings.xml');
    if ($sstContent !== false) {
        $sstXml = @simplexml_load_string($sstContent);
        if ($sstXml) {
            foreach ($sstXml->si as $si) {
                if (isset($si->t)) {
                    $sharedStrings[] = (string)$si->t;
                } elseif (isset($si->r)) {
                    $text = '';
                    foreach ($si->r as $run) {
                        $text .= (string)($run->t ?? '');
                    }
                    $sharedStrings[] = $text;
                } else {
                    $sharedStrings[] = '';
                }
            }
        }
    }

    // Resolve first worksheet path
    $sheetPath = 'xl/worksheets/sheet1.xml';
    $wbContent = $zip->getFromName('xl/workbook.xml');
    $relsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($wbContent !== false && $relsContent !== false) {
        $wbXml = @simplexml_load_string($wbContent);
        $relsXml = @simplexml_load_string($relsContent);
        if ($wbXml && $relsXml && isset($wbXml->sheets->sheet[0])) {
            $ns = $wbXml->getNamespaces(true);
            $rNs = $ns['r'] ?? 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            $firstSheet = $wbXml->sheets->sheet[0];
            $rAttrs = $firstSheet->attributes($rNs);
            $rId = (string)($rAttrs['id'] ?? '');
            if ($rId !== '') {
                foreach ($relsXml->Relationship as $rel) {
                    if ((string)$rel['Id'] === $rId) {
                        $target = ltrim((string)$rel['Target'], '/');
                        $sheetPath = strpos($target, 'xl/') === 0 ? $target : ('xl/' . $target);
                        break;
                    }
                }
            }
        }
    }

    $sheetContent = $zip->getFromName($sheetPath);
    if ($sheetContent === false) {
        $sheetContent = $zip->getFromName('xl/worksheets/sheet1.xml');
    }
    $zip->close();

    if ($sheetContent === false) {
        throw new RuntimeException('Worksheet tidak ditemukan di dalam file .xlsx.');
    }

    $sheetXml = @simplexml_load_string($sheetContent);
    if (!$sheetXml || !isset($sheetXml->sheetData)) {
        throw new RuntimeException('Format XML worksheet pada .xlsx tidak valid.');
    }

    $parsedRows = [];
    foreach ($sheetXml->sheetData->row as $rowEl) {
        $rowArr = [];
        $maxCol = -1;
        $seqCol = 0;

        foreach ($rowEl->c as $cell) {
            $ref = (string)($cell['r'] ?? '');
            $colIdx = $ref !== '' ? xlsxCellRefToColIndex($ref) : null;
            if ($colIdx === null) {
                $colIdx = $seqCol;
            }
            $seqCol = $colIdx + 1;

            $type = (string)($cell['t'] ?? '');
            $value = '';

            if ($type === 's') {
                $idx = (int)((string)($cell->v ?? 0));
                $value = $sharedStrings[$idx] ?? '';
            } elseif ($type === 'inlineStr') {
                if (isset($cell->is->t)) {
                    $value = (string)$cell->is->t;
                } elseif (isset($cell->is->r)) {
                    foreach ($cell->is->r as $run) {
                        $value .= (string)($run->t ?? '');
                    }
                }
            } elseif ($type === 'b') {
                $value = ((string)($cell->v ?? '0')) === '1' ? '1' : '0';
            } else {
                $value = isset($cell->v) ? (string)$cell->v : '';
            }

            $rowArr[$colIdx] = $value;
            if ($colIdx > $maxCol) {
                $maxCol = $colIdx;
            }
        }

        if ($maxCol >= 0) {
            $normalized = [];
            for ($i = 0; $i <= $maxCol; $i++) {
                $normalized[] = $rowArr[$i] ?? '';
            }
            // Skip completely empty rows
            $hasAnyValue = false;
            foreach ($normalized as $v) {
                if (trim((string)$v) !== '') {
                    $hasAnyValue = true;
                    break;
                }
            }
            if ($hasAnyValue) {
                $parsedRows[] = $normalized;
            }
        }
    }

    return $parsedRows;
}
