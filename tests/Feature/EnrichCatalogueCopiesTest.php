<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * catalogs:enrich-copies: the fields of a copy's vHMML or Fihrist record its import left out (backlog item 190, step
 * 14.655)
 */
class EnrichCatalogueCopiesTest extends TestCase
{
    private Library $library;

    private array $works = [];

    private array $manuscripts = [];

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::create(['name' => 'کتابخانۀ آزمایشی غنی‌سازی', 'city' => 'لکهنو', 'slug' => 'lib-enrich-' . uniqid()]);
        $this->file = tempnam(sys_get_temp_dir(), 'enrich') . '.gz';
    }

    protected function tearDown(): void
    {
        DB::table('manuscript_notes')->whereIn('manuscript_id', $this->manuscripts)->delete();
        DB::table('manuscripts')->whereIn('id', $this->manuscripts)->delete();
        DB::table('works')->whereIn('id', $this->works)->delete();
        $this->library->delete();
        @unlink($this->file);
        parent::tearDown();
    }

    private function copy(string $shelfmark, string $record, array $columns = []): int
    {
        $work = $this->works[] = \Tests\Support\InsertRecords::work([
            'primary_title' => 'اثر آزمایشی غنی‌سازی', 'clean_title' => 'اثر آزمایشی غنی‌سازی', 'slug' => 'test-enrich-' . uniqid(),
        ]);

        return $this->manuscripts[] = \Tests\Support\InsertRecords::copy($columns + [
            'work_id' => $work, 'library_id' => $this->library->id, 'shelfmark' => $shelfmark,
            'metadata' => json_encode(['vhmml' => ['record' => $record]]),
        ]);
    }

    private function line(string $shelfmark, string $record, array $notes, array $fields = []): array
    {
        return ['catalogue' => 'vhmml', 'library' => $this->library->slug, 'shelfmark' => $shelfmark, 'record' => $record,
            'notes' => $notes, 'fields' => $fields];
    }

    private function file(array $lines): void
    {
        file_put_contents($this->file, gzencode(implode("\n", array_map(fn ($l) => json_encode($l, JSON_UNESCAPED_UNICODE), $lines)) . "\n"));
    }

    private function enrich(array $options = [])
    {
        return $this->artisan('catalogs:enrich-copies', ['file' => [$this->file]] + $options);
    }

    public function test_notes_and_empty_columns_are_written_once_and_taken_back_by_undo()
    {
        $id = $this->copy('MS 106', '833307', ['copy_place' => null, 'paper' => 'کاغذ دولت‌آبادی']);
        $other = $this->copy('MS 107', '833308');
        $notes = [
            ['type' => 'ownership', 'text' => 'Former Owner: Naqvī, Muḥammad Taqī', 'lang' => 'en'],
            ['type' => 'decoration', 'text' => 'جدول تزیینی، سرلوح', 'lang' => 'fa'],
        ];
        $this->file([
            $this->line('MS 106', '833307', $notes, ['copy_place' => 'لکهنو، هند', 'paper' => 'پوست', 'has_catchwords' => true]),
            // the shelfmark is another record's on the site: left alone
            $this->line('MS 107', '999999', [['type' => 'seal', 'text' => 'مهر دارد', 'lang' => 'ota']]),
        ]);

        $this->enrich(['--dry-run' => true])->expectsOutputToContain('copies: 1')->assertExitCode(0);
        $this->assertSame(0, DB::table('manuscript_notes')->whereIn('manuscript_id', $this->manuscripts)->count());

        $this->enrich()->expectsOutputToContain('skipped: another record: 1')->assertExitCode(0);
        $copy = Manuscript::find($id);
        $this->assertSame(['ownership', 'decoration'], $copy->notes->pluck('type')->all());
        $this->assertSame(['en', 'fa'], $copy->notes->pluck('lang')->all());
        $this->assertSame(['catalogue', 'catalogue'], $copy->notes->pluck('typed_by')->all());
        $this->assertSame('لکهنو، هند', $copy->copy_place);
        // a column the copy has is not overwritten
        $this->assertSame('کاغذ دولت‌آبادی', $copy->paper);
        $this->assertTrue((bool) $copy->has_catchwords);
        $this->assertSame(['copy_place', 'has_catchwords'], $copy->metadata['enriched']['fields']);
        $this->assertSame(0, DB::table('manuscript_notes')->where('manuscript_id', $other)->count());

        $this->enrich()->expectsOutputToContain('unchanged: 1')->assertExitCode(0);
        $this->assertSame(2, DB::table('manuscript_notes')->where('manuscript_id', $id)->count());

        $this->enrich(['--undo' => true])->assertExitCode(0);
        $copy = Manuscript::find($id);
        $this->assertSame(0, $copy->notes->count());
        $this->assertNull($copy->copy_place);
        $this->assertFalse((bool) $copy->has_catchwords);
        $this->assertSame('کاغذ دولت‌آبادی', $copy->paper);
        $this->assertArrayNotHasKey('enriched', $copy->metadata);
    }

    public function test_an_editor_s_note_is_kept_and_changed_data_rewrites_only_the_command_s_notes()
    {
        $id = $this->copy('MS 5', '42');
        ManuscriptNote::create(['manuscript_id' => $id, 'position' => 1, 'type' => 'seal', 'text' => 'مهر بیضی', 'typed_by' => 'editor']);
        $this->file([$this->line('MS 5', '42', [['type' => 'defect', 'text' => 'Water damage', 'lang' => 'en']])]);
        $this->enrich()->assertExitCode(0);
        $this->file([$this->line('MS 5', '42', [['type' => 'defect', 'text' => 'Worming', 'lang' => 'en']])]);
        $this->enrich()->assertExitCode(0);

        $notes = Manuscript::find($id)->notes;
        $this->assertSame(['مهر بیضی', 'Worming'], $notes->pluck('text')->all());
        $this->assertSame([1, 2], $notes->pluck('position')->all());

        // a copy no line names now loses the command's notes
        $this->file([$this->line('MS 6', '43', [['type' => 'defect', 'text' => 'Worming', 'lang' => 'en']])]);
        $this->enrich(['--take-back' => true])->expectsOutputToContain('taken back: 1 copies the files do not name, with 1 notes and 0 fields')->assertExitCode(0);
        $this->assertSame(['مهر بیضی'], Manuscript::find($id)->notes->pluck('text')->all());
    }

    public function test_a_note_in_english_is_marked_left_to_right_on_the_copy_s_page()
    {
        $id = $this->copy('MS 9', '77');
        $this->file([$this->line('MS 9', '77', [
            ['type' => 'ownership', 'text' => 'Former Owner: Hammer-Purgstall, 1774-1856', 'lang' => 'en'],
            ['type' => 'seal', 'text' => 'مهر دارد', 'lang' => 'fa'],
        ], ['images' => 'https://w3id.org/vhmml/readingRoom/view/77'])]);
        $this->enrich()->expectsOutputToContain('images: 1')->assertExitCode(0);

        $page = $this->followingRedirects()->get('/fa/manuscripts/' . $id)->assertOk()->getContent();
        // its own digits, not the page's
        $this->assertStringContainsString('<span class="text-ink whitespace-pre-line" lang="en" dir="ltr">Former Owner: Hammer-Purgstall, 1774-1856', $page);
        $this->assertStringContainsString('<span class="text-ink whitespace-pre-line">مهر دارد', $page);
        // where its images are seen
        $this->assertMatchesRegularExpression('#<a href="https://w3id.org/vhmml/readingRoom/view/77"[^>]*data-online-images#', $page);

        $this->enrich(['--undo' => true])->assertExitCode(0);
        $this->assertArrayNotHasKey('images', Manuscript::find($id)->metadata['vhmml']);
        $this->assertStringNotContainsString('data-online-images', $this->followingRedirects()->get('/fa/manuscripts/' . $id)->getContent());
    }

    public function test_a_web_address_and_a_printed_page_the_site_holds_are_links()
    {
        // step 14.661: «الذریعه 13/339» as Mumtaz al-Ulama's records write it; a volume the site has no text of is not linked
        $source = \App\Models\Source::firstOrCreate(['code' => 'dharia'], ['kind' => \App\Models\Source::KIND_BIBLIOGRAPHY,
            'rank' => \App\Models\Source::KIND_RANKS[\App\Models\Source::KIND_BIBLIOGRAPHY], 'title' => 'الذریعة الی تصانیف الشیعة']);
        $made = ! \App\Models\SourceVolume::where('source_id', $source->id)->where('volume_number', 13)->exists();
        $volume = \App\Models\SourceVolume::firstOrCreate(['source_id' => $source->id, 'volume_number' => 13],
            ['title' => 'الذریعة ۱۳', 'page_first' => 1, 'page_last' => 398]);
        $page = \App\Models\SourcePage::firstOrCreate(['source_volume_id' => $volume->id, 'page' => 339], ['text' => 'متن آزمایشی']);
        \App\Support\CatalogueNoteText::forget();

        try {
            $id = $this->copy('MS 12', '91');
            $this->file([$this->line('MS 12', '91', [
                ['type' => 'cataloguer', 'text' => 'الذریعه 13/339', 'lang' => 'fa'],
                ['type' => 'cataloguer', 'text' => 'الذریعه 13/9999', 'lang' => 'fa'],
                ['type' => 'cataloguer', 'text' => 'Bibliography: ÖNB Katalog: http://data.onb.ac.at/rec/AC1 <b>', 'lang' => 'en'],
            ])]);
            $this->enrich()->assertExitCode(0);

            $html = $this->followingRedirects()->get('/fa/manuscripts/' . $id)->assertOk()->getContent();
            $this->assertStringContainsString('<a href="' . route('source-pages.show', ['dharia', 13, 339]) . '" class="text-cinnabar hover:underline">الذریعه ۱۳/۳۳۹</a>', $html);
            $this->assertStringContainsString('<span class="text-ink whitespace-pre-line">الذریعه ۱۳/۹۹۹۹', $html);
            $this->assertStringContainsString('Bibliography: ÖNB Katalog: <a href="http://data.onb.ac.at/rec/AC1" target="_blank" rel="noopener nofollow"', $html);
            $this->assertStringContainsString('</a> &lt;b&gt;', $html);
        } finally {
            if ($made) {
                $page->delete();
                $volume->delete();
            }
            \App\Support\CatalogueNoteText::forget();
        }
    }

    public function test_the_binding_fills_only_an_empty_column()
    {
        // step 14.662: a word read from the catalogue's description of the binding; a catalogue's own binding stays
        $empty = $this->copy('MS 21', '101');
        $kept = $this->copy('MS 22', '102', ['binding' => 'تیماج مشکی']);
        $this->file([
            $this->line('MS 21', '101', [['type' => 'codicology', 'text' => 'Binding: Red leather binding.', 'lang' => 'en']], ['binding' => 'چرم قرمز']),
            $this->line('MS 22', '102', [['type' => 'codicology', 'text' => 'Binding: Brown leather.', 'lang' => 'en']], ['binding' => 'چرم قهوه‌ای']),
        ]);
        $this->enrich()->expectsOutputToContain('binding: 1')->assertExitCode(0);
        $this->assertSame('چرم قرمز', Manuscript::find($empty)->binding);
        $this->assertSame('تیماج مشکی', Manuscript::find($kept)->binding);

        $this->enrich(['--undo' => true])->assertExitCode(0);
        $this->assertNull(Manuscript::find($empty)->binding);
        $this->assertSame('تیماج مشکی', Manuscript::find($kept)->binding);
    }

    public function test_a_wrong_line_stops_the_run_before_any_write()
    {
        $id = $this->copy('MS 1', '1');
        $this->file([
            $this->line('MS 1', '1', [['type' => 'seal', 'text' => 'مهر دارد', 'lang' => 'fa']]),
            $this->line('MS 1', '1', [['type' => 'stamp', 'text' => 'x', 'lang' => 'en']]),
        ]);
        $this->enrich()->assertExitCode(1);
        $this->assertSame(0, DB::table('manuscript_notes')->where('manuscript_id', $id)->count());
    }

    public function test_a_run_with_one_of_a_catalogue_s_files_stops_before_taking_back_the_others()
    {
        // step 14.913: Princeton's Arabic file alone took back the notes of its Persian texts
        $first = $this->copy('MS 31', '201');
        $second = $this->copy('MS 32', '202');
        $one = $this->line('MS 31', '201', [['type' => 'seal', 'text' => 'Oval seal', 'lang' => 'en']], ['binding' => 'چرم قرمز', 'images' => 'https://example.org/201']);
        $two = $this->line('MS 32', '202', [['type' => 'defect', 'text' => 'Worming', 'lang' => 'en']], ['has_catchwords' => true]);
        $state = fn () => [DB::table('manuscripts')->whereIn('id', [$first, $second])->orderBy('id')->get()->toArray(),
            DB::table('manuscript_notes')->whereIn('manuscript_id', [$first, $second])->orderBy('id')->get()->toArray()];
        $this->file([$one]);
        $this->enrich()->assertExitCode(0);
        $before = $state();

        // the other file alone: refused, and not even its own copy is written
        $other = tempnam(sys_get_temp_dir(), 'enrich') . '.gz';
        file_put_contents($other, gzencode(json_encode($two, JSON_UNESCAPED_UNICODE) . "\n"));
        try {
            $says = '1 copies the files do not name, with 1 notes and 2 fields (binding 1, images 1)';
            foreach ([[], ['--dry-run' => true]] as $options) {
                $this->artisan('catalogs:enrich-copies', ['file' => [$other]] + $options)
                    ->expectsOutputToContain('would be taken back: ' . $says)->assertExitCode(1);
                $this->assertEquals($before, $state());
            }

            // both files together: as ever
            $both = ['file' => [$this->file, $other]];
            $this->artisan('catalogs:enrich-copies', $both)->doesntExpectOutputToContain('taken back')->assertExitCode(0);
            $this->assertSame('چرم قرمز', Manuscript::find($first)->binding);
            $this->assertTrue((bool) Manuscript::find($second)->has_catchwords);
            $this->artisan('catalogs:enrich-copies', $both)->expectsOutputToContain('unchanged: 2')->assertExitCode(0);

            // undo of one file leaves the copies of the other
            $this->artisan('catalogs:enrich-copies', ['file' => [$other], '--undo' => true])->expectsOutputToContain('left alone: ' . $says)->assertExitCode(0);
            $this->assertSame(0, Manuscript::find($second)->notes->count());
            $this->assertSame(['Oval seal'], Manuscript::find($first)->notes->pluck('text')->all());

            // the option says it is meant; its dry run writes nothing
            $before = $state();
            $this->artisan('catalogs:enrich-copies', ['file' => [$other], '--take-back' => true, '--dry-run' => true])
                ->expectsOutputToContain('taken back: ' . $says)->assertExitCode(0);
            $this->assertEquals($before, $state());
            $this->artisan('catalogs:enrich-copies', ['file' => [$other], '--take-back' => true])->assertExitCode(0);
            $copy = Manuscript::find($first);
            $this->assertSame(0, $copy->notes->count());
            $this->assertNull($copy->binding);
            $this->assertArrayNotHasKey('images', $copy->metadata['vhmml']);
            $this->assertTrue((bool) Manuscript::find($second)->has_catchwords);
        } finally {
            @unlink($other);
        }
    }
}
