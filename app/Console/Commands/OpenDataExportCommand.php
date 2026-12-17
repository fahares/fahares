<?php

namespace App\Console\Commands;

use App\OpenData\FirstHand;
use App\OpenData\Tables;
use App\OpenData\Writers\CsvWriter;
use App\OpenData\Writers\JsonlWriter;
use App\OpenData\Writers\SqliteWriter;
use App\OpenData\Writers\TableWriter;
use App\OpenData\Writers\XlsxWriter;
use Illuminate\Console\Command;

/**
 * Writes Fahares' open data into a folder (backlog item 203, step 14.692; plan docs/plans/open-data.md): every table
 * of App\OpenData\Tables in each format asked for, with datapackage.json (Frictionless Data), manifest.json (rows,
 * sizes, sha256), README.md and CITATION.cff. It only reads. Run it on the local copy of production, never on
 * production: `DB_DATABASE=fahares_prod php artisan data:open-export storage/app/open-data/2026-12`.
 */
class OpenDataExportCommand extends Command
{
    public const FORMATS = ['csv', 'jsonl', 'xlsx', 'sqlite'];

    protected $signature = 'data:open-export
        {target : An empty or new folder to write into}
        {--formats=csv,jsonl,xlsx,sqlite : The formats, comma separated}
        {--tables= : Only these tables, comma separated (default: all)}
        {--limit= : At most this many rows a table, for a sample}
        {--release= : The release label (default: this month, YYYY-MM)}';

    protected $description = 'Write the open data (item 203) into a folder, in every format';

    public function handle(): int
    {
        $target = rtrim((string) $this->argument('target'), '/');
        if (is_dir($target) && (new \FilesystemIterator($target))->valid()) {
            $this->error("{$target} is not empty");

            return self::FAILURE;
        }
        @mkdir($target, 0775, true);
        $formats = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('formats')))));
        if ($unknown = array_diff($formats, self::FORMATS)) {
            $this->error('Unknown formats: ' . implode(', ', $unknown));

            return self::FAILURE;
        }
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('tables'))));
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;
        $release = (string) ($this->option('release') ?: now()->format('Y-m'));

        $names = array_column((new Tables)->all(), 'name');
        if ($missing = array_diff($only, $names)) {
            $this->error('Unknown tables: ' . implode(', ', $missing));

            return self::FAILURE;
        }

        $firstHand = [];
        if (! $only || in_array('source_entries', $only, true)) {
            $this->info('Finding the records with a first-hand source…');
            $bar = $this->output->createProgressBar();
            $firstHand = FirstHand::records(progress: fn ($n) => $bar->advance($n));
            $bar->finish();
            $this->newLine();
        }
        $tables = array_values(array_filter((new Tables($firstHand))->all(), fn ($t) => ! $only || in_array($t['name'], $only, true)));

        $temp = sys_get_temp_dir() . '/fahares-open-data-' . bin2hex(random_bytes(6));
        mkdir($temp, 0700);
        $writers = array_map(fn ($f) => match ($f) {
            'csv' => new CsvWriter($target), 'jsonl' => new JsonlWriter($target), 'xlsx' => new XlsxWriter($target, $temp), 'sqlite' => new SqliteWriter($target),
        }, $formats);

        $counts = [];
        try {
            foreach ($tables as $table) {
                $started = microtime(true);
                array_walk($writers, fn (TableWriter $w) => $w->begin($table));
                $n = 0;
                foreach ($this->rows($table, $limit) as $values) {
                    foreach ($writers as $w) {
                        $w->row($values);
                    }
                    $n++;
                }
                array_walk($writers, fn (TableWriter $w) => $w->end());
                $counts[$table['name']] = $n;
                $this->line(sprintf('%-28s %9d rows  %5.1fs', $table['name'], $n, microtime(true) - $started));
            }
            array_walk($writers, fn (TableWriter $w) => $w->finish());
        } finally {
            array_map('unlink', glob("{$temp}/*") ?: []);
            @rmdir($temp);
        }

        $this->writeMeta($target, $tables, $counts, $formats, $release, $limit);
        $this->info("Written to {$target}");

        return self::SUCCESS;
    }

    /**
     * The table's rows as lists of published values, in the columns' order.
     *
     * @return \Generator<int, list<mixed>>
     */
    public function rows(array $table, ?int $limit = null): \Generator
    {
        $query = ($table['query'])();
        $rows = $table['key']
            ? $query->lazyById(5000, $table['qualified_key'] ?? $table['key'], $table['key'])
            : $query->orderBy($table['order'][0])->orderBy($table['order'][1] ?? $table['order'][0])->lazy(10000);
        $n = 0;
        foreach ($rows as $row) {
            if ($limit !== null && $n++ >= $limit) {
                return;
            }
            yield self::values($table, $row);
        }
    }

    /** @return list<mixed> */
    public static function values(array $table, object $row): array
    {
        $over = isset($table['row']) ? ($table['row'])($row) : [];
        $values = [];
        foreach ($table['columns'] as [$name, $type]) {
            $value = array_key_exists($name, $over) ? $over[$name] : ($row->{$name} ?? null);
            $values[] = $value === null ? null : match ($type) {
                'integer' => is_numeric($value) ? (int) $value : $value,
                'number' => (float) $value,
                'boolean' => (bool) $value,
                'array', 'object' => Tables::json($value),
                'datetime' => (string) $value,
                default => is_array($value) ? $value : (string) $value,
            };
        }

        return $values;
    }

    private function writeMeta(string $target, array $tables, array $counts, array $formats, string $release, ?int $limit): void
    {
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $resources = array_map(fn ($t) => array_filter([
            'name' => $t['name'], 'path' => in_array('csv', $formats, true) ? "csv/{$t['name']}.csv" : null, 'format' => 'csv', 'encoding' => 'utf-8-sig',
            'title' => $t['title'], 'description' => $t['description'],
            'schema' => array_filter([
                'fields' => array_map(fn ($c) => ['name' => $c[0], 'type' => $c[1], 'title' => $c[2]], $t['columns']),
                'primaryKey' => in_array('id', array_column($t['columns'], 0), true) ? ['id'] : null,
            ]),
        ], fn ($v) => $v !== null), $tables);
        file_put_contents("{$target}/datapackage.json", json_encode([
            'name' => 'fahares', 'title' => 'Fahares open data', 'version' => $release, 'homepage' => Tables::SITE,
            'licenses' => [['name' => 'CC-BY-4.0', 'path' => 'https://creativecommons.org/licenses/by/4.0/', 'title' => 'Creative Commons Attribution 4.0']],
            'resources' => $resources,
        ], $flags) . "\n");

        $replace = ['{release}' => $release, '{date}' => now()->toDateString(), '{tables}' => $this->tableList($tables, $counts)];
        foreach (['README.md', 'CITATION.cff'] as $file) {
            file_put_contents("{$target}/{$file}", strtr((string) file_get_contents(resource_path("open-data/{$file}")), $replace));
        }

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($target) + 1);
            $files[$path] = ['bytes' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getPathname())];
        }
        ksort($files);
        file_put_contents("{$target}/manifest.json", json_encode([
            'release' => $release, 'generated_at' => now()->toIso8601String(), 'sample_limit' => $limit, 'formats' => $formats, 'rows' => $counts, 'files' => $files,
        ], $flags) . "\n");
    }

    private function tableList(array $tables, array $counts): string
    {
        return implode("\n", array_map(fn ($t) => sprintf('| `%s` | %s | %s | %s |', $t['name'], $t['title'], $t['title_en'], number_format($counts[$t['name']] ?? 0)), $tables));
    }
}
