<?php

namespace App\Console\Commands;

use App\Helpers\TextNormalizer;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use App\Support\CollectionIndex;
use App\Support\Collections;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carries to the copies the fields of their online catalogue's record that their import left out (backlog item 190,
 * step 14.655): provenance, seals, condition, decoration, binding, the colophon, the cataloguer's notes and the printed
 * catalogue they cite, as the copy's typed notes; and the closed fields (catchwords, marginalia, illumination,
 * pictures, parchment, the place of copying) in its columns. The data is a gzipped JSON lines file per catalogue,
 * built outside the app (../fahares-sources/vhmml/tools/enrich.py, ../fahares-sources/fihrist/enrich.py): {"catalogue",
 * "library", "shelfmark", "record", "notes": [{"type", "text", "lang"}], "fields": {...}}.
 *
 * The catalogue's prose stays in its language: each note says it (`lang`), and the copy's page marks it so. A note
 * written here is typed «catalogue»; a column is filled only while it is empty, and the columns filled are kept in
 * metadata.enriched, so that --undo takes back exactly this command's work. A copy is found by its library and
 * shelfmark, and only when it holds that very record of the catalogue (metadata.vhmml, metadata.fihrist, metadata.princeton, metadata.nlai); of several copies under one shelfmark, the one
 * that holds it (step 14.945). An editor's
 * note is never touched. Running again rewrites the command's own notes of a copy only where the file's differ.
 *
 * A catalogue may come in several files (Princeton's languages), and all of them are given together. A copy enriched
 * from the catalogue that no line names would lose what the command gave it, so such a run stops before any write and
 * says how much that is; --take-back lets it go on (step 14.913: the Arabic file alone took back the Persian texts'
 * 6,045 notes). --undo takes back the copies of the files, and those no line names only with --take-back too.
 *
 * The rows are written without the models' hooks; the collections of the copies changed have their readings made again,
 * and the copies' search documents are sent as a partial update of the fields that changed (as
 * fahares:index-note-types).
 */
class EnrichCatalogueCopiesCommand extends Command
{
    protected $signature = 'catalogs:enrich-copies
        {file* : The gzipped JSON lines files}
        {--dry-run : Count what would change, without writing}
        {--undo : Take back this command\'s notes and columns from the copies of the files}
        {--take-back : Also take them back from the catalogue\'s copies no line of the files names; without it such a run stops}
        {--chunk=500 : Copies per batch}
        {--sleep=1 : Seconds to rest after each batch sent to the search index}';

    protected $description = "Carry the fields of the copies' online catalogue records to their notes and columns";

    /** The columns a file may fill, and what an empty one is */
    public const FIELDS = ['copy_place' => null, 'paper' => null, 'binding' => null, 'has_catchwords' => false, 'has_marginal_notes' => false,
        'is_illuminated' => false, 'is_illustrated' => false];

    public const CATALOGUES = ['vhmml', 'fihrist', 'princeton', 'nlai'];

    /** «ota» is Ottoman Turkish, in Arabic letters and so right to left; «tr» is the modern spelling (step 14.931) */
    private const LANGS = ['fa', 'ar', 'en', 'ota'];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var list<int> */
    private array $touched = [];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        // one instance of the command serves every call of a process (the tests')
        $this->touched = [];
        $lines = [];
        foreach ($this->argument('file') as $file) {
            $path = is_file($file) ? $file : base_path($file);
            $read = $this->read($path);
            if ($read === null) {
                return self::FAILURE;
            }
            $lines = array_merge($lines, $read);
        }
        $this->counts = ['copies' => 0, 'unchanged' => 0, 'notes' => 0, 'skipped: no such library' => 0, 'skipped: no such copy' => 0,
            'skipped: two copies of the shelfmark' => 0, 'skipped: another record' => 0]
            + array_fill_keys(array_keys(self::FIELDS), 0) + ['images' => 0];

        $left = $this->unnamed($lines);
        if ($left) {
            $this->line($this->loss($left));
            if (! $this->option('take-back') && ! $this->option('undo')) {
                $this->error('Stopped, nothing written: give all the files of the catalogue together, or --take-back if these copies are to lose them.');
                if (! $dry) {
                    return self::FAILURE;
                }
            }
        }

        foreach (array_chunk($lines, max(1, (int) $this->option('chunk'))) as $batch) {
            $copies = $this->copies($batch);
            foreach ($batch as $line) {
                $copy = $copies[self::key($line)] ?? null;
                if (! is_object($copy)) {
                    $this->counts[$copy ?? 'skipped: no such copy']++;

                    continue;
                }
                $metadata = json_decode((string) $copy->metadata, true) ?: [];
                if (! $this->holds($metadata, $line)) {
                    $this->counts['skipped: another record']++;

                    continue;
                }
                $this->option('undo') ? $this->undo($copy, $metadata, $dry) : $this->enrich($copy, $metadata, $line, $dry);
            }
        }
        foreach ($this->option('take-back') ? array_chunk($left, 500) : [] as $ids) {
            foreach ($this->enriched($ids) as $copy) {
                $this->undo($copy, json_decode((string) $copy->metadata, true) ?: [], $dry, false);
            }
        }
        if (! $dry) {
            $this->settle();
        }
        foreach ($this->counts as $key => $n) {
            if ($n) {
                $this->line(sprintf('%s: %d', $key, $n));
            }
        }
        $this->info(($this->option('undo') ? 'Undo' : 'Enrich') . ($dry ? ' (dry run)' : '') . ': ' . count($lines) . ' lines read.');

        // a dry run of what would be refused ends as the run itself would
        return $left && ! $this->option('take-back') && ! $this->option('undo') ? self::FAILURE : self::SUCCESS;
    }

    private static function key(array $line): string
    {
        return "{$line['library']}|{$line['shelfmark']}|{$line['record']}";
    }

    private function holds(array $metadata, array $line): bool
    {
        return (string) ($metadata[$line['catalogue']]['record'] ?? '') === (string) $line['record'];
    }

    /**
     * The copies this command enriched from one of the files' catalogues that no line of the files names: they are of a
     * file not given, or their record lost its fields, or they their shelfmark.
     *
     * @return list<int>
     */
    private function unnamed(array $lines): array
    {
        $named = [];
        foreach (array_chunk($lines, max(1, (int) $this->option('chunk'))) as $batch) {
            $copies = $this->copies($batch);
            foreach ($batch as $line) {
                $copy = $copies[self::key($line)] ?? null;
                if (is_object($copy) && $this->holds(json_decode((string) $copy->metadata, true) ?: [], $line)) {
                    $named[(int) $copy->id] = true;
                }
            }
        }

        return DB::table('manuscripts')->whereIn(DB::raw("JSON_VALUE(metadata, '$.enriched.catalogue')"), array_values(array_unique(array_column($lines, 'catalogue'))))
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->reject(fn ($id) => isset($named[$id]))->values()->all();
    }

    /** @param list<int> $ids */
    private function enriched(array $ids): \Illuminate\Support\Collection
    {
        return DB::table('manuscripts')->whereIn('id', $ids)->get(['id', 'metadata', ...array_keys(self::FIELDS)]);
    }

    /** What the copies no line names have of this command: said before anything is written. */
    private function loss(array $ids): string
    {
        $notes = 0;
        $fields = [];
        foreach (array_chunk($ids, 500) as $some) {
            $notes += DB::table('manuscript_notes')->whereIn('manuscript_id', $some)->where('typed_by', 'catalogue')->count();
            foreach ($this->enriched($some) as $copy) {
                $metadata = json_decode((string) $copy->metadata, true) ?: [];
                foreach ([...$metadata['enriched']['fields'] ?? [], ...isset($metadata[$metadata['enriched']['catalogue']]['images']) ? ['images'] : []] as $field) {
                    $fields[$field] = ($fields[$field] ?? 0) + 1;
                }
            }
        }
        ksort($fields);

        return sprintf('%s: %d copies the files do not name, with %d notes and %d fields%s', $this->option('take-back') ? 'taken back' : ($this->option('undo') ? 'left alone' : 'would be taken back'),
            count($ids), $notes, array_sum($fields), $fields ? ' (' . implode(', ', array_map(fn ($f, $n) => "{$f} {$n}", array_keys($fields), $fields)) . ')' : '');
    }

    /** @return list<array>|null the file's lines, each checked; null when one is wrong */
    private function read(string $path): ?array
    {
        $in = @gzopen($path, 'rb');
        if (! $in) {
            $this->error("File not found: {$path}");

            return null;
        }
        $out = [];
        for ($n = 1; ($raw = gzgets($in)) !== false; $n++) {
            if (trim($raw) === '') {
                continue;
            }
            $line = json_decode($raw, true);
            $bad = ! is_array($line) || ! in_array($line['catalogue'] ?? null, self::CATALOGUES, true)
                || ! filled($line['library'] ?? null) || ! filled($line['shelfmark'] ?? null) || ! filled($line['record'] ?? null)
                || ! is_array($line['notes'] ?? null) || ! is_array($line['fields'] ?? []);
            foreach ($bad ? [] : $line['notes'] as $note) {
                $bad = $bad || ! isset(ManuscriptNote::TYPES[$note['type'] ?? '']) || trim((string) ($note['text'] ?? '')) === ''
                    || ! in_array($note['lang'] ?? null, self::LANGS, true);
            }
            foreach ($bad ? [] : $line['fields'] ?? [] as $field => $value) {
                $bad = $bad || ! (array_key_exists($field, self::FIELDS) || ($field === 'images' && is_string($value) && str_starts_with($value, 'https://')));
            }
            if ($bad) {
                $this->error("{$path}, line {$n}: not a valid line.");
                gzclose($in);

                return null;
            }
            $out[] = $line;
        }
        gzclose($in);

        return $out;
    }

    /** @return array<string, object|string> the batch's copies by «library slug|shelfmark|record», or why one is missing */
    private function copies(array $batch): array
    {
        $libraries = DB::table('libraries')->whereIn('slug', array_unique(array_column($batch, 'library')))->pluck('id', 'slug');
        $out = [];
        foreach (collect($batch)->groupBy('library') as $slug => $lines) {
            if (! isset($libraries[$slug])) {
                foreach ($lines as $line) {
                    $out[self::key($line)] = 'skipped: no such library';
                }

                continue;
            }
            $rows = DB::table('manuscripts')->where('library_id', $libraries[$slug])->whereIn('shelfmark', $lines->pluck('shelfmark'))
                ->get(['id', 'shelfmark', 'collection_id', 'metadata', ...array_keys(self::FIELDS)])->groupBy('shelfmark');
            foreach ($lines as $line) {
                $found = $rows[$line['shelfmark']] ?? null;
                if ($found && $found->count() > 1) {
                    // the texts of one volume under its bare number (step 14.945)
                    $holding = $found->filter(fn ($copy) => $this->holds(json_decode((string) $copy->metadata, true) ?: [], $line));
                    $out[self::key($line)] = $holding->count() === 1 ? $holding->first() : 'skipped: two copies of the shelfmark';
                } elseif ($found) {
                    $out[self::key($line)] = $found->first();
                }
            }
        }

        return $out;
    }

    private function enrich(object $copy, array $metadata, array $line, bool $dry): void
    {
        $own = DB::table('manuscript_notes')->where('manuscript_id', $copy->id)->orderBy('position')->get();
        $mine = $own->where('typed_by', 'catalogue');
        $notes = array_map(fn ($n) => ['type' => $n['type'], 'text' => trim($n['text']), 'lang' => $n['lang']], $line['notes']);
        $sameNotes = $mine->map(fn ($n) => ['type' => $n->type, 'text' => $n->text, 'lang' => $n->lang])->values()->all() === $notes;
        // a column is filled while it is empty; one this command filled before follows the file
        $filled = $metadata['enriched']['fields'] ?? [];
        // the address of the copy's images in its catalogue or a digital library goes to its record (metadata)
        $images = $line['fields']['images'] ?? null;
        unset($line['fields']['images']);
        $sameImages = ($metadata[$line['catalogue']]['images'] ?? null) === $images;
        $columns = [];
        foreach ($line['fields'] ?? [] as $field => $value) {
            $value = is_string($value) ? trim($value) : (bool) $value;
            $empty = blank($copy->{$field}) || $copy->{$field} === self::FIELDS[$field] || (string) $copy->{$field} === '0';
            if (($empty || in_array($field, $filled, true)) && $copy->{$field} != $value) {
                $columns[$field] = $value;
            }
        }
        $fields = array_values(array_unique([...array_intersect($filled, array_keys($line['fields'] ?? [])), ...array_keys($columns)]));
        if ($sameNotes && $sameImages && ! $columns && $fields === $filled) {
            $this->counts['unchanged']++;

            return;
        }
        $this->counts['copies']++;
        $this->counts['notes'] += $sameNotes ? 0 : count($notes);
        foreach (array_keys($columns) as $field) {
            $this->counts[$field]++;
        }
        $this->counts['images'] += (int) ($images && ! $sameImages);
        if ($dry) {
            return;
        }
        if ($images) {
            $metadata[$line['catalogue']]['images'] = $images;
        } else {
            unset($metadata[$line['catalogue']]['images']);
        }
        DB::transaction(function () use ($copy, $metadata, $line, $notes, $sameNotes, $mine, $own, $columns, $fields) {
            if (! $sameNotes) {
                DB::table('manuscript_notes')->whereIn('id', $mine->pluck('id'))->delete();
                $position = (int) $own->whereNotIn('id', $mine->pluck('id'))->max('position');
                $now = now();
                $rows = [];
                foreach ($notes as $note) {
                    $rows[] = $note + ['manuscript_id' => $copy->id, 'position' => ++$position, 'typed_by' => 'catalogue', 'by_author' => false,
                        'created_at' => $now, 'updated_at' => $now];
                }
                DB::table('manuscript_notes')->insert($rows);
            }
            $metadata['enriched'] = ['catalogue' => $line['catalogue'], 'fields' => $fields];
            DB::table('manuscripts')->where('id', $copy->id)->update($columns + self::placeLevel($columns) + [
                'metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()]);
        });
        $this->touched[] = (int) $copy->id;
    }

    /**
     * The level of doubt of a place the update writes, as a copy's saving hook gives it: «Mosul (?)» is doubtful (backlog
     * item 18, step 14.773); nothing when the update writes no place
     */
    private static function placeLevel(array $columns): array
    {
        if (! array_key_exists('copy_place', $columns)) {
            return [];
        }
        $hedge = \App\Support\Certainty::placeHedge($columns['copy_place']);

        return ['copy_place_hedge_raw' => $hedge, 'copy_place_certainty' => \App\Support\Certainty::of($hedge)];
    }

    private function undo(object $copy, array $metadata, bool $dry, bool $count = true): void
    {
        $mine = DB::table('manuscript_notes')->where('manuscript_id', $copy->id)->where('typed_by', 'catalogue')->pluck('id');
        if (! isset($metadata['enriched']) && $mine->isEmpty()) {
            $this->counts['unchanged']++;

            return;
        }
        $this->counts['copies'] += (int) $count;
        $this->counts['notes'] += $count ? $mine->count() : 0;
        $columns = [];
        foreach ($metadata['enriched']['fields'] ?? [] as $field) {
            $columns[$field] = self::FIELDS[$field];
            $this->counts[$field] += (int) $count;
        }
        $catalogue = $metadata['enriched']['catalogue'] ?? null;
        $this->counts['images'] += (int) ($count && isset($metadata[$catalogue]['images']));
        if ($dry) {
            return;
        }
        unset($metadata['enriched'], $metadata[$catalogue]['images']);
        DB::transaction(function () use ($copy, $metadata, $mine, $columns) {
            DB::table('manuscript_notes')->whereIn('id', $mine)->delete();
            DB::table('manuscripts')->where('id', $copy->id)->update($columns + self::placeLevel($columns) + [
                'metadata' => $metadata ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, 'updated_at' => now()]);
        });
        $this->touched[] = (int) $copy->id;
    }

    /**
     * After the writes: the readings of the copies' collections (a provenance note is its volume's, step 14.329), and
     * the copies' search documents, as a partial update of the fields this command changes.
     */
    private function settle(): void
    {
        if (! $this->touched) {
            return;
        }
        $collections = DB::table('manuscripts')->whereIn('id', $this->touched)->whereNotNull('collection_id')->distinct()->pluck('collection_id')->all();
        if ($collections) {
            Collections::refreshReadings(array_map('intval', $collections));
            $this->line('collection readings made again: ' . count($collections) . ' collections');
        }
        if (config('scout.driver') !== 'meilisearch') {
            $this->line('no search engine here: the search documents are not sent');

            return;
        }
        $index = app(\Meilisearch\Client::class)->index((new Manuscript)->searchableAs());
        // the other treatises of the collections read the volume's provenance notes too
        $ids = DB::table('manuscripts')->whereIn('collection_id', $collections)->pluck('id')->merge($this->touched)->unique()->values();
        foreach ($ids->chunk(max(1, (int) $this->option('chunk'))) as $chunk) {
            $documents = Manuscript::with(['scripts:id,name', 'scribes:people.id', 'notes'])->whereIn('id', $chunk)->get()
                ->map(fn (Manuscript $copy) => ['id' => (int) $copy->id, 'copy_place' => TextNormalizer::normalize($copy->copy_place),
                    'has_catchwords' => (bool) $copy->has_catchwords, 'has_marginal_notes' => (bool) $copy->has_marginal_notes,
                    'is_illuminated' => (bool) $copy->is_illuminated, 'is_illustrated' => (bool) $copy->is_illustrated]
                    + CollectionIndex::fields($copy))->all();
            $this->waitForEngine();
            $index->updateDocuments($documents, 'id');
            sleep(max(0, (int) $this->option('sleep')));
        }
        $this->line('search documents sent: ' . $ids->count());
    }

    /** Holds the next batch back while Meilisearch still has earlier ones to work through (as fahares:index-note-types) */
    private function waitForEngine(): void
    {
        $client = app(\Meilisearch\Client::class);
        while ($client->getTasks((new \Meilisearch\Contracts\TasksQuery)->setStatuses(['enqueued', 'processing'])->setLimit(1))->getTotal() > 1) {
            sleep(5);
        }
    }
}
