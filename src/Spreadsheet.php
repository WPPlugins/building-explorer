<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Excel workbooks (.xlsx) without external libraries: ZipArchive + DOM.
 *
 * read():  the first visible sheet -> rows of text cells (used by UnitImport::parse(), so import
 *          accept .xlsx the same way as CSV).
 * write(): a simple workbook (bold, frozen header row, numbers as numbers) for the sample and export.
 *
 * Safety: entries larger than MAX_XML bytes after unpacking are refused, documents with a DOCTYPE
 * are refused (no entities), libxml never reads from the network (LIBXML_NONET).
 */
class Spreadsheet
{
    const MAX_XML = 31457280; // 30 MB after unpacking (one entry)

    /** Built-in Excel number formats that are dates. */
    const DATE_FORMATS = array(14, 15, 16, 17, 22, 27, 30, 36, 45, 46, 47, 50, 57);

    public static function supported(): bool
    {
        return class_exists('ZipArchive') && class_exists('DOMDocument');
    }

    /**
     * Sends the body of a file download (XLSX / CSV) after its headers: written to the output stream as raw bytes – it is
     * a file, not HTML, so it is not escaped (escaping would change the data).
     */
    public static function send(string $bytes): void
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- the php://output stream of a file download, nothing is written to disk.
        $out = fopen('php://output', 'wb');
        fwrite($out, $bytes);
        fclose($out);
        // phpcs:enable WordPress.WP.AlternativeFunctions
    }

    /** Raw bytes of a zip file (xlsx, docx, ods…). */
    public static function is_zip(string $raw): bool
    {
        return strncmp($raw, "PK\x03\x04", 4) === 0;
    }

    /** Old binary Office file (.xls) – also a password-protected .xlsx looks like this. */
    public static function is_old_office(string $raw): bool
    {
        return strncmp($raw, "\xD0\xCF\x11\xE0", 4) === 0;
    }

    /**
     * @return array{rows: array<int, string[]>, error: string} rows: one array of cells per sheet row
     *         (empty rows kept as empty arrays, so row numbers match the sheet).
     */
    public static function read(string $raw): array
    {
        $result = array('rows' => array(), 'error' => '');
        if (!self::supported()) {
            $result['error'] = __('This server cannot read Excel files (the PHP “zip” module is missing). In Excel choose “Save as” › “CSV” and upload that file.', 'building-explorer');
            return $result;
        }
        $broken = __('We cannot read this Excel file. Open it in Excel, choose “Save as” › “Excel workbook (.xlsx)” or “CSV” and use the new file.', 'building-explorer');

        $temp = self::temp_file();
        if ($temp === '' || file_put_contents($temp, $raw) === false) { // phpcs:ignore WordPress.WP.AlternativeFunctions
            $result['error'] = $broken;
            return $result;
        }
        $zip = new \ZipArchive();
        if ($zip->open($temp) !== true) {
            wp_delete_file($temp);
            $result['error'] = $broken;
            return $result;
        }

        $workbook = self::xml($zip, 'xl/workbook.xml');
        if (!$workbook) {
            $zip->close();
            wp_delete_file($temp);
            // A zip, but not an Excel workbook (e.g. LibreOffice .ods, Word .docx).
            $result['error'] = __('This file is not an Excel workbook (.xlsx). Save it as “Excel workbook (.xlsx)” or “CSV” and use the new file.', 'building-explorer');
            return $result;
        }

        $sheet = self::first_sheet($zip, $workbook);
        $doc   = $sheet !== '' ? self::xml($zip, $sheet) : null;
        if (!$doc) {
            $zip->close();
            wp_delete_file($temp);
            $result['error'] = $broken;
            return $result;
        }
        $strings = self::shared_strings($zip);
        $dates   = self::date_styles($zip, self::boolean_1904($workbook));
        $zip->close();
        wp_delete_file($temp);

        $last = 0;
        foreach ($doc->getElementsByTagNameNS('*', 'row') as $row) {
            $number = (int) $row->getAttribute('r') ?: $last + 1;
            if ($number <= $last || $number > UnitImport::MAX_ROWS * 5) {
                continue;
            }
            for ($i = $last + 1; $i < $number; $i++) {
                $result['rows'][$i] = array(); // missing (empty) rows
            }
            $last   = $number;
            $cells  = array();
            $column = -1;
            foreach ($row->childNodes as $cell) {
                if ($cell->nodeType !== XML_ELEMENT_NODE || $cell->localName !== 'c') {
                    continue;
                }
                $column = self::column_index($cell->getAttribute('r'), $column + 1);
                if ($column > 200) {
                    continue;
                }
                $cells[$column] = self::cell_value($cell, $strings, $dates);
            }
            $row_cells = array();
            if ($cells) {
                for ($i = 0, $max = max(array_keys($cells)); $i <= $max; $i++) {
                    $row_cells[] = $cells[$i] ?? '';
                }
            }
            $result['rows'][$number] = $row_cells;
        }
        if (!$result['rows']) {
            $result['error'] = __('The file is empty.', 'building-explorer');
        }
        return $result;
    }

    /**
     * Simple workbook: one sheet, bold frozen header, columns in $numeric written as numbers.
     *
     * @param string[]   $header
     * @param string[][] $rows
     * @param int[]      $numeric column indexes (0-based) with numbers (written with . or , as decimal point)
     * @return string xlsx bytes ('' when the server cannot create zip files)
     */
    public static function write(string $sheet_name, array $header, array $rows, array $numeric = array()): string
    {
        if (!class_exists('ZipArchive')) {
            return '';
        }
        $xml   = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $esc   = function (string $text): string {
            // Characters not allowed in XML 1.0 are dropped.
            $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
            return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
        };
        $cell  = function (int $col, int $row, string $value, bool $number, int $style) use ($esc): string {
            $ref = self::column_letters($col) . $row;
            $s   = $style ? ' s="' . $style . '"' : '';
            if ($value === '') {
                return '';
            }
            if ($number && preg_match('/^-?\d{1,15}([.,]\d+)?$/', $value)) {
                return '<c r="' . $ref . '"' . $s . '><v>' . str_replace(',', '.', $value) . '</v></c>';
            }
            // Text cell: inline strings are never formulas, so the export's apostrophe protection is not needed.
            if (preg_match("/^'[=+\\-@]/", $value)) {
                $value = substr($value, 1);
            }
            return '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">' . $esc($value) . '</t></is></c>';
        };

        $data = '';
        foreach (array_merge(array($header), array_values($rows)) as $index => $values) {
            $line = '';
            foreach (array_values($values) as $col => $value) {
                $line .= $cell($col, $index + 1, (string) $value, $index > 0 && in_array($col, $numeric, true), $index === 0 ? 1 : 0);
            }
            $data .= '<row r="' . ($index + 1) . '">' . $line . '</row>';
        }
        $widths = '';
        foreach (array_values($header) as $col => $title) {
            $width   = max(10, min(40, mb_strlen((string) $title) + 4));
            $widths .= '<col min="' . ($col + 1) . '" max="' . ($col + 1) . '" width="' . $width . '" customWidth="1"/>';
        }

        $files = array(
            '[Content_Types].xml'        => $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels'                => $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml'            => $xml . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $esc(self::sheet_name($sheet_name)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml'              => $xml . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
            // sheetFormatPr: without a default row height the macOS preview (Quick Look) draws the first data row
            // as tall as the screen under the frozen header – the file looked empty.
            'xl/worksheets/sheet1.xml'   => $xml . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/><cols>' . $widths . '</cols><sheetData>' . $data . '</sheetData></worksheet>',
        );

        $temp = self::temp_file();
        $zip  = new \ZipArchive();
        if ($temp === '' || $zip->open($temp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return '';
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($temp); // phpcs:ignore WordPress.WP.AlternativeFunctions
        wp_delete_file($temp);
        return $bytes;
    }

    // ---------- Reading helpers ----------

    private static function temp_file(): string
    {
        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        return (string) wp_tempnam('bexp-sheet');
    }

    /** XML entry of the workbook as DOM (null = missing, too large, with a DOCTYPE or not XML). */
    private static function xml(\ZipArchive $zip, string $name): ?\DOMDocument
    {
        $stat = $zip->statName($name);
        if (!$stat || (int) $stat['size'] > self::MAX_XML) {
            return null;
        }
        $content = $zip->getFromName($name);
        if (!is_string($content) || $content === '' || stripos($content, '<!DOCTYPE') !== false) {
            return null;
        }
        $doc      = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded   = $doc->loadXML($content, LIBXML_NONET | LIBXML_COMPACT | (defined('LIBXML_PARSEHUGE') ? LIBXML_PARSEHUGE : 0));
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $loaded ? $doc : null;
    }

    /** Path of the first visible sheet (via the workbook relationships). */
    private static function first_sheet(\ZipArchive $zip, \DOMDocument $workbook): string
    {
        $rels    = self::xml($zip, 'xl/_rels/workbook.xml.rels');
        $targets = array();
        if ($rels) {
            foreach ($rels->getElementsByTagNameNS('*', 'Relationship') as $rel) {
                $targets[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
            }
        }
        foreach ($workbook->getElementsByTagNameNS('*', 'sheet') as $sheet) {
            if (in_array($sheet->getAttribute('state'), array('hidden', 'veryHidden'), true)) {
                continue;
            }
            $id = '';
            foreach ($sheet->attributes as $attribute) {
                if ($attribute->localName === 'id') {
                    $id = $attribute->value;
                }
            }
            $target = $targets[$id] ?? '';
            if ($target === '') {
                break;
            }
            $path = strpos($target, '/') === 0 ? ltrim($target, '/') : 'xl/' . $target;
            // "xl/worksheets/../worksheets/sheet1.xml" -> normalized
            $parts = array();
            foreach (explode('/', $path) as $part) {
                if ($part === '..') {
                    array_pop($parts);
                } elseif ($part !== '.' && $part !== '') {
                    $parts[] = $part;
                }
            }
            return implode('/', $parts);
        }
        return $zip->locateName('xl/worksheets/sheet1.xml') !== false ? 'xl/worksheets/sheet1.xml' : '';
    }

    /** @return string[] shared strings (rich text joined, phonetic hints skipped) */
    private static function shared_strings(\ZipArchive $zip): array
    {
        $doc = self::xml($zip, 'xl/sharedStrings.xml');
        if (!$doc) {
            return array();
        }
        $strings = array();
        foreach ($doc->getElementsByTagNameNS('*', 'si') as $item) {
            $strings[] = self::text($item);
        }
        return $strings;
    }

    /** Text of <si> / <is>: all <t> except those inside phonetic runs (<rPh>). */
    private static function text(\DOMElement $element): string
    {
        $text = '';
        foreach ($element->getElementsByTagNameNS('*', 't') as $node) {
            if ($node->parentNode && $node->parentNode->localName === 'rPh') {
                continue;
            }
            $text .= $node->textContent;
        }
        return $text;
    }

    private static function boolean_1904(\DOMDocument $workbook): bool
    {
        foreach ($workbook->getElementsByTagNameNS('*', 'workbookPr') as $pr) {
            return in_array($pr->getAttribute('date1904'), array('1', 'true'), true);
        }
        return false;
    }

    /**
     * Cell styles that show a date: [style index => true], plus key 'base' with the epoch offset.
     *
     * @return array<int|string, mixed>
     */
    private static function date_styles(\ZipArchive $zip, bool $is_1904): array
    {
        $dates = array('base' => $is_1904 ? 24107 : 25569); // days between the Excel epoch and 1970-01-01
        $doc   = self::xml($zip, 'xl/styles.xml');
        if (!$doc) {
            return $dates;
        }
        $custom = array();
        foreach ($doc->getElementsByTagNameNS('*', 'numFmt') as $format) {
            // Date when it has d / y (outside quotes and [colors]), e.g. "dd.mm.yyyy", not "0.00 \"m2\"".
            $code = (string) preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', $format->getAttribute('formatCode'));
            if (preg_match('/[dy]/i', $code)) {
                $custom[(int) $format->getAttribute('numFmtId')] = true;
            }
        }
        foreach ($doc->getElementsByTagNameNS('*', 'cellXfs') as $list) {
            $index = 0;
            foreach ($list->childNodes as $xf) {
                if ($xf->nodeType !== XML_ELEMENT_NODE || $xf->localName !== 'xf') {
                    continue;
                }
                $id = (int) $xf->getAttribute('numFmtId');
                if (in_array($id, self::DATE_FORMATS, true) || isset($custom[$id])) {
                    $dates[$index] = true;
                }
                $index++;
            }
            break;
        }
        return $dates;
    }

    /** "C7" -> 2; no reference -> the next column. */
    private static function column_index(string $ref, int $next): int
    {
        if (!preg_match('/^([A-Z]{1,3})\d*$/i', $ref, $match)) {
            return $next;
        }
        $index = 0;
        foreach (str_split(strtoupper($match[1])) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }
        return $index - 1;
    }

    private static function column_letters(int $index): string
    {
        $letters = '';
        for ($index++; $index > 0; $index = intdiv($index - 1, 26)) {
            $letters = chr(65 + ($index - 1) % 26) . $letters;
        }
        return $letters;
    }

    /** Excel allows max. 31 characters, without : \ / ? * [ ]. */
    private static function sheet_name(string $name): string
    {
        $name = trim((string) preg_replace('/[:\\\\\/?*\[\]]/', ' ', $name));
        return $name === '' ? 'Sheet1' : mb_substr($name, 0, 31);
    }

    /** Value of one <c> as text (numbers without float noise, dates as YYYY-MM-DD). */
    private static function cell_value(\DOMElement $cell, array $strings, array $dates): string
    {
        $type  = $cell->getAttribute('t');
        $value = null;
        foreach ($cell->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            if ($type === 'inlineStr' && $child->localName === 'is') {
                return self::text($child);
            }
            if ($child->localName === 'v') {
                $value = $child->textContent;
            }
        }
        if ($value === null) {
            return '';
        }
        switch ($type) {
            case 's':
                return $strings[(int) $value] ?? '';
            case 'b':
                return $value === '1' ? '1' : '0';
            case 'e':
                return ''; // #N/A, #DIV/0! …
            case 'str':
            case 'inlineStr':
                return $value;
        }
        if (!is_numeric($value)) {
            return $value;
        }
        $number = (float) $value;
        $style  = (int) $cell->getAttribute('s');
        if (!empty($dates[$style]) && $number > 0 && $number < 2958466) {
            return gmdate('Y-m-d', (int) round(($number - $dates['base']) * 86400));
        }
        // 64.400000000000006 -> "64.4"; 500000 -> "500000"
        if (abs($number) >= 1e15) {
            return $value;
        }
        $text = rtrim(rtrim(number_format($number, 8, '.', ''), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }
}
