<?php

namespace App\Exports;

use App\Services\LMS\Abuso\AbusoAnswerReportService;
use Iterator;
use Maatwebsite\Excel\Concerns\FromIterator;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * ABUSO (BETA) answers-only export: one header row, one row per student+question.
 * The service rows already exclude every question/option text column.
 *
 * Student names and free-text answers are student-controlled, so any string
 * that could be read as a spreadsheet formula is written as an explicit string
 * instead of a formula (CSV/Excel formula-injection guard).
 */
class AbusoAnswersExport extends DefaultValueBinder implements FromIterator, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    protected Iterator $rows;

    protected string $title;

    public function __construct(Iterator $rows, string $title = 'ABUSO (BETA)')
    {
        $this->rows = $rows;
        $this->title = $title;
    }

    /**
     * Neutralise formula-leading strings while keeping numbers numeric.
     *
     * @param  mixed  $value
     */
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * @return Iterator<int, array<int, mixed>>
     */
    public function iterator(): Iterator
    {
        foreach ($this->rows as $row) {
            $ordered = [];

            foreach (AbusoAnswerReportService::COLUMNS as $column) {
                $ordered[] = $row[$column] ?? '';
            }

            yield $ordered;
        }
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return AbusoAnswerReportService::COLUMNS;
    }

    public function title(): string
    {
        return $this->title;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
