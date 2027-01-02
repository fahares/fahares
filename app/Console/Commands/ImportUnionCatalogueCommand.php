<?php

namespace App\Console\Commands;

use App\Http\Controllers\SourceController;
use App\Models\AuditLog;
use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use App\Models\Person;
use App\Models\Script;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Sources\SourceRegistrar;
use App\Suggestions\RecordCreator;
use App\Suggestions\RecordRemover;
use App\Support\Collections;
use App\Support\CopyExtent;
use App\Support\MemoryLimit;
use App\Support\ScriptNameCleaner;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Makes the works and copies of a union catalogue: «معجم المخطوطات العراقية», 16 volumes, 27,918 works and 74,480 copies in
 * some 300 libraries of Iraq (backlog item 29, step 14.895). Its data are built outside the app (../fahares-sources/iraq,
 * tools/build_import.py) into one directory:
 *   source.json      the source: code, title, volumes with their last pages
 *   libraries.json   the libraries: slug, city, name
 *   NN.jsonl.gz      a volume: one work a line, with its copies
 *
 * catalogs:import-copies knows a copy by its library and shelfmark. Here one library gives one number to several
 * copies and some copies have none, so a copy is known by its running number in the catalogue: metadata.union.key.
 *
 * A work the site has is named by its slug and is not changed: it only takes its entry in the catalogue and its new
 * copies. Where the match is a guess, the entries wait for a reviewer and carry ⓘ; a sure one is the catalogue's own
 * entry, as in catalogs:import-copies. A work the site lacks is made with the catalogue's title, author, subject and
 * language, and is linked to its author only where the data names the person; otherwise the name stays as text.
 *
 * A copy its library already has under the same shelfmark and work (from an online catalogue) is not made twice: it
 * takes the entry (metadata.union.added), and undo only takes that off it.
 *
 * Safe to run again: a work whose copies are there is passed over, so a run cut short goes on. A work and its
 * copies are made in one transaction. Indexing is held back, and done for each volume at its end.
 *
 * One library's own catalogue may come the same way where it is too large for catalogs:import-copies: «فهرس مخطوطات
 * مكتبة الأزهر الشريف», 49,361 entries (step 14.915). Its source.json says «existing»: the source, with its volumes and
 * page texts, is on the site already and stays there after an undo. As with any library's catalogue, only the copies take
 * entries, each with its printed text («entry», the heading, and «text»), and a guessed work puts ⓘ on the copy's. A copy
 * the library has under another number is named by it («twin»). A new work standing in several volumes has one key.
 *
 * Undo takes back every copy the command made but those someone has changed since, then the works it made that have no
 * copy left, the libraries it made that are empty, and the source.
 *
 * @reviewed-ok It only makes new records and adds entries; the one column it writes on an older copy is metadata.union.
 */
class ImportUnionCatalogueCommand extends Command
{
    protected $signature = 'catalogs:import-union
        {dir : The directory of the data (source.json, libraries.json, NN.jsonl.gz)}
        {--volumes= : Only these volumes («3», «1,4», «5-8»)}
        {--limit=0 : Only the first works of each volume}
        {--dry-run : Report what would be made, without saving}
        {--no-index : Leave the search index alone}
        {--reindex : Only the counts and the search index of all it has made, after a run that broke off}
        {--undo : Take back what this command made}';

    protected $description = 'Make the works and copies of a union catalogue (معجم المخطوطات العراقیة) or a large library catalogue (الأزهر)';

    private const CHUNK = 200;

    private const TOGETHER = 20;

    private array $spec;

    private ?Source $source = null;

    /** @var array<int, int> volume number => id of the source volume */
    private array $volumeIds = [];

    /** @var array<int, int> the cataloguer of a library catalogue's volume, by its number, where it has one alone */
    private array $catalogers = [];

    /** @var array<string, object> the libraries by slug */
    private array $libraries = [];

    /** @var array<int, true> libraries the site had before, whose copies may be the catalogue's too */
    private array $older = [];

    /** @var array<string, int> */
    private array $works = [];

    /** @var array<string, int> */
    private array $people = [];

    /** @var array<string, int> script name => id */
    private array $scripts = [];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, array<int, true>> records touched since the last indexing */
    private array $touched = ['works' => [], 'copies' => [], 'people' => []];

    /** @var array<string, array<int, true>> subjects and languages to recount */
    private array $terms = ['subjects' => [], 'languages' => []];

    /** @var array<string, int> the works this command made, by their key: one left without copies by an undo that broke off is not made again */
    private array $mine = [];

    public function handle(RecordRemover $remover): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/');
        foreach (['source.json', 'libraries.json'] as $f) {
            if (! is_file("$dir/$f")) {
                $this->error("$dir/$f is not there.");

                return self::FAILURE;
            }
        }
        $this->spec = json_decode(file_get_contents("$dir/source.json"), true, 512, JSON_THROW_ON_ERROR);
        $this->source = Source::where('code', $this->spec['code'])->first();
        if (! empty($this->spec['existing']) && ! $this->source) {
            $this->error("The source {$this->spec['code']} is not on the site.");

            return self::FAILURE;
        }
        DB::connection()->disableQueryLog();

        return Work::withoutSyncingToSearch(fn () => Manuscript::withoutSyncingToSearch(fn () => Person::withoutSyncingToSearch(
            fn () => $this->option('undo') ? $this->undo($remover) : $this->import($dir)
        )));
    }

    private function import(string $dir): int
    {
        $dry = (bool) $this->option('dry-run');
        if ($this->option('reindex')) {
            return $this->reindex();
        }
        $volumes = $this->volumes($dir);
        if (! $volumes) {
            $this->error('No data for these volumes.');

            return self::FAILURE;
        }
        if (! $this->resolve($dir, $volumes)) {
            return self::FAILURE;
        }
        DB::transaction(fn () => $this->libraries($dir, $dry));
        $this->source($dry);
        $this->scripts = Script::pluck('id', 'name')->all();

        foreach ($volumes as $number => $file) {
            $this->counts = [];
            $batch = [];
            $n = 0;
            foreach ($this->lines($file) as $work) {
                if (($limit = (int) $this->option('limit')) && ++$n > $limit) {
                    break;
                }
                $batch[] = $work;
                if (count($batch) >= self::CHUNK) {
                    $this->batch($number, $batch, $dry);
                    $batch = [];
                }
            }
            $this->batch($number, $batch, $dry);
            $dry || $this->again(fn () => $this->settle());
            $c = fn (string $k) => $this->counts[$k] ?? 0;
            $this->info(sprintf('volume %d: %d works made, %d matched (%d guesses), %d unchanged; %d copies made, %d added to older copies, %d unchanged%s',
                $number, $c('work_made'), $c('work_matched'), $c('work_guess'), $c('work_unchanged'), $c('copy_made'), $c('copy_added'), $c('copy_unchanged'), $dry ? ' (dry run)' : ''));
        }
        $dry || $this->forget();

        return self::SUCCESS;
    }

    /** A run that broke off left its last volume uncounted and out of the search index, and the next passes over it. */
    private function reindex(): int
    {
        if (! $this->source) {
            $this->info('Nothing to index: the source is not on the site.');

            return self::SUCCESS;
        }
        foreach (['works' => Work::class, 'copies' => Manuscript::class] as $kind => $class) {
            $this->touched[$kind] = array_fill_keys(DB::table('source_entries')->where('source_id', $this->source->id)->where('citable_type', $class)->distinct()->pluck('citable_id')->all(), true);
        }
        foreach (array_chunk(array_keys($this->touched['copies']), 1000) as $chunk) {
            $this->touched['works'] += array_fill_keys(DB::table('manuscripts')->whereIn('id', $chunk)->distinct()->pluck('work_id')->filter()->all(), true);
        }
        foreach (array_chunk(array_keys($this->touched['works']), 1000) as $chunk) {
            $this->touched['people'] += array_fill_keys(DB::table('work_people')->whereIn('work_id', $chunk)->distinct()->pluck('person_id')->all(), true);
        }
        $this->libraries = Library::where('country', $this->spec['country'])->get()->all();
        foreach (['subjects', 'languages'] as $table) {
            $this->terms[$table] = array_fill_keys(DB::table($table)->pluck('id')->all(), true);
        }
        $n = [count($this->touched['works']), count($this->touched['copies'])];
        $this->settle();
        $this->forget();
        $this->info(sprintf('counted%s: %d works, %d copies', $this->option('no-index') ? '' : ' and indexed', ...$n));

        return self::SUCCESS;
    }

    /** @return array<int, string> the volumes asked for that have a file */
    private function volumes(string $dir): array
    {
        $wanted = null;
        if (filled($this->option('volumes'))) {
            $wanted = [];
            foreach (explode(',', (string) $this->option('volumes')) as $part) {
                [$a, $b] = array_pad(explode('-', trim($part)), 2, null);
                array_push($wanted, ...range((int) $a, (int) ($b ?? $a)));
            }
        }
        $files = [];
        foreach (glob("$dir/[0-9][0-9].jsonl.gz") as $file) {
            $n = (int) basename($file);
            if ($wanted === null || in_array($n, $wanted, true)) {
                $files[$n] = $file;
            }
        }

        return $files;
    }

    /** @return \Generator<array> the works of a volume */
    private function lines(string $file): \Generator
    {
        $h = gzopen($file, 'rb');
        while (($line = gzgets($h)) !== false) {
            if (trim($line) !== '') {
                yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }
        gzclose($h);
    }

    /** The works and people the data names by slug: all must be on the site before anything is written. */
    private function resolve(string $dir, array $volumes): bool
    {
        $slugs = ['works' => [], 'people' => []];
        foreach ($volumes as $file) {
            foreach ($this->lines($file) as $w) {
                isset($w['slug']) && $slugs['works'][$w['slug']] = true;
                isset($w['author_slug']) && $slugs['people'][$w['author_slug']] = true;
            }
        }
        foreach (['works', 'people'] as $table) {
            foreach (array_chunk(array_map('strval', array_keys($slugs[$table])), 1000) as $chunk) {
                foreach (DB::table($table)->whereIn('slug', $chunk)->pluck('id', 'slug') as $slug => $id) {
                    $this->{$table}[$slug] = (int) $id;
                }
            }
            $missing = array_keys(array_diff_key($slugs[$table], $this->{$table}));
            if ($missing && $table === 'works') {
                $this->error(count($missing) . ' works of the data are not on the site: ' . implode('، ', array_slice($missing, 0, 10)));

                return false;
            }
            if ($missing) {
                $this->warn(count($missing) . ' people of the data are not on the site; their names stay as text: ' . implode('، ', array_slice($missing, 0, 5)));
            }
        }

        return true;
    }

    private function libraries(string $dir, bool $dry): void
    {
        $rows = json_decode(file_get_contents("$dir/libraries.json"), true, 512, JSON_THROW_ON_ERROR);
        $held = Library::whereIn('slug', array_column($rows, 'slug'))->get()->keyBy('slug');
        $made = 0;
        foreach ($rows as $row) {
            $library = $held[$row['slug']] ?? null;
            if (! $library) {
                $made++;
                if ($dry) {
                    $this->libraries[$row['slug']] = (object) ['id' => 0, 'name' => $row['name'], 'city' => $row['city']];

                    continue;
                }
                $library = Library::create(['slug' => $row['slug'], 'name' => $row['name'], 'city' => $row['city'], 'country' => $this->spec['country'], 'manuscripts_count' => 0]);
                $this->log($library, ['slug' => $row['slug']]);
            }
            $this->libraries[$row['slug']] = $library;
        }
        $mine = $dry ? [] : AuditLog::where('auditable_type', Library::class)->whereIn('auditable_id', array_map(fn ($l) => $l->id, $this->libraries))
            ->where('action', 'create')->get()->filter(fn ($l) => ($l->new_values['union'] ?? null) === $this->spec['code'])->pluck('auditable_id')->flip()->all();
        foreach ($this->libraries as $library) {
            if ($library->id && ! isset($mine[$library->id])) {
                $this->older[$library->id] = true;
            }
        }
        $this->line(sprintf('libraries: %d made, %d were there', $made, count($rows) - $made));
    }

    private function source(bool $dry): void
    {
        $this->line(($this->source ? 'unchanged' : 'create') . ': source ' . $this->spec['title']);
        if (! $this->source && ! $dry) {
            DB::transaction(function () {
                $last = array_column($this->spec['volumes'], 'page_last', 'number');
                ksort($last);
                $this->source = SourceRegistrar::create([
                    'code' => $this->spec['code'], 'kind' => Source::KIND_UNION_CATALOGUE, 'title' => $this->spec['title'], 'short_name' => $this->spec['short_name'],
                    'compiler' => $this->spec['compiler'], 'publisher' => $this->spec['publisher'], 'publication_year' => $this->spec['publication_year'],
                    'volumes' => count($last),
                ], array_values($last), false, ['made_by' => 'catalogs:import-union', 'images' => false]);
                $this->source->update(['language' => $this->spec['language'], 'publication_place' => $this->spec['publication_place']]);
            });
        }
        if ($this->source) {
            $this->volumeIds = DB::table('source_volumes')->where('source_id', $this->source->id)->pluck('id', 'volume_number')->map(fn ($id) => (int) $id)->all();
            $this->catalogers = empty($this->spec['existing']) ? [] : DB::table('catalog_volume_cataloger')->where('role', 'cataloger')
                ->whereIn('catalog_volume_id', $this->volumeIds)->get(['catalog_volume_id', 'cataloger_id'])->groupBy('catalog_volume_id')
                ->filter(fn ($held) => $held->count() === 1)->mapWithKeys(fn ($held, $id) => [array_search((int) $id, $this->volumeIds, true) => (int) $held[0]->cataloger_id])->all();
            $this->mine = $this->made();
        }
    }

    /** @return array<string, int> the works on the site this command made, by their key */
    private function made(): array
    {
        return DB::table('works AS w')->join('audit_logs AS a', fn ($j) => $j->on('a.auditable_id', '=', 'w.id')->where('a.auditable_type', Work::class)->where('a.action', 'create'))
            ->whereRaw("json_value(a.new_values, '$.union') = ?", [$this->spec['code']])
            ->pluck('w.id', DB::raw("json_value(a.new_values, '$.key') AS k"))->map(fn ($id) => (int) $id)->all();
    }

    /** Some works of a volume: those already in are told apart by one query, then the rest are made. */
    private function batch(int $volume, array $works, bool $dry): void
    {
        $keys = [];
        foreach ($works as $w) {
            array_push($keys, ...array_column($w['copies'], 'key'));
        }
        // the copies of this source on these pages, by their key
        $have = [];
        if ($keys && $this->source) {
            $pages = array_merge(...array_map(fn ($w) => array_column($w['copies'], 'page'), $works));
            $rows = DB::table('source_entries AS e')->join('manuscripts AS m', 'm.id', '=', 'e.citable_id')->where('e.source_id', $this->source->id)
                ->where('e.citable_type', Manuscript::class)->where('e.volume_number', $volume)->whereBetween('e.page_start', [min($pages), max($pages)])
                ->get(['m.id', 'm.work_id', DB::raw("json_value(m.metadata, '$.union.key') AS k")]);
            foreach ($rows as $r) {
                $have[$r->k] = $r;
            }
        }
        $ready = [];
        foreach ($works as $w) {
            // an entry without a copy the site can place is left out: a work is on the site for its copies
            if (! $w['copies']) {
                $this->count('work_empty');

                continue;
            }
            $new = array_values(array_filter($w['copies'], fn ($c) => ! isset($have[$c['key']])));
            $this->count('copy_unchanged', count($w['copies']) - count($new));
            if (! $new) {
                $this->count('work_unchanged');

                continue;
            }
            $there = array_intersect_key($have, array_flip(array_column($w['copies'], 'key')));
            if ($dry) {
                $this->count(isset($w['slug']) || $there || isset($this->mine[$w['key']]) ? 'work_matched' : 'work_made');
                $w['decision'] === 'guess' && $this->count('work_guess');
                $this->count('copy_made', count($new));
                isset($w['slug']) || $this->mine[$w['key']] ??= 0;

                continue;
            }
            $ready[] = [$w, $new, $there ? (int) reset($there)->work_id : null];
        }
        // a few works to a transaction: one for each spends more on the commits than on the writing
        foreach (array_chunk($ready, self::TOGETHER) as $some) {
            [$counts, $touched, $mine] = [$this->counts, $this->touched, $this->mine];
            $this->again(fn () => DB::transaction(function () use ($volume, $some, $counts, $touched, $mine) {
                // run again, it starts from the same counts
                [$this->counts, $this->touched, $this->mine] = [$counts, $touched, $mine];
                Collections::later(function () use ($volume, $some) {
                    foreach ($some as [$w, $new, $workId]) {
                        $this->work($volume, $w, $new, $workId);
                    }
                });
            }));
        }
    }

    /** A transaction that met another's (a deadlock, or MariaDB's 1020 «Record has changed since last read») is run again. */
    private function again(callable $do): void
    {
        for ($try = 1; ; $try++) {
            try {
                $do();

                return;
            } catch (QueryException $e) {
                if ($try >= 5 || ! in_array((int) ($e->errorInfo[1] ?? 0), [1020, 1205, 1213], true)) {
                    throw $e;
                }
                usleep(200000 * $try);
            }
        }
    }

    private function work(int $volume, array $w, array $copies, ?int $workId): void
    {
        $guess = $w['decision'] === 'guess';
        $made = false;
        $workId ??= isset($w['slug']) ? $this->works[$w['slug']] : ($this->mine[$w['key']] ?? null);
        if ($workId === null) {
            $workId = $this->mine[$w['key']] = $this->makeWork($w);
            $made = true;
        }
        $this->count($made ? 'work_made' : 'work_matched');
        $guess && $this->count('work_guess');
        // the place of a copy in its library's catalogue is the copy's alone
        if (empty($this->spec['existing']) && ($made || ! SourceEntry::where('citable_type', Work::class)->where('citable_id', $workId)->where('source_id', $this->source->id)
            ->where('volume_number', $volume)->where('page_start', $w['page'])->exists())) {
            $this->entry(Work::class, $workId, $volume, $w['page'], null, ['entry_text' => $w['entry'] ?? null], $guess);
        }
        $ids = [];
        foreach ($copies as $c) {
            $ids[$c['key']] = $this->copy($volume, $w, $c, $workId, $guess);
        }
        // a photograph whose entry says its mother is the copy before it («مصدر التصویر: النسخة السابقة نفسها»)
        foreach ($copies as $c) {
            if (isset($c['mother'], $ids[$c['mother']]) && $ids[$c['mother']] !== $ids[$c['key']]) {
                DB::table('manuscript_relations')->insert(['manuscript_id' => $ids[$c['key']], 'related_manuscript_id' => $ids[$c['mother']], 'type' => 'facsimile_of',
                    'source' => 'catalogue', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table('works')->where('id', $workId)->update(['manuscripts_count' => DB::table('manuscripts')->where('work_id', $workId)->count()]);
        if ($made) {
            $this->log(Work::find($workId), ['key' => $w['key'], 'copies' => count($ids)]);
        }
        $this->touched['works'][$workId] = true;
    }

    private function makeWork(array $w): int
    {
        $author = isset($w['author_slug']) ? ($this->people[$w['author_slug']] ?? null) : null;
        $work = Work::create([
            // a record made with no source named is taken for Fankha's (RecordEntries::take)
            'catalog_id' => null,
            'primary_title' => mb_substr($w['title'], 0, 255),
            'clean_title' => mb_substr($w['title'], 0, 255),
            'slug' => 'work-' . Str::random(12),
            'alternative_titles' => empty($w['alt']) ? null : array_map(fn ($t) => ['title' => $t], $w['alt']),
            'author_id' => $author,
            'author_name' => isset($w['author']) ? mb_substr($w['author'], 0, 500) : null,
            'composition_date_raw' => $w['date'] ?? null,
            'composition_place' => $w['place'] ?? null,
            'subject_summary' => $w['subject'] ?? null,
            'language_summary' => $w['language'] ?? null,
            'incipit_text' => $w['incipit'] ?? null,
            'explicit_text' => $w['explicit'] ?? null,
            'print_info' => $w['print_info'] ?? null,
            'description' => isset($w['related']) ? 'اثر مرتبط: ' . $w['related'] : null,
            'entry_status' => empty($w['heterogeneous']) ? null : 'heterogeneous',
            'manuscripts_count' => 0,
        ]);
        DB::table('works')->where('id', $work->id)->update(['slug' => mb_substr(Str::slug($w['title'], '-', null) ?: 'work', 0, 180) . '-' . $work->id]);
        $author && $this->touched['people'][$author] = true;
        foreach (['subject' => ['subjects', 'subject_work', 'subject_id'], 'language' => ['languages', 'language_work', 'language_id']] as $field => [$table, $pivot, $column]) {
            foreach (RecordCreator::terms($w[$field] ?? null) as $name) {
                if ($id = $this->term($table, $name)) {
                    DB::table($pivot)->insertOrIgnore([$column => $id, 'work_id' => $work->id]);
                    $this->terms[$table][$id] = true;
                }
            }
        }

        return $work->id;
    }

    private function term(string $table, string $name): ?int
    {
        static $ids = [];
        // a process may outlive a database (the tests): a subject is asked again when it was not there
        return ($ids[DB::getDatabaseName()][$table][$name] ?? null) ?: ($ids[DB::getDatabaseName()][$table][$name] = (int) DB::table($table)->where('name', $name)->value('id')) ?: null;
    }

    private function copy(int $volume, array $w, array $c, int $workId, bool $guess): int
    {
        $library = $this->libraries[$c['lib']];
        $union = ['source' => $this->spec['code'], 'key' => $c['key']];
        $printed = ['entry_text' => $c['entry'] ?? null, 'copy_text' => $c['text'] ?? null];
        if (isset($this->older[$library->id]) && preg_match('/\d/', $c['mark'])
            && ($twin = Manuscript::where('library_id', $library->id)->where('work_id', $workId)->whereIn('shelfmark_key', array_filter([$c['mark'], $c['twin'] ?? null]))->first()) && empty($twin->metadata['union'])) {
            DB::table('manuscripts')->where('id', $twin->id)->update(['metadata' => json_encode(($twin->metadata ?? []) + ['union' => $union + ['added' => true]], JSON_UNESCAPED_UNICODE)]);
            $this->entry(Manuscript::class, $twin->id, $volume, $c['page'], $c['n'] ?? null, $printed, $guess);
            $this->count('copy_added');
            $this->touched['copies'][$twin->id] = true;

            return $twin->id;
        }
        $range = isset($c['range']) ? CopyExtent::parseRange($c['range']) : null;
        $scripts = isset($c['script']) ? ScriptNameCleaner::clean($c['script']) : null;
        // «النسخة السابقة نفسها» under another number: one copy, with that number, and its other library in a note
        $marks = [];
        foreach ($c['other_marks'] ?? [] as [$slug, $mark]) {
            if ($slug === $c['lib']) {
                $marks[] = ['shelfmark' => $mark, 'in' => $this->spec['code']];
            } else {
                $c['notes'][] = ['other', 'النسخة نفسها أیضا: ' . $this->libraries[$slug]->name . '، ' . $mark];
            }
        }
        $copy = new Manuscript([
            'catalog_id' => null,
            'work_id' => $workId,
            'library_id' => $library->id,
            'library' => $library->name,
            'city' => $library->city,
            'shelfmark' => $c['mark'],
            'scribe_name' => $c['scribe'] ?? null,
            'copy_date_raw' => $c['date'] ?? null,
            'copy_place' => $c['place'] ?? null,
            'folios' => $c['folios'] ?? null,
            'pages' => $c['pages'] ?? null,
            'range_from' => $range[0] ?? null,
            'range_to' => $range[1] ?? null,
            'range_from_number' => $range[2] ?? null,
            'range_to_number' => $range[3] ?? null,
            'lines' => $c['lines'] ?? null,
            'lines_raw' => $c['lines_raw'] ?? null,
            'dimensions' => $c['size'] ?? null,
            'script_names' => $scripts ? ($scripts['scripts'] ? ($scripts['wording'] ?? $c['script']) : $c['script']) : null,
            'incipit_text' => $c['incipit'] ?? null,
            'explicit_text' => $c['explicit'] ?? null,
            'is_autograph' => ! empty($c['autograph']),
            'autograph_hedge' => $c['autograph_hedge'] ?? null,
            'is_facsimile' => ! empty($c['facsimile']),
            'is_bika' => ! empty($c['bika']),
            'is_bita' => ! empty($c['bita']),
            'metadata' => array_filter(['union' => $union, 'original_note' => $c['original'] ?? null, 'other_shelfmarks' => $marks]),
        ]);
        // a cabinet and a number, not a volume and its treatise (Manuscript::resolvedCollectionKey)
        if (array_key_exists('volume', $c)) {
            $copy->collection_key = $c['volume'];
        }
        $copy->save();
        foreach ($scripts['scripts'] ?? [] as $i => $name) {
            if (isset($this->scripts[$name])) {
                DB::table('manuscript_script')->insertOrIgnore(['manuscript_id' => $copy->id, 'script_id' => $this->scripts[$name], 'is_primary' => $i === 0]);
            }
        }
        $notes = [];
        foreach ($c['notes'] ?? [] as $i => [$type, $text]) {
            $notes[] = ['manuscript_id' => $copy->id, 'position' => $i, 'type' => isset(ManuscriptNote::TYPES[$type]) ? $type : 'other', 'text' => $text,
                'typed_by' => 'catalogue', 'lang' => $this->spec['language'], 'created_at' => now(), 'updated_at' => now()];
        }
        $notes && DB::table('manuscript_notes')->insert($notes);
        $this->entry(Manuscript::class, $copy->id, $volume, $c['page'], $c['n'] ?? null, $printed, $guess);
        $this->count('copy_made');
        $this->touched['copies'][$copy->id] = true;

        return $copy->id;
    }

    /** The record's place in the catalogue: its own entry, or for a guessed work a match that waits for a reviewer. */
    private function entry(string $class, int $id, int $volume, int $page, ?int $number, array $text, bool $guess): void
    {
        SourceEntry::create([
            'citable_type' => $class,
            'citable_id' => $id,
            'source_id' => $this->source->id,
            'source_volume_id' => $this->volumeIds[$volume] ?? null,
            'volume_number' => $volume,
            'cataloger_id' => $this->catalogers[$volume] ?? null,
            'page_start' => $page,
            'entry_number' => $number,
            'text_page' => $page,
            'text_volume_number' => $volume,
            ...$text,
            'text_status' => array_filter($text) ? SourceEntry::TEXT_AUTO : SourceEntry::TEXT_NONE,
            'role' => SourceEntry::ROLE_ENTRY,
            'origin' => $guess ? SourceEntry::ORIGIN_MATCH : SourceEntry::ORIGIN_CATALOGUE,
            'match_method' => $guess ? 'union_work' : null,
            'status' => $guess ? SourceEntry::STATUS_UNVERIFIED : SourceEntry::STATUS_VERIFIED,
            'reviewed_at' => $guess ? null : now(),
        ]);
    }

    private function log($record, array $values): void
    {
        AuditLog::create(['user_id' => null, 'auditable_type' => $record::class, 'auditable_id' => $record->id, 'action' => 'create', 'old_values' => null,
            'new_values' => ['union' => $this->spec['code']] + $values]);
    }

    private function count(string $what, int $n = 1): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + $n;
    }

    /** The counts of the libraries, scripts, subjects and languages, and the search index of what was touched. */
    private function settle(): void
    {
        $this->countLibraries(array_filter(array_map(fn ($l) => (int) $l->id, $this->libraries)));
        $n = DB::table('manuscript_script')->selectRaw('script_id, COUNT(*) AS n')->groupBy('script_id')->pluck('n', 'script_id');
        foreach (DB::table('scripts')->pluck('manuscripts_count', 'id') as $id => $held) {
            (int) $held === (int) ($n[$id] ?? 0) || DB::table('scripts')->where('id', $id)->update(['manuscripts_count' => $n[$id] ?? 0]);
        }
        RecordCreator::recountTerms('subjects', 'subject_work', 'subject_id', array_keys($this->terms['subjects']));
        RecordCreator::recountTerms('languages', 'language_work', 'language_id', array_keys($this->terms['languages']));
        $this->catalogers && Cataloger::recount(array_values($this->catalogers));
        if (! $this->option('no-index')) {
            // a work is indexed with all its copies, and a much-copied one has thousands: 500 works at once took 1.2 GB (step 14.979)
            MemoryLimit::raiseTo('1G');
            foreach (['works' => Work::class, 'copies' => Manuscript::class, 'people' => Person::class] as $kind => $class) {
                foreach (array_chunk(array_keys($this->touched[$kind]), $kind === 'copies' ? 500 : 100) as $chunk) {
                    $class::whereIn('id', $chunk)->get()->searchable();
                }
            }
        }
        $this->touched = ['works' => [], 'copies' => [], 'people' => []];
        $this->terms = ['subjects' => [], 'languages' => []];
    }

    private function countLibraries(array $ids): void
    {
        $n = DB::table('manuscripts')->whereIn('library_id', $ids)->selectRaw('library_id, COUNT(*) AS n')->groupBy('library_id')->pluck('n', 'library_id');
        foreach (DB::table('libraries')->whereIn('id', $ids)->pluck('manuscripts_count', 'id') as $id => $held) {
            (int) $held === (int) ($n[$id] ?? 0) || DB::table('libraries')->where('id', $id)->update(['manuscripts_count' => $n[$id] ?? 0]);
        }
    }

    private function forget(): void
    {
        Cache::forget('sources:shelf');
        \App\Support\DirectAnswer::forgetLibraries();
        $this->source && SourceController::forgetLinked((int) $this->source->id);
    }

    private function undo(RecordRemover $remover): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! $this->source) {
            $this->info('Nothing to undo: the source is not on the site.');

            return self::SUCCESS;
        }
        $code = $this->spec['code'];
        $volumes = filled($this->option('volumes')) ? array_keys($this->volumes(rtrim((string) $this->argument('dir'), '/'))) : null;
        $entries = fn (string $class) => DB::table('source_entries')->where('source_id', $this->source->id)->where('citable_type', $class)
            ->when($volumes, fn ($q) => $q->whereIn('volume_number', $volumes));
        $copyIds = $entries(Manuscript::class)->distinct()->pluck('citable_id')->all();
        $workIds = $entries(Work::class)->distinct()->pluck('citable_id')->all();
        // where the copies alone have entries: their works, and those an undo that broke off left without copies
        if (! empty($this->spec['existing'])) {
            $workIds = $volumes ? [] : array_values($this->made());
            foreach (array_chunk($copyIds, 1000) as $chunk) {
                array_push($workIds, ...DB::table('manuscripts')->whereIn('id', $chunk)->distinct()->pluck('work_id')->filter()->all());
            }
            $workIds = array_values(array_unique($workIds));
        }
        $done = ['copies' => 0, 'kept' => 0, 'added' => 0, 'works' => 0, 'works_kept' => 0];
        $kept = [];
        foreach (array_chunk($copyIds, 300) as $chunk) {
            // a copy someone has worked on since is not taken away from them
            $worked = AuditLog::where('auditable_type', Manuscript::class)->whereIn('auditable_id', $chunk)->whereNotNull('user_id')->distinct()->pluck('auditable_id')->flip();
            $rows = Manuscript::whereIn('id', $chunk)->get();
            if ($dry) {
                foreach ($rows as $m) {
                    $done[! empty($m->metadata['union']['added']) ? 'added' : (isset($worked[$m->id]) ? 'kept' : 'copies')]++;
                }

                continue;
            }
            $gone = [];
            DB::transaction(function () use ($rows, $worked, $code, $remover, &$done, &$kept, &$gone) {
                foreach ($rows as $m) {
                    if (($m->metadata['union']['source'] ?? null) !== $code) {
                        continue;
                    }
                    if (! empty($m->metadata['union']['added'])) {
                        $m->update(['metadata' => \Illuminate\Support\Arr::except($m->metadata, ['union']) ?: null]);
                        SourceEntry::where('source_id', $this->source->id)->where('citable_type', Manuscript::class)->where('citable_id', $m->id)->delete();
                        $this->touched['copies'][$m->id] = true;
                        $done['added']++;
                    } elseif (isset($worked[$m->id])) {
                        $kept[] = $m->id;
                        $done['kept']++;
                    } else {
                        SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $m->id)->delete();
                        $remover->remove($m, false);
                        $gone[] = $m;
                        $done['copies']++;
                    }
                }
            });
            $this->leaveIndex($gone);
        }
        foreach (array_chunk($workIds, 300) as $chunk) {
            $mine = AuditLog::where('auditable_type', Work::class)->whereIn('auditable_id', $chunk)->where('action', 'create')->get()
                ->filter(fn ($l) => ($l->new_values['union'] ?? null) === $code)->pluck('auditable_id')->flip();
            if ($dry) {
                $done['works'] += count($mine);

                continue;
            }
            $gone = [];
            DB::transaction(function () use ($chunk, $mine, $volumes, $remover, &$done, &$gone) {
                foreach (Work::whereIn('id', $chunk)->get() as $work) {
                    $left = DB::table('manuscripts')->where('work_id', $work->id)->count();
                    if (isset($mine[$work->id]) && $left === 0) {
                        SourceEntry::where('citable_type', Work::class)->where('citable_id', $work->id)->delete();
                        $remover->remove($work);
                        $gone[] = $work;
                        $done['works']++;

                        continue;
                    }
                    if (isset($mine[$work->id])) {
                        $done['works_kept']++;
                    } else {
                        SourceEntry::where('source_id', $this->source->id)->where('citable_type', Work::class)->where('citable_id', $work->id)
                            ->when($volumes, fn ($q) => $q->whereIn('volume_number', $volumes))->delete();
                    }
                    DB::table('works')->where('id', $work->id)->update(['manuscripts_count' => $left]);
                    $this->touched['works'][$work->id] = true;
                }
            });
            $this->leaveIndex($gone);
        }
        $this->info(sprintf('undo: %d copies and %d works taken back, %d older copies let go of the entry, %d copies and %d works kept%s%s', $done['copies'], $done['works'],
            $done['added'], $done['kept'], $done['works_kept'], $kept ? ' (' . implode(', ', array_slice($kept, 0, 20)) . ')' : '', $dry ? ' (dry run)' : ''));
        if ($dry) {
            return self::SUCCESS;
        }
        $this->undoLibraries($code);
        $this->settle();
        $this->forget();
        if (empty($this->spec['existing']) && DB::table('source_entries')->where('source_id', $this->source->id)->doesntExist()) {
            DB::table('source_volumes')->where('source_id', $this->source->id)->delete();
            $this->source->delete();
            $this->line('undo: source removed');
        }

        return self::SUCCESS;
    }

    /** The command runs with the sync to the search index off: what it removes must be taken out of the index by name. */
    private function leaveIndex(array $records): void
    {
        if ($records && ! $this->option('no-index')) {
            \Illuminate\Database\Eloquent\Collection::make($records)->unsearchable();
        }
    }

    private function undoLibraries(string $code): void
    {
        $ids = AuditLog::where('auditable_type', Library::class)->where('action', 'create')->get()->filter(fn ($l) => ($l->new_values['union'] ?? null) === $code)->pluck('auditable_id');
        $empty = $ids->diff(DB::table('manuscripts')->whereIn('library_id', $ids)->distinct()->pluck('library_id'));
        $libraries = Library::whereIn('id', $empty)->get();
        foreach ($libraries as $library) {
            DB::table('collections')->where('library_id', $library->id)->delete();
            $library->delete();
        }
        $this->countLibraries(Library::where('country', $this->spec['country'])->pluck('id')->all());
        $this->line('undo: ' . $libraries->count() . ' libraries removed');
    }
}
