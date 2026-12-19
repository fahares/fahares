<?php

namespace App\Console\Commands;

use App\Models\Source;
use App\Models\SourceFrontPage;
use App\Models\SourceVolume;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Loads the front matter of a source's volumes into source_front_pages (step 14.759), from a .jsonl file of
 * {"volume", "position", "kind", "printed_page", "text"} (the Golpayegani catalogue's is built by
 * fahares-sources/golpaygani/text/front/build_front.py). Each volume in the file has its front pages replaced as a
 * whole, so running it again gives the same rows; a volume the file does not name keeps its own.
 */
class ImportFrontPagesCommand extends Command
{
    protected $signature = 'sources:import-front-pages
        {source : The source\'s code}
        {file : .jsonl file, one front page a line}
        {--dry-run : Read and check the file without saving anything}';

    protected $description = 'Load the front matter (title page, preface, introduction) of a source\'s volumes';

    public function handle(): int
    {
        $source = Source::where('code', $this->argument('source'))->first();
        if (! $source) {
            $this->error("No source {$this->argument('source')}");

            return self::FAILURE;
        }
        $path = $this->argument('file');
        if (! is_file($path)) {
            $this->error("No file {$path}");

            return self::FAILURE;
        }

        $byVolume = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $n => $line) {
            $row = json_decode($line, true);
            $problem = match (true) {
                ! is_array($row) => 'not JSON',
                ! is_int($row['volume'] ?? null) || ! is_int($row['position'] ?? null) || $row['position'] < 1 => 'volume and position must be numbers, position from 1',
                ! isset(SourceFrontPage::KINDS[$row['kind'] ?? '']) => 'kind must be one of ' . implode(', ', array_keys(SourceFrontPage::KINDS)),
                isset($row['printed_page']) && ! is_int($row['printed_page']) => 'printed_page must be a number or null',
                ! is_string($row['text'] ?? null) => 'no text',
                isset($byVolume[$row['volume']][$row['position']]) => 'position given twice',
                default => null,
            };
            if ($problem) {
                $this->error('Line ' . ($n + 1) . ": {$problem}");

                return self::FAILURE;
            }
            $byVolume[$row['volume']][$row['position']] = $row;
        }
        $volumes = SourceVolume::where('source_id', $source->id)->whereIn('volume_number', array_keys($byVolume))->get()->keyBy('volume_number');
        if ($missing = array_diff(array_keys($byVolume), $volumes->keys()->all())) {
            $this->error("{$source->code} has no volume " . implode(', ', $missing));

            return self::FAILURE;
        }
        // a volume number the source has twice (the parts of one printed volume) is not one place to put them
        $twice = SourceVolume::where('source_id', $source->id)->whereIn('volume_number', array_keys($byVolume))
            ->selectRaw('volume_number, count(*) n')->groupBy('volume_number')->having('n', '>', 1)->pluck('volume_number')->all();
        if ($twice) {
            $this->error("{$source->code} has more than one row for volume " . implode(', ', $twice));

            return self::FAILURE;
        }

        ksort($byVolume);
        foreach ($byVolume as $number => $pages) {
            ksort($pages);
            $this->line(sprintf('v%d: %d front pages (%s), %s characters', $number, count($pages),
                implode(' ', array_map(fn ($p) => $p['kind'] . ($p['printed_page'] ? ':' . $p['printed_page'] : ''), $pages)),
                number_format(array_sum(array_map(fn ($p) => mb_strlen($p['text']), $pages)))));
        }
        if ($this->option('dry-run')) {
            $this->warn('Dry run: nothing is saved.');

            return self::SUCCESS;
        }

        $now = now();
        DB::transaction(function () use ($byVolume, $volumes, $now) {
            foreach ($byVolume as $number => $pages) {
                $id = $volumes[$number]->id;
                SourceFrontPage::where('source_volume_id', $id)->delete();
                SourceFrontPage::insert(array_map(fn ($p) => ['source_volume_id' => $id, 'position' => $p['position'],
                    'kind' => $p['kind'], 'printed_page' => $p['printed_page'] ?? null, 'text' => trim($p['text']),
                    'created_at' => $now, 'updated_at' => $now], array_values($pages)));
            }
        });
        $this->info(array_sum(array_map('count', $byVolume)) . ' front pages saved in ' . count($byVolume) . ' volumes.');

        return self::SUCCESS;
    }
}
