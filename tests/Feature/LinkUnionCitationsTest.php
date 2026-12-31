<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Support\RecordSources;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** catalogs:link-union-citations (step 14.936): the copies of a union catalogue at the pages of the catalogues it cites. */
class LinkUnionCitationsTest extends TestCase
{
    private string $u;

    private string $file;

    private Source $union;

    private Source $catalogue;

    private SourceVolume $volume;

    /** @var array<string, Manuscript> */
    private array $copies;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $this->u = uniqid();
        $this->file = storage_path("framework/testing/luc-{$this->u}.tsv.gz");
        $this->union = Source::create(['code' => "luc-union-{$this->u}", 'kind' => Source::KIND_UNION_CATALOGUE, 'title' => 'معجم آزمون', 'rank' => 90, 'visibility' => 'fallback']);
        $this->catalogue = Source::create(['code' => "luc-cat-{$this->u}", 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرس الأوقاف', 'rank' => 10]);
        $this->volume = SourceVolume::create(['source_id' => $this->catalogue->id, 'volume_number' => 2, 'title' => 'فهرس الأوقاف - جلد 2',
            'facsimile_code' => "luc-{$this->u}", 'page_first' => 1, 'page_last' => 300, 'edition_label' => 'چاپ دوم']);
        $library = Library::create(['slug' => "luc-{$this->u}", 'name' => 'الأوقاف', 'city' => 'موصل', 'country' => 'عراق']);
        $work = Work::create(['primary_title' => 'اللمعة', 'clean_title' => 'اللمعة', 'slug' => "luc-{$this->u}"]);
        foreach (['3.1', '3.2', '3.3'] as $key) {
            $this->copies[$key] = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'library' => 'الأوقاف', 'city' => 'موصل', 'shelfmark' => $key,
                'metadata' => ['union' => ['source' => $this->union->code, 'key' => $key]]]);
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $this->copies[$key]->id, 'source_id' => $this->union->id, 'volume_number' => 3,
                'page_start' => 9, 'entry_number' => (int) substr($key, 2), 'copy_text' => "3.x\n[ف: 2-40]", 'text_status' => 'auto', 'origin' => 'catalogue', 'status' => 'verified']);
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function run_(array $rows, array $options = [], int $expected = 0): string
    {
        $lines = array_map(fn ($r) => implode("\t", [$r[0], $r[3] ?? $this->catalogue->code, $r[1], $r[2], "[ف: {$r[1]}-{$r[2]}]"]), $rows);
        file_put_contents($this->file, gzencode(implode("\n", ["key\tsource\tvolume\tpage\traw", ...$lines]) . "\n"));
        $code = Artisan::call('catalogs:link-union-citations', ['--data' => $this->file, '--union' => $this->union->code] + $options);
        $output = Artisan::output();
        $this->assertSame($expected, $code, $output);

        return $output;
    }

    private function links(string $key)
    {
        return SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $this->copies[$key]->id)->where('source_id', $this->catalogue->id)->get();
    }

    public function test_a_copy_takes_the_page_it_is_cited_at_and_stands_on_it(): void
    {
        $this->assertStringContainsString('1 written, 0 there already, 1 copy not found (dry run)', $this->run_([['3.1', 2, 40], ['3.99', 2, 41]], ['--dry-run' => true]));
        $this->assertCount(0, $this->links('3.1'));
        $this->run_([['3.1', 2, 40], ['3.99', 2, 41]]);

        $entry = $this->links('3.1')->sole();
        $this->assertSame(['union_citation', 'unverified', 'entry', 40, $this->volume->id, '[ف: 2-40]'],
            [$entry->origin, $entry->status, $entry->role, $entry->page_start, $entry->source_volume_id, $entry->citation_text]);
        $this->assertSame(40, $entry->viewer()['page']);
        $this->assertSame('فهرس الأوقاف - جلد ۲، ج ۲، ص ۴۰', $entry->cardLabel());
        // a printed citation is no machine match: it waits for no reviewer
        $this->assertSame(0, SourceEntry::awaitingReview()->whereKey($entry->id)->count());
        // the copy is now seen first-hand, so the union catalogue is only a fallback; the other copy still needs it
        $sources = fn (string $key) => new RecordSources($this->copies[$key]->sourceEntries()->with(['source.library', 'sourceVolume', 'sourceItem'])->get());
        $this->assertTrue($sources('3.1')->seesFirstHand());
        $this->assertFalse($sources('3.2')->seesFirstHand());
        $this->assertSame($this->catalogue->id, $sources('3.1')->cards()->first()->source_id);
    }

    public function test_it_adds_nothing_the_second_time_nor_where_a_place_was_rejected(): void
    {
        SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $this->copies['3.2']->id, 'source_id' => $this->catalogue->id, 'source_volume_id' => $this->volume->id,
            'volume_number' => 2, 'page_start' => 41, 'origin' => 'match', 'status' => 'rejected']);
        $rows = [['3.1', 2, 40], ['3.2', 2, 41]];
        $this->assertStringContainsString('1 written, 1 there already', $this->run_($rows));
        $this->assertStringContainsString('0 written, 2 there already', $this->run_($rows));
    }

    public function test_a_copy_merged_into_another_is_found_by_its_entry(): void
    {
        SourceEntry::where('citable_id', $this->copies['3.3']->id)->where('citable_type', Manuscript::class)->update(['citable_id' => $this->copies['3.2']->id]);
        $this->copies['3.3']->delete();
        $this->run_([['3.3', 2, 50]]);
        $this->assertSame(50, $this->links('3.2')->sole()->page_start);
    }

    public function test_an_unknown_volume_stops_the_run(): void
    {
        $this->assertStringContainsString("{$this->catalogue->code}/7", $this->run_([['3.1', 2, 40], ['3.2', 7, 3]], [], 1));
        $this->assertCount(0, $this->links('3.1'));
    }

    public function test_undo_leaves_what_a_reviewer_settled(): void
    {
        $rows = [['3.1', 2, 40], ['3.2', 2, 41]];
        $this->run_($rows);
        $user = \App\Models\User::factory()->create();
        $this->links('3.2')->sole()->update(['reviewed_by' => $user->id, 'status' => 'verified']);
        $this->assertStringContainsString('1 removed', $this->run_($rows, ['--undo' => true]));
        $this->assertCount(0, $this->links('3.1'));
        $this->assertCount(1, $this->links('3.2'));
    }
}
