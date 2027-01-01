<?php

namespace Tests\Feature;

use App\Models\CatalogVolume;
use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * catalogs:import-copies (backlog item 158, step 14.447): the copies a printed catalogue describes and Fankha never
 * cites, made with their library and volume from a data file. The entries are those of «فهرست نسخه‌های خطی کتابخانۀ
 * شخصی سید صادق حسینی اشکوری»، دفتر ۱: no. 2 under a work the site has, no. 324 a collection whose treatises go under
 * new works, one of them by a person the site has.
 */
class ImportCatalogueCopiesTest extends TestCase
{
    private string $file;

    private Work $riaz;

    private Person $attar;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $this->riaz = Work::create(['primary_title' => 'انوار الرياض فی شرح الرياض', 'clean_title' => 'انوار الرياض فی شرح الرياض',
            'slug' => 'icc-riaz-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $this->attar = Person::create(['name' => 'عطار، محمد بن ابراهیم', 'normalized_name' => 'عطار، محمد بن ابراهیم', 'slug' => 'icc-attar-' . uniqid(), 'death_year_hijri' => 627]);
        Cataloger::create(['name' => 'یوسف بیگ باباپور آزمون', 'slug' => 'icc-cataloger-' . uniqid()]);
        $this->file = storage_path('framework/testing/icc-' . uniqid() . '.json');
        File::ensureDirectoryExists(dirname($this->file));
        File::put($this->file, json_encode($this->data(), JSON_UNESCAPED_UNICODE));
    }

    protected function tearDown(): void
    {
        File::delete($this->file);
        parent::tearDown();
    }

    private function data(): array
    {
        $collection = ['collection_key' => '324', 'entry_page' => 431, 'page_end' => 434, 'folios' => 130, 'lines' => 22, 'dimensions' => 'وزیری',
            'binding' => 'جلد تیماج زرشکی ترنجی و ربع ترنج در چهار گوشه .', 'script_names' => 'نستعلیق', 'scribe_name' => 'عبد الله',
            'copy_date_raw' => '۴ محرم ۱۳۳۰ ق و ۳ جمادی الاوّل ۱۳۲۹ ق',
            'copy_text' => "* نستعلیق، عبد الله، ۴ محرم ۱۳۳۰ ق و ۳ جمادی الاوّل ۱۳۲۹ ق، عناوین شنگرف .\nجلد تیماج زرشکی ترنجی و ربع ترنج در چهار گوشه .\n۱۳۰ گ، ۲۲ س، وزیری"];

        return [
            'library' => ['slug' => 'icc-eshkevari-' . uniqid(), 'name' => 'سید صادق حسینی اشکوری آزمون', 'city' => 'قم', 'country' => 'ایران',
                'full_name' => 'کتابخانۀ شخصی سید صادق حسینی اشکوری'],
            'volume' => ['title' => 'فهرست نسخه‌های خطی کتابخانۀ شخصی سید صادق حسینی اشکوری - دفتر اول', 'volume_number' => 1,
                'facsimile_code' => 'icc-eshkevari', 'page_first' => 1, 'page_last' => 480, 'pages_count' => 480,
                'publisher' => 'مجمع ذخائر اسلامی', 'publication_year' => '۱۳۹۰', 'manuscripts_range' => '۱-۳۴۰',
                'catalogers' => [['slug' => Cataloger::latest('id')->value('slug'), 'role' => 'cataloger']]],
            'copies' => [
                ['shelfmark' => '2', 'page' => 73, 'entry_page' => 73, 'page_end' => 74, 'folios' => 287, 'lines' => 27, 'dimensions' => 'رحلی کوچک',
                    'binding' => 'جلد تیماج عنّابی حاشیه گرهی .', 'script_names' => 'نسخ', 'scribe_name' => 'محمّد رضا بن محمّد مهدی خوزانی',
                    'copy_date_raw' => '۱۲۸۸ ـ ۱۲۸۹ ق', 'incipit_text' => 'بسمله، حمدله، و بعد فیقول المفتقر الی العفو الرّ بانی محمّد بن عبد الصمد الحسینی . . .',
                    'entry_text' => "انوار الریاض = شرح ریاض المسائل (فقه ـ عربی)\nاز: سیّد محمّد بن عبد الصمد حسینی شهشهانی اصفهانی (۱۲۸۷ ق)",
                    'copy_text' => "* نسخ، محمّد رضا بن محمّد مهدی خوزانی، ۱۲۸۸ ـ ۱۲۸۹ ق .\nجلد تیماج عنّابی حاشیه گرهی .\n۲۸۷ گ، ۲۷ س، رحلی کوچک",
                    'work' => ['slug' => $this->riaz->slug, 'method' => 'words_author']],
                ['shelfmark' => '324/1', 'page' => 431, 'range' => '۲پ تا ۹ر', ...$collection,
                    'entry_text' => '۱ ـ فرهنگ مشتقات فعلی (۱) «۲ پ - ۹ ر» (لغتـ فارسی)',
                    'work' => ['title' => 'فرهنگ مشتقات فعلی (۱)', 'subject' => 'لغت', 'language' => 'فارسی', 'method' => 'no_title']],
                ['shelfmark' => '324/6', 'page' => 433, 'range' => '۳۷ر تا ۵۷ر', ...$collection,
                    'entry_text' => '۶ ـ پندنامه = پسرنامه = ولدنامه «۳۷ ر ـ ۵۷ ر» (شعر ـ فارسی)',
                    'work' => ['title' => 'پندنامه = پسرنامه = ولدنامه', 'author_name' => 'فرید الدین محمّد بن ابراهیم عطار نیشابوری (۶۲۷ ق)',
                        'author_slug' => $this->attar->slug, 'subject' => 'شعر', 'language' => 'عربی و فارسی', 'method' => 'no_title']],
            ],
        ];
    }

    private function library(): ?Library
    {
        return Library::where('full_name', 'کتابخانۀ شخصی سید صادق حسینی اشکوری')->where('name', 'سید صادق حسینی اشکوری آزمون')->first();
    }

    public function test_the_library_volume_and_copies_are_made_once()
    {
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('3 copies made (2 under new works), 0 unchanged.');

        $library = $this->library();
        $this->assertSame(3, $library->manuscripts_count);
        $volume = CatalogVolume::where('library_id', $library->id)->where('facsimile_code', 'icc-eshkevari')->firstOrFail();
        $this->assertSame('مجمع ذخائر اسلامی', $volume->publisher);
        $this->assertSame(1, $volume->catalogers()->count());
        // the volume is a volume of the source registry too, under the same id
        $this->assertTrue(DB::table('source_volumes')->where('id', $volume->id)->exists());

        $two = Manuscript::where('library_id', $library->id)->where('shelfmark', '2')->firstOrFail();
        $this->assertSame($this->riaz->id, $two->work_id);
        $this->assertSame('محمّد رضا بن محمّد مهدی خوزانی', $two->scribe_name);
        $this->assertSame(287, $two->folios);
        $this->assertSame(Manuscript::PROVENANCE_CATALOGUE, $two->metadata['provenance']['kind']);
        $this->assertSame(1, $this->riaz->fresh()->manuscripts_count);

        // its place in the catalogue: the catalogue's own entry, the page it was made from, so verified and without ⓘ;
        // with the entry's text for the page's links
        $entry = SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $two->id)->firstOrFail();
        $this->assertSame([SourceEntry::ORIGIN_CATALOGUE, SourceEntry::STATUS_VERIFIED, 73, 74, SourceEntry::TEXT_AUTO],
            [$entry->origin, $entry->status, $entry->page_start, $entry->page_end, $entry->text_status]);
        $this->assertFalse($entry->isAwaitingReview());
        $this->assertSame($volume->id, $entry->source_volume_id);
        $this->assertStringStartsWith('* نسخ، محمّد رضا', $entry->copy_text);

        // the collection's treatises: one volume, ranges, new works with their subject, language and author
        $treatise = Manuscript::where('library_id', $library->id)->where('shelfmark', '324/6')->firstOrFail();
        $this->assertSame('324', $treatise->collection_key);
        $this->assertSame([37, 57], [$treatise->range_from_number, $treatise->range_to_number]);
        $work = $treatise->work;
        $this->assertSame('پندنامه = پسرنامه = ولدنامه', $work->primary_title);
        $this->assertSame($this->attar->id, $work->author_id);
        $this->assertSame(['شعر', 'عربی، فارسی'], [$work->subject_summary, $work->language_summary]);

        // a second run changes nothing
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('0 copies made (0 under new works), 3 unchanged.');
        $this->assertSame(3, Manuscript::where('library_id', $library->id)->count());
    }

    public function test_a_run_again_settles_the_entries_step_14_447_left_awaiting_review_but_not_a_reviewed_one()
    {
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $ids = Manuscript::where('library_id', $this->library()->id)->pluck('id');
        $entries = SourceEntry::where('citable_type', Manuscript::class)->whereIn('citable_id', $ids);
        // as the first version wrote them; one of them since rejected by a reviewer
        (clone $entries)->update(['origin' => SourceEntry::ORIGIN_MATCH, 'status' => SourceEntry::STATUS_UNVERIFIED]);
        $rejected = (clone $entries)->orderBy('id')->first();
        $rejected->update(['status' => SourceEntry::STATUS_REJECTED, 'reviewed_by' => null, 'reviewed_at' => now()]);

        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--dry-run' => true])->assertSuccessful()
            ->expectsOutputToContain("3 unchanged, 2 entries settled as the catalogue's own (dry run).");
        $this->assertSame(2, (clone $entries)->where('status', SourceEntry::STATUS_UNVERIFIED)->count());

        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain("3 unchanged, 2 entries settled as the catalogue's own.");
        $this->assertSame(2, (clone $entries)->where('origin', SourceEntry::ORIGIN_CATALOGUE)->where('status', SourceEntry::STATUS_VERIFIED)->count());
        $this->assertSame(SourceEntry::STATUS_REJECTED, $rejected->fresh()->status);

        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('0 copies made (0 under new works), 3 unchanged.');
    }

    public function test_a_dry_run_makes_nothing()
    {
        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--dry-run' => true])->assertSuccessful()
            ->expectsOutputToContain('create: 3 copies (1 under existing works, 2 under new works)');
        $this->assertNull($this->library());
    }

    public function test_a_work_the_site_lacks_stops_the_run_before_anything_is_made()
    {
        $data = $this->data();
        $data['copies'][0]['work']['slug'] = 'no-such-work';
        File::put($this->file, json_encode($data, JSON_UNESCAPED_UNICODE));

        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertFailed()->expectsOutputToContain('no-such-work');
        $this->assertNull($this->library());
    }

    public function test_undo_takes_back_the_copies_their_new_works_the_volume_and_the_library()
    {
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $library = $this->library();
        $newWorks = Manuscript::where('library_id', $library->id)->where('work_id', '!=', $this->riaz->id)->pluck('work_id');

        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--undo' => true])->assertSuccessful()
            ->expectsOutputToContain('undo: 3 copies');

        $this->assertNull($this->library());
        $this->assertSame(0, Work::whereIn('id', $newWorks)->count());
        $this->assertTrue(Work::whereKey($this->riaz->id)->exists());
        $this->assertSame(0, $this->riaz->fresh()->manuscripts_count);
        $this->assertSame(0, CatalogVolume::where('facsimile_code', 'icc-eshkevari')->count());
        $this->assertTrue(Person::whereKey($this->attar->id)->exists());
    }

    /**
     * A catalogue on the web (Fihrist, step 14.498): no volume and no source entry; each copy's provenance is the online
     * catalogue with its record's address, which the page links. The copies with one key of the catalogue's work go
     * under the one new work the first made, and undo, newest first, takes that work back too.
     */
    public function test_an_online_catalogue_makes_copies_with_their_record_and_one_work_per_key()
    {
        $slug = 'icc-kings-' . uniqid();
        $online = fn (string $shelfmark, int $record, array $work) => ['shelfmark' => $shelfmark, 'folios' => 400, 'lines' => 21,
            'dimensions' => '17.5×28.7سم', 'script_names' => 'نستعلیق هندی', 'copy_date_raw' => '1081ق', 'source_kind' => 'online',
            'source_url' => "https://www.fihrist.org.uk/catalog/manuscript_{$record}", 'source_text' => 'Fihrist', 'work' => $work];
        $data = [
            'library' => ['slug' => $slug, 'name' => 'کینگز کالج آزمون', 'city' => 'کمبریج', 'country' => 'بریتانیا', 'full_name' => 'کتابخانۀ کینگز کالج آزمون'],
            'source' => ['code' => $slug . '-fihrist', 'kind' => 'union_catalogue', 'visibility' => 'always', 'short_name' => 'Fihrist',
                'title' => 'Fihrist: فهرست مشترک نسخه‌های خطی جهان اسلام در کتابخانه‌های بریتانیا'],
            'copies' => [
                $online('Pote 1', 11952, ['title' => 'ارشاد السالکین', 'author_name' => 'یوسف گردیزی', 'language' => 'فارسی', 'key' => 'fihrist:work_1',
                    'transliteration' => 'eršād-os sālekīn']) + ['fihrist' => ['record' => 'manuscript_11952', 'title' => 'Irshād al-Sālikīn',
                        'author' => 'Gardīzī, Yūsuf', 'summary' => '1 copy of Irshād al-Sālikīn.', 'subjects' => ['Sufism']]],
                $online('Pote 2', 11953, ['slug' => $this->riaz->slug, 'method' => 'title_author']),
                $online('Pote 31(1)', 11954, ['title' => 'اکبرنامه', 'language' => 'فارسی', 'key' => 'fihrist:work_2']),
                $online('Pote 31(2)', 11955, ['title' => 'اکبرنامه', 'language' => 'فارسی', 'key' => 'fihrist:work_2']),
                // no title the catalogue can give (step 14.512)
                $online('Pote 311', 11956, ['untitled' => true, 'language' => 'عربی']),
            ],
        ];
        File::put($this->file, json_encode($data, JSON_UNESCAPED_UNICODE));

        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--dry-run' => true])->assertSuccessful()
            ->expectsOutputToContain('create: 5 copies (1 under existing works, 4 under new works, 3 works)');
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('5 copies made (4 under new works, 3 works), 0 unchanged.');

        $library = Library::where('slug', $slug)->firstOrFail();
        $this->assertSame(0, CatalogVolume::where('library_id', $library->id)->count());
        $copies = Manuscript::where('library_id', $library->id)->get()->keyBy('shelfmark');
        // each copy's entry in the catalogue on the web: no page, its record's address; verified, without ⓘ
        $source = \App\Models\Source::where('code', $slug . '-fihrist')->firstOrFail();
        $this->assertSame([\App\Models\Source::KIND_UNION_CATALOGUE, 'always'], [$source->kind, $source->visibility]);
        $entries = SourceEntry::where('citable_type', Manuscript::class)->whereIn('citable_id', $copies->pluck('id'))->get();
        $this->assertSame(5, $entries->count());
        $one = $copies['Pote 1'];
        $entry = $entries->firstWhere('citable_id', $one->id);
        $this->assertSame([$source->id, null, null, 'https://www.fihrist.org.uk/catalog/manuscript_11952', SourceEntry::ORIGIN_CATALOGUE, SourceEntry::STATUS_VERIFIED],
            [$entry->source_id, $entry->source_volume_id, $entry->page_start, $entry->recordUrl(), $entry->origin, $entry->status]);
        $this->assertFalse($entry->isAwaitingReview());
        $this->assertSame(['online', 'https://www.fihrist.org.uk/catalog/manuscript_11952'], [$one->provenance()['kind'], $one->provenance()['url']]);
        $this->assertSame(1081, $one->copy_date_hijri_year);
        // the record in the catalogue's own words, beside the provenance; the new work's transliteration in the site's scheme
        $this->assertSame(['Irshād al-Sālikīn', ['Sufism']], [$one->metadata['fihrist']['title'], $one->metadata['fihrist']['subjects']]);
        $this->assertSame('online', $one->metadata['provenance']['kind']);
        $this->assertSame('eršād-os sālekīn', $one->work->transliteration);
        $this->assertNull($copies['Pote 2']->metadata['fihrist'] ?? null);
        $this->assertSame($this->riaz->id, $copies['Pote 2']->work_id);
        $this->assertSame($copies['Pote 31(1)']->work_id, $copies['Pote 31(2)']->work_id);
        $this->assertSame(2, Work::find($copies['Pote 31(1)']->work_id)->manuscripts_count);
        $this->assertSame('بی‌عنوان (کینگز کالج آزمون، ش Pote 311)', $copies['Pote 311']->work->primary_title);

        // the card of the source opens the record; the provenance names the catalogue and does not link it again
        $page = $this->followingRedirects()->get(route('manuscripts.show', $one->id))->assertOk()
            ->assertSee('data-record-link', false)->assertSee('دیدن رکورد در Fihrist')
            ->assertDontSee('data-provenance-link', false)
            ->assertSee('آوانویسی در Fihrist')->assertSee('Irshād al-Sālikīn — Gardīzī, Yūsuf');
        $this->assertSame(1, substr_count($page->getContent(), 'https://www.fihrist.org.uk/catalog/manuscript_11952'));

        // a copy made before the catalogue was a source takes its entry on the next run
        SourceEntry::where('id', $entry->id)->delete();
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('0 copies made (0 under new works), 5 unchanged, 1 given their entry in the source.');

        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('0 copies made (0 under new works), 5 unchanged.');

        $newWorks = $copies->pluck('work_id')->diff([$this->riaz->id])->values();
        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--undo' => true])->assertSuccessful()
            ->expectsOutputToContain('undo: source removed');
        $this->assertNull(Library::where('slug', $slug)->first());
        $this->assertFalse(\App\Models\Source::where('code', $slug . '-fihrist')->exists());
        $this->assertSame(0, Work::whereIn('id', $newWorks)->count());
        $this->assertTrue(Work::whereKey($this->riaz->id)->exists());
    }

    /**
     * A work an earlier import made is named by the record of one of its copies (step 14.540): its slug carries its id,
     * which a local rehearsal copy gives otherwise than production, so the record decides and the slug may be stale.
     */
    public function test_a_work_named_by_the_record_of_one_of_its_copies_needs_no_slug_of_the_site()
    {
        $first = 'icc-rec-a-' . uniqid();
        $second = 'icc-rec-b-' . uniqid();
        $library = fn (string $slug) => ['slug' => $slug, 'name' => 'کتابخانۀ آزمون ' . $slug, 'city' => 'لندن', 'country' => 'بریتانیا', 'full_name' => 'کتابخانۀ آزمون'];
        $copy = fn (string $shelfmark, string $record, array $work) => ['shelfmark' => $shelfmark, 'source_kind' => 'online',
            'source_url' => "https://www.fihrist.org.uk/catalog/{$record}", 'source_text' => 'Fihrist', 'work' => $work,
            'fihrist' => ['record' => $record]];
        $record = 'manuscript_' . random_int(900000, 999999);
        File::put($this->file, json_encode(['library' => $library($first), 'copies' => [
            $copy('RAS Persian 1', $record, ['title' => 'دیوان شوکت بخاری', 'language' => 'فارسی', 'key' => 'fihrist:work_9']),
        ]], JSON_UNESCAPED_UNICODE));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $made = Manuscript::where('library_id', Library::where('slug', $first)->value('id'))->firstOrFail()->work_id;

        // the slug the rehearsal copy gave the work is not the site's; its copy's record finds it
        File::put($this->file, json_encode(['library' => $library($second), 'copies' => [
            $copy('MS 1', 'manuscript_1', ['slug' => 'دیوان-شوکت-بخاری-99999999', 'via_record' => $record, 'method' => 'fihrist_key']),
        ]], JSON_UNESCAPED_UNICODE));
        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--dry-run' => true])->assertSuccessful()
            ->expectsOutputToContain('create: 1 copies (1 under existing works, 0 under new works)');
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $this->assertSame($made, Manuscript::where('library_id', Library::where('slug', $second)->value('id'))->firstOrFail()->work_id);
        $this->assertSame(2, Work::find($made)->manuscripts_count);

        // a record the site does not have leaves the slug to decide, and a slug the site lacks stops the run
        File::put($this->file, json_encode(['library' => $library($second . '-x'), 'copies' => [
            $copy('MS 2', 'manuscript_2', ['slug' => 'دیوان-شوکت-بخاری-99999999', 'via_record' => 'manuscript_0', 'method' => 'fihrist_key']),
        ]], JSON_UNESCAPED_UNICODE));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertFailed()
            ->expectsOutputToContain('Not on the site: دیوان-شوکت-بخاری-99999999');
    }

    /**
     * A record of several items whose copies went under different works names none of them (step 14.566: Fihrist's
     * manuscript_16028 is Wellcome MS Arabic 385/1–3, three works): the slug decides, and a slug the site lacks stops
     * the run instead of putting the copy under any one of them; the copy itself (via_copy) names the work.
     */
    public function test_a_record_whose_items_are_under_different_works_names_no_work()
    {
        $first = 'icc-amb-a-' . uniqid();
        $library = fn (string $slug) => ['slug' => $slug, 'name' => 'کتابخانۀ آزمون ' . $slug, 'city' => 'لندن', 'country' => 'بریتانیا', 'full_name' => 'کتابخانۀ آزمون'];
        $copy = fn (string $shelfmark, string $record, array $work) => ['shelfmark' => $shelfmark, 'source_kind' => 'online',
            'source_url' => "https://www.fihrist.org.uk/catalog/{$record}", 'source_text' => 'Fihrist', 'work' => $work,
            'fihrist' => ['record' => $record]];
        $record = 'manuscript_' . random_int(900000, 999999);
        File::put($this->file, json_encode(['library' => $library($first), 'copies' => [
            $copy('MS Arabic 385/1', $record, ['title' => 'رسالة فی المنطق الاولی', 'language' => 'عربی', 'key' => 'fihrist:work_a']),
            $copy('MS Arabic 385/2', $record, ['title' => 'رسالة فی المنطق الثانیة', 'language' => 'عربی', 'key' => 'fihrist:work_b']),
        ]], JSON_UNESCAPED_UNICODE));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();

        File::put($this->file, json_encode(['library' => $library($first . '-b'), 'copies' => [
            $copy('Ma VI 112/2', 'manuscript_1', ['slug' => 'رسالة-فی-المنطق-99999999', 'via_record' => $record, 'method' => 'title_author']),
        ]], JSON_UNESCAPED_UNICODE));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertFailed()
            ->expectsOutputToContain('Not on the site: رسالة-فی-المنطق-99999999');
        $this->assertNull(Library::where('slug', $first . '-b')->first());

        // the copy itself names the work: «library slug|shelfmark»
        $second = Manuscript::where('library_id', Library::where('slug', $first)->value('id'))->where('shelfmark', 'MS Arabic 385/2')->firstOrFail()->work_id;
        File::put($this->file, json_encode(['library' => $library($first . '-b'), 'copies' => [
            $copy('Ma VI 112/2', 'manuscript_1', ['slug' => 'رسالة-فی-المنطق-99999999', 'via_record' => $record,
                'via_copy' => "{$first}|MS Arabic 385/2", 'method' => 'title_author']),
        ]], JSON_UNESCAPED_UNICODE));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $this->assertSame($second, Manuscript::where('library_id', Library::where('slug', $first . '-b')->value('id'))->firstOrFail()->work_id);
    }

    /**
     * A second catalogue on the web (vHMML, step 14.545): the record in its own words is kept under its code, the copy's
     * page names it and shows its licence (CC BY 4.0) and cataloguer, and a later import finds a work by a vHMML record
     * («vhmml:600817») as by a Fihrist one.
     */
    public function test_a_vhmml_copy_keeps_its_record_shows_the_licence_and_names_its_work_by_record()
    {
        $slug = 'icc-mbad-' . uniqid();
        $record = random_int(900000, 999999);
        $copy = fn (string $shelfmark, int $record, array $work) => ['shelfmark' => $shelfmark, 'pages' => 74, 'range' => '4–71',
            'copy_date_raw' => 'سدۀ 19م', 'source_kind' => 'online', 'source_url' => "https://w3id.org/vhmml/readingRoom/view/{$record}",
            'source_text' => 'vHMML Reading Room', 'work' => $work, 'vhmml' => ['record' => $record, 'title' => 'Kashf al-astār',
                'author' => 'Ilāhʹābādī, Muḥammad Afz̤al, 1628-1713', 'acknowledgments' => 'Cataloged by Jonathan Parkes Allen']];
        $library = fn (string $s) => ['slug' => $s, 'name' => 'راجۀ محمودآباد آزمون ' . $s, 'city' => 'لکهنو', 'country' => 'هند', 'full_name' => 'کتابخانۀ آزمون'];
        $source = ['code' => $slug . '-vhmml', 'kind' => 'union_catalogue', 'visibility' => 'always', 'short_name' => 'vHMML', 'title' => 'vHMML Reading Room'];
        File::put($this->file, json_encode(['catalogue' => 'vhmml', 'library' => $library($slug), 'source' => $source, 'copies' => [
            $copy('MS 305', $record, ['title' => 'کشف الاستار', 'language' => 'فارسی', 'key' => 'vhmml:7918']),
        ]], JSON_UNESCAPED_UNICODE));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('1 copies made (1 under new works), 0 unchanged.');

        $one = Manuscript::where('library_id', Library::where('slug', $slug)->value('id'))->firstOrFail();
        $this->assertSame([$record, 'Kashf al-astār'], [$one->metadata['vhmml']['record'], $one->metadata['vhmml']['title']]);
        $this->assertNull($one->metadata['fihrist'] ?? null);
        // a century alone is shown, with no Hijri range read into it
        $this->assertNull($one->copy_date_hijri_year);
        $this->followingRedirects()->get(route('manuscripts.show', $one->id))->assertOk()
            ->assertSee('دیدن رکورد در vHMML')->assertSee('آوانویسی در vHMML')
            ->assertSee('Kashf al-astār — Ilāhʹābādī, Muḥammad Afz̤al, 1628-1713')
            ->assertSee('data-provenance-licence', false)->assertSee('CC BY 4.0')->assertSee('creativecommons.org/licenses/by/4.0/', false)
            ->assertSee('Cataloged by Jonathan Parkes Allen');

        // the next import finds that work by the vHMML record of its copy, whatever the slug says
        File::put($this->file, json_encode(['catalogue' => 'vhmml', 'library' => $library($slug . '-b'), 'copies' => [
            $copy('MS 1', $record + 1, ['slug' => 'کشف-الاستار-99999999', 'via_record' => "vhmml:{$record}", 'method' => 'vhmml_key']),
        ]], JSON_UNESCAPED_UNICODE));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $this->assertSame($one->work_id, Manuscript::where('library_id', Library::where('slug', $slug . '-b')->value('id'))->firstOrFail()->work_id);

        // a catalogue the command does not know stops the run
        File::put($this->file, json_encode(['catalogue' => 'other', 'library' => $library($slug . '-c'), 'copies' => []]));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertFailed()->expectsOutputToContain('Unknown catalogue: other');
    }

    /**
     * One text in the data of several libraries (step 14.558): a key the rules gave (reuse_key) takes the work an earlier
     * run made for it; a key a hand decision broke from (no reuse_key) makes a work of its own.
     */
    public function test_a_key_the_rules_gave_takes_the_work_an_earlier_run_made_for_it()
    {
        $key = 'work_' . random_int(900000, 999999);
        $run = function (string $library, string $shelfmark, string $record, bool $reuse) use ($key) {
            File::put($this->file, json_encode(['library' => ['slug' => $library, 'name' => 'آزمون ' . $library, 'city' => 'پاریس',
                'country' => 'فرانسه', 'full_name' => 'آزمون ' . $library], 'copies' => [['shelfmark' => $shelfmark,
                'source_kind' => 'online', 'source_url' => "https://www.fihrist.org.uk/catalog/{$record}", 'source_text' => 'Fihrist',
                'work' => ['title' => 'فصول أبقراط', 'key' => 'fihrist:' . $key] + ($reuse ? ['reuse_key' => true] : []),
                'fihrist' => ['record' => $record, 'work_key' => $key]]]], JSON_UNESCAPED_UNICODE));
            $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();

            return Manuscript::where('library_id', Library::where('slug', $library)->value('id'))->firstOrFail()->work_id;
        };
        $first = $run('icc-key-a-' . uniqid(), 'Arabe 1', 'manuscript_991', true);
        $this->assertSame($first, $run('icc-key-b-' . uniqid(), 'Add MS 1', 'manuscript_992', true));
        $this->assertNotSame($first, $run('icc-key-c-' . uniqid(), 'Or 1', 'manuscript_993', false));
        $this->assertSame(2, Work::find($first)->manuscripts_count);
    }

    /**
     * A catalogue on the web of several libraries (Fihrist, step 14.512): its page lists the copies of all of them,
     * thirty a page in the order they came, and narrows the list to one library (?library=).
     */
    public function test_the_page_of_an_online_catalogue_of_two_libraries_narrows_its_copies_by_library()
    {
        $code = 'icc-fihrist-' . uniqid();
        $file = fn (string $slug, string $name, array $shelfmarks) => ['library' => ['slug' => $slug, 'name' => $name, 'city' => 'کمبریج', 'country' => 'بریتانیا', 'full_name' => "کتابخانۀ {$name}"],
            'source' => ['code' => $code, 'kind' => 'union_catalogue', 'visibility' => 'always', 'short_name' => 'Fihrist', 'title' => 'Fihrist آزمون'],
            'copies' => array_map(fn ($s) => ['shelfmark' => $s, 'source_kind' => 'online', 'source_url' => 'https://www.fihrist.org.uk/catalog/manuscript_' . crc32($name . $s),
                'source_text' => 'Fihrist', 'work' => ['slug' => $this->riaz->slug]], $shelfmarks)];
        foreach ([['icc-kings-' . uniqid(), 'کینگز آزمون', ['K 1', 'K 2']], ['icc-eton-' . uniqid(), 'ایتون آزمون', ['E 1']]] as $i => [$slug, $name, $marks]) {
            File::put($this->file, json_encode($file($slug, $name, $marks), JSON_UNESCAPED_UNICODE));
            $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
            // the page's count, kept a day, follows the second import (it kept the first's: step 14.512)
            $this->assertSame($i === 0 ? 2 : 3, $this->get(route('sources.show', $code))->viewData('linked')['rows']->total());
        }
        $eton = Library::where('name', 'ایتون آزمون')->firstOrFail();

        $this->get(route('sources.show', $code))->assertOk()
            ->assertSee('data-linked-library', false)->assertSee('کتابخانۀ کینگز آزمون (۲)')->assertSee('کتابخانۀ ایتون آزمون (۱)')
            ->assertSee('E ۱');
        $this->get(route('sources.show', [$code, 'library' => $eton->id]))->assertOk()
            ->assertSee('E ۱')->assertDontSee('K ۱')->assertDontSee('K ۲');
    }

    /**
     * A catalogue whose copies are in many libraries gives them in one file (Early Islamic Works, step 14.807): each
     * library is made as a file of its own would be, and the leaves of one codex kept apart are related, each way round.
     * Undo leaves a copy the library had before from another catalogue.
     */
    public function test_a_file_of_many_libraries_makes_each_and_relates_the_leaves_of_one_codex()
    {
        $paris = 'icc-iw-paris-' . uniqid();
        $petersburg = 'icc-iw-spb-' . uniqid();
        $library = fn (string $s, string $city) => ['slug' => $s, 'name' => 'کتابخانۀ آزمون ' . $s, 'city' => $city, 'country' => 'فرانسه', 'full_name' => 'کتابخانۀ آزمون'];
        $copy = fn (string $shelfmark, string $record) => ['shelfmark' => $shelfmark, 'work' => ['slug' => $this->riaz->slug], 'copy_date_raw' => 'حدود قرن 1',
            'paper' => 'پوست', 'script_names' => 'حجازی', 'source_kind' => 'online', 'source_url' => "https://islamicworks.vercel.app/works/{$record}",
            'source_text' => 'Early Islamic Works', 'islamicworks' => ['record' => $record, 'name' => 'Codex Marcel 19 (with Arabe 328f)', 'pieces' => 2, 'quran' => ['ranges' => ['2:1-2:20'], 'precision' => 'exact']]];
        // the library had a copy under one of the shelfmarks before, from another catalogue
        $had = Library::create($library($paris, 'پاریس') + ['manuscripts_count' => 0]);
        $old = Manuscript::create(['library_id' => $had->id, 'work_id' => $this->riaz->id, 'shelfmark' => 'Arabe 330', 'city' => 'پاریس', 'library' => $had->name, 'metadata' => ['residual_notes' => 'یادداشت آزمون']]);
        // and another book under a third: it is not the catalogue's copy
        $else = Work::create(['primary_title' => 'اثری دیگر آزمون', 'clean_title' => 'اثری دیگر آزمون', 'slug' => 'icc-iw-else-' . uniqid()]);
        $another = Manuscript::create(['library_id' => $had->id, 'work_id' => $else->id, 'shelfmark' => 'Arabe 331', 'city' => 'پاریس', 'library' => $had->name]);
        $data = ['catalogue' => 'islamicworks', 'source' => ['code' => $paris . '-iw', 'kind' => 'union_catalogue', 'visibility' => 'always',
            'short_name' => 'Early Islamic Works', 'title' => 'Early Islamic Works'], 'libraries' => [
                ['library' => $library($paris, 'پاریس'), 'copies' => [$copy('Arabe 328f', 'codex-marcel-19'), $copy('Arabe 330', 'arabe-330'), $copy('Arabe 331', 'arabe-331')]],
                ['library' => $library($petersburg, 'سن پترزبورگ'), 'copies' => [$copy('Marcel 19', 'codex-marcel-19'), $copy(str_repeat('Marcel 20 ', 12), 'marcel-20')]],
            ], 'relations' => [['type' => 'same_codex', 'record' => 'codex-marcel-19', 'copies' => ["{$petersburg}|Marcel 19", "{$paris}|Arabe 328f"]]]];
        File::put($this->file, json_encode($data, JSON_UNESCAPED_UNICODE));

        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--dry-run' => true])->assertSuccessful();
        $this->assertNull(Library::where('slug', $petersburg)->first());
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('another work has the shelfmark')
            ->expectsOutputToContain('1 copies made (0 under new works), 1 unchanged, 1 given their entry in the source, 1 given their record.')
            ->expectsOutputToContain('1 relations made, 0 unchanged.');

        $leaf = Manuscript::where('library_id', $had->id)->where('shelfmark', 'Arabe 328f')->firstOrFail();
        $other = Manuscript::where('library_id', Library::where('slug', $petersburg)->value('id'))->firstOrFail();
        $entries = fn (Manuscript $m) => SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $m->id)->where('url', 'like', 'https://islamicworks%')->count();
        $this->assertSame([1, 0], [$entries($old), $entries($another)]);
        // the copy it had keeps its own metadata and takes the record, marked; the other book takes none (step 14.820)
        $old->refresh();
        $this->assertSame(['یادداشت آزمون', 'arabe-330', true], [$old->metadata['residual_notes'], $old->metadata['islamicworks']['record'], $old->metadata['islamicworks']['added']]);
        $this->assertNull($old->onlineRecord());
        $this->assertNull($another->refresh()->metadata['islamicworks'] ?? null);
        $this->followingRedirects()->get(route('manuscripts.show', $old->id))->assertOk()->assertSee('بقره ۱ تا ۲۰')->assertDontSee('فرادادۀ این نسخه از Early Islamic Works');
        $this->assertSame(['پوست', 'codex-marcel-19'], [$leaf->paper, $leaf->metadata['islamicworks']['record']]);
        $this->assertSame(1, DB::table('manuscript_relations')->where('type', 'same_codex')->where('source', 'islamicworks')
            ->whereIn('manuscript_id', [$leaf->id, $other->id])->count());
        foreach ([[$leaf, 'Marcel 19'], [$other, 'Arabe 328f']] as [$page, $mark]) {
            $this->followingRedirects()->get(route('manuscripts.show', $page->id))->assertOk()
                ->assertSee('پاره‌های دیگر همین نسخه')->assertSee($mark)->assertSee('دیدن رکورد در Early Islamic Works')->assertSee('CC BY 4.0');
        }
        // a second run makes nothing
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()->expectsOutputToContain('0 relations made, 1 unchanged.')
            ->doesntExpectOutputToContain('given their record');

        // undo takes the catalogue's own copies and leaves the one the library had
        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--undo' => true])->assertSuccessful();
        $this->assertNull(Manuscript::find($leaf->id));
        $this->assertNull(Library::where('slug', $petersburg)->first());
        $this->assertNotNull(Manuscript::find($old->id));
        $this->assertSame(0, $entries($old));
        $this->assertSame(['residual_notes' => 'یادداشت آزمون'], $old->refresh()->metadata);
        $this->assertSame(0, DB::table('manuscript_relations')->where('type', 'same_codex')->whereIn('manuscript_id', [$leaf->id, $other->id])->count());
        $old->delete();
        $another->delete();
        $else->delete();
        $had->delete();
    }

    /**
     * Princeton's catalogue (step 14.891): a source in English with its website, the credit and licence on the copy's
     * page, one new work for two records of a text, and the notes and image address of its records.
     */
    public function test_princetons_records_come_with_their_credit_notes_and_images()
    {
        $id = uniqid();
        $copy = fn (string $n, array $work) => ['shelfmark' => "Garrett no. {$n}-{$id}", 'work' => $work, 'copy_date_raw' => '1478-1479م', 'folios' => 12,
            'source_kind' => 'online', 'source_url' => "https://catalog.princeton.edu/catalog/{$n}", 'source_text' => 'Princeton University Library Catalog',
            'princeton' => ['record' => $n, 'title' => 'Riyāḍ al-anwār', 'author' => 'ʻAṭṭār', 'work_key' => "ارشاد {$id}"]];
        $new = ['title' => "ارشاد آزمون {$id}", 'author_name' => 'ابراهیم بن حسین', 'language' => 'فارسی', 'key' => "princeton:ارشاد {$id}", 'reuse_key' => true];
        $code = "princeton-{$id}";
        File::put($this->file, json_encode(['catalogue' => 'princeton', 'source' => ['code' => $code, 'kind' => 'library_catalogue', 'visibility' => 'always',
            'short_name' => 'پرینستون', 'title' => 'Princeton University Library Catalog', 'language' => 'en', 'links' => [['kind' => 'website', 'label' => null, 'url' => 'https://catalog.princeton.edu']]],
            'libraries' => [['library' => ['slug' => "icc-princeton-{$id}", 'name' => 'کتابخانۀ آزمون پرینستون', 'city' => 'پرینستون', 'country' => 'آمریکا', 'full_name' => 'کتابخانۀ آزمون پرینستون'],
                'copies' => [$copy('9911', ['slug' => $this->riaz->slug]), $copy('9912', $new), $copy('9913', $new)]]]], JSON_UNESCAPED_UNICODE));

        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()
            ->expectsOutputToContain('3 copies made (2 under new works, 1 works), 0 unchanged.');
        $source = \App\Models\Source::where('code', $code)->firstOrFail();
        $this->assertSame(['en', 'https://catalog.princeton.edu'], [$source->language, $source->links[0]['url']]);
        $first = Manuscript::where('shelfmark', "Garrett no. 9911-{$id}")->firstOrFail();
        // the library's own catalogue, not a second-hand one
        $this->assertSame([$first->library_id, 10], [$source->library_id, $source->rank]);
        $this->assertSame([882, 884], [$first->copy_date_from, $first->copy_date_to]);
        $this->assertSame(1, Manuscript::whereIn('shelfmark', ["Garrett no. 9912-{$id}", "Garrett no. 9913-{$id}"])->distinct()->count('work_id'));

        $gz = $this->file . '.gz';
        File::put($gz, gzencode(json_encode(['catalogue' => 'princeton', 'library' => "icc-princeton-{$id}", 'shelfmark' => $first->shelfmark, 'record' => '9911',
            'notes' => [['type' => 'description', 'text' => 'Treatise on test matters.', 'lang' => 'en']], 'fields' => ['copy_place' => 'شیراز', 'images' => 'https://arks.princeton.edu/ark:/88435/x']])));
        $this->artisan('catalogs:enrich-copies', ['file' => [$gz]])->assertSuccessful();
        File::delete($gz);
        $this->assertSame('شیراز', $first->refresh()->copy_place);
        $this->followingRedirects()->get(route('manuscripts.show', $first->id))->assertOk()->assertSee('Treatise on test matters.')
            ->assertSee('فرادادۀ این نسخه از Princeton University Library')->assertSee('CC0 1.0')->assertDontSee('data-secondary-sources', false)->assertSee('https://arks.princeton.edu/ark:/88435/x');

        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--undo' => true])->assertSuccessful();
        $this->assertNull(Manuscript::find($first->id));
        $this->assertSame(0, Work::where('primary_title', $new['title'])->count());
        $this->assertNull(\App\Models\Source::where('code', $code)->first());
    }

    /**
     * «حافظۀ ملی» (step 14.945) gives the texts of one volume the volume's bare number: each is made, a run again finds each
     * by its record, and the notes go to the text of the record. A gzipped file is read; another catalogue's copy of
     * another work under the number is left alone, and its own copy of the same work takes the record.
     */
    public function test_the_texts_of_one_volume_under_its_bare_number_are_told_apart_by_their_record()
    {
        $id = uniqid();
        $second = Work::create(['primary_title' => "سراج آزمون {$id}", 'clean_title' => "سراج آزمون {$id}", 'slug' => "nlai-second-{$id}"]);
        $library = Library::create(['slug' => "nlai-{$id}", 'name' => 'کتابخانۀ آزمون نورعثمانیه', 'city' => 'استانبول', 'country' => 'ترکیه', 'manuscripts_count' => 0]);
        $old = fn (string $mark, Work $work) => Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'library' => $library->name, 'city' => $library->city, 'shelfmark' => $mark]);
        $another = $old('300', $second);
        $same = $old('400', $this->riaz);
        $copy = fn (string $mark, string $record, Work $work) => ['shelfmark' => $mark, 'source_kind' => 'online', 'source_url' => "http://opac.nlai.ir/opac-prod/bibliographic/{$record}",
            'source_text' => 'حافظۀ ملی، کتابخانۀ ملی ایران، به نقل از «فهرست آزمون»، ج 2', 'work' => ['slug' => $work->slug],
            'nlai' => ['record' => $record, 'url' => "http://opac.nlai.ir/opac-prod/bibliographic/{$record}", 'heading' => 'ریاض']];
        $gz = $this->file . '.gz';
        File::put($gz, gzencode(json_encode(['catalogue' => 'nlai', 'several_works' => true, 'source' => ['code' => "nlai-{$id}", 'kind' => 'union_catalogue', 'title' => 'حافظۀ ملی', 'short_name' => 'حافظۀ ملی'],
            'libraries' => [['library' => $library->only(['slug', 'name', 'city', 'country']), 'copies' => [
                $copy('200', "1{$id}", $this->riaz), $copy('200', "2{$id}", $second), $copy('300', "3{$id}", $this->riaz), $copy('400', "4{$id}", $this->riaz)]]]], JSON_UNESCAPED_UNICODE)));

        $this->artisan('catalogs:import-copies', ['file' => $gz])->assertSuccessful()
            ->expectsOutputToContain("another work has the shelfmark: {$library->slug}|300 (#{$another->id})")
            ->expectsOutputToContain('2 copies made (0 under new works), 1 unchanged, 1 given their entry in the source, 1 given their record.');
        $made = Manuscript::where('library_id', $library->id)->where('shelfmark', '200')->orderBy('id')->get();
        $this->assertSame([$this->riaz->id, $second->id], $made->pluck('work_id')->all());
        $this->assertTrue($same->refresh()->metadata['nlai']['added']);
        // second-hand, as Fankha and Dena: the source gathers other catalogues
        $this->assertSame('fallback', \App\Models\Source::where('code', "nlai-{$id}")->value('visibility'));
        $this->artisan('catalogs:import-copies', ['file' => $gz])->assertSuccessful()->expectsOutputToContain('0 copies made (0 under new works), 3 unchanged.');

        $notes = $this->file . '.notes.gz';
        File::put($notes, gzencode(json_encode(['catalogue' => 'nlai', 'library' => $library->slug, 'shelfmark' => '200', 'record' => "2{$id}",
            'notes' => [['type' => 'endowment', 'text' => 'وقف سلطان محمود', 'lang' => 'fa']], 'fields' => ['copy_place' => 'ادرنه']], JSON_UNESCAPED_UNICODE)));
        $this->artisan('catalogs:enrich-copies', ['file' => [$notes]])->assertSuccessful();
        File::delete($notes);
        $this->assertSame([null, 'ادرنه'], $made->map(fn ($m) => $m->refresh()->copy_place)->all());
        $this->followingRedirects()->get(route('manuscripts.show', $made[1]->id))->assertOk()->assertSee('وقف سلطان محمود')->assertSee('به نقل از «فهرست آزمون»، ج ۲');

        // a later file with another text of the volume: taken back alone, it leaves the texts the first file made (step 14.963)
        $later = $this->file . '.later.gz';
        File::put($later, gzencode(json_encode(array_replace(json_decode(gzdecode(File::get($gz)), true), ['libraries' => [
            ['library' => $library->only(['slug', 'name', 'city', 'country']), 'copies' => [$copy('200', "5{$id}", $second)]]]]), JSON_UNESCAPED_UNICODE)));
        $this->artisan('catalogs:import-copies', ['file' => $later])->assertSuccessful()->expectsOutputToContain('1 copies made (0 under new works), 0 unchanged');
        $this->artisan('catalogs:import-copies', ['file' => $later, '--undo' => true])->assertSuccessful()->expectsOutputToContain('undo: 1 copies');
        File::delete($later);
        $this->assertSame($made->pluck('id')->all(), Manuscript::where('library_id', $library->id)->where('shelfmark', '200')->orderBy('id')->pluck('id')->all());
        $this->assertTrue($same->refresh()->metadata['nlai']['added']);

        $this->artisan('catalogs:import-copies', ['file' => $gz, '--undo' => true])->assertSuccessful();
        File::delete($gz);
        $this->assertEqualsCanonicalizing([$another->id, $same->id], Manuscript::where('library_id', $library->id)->pluck('id')->all());
        $this->assertNull($same->refresh()->metadata['nlai'] ?? null);
        $this->assertNull(\App\Models\Source::where('code', "nlai-{$id}")->first());
    }

    /** A text with copies in several libraries of one file is one work, in the first run and in a later one (step 14.807). */
    public function test_a_file_of_many_libraries_puts_one_text_under_one_work()
    {
        $slugs = array_map(fn ($city) => "icc-iw-{$city}-" . uniqid(), ['kairouan', 'fez', 'rabat']);
        $key = 'mudawwana-' . uniqid();
        $of = fn (string $slug, string $shelfmark) => ['library' => ['slug' => $slug, 'name' => 'کتابخانۀ آزمون ' . $slug, 'city' => 'فاس', 'country' => 'مراکش', 'full_name' => 'کتابخانۀ آزمون'],
            'copies' => [['shelfmark' => $shelfmark, 'work' => ['title' => 'المدونة آزمون', 'author_name' => 'سحنون آزمون', 'key' => "islamicworks:{$key}", 'reuse_key' => true],
                'source_kind' => 'online', 'source_url' => 'https://islamicworks.vercel.app/works/' . Str::slug($shelfmark), 'source_text' => 'Early Islamic Works', 'islamicworks' => ['record' => $shelfmark, 'work_key' => $key]]]];
        $libraries = [$of($slugs[0], 'Milaff 69'), $of($slugs[1], '796'), $of($slugs[2], '343')];
        $write = fn (array $some) => File::put($this->file, json_encode(['catalogue' => 'islamicworks', 'libraries' => $some], JSON_UNESCAPED_UNICODE));
        $works = fn () => Manuscript::whereIn('library_id', Library::whereIn('slug', $slugs)->pluck('id'))->pluck('work_id');

        $write(array_slice($libraries, 0, 2));
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $this->assertCount(2, $works());
        $write($libraries);
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $this->assertCount(3, $works());
        $this->assertCount(1, $works()->unique());
        $work = $works()->first();
        $this->assertSame('سحنون آزمون', Work::find($work)->author_name);

        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--undo' => true])->assertSuccessful();
        $this->assertNull(Work::find($work));
        $this->assertSame(0, Library::whereIn('slug', $slugs)->count());
    }

    /** The authors the site has no person of: made once, with their lives, named by the new works, taken back with them (step 14.807). */
    public function test_a_file_makes_the_people_its_new_works_name()
    {
        $id = uniqid();
        $slug = 'icc-iw-people-' . $id;
        $name = 'سحنون آزمون، عبدالسلام بن سعید';
        $about = 'خیاط آزمون، عبدالرحیم بن محمد';
        $source = \App\Models\Source::create(['code' => 'icc-lives-' . $id, 'title' => 'کتاب تراجم آزمون', 'kind' => \App\Models\Source::KIND_BIOGRAPHICAL, 'visibility' => 'always']);
        $volume = DB::table('source_volumes')->insertGetId(['source_id' => $source->id, 'volume_number' => 4]);
        $item = \App\Models\SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume, 'volume_number' => 4, 'item_key' => '5#4', 'position' => 1,
            'page_start' => 5, 'page_end' => 5, 'title' => 'سحنون', 'title_normalized' => 'سحنون', 'text' => 'سحنون 160- 240 ه']);
        $copy = fn (string $shelfmark, array $author) => ['shelfmark' => $shelfmark, 'work' => ['title' => "اثر {$shelfmark} آزمون", 'key' => "islamicworks:{$shelfmark}-{$id}", 'reuse_key' => true] + $author,
            'source_kind' => 'online', 'source_url' => "https://islamicworks.vercel.app/works/{$shelfmark}", 'source_text' => 'Early Islamic Works', 'islamicworks' => ['record' => $shelfmark, 'work_key' => "{$shelfmark}-{$id}"]];
        $data = ['catalogue' => 'islamicworks', 'people' => [
            ['key' => 'sahnun', 'name' => $name, 'name_ar' => 'سحنون، عبد السلام بن سعيد', 'aliases' => ['سحنون تنوخی آزمون'], 'aliases_ar' => ['سحنون تنوخی آزمون' => 'سحنون التنوخي'],
                'birth_year_hijri' => 160, 'death_year_hijri' => 240, 'authority_ids' => ['wikidata' => 'Q708848'], 'lives' => [['source' => $source->code, 'volume' => 4, 'item_key' => '5#4']]],
            ['key' => 'khayyat', 'name' => $about, 'life_dates_raw' => '- حدود 300 قمری', 'century_hijri' => 3],
        ], 'libraries' => [['library' => ['slug' => $slug, 'name' => 'کتابخانۀ آزمون ' . $slug, 'city' => 'فاس', 'country' => 'مراکش', 'full_name' => 'کتابخانۀ آزمون'],
            'copies' => [$copy('A1', ['author_key' => 'sahnun', 'author_name' => 'سحنون']), $copy('A2', ['author_key' => 'sahnun', 'author_name' => 'سحنون']), $copy('A3', ['author_key' => 'khayyat'])]]]];
        $write = fn (array $data) => File::put($this->file, json_encode($data, JSON_UNESCAPED_UNICODE));
        $people = fn () => Person::whereIn('name', [$name, $about])->orderBy('id')->get();

        // a work that names a person the file does not have: nothing is made
        $write(['people' => [$data['people'][0]]] + $data);
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertFailed()->expectsOutputToContain('khayyat');
        $this->assertCount(0, $people());

        $write($data);
        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--dry-run' => true])->assertSuccessful()->expectsOutputToContain('2 people made');
        $this->assertCount(0, $people());
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()->expectsOutputToContain('2 people made, 0 unchanged, 1 lives tied.');
        [$sahnun, $khayyat] = $people()->all();
        $this->assertSame(['سحنون، عبد السلام بن سعيد', 'model', 160, 240, ['wikidata' => 'Q708848'], ['سحنون تنوخی آزمون' => 'سحنون التنوخي']],
            [$sahnun->name_ar, $sahnun->name_ar_source, $sahnun->birth_year_hijri, $sahnun->death_year_hijri, $sahnun->authority_ids, $sahnun->aliases_ar]);
        $this->assertSame([null, 295, 305, 3], [$khayyat->death_year_hijri, $khayyat->death_from, $khayyat->death_to, $khayyat->century_hijri]);
        $this->assertSame([2, 1], [Work::where('author_id', $sahnun->id)->count(), Work::where('author_id', $khayyat->id)->count()]);
        $this->assertSame($item->id, (int) SourceEntry::where('citable_type', Person::class)->where('citable_id', $sahnun->id)->sole()->source_item_id);

        // a second run makes no one
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful()->expectsOutputToContain('0 people made, 2 unchanged, 0 lives tied.');
        $this->assertCount(2, $people());

        // undo takes back the people nothing else names: one a work of another source names now stays
        $else = Work::create(['primary_title' => 'اثری دیگر آزمون', 'clean_title' => 'اثری دیگر آزمون', 'slug' => 'icc-iw-else-' . $id, 'author_id' => $khayyat->id, 'author_name' => $about]);
        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--undo' => true])->assertSuccessful()->expectsOutputToContain('undo: 1 people');
        $this->assertSame([$khayyat->id], $people()->pluck('id')->all());
        $this->assertSame(0, SourceEntry::where('citable_type', Person::class)->where('citable_id', $sahnun->id)->count());
        $else->delete();
        $khayyat->delete();
        $item->delete();
        DB::table('source_volumes')->where('id', $volume)->delete();
        $source->delete();
    }

    public function test_a_format_by_name_is_labelled_as_a_format_and_not_in_centimetres()
    {
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $two = Manuscript::where('library_id', $this->library()->id)->where('shelfmark', '2')->firstOrFail();

        $this->followingRedirects()->get(route('manuscripts.show', $two->id))->assertOk()->assertSee('قطع')->assertSee('رحلی کوچک')->assertDontSee('اندازه (سانتی‌متر)');
    }

    /** Indexing a work reads all its copies, so a work that gets many copies is indexed once, after the last (step 14.830). */
    public function test_each_record_is_indexed_once_at_the_end()
    {
        $data = json_decode(File::get($this->file), true);
        foreach (['901', '902', '903'] as $shelfmark) {
            $data['copies'][] = ['shelfmark' => $shelfmark] + $data['copies'][0];
        }
        File::put($this->file, json_encode($data, JSON_UNESCAPED_UNICODE));
        $engine = new class extends \Laravel\Scout\Engines\NullEngine
        {
            /** @var array<int, array{0: string, 1: array<int, int>}> the class and ids of each request, and each work's count of copies */
            public array $sent = [];

            public array $gone = [];

            public function update($models)
            {
                $this->sent[] = [class_basename($models->first()), $models->mapWithKeys(fn ($m) => [$m->id => $m->manuscripts_count ?? 0])->all()];
            }

            public function delete($models)
            {
                $this->gone[] = [class_basename($models->first()), $models->mapWithKeys(fn ($m) => [$m->getScoutKey() => 0])->all()];
            }
        };
        $of = fn (string $class, string $list = 'sent') => array_values(array_map(fn ($r) => $r[1], array_filter($engine->{$list}, fn ($r) => $r[0] === $class)));
        app(\Laravel\Scout\EngineManager::class)->extend('icc-spy', fn () => $engine);
        config(['scout.driver' => 'icc-spy']);

        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--dry-run' => true])->assertSuccessful();
        $this->assertSame([], $engine->sent);

        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        // one request for the copies and one for the works: the file's two new works and the one it had, with its four copies
        $copies = Manuscript::whereHas('library', fn ($q) => $q->where('slug', $data['library']['slug']))->pluck('id')->all();
        $this->assertCount(1, $of('Manuscript'));
        $this->assertEqualsCanonicalizing($copies, array_keys($of('Manuscript')[0]));
        $this->assertCount(1, $of('Work'));
        $this->assertCount(3, $of('Work')[0]);
        $this->assertSame(4, $of('Work')[0][$this->riaz->id]);
        $this->assertSame('icc-spy', config('scout.driver'));

        // run again, as after a run that was killed: what it made before is sent
        $engine->sent = [];
        $this->artisan('catalogs:import-copies', ['file' => $this->file])->assertSuccessful();
        $this->assertEqualsCanonicalizing($copies, array_keys($of('Manuscript')[0]));
        $this->assertSame(4, $of('Work')[0][$this->riaz->id]);

        // taken back: the copies and the new works leave the index together, and the work that stays is sent once
        $engine->sent = [];
        $this->artisan('catalogs:import-copies', ['file' => $this->file, '--undo' => true])->assertSuccessful();
        $this->assertSame([], $of('Manuscript'));
        $this->assertCount(1, $of('Manuscript', 'gone'));
        $this->assertEqualsCanonicalizing($copies, array_keys($of('Manuscript', 'gone')[0]));
        $this->assertSame([[$this->riaz->id => 0]], $of('Work'));
        $this->assertCount(2, $of('Work', 'gone')[0]);
    }
}
