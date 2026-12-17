<?php

namespace App\OpenData\Writers;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * xlsx/<table>.xlsx: one workbook a table, right to left, the columns' names in bold on the first row. A table longer
 * than a sheet goes on in a second sheet with the same header; a cell longer than Excel takes is cut with «…».
 */
final class XlsxWriter implements TableWriter
{
    public const SHEET_ROWS = 1_048_575;

    public const CELL_LIMIT = 32767;

    private ?Writer $writer = null;

    private array $header = [];

    private int $rows = 0;

    private int $sheet = 1;

    private string $name = '';

    private array $files = [];

    public function __construct(private readonly string $dir, private readonly string $temp)
    {
    }

    public function begin(array $table): void
    {
        @mkdir("{$this->dir}/xlsx", 0775, true);
        $path = "xlsx/{$table['name']}.xlsx";
        $options = new Options;
        $options->setTempFolder($this->temp);
        $this->writer = new Writer($options);
        $this->writer->openToFile("{$this->dir}/{$path}");
        $this->header = array_column($table['columns'], 0);
        $this->rows = 0;
        $this->sheet = 1;
        $this->name = $table['name'];
        $this->startSheet();
        $this->files[] = $path;
    }

    public function row(array $values): void
    {
        if ($this->rows === self::SHEET_ROWS) {
            $this->writer->addNewSheetAndMakeItCurrent();
            $this->startSheet();
            $this->rows = 0;
        }
        $this->writer->addRow(Row::fromValues(array_map(self::cell(...), $values)));
        $this->rows++;
    }

    public function end(): void
    {
        $this->writer->close();
        $this->writer = null;
    }

    public function finish(): void
    {
    }

    public function files(): array
    {
        return $this->files;
    }

    private function startSheet(): void
    {
        $sheet = $this->writer->getCurrentSheet();
        $sheet->setSheetView((new SheetView)->setRightToLeft(true));
        $sheet->setName(mb_substr($this->name, 0, 27) . ($this->sheet > 1 ? " {$this->sheet}" : ''));
        $this->sheet++;
        $this->writer->addRow(Row::fromValues($this->header, (new Style)->setFontBold()));
    }

    private static function cell(mixed $value): mixed
    {
        $value = CsvWriter::cell($value);

        return is_string($value) && mb_strlen($value) > self::CELL_LIMIT ? mb_substr($value, 0, self::CELL_LIMIT - 1) . '…' : $value;
    }
}
