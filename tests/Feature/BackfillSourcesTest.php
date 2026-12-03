<?php

namespace Tests\Feature;

use App\Console\Commands\BackfillSourcesCommand as Backfill;
use App\Models\Catalog;
use App\Models\CatalogVolume;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BackfillSourcesTest extends TestCase
{
    protected Library $library;

    protected CatalogVolume $cited;

    protected CatalogVolume $edition;

    protected Work $work;

    protected Manuscript $manuscript;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::create(['name' => 'مسجد اعظم', 'city' => 'قم', 'slug' => 'masjid-azam-' . uniqid()]);
        $fankha = Catalog::where('code', 'fankha')->first();
        $this->cited = CatalogVolume::create(['title' => 'فهرست نسخ خطی کتابخانه مسجد اعظم قم - جلد دوم', 'volume_number' => 2, 'library_id' => $this->library->id, 'catalog_id' => $fankha->id]);
        CatalogVolume::create(['title' => 'فهرست نسخ خطی کتابخانه مسجد اعظم قم - جلد اول', 'volume_number' => 1, 'library_id' => $this->library->id, 'catalog_id' => $fankha->id]);
        $this->edition = CatalogVolume::create([
            'title' => 'فهرست نسخه‌های خطی کتابخانه مسجد اعظم قم - جلد دوم', 'volume_number' => 2, 'library_id' => $this->library->id,
            'edition_of_id' => $this->cited->id, 'edition_label' => '۱۳۸۸، به کوشش رضا استادی',
            'facsimile_code' => 'masjid-azam-ostadi', 'page_first' => 1, 'page_last' => 827, 'source_url' => 'https://scan.example/1',
        ]);
        $this->work = Work::create([
            'catalog_id' => $fankha->id, 'primary_title' => 'دیوان قدسی', 'clean_title' => 'دیوان قدسی', 'slug' => 'work-src-' . uniqid(),
            'volume_number' => 15, 'page_start' => 120, 'page_end' => 121, 'raw_text' => "● دیوان قدسی\nشعر فارسی",
            'bibliography' => ['الذریعة 101/25 و 107/8', 'فهرستگان ناشناخته 2/207'],
        ]);
        $this->manuscript = Manuscript::create([
            'work_id' => $this->work->id, 'catalog_id' => $fankha->id, 'library_id' => $this->library->id, 'shelfmark' => '1939',
            'catalog_volume_id' => $this->cited->id, 'volume_number' => 15, 'page_start' => 121, 'sequence_number' => 1,
            'raw_text' => 'قم؛ مسجد اعظم؛ شماره نسخه: 1939 [ف: 2-414]',
        ]);
    }

    protected function backfill(array $options = []): void
    {
        $this->artisan('sources:backfill', $options)->assertSuccessful();
    }

    public function test_a_run_forgets_the_shelf_so_a_new_source_shows_in_the_sources_page_at_once()
    {
        \Illuminate\Support\Facades\Cache::put('sources:shelf', ['stale' => true], now()->addDay());
        $this->backfill(['--only' => ['registry'], '--dry-run' => true]);
        $this->assertSame(['stale' => true], \Illuminate\Support\Facades\Cache::get('sources:shelf'), 'a dry run changes nothing');

        $this->backfill(['--only' => ['registry']]);
        $this->assertNull(\Illuminate\Support\Facades\Cache::get('sources:shelf'));
    }

    public function test_catalogs_and_their_volumes_keep_their_ids()
    {
        $this->backfill(['--only' => ['registry']]);

        $fankha = Source::find(Catalog::where('code', 'fankha')->value('id'));
        $this->assertSame('fankha', $fankha->code);
        $this->assertSame(Source::KIND_UNION_CATALOGUE, $fankha->kind);
        $this->assertSame(34, $fankha->volumes()->count());
        $this->assertSame('fankha', $fankha->volumes()->where('volume_number', 15)->value('facsimile_code'));

        $cited = SourceVolume::find($this->cited->id);
        $this->assertSame($this->cited->title, $cited->title);
        $this->assertSame('فهرست نسخ خطی کتابخانه مسجد اعظم قم', $cited->source->title);
        $this->assertSame(Source::KIND_LIBRARY_CATALOGUE, $cited->source->kind);
        $this->assertSame(2, $cited->source->volumes()->count(), 'both volumes of the cited catalogue are one source');

        $edition = SourceVolume::find($this->edition->id);
        $this->assertSame('masjid-azam-ostadi', $edition->source->code);
        $this->assertTrue($edition->editionOf->is($cited));
        $this->assertTrue($edition->source->editionOf->is($cited->source));
        $this->assertSame('https://scan.example/1', $edition->source_url);

        $dharia = Source::where('code', 'dharia')->first();
        $this->assertSame(Source::KIND_BIBLIOGRAPHY, $dharia->kind);
        $this->assertSame(26, $dharia->volumes()->count());
        $this->assertSame(Source::KIND_BIOGRAPHICAL, Source::where('code', 'zirikli')->value('kind'));
        $this->assertSame('ستون', Source::where('code', 'kashf')->value('unit'));
        $this->assertLessThan($fankha->rank, $cited->source->rank, 'Fankha comes after the catalogues it was compiled from');
        $this->assertLessThan($fankha->rank, $dharia->rank);
    }

    public function test_a_catalogue_source_made_under_another_library_is_found_by_its_group()
    {
        $this->backfill(['--only' => ['registry']]);
        $source = SourceVolume::find($this->cited->id)->source;
        // its code was made when the volumes were another library's (step 13.110)
        $source->update(['code' => 'catalogue-madeelsewhere']);
        $count = Source::count();

        $this->backfill(['--only' => ['registry']]);

        $this->assertSame($count, Source::count());
        $this->assertSame($source->id, SourceVolume::find($this->cited->id)->source_id);
        $this->assertSame('catalogue-madeelsewhere', $source->fresh()->code, 'its address stays');
    }

    public function test_volumes_of_a_source_made_from_the_bibliography_table_stay_in_it()
    {
        // sources:import-bibliography-names made Rieu's catalogue and its volumes, no library's (step 14.494)
        $rieu = Source::create(['code' => 'rieu-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => Source::KIND_RANKS[Source::KIND_LIBRARY_CATALOGUE],
            'title' => 'Catalogue of the Persian Manuscripts in the British Museum', 'metadata' => ['made_by' => 'sources:import-bibliography-names']]);
        $volumes = collect([1, 2])->map(fn ($n) => CatalogVolume::create(['title' => "Catalogue of the Persian Manuscripts in the British Museum - جلد {$n}",
            'volume_number' => $n, 'catalog_id' => Catalog::where('code', 'fankha')->value('id')]));
        $this->backfill(['--only' => ['registry']]);
        SourceVolume::whereIn('id', $volumes->pluck('id'))->update(['source_id' => $rieu->id]);
        $count = Source::count();

        $this->backfill(['--only' => ['registry']]);

        $this->assertSame($count, Source::count(), 'no second source for its volumes (step 14.519)');
        $this->assertSame([$rieu->id, $rieu->id], SourceVolume::whereIn('id', $volumes->pluck('id'))->pluck('source_id')->all());
        $this->assertSame('sources:import-bibliography-names', $rieu->fresh()->metadata['made_by'], 'it keeps its own metadata');
    }

    public function test_a_reference_work_volume_with_no_last_page_gets_no_folder()
    {
        // the Iraqi Academy: vols. 1-3 scanned, vol. 4 not in hand (step 14.519)
        config(['bibliography.sources.majma-test' => ['label' => 'مجمع آزمون', 'pattern' => 'مجمع آزمون', 'volumes' => 2,
            'kind' => Source::KIND_LIBRARY_CATALOGUE, 'viewer' => ['catalog' => 'majma-test', 'name' => 'مجمع آزمون', 'last_pages' => [1 => 312]]]]);
        $source = Source::create(['code' => 'majma-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => Source::KIND_RANKS[Source::KIND_LIBRARY_CATALOGUE],
            'title' => 'مجمع آزمون']);
        SourceVolume::create(['source_id' => $source->id, 'volume_number' => 2]);

        $this->backfill(['--only' => ['registry']]);

        $volumes = SourceVolume::where('source_id', $source->id)->orderBy('volume_number')->get();
        $this->assertSame([['majma-test', 1, 312], [null, null, null]],
            $volumes->map(fn ($v) => [$v->facsimile_code, $v->page_first, $v->page_last])->all());
    }

    public function test_a_catalogue_whose_volumes_moved_to_another_library_keeps_its_source()
    {
        $this->backfill(['--only' => ['registry']]);
        $source = SourceVolume::find($this->cited->id)->source;
        $count = Source::count();
        // the library was merged into another (Borujerdi, 337 into 37): its group key and code are new
        $other = Library::create(['name' => 'مسجد اعظم (ادغام‌شده)', 'city' => 'قم', 'slug' => 'masjid-azam-b-' . uniqid()]);
        CatalogVolume::where('library_id', $this->library->id)->whereNull('edition_of_id')->update(['library_id' => $other->id]);

        $this->backfill(['--only' => ['registry']]);

        $this->assertSame($count, Source::count());
        $this->assertSame($source->id, SourceVolume::find($this->cited->id)->source_id);
        $this->assertSame($other->id, $source->fresh()->library_id);
    }

    public function test_fankha_entries_carry_their_text_and_the_place_it_was_taken_from()
    {
        $this->backfill();

        $entry = SourceEntry::where('citable_type', Work::class)->where('citable_id', $this->work->id)->where('origin', SourceEntry::ORIGIN_FANKHA)->sole();
        $this->assertTrue($entry->is_primary);
        $this->assertSame(1, $entry->source_id);
        $this->assertSame(15, $entry->sourceVolume->volume_number);
        $this->assertSame([15, 120, 121], [$entry->volume_number, $entry->page_start, $entry->page_end]);
        $this->assertSame("● دیوان قدسی\nشعر فارسی", $entry->entry_text);
        $this->assertSame([15, 120, SourceEntry::TEXT_AUTO], [$entry->text_volume_number, $entry->text_page, $entry->text_status]);
        $this->assertFalse($entry->textIsOutOfPlace());

        $copy = SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $this->manuscript->id)->where('origin', SourceEntry::ORIGIN_FANKHA)->sole();
        $this->assertSame('قم؛ مسجد اعظم؛ شماره نسخه: 1939 [ف: 2-414]', $copy->copy_text, "a manuscript's Fankha text is its own line");
        $this->assertNull($copy->entry_text);

        $copy->update(['page_start' => 122]);
        $this->assertTrue($copy->fresh()->textIsOutOfPlace());
    }

    public function test_fankha_citations_come_from_the_copy_and_catalogue_matches_stay()
    {
        // a match copied from a manuscript_catalog_references row before step 13.3: that table is gone (step 14.382)
        // and the entry is the match's only record, so a run leaves it as it is
        $match = SourceEntry::create([
            'citable_type' => Manuscript::class, 'citable_id' => $this->manuscript->id, 'source_id' => SourceVolume::find($this->edition->id)->source_id,
            'source_volume_id' => $this->edition->id, 'volume_number' => 2, 'page_start' => 414, 'shelfmark_page' => 415, 'entry_number' => 606,
            'origin' => SourceEntry::ORIGIN_MATCH, 'match_method' => 'shelfmark_title', 'confidence' => 90, 'entry_text' => 'دیوان قدسی، شعر',
            'copy_text' => 'ش 1939، 162 برگ', 'text_volume_number' => 2, 'text_page' => 414, 'text_status' => SourceEntry::TEXT_AUTO,
            'legacy_type' => 'catalog_reference', 'legacy_id' => 991,
        ]);
        $computer = Manuscript::create(['work_id' => $this->work->id, 'shelfmark' => '7', 'volume_number' => 15, 'page_start' => 121, 'sequence_number' => 2, 'raw_text' => 'قم؛ مسجد اعظم؛ شماره نسخه: 7 [رایانه]']);
        // the entry holds a reading the run corrects: it is read from the copy's text again, and only once
        DB::table('source_entries')->where('legacy_type', 'fankha_citation')->where('legacy_id', $this->manuscript->id)->update(['citation_text' => null, 'volume_number' => null, 'page_start' => null]);

        $this->backfill();

        $cited = SourceEntry::where('legacy_type', 'fankha_citation')->where('legacy_id', $this->manuscript->id)->sole();
        $this->assertSame(['[ف: 2-414]', 2, 414, $this->cited->id, SourceEntry::ORIGIN_FANKHA_CITATION],
            [$cited->citation_text, $cited->volume_number, $cited->page_start, $cited->source_volume_id, $cited->origin]);
        $this->assertSame(SourceVolume::find($this->cited->id)->source_id, $cited->source_id);
        $this->assertSame(SourceEntry::TEXT_NONE, $cited->text_status);
        $this->assertSame(0, SourceEntry::where('legacy_type', 'catalog_reference')->where('origin', SourceEntry::ORIGIN_FANKHA_CITATION)->count());

        $entry = SourceEntry::where('legacy_type', 'catalog_reference')->where('legacy_id', 991)->sole();
        $this->assertTrue($entry->is($match));
        $this->assertSame([SourceEntry::ORIGIN_MATCH, 'shelfmark_title', 90, SourceEntry::STATUS_UNVERIFIED], [$entry->origin, $entry->match_method, $entry->confidence, $entry->status]);
        $this->assertSame([415, 606], [$entry->shelfmark_page, $entry->entry_number]);
        $this->assertSame(['دیوان قدسی، شعر', 'ش 1939، 162 برگ'], [$entry->entry_text, $entry->copy_text]);
        $this->assertSame([2, 414, SourceEntry::TEXT_AUTO], [$entry->text_volume_number, $entry->text_page, $entry->text_status]);

        $loose = SourceEntry::where('legacy_type', 'fankha_citation')->where('legacy_id', $computer->id)->sole();
        $this->assertSame('[رایانه]', $loose->citation_text);
        $this->assertNull($loose->source_id, 'a citation of no registered source stays, by its text');
    }

    public function test_bibliography_strings_keep_their_order_and_the_places_they_cite()
    {
        $this->backfill();

        $rows = SourceEntry::where('legacy_type', 'work_bibliography')->where('legacy_id', $this->work->id)->orderBy('sort_order')->get();
        $this->assertSame(['الذریعة 101/25 و 107/8', 'فهرستگان ناشناخته 2/207'], $rows->pluck('citation_text')->all());

        $dharia = Source::where('code', 'dharia')->value('id');
        $this->assertSame([$dharia, 25, 101], [$rows[0]->source_id, $rows[0]->volume_number, $rows[0]->page_start]);
        $this->assertSame(25, $rows[0]->sourceVolume->volume_number);
        $this->assertSame([
            ['source_id' => $dharia, 'volume' => 25, 'page' => 101],
            ['source_id' => $dharia, 'volume' => 8, 'page' => 107],
        ], $rows[0]->locations);
        $this->assertSame(SourceEntry::ROLE_CITATION, $rows[0]->role);
        $this->assertNull($rows[1]->source_id, 'an unknown name is no source of the site (step 14.529: DENA now is one)');
    }

    public function test_a_second_run_changes_nothing_and_follows_the_records()
    {
        $this->backfill();
        $count = SourceEntry::count();
        $sources = Source::count();
        $volumes = SourceVolume::count();

        $this->backfill();
        $this->assertSame([$count, $sources, $volumes], [SourceEntry::count(), Source::count(), SourceVolume::count()]);

        // the entries are the record's own (step 14.407): a deleted copy keeps its Fankha entry for a rollback, but not its citation
        DB::table('manuscripts')->where('id', $this->manuscript->id)->delete();
        $this->backfill();

        $this->assertSame("● دیوان قدسی\nشعر فارسی", SourceEntry::where('legacy_type', 'work')->where('legacy_id', $this->work->id)->value('entry_text'));
        $this->assertSame(2, SourceEntry::where('legacy_type', 'work_bibliography')->where('legacy_id', $this->work->id)->count());
        $this->assertSame(0, SourceEntry::where('legacy_type', 'fankha_citation')->where('legacy_id', $this->manuscript->id)->count(), 'the deleted record\'s citation is gone');
    }

    public function test_a_dry_run_writes_nothing()
    {
        // saving a record already wrote its own entries and its catalog's source
        $entries = SourceEntry::count();
        $sources = Source::count();
        $this->backfill(['--dry-run' => true]);

        $this->assertSame($entries, SourceEntry::count());
        $this->assertSame($sources, Source::count());
        $this->assertSame(0, SourceEntry::where('legacy_type', 'catalog_reference')->count());
    }

    public function test_a_volume_title_loses_its_volume_part_only()
    {
        $this->assertSame('فهرست کتب خطی کتابخانه مرکزی آستان قدس رضوی', \App\Sources\SourceEntrySync::stem('فهرست کتب خطی کتابخانه مرکزی آستان قدس رضوی - جلد دوم: کتب خطی'));
        $this->assertSame('فهرست نسخه‌های خطی کتابخانه‌های رشت و همدان', \App\Sources\SourceEntrySync::stem('فهرست نسخه‌های خطی کتابخانه‌های رشت و همدان'));
    }
}
