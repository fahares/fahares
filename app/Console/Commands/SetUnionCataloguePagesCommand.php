<?php

namespace App\Console\Commands;

use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Gives a union catalogue made by catalogs:import-union its printed pages (step 14.917): the folder of its page images and
 * each volume's page range, the volumes that hold no entries (the indexes, 17 to 20 of «معجم المخطوطات العراقية»), and
 * the texts of its entries as its page texts have them, so that the lines of a page (sources:import-pages) link the
 * works and copies made from them. The data directory:
 *
 *   volumes.json     {"code", "facsimile_code", "volumes": [{"number", "page_first", "page_last"}]}
 *   NN.jsonl.gz      a line an entry: {"copy": its key, "page", "page_end", "text"} or
 *                    {"work": its key, "slug": the site's work it was tied to, "was": the page it stands at now, "page", "page_end", "text"}
 *
 * An entry whose text was written by hand is left alone, and one that has the text already is not written again. Only
 * source_volumes, source_entries and the source's own row are written: no work or copy.
 */
class SetUnionCataloguePagesCommand extends Command
{
    protected $signature = 'catalogs:set-union-pages
        {dir : The directory of the data (volumes.json, NN.jsonl.gz)}
        {--volumes= : Only the entries of these volumes («3», «1,4», «5-8»)}
        {--dry-run : Report the changes without saving them}';

    protected $description = 'Set the page images, page ranges and printed entry texts of a union catalogue';

    private const CHUNK = 500;

    public function handle(): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/');
        if (! is_file("$dir/volumes.json")) {
            $this->error("$dir/volumes.json is not there.");

            return self::FAILURE;
        }
        $spec = json_decode(file_get_contents("$dir/volumes.json"), true, 512, JSON_THROW_ON_ERROR);
        $source = Source::where('code', $spec['code'])->first();
        if (! $source) {
            $this->error("No source {$spec['code']}");

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        DB::connection()->disableQueryLog();

        $this->volumes($source, $spec, $dry);
        $ids = DB::table('source_volumes')->where('source_id', $source->id)->pluck('id', 'volume_number');
        $made = $this->made($source->code);
        foreach ($this->files($dir) as $number => $file) {
            if (! isset($ids[$number])) {
                $this->error("No volume $number");

                return self::FAILURE;
            }
            $counts = $this->entries($source, (int) $ids[$number], $number, $file, $made, $dry);
            $this->line("volume $number: " . collect($counts)->map(fn ($n, $k) => "$n $k")->implode(', ') . ($dry ? ' (dry run)' : ''));
        }
        if (! $dry) {
            Cache::forget('sources:shelf');
        }

        return self::SUCCESS;
    }

    private function volumes(Source $source, array $spec, bool $dry): void
    {
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $rows = DB::table('source_volumes')->where('source_id', $source->id)->get()->keyBy('volume_number');
        DB::transaction(function () use ($source, $spec, $dry, $rows, &$counts) {
            foreach ($spec['volumes'] as $v) {
                $row = $rows->get($v['number']);
                $values = ['facsimile_code' => $spec['facsimile_code'], 'page_first' => $v['page_first'], 'page_last' => $v['page_last']];
                $changed = ! $row || array_filter($values, fn ($value, $key) => $row->$key != $value, ARRAY_FILTER_USE_BOTH);
                $counts[$row ? ($changed ? 'updated' : 'unchanged') : 'created']++;
                if ($dry || ! $changed) {
                    continue;
                }
                $row ? DB::table('source_volumes')->where('id', $row->id)->update($values + ['updated_at' => now()])
                    : DB::table('source_volumes')->insert($values + ['source_id' => $source->id, 'volume_number' => $v['number'],
                        'title' => "{$source->title} - جلد {$v['number']}", 'created_at' => now(), 'updated_at' => now()]);
            }
            if (! $dry) {
                // the source was made with «images» false (SourceRegistrar), which hides the page viewer
                $source->metadata = collect($source->metadata)->except('images')->all();
                $source->volumes_count = max((int) $source->volumes_count, count($spec['volumes']));
                $source->save();
            }
        });
        $this->line('volumes: ' . collect($counts)->map(fn ($n, $k) => "$n $k")->implode(', ') . ($dry ? ' (dry run)' : ''));
    }

    /** @return array<int, string> volume number => file, the volumes asked for */
    private function files(string $dir): array
    {
        $wanted = [];
        foreach (array_filter(explode(',', (string) $this->option('volumes'))) as $part) {
            [$from, $to] = array_pad(explode('-', $part, 2), 2, $part);
            $wanted = [...$wanted, ...range((int) $from, (int) $to)];
        }
        $files = [];
        foreach (glob("$dir/[0-9][0-9].jsonl.gz") as $file) {
            $number = (int) basename($file);
            if (! $wanted || in_array($number, $wanted, true)) {
                $files[$number] = $file;
            }
        }

        return $files;
    }

    /** @return array<string, int> the works catalogs:import-union made for the source, by their key in the data */
    private function made(string $code): array
    {
        return DB::table('works AS w')->join('audit_logs AS a', fn ($j) => $j->on('a.auditable_id', '=', 'w.id')->where('a.auditable_type', Work::class)->where('a.action', 'create'))
            ->whereRaw("json_value(a.new_values, '$.union') = ?", [$code])
            ->pluck('w.id', DB::raw("json_value(a.new_values, '$.key') AS k"))->map(fn ($id) => (int) $id)->all();
    }

    private function entries(Source $source, int $volumeId, int $number, string $file, array $made, bool $dry): array
    {
        $counts = ['changed' => 0, 'unchanged' => 0, 'by hand' => 0, 'not found' => 0, 'repeated' => 0];
        $lines = array_map(fn ($l) => json_decode($l, true, 512, JSON_THROW_ON_ERROR), array_filter(explode("\n", gzdecode(file_get_contents($file)))));
        $slugs = array_values(array_unique(array_filter(array_column($lines, 'slug'))));
        $works = [];
        foreach (array_chunk($slugs, 1000) as $chunk) {
            $works += DB::table('works')->whereIn('slug', $chunk)->pluck('id', 'slug')->all();
        }
        $entries = DB::table('source_entries')->where('source_id', $source->id)->where('source_volume_id', $volumeId)->where('role', SourceEntry::ROLE_ENTRY)
            ->get(['id', 'citable_type', 'citable_id', 'page_start', 'page_end', 'entry_text', 'copy_text', 'text_status']);
        $byWork = $entries->where('citable_type', Work::class)->keyBy(fn ($e) => "$e->citable_id:$e->page_start");
        $byCopy = DB::table('manuscripts AS m')->join('source_entries AS e', fn ($j) => $j->on('e.citable_id', '=', 'm.id')->where('e.citable_type', Manuscript::class))
            ->where('e.source_id', $source->id)->where('e.source_volume_id', $volumeId)
            ->whereRaw("json_value(m.metadata, '$.union.source') = ?", [$source->code])->pluck('e.id', DB::raw("json_value(m.metadata, '$.union.key') AS k"));
        $byId = $entries->keyBy('id');

        $done = [];
        foreach (array_chunk($lines, self::CHUNK) as $chunk) {
            DB::transaction(function () use ($chunk, $byWork, $byCopy, $byId, $works, $made, $number, $dry, &$counts, &$done) {
                foreach ($chunk as $line) {
                    if (isset($line['copy'])) {
                        $entry = $byId->get($byCopy->get($line['copy']));
                        $column = 'copy_text';
                    } else {
                        $id = isset($line['slug']) ? ($works[$line['slug']] ?? null) : ($made[$line['work']] ?? null);
                        $entry = $byWork->get("$id:{$line['was']}") ?? $byWork->get("$id:{$line['page']}");
                        $column = 'entry_text';
                    }
                    if (! $entry) {
                        $counts['not found']++;

                        continue;
                    }
                    if (isset($done[$entry->id])) {
                        // two headings of one page tied to one work of the site have one entry there, which keeps the first
                        $counts['repeated']++;

                        continue;
                    }
                    $done[$entry->id] = true;
                    if ($entry->text_status === SourceEntry::TEXT_EDITED) {
                        $counts['by hand']++;

                        continue;
                    }
                    $values = [$column => $line['text'], 'page_start' => $line['page'], 'page_end' => $line['page_end'] ?? null];
                    if (! array_filter($values, fn ($value, $key) => $entry->$key != $value, ARRAY_FILTER_USE_BOTH)) {
                        $counts['unchanged']++;

                        continue;
                    }
                    $counts['changed']++;
                    $dry || DB::table('source_entries')->where('id', $entry->id)->update($values + ['text_page' => $line['page'], 'text_volume_number' => $number,
                        'text_status' => SourceEntry::TEXT_AUTO, 'updated_at' => now()]);
                }
            }, 3);
        }

        return $counts;
    }
}
