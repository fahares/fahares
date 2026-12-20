<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Models\WorkPerson;
use App\OpenData\Tables;
use App\Support\SourceVisibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The open data (backlog item 203, step 14.692): what leaves, and what never does. */
class OpenDataExportTest extends TestCase
{
    /** Columns that name a user or hold a source's text: none may be published. */
    private const PRIVATE = ['user_id', 'reviewed_by', 'reviewed_at', 'created_by', 'decided_by', 'dismissed_by', 'suggestion_id', 'email', 'password',
        'entry_text', 'copy_text', 'footnotes', 'raw_text', 'source_text', 'model_verdict', 'audience', 'visibility', 'normalized_name', 'wrong_names'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/open-data-' . uniqid());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_no_table_publishes_a_private_column_and_each_query_runs(): void
    {
        foreach ((new Tables)->all() as $table) {
            $names = array_column($table['columns'], 0);
            $this->assertSame([], array_values(array_intersect($names, self::PRIVATE)), "{$table['name']} publishes a private column");
            $this->assertSame(count($names), count(array_unique($names)), "{$table['name']} repeats a column");
            ($table['query'])()->limit(1)->get();
        }
        $items = collect((new Tables)->all())->firstWhere('name', 'source_items');
        $this->assertNotContains('text', array_column($items['columns'], 0));
    }

    public function test_it_writes_every_format_with_only_what_a_guest_may_see(): void
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمون داده', 'city' => 'قم', 'slug' => 'od-' . uniqid()]);
        $person = Person::create(['name' => 'کاتب آزمون', 'normalized_name' => 'کاتب آزمون', 'slug' => 'od-' . uniqid(), 'name_ar' => 'كاتب', 'name_ar_source' => 'model']);
        $work = Work::create(['primary_title' => 'اثر آزمون داده', 'clean_title' => 'اثر آزمون داده', 'slug' => 'od-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'library' => $library->name, 'city' => 'قم', 'shelfmark' => '77',
            'scribe_id' => $person->id, 'metadata' => ['ownership_and_seals' => ['تملک: آزمون'], 'vhmml' => ['record' => 600816, 'url' => 'https://w3id.org/vhmml/readingRoom/view/600816']]]);

        $open = Source::create(['code' => 'od-open-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرست آزمون', 'library_id' => $library->id]);
        $compiled = Source::create(['code' => 'od-fallback-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرستگان آزمون', 'visibility' => SourceVisibility::FALLBACK]);
        $hidden = Source::create(['code' => 'od-hidden-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرست پنهان', 'visibility' => SourceVisibility::HIDDEN]);
        $entry = fn (int $source, string $status, array $extra = []) => DB::table('source_entries')->insertGetId([
            'citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source, 'volume_number' => 1, 'page_start' => 12,
            'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_CATALOGUE, 'status' => $status, 'entry_text' => 'متن مدخل', 'reviewed_by' => null,
            'created_at' => now(), 'updated_at' => now()] + $extra);
        $kept = $entry($open->id, SourceEntry::STATUS_VERIFIED);
        $secondHand = $entry($compiled->id, SourceEntry::STATUS_UNVERIFIED);
        $rejected = $entry($open->id, SourceEntry::STATUS_REJECTED);
        $unseen = $entry($hidden->id, SourceEntry::STATUS_VERIFIED);

        DB::table('person_periods')->insert([
            ['person_id' => $person->id, 'kind' => 'residence', 'status' => 'approved', 'city' => 'قم', 'created_at' => now(), 'updated_at' => now()],
            ['person_id' => $person->id, 'kind' => 'residence', 'status' => 'proposed', 'city' => 'ری', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->artisan('data:open-export', ['target' => $this->dir, '--release' => '2026-12'])->assertSuccessful();

        foreach (['README.md', 'CITATION.cff', 'datapackage.json', 'manifest.json', 'fahares.sqlite', 'csv/manuscripts.csv', 'jsonl/manuscripts.jsonl', 'xlsx/manuscripts.xlsx'] as $file) {
            $this->assertFileExists("{$this->dir}/{$file}");
        }

        $entries = $this->jsonl('source_entries');
        // creating the work and the copy gave each its Fankha entry too (HasSourceEntries)
        $ids = array_column($entries, 'id');
        $this->assertContains($kept, $ids);
        $this->assertContains($secondHand, $ids);
        $this->assertNotContains($rejected, $ids, 'a rejected entry stays out');
        $this->assertNotContains($unseen, $ids, 'an entry of a hidden source stays out');
        $byId = array_column($entries, null, 'id');
        $this->assertFalse($byId[$kept]['secondhand']);
        $this->assertTrue($byId[$secondHand]['secondhand']);
        $this->assertSame('manuscript', $byId[$kept]['record_type']);
        $this->assertTrue($byId[$secondHand]['record_has_firsthand'], 'the copy has a first-hand entry with its text');
        $this->assertArrayNotHasKey('entry_text', $byId[$kept]);
        $this->assertNotContains($hidden->id, array_column($this->jsonl('sources'), 'id'));

        $this->assertSame(['قم'], array_column($this->jsonl('person_periods'), 'city'), 'only approved periods');

        [$m] = $this->jsonl('manuscripts');
        $this->assertSame("https://fahares.net/m/{$copy->id}", $m['url']);
        $this->assertSame(['تملک: آزمون'], $m['ownership_and_seals']);
        $this->assertSame(['vhmml', '600816'], [$m['record_origin'], $m['online_record_id']]);
        $this->assertSame('model', $this->jsonl('people')[0]['name_ar_source']);

        // the CSV starts with a byte order mark and its header is the package's schema
        $csv = file_get_contents("{$this->dir}/csv/manuscripts.csv");
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $package = json_decode(file_get_contents("{$this->dir}/datapackage.json"), true);
        $schema = collect($package['resources'])->firstWhere('name', 'manuscripts')['schema'];
        $this->assertSame(array_column($schema['fields'], 'name'), str_getcsv(strtok(substr($csv, 3), "\n"), ',', '"', ''));

        $pdo = new \PDO("sqlite:{$this->dir}/fahares.sqlite");
        $this->assertSame(count($entries), (int) $pdo->query('SELECT COUNT(*) FROM source_entries')->fetchColumn());

        $manifest = json_decode(file_get_contents("{$this->dir}/manifest.json"), true);
        $this->assertSame(count($entries), $manifest['rows']['source_entries']);
        $this->assertStringContainsString('2026-12', file_get_contents("{$this->dir}/CITATION.cff"));
    }

    /** The scribes come from manuscript_people (role scribe) with their certainty, not from the old manuscript_scribe (step 14.779). */
    public function test_the_scribes_table_reads_the_live_scribes_with_their_certainty(): void
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمون کاتبان', 'city' => 'قم', 'slug' => 'od-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمون کاتبان', 'clean_title' => 'اثر آزمون کاتبان', 'slug' => 'od-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'library' => $library->name, 'city' => 'قم', 'shelfmark' => '78']);
        $person = Person::create(['name' => 'کاتب آزمون دوم', 'normalized_name' => 'کاتب آزمون دوم', 'slug' => 'od-' . uniqid()]);
        $row = fn (array $values) => DB::table('manuscript_people')->insertGetId($values + ['manuscript_id' => $copy->id, 'created_at' => now(), 'updated_at' => now()]);
        $scribe = $row(['person_id' => $person->id, 'name' => 'کاتب آزمون دوم', 'role' => ManuscriptPerson::SCRIBE, 'position' => 0, 'certainty' => 'probable', 'hedge_raw' => 'ظاهراً']);
        $unlinked = $row(['name' => 'نام بی‌شخص', 'role' => ManuscriptPerson::SCRIBE, 'position' => 1, 'note' => 'یادداشت آزمون']);
        $owner = $row(['person_id' => $person->id, 'name' => 'مالک آزمون', 'role' => 'owner', 'position' => 0]);
        DB::table('manuscript_scribe')->insert(['manuscript_id' => $copy->id, 'name' => 'کاتب کهنه', 'position' => 0]);

        $table = collect((new Tables)->all())->firstWhere('name', 'manuscript_scribes');
        $this->assertSame(['manuscript_id', 'person_id', 'name', 'position', 'note', 'certainty', 'hedge_raw'], array_column($table['columns'], 0));
        $rows = ($table['query'])()->where('manuscript_id', $copy->id)->orderBy('position')->get()->keyBy('id');

        $this->assertSame([$scribe, $unlinked], $rows->keys()->all(), 'only the scribe rows of manuscript_people; the owner and the old table stay out');
        $this->assertNotContains($owner, $rows->keys()->all());
        $this->assertSame(['probable', 'ظاهراً'], [$rows[$scribe]->certainty, $rows[$scribe]->hedge_raw]);
        $this->assertSame([null, 'نام بی‌شخص', 'یادداشت آزمون'], [$rows[$unlinked]->person_id, $rows[$unlinked]->name, $rows[$unlinked]->note]);
    }

    /** The authors come from work_people (role author) with their certainty, not from the old work_author (step 14.779). */
    public function test_the_authors_table_reads_the_live_authors_with_their_certainty(): void
    {
        $work = Work::create(['primary_title' => 'اثر آزمون پدیدآوران', 'clean_title' => 'اثر آزمون پدیدآوران', 'slug' => 'od-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $person = Person::create(['name' => 'پدیدآور آزمون', 'normalized_name' => 'پدیدآور آزمون', 'slug' => 'od-' . uniqid()]);
        $row = fn (array $values) => DB::table('work_people')->insertGetId($values + ['work_id' => $work->id, 'created_at' => now(), 'updated_at' => now()]);
        $author = $row(['person_id' => $person->id, 'name' => 'پدیدآور آزمون', 'role' => WorkPerson::AUTHOR, 'position' => 0, 'certainty' => 'doubtful', 'hedge_raw' => 'منسوب']);
        $translator = $row(['person_id' => $person->id, 'name' => 'مترجم آزمون', 'role' => 'translator', 'position' => 0]);
        DB::table('work_author')->insert(['work_id' => $work->id, 'name' => 'پدیدآور کهنه', 'position' => 0]);

        $table = collect((new Tables)->all())->firstWhere('name', 'work_authors');
        $this->assertSame(['work_id', 'person_id', 'name', 'position', 'note', 'certainty', 'hedge_raw'], array_column($table['columns'], 0));
        $rows = ($table['query'])()->where('work_id', $work->id)->get()->keyBy('id');

        $this->assertSame([$author], $rows->keys()->all(), 'only the author rows of work_people; the translator and the old table stay out');
        $this->assertNotContains($translator, $rows->keys()->all());
        $this->assertSame(['doubtful', 'منسوب'], [$rows[$author]->certainty, $rows[$author]->hedge_raw]);
    }

    public function test_it_refuses_a_folder_that_is_not_empty(): void
    {
        File::ensureDirectoryExists($this->dir);
        file_put_contents("{$this->dir}/x", 'x');

        $this->artisan('data:open-export', ['target' => $this->dir])->assertFailed();
    }

    private function jsonl(string $table): array
    {
        return array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", file_get_contents("{$this->dir}/jsonl/{$table}.jsonl"))));
    }
}
