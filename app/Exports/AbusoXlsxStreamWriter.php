<?php

namespace App\Exports;

use App\Services\LMS\Abuso\AbusoAnswerReportService;
use RuntimeException;
use Throwable;
use XMLWriter;
use ZipArchive;

/**
 * Memory-bounded XLSX writer for ABUSO.
 *
 * PhpSpreadsheet builds a cell object per cell (a 1.7M-cell school export needs
 * far more than 256M), so this writer streams the sheet XML straight to a temp
 * file with XMLWriter and only assembles the package with ZipArchive.
 *
 * Every text value is written as an inline string, never as a formula. Numbers
 * stay numeric. No question/option text is written by this class; it only
 * serialises the keys provided by AbusoAnswerReportService::COLUMNS.
 */
class AbusoXlsxStreamWriter
{
    private const SHEET_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';

    private const MAX_CELL_CHARS = 32767;

    private const NUMERIC_COLUMNS = ['No Soal', 'Skor', 'Bobot'];

    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     */
    public function write(iterable $rows, string $path, string $sheetName = 'ABUSO (BETA)'): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Tidak dapat membuat direktori tujuan export ABUSO.');
        }

        $sheetPath = tempnam(sys_get_temp_dir(), 'abuso-sheet-');

        if ($sheetPath === false) {
            throw new RuntimeException('Tidak dapat membuat file sementara sheet ABUSO.');
        }

        $zip = new ZipArchive;
        $opened = false;

        try {
            $lastRow = $this->writeSheetXml($rows, $sheetPath);

            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Tidak dapat membuat file XLSX ABUSO.');
            }

            $opened = true;

            $this->addPackageParts($zip, $sheetPath, $sheetName, $lastRow);

            $zip->close();
            $opened = false;
        } catch (Throwable $exception) {
            if ($opened) {
                try {
                    $zip->close();
                } catch (Throwable) {
                    // Never let a close failure mask the original exception.
                }
            }

            @unlink($path);

            throw $exception;
        } finally {
            @unlink($sheetPath);
        }
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return int last written spreadsheet row
     */
    private function writeSheetXml(iterable $rows, string $sheetPath): int
    {
        $xml = new XMLWriter;

        if (! $xml->openUri($sheetPath)) {
            throw new RuntimeException('Tidak dapat menulis file sementara sheet ABUSO.');
        }

        $xml->setIndent(false);
        $xml->startDocument('1.0', 'UTF-8', 'yes');

        $xml->startElement('worksheet');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $xml->startElement('sheetViews');
        $xml->startElement('sheetView');
        $xml->writeAttribute('workbookViewId', '0');
        $xml->startElement('pane');
        $xml->writeAttribute('ySplit', '1');
        $xml->writeAttribute('topLeftCell', 'A2');
        $xml->writeAttribute('activePane', 'bottomLeft');
        $xml->writeAttribute('state', 'frozen');
        $xml->endElement(); // pane
        $xml->endElement(); // sheetView
        $xml->endElement(); // sheetViews

        $xml->startElement('sheetData');

        $rowNumber = 1;
        $this->startRow($xml, $rowNumber);

        foreach (AbusoAnswerReportService::COLUMNS as $index => $column) {
            $this->writeCell($xml, $this->columnLetter($index + 1).$rowNumber, $column, true, false);
        }

        $this->endRow($xml);

        foreach ($rows as $row) {
            $rowNumber++;
            $this->startRow($xml, $rowNumber);

            foreach (AbusoAnswerReportService::COLUMNS as $index => $column) {
                if (! is_array($row) || ! array_key_exists($column, $row)) {
                    continue;
                }

                $this->writeCell(
                    $xml,
                    $this->columnLetter($index + 1).$rowNumber,
                    $row[$column],
                    false,
                    in_array($column, self::NUMERIC_COLUMNS, true)
                );
            }

            $this->endRow($xml);
        }

        $xml->endElement(); // sheetData

        $xml->startElement('autoFilter');
        $xml->writeAttribute('ref', 'A1:'.$this->columnLetter(count(AbusoAnswerReportService::COLUMNS)).$rowNumber);
        $xml->endElement(); // autoFilter

        $xml->endElement(); // worksheet
        $xml->endDocument();
        $xml->flush();
        unset($xml);

        return $rowNumber;
    }

    private function startRow(XMLWriter $xml, int $rowNumber): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $rowNumber);
    }

    private function endRow(XMLWriter $xml): void
    {
        $xml->endElement(); // row
    }

    /**
     * @param  mixed  $value
     */
    private function writeCell(XMLWriter $xml, string $reference, $value, bool $header, bool $numericColumn): void
    {
        if (! $header && ($value === null || $value === '')) {
            return;
        }

        $isNumeric = ! $header && (
            is_int($value)
            || is_float($value)
            || ($numericColumn && is_string($value) && is_numeric(trim($value)))
        );

        $xml->startElement('c');
        $xml->writeAttribute('r', $reference);

        if ($header) {
            $xml->writeAttribute('s', '1');
        }

        if ($isNumeric) {
            $numeric = is_string($value) ? trim($value) : $value;

            if (is_float($numeric) && ! is_finite($numeric)) {
                $xml->endElement(); // c

                return;
            }

            $xml->startElement('v');
            $xml->text((string) $numeric);
            $xml->endElement(); // v

            $xml->endElement(); // c

            return;
        }

        $xml->writeAttribute('t', 'inlineStr');
        $xml->startElement('is');
        $xml->startElement('t');
        $xml->writeAttribute('xml:space', 'preserve');
        $xml->text($this->sanitizeText((string) $value));
        $xml->endElement(); // t
        $xml->endElement(); // is
        $xml->endElement(); // c
    }

    private function sanitizeText(string $value): string
    {
        if (preg_match('//u', $value) !== 1) {
            $converted = function_exists('mb_convert_encoding')
                ? mb_convert_encoding($value, 'UTF-8', 'UTF-8')
                : $value;

            if (is_string($converted)) {
                $value = $converted;
            }
        }

        // XML 1.0 forbids these C0 control characters.
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? $value;

        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, self::MAX_CELL_CHARS, 'UTF-8');
        }

        return substr($value, 0, self::MAX_CELL_CHARS);
    }

    private function addPackageParts(ZipArchive $zip, string $sheetPath, string $sheetName, int $lastRow): void
    {
        $lastColumn = $this->columnLetter(count(AbusoAnswerReportService::COLUMNS));
        $sheetName = $this->escapeAttribute($this->sanitizeSheetName($sheetName));

        $parts = [
            '[Content_Types].xml' => $this->contentTypesXml(),
            '_rels/.rels' => $this->rootRelsXml(),
            'xl/workbook.xml' => $this->workbookXml($sheetName),
            'xl/_rels/workbook.xml.rels' => $this->workbookRelsXml(),
            'xl/styles.xml' => $this->stylesXml(),
        ];

        foreach ($parts as $entryName => $contents) {
            if (! $zip->addFromString($entryName, $contents)) {
                throw new RuntimeException('Gagal menulis bagian XLSX ABUSO: '.$entryName);
            }
        }

        if (! $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml')) {
            throw new RuntimeException('Gagal menulis worksheet XLSX ABUSO.');
        }

        if ($lastRow < 1) {
            throw new RuntimeException('Worksheet ABUSO kosong.');
        }
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="'.self::SHEET_CONTENT_TYPE.'"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }

    private function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(string $escapedSheetName): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$escapedSheetName.'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    private function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    private function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="2">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'</fills>'
            .'<borders count="1"><border/></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    private function sanitizeSheetName(string $sheetName): string
    {
        $sheetName = preg_replace('/[\[\]\:\*\?\/\\\\]/', '', $sheetName) ?? '';
        $sheetName = trim($sheetName);

        if (function_exists('mb_substr')) {
            $sheetName = mb_substr($sheetName, 0, 31, 'UTF-8');
        } else {
            $sheetName = substr($sheetName, 0, 31);
        }

        return $sheetName === '' ? 'ABUSO' : $sheetName;
    }

    private function escapeAttribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Spreadsheet column letters for a 1-based index (A, B, ... T, ... AA).
     */
    private function columnLetter(int $index): string
    {
        $letters = '';

        while ($index > 0) {
            $index--;
            $letters = chr(65 + ($index % 26)).$letters;
            $index = intdiv($index, 26);
        }

        return $letters;
    }
}
