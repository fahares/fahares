<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Models\Work;
use App\Sources\CitationForms;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The corpus's table of the names Fankha writes for the sources of the works' bibliographies (step 14.494, backlog
 * item 42): sources:import-bibliography-names registers a source of the table the site lacks (دنا) with Fankha's names
 * for it, adds a table's new names to a source the site reads (حاجی خلیفه for کشف الظنون), and the works' entries are
 * read again with them.
 */
class ImportBibliographyNamesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CitationForms::forget();
        \App\Sources\SourceEntrySync::ensureCatalogSource((int) DB::table('catalogs')->where('code', 'fankha')->value('id'));
        foreach (['dharia' => ['الذریعة الی تصانیف الشیعة', 26], 'kashf' => ['کشف الظنون', 2]] as $code => [$title, $volumes]) {
            $source = Source::create(['code' => $code, 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => $title, 'volumes_count' => $volumes]);
            for ($n = 1; $n <= $volumes; $n++) {
                DB::table('source_volumes')->insert(['source_id' => $source->id, 'volume_number' => $n, 'title' => "{$title} - جلد {$n}", 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->artisan('sources:import-citation-forms')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        CitationForms::forget();
        parent::tearDown();
    }

    private function entry(Work $work, int $index): object
    {
        return DB::table('source_entries')->where('legacy_type', 'work_bibliography')->where('legacy_id', $work->id)->where('legacy_index', $index)->first();
    }

    public function test_a_new_source_and_a_new_name_of_a_registered_one_are_read()
    {
        $work = Work::create(['primary_title' => 'اثر آزمون', 'clean_title' => 'اثر آزمون', 'slug' => 'bib-names-' . uniqid(), 'volume_number' => 1,
            'page_start' => 1, 'bibliography' => ['دنا 712/6 (3 نسخه)', 'حاجی خلیفه 1882/2', 'الذریعة 243/6', 'دنا 1102/1، الذریعة 90/25']]);
        $this->assertNull($this->entry($work, 0)->source_id);
        $this->assertNull($this->entry($work, 1)->source_id);

        $this->artisan('sources:import-bibliography-names', ['--only' => 'dena,kashf', '--dry-run' => true])->assertSuccessful();
        $this->assertNull(Source::where('code', 'dena')->first(), 'a dry run saves nothing');
        $this->assertSame(2, SourceCitationForm::count());

        $this->artisan('sources:import-bibliography-names', ['--only' => 'dena,kashf', '--now' => true])->assertSuccessful();
        $dena = Source::where('code', 'dena')->firstOrFail();
        $this->assertSame(Source::KIND_UNION_CATALOGUE, $dena->kind);
        $this->assertSame('مصطفی درایتی', $dena->compiler);
        $this->assertSame(12, $dena->volumes_count);
        $this->assertSame(12, DB::table('source_volumes')->where('source_id', $dena->id)->count());
        $this->assertTrue($dena->metadata['bibliography_table']['edition_known'], 'the table gives Dena\'s printing');

        $form = SourceCitationForm::where('cited_source_id', $dena->id)->firstOrFail();
        $this->assertSame(Source::where('code', 'fankha')->value('id'), $form->citing_source_id, 'a new source\'s names are Fankha\'s');
        $this->assertSame(['دنا'], $form->names);

        $kashf = SourceCitationForm::where('cited_source_id', Source::where('code', 'kashf')->value('id'))->firstOrFail();
        $this->assertNull($kashf->citing_source_id);
        $this->assertNotNull($kashf->regex, 'the pattern stays');
        $this->assertContains('حاجی خلیفه', $kashf->names);
        $this->assertContains('چلبی', $kashf->names);

        $first = $this->entry($work, 0);
        $this->assertSame([$dena->id, 6, 712], [(int) $first->source_id, (int) $first->volume_number, (int) $first->page_start]);
        $this->assertSame(Source::where('code', 'kashf')->value('id'), (int) $this->entry($work, 1)->source_id);
        $this->assertSame(Source::where('code', 'dharia')->value('id'), (int) $this->entry($work, 2)->source_id, 'what was read stays');
        // two sources joined by a comma: the first is the entry's, both are its places
        $both = $this->entry($work, 3);
        $this->assertSame($dena->id, (int) $both->source_id);
        $this->assertSame(['dena', 'dharia'], collect(json_decode($both->locations, true))->map(fn ($l) => Source::find($l['source_id'])->code)->all());

        $this->assertSame(1, AuditLog::where('auditable_type', Source::class)->where('action', 'create')->count());
        $this->assertSame(2, AuditLog::where('auditable_type', SourceCitationForm::class)->where('new_values->command', 'sources:import-bibliography-names')->count());

        // run again, it changes nothing
        $logs = AuditLog::count();
        $this->artisan('sources:import-bibliography-names', ['--only' => 'dena,kashf', '--now' => true])->assertSuccessful()
            ->expectsOutputToContain('Made 0 sources and 0 forms');
        $this->assertSame($logs, AuditLog::count());
    }

    public function test_a_source_like_a_registered_one_is_left()
    {
        Source::create(['code' => 'sokhanvaran-old', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'فرهنگ سخنوران', 'volumes_count' => 1]);
        $this->artisan('sources:import-bibliography-names', ['--only' => 'sokhanvaran', '--now' => true])->assertSuccessful()
            ->expectsOutputToContain('is like #');
        $this->assertNull(Source::where('code', 'sokhanvaran')->first());
    }

    public function test_the_table_names_only_sources_it_lists()
    {
        $keys = array_column(\App\Console\Commands\ImportBibliographyNamesCommand::read(base_path('database/data/bibliography_sources.tsv')), 'key');
        foreach (\App\Console\Commands\ImportBibliographyNamesCommand::read(base_path('database/data/bibliography_names.tsv')) as $row) {
            $this->assertContains($row['key'], $keys, $row['name']);
        }
        $this->assertSame(count($keys), count(array_unique($keys)));
        // every registered source of config/bibliography.php is in the table
        foreach (array_keys(config('bibliography.sources')) as $code) {
            $this->assertContains($code, $keys, $code);
        }
    }

    public function test_a_form_reads_its_names_beside_its_regex()
    {
        $this->assertSame('کشف الظنون', CitationForms::pattern('کشف الظنون', []));
        $this->assertSame('(?:کشف الظنون|حاجی\s?[،,]?\s?خلیفه|چلبی)', CitationForms::pattern('کشف الظنون', ['چلبی', 'حاجی خلیفه']));
        $this->assertSame('(?:دنا)', CitationForms::pattern(null, ['دنا']));
        // «و» may be gone, as BibliographyLinks::sourceAfter reads the name
        $this->assertMatchesRegularExpression('/^' . CitationForms::pattern(null, ['الحدیث النبوی و علومه']) . '$/u', 'الحدیث النبوی علومه');
    }
}
