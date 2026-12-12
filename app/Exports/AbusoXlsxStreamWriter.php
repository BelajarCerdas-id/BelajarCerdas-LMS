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
 * far more than 256M), so this writer streams every sheet straight to its own
 * temp file with XMLWriter and only assembles the package with ZipArchive.
 *
 * The workbook has four worksheets, in this order:
 *   1. Dashboard  (visible, active)  - written last, formulas over Raw Data
 *   2. ABUSO      (visible)          - one grouped block per assessment
 *   3. Raw Data   (visible)          - the 20 display columns, streamed
 *   4. Lists      (hidden)           - sorted filter sources for the dashboard
 *
 * The single pass over `$rows` writes Raw Data row-by-row and keeps only one
 * assessment's students buffered for the ABUSO block. Every text value is an
 * inline string, never a formula; only the dashboard carries `<f>` cells.
 * No question/option text is written by this class.
 */
class AbusoXlsxStreamWriter
{
    private const SHEET_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';

    private const MAX_CELL_CHARS = 32767;

    private const NUMERIC_COLUMNS = ['No Soal', 'Skor', 'Bobot'];

    private const SHEET_DASHBOARD = 'Dashboard';

    private const SHEET_RAW = 'Raw Data';

    private const SHEET_LISTS = 'Lists';

    /**
     * Raw Data display columns -> hidden Lists column. Used to build the
     * dashboard dropdown sources in this exact order: Sekolah, Mapel, Kelas,
     * Guru, Assessment.
     */
    private const LIST_COLUMNS = [
        'Sekolah' => 'A',
        'Mapel' => 'B',
        'Kelas' => 'C',
        'Guru' => 'D',
        'Assessment' => 'E',
    ];

    /**
     * Dashboard filter cell -> [Raw Data column letter, filter cell].
     * Raw Data columns: Sekolah A, Assessment C, Mapel E, Kelas F, Guru H.
     */
    private const DASHBOARD_FILTERS = [
        'Sekolah' => ['A', '$B$4'],
        'Mapel' => ['E', '$B$5'],
        'Kelas' => ['F', '$B$6'],
        'Guru' => ['H', '$B$7'],
        'Assessment' => ['C', '$B$8'],
    ];

    /**
     * COLUMNS[16] is 'Status', i.e. spreadsheet column Q. (Column R is
     * 'Status Jawaban'.) Keep this constant in sync with COLUMNS.
     */
    private const RAW_STATUS_COLUMN = 'Q';

    private const STATUSES = ['Benar', 'Salah', 'Parsial', 'Kosong', 'Belum Dinilai'];

    /**
     * Question score used by the ABUSO sheet and its TOTAL row. A null value
     * (Belum Dinilai) is rendered as a blank cell and excluded from the
     * denominator; a question not offered to a student has no entry at all.
     */
    private const STATUS_VALUES = [
        'Benar' => 1.0,
        'Parsial' => 0.5,
        'Salah' => 0.0,
        'Kosong' => 0.0,
        'Belum Dinilai' => null,
    ];

    private const STATUS_STYLES = [
        'Benar' => self::STYLE_ICON_BENAR,
        'Salah' => self::STYLE_ICON_SALAH,
        'Parsial' => self::STYLE_ICON_PARSIAL,
        'Kosong' => self::STYLE_ICON_KOSONG,
        'Belum Dinilai' => self::STYLE_ICON_BELUM,
    ];

    private const LEGEND = '1=Benar · 0.5=Parsial · 0=Salah/Kosong · kosong=Belum Dinilai · TOTAL % = rata-rata nilai soal (Belum Dinilai tidak dihitung) · Ungu = soal essay';

    // --- cellXfs indexes -----------------------------------------------------
    private const STYLE_DEFAULT = 0;

    private const STYLE_HEADER = 1;

    private const STYLE_TITLE = 2;

    private const STYLE_SECTION = 3;

    private const STYLE_FILTER_LABEL = 4;

    private const STYLE_FILTER = 5;

    private const STYLE_KPI_LABEL = 6;

    private const STYLE_PERCENT = 8;

    private const STYLE_ICON_BENAR = 9;

    private const STYLE_ICON_SALAH = 10;

    private const STYLE_ICON_PARSIAL = 11;

    private const STYLE_ICON_KOSONG = 12;

    private const STYLE_ICON_BELUM = 13;

    private const STYLE_ABUSO_HEADER = 14;

    private const STYLE_ABUSO_TOTAL = 15;

    private const STYLE_CARD_GREEN = 16;

    private const STYLE_CARD_RED = 17;

    private const STYLE_CARD_AMBER = 18;

    private const STYLE_CARD_GRAY = 19;

    private const STYLE_CARD_BLUE = 20;

    private const STYLE_NOTE = 21;

    private const STYLE_PERCENT_BOLD = 22;

    private const STYLE_ABUSO_HEADER_ESSAY = 23;

    private const STYLE_PERCENT_ESSAY = 24;

    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     */
    public function write(iterable $rows, string $path): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Tidak dapat membuat direktori tujuan export ABUSO.');
        }

        $tempFiles = [];
        $zip = new ZipArchive;
        $opened = false;

        try {
            $rawPath = $this->createTempFile('abuso-raw-', $tempFiles);
            $abusoPath = $this->createTempFile('abuso-abuso-', $tempFiles);
            $dashboardPath = $this->createTempFile('abuso-dashboard-', $tempFiles);
            $listsPath = $this->createTempFile('abuso-lists-', $tempFiles);

            $lists = array_fill_keys(array_keys(self::LIST_COLUMNS), []);

            $rawLastRow = $this->writeStreamingSheets($rows, $rawPath, $abusoPath, $lists);

            $this->writeDashboardSheet($dashboardPath, $rawLastRow);
            $this->writeListsSheet($listsPath, $lists);

            $listLastRows = [];

            foreach (array_keys(self::LIST_COLUMNS) as $column) {
                $listLastRows[$column] = $this->listLastRow($lists, $column);
            }

            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Tidak dapat membuat file XLSX ABUSO.');
            }

            $opened = true;

            $this->addPackageParts(
                $zip,
                [$dashboardPath, $abusoPath, $rawPath, $listsPath],
                $listLastRows
            );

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
            foreach ($tempFiles as $tempFile) {
                @unlink($tempFile);
            }
        }
    }

    /**
     * @param  array<int, string>  $tempFiles
     */
    private function createTempFile(string $prefix, array &$tempFiles): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);

        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat file sementara sheet ABUSO.');
        }

        $tempFiles[] = $path;

        return $path;
    }

    /**
     * Open a worksheet root and return its writer (sheetData stays open).
     */
    private function openWorksheet(string $path): XMLWriter
    {
        $xml = new XMLWriter;

        if (! $xml->openUri($path)) {
            throw new RuntimeException('Tidak dapat menulis file sementara sheet ABUSO.');
        }

        $xml->setIndent(false);
        $xml->startDocument('1.0', 'UTF-8', 'yes');

        $xml->startElement('worksheet');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return $xml;
    }

    private function finishWorksheet(XMLWriter $xml): void
    {
        $xml->endElement(); // worksheet
        $xml->endDocument();
        $xml->flush();
        unset($xml);
    }

    /**
     * One pass over the rows: Raw Data row-by-row plus one buffered ABUSO block
     * per assessment. Lists are accumulated on the same pass.
     *
     * @param  iterable<int, array<string, mixed>>  $rows
     * @param  array<string, array<string, bool>>  $lists
     * @return int last written Raw Data row
     */
    private function writeStreamingSheets(iterable $rows, string $rawPath, string $abusoPath, array &$lists): int
    {
        $raw = $this->openWorksheet($rawPath);
        $abuso = $this->openWorksheet($abusoPath);

        $this->startRawSheet($raw);
        $this->startAbusoSheet($abuso);

        $rawRow = 1;
        $abusoRow = 4;
        $mergeRefs = [];
        $block = null;

        foreach ($rows as $row) {
            $rawRow++;
            $this->writeRawRow($raw, $rawRow, $row);
            $this->collectListValues($lists, $row);

            // The synthetic/empty rows used by callers that only exercise the
            // raw stream carry no grouping meta: keep them out of the ABUSO
            // buffer so memory stays flat.
            if (! is_array($row) || ! array_key_exists('__assessment_id', $row)) {
                continue;
            }

            $assessmentId = (int) $row['__assessment_id'];

            if ($block !== null && $block['assessment_id'] !== $assessmentId) {
                $abusoRow = $this->flushAbusoBlock($abuso, $block, $mergeRefs, $abusoRow);
                $block = null;
            }

            if ($block === null) {
                $block = [
                    'assessment_id' => $assessmentId,
                    'info' => [
                        'Assessment' => (string) ($row['Assessment'] ?? ''),
                        'Sekolah' => (string) ($row['Sekolah'] ?? ''),
                        'Mapel' => (string) ($row['Mapel'] ?? ''),
                        'Kelas' => (string) ($row['Kelas'] ?? ''),
                        'Guru' => (string) ($row['Guru'] ?? ''),
                    ],
                    'students' => [],
                    'questions' => [],
                ];
            }

            $this->accumulateAbusoRow($block, $row);
        }

        if ($block !== null) {
            $abusoRow = $this->flushAbusoBlock($abuso, $block, $mergeRefs, $abusoRow);
        }

        $raw->endElement(); // sheetData

        $raw->startElement('autoFilter');
        $raw->writeAttribute('ref', 'A1:'.$this->columnLetter(count(AbusoAnswerReportService::COLUMNS)).max(1, $rawRow));
        $raw->endElement(); // autoFilter

        $this->finishWorksheet($raw);

        $abuso->endElement(); // sheetData

        if (! empty($mergeRefs)) {
            $abuso->startElement('mergeCells');
            $abuso->writeAttribute('count', (string) count($mergeRefs));

            foreach ($mergeRefs as $mergeRef) {
                $abuso->startElement('mergeCell');
                $abuso->writeAttribute('ref', $mergeRef);
                $abuso->endElement(); // mergeCell
            }

            $abuso->endElement(); // mergeCells
        }

        $this->finishWorksheet($abuso);

        return $rawRow;
    }

    private function startRawSheet(XMLWriter $xml): void
    {
        $this->writeFrozenHeaderView($xml);

        $xml->startElement('cols');

        $widths = [24, 12, 28, 12, 20, 12, 12, 22, 24, 14, 8, 10, 20, 20, 8, 8, 14, 14, 16, 16];

        foreach ($widths as $index => $width) {
            $this->writeColumnWidth($xml, $index + 1, $width);
        }

        $xml->endElement(); // cols

        $xml->startElement('sheetData');

        $this->startRow($xml, 1);

        foreach (AbusoAnswerReportService::COLUMNS as $index => $column) {
            $this->writeInlineCell($xml, $this->columnLetter($index + 1).'1', $column, self::STYLE_HEADER);
        }

        $this->endRow($xml);
    }

    private function startAbusoSheet(XMLWriter $xml): void
    {
        $this->writeFrozenHeaderView($xml);

        $xml->startElement('cols');
        $this->writeColumnWidth($xml, 1, 6);
        $this->writeColumnWidth($xml, 2, 30);
        $this->writeColumnWidth($xml, 3, 14);
        $xml->endElement(); // cols

        $xml->startElement('sheetData');

        $this->startRow($xml, 1);
        $this->writeInlineCell($xml, 'A1', 'ABUSO (BETA) — Rekap Jawaban per Assessment', self::STYLE_TITLE);
        $this->endRow($xml);

        $this->startRow($xml, 2);
        $this->writeInlineCell($xml, 'A2', self::LEGEND, self::STYLE_NOTE);
        $this->endRow($xml);
    }

    private function writeFrozenHeaderView(XMLWriter $xml): void
    {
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
    }

    private function writeColumnWidth(XMLWriter $xml, int $index, float $width): void
    {
        $xml->startElement('col');
        $xml->writeAttribute('min', (string) $index);
        $xml->writeAttribute('max', (string) $index);
        $xml->writeAttribute('width', (string) $width);
        $xml->writeAttribute('customWidth', '1');
        $xml->endElement(); // col
    }

    /**
     * @param  mixed  $row
     */
    private function writeRawRow(XMLWriter $xml, int $rowNumber, $row): void
    {
        if (! is_array($row)) {
            return;
        }

        $this->startRow($xml, $rowNumber);

        foreach (AbusoAnswerReportService::COLUMNS as $index => $column) {
            if (! array_key_exists($column, $row)) {
                continue;
            }

            $this->writeDisplayCell(
                $xml,
                $this->columnLetter($index + 1).$rowNumber,
                $row[$column],
                in_array($column, self::NUMERIC_COLUMNS, true)
            );
        }

        $this->endRow($xml);
    }

    /**
     * Append one service row to the current assessment block.
     *
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $row
     */
    private function accumulateAbusoRow(array &$block, array $row): void
    {
        $studentId = (int) ($row['__student_id'] ?? 0);
        $questionId = (int) ($row['__question_id'] ?? 0);

        $block['questions'][$questionId] = [
            'type' => (string) ($row['Tipe Soal'] ?? ''),
        ];

        if (! isset($block['students'][$studentId])) {
            $block['students'][$studentId] = [
                'name' => (string) ($row['Nama Siswa'] ?? ''),
                'nisn' => (string) ($row['NISN'] ?? ''),
                'questions' => [],
            ];
        }

        $block['students'][$studentId]['questions'][$questionId] = [
            'status' => (string) ($row['Status'] ?? ''),
            'score' => $row['Skor'] ?? null,
            'weight' => $row['Bobot'] ?? null,
        ];
    }

    /**
     * Write one assessment block and return the next free row.
     *
     * @param  array<string, mixed>  $block
     * @param  array<int, string>  $mergeRefs
     */
    private function flushAbusoBlock(XMLWriter $xml, array $block, array &$mergeRefs, int $row): int
    {
        $questionIds = array_keys($block['questions']);
        sort($questionIds, SORT_NUMERIC);

        $lastColumn = $this->columnLetter(3 + count($questionIds) + count(self::STATUSES) + 3);

        // Section row, merged across the whole block width.
        $this->startRow($xml, $row);
        $this->writeInlineCell($xml, 'A'.$row, $this->sectionLabel($block['info']), self::STYLE_SECTION);
        $this->endRow($xml);
        $mergeRefs[] = 'A'.$row.':'.$lastColumn.$row;
        $row++;

        // Header row.
        $this->startRow($xml, $row);
        $column = 1;

        $this->writeInlineCell($xml, $this->columnLetter($column++).$row, 'No', self::STYLE_ABUSO_HEADER);
        $this->writeInlineCell($xml, $this->columnLetter($column++).$row, 'Nama Siswa', self::STYLE_ABUSO_HEADER);
        $this->writeInlineCell($xml, $this->columnLetter($column++).$row, 'NISN', self::STYLE_ABUSO_HEADER);

        foreach ($questionIds as $position => $questionId) {
            $this->writeInlineCell(
                $xml,
                $this->columnLetter($column++).$row,
                'S'.($position + 1),
                $this->isEssayQuestion($block, $questionId)
                    ? self::STYLE_ABUSO_HEADER_ESSAY
                    : self::STYLE_ABUSO_HEADER
            );
        }

        foreach (['Benar', 'Salah', 'Parsial', 'Kosong', 'Belum', 'Skor', 'Bobot', '%'] as $label) {
            $this->writeInlineCell($xml, $this->columnLetter($column++).$row, $label, self::STYLE_ABUSO_HEADER);
        }

        $this->endRow($xml);
        $row++;

        $totalCounts = array_fill_keys(self::STATUSES, 0);
        $totalScore = 0.0;
        $totalWeight = 0.0;

        /** @var array<int, float> $questionValueSum */
        $questionValueSum = [];
        /** @var array<int, int> $questionValueCount */
        $questionValueCount = [];

        $students = $block['students'];
        ksort($students, SORT_NUMERIC);

        $studentNumber = 0;

        foreach ($students as $student) {
            $studentNumber++;
            $counts = array_fill_keys(self::STATUSES, 0);
            $score = 0.0;
            $weight = 0.0;

            $this->startRow($xml, $row);
            $column = 1;

            $this->writeNumericCell($xml, $this->columnLetter($column++).$row, $studentNumber);
            $this->writeInlineCell($xml, $this->columnLetter($column++).$row, (string) $student['name']);
            $this->writeInlineCell($xml, $this->columnLetter($column++).$row, (string) $student['nisn']);

            foreach ($questionIds as $questionId) {
                $cellReference = $this->columnLetter($column++).$row;

                if (! isset($student['questions'][$questionId])) {
                    // Not offered to this student: leave the aligned cell blank.
                    continue;
                }

                $entry = $student['questions'][$questionId];
                $status = $entry['status'];

                if (isset($counts[$status])) {
                    $counts[$status]++;
                }

                if (array_key_exists($status, self::STATUS_VALUES) && self::STATUS_VALUES[$status] !== null) {
                    $questionValueSum[$questionId] = ($questionValueSum[$questionId] ?? 0.0) + self::STATUS_VALUES[$status];
                    $questionValueCount[$questionId] = ($questionValueCount[$questionId] ?? 0) + 1;
                }

                if (is_numeric($entry['score'])) {
                    $score += (float) $entry['score'];
                }

                if (is_numeric($entry['weight'])) {
                    $weight += (float) $entry['weight'];
                }

                $value = self::STATUS_VALUES[$status] ?? null;

                if ($value !== null) {
                    $this->writeNumericCell($xml, $cellReference, $value, self::STATUS_STYLES[$status]);
                }
            }

            foreach (self::STATUSES as $status) {
                $totalCounts[$status] += $counts[$status];
                $this->writeNumericCell($xml, $this->columnLetter($column++).$row, $counts[$status]);
            }

            $this->writeNumericCell($xml, $this->columnLetter($column++).$row, $score);
            $this->writeNumericCell($xml, $this->columnLetter($column++).$row, $weight);
            $this->writeNumericCell($xml, $this->columnLetter($column++).$row, $this->percentage($score, $weight), self::STYLE_PERCENT);

            $this->endRow($xml);

            $totalScore += $score;
            $totalWeight += $weight;
            $row++;
        }

        // Per-exam total row.
        $this->startRow($xml, $row);
        $column = 1;

        $this->writeInlineCell($xml, $this->columnLetter($column++).$row, '', self::STYLE_ABUSO_TOTAL);
        $this->writeInlineCell($xml, $this->columnLetter($column++).$row, 'TOTAL', self::STYLE_ABUSO_TOTAL);
        $this->writeInlineCell($xml, $this->columnLetter($column++).$row, '', self::STYLE_ABUSO_TOTAL);

        foreach ($questionIds as $questionId) {
            $valueCount = $questionValueCount[$questionId] ?? 0;
            $value = $valueCount > 0
                ? $questionValueSum[$questionId] / $valueCount
                : 0.0;

            $this->writeNumericCell(
                $xml,
                $this->columnLetter($column++).$row,
                round($value, 6),
                $this->isEssayQuestion($block, $questionId)
                    ? self::STYLE_PERCENT_ESSAY
                    : self::STYLE_PERCENT
            );
        }

        foreach (self::STATUSES as $status) {
            $this->writeNumericCell($xml, $this->columnLetter($column++).$row, $totalCounts[$status], self::STYLE_ABUSO_TOTAL);
        }

        $this->writeNumericCell($xml, $this->columnLetter($column++).$row, $totalScore, self::STYLE_ABUSO_TOTAL);
        $this->writeNumericCell($xml, $this->columnLetter($column++).$row, $totalWeight, self::STYLE_ABUSO_TOTAL);
        $this->writeNumericCell($xml, $this->columnLetter($column).$row, $this->percentage($totalScore, $totalWeight), self::STYLE_PERCENT);

        $this->endRow($xml);
        $row++;

        // Blank separator row between exams.
        return $row + 1;
    }

    /**
     * @param  array<string, mixed>  $block
     */
    private function isEssayQuestion(array $block, int $questionId): bool
    {
        $type = (string) ($block['questions'][$questionId]['type'] ?? '');

        return strtoupper(trim($type)) === 'ESSAY';
    }

    /**
     * @param  array<string, string>  $info
     */
    private function sectionLabel(array $info): string
    {
        return 'Assessment: '.$info['Assessment']
            .' | Sekolah: '.$info['Sekolah']
            .' | Mapel: '.$info['Mapel']
            .' | Kelas: '.$info['Kelas']
            .' | Guru: '.$info['Guru'];
    }

    private function percentage(float $score, float $weight): float
    {
        if ($weight <= 0.0) {
            return 0.0;
        }

        return round($score / $weight, 6);
    }

    /**
     * Last row of a Lists column: row 2 is 'All', values start at row 3.
     *
     * @param  array<string, array<string, bool>>  $lists
     */
    private function listLastRow(array $lists, string $column): int
    {
        return max(2, count($lists[$column] ?? []) + 2);
    }

    /**
     * Excel refuses direct cross-sheet list sources in data validation, so the
     * dashboard dropdowns point at these workbook-level defined names instead.
     */
    private function definedNameFor(string $column): string
    {
        return 'ABUSO_'.$column;
    }

    /**
     * @param  array<string, array<string, bool>>  $lists
     * @param  mixed  $row
     */
    private function collectListValues(array &$lists, $row): void
    {
        if (! is_array($row)) {
            return;
        }

        foreach (array_keys(self::LIST_COLUMNS) as $column) {
            if (! array_key_exists($column, $row)) {
                continue;
            }

            $value = $row[$column];

            if (! is_scalar($value)) {
                continue;
            }

            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            $lists[$column][$value] = true;
        }
    }

    private function writeDashboardSheet(string $path, int $rawLastRow): void
    {
        $xml = $this->openWorksheet($path);
        $lastRow = max(2, $rawLastRow);

        $xml->startElement('sheetViews');
        $xml->startElement('sheetView');
        $xml->writeAttribute('workbookViewId', '0');
        $xml->endElement(); // sheetView
        $xml->endElement(); // sheetViews

        $xml->startElement('cols');
        $this->writeColumnWidth($xml, 1, 20);
        $this->writeColumnWidth($xml, 2, 24);
        $this->writeColumnWidth($xml, 3, 14);
        $xml->endElement(); // cols

        $xml->startElement('sheetData');

        $this->startRow($xml, 1);
        $this->writeInlineCell($xml, 'A1', 'ABUSO (BETA) — Dashboard', self::STYLE_TITLE);
        $this->endRow($xml);

        $this->startRow($xml, 3);
        $this->writeInlineCell($xml, 'A3', 'Filter', self::STYLE_SECTION);
        $this->endRow($xml);

        $labels = ['Sekolah', 'Mapel', 'Kelas', 'Guru', 'Assessment'];

        foreach ($labels as $index => $label) {
            $row = 4 + $index;

            $this->startRow($xml, $row);
            $this->writeInlineCell($xml, 'A'.$row, $label, self::STYLE_FILTER_LABEL);
            $this->writeInlineCell($xml, 'B'.$row, 'All', self::STYLE_FILTER);
            $this->endRow($xml);
        }

        $this->startRow($xml, 10);
        $this->writeInlineCell($xml, 'A10', 'Ringkasan', self::STYLE_SECTION);
        $this->endRow($xml);

        $kpis = [
            ['Total Jawaban', $this->countifsFormula($lastRow), self::STYLE_CARD_BLUE],
            ['Benar', $this->countifsFormula($lastRow, 'Benar'), self::STYLE_CARD_GREEN],
            ['Salah', $this->countifsFormula($lastRow, 'Salah'), self::STYLE_CARD_RED],
            ['Parsial', $this->countifsFormula($lastRow, 'Parsial'), self::STYLE_CARD_AMBER],
            ['Kosong', $this->countifsFormula($lastRow, 'Kosong'), self::STYLE_CARD_GRAY],
            ['Belum Dinilai', $this->countifsFormula($lastRow, 'Belum Dinilai'), self::STYLE_CARD_BLUE],
        ];

        $row = 11;

        foreach ($kpis as [$label, $formula, $style]) {
            $this->startRow($xml, $row);
            $this->writeInlineCell($xml, 'A'.$row, $label, self::STYLE_KPI_LABEL);
            $this->writeFormulaCell($xml, 'B'.$row, $formula, $style);
            $this->endRow($xml);
            $row++;
        }

        $this->startRow($xml, 17);
        $this->writeInlineCell($xml, 'A17', '% Benar', self::STYLE_KPI_LABEL);
        $this->writeFormulaCell($xml, 'B17', 'IFERROR(B12/B11,0)', self::STYLE_PERCENT_BOLD);
        $this->endRow($xml);

        $this->startRow($xml, 19);
        $this->writeInlineCell($xml, 'A19', 'Distribusi Status', self::STYLE_SECTION);
        $this->endRow($xml);

        $this->startRow($xml, 20);
        $this->writeInlineCell($xml, 'A20', 'Status', self::STYLE_HEADER);
        $this->writeInlineCell($xml, 'B20', 'Jumlah', self::STYLE_HEADER);
        $this->writeInlineCell($xml, 'C20', 'Persentase', self::STYLE_HEADER);
        $this->endRow($xml);

        $row = 21;

        foreach (self::STATUSES as $status) {
            $this->startRow($xml, $row);
            $this->writeInlineCell($xml, 'A'.$row, $status);
            $this->writeFormulaCell($xml, 'B'.$row, $this->statusCountFormula($lastRow, $row), $this->statusCardStyle($status));
            $this->writeFormulaCell($xml, 'C'.$row, 'IFERROR(B'.$row.'/$B$11,0)', self::STYLE_PERCENT);
            $this->endRow($xml);
            $row++;
        }

        $this->startRow($xml, 27);
        $this->writeInlineCell($xml, 'A27', self::LEGEND, self::STYLE_NOTE);
        $this->endRow($xml);

        $xml->endElement(); // sheetData

        $this->writeDataBar($xml, 'B12:B16', 1);
        $this->writeDataBar($xml, 'B21:B25', 2);

        $this->writeDashboardValidations($xml);

        $this->finishWorksheet($xml);
    }

    private function statusCardStyle(string $status): int
    {
        return match ($status) {
            'Benar' => self::STYLE_CARD_GREEN,
            'Salah' => self::STYLE_CARD_RED,
            'Parsial' => self::STYLE_CARD_AMBER,
            'Kosong' => self::STYLE_CARD_GRAY,
            default => self::STYLE_CARD_BLUE,
        };
    }

    private function writeDataBar(XMLWriter $xml, string $range, int $priority): void
    {
        $xml->startElement('conditionalFormatting');
        $xml->writeAttribute('sqref', $range);

        $xml->startElement('cfRule');
        $xml->writeAttribute('type', 'dataBar');
        $xml->writeAttribute('priority', (string) $priority);

        $xml->startElement('dataBar');

        $xml->startElement('cfvo');
        $xml->writeAttribute('type', 'min');
        $xml->endElement(); // cfvo

        $xml->startElement('cfvo');
        $xml->writeAttribute('type', 'max');
        $xml->endElement(); // cfvo

        $xml->startElement('color');
        $xml->writeAttribute('rgb', 'FF638EC6');
        $xml->endElement(); // color

        $xml->endElement(); // dataBar
        $xml->endElement(); // cfRule
        $xml->endElement(); // conditionalFormatting
    }

    /**
     * @param  array<string, array<string, bool>>  $lists
     */
    private function writeDashboardValidations(XMLWriter $xml): void
    {
        $xml->startElement('dataValidations');
        $xml->writeAttribute('count', '5');

        foreach (array_keys(self::LIST_COLUMNS) as $index => $column) {
            $row = 4 + $index;

            $xml->startElement('dataValidation');
            $xml->writeAttribute('type', 'list');
            $xml->writeAttribute('allowBlank', '1');
            $xml->writeAttribute('showInputMessage', '1');
            $xml->writeAttribute('showErrorMessage', '1');
            $xml->writeAttribute('showDropDown', '0');
            $xml->writeAttribute('sqref', 'B'.$row);

            $xml->startElement('formula1');
            $xml->text($this->definedNameFor($column));
            $xml->endElement(); // formula1

            $xml->endElement(); // dataValidation
        }

        $xml->endElement(); // dataValidations
    }

    private function countifsFormula(int $lastRow, ?string $status = null): string
    {
        $arguments = [];

        foreach (self::DASHBOARD_FILTERS as [$rawColumn, $filterCell]) {
            $arguments[] = "'".self::SHEET_RAW."'!\$".$rawColumn.'$2:$'.$rawColumn.'$'.$lastRow;
            $arguments[] = 'IF('.$filterCell.'="All","*",'.$filterCell.')';
        }

        if ($status !== null) {
            $arguments[] = "'".self::SHEET_RAW."'!\$".self::RAW_STATUS_COLUMN.'$2:$'.self::RAW_STATUS_COLUMN.'$'.$lastRow;
            $arguments[] = '"'.$status.'"';
        }

        return 'COUNTIFS('.implode(',', $arguments).')';
    }

    private function statusCountFormula(int $lastRow, int $row): string
    {
        // The per-status distribution must reflect the active filters, so it
        // reuses the same COUNTIFS base as the KPI cards.
        $status = self::STATUSES[$row - 21] ?? '';

        return $this->countifsFormula($lastRow, $status);
    }

    /**
     * @param  array<string, array<string, bool>>  $lists
     */
    private function writeListsSheet(string $path, array $lists): void
    {
        $xml = $this->openWorksheet($path);

        $xml->startElement('cols');

        foreach (array_keys(self::LIST_COLUMNS) as $index => $column) {
            $this->writeColumnWidth($xml, $index + 1, 24);
        }

        $xml->endElement(); // cols

        $xml->startElement('sheetData');

        $this->startRow($xml, 1);

        foreach (array_keys(self::LIST_COLUMNS) as $index => $column) {
            $this->writeInlineCell($xml, $this->columnLetter($index + 1).'1', $column, self::STYLE_HEADER);
        }

        $this->endRow($xml);

        $sorted = [];

        foreach (array_keys(self::LIST_COLUMNS) as $column) {
            $values = array_keys($lists[$column]);
            sort($values, SORT_NATURAL | SORT_FLAG_CASE);
            $sorted[$column] = $values;
        }

        $this->startRow($xml, 2);

        foreach (array_keys(self::LIST_COLUMNS) as $index => $column) {
            $this->writeInlineCell($xml, $this->columnLetter($index + 1).'2', 'All');
        }

        $this->endRow($xml);

        $maxValues = 0;

        foreach ($sorted as $values) {
            $maxValues = max($maxValues, count($values));
        }

        for ($position = 0; $position < $maxValues; $position++) {
            $row = 3 + $position;
            $this->startRow($xml, $row);

            foreach (array_keys(self::LIST_COLUMNS) as $index => $column) {
                if (! isset($sorted[$column][$position])) {
                    continue;
                }

                $this->writeInlineCell($xml, $this->columnLetter($index + 1).$row, $sorted[$column][$position]);
            }

            $this->endRow($xml);
        }

        $xml->endElement(); // sheetData

        $this->finishWorksheet($xml);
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
     * Raw Data cell: numbers stay numeric, everything else is a literal inline
     * string (never a formula).
     *
     * @param  mixed  $value
     */
    private function writeDisplayCell(XMLWriter $xml, string $reference, $value, bool $numericColumn): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $isNumeric = is_int($value)
            || is_float($value)
            || ($numericColumn && is_string($value) && is_numeric(trim($value)));

        if ($isNumeric) {
            $this->writeNumericCell($xml, $reference, $value);

            return;
        }

        $this->writeInlineCell($xml, $reference, (string) $value);
    }

    /**
     * @param  mixed  $value
     */
    private function writeNumericCell(XMLWriter $xml, string $reference, $value, ?int $style = null): void
    {
        $number = is_int($value) ? $value : (float) $value;

        if (is_float($number) && ! is_finite($number)) {
            return;
        }

        $xml->startElement('c');
        $xml->writeAttribute('r', $reference);

        if ($style !== null) {
            $xml->writeAttribute('s', (string) $style);
        }

        $xml->startElement('v');
        $xml->text((string) $number);
        $xml->endElement(); // v

        $xml->endElement(); // c
    }

    private function writeInlineCell(XMLWriter $xml, string $reference, string $value, ?int $style = null): void
    {
        $xml->startElement('c');
        $xml->writeAttribute('r', $reference);

        if ($style !== null) {
            $xml->writeAttribute('s', (string) $style);
        }

        $xml->writeAttribute('t', 'inlineStr');
        $xml->startElement('is');
        $xml->startElement('t');
        $xml->writeAttribute('xml:space', 'preserve');
        $xml->text($this->sanitizeText($value));
        $xml->endElement(); // t
        $xml->endElement(); // is
        $xml->endElement(); // c
    }

    private function writeFormulaCell(XMLWriter $xml, string $reference, string $formula, ?int $style = null): void
    {
        $xml->startElement('c');
        $xml->writeAttribute('r', $reference);

        if ($style !== null) {
            $xml->writeAttribute('s', (string) $style);
        }

        $xml->startElement('f');
        $xml->text($formula);
        $xml->endElement(); // f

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

    /**
     * @param  array<int, string>  $sheetPaths  Dashboard, ABUSO, Raw Data, Lists
     * @param  array<string, int>  $listLastRows  Lists column => last row
     */
    private function addPackageParts(ZipArchive $zip, array $sheetPaths, array $listLastRows): void
    {
        $parts = [
            '[Content_Types].xml' => $this->contentTypesXml(),
            '_rels/.rels' => $this->rootRelsXml(),
            'xl/workbook.xml' => $this->workbookXml($listLastRows),
            'xl/_rels/workbook.xml.rels' => $this->workbookRelsXml(),
            'xl/styles.xml' => $this->stylesXml(),
        ];

        foreach ($parts as $entryName => $contents) {
            if (! $zip->addFromString($entryName, $contents)) {
                throw new RuntimeException('Gagal menulis bagian XLSX ABUSO: '.$entryName);
            }
        }

        foreach ($sheetPaths as $index => $sheetPath) {
            if (! $zip->addFile($sheetPath, 'xl/worksheets/sheet'.($index + 1).'.xml')) {
                throw new RuntimeException('Gagal menulis worksheet XLSX ABUSO.');
            }
        }
    }

    private function contentTypesXml(): string
    {
        $overrides = '';

        for ($index = 1; $index <= 4; $index++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$index.'.xml"'
                .' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="'.self::SHEET_CONTENT_TYPE.'"/>'
            .$overrides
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

    /**
     * @param  array<string, int>  $listLastRows  Lists column => last row
     */
    private function workbookXml(array $listLastRows): string
    {
        $definedNames = '';

        foreach (self::LIST_COLUMNS as $column => $listColumn) {
            $lastRow = $listLastRows[$column] ?? 2;

            $definedNames .= '<definedName name="'.$this->definedNameFor($column).'">'
                .self::SHEET_LISTS.'!$'.$listColumn.'$2:$'.$listColumn.'$'.$lastRow
                .'</definedName>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<bookViews><workbookView activeTab="0"/></bookViews>'
            .'<sheets>'
            .'<sheet name="'.self::SHEET_DASHBOARD.'" sheetId="1" r:id="rId1"/>'
            .'<sheet name="ABUSO" sheetId="2" r:id="rId2"/>'
            .'<sheet name="'.self::SHEET_RAW.'" sheetId="3" r:id="rId3"/>'
            .'<sheet name="'.self::SHEET_LISTS.'" sheetId="4" r:id="rId4" state="hidden"/>'
            .'</sheets>'
            .'<definedNames>'.$definedNames.'</definedNames>'
            .'<calcPr calcId="191029" fullCalcOnLoad="1"/>'
            .'</workbook>';
    }

    private function workbookRelsXml(): string
    {
        $relationships = '';

        for ($index = 1; $index <= 4; $index++) {
            $relationships .= '<Relationship Id="rId'.$index.'"'
                .' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                .' Target="worksheets/sheet'.$index.'.xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$relationships
            .'<Relationship Id="rId5" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    private function stylesXml(): string
    {
        $fonts = [
            '<font><sz val="11"/><name val="Calibri"/></font>',
            '<font><b/><sz val="11"/><name val="Calibri"/></font>',
            '<font><b/><sz val="14"/><name val="Calibri"/></font>',
            '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>',
            '<font><b/><sz val="11"/><color rgb="FF006100"/><name val="Calibri"/></font>',
            '<font><sz val="11"/><color rgb="FF9C0006"/><name val="Calibri"/></font>',
            '<font><sz val="11"/><color rgb="FF9C6500"/><name val="Calibri"/></font>',
            '<font><sz val="11"/><color rgb="FF7F7F7F"/><name val="Calibri"/></font>',
            '<font><sz val="11"/><color rgb="FF1F4E79"/><name val="Calibri"/></font>',
            '<font><i/><sz val="10"/><color rgb="FF595959"/><name val="Calibri"/></font>',
            '<font><b/><sz val="11"/><color rgb="FF5B2C6F"/><name val="Calibri"/></font>',
        ];

        $fills = [
            '<fill><patternFill patternType="none"/></fill>',
            '<fill><patternFill patternType="gray125"/></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF2CC"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E79"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFC6EFCE"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFFFC7CE"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFFFEB9C"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFF2F2F2"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFDDEBF7"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFE4DFEC"/><bgColor indexed="64"/></patternFill></fill>',
        ];

        $thin = '<color rgb="FFBFBFBF"/>';
        $borders = [
            '<border/>',
            '<border><left style="thin">'.$thin.'</left><right style="thin">'.$thin.'</right>'
                .'<top style="thin">'.$thin.'</top><bottom style="thin">'.$thin.'</bottom><diagonal/></border>',
        ];

        // [numFmtId, fontId, fillId, borderId] indexed by STYLE_* constants.
        $cellXfs = [
            [0, 0, 0, 0], // 0 default
            [0, 1, 0, 0], // 1 raw header (kept stable)
            [0, 2, 0, 0], // 2 title
            [0, 3, 3, 0], // 3 section
            [0, 1, 0, 0], // 4 filter label
            [0, 0, 2, 1], // 5 filter cell
            [0, 0, 0, 0], // 6 kpi label
            [0, 1, 0, 0], // 7 kpi value
            [10, 0, 0, 0], // 8 percent
            [0, 4, 4, 0], // 9 icon benar
            [0, 5, 5, 0], // 10 icon salah
            [0, 6, 6, 0], // 11 icon parsial
            [0, 7, 7, 0], // 12 icon kosong
            [0, 8, 8, 0], // 13 icon belum
            [0, 1, 8, 1], // 14 abuso header
            [0, 1, 7, 1], // 15 abuso total
            [0, 4, 4, 0], // 16 card green
            [0, 5, 5, 0], // 17 card red
            [0, 6, 6, 0], // 18 card amber
            [0, 7, 7, 0], // 19 card gray
            [0, 8, 8, 0], // 20 card blue
            [0, 9, 0, 0], // 21 note
            [10, 1, 0, 0], // 22 percent bold
            [0, 10, 9, 1], // 23 abuso header essay (purple)
            [10, 10, 9, 1], // 24 percent essay
        ];

        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';

        $xml .= '<fonts count="'.count($fonts).'">'.implode('', $fonts).'</fonts>';
        $xml .= '<fills count="'.count($fills).'">'.implode('', $fills).'</fills>';
        $xml .= '<borders count="'.count($borders).'">'.implode('', $borders).'</borders>';
        $xml .= '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';

        $xml .= '<cellXfs count="'.count($cellXfs).'">';

        foreach ($cellXfs as [$numberFormat, $font, $fill, $border]) {
            $xml .= '<xf numFmtId="'.$numberFormat.'" fontId="'.$font.'" fillId="'.$fill.'" borderId="'.$border.'" xfId="0"';

            if ($numberFormat !== 0) {
                $xml .= ' applyNumberFormat="1"';
            }

            if ($font !== 0) {
                $xml .= ' applyFont="1"';
            }

            if ($fill !== 0) {
                $xml .= ' applyFill="1"';
            }

            if ($border !== 0) {
                $xml .= ' applyBorder="1"';
            }

            $xml .= '/>';
        }

        $xml .= '</cellXfs>';

        $xml .= '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>';
        $xml .= '</styleSheet>';

        return $xml;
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
