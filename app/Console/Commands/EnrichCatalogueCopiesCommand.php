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
 * shelfmark, and only when it holds that very record of the catalogue (metadata.vhmml, metadata.fihrist, metadata.princeton). An editor's
 * note is never touched. Running again rewrites the command's own notes of a copy only where the file's differ.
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
        {--chunk=500 : Copies per batch}
        {--sleep=1 : Seconds to rest after each batch sent to the search index}';

    protected $description = "Carry the fields of the copies' online catalogue records to their notes and columns";

    /** The columns a file may fill, and what an empty one is */
    public const FIELDS = ['copy_place' => null, 'paper' => null, 'binding' => null, 'has_catchwords' => false, 'has_marginal_notes' => false,
        'is_illuminated' => false, 'is_illustrated' => false];

    public const CATALOGUES = ['vhmml', 'fihrist', 'princeton'];

    private const LANGS = ['fa', 'ar', 'en'];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var list<int> */
    private array $touched = [];

    /** @var array<int, true> the copies a line of the files names */
    private array $seen = [];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        // one instance of the command serves every call of a process (the tests')
        [$this->touched, $this->seen] = [[], []];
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
            'skipped: two copies of the shelfmark' => 0, 'skipped: another record' => 0, 'taken back: no line now' => 0]
            + array_fill_keys(array_keys(self::FIELDS), 0) + ['images' => 0];

        foreach (array_chunk($lines, max(1, (int) $this->option('chunk'))) as $batch) {
            $copies = $this->copies($batch);
            foreach ($batch as $line) {
                $copy = $copies[$line['library'] . '|' . $line['shelfmark']] ?? null;
                if (! is_object($copy)) {
                    $this->counts[$copy ?? 'skipped: no such copy']++;

                    continue;
                }
                $metadata = json_decode((string) $copy->metadata, true) ?: [];
                if ((string) ($metadata[$line['catalogue']]['record'] ?? '') !== (string) $line['record']) {
                    $this->counts['skipped: another record']++;

                    continue;
                }
                $this->seen[(int) $copy->id] = true;
                $this->option('undo') ? $this->undo($copy, $metadata, $dry) : $this->enrich($copy, $metadata, $line, $dry);
            }
        }
        // a copy this command enriched from one of the files' catalogues that no line names now (its record lost the
        // fields, or the copy its shelfmark) is taken back
        $catalogues = array_values(array_unique(array_column($lines, 'catalogue')));
        $left = DB::table('manuscripts')->whereIn(DB::raw("JSON_VALUE(metadata, '$.enriched.catalogue')"), $catalogues)
            ->get(['id', 'metadata', ...array_keys(self::FIELDS)])->reject(fn ($copy) => isset($this->seen[(int) $copy->id]));
        foreach ($left as $copy) {
            $this->counts['taken back: no line now']++;
            $this->undo($copy, json_decode((string) $copy->metadata, true) ?: [], $dry, false);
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

        return self::SUCCESS;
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

    /** @return array<string, object|string> the batch's copies by «library slug|shelfmark», or why one is missing */
    private function copies(array $batch): array
    {
        $libraries = DB::table('libraries')->whereIn('slug', array_unique(array_column($batch, 'library')))->pluck('id', 'slug');
        $out = [];
        foreach (collect($batch)->groupBy('library') as $slug => $lines) {
            if (! isset($libraries[$slug])) {
                foreach ($lines as $line) {
                    $out[$slug . '|' . $line['shelfmark']] = 'skipped: no such library';
                }

                continue;
            }
            $rows = DB::table('manuscripts')->where('library_id', $libraries[$slug])->whereIn('shelfmark', $lines->pluck('shelfmark'))
                ->get(['id', 'shelfmark', 'collection_id', 'metadata', ...array_keys(self::FIELDS)])->groupBy('shelfmark');
            foreach ($rows as $shelfmark => $found) {
                $out[$slug . '|' . $shelfmark] = $found->count() > 1 ? 'skipped: two copies of the shelfmark' : $found->first();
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
