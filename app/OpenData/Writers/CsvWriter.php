<?php

namespace App\OpenData\Writers;

/**
 * csv/<table>.csv: UTF-8 with a byte order mark, so that Excel reads the Persian text; RFC 4180 quoting; booleans as
 * true/false; an array or object column as its JSON.
 */
final class CsvWriter implements TableWriter
{
    /** @var resource|null */
    private $handle = null;

    private array $files = [];

    public function __construct(private readonly string $dir)
    {
    }

    public function begin(array $table): void
    {
        @mkdir("{$this->dir}/csv", 0775, true);
        $path = "csv/{$table['name']}.csv";
        $this->handle = fopen("{$this->dir}/{$path}", 'wb');
        fwrite($this->handle, "\xEF\xBB\xBF");
        fputcsv($this->handle, array_column($table['columns'], 0), ',', '"', '');
        $this->files[] = $path;
    }

    public function row(array $values): void
    {
        fputcsv($this->handle, array_map(self::cell(...), $values), ',', '"', '');
    }

    public function end(): void
    {
        fclose($this->handle);
        $this->handle = null;
    }

    public function finish(): void
    {
    }

    public function files(): array
    {
        return $this->files;
    }

    public static function cell(mixed $value): string|int|float|null
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => $value,
        };
    }
}
