<?php

namespace App\Console\Commands;

use App\Models\CatalogVolume;
use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\Work;
use App\Suggestions\HeldIndexEngine;
use App\Suggestions\ManuscriptCreator;
use App\Suggestions\RecordCreator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Makes the copies a printed library catalogue describes and Fankha never cites (backlog item 158, step 14.447): the
 * catalogue's library, its volume, and a copy for each entry, from a data file under database/data/catalogue_copies/
 * built outside the app from the catalogue's text (for the Eshkevari library, ../fahares-sources/eshkevari/).
 *
 * Each copy goes through ManuscriptCreator, as one made in the panel: under a work the site has (by its slug, the same
 * on production) or under a new one with the catalogue's title, author, subject and language. Its place in the
 * catalogue is the catalogue's own entry of it (origin catalogue), verified as made: the copy is made from that page,
 * so the citation is not in doubt and takes no ⓘ (step 14.450). Its provenance says it comes from the printed catalogue.
 *
 * Safe to run again: a copy the library already has under the shelfmark is left alone and counted as unchanged. Its
 * entry, if the first version of this command wrote it as a match awaiting review (step 14.447), is settled as the
 * catalogue's own entry, unless a reviewer has since acted on it.
 *
 * A catalogue on the web, with no printed pages (Fihrist, step 14.498), has no volume in the data: no volume or source
 * entry is made, and each copy's provenance is the online catalogue (source_kind «online») with the address of its
 * record there, which the copy's page links. A new work may carry the catalogue's own key of the work (work.key): the
 * copies with one key go under the one work the first of them made.
 *
 * The catalogue on the web names itself in the data (catalogue: «fihrist», the default, or «vhmml», step 14.545): each
 * copy's record in that catalogue's own words is under that key in the copy and in its metadata, and a work an earlier
 * import made is named by a record of one of its copies (via_record: «manuscript_11952» in Fihrist, or
 * «vhmml:600817»). A record of several items whose copies are under different works names none of them; such a work
 * is named by one of its copies instead (via_copy: «library slug|shelfmark», «uk-cambridge-university-library|D. 7/1»;
 * step 14.566).
 *
 * A catalogue whose copies are in many libraries (Early Islamic Works, step 14.807) gives them all in one file:
 * «libraries», each with its library and copies, takes the place of «library» and «copies», and each is made as a
 * file of its own would be. «relations» names the copies that are leaves of one codex kept apart
 * (type same_codex, copies «library slug|shelfmark»): every two of a set are related, once. «people» are the authors
 * the site has no person of, each with a key a new work names (work.author_key): the person is made as the panel makes
 * one, with his Arabic name, authority ids and lives in the books of lives; one of the same name and death is not made
 * again. Undo takes back a person this file made while nothing else names him. A copy a library had before takes, with
 * its entry, the catalogue's record marked «added» (step 14.820): the page shows the verses a Qur'an holds, while the copy
 * stays the one another catalogue made, for its credit, for the exports and for undo, which only takes the record off.
 *
 * A catalogue that gives the texts of one volume the volume's bare number says so (several_works; «حافظۀ ملی», step
 * 14.945): the copies it made under a shelfmark are told apart by their record, so each text is made, and a run again
 * finds each by its record. A file may be gzipped.
 */
class ImportCatalogueCopiesCommand extends Command
{
    protected $signature = 'catalogs:import-copies
        {file : The data file (JSON: library, volume, copies)}
        {--dry-run : Report what would be made, without saving}
        {--undo : Take back the copies this data made (ManuscriptCreator::undo), then the volume and library when nothing else is left in them}';

    protected $description = 'Make the library, volume and copies of a printed catalogue that Fankha does not cite';

    private const VOLUME_COLUMNS = ['title', 'volume_number', 'facsimile_code', 'page_first', 'page_last', 'pages_count', 'publisher',
        'publication_year', 'manuscripts_range', 'edition_label'];

    /** The catalogues on the web whose records a copy keeps in its metadata, under their code (steps 14.498, 14.545, 14.807, 14.891, 14.945). */
    public const CATALOGUES = ['fihrist', 'vhmml', 'islamicworks', 'princeton', 'nlai'];

    /** The catalogue of the data, the source of the relations it makes between copies. */
    private string $catalogueOf = 'fihrist';

    /** @var array<string, int> the work of each catalogue record the data names in via_record */
    private array $byRecord = [];

    /** @var array<string, int> the work of each copy of the site the data names in via_copy («library slug|shelfmark») */
    private array $byCopy = [];

    /** @var array<string, int> the person of each key of the file's «people» */
    private array $people = [];

    /** @var array<string, ?int>|null in a file of many libraries, the work of each key made so far, whichever library its copy is in */
    private ?array $madeAcross = null;

    public function handle(ManuscriptCreator $creator, RecordCreator $records): int
    {
        $path = $this->argument('file');
        $path = File::exists($path) ? $path : base_path($path);
        if (! File::exists($path)) {
            $this->error("Data file not found: {$path}");

            return self::FAILURE;
        }
        $json = File::get($path);
        $data = json_decode(str_ends_with($path, '.gz') ? gzdecode($json) : $json, true, 512, JSON_THROW_ON_ERROR);
        $data['catalogue'] ??= 'fihrist';
        $this->catalogueOf = $data['catalogue'];
        if (! in_array($data['catalogue'], self::CATALOGUES, true)) {
            $this->error("Unknown catalogue: {$data['catalogue']}");

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        // indexing a work reads all its copies: done with each new copy, 1,825 Qur'ans under a work of 5,500 took 68
        // minutes (step 14.830), and the copies one by one 85 more in a run of 12,000 (step 14.964). So each record is sent
        // once at the end. A run stopped by an error still sends what it reached; one that is killed does not, and is run again.
        return HeldIndexEngine::during(fn () => match (true) {
            isset($data['libraries']) => $this->libraries($data, $creator, $records, $dry),
            (bool) $this->option('undo') => $this->undo($data, $creator, $dry),
            default => $this->library($data, $creator, $records, $dry),
        }, fn (int $n) => $n && $this->line("search index: {$n} records"));
    }

    /**
     * The file of a catalogue whose copies are in many libraries: each library as a file of its own, then the relations
     * between the copies. Undo goes the other way round; the relations go with their copies (cascade).
     */
    private function libraries(array $data, ManuscriptCreator $creator, RecordCreator $records, bool $dry): int
    {
        $shared = array_diff_key($data, ['libraries' => true, 'relations' => true, 'people' => true]) + ['libraries_file' => true];
        $undo = (bool) $this->option('undo');
        if (! $undo) {
            $unknown = collect($data['libraries'])->flatMap(fn ($l) => array_column(array_column($l['copies'], 'work'), 'author_key'))
                ->diff(array_column($data['people'] ?? [], 'key'))->unique();
            if ($unknown->isNotEmpty()) {
                $this->error('Not among the people of the file: ' . $unknown->implode(', '));

                return self::FAILURE;
            }
            $this->makePeople($data['people'] ?? [], $records, $dry);
        }
        // a text with copies in several libraries is one work (step 14.807)
        $this->madeAcross = $undo ? null : $this->worksByKey(array_merge(...array_column($data['libraries'], 'copies')));
        foreach ($undo ? array_reverse($data['libraries']) : $data['libraries'] as $one) {
            $status = $undo ? $this->undo($one + $shared, $creator, $dry) : $this->library($one + $shared, $creator, $records, $dry);
            if ($status !== self::SUCCESS) {
                return $status;
            }
        }
        if ($undo) {
            $this->removePeople($data['people'] ?? [], $records, $dry);
        } else {
            $this->relate($data['relations'] ?? [], $dry);
        }

        return self::SUCCESS;
    }

    /** The person of the site a row of «people» is: the same name and the same death, as the row writes them. */
    private function personOf(array $row): ?Person
    {
        return Person::where('name', $row['name'])
            ->when(isset($row['death_year_hijri']), fn ($q) => $q->where('death_year_hijri', $row['death_year_hijri']),
                fn ($q) => $q->where('life_dates_raw', $row['life_dates_raw'] ?? null))
            ->orderBy('id')->first();
    }

    /** The authors the site has no person of, and their lives in the books of lives. */
    private function makePeople(array $rows, RecordCreator $records, bool $dry): void
    {
        $made = $lives = 0;
        foreach ($rows as $row) {
            $person = $this->personOf($row);
            if (! $person) {
                $made++;
                if ($dry) {
                    foreach ($records->personDuplicates($row['name'], $row['aliases'] ?? []) as $near) {
                        $this->warn("near namesake of {$row['name']}: #{$near->id} {$near->name}" . ($near->death_year_hijri ? " (-{$near->death_year_hijri})" : ''));
                    }

                    continue;
                }
                $person = DB::transaction(function () use ($row, $records) {
                    $person = $records->createPerson(['aliases' => implode("\n", $row['aliases'] ?? []), 'source_text' => $this->peopleSource()]
                        + array_intersect_key($row, array_flip(['name', 'birth_year_hijri', 'death_year_hijri', 'century_hijri'])));
                    // what the panel's form has no field for
                    $person->update(array_intersect_key($row, array_flip(['life_dates_raw', 'authority_ids', 'aliases_ar']))
                        + (isset($row['name_ar']) ? ['name_ar' => $row['name_ar'], 'name_ar_source' => Person::NAME_MODEL] : []));

                    return $person;
                });
            }
            $this->people[$row['key']] = $person->id;
            foreach ($row['lives'] ?? [] as $life) {
                $lives += $dry ? 0 : (int) $this->life($person, $life);
            }
        }
        if ($rows) {
            $this->info(sprintf('%d people made, %d unchanged, %d lives tied%s.', $made, count($rows) - $made, $lives, $dry ? ' (dry run)' : ''));
        }
    }

    /** One life of a new person, as sources:tie-person-lives ties a judged one; false where he has a life in that source. */
    private function life(Person $person, array $life): bool
    {
        $source = Source::where('code', $life['source'])->where('kind', Source::KIND_BIOGRAPHICAL)->first();
        $item = $source ? SourceItem::where('source_id', $source->id)->where('volume_number', $life['volume'])->where('item_key', $life['item_key'])->first() : null;
        if (! $item) {
            $this->warn("missing life: {$person->name}: {$life['source']} {$life['volume']} {$life['item_key']}");

            return false;
        }
        if (SourceEntry::where('citable_type', Person::class)->where('citable_id', $person->id)->where('source_id', $source->id)->exists()) {
            return false;
        }
        TiePersonLivesCommand::tie($person, $source, $item, 'name_death_judged', 95);

        return true;
    }

    private function removePeople(array $rows, RecordCreator $records, bool $dry): void
    {
        $ids = collect($rows)->map(fn ($row) => $this->personOf($row)?->id)->filter();
        // only one this file made: a person the site had before is another's
        $made = \App\Models\AuditLog::where('auditable_type', Person::class)->whereIn('auditable_id', $ids)->where('action', 'create')
            ->get()->filter(fn ($log) => ($log->new_values['source_text'] ?? null) === $this->peopleSource())->pluck('auditable_id')->unique();
        $dry || $records->removePeople($made->all());
        if ($rows) {
            $this->line(sprintf('undo: %d people%s', $dry ? $made->count() : $made->count() - Person::whereIn('id', $made)->count(), $dry ? ' (dry run)' : ''));
        }
    }

    private function peopleSource(): string
    {
        return "catalogs:import-copies: {$this->catalogueOf}";
    }

    /** The leaves of one codex (same_codex): every two copies of a set, once, whichever way round a row already has them. */
    private function relate(array $sets, bool $dry): void
    {
        $made = $have = $absent = 0;
        foreach ($sets as $set) {
            $ids = [];
            foreach ($set['copies'] as $via) {
                [$library, $shelfmark] = explode('|', $via, 2) + [1 => ''];
                $id = Manuscript::query()->whereHas('library', fn ($q) => $q->where('slug', $library))->where('shelfmark', $shelfmark)->orderBy('id')->value('id');
                $id ? $ids[] = (int) $id : $absent++;
            }
            foreach ($ids as $i => $a) {
                foreach (array_slice($ids, $i + 1) as $b) {
                    $exists = DB::table('manuscript_relations')->where('type', $set['type'])
                        ->where(fn ($q) => $q->where(['manuscript_id' => $a, 'related_manuscript_id' => $b])->orWhere(fn ($q) => $q->where(['manuscript_id' => $b, 'related_manuscript_id' => $a])))
                        ->exists();
                    if ($exists || $a === $b) {
                        $have++;

                        continue;
                    }
                    $made++;
                    $dry || DB::table('manuscript_relations')->insert(['manuscript_id' => $a, 'related_manuscript_id' => $b, 'type' => $set['type'],
                        'source' => $this->catalogueOf, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
        if ($sets) {
            $this->info(sprintf('%d relations made, %d unchanged%s%s.', $made, $have, $absent ? ", {$absent} copies not on the site" : '', $dry ? ' (dry run)' : ''));
        }
    }

    /** One library of the data: the library, its volume and its copies. */
    private function library(array $data, ManuscriptCreator $creator, RecordCreator $records, bool $dry): int
    {

        // a work the catalogue's earlier imports made is named by the record of one of its copies (via_record): its slug
        // carries the work's id, which a local rehearsal copy gives otherwise than production (step 14.540)
        $this->byRecord = $this->worksByRecord($data['copies']);
        $this->byCopy = $this->worksByCopy($data['copies']);
        // works and people named by slug must all be there before anything is made
        $missing = $this->missingSlugs($data['copies']);
        if ($missing) {
            $this->error('Not on the site: ' . implode(', ', array_slice($missing, 0, 20)));

            return self::FAILURE;
        }

        $library = Library::where('slug', $data['library']['slug'])->first();
        $this->line(($library ? 'unchanged' : 'create') . ': library ' . $data['library']['name'] . '، ' . $data['library']['city']);
        if (isset($data['source'])) {
            $this->line((Source::where('code', $data['source']['code'])->exists() ? 'unchanged' : 'create') . ': source ' . $data['source']['code']);
        }
        if (! $library && $dry) {
            $this->reportCopies($data['copies'], null);
            $this->info('(dry run)');

            return self::SUCCESS;
        }

        // No transaction around the whole run: one held over hundreds of copies locks the tables the site reads, and a
        // page request timed out on it (step 14.498). Each copy is made in its own (copy()), and a run that stops half
        // way is finished by running it again: a copy made is «unchanged», and one without its entry gets it.
        return (function () use ($data, $dry, $library, $creator, $records) {
            $library ??= Library::create(collect($data['library'])->only(['slug', 'name', 'city', 'country', 'full_name', 'description'])->all() + ['manuscripts_count' => 0]);
            // a catalogue on the web has no volume of printed pages to cite (step 14.498)
            $volume = $source = null;
            if (isset($data['volume'])) {
                $volume = $this->volume($library, $data['volume'], $dry);
                if (! $volume) {
                    $this->reportCopies($data['copies'], $library);
                    $this->info('(dry run)');

                    return self::SUCCESS;
                }
                $source = DB::table('source_volumes')->where('id', $volume->id)->first();
                if (! $source) {
                    throw new \RuntimeException("The volume #{$volume->id} has no row in source_volumes: the volume sync did not run.");
                }
            }
            // a catalogue on the web as a source of the site: each copy's entry in it is its record there (step 14.498)
            $online = isset($data['source']) && ! $dry ? $this->onlineSource($data['source'], $library) : null;
            // the works made in this run, by the catalogue's key of the work; and, for a key the rules gave (reuse_key),
            // the work an earlier run made for it: one text the data of several libraries share (step 14.558)
            $made = $this->madeAcross ?? $this->worksByKey($data['copies']);

            $counts = ['create' => 0, 'unchanged' => 0, 'new_work' => 0, 'works' => 0, 'settled' => 0, 'linked' => 0, 'recorded' => 0, 'conflict' => 0];
            foreach ($data['copies'] as $copy) {
                $have = $creator->duplicates($library->id, $copy['shelfmark']);
                if (! empty($data['several_works'])) {
                    $have = $this->ofRecord($have, $copy, $data['catalogue']);
                }
                // in a library that has copies from elsewhere, the number may be another book's (a library that numbers its
                // Qur'ans apart): that copy is not this one, and takes no entry, unless the data says it is (same_copy; step 14.807)
                if (isset($data['libraries_file']) && empty($copy['same_copy']) && $have->isNotEmpty() && ($workId = $this->workId($copy['work']))
                    && $have->every(fn ($had) => (int) $had->work_id !== $workId)) {
                    $this->warn("another work has the shelfmark: {$library->slug}|{$copy['shelfmark']} (#{$have->first()->id})");
                    $counts['conflict']++;

                    continue;
                }
                if ($have->isNotEmpty()) {
                    $counts['unchanged']++;
                    // a run that was killed after making them has not sent them
                    if (! $dry) {
                        $have->searchable();
                        Work::whereKey($have->pluck('work_id'))->searchable();
                    }
                    // a copy made before the catalogue was a source takes its entry now
                    if (isset($data['source'], $copy['source_url'])) {
                        foreach ($have as $had) {
                            if ($this->lacksEntry($had, $data['source']['code'])) {
                                $counts['linked']++;
                                $dry || $this->onlineEntry($had, $online, $copy['source_url']);
                            }
                        }
                    }
                    if (isset($data['libraries_file']) && ! empty($copy[$data['catalogue']])) {
                        $counts['recorded'] += $this->addRecord($have, $copy, $data['catalogue'], $dry);
                    }
                    // step 14.447 wrote the entry as a match awaiting review; a reviewer's word, if any, stays
                    if (! $source) {
                        continue;
                    }
                    $stale = SourceEntry::where('citable_type', Manuscript::class)->whereIn('citable_id', $have->pluck('id'))
                        ->where('source_volume_id', $source->id)->where('origin', SourceEntry::ORIGIN_MATCH)
                        ->where('status', SourceEntry::STATUS_UNVERIFIED)->whereNull('reviewed_by');
                    $counts['settled'] += $dry ? $stale->count()
                        : $stale->update(['origin' => SourceEntry::ORIGIN_CATALOGUE, 'status' => SourceEntry::STATUS_VERIFIED, 'updated_at' => now()]);

                    continue;
                }
                $counts['create']++;
                $key = isset($copy['work']['slug']) ? null : ($copy['work']['key'] ?? null);
                $isNew = ! isset($copy['work']['slug']) && ($key === null || ! array_key_exists($key, $made));
                $counts['new_work'] += isset($copy['work']['slug']) ? 0 : 1;
                $counts['works'] += $isNew ? 1 : 0;
                if ($dry) {
                    if ($key !== null) {
                        $made[$key] ??= null;
                    }

                    continue;
                }
                // the copy, its record and its entries together, in a transaction of its own
                DB::transaction(function () use ($copy, $data, $library, $key, $isNew, $online, $source, $volume, $creator, $records, &$made) {
                    $manuscript = $creator->create($this->form($copy, $library, $key === null ? null : ($made[$key] ?? null)));
                    // the record in the online catalogue's own words (Fihrist's or vHMML's LC romanization and English
                    // prose), kept beside the provenance for an English site and for search; the page shows its romanized title
                    $catalogue = $data['catalogue'];
                    if (! empty($copy[$catalogue])) {
                        $manuscript->update(['metadata' => [$catalogue => $copy[$catalogue]] + ($manuscript->metadata ?? [])]);
                    }
                    if ($isNew) {
                        $this->describeWork($manuscript, $copy, $records);
                        if ($key !== null) {
                            $made[$key] = $manuscript->work_id;
                        }
                    }
                    if ($online && isset($copy['source_url'])) {
                        $this->onlineEntry($manuscript, $online, $copy['source_url']);
                    }
                    if (! $source) {
                        return;
                    }
                    SourceEntry::create([
                        'citable_type' => Manuscript::class,
                        'citable_id' => $manuscript->id,
                        'source_id' => $source->source_id,
                        'source_volume_id' => $source->id,
                        'volume_number' => $volume->volume_number,
                        'page_start' => $copy['page'],
                        'page_end' => $copy['page_end'] ?? null,
                        'text_page' => $copy['page'],
                        'text_volume_number' => $volume->volume_number,
                        // the entry as printed: its first lines link the copy and its work on the page text (PrintedPage::marks)
                        'entry_text' => $copy['entry_text'] ?? null,
                        'copy_text' => $copy['copy_text'] ?? null,
                        'text_status' => isset($copy['entry_text']) || isset($copy['copy_text']) ? SourceEntry::TEXT_AUTO : SourceEntry::TEXT_NONE,
                        'role' => SourceEntry::ROLE_ENTRY,
                        // the copy is made from this very entry: its place in the catalogue is not in doubt (step 14.450)
                        'origin' => SourceEntry::ORIGIN_CATALOGUE,
                        'status' => SourceEntry::STATUS_VERIFIED,
                        'reviewed_at' => now(),
                    ]);
                });
            }
            if ($this->madeAcross !== null) {
                $this->madeAcross = $made;
            }
            if (! $dry) {
                $library->update(['manuscripts_count' => Manuscript::where('library_id', $library->id)->count()]);
                // the «منابع» page lists the sources from a day's cache (sources:shelf), and a source's page counts
                // its copies and their libraries from another (SourceController::forgetLinked, step 14.512)
                Cache::forget('sources:shelf');
                foreach (array_filter([$online?->id, $source?->source_id]) as $id) {
                    \App\Http\Controllers\SourceController::forgetLinked((int) $id);
                }
            }
            $this->info(sprintf('%d copies made (%d under new works%s), %d unchanged%s%s%s%s.', $counts['create'], $counts['new_work'],
                $counts['works'] < $counts['new_work'] ? ", {$counts['works']} works" : '',
                $counts['unchanged'], $counts['settled'] ? ", {$counts['settled']} entries settled as the catalogue's own" : '',
                $counts['linked'] ? ", {$counts['linked']} given their entry in the source" : '',
                $counts['recorded'] ? ", {$counts['recorded']} given their record" : '', $dry ? ' (dry run)' : ''));

            return self::SUCCESS;
        })();
    }

    /**
     * The catalogue on the web as a source of the site, made on the first run (step 14.498). One a library keeps of its
     * own copies (kind library_catalogue; Princeton, step 14.891) is that library's, first-hand; the others gather many.
     */
    private function onlineSource(array $spec, Library $library): Source
    {
        $kind = $spec['kind'] ?? Source::KIND_UNION_CATALOGUE;

        return Source::firstOrCreate(['code' => $spec['code']], collect($spec)->only(['title', 'short_name', 'visibility', 'publisher',
            'publication_place', 'description', 'language', 'links'])->all() + ['kind' => $kind, 'library_id' => $kind === Source::KIND_LIBRARY_CATALOGUE ? $library->id : null, 'rank' => Source::KIND_RANKS[$kind] ?? Source::KIND_RANKS[Source::KIND_OTHER],
                'volumes_count' => 0]);
    }

    /**
     * The catalogue's record on a copy the site had before, marked «added»: not on one of another work that has the same
     * number, nor on one that has the record. A run again changes nothing (step 14.820).
     *
     * @return int the copies that took it
     */
    private function addRecord(\Illuminate\Support\Collection $have, array $copy, string $catalogue, bool $dry): int
    {
        $workId = empty($copy['same_copy']) ? $this->workId($copy['work']) : null;
        $added = 0;
        foreach (Manuscript::whereIn('id', $have->pluck('id'))->get() as $had) {
            if (isset($had->metadata[$catalogue]) || ($workId && (int) $had->work_id !== $workId)) {
                continue;
            }
            $added++;
            $dry || $had->update(['metadata' => ($had->metadata ?? []) + [$catalogue => $copy[$catalogue] + ['added' => true]]]);
        }

        return $added;
    }

    /**
     * Of the copies under a shelfmark, the one an earlier run made of this very record; else those the catalogue did not
     * make: another text of the same volume, made from another record of the catalogue, is not this copy (step 14.945).
     */
    private function ofRecord(\Illuminate\Support\Collection $have, array $copy, string $catalogue): \Illuminate\Support\Collection
    {
        $mine = $have->filter(fn ($m) => ($m->metadata[$catalogue]['record'] ?? null) === $copy[$catalogue]['record']);

        return $mine->isNotEmpty() ? $mine->values()
            : $have->reject(fn ($m) => isset($m->metadata[$catalogue]) && empty($m->metadata[$catalogue]['added']))->values();
    }

    /** Whether the copy has no entry yet in the source of that code (made or still to be made). */
    private function lacksEntry(Manuscript $copy, string $code): bool
    {
        $id = Source::where('code', $code)->value('id');

        return ! $id || SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->where('source_id', $id)->doesntExist();
    }

    /**
     * The copy's entry in the catalogue on the web: no volume or page, its record's address there. Verified as made:
     * the copy is made from this very record, so the citation is not in doubt (as a printed catalogue's, step 14.450).
     */
    private function onlineEntry(Manuscript $copy, Source $source, string $url): SourceEntry
    {
        return SourceEntry::create([
            'citable_type' => Manuscript::class,
            'citable_id' => $copy->id,
            'source_id' => $source->id,
            'url' => $url,
            'text_status' => SourceEntry::TEXT_NONE,
            'role' => SourceEntry::ROLE_ENTRY,
            'origin' => SourceEntry::ORIGIN_CATALOGUE,
            'status' => SourceEntry::STATUS_VERIFIED,
            'reviewed_at' => now(),
        ]);
    }

    /** The catalogue's volume, made on the first run (it joins the source registry through the volume sync), with its cataloguers. */
    private function volume(Library $library, array $spec, bool $dry): ?CatalogVolume
    {
        $volume = CatalogVolume::where('library_id', $library->id)->where('facsimile_code', $spec['facsimile_code'])
            ->where('volume_number', $spec['volume_number'])->first();
        $this->line(($volume ? 'unchanged' : 'create') . ': volume ' . $spec['title']);
        if ($dry && ! $volume) {
            return null;
        }
        if (! $volume) {
            $volume = CatalogVolume::create(['library_id' => $library->id] + collect($spec)->only(self::VOLUME_COLUMNS)->all());
        }
        foreach ($spec['catalogers'] ?? [] as $c) {
            $cataloger = Cataloger::where('slug', $c['slug'])->first();
            if ($cataloger && ! $volume->catalogers()->whereKey($cataloger->id)->exists() && ! $dry) {
                $volume->catalogers()->attach($cataloger->id, ['role' => $c['role'] ?? 'cataloger']);
            }
        }

        return $volume;
    }

    /**
     * The panel form's fields for one copy (Admin\ManuscriptController::rules).
     *
     * @param  ?int  $madeWork  the work this run made for an earlier copy with the same key of the catalogue's work
     */
    private function form(array $copy, Library $library, ?int $madeWork = null): array
    {
        $work = $copy['work'];
        $existing = isset($work['slug']) || $madeWork !== null;

        return array_filter([
            'library_id' => $library->id,
            'shelfmark' => $copy['shelfmark'],
            // a copy the catalogue gives no title: the site's «بی‌عنوان (کتابخانه، ش …)» (step 14.512)
            'work_mode' => $existing ? 'existing' : (! empty($work['untitled']) ? 'untitled' : 'new'),
            'work_id' => $madeWork ?? $this->workId($work),
            'work_title' => $existing ? null : ($work['title'] ?? null),
            'author_name' => $existing ? null : ($work['author_name'] ?? null),
            'author_id' => match (true) {
                $existing => null,
                isset($work['author_key']) => $this->people[$work['author_key']] ?? null,
                isset($work['author_slug']) => Person::where('slug', $work['author_slug'])->value('id'),
                default => null,
            },
            'scribe_name' => $copy['scribe_name'] ?? null,
            'copy_date_raw' => $copy['copy_date_raw'] ?? null,
            'folios' => $copy['folios'] ?? null,
            'pages' => $copy['pages'] ?? null,
            'range' => $copy['range'] ?? null,
            'lines' => $copy['lines'] ?? null,
            'dimensions' => $copy['dimensions'] ?? null,
            'paper' => $copy['paper'] ?? null,
            'binding' => $copy['binding'] ?? null,
            'script_names' => $copy['script_names'] ?? null,
            'incipit_text' => $copy['incipit_text'] ?? null,
            'explicit_text' => $copy['explicit_text'] ?? null,
            // a printed catalogue, or one on the web with the address of the copy's record there (step 14.498)
            'source_kind' => $copy['source_kind'] ?? Manuscript::PROVENANCE_CATALOGUE,
            'source_url' => $copy['source_url'] ?? null,
            'source_text' => $copy['source_text'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** A new work takes the catalogue's subject, language and description, and its subjects and languages are linked by name. */
    private function describeWork(Manuscript $manuscript, array $copy, RecordCreator $records): void
    {
        $work = $copy['work'];
        if (isset($work['slug'])) {
            return;
        }
        $model = $manuscript->work;
        $model->update(array_filter([
            'subject_summary' => $work['subject'] ?? null,
            'language_summary' => isset($work['language']) ? str_replace(' و ', '، ', $work['language']) : null,
            'description' => $work['description'] ?? null,
            // in the site's own scheme, turned from the catalogue's (Fihrist: LC romanization, step 14.498)
            'transliteration' => $work['transliteration'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));
        $records->linkTerms($model);
    }

    /**
     * Takes back what the data made: each copy of the library under one of its shelfmarks that was made from the panel
     * form (its «create» audit entry), with its source entries and the new work made for it; then the volume and the
     * library, when no copy is left in them. A copy a reviewer has since changed is taken back all the same: undo is
     * for a rehearsal or a run gone wrong, before anyone has worked on the copies.
     */
    private function undo(array $data, ManuscriptCreator $creator, bool $dry): int
    {
        $library = Library::where('slug', $data['library']['slug'])->first();
        if (! $library) {
            $this->info('Nothing to undo: the library is not on the site.');

            return self::SUCCESS;
        }
        // as ManuscriptCreator keeps it: a longer one is cut at 100 letters
        $shelfmarks = collect($data['copies'])->map(fn ($c) => mb_substr(trim((string) $c['shelfmark']), 0, 100))->all();
        // a catalogue that gives the texts of one volume one number: only the copies of this file's records, not those another
        // of its files made under the same number (step 14.963)
        $records = empty($data['several_works']) ? null : array_column(array_column($data['copies'], $data['catalogue']), 'record');
        $record = DB::raw("json_value(metadata, '$.{$data['catalogue']}.record')");
        // the copies the library had before, which only took the catalogue's record (step 14.820): never undone themselves
        $added = ! isset($data['libraries_file']) ? collect() : Manuscript::where('library_id', $library->id)->whereIn('shelfmark', $shelfmarks)
            ->whereNotNull($record)->when($records !== null, fn ($q) => $q->whereIn($record, $records))->get()
            ->filter(fn ($m) => ! empty($m->metadata[$data['catalogue']]['added']));
        $ids = Manuscript::where('library_id', $library->id)->whereIn('shelfmark', $shelfmarks)->whereNotIn('id', $added->pluck('id'))
            // in a library other catalogues have copies in too, only the copies this catalogue made: one it found there
            // («unchanged») is another's, and stays (step 14.807)
            ->when(isset($data['libraries_file']), fn ($q) => $q->whereNotNull($record))
            ->when($records !== null, fn ($q) => $q->whereIn($record, $records))
            ->pluck('id');
        $logs = \App\Models\AuditLog::where('auditable_type', Manuscript::class)->whereIn('auditable_id', $ids)
            // the newest first: a work made for the first copy of a key keeps it until its later copies are gone
            ->where('action', 'create')->orderByDesc('id')->get()->filter(fn ($log) => ! empty($log->new_values['panel']));
        $this->line(sprintf('undo: %d copies%s', $logs->count(), $dry ? ' (dry run)' : ''));
        if ($dry) {
            return self::SUCCESS;
        }
        $added->each(fn ($m) => $m->update(['metadata' => \Illuminate\Support\Arr::except($m->metadata, [$data['catalogue']])]));
        // the entries this catalogue gave copies the library had before (step 14.807)
        if (isset($data['libraries_file'], $data['source']) && ($sourceId = Source::where('code', $data['source']['code'])->value('id'))) {
            SourceEntry::where('source_id', $sourceId)->where('origin', SourceEntry::ORIGIN_CATALOGUE)->where('citable_type', Manuscript::class)
                ->whereIn('citable_id', Manuscript::where('library_id', $library->id)->whereIn('shelfmark', $shelfmarks)->pluck('id')->diff($ids))
                ->whereIn('url', collect($data['copies'])->pluck('source_url')->filter()->unique())->delete();
        }
        // each copy in a transaction of its own (ManuscriptCreator::undo), not one over all of them (step 14.512)
        foreach ($logs as $log) {
            DB::transaction(fn () => $creator->undo($log));
        }
        DB::transaction(function () use ($library, $data) {
            if (Manuscript::where('library_id', $library->id)->doesntExist()) {
                $volume = ! isset($data['volume']) ? null : CatalogVolume::where('library_id', $library->id)->where('facsimile_code', $data['volume']['facsimile_code'])
                    ->where('volume_number', $data['volume']['volume_number'])->first();
                if ($volume) {
                    $sourceId = DB::table('source_volumes')->where('id', $volume->id)->value('source_id');
                    $volume->catalogers()->detach();
                    DB::table('source_pages')->where('source_volume_id', $volume->id)->delete();
                    DB::table('source_volumes')->where('id', $volume->id)->delete();
                    $volume->delete();
                    if ($sourceId && DB::table('source_volumes')->where('source_id', $sourceId)->doesntExist()
                        && DB::table('source_entries')->where('source_id', $sourceId)->doesntExist()) {
                        DB::table('sources')->where('id', $sourceId)->delete();
                    }
                }
                $library->delete();
                $this->line(isset($data['volume']) ? 'undo: volume and library removed' : 'undo: library removed');
            }
            // the catalogue on the web, when no record cites it any more (its copies' entries went with them)
            if (isset($data['source']) && ($source = Source::where('code', $data['source']['code'])->first())
                && SourceEntry::where('source_id', $source->id)->doesntExist() && DB::table('source_volumes')->where('source_id', $source->id)->doesntExist()) {
                $source->delete();
                $this->line('undo: source removed');
            }
        });
        Cache::forget('sources:shelf');
        if (isset($data['source']) && ($id = Source::where('code', $data['source']['code'])->value('id'))) {
            \App\Http\Controllers\SourceController::forgetLinked((int) $id);
        }

        return self::SUCCESS;
    }

    /** The site's work a copy goes under: the work of the record it names (via_record), or else the work of its slug. */
    private function workId(array $work): ?int
    {
        if (isset($work['via_record'], $this->byRecord[$work['via_record']])) {
            return $this->byRecord[$work['via_record']];
        }
        if (isset($work['via_copy'], $this->byCopy[$work['via_copy']])) {
            return $this->byCopy[$work['via_copy']];
        }

        return isset($work['slug']) ? Work::where('slug', $work['slug'])->value('id') : null;
    }

    /**
     * @return array<string, int> each catalogue key of a new work the data marks reuse_key, «catalogue:key», with the work of
     * the first copy the site has under that key (metadata.<catalogue>.work_key)
     */
    private function worksByKey(array $copies): array
    {
        $keys = collect($copies)->filter(fn ($c) => ! isset($c['work']['slug']) && ! empty($c['work']['reuse_key']))
            ->pluck('work.key')->filter(fn ($k) => in_array(strstr((string) $k, ':', true), self::CATALOGUES, true))->unique()->values();
        $out = [];
        foreach ($keys->groupBy(fn ($k) => strstr($k, ':', true)) as $catalogue => $named) {
            $path = "json_value(metadata, '$.{$catalogue}.work_key')";
            $found = Manuscript::query()
                ->whereIn(DB::raw($path), $named->map(fn ($k) => substr($k, strlen($catalogue) + 1))->all())
                ->orderBy('id')
                ->get(['work_id', DB::raw("{$path} as work_key")]);
            foreach ($found as $m) {
                $out["{$catalogue}:{$m->work_key}"] ??= $m->work_id;
            }
        }

        return $out;
    }

    /** @return array<string, int> each via_record of the data with the work its copy is under now */
    private function worksByRecord(array $copies): array
    {
        $records = collect($copies)->pluck('work.via_record')->filter()->unique()->values();
        $works = [];
        // «vhmml:600817» is a vHMML record; a record with no catalogue named is Fihrist's (step 14.545)
        foreach ($records->groupBy(fn ($r) => self::recordOf($r)[0]) as $catalogue => $named) {
            $ids = $named->map(fn ($r) => self::recordOf($r)[1])->all();
            // a record of several items whose copies are under different works names none of them: it would name any
            // one (Fihrist's manuscript_16028, Wellcome MS Arabic 385/1–3; step 14.566)
            $found = Manuscript::query()
                ->whereIn(DB::raw("json_value(metadata, '$.{$catalogue}.record')"), $ids)
                ->get(['work_id', DB::raw("json_value(metadata, '$.{$catalogue}.record') as record")])
                ->groupBy('record')
                ->filter(fn ($rows) => $rows->pluck('work_id')->unique()->count() === 1)
                ->map(fn ($rows) => $rows->first()->work_id);
            foreach ($named as $r) {
                if (isset($found[self::recordOf($r)[1]])) {
                    $works[$r] = $found[self::recordOf($r)[1]];
                }
            }
        }

        return $works;
    }

    /** @return array<string, int> each via_copy of the data («library slug|shelfmark») with the work that copy is under */
    private function worksByCopy(array $copies): array
    {
        $works = [];
        foreach (collect($copies)->pluck('work.via_copy')->filter()->unique() as $via) {
            [$library, $shelfmark] = explode('|', $via, 2) + [1 => ''];
            $work = Manuscript::query()->whereHas('library', fn ($q) => $q->where('slug', $library))
                ->where('shelfmark', $shelfmark)->whereNotNull('work_id')->value('work_id');
            if ($work) {
                $works[$via] = $work;
            }
        }

        return $works;
    }

    /** @return array{0: string, 1: string} the catalogue and record a via_record names: «vhmml:600817», «manuscript_11952» */
    private static function recordOf(string $via): array
    {
        [$catalogue, $record] = str_contains($via, ':') ? explode(':', $via, 2) : ['fihrist', $via];

        return in_array($catalogue, self::CATALOGUES, true) ? [$catalogue, $record] : ['fihrist', $via];
    }

    /** @return string[] the work and person slugs the data names that the site does not have */
    private function missingSlugs(array $copies): array
    {
        // a work found by its record needs no slug on the site
        $works = collect($copies)->reject(fn ($c) => isset($c['work']['via_record'], $this->byRecord[$c['work']['via_record']])
            || isset($c['work']['via_copy'], $this->byCopy[$c['work']['via_copy']]))
            ->pluck('work.slug')->filter()->unique();
        $people = collect($copies)->pluck('work.author_slug')->filter()->unique();
        $haveWorks = Work::whereIn('slug', $works)->pluck('slug');
        $havePeople = Person::whereIn('slug', $people)->pluck('slug');

        return $works->diff($haveWorks)->merge($people->diff($havePeople))->values()->all();
    }

    private function reportCopies(array $copies, ?Library $library): void
    {
        $newCopies = collect($copies)->filter(fn ($c) => ! isset($c['work']['slug']));
        // the copies with one key of the catalogue's work make one new work
        $works = $newCopies->filter(fn ($c) => ! isset($c['work']['key']))->count() + $newCopies->pluck('work.key')->filter()->unique()->count();
        $this->line(sprintf('create: %d copies (%d under existing works, %d under new works%s)', count($copies), count($copies) - $newCopies->count(),
            $newCopies->count(), $works < $newCopies->count() ? ", {$works} works" : ''));
    }
}
