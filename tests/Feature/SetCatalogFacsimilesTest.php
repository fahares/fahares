<?php

namespace Tests\Feature;

use App\Models\Catalog;
use App\Models\CatalogVolume;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use Tests\TestCase;

/** catalogs:set-facsimiles (step 14.122): page images on the volumes Fankha cites, parts told apart by title. */
class SetCatalogFacsimilesTest extends TestCase
{
    private Library $library;

    private CatalogVolume $volume2;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::create(['name' => 'مجلس', 'city' => 'تهران', 'slug' => 'majlis-' . uniqid()]);
        $fankha = Catalog::firstOrCreate(['code' => 'fankha'], ['name' => 'فهرستگان نسخه‌های خطی ایران', 'short_name' => 'فنخا']);
        $volume = fn (int $n, string $title) => CatalogVolume::create(['title' => "فهرست کتابخانه مجلس آزمایشی - {$title}", 'volume_number' => $n,
            'library_id' => $this->library->id, 'catalog_id' => $fankha->id]);
        $this->volume2 = $volume(2, 'جلد دوم');
        $volume(24, 'جلد ۲/۲۴');
        $volume(24, 'جلد ۳/۲۴');
        $this->path = tempnam(sys_get_temp_dir(), 'facsimiles');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    private function data(array $volumes): string
    {
        file_put_contents($this->path, json_encode(['volumes' => array_map(fn ($v) => $v + ['library_slug' => $this->library->slug], $volumes)],
            JSON_UNESCAPED_UNICODE));

        return $this->path;
    }

    public function test_the_cited_volume_gets_its_images_and_its_references_open_the_page()
    {
        $work = Work::create(['primary_title' => 'دیوان', 'clean_title' => 'دیوان', 'slug' => 'work-fx-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $this->library->id, 'shelfmark' => '4001/10',
            'catalog_volume_id' => $this->volume2->id, 'volume_number' => 1, 'page_start' => 900, 'sequence_number' => 1]);
        $source = SourceVolume::findOrFail($this->volume2->id);
        $entry = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->source_id,
            'source_volume_id' => $source->id, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION, 'page_start' => 63, 'text_status' => SourceEntry::TEXT_NONE]);
        $this->assertNull($entry->viewer());

        $path = $this->data([['volume_number' => 2, 'facsimile_code' => 'majlis-test', 'page_first' => 2, 'page_last' => 539,
            'metadata' => ['facsimile' => ['leaf_maps' => ['majlis/v02.map.json']]]]]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path, '--dry-run' => true])->expectsOutputToContain('update: majlis-test/v2')->assertSuccessful();
        $this->assertNull($this->volume2->fresh()->facsimile_code);

        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->assertSuccessful();
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('0 created, 0 updated, 1 unchanged')->assertSuccessful();

        $this->assertSame(['majlis-test', 2, 539], [$this->volume2->fresh()->facsimile_code, $this->volume2->fresh()->page_first, $this->volume2->fresh()->page_last]);
        $this->assertSame('majlis-test', SourceVolume::find($this->volume2->id)->facsimile_code);
        $this->assertSame(['majlis/v02.map.json'], $this->volume2->fresh()->metadata['facsimile']['leaf_maps']);
        // the page of the catalogue (63), not the copy's page in Fankha (900)
        $this->assertSame(['catalog' => 'majlis-test', 'volume' => 2, 'page' => 63], array_intersect_key($entry->fresh()->viewer(), array_flip(['catalog', 'volume', 'page'])));
    }

    public function test_no_image_for_a_page_outside_the_scan_or_an_entry_that_names_another_volume()
    {
        $this->volume2->update(['facsimile_code' => 'majlis-test', 'page_first' => 10, 'page_last' => 500]);
        $source = SourceVolume::findOrFail($this->volume2->id);
        $work = Work::create(['primary_title' => 'دیوان', 'clean_title' => 'دیوان', 'slug' => 'work-fx-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $entry = fn (int $page, ?int $volume = null) => SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id,
            'source_id' => $source->source_id, 'source_volume_id' => $source->id, 'volume_number' => $volume, 'page_start' => $page,
            'origin' => SourceEntry::ORIGIN_FANKHA_CITATION, 'text_status' => SourceEntry::TEXT_NONE])->fresh();

        $this->assertSame(2, $entry(10)->viewer()['volume']);
        $this->assertSame(500, $entry(500, 2)->viewer()['page']);
        // step 14.325: the scan holds pp. 10–500 of volume 2, and no other
        $this->assertNull($entry(9)->viewer());
        $this->assertNull($entry(501)->viewer());
        $this->assertNull($entry(100, 1043)->viewer());
        $this->assertNull($entry(100, 1043)->thumbUrl());
    }

    public function test_parts_are_told_apart_by_title_and_a_missing_part_is_created_in_the_same_source()
    {
        $path = $this->data([
            ['volume_number' => 24, 'title' => 'فهرست کتابخانه مجلس آزمایشی - جلد ۳/۲۴', 'facsimile_code' => 'majlis-test-p3', 'page_first' => 7, 'page_last' => 146],
            ['volume_number' => 24, 'create' => ['title' => 'فهرست کتابخانه مجلس آزمایشی - جلد ۱/۲۴'], 'facsimile_code' => 'majlis-test-p1', 'page_first' => 1, 'page_last' => 400],
        ]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('1 created, 1 updated')->assertSuccessful();
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('0 created, 0 updated, 2 unchanged')->assertSuccessful();

        $parts = CatalogVolume::where('library_id', $this->library->id)->where('volume_number', 24)->pluck('facsimile_code', 'title');
        $this->assertSame([null, 'majlis-test-p3', 'majlis-test-p1'], array_values($parts->all()));
        $made = CatalogVolume::where('facsimile_code', 'majlis-test-p1')->sole();
        $this->assertNull($made->catalog_id);
        $this->assertSame(SourceVolume::find($this->volume2->id)->source_id, SourceVolume::find($made->id)->source_id);
    }

    public function test_a_volume_of_no_single_library_is_found_by_its_exact_title()
    {
        $title = 'نشریه آزمایشی ' . uniqid() . ' - دفتر 3';
        $daftar = CatalogVolume::create(['title' => $title, 'volume_number' => 3, 'library_id' => null]);
        $other = CatalogVolume::create(['title' => 'نشریه دیگر ' . uniqid() . ' - دفتر 3', 'volume_number' => 3, 'library_id' => null]);

        $path = $this->data([['library_slug' => null, 'volume_number' => 3, 'title' => $title, 'facsimile_code' => 'nashriyye-test', 'page_first' => 3, 'page_last' => 424]]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('0 created, 1 updated')->assertSuccessful();
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('0 created, 0 updated, 1 unchanged')->assertSuccessful();
        $this->assertSame(['nashriyye-test', 3, 424], [$daftar->fresh()->facsimile_code, $daftar->fresh()->page_first, $daftar->fresh()->page_last]);
        $this->assertNull($other->fresh()->facsimile_code);

        // without its title, or with «create», such a spec stops before any change
        $path = $this->data([['library_slug' => null, 'volume_number' => 3, 'facsimile_code' => 'nashriyye-test-2', 'page_first' => 1, 'page_last' => 9]]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('needs its exact title')->assertFailed();
        $this->assertNull($other->fresh()->facsimile_code);
    }

    public function test_an_ambiguous_or_doubled_spec_stops_before_any_change()
    {
        $path = $this->data([['volume_number' => 24, 'facsimile_code' => 'majlis-test', 'page_first' => 1, 'page_last' => 10]]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('found 2 rows')->assertFailed();

        $path = $this->data([
            ['volume_number' => 2, 'facsimile_code' => 'majlis-test', 'page_first' => 1, 'page_last' => 10],
            ['volume_number' => 2, 'facsimile_code' => 'majlis-test', 'page_first' => 1, 'page_last' => 10],
        ]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('share an image folder')->assertFailed();
        $this->assertNull($this->volume2->fresh()->facsimile_code);
    }

    public function test_a_created_volume_takes_its_cataloguers_and_a_second_run_leaves_a_change_of_them_alone()
    {
        $known = \App\Models\Cataloger::create(['name' => 'فهرست‌نگار آشنا', 'slug' => 'known-' . uniqid()]);
        $new = 'new-' . uniqid();
        $path = $this->data([['volume_number' => 39, 'facsimile_code' => 'majlis-test', 'page_first' => 10, 'page_last' => 810,
            'create' => ['title' => 'فهرست کتابخانه مجلس آزمایشی - جلد سی و نهم'],
            'catalogers' => [['slug' => $known->slug, 'role' => 'supervisor'], ['slug' => $new, 'name' => 'فهرست‌نگار تازه']]]]);

        $this->artisan('catalogs:set-facsimiles', ['--data' => $path, '--dry-run' => true])->expectsOutputToContain('new cataloguer: فهرست‌نگار تازه')->assertSuccessful();
        $this->assertFalse(\App\Models\Cataloger::where('slug', $new)->exists());

        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->assertSuccessful();
        $volume = CatalogVolume::where('library_id', $this->library->id)->where('volume_number', 39)->firstOrFail();
        $this->assertSame(['supervisor', 'cataloger'], $volume->catalogers()->orderBy('catalogers.id')->get()->map(fn ($c) => $c->pivot->role)->all());

        $this->assertSame(1, $known->fresh()->volumes_count);

        $volume->catalogers()->detach($known->id);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('0 created, 0 updated, 1 unchanged')->assertSuccessful();
        $this->assertSame([$new], $volume->catalogers()->pluck('slug')->all());
    }

    public function test_a_new_catalogue_takes_the_code_and_language_of_the_data_and_its_next_volume_joins_it()
    {
        $code = 'made-' . uniqid();
        $volume = fn (int $n) => ['volume_number' => $n, 'facsimile_code' => $code, 'page_first' => 1, 'page_last' => 90,
            'create' => ['title' => "Katalog rukopisa {$code} - جلد {$n}"], 'source' => ['code' => $code, 'language' => 'bs', 'short_name' => 'فهرست آزمایشی']];
        $this->artisan('catalogs:set-facsimiles', ['--data' => $this->data([$volume(1), $volume(2)])])->assertSuccessful();

        $source = \App\Models\Source::where('code', $code)->sole();
        $this->assertSame(['bs', 'فهرست آزمایشی', 2], [$source->language, $source->short_name, $source->volumes_count]);
        $this->assertSame([1, 2], $source->volumes()->orderBy('volume_number')->pluck('volume_number')->all());

        // what the panel changed since is left as it is
        $source->update(['short_name' => 'نام داور']);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $this->data([$volume(1), $volume(2)])])->expectsOutputToContain('2 unchanged')->assertSuccessful();
        $this->assertSame('نام داور', $source->fresh()->short_name);
    }

    public function test_citations_of_another_printing_open_no_page_of_the_scan()
    {
        $this->volume2->update(['facsimile_code' => 'majlis-test', 'page_first' => 1, 'page_last' => 500,
            'metadata' => ['facsimile' => ['other_printing_for' => [SourceEntry::ORIGIN_BIBLIOGRAPHY]]]]);
        $source = SourceVolume::findOrFail($this->volume2->id);
        $work = Work::create(['primary_title' => 'دیوان', 'clean_title' => 'دیوان', 'slug' => 'work-fx-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $entry = fn (string $origin) => SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $source->source_id,
            'source_volume_id' => $source->id, 'origin' => $origin, 'page_start' => 63, 'text_status' => SourceEntry::TEXT_NONE]);

        $this->assertNull($entry(SourceEntry::ORIGIN_BIBLIOGRAPHY)->viewer());
        $this->assertSame(63, $entry(SourceEntry::ORIGIN_FANKHA_CITATION)->viewer()['page']);
    }

    public function test_a_volume_with_no_library_is_made_for_a_source_named_by_its_code_and_joins_the_one_there_is()
    {
        $code = 'awqaf-' . uniqid();
        $source = \App\Models\Source::create(['code' => $code, 'kind' => 'library_catalogue', 'rank' => 10, 'title' => "فهرس {$code}",
            'short_name' => 'نام سایت', 'volumes_count' => 0]);
        $volume = fn (int $n, array $more = []) => $more + ['library_slug' => null, 'volume_number' => $n, 'facsimile_code' => $code, 'page_first' => 1,
            'page_last' => 90, 'create' => ['title' => "فهرس {$code} - جلد {$n}"], 'source' => ['code' => $code, 'short_name' => 'نام داده']];
        $before = \App\Models\Source::count();
        $path = $this->data([$volume(8), $volume(9)]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('2 created')->assertSuccessful();

        $this->assertSame([8, 9], $source->volumes()->orderBy('volume_number')->pluck('volume_number')->all());
        $this->assertSame([2, 'نام سایت'], [$source->fresh()->volumes_count, $source->fresh()->short_name]);
        $this->assertSame($before, \App\Models\Source::count());
        $this->assertNull(CatalogVolume::where('facsimile_code', $code)->firstOrFail()->library_id);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('2 unchanged')->assertSuccessful();

        // with no source code there is nothing to hold such a volume
        $path = $this->data([$volume(10, ['source' => []])]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('needs its exact title')->assertFailed();
    }

    /** Step 14.992: a book compiled from the registers of several libraries stands below their own catalogues, its makers no cataloguers of the copies. */
    public function test_a_new_source_may_name_its_compiler_and_its_rank()
    {
        $code = 'union-' . uniqid();
        $path = $this->data([['library_slug' => null, 'volume_number' => 1, 'page_first' => 1, 'page_last' => 90, 'create' => ['title' => "معجم {$code}"],
            'source' => ['code' => $code, 'compiler' => 'محمد زوین', 'rank' => 15]]]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('1 created')->assertSuccessful();

        $source = \App\Models\Source::where('code', $code)->firstOrFail();
        $this->assertSame(['library_catalogue', 'محمد زوین', 15], [$source->kind, $source->compiler, (int) $source->rank]);
        $this->assertSame(0, CatalogVolume::where('title', "معجم {$code}")->firstOrFail()->catalogers()->count());
    }

    /** Step 14.996: a book about the manuscripts on one subject, wherever they are, is a bibliography. */
    public function test_a_new_source_may_be_a_bibliography()
    {
        $code = 'subject-' . uniqid();
        $path = $this->data([['library_slug' => null, 'volume_number' => 1, 'page_first' => 1, 'page_last' => 90, 'create' => ['title' => "معجم {$code}"],
            'source' => ['code' => $code, 'kind' => 'bibliography', 'rank' => 20]]]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->assertSuccessful();
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('1 unchanged')->assertSuccessful();

        $source = \App\Models\Source::where('code', $code)->sole();
        $this->assertSame(['bibliography', 20], [$source->kind, (int) $source->rank]);
    }

    /** Step 14.909: issues of a journal the site has as text; the images of one come with a later run of the same data. */
    public function test_a_volume_without_images_is_made_takes_its_page_texts_and_later_its_images()
    {
        $code = 'journal-' . uniqid();
        $source = \App\Models\Source::create(['code' => $code, 'kind' => 'library_catalogue', 'rank' => 10, 'title' => "مجلة {$code}", 'volumes_count' => 0]);
        $volume = fn (int $n, ?string $images) => ['library_slug' => null, 'volume_number' => $n, 'facsimile_code' => $images, 'page_first' => 1,
            'page_last' => 2, 'create' => ['title' => "مجلة {$code} - ({$n})"], 'source' => ['code' => $code]];
        $path = $this->data([$volume(53, null), $volume(55, null)]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('2 created')->assertSuccessful();
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('2 unchanged')->assertSuccessful();
        $this->assertSame([53, 55], $source->volumes()->orderBy('volume_number')->pluck('volume_number')->all());

        $pages = tempnam(sys_get_temp_dir(), 'pages') . '.jsonl';
        file_put_contents($pages, '{"page": 1, "text": "محتويات العدد"}' . "\n" . '{"page": 2, "text": "كلمة التحرير"}' . "\n");
        $this->artisan('sources:import-pages', ['volume' => $code, 'pages' => $pages])->assertFailed();
        $this->artisan('sources:import-pages', ['volume' => $code, 'pages' => $pages, '--volume' => 55])->assertSuccessful();
        unlink($pages);
        $made = $source->volumes()->where('volume_number', 55)->sole();
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('source_pages')->where('source_volume_id', $made->id)->count());

        $path = $this->data([$volume(55, $code)]);
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('1 updated')->assertSuccessful();
        $this->assertSame([$made->id, $code], [$source->volumes()->where('volume_number', 55)->sole()->id, $made->fresh()->facsimile_code]);
    }

    /** Step 14.971: a library's catalogue that was never printed, cited by another source and with no images to show. */
    public function test_an_unprinted_catalogue_of_a_library_is_made_once_without_images()
    {
        $library = Library::create(['name' => 'کتابخانۀ دستنویس', 'city' => 'نجف', 'slug' => 'hand-' . uniqid()]);
        $code = 'hand-' . uniqid();
        $path = $this->data(array_map(fn (int $n) => ['library_slug' => $library->slug, 'volume_number' => $n, 'publication_year' => 'مخطوط',
            'create' => ['title' => "فهرس {$code} - جلد {$n}"], 'source' => ['code' => $code, 'language' => 'ar']], [1, 2]));
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('2 created')->assertSuccessful();
        $this->artisan('catalogs:set-facsimiles', ['--data' => $path])->expectsOutputToContain('2 unchanged')->assertSuccessful();

        $source = \App\Models\Source::where('code', $code)->sole();
        $this->assertSame([1, 2], $source->volumes()->orderBy('volume_number')->pluck('volume_number')->all());
        $this->assertTrue($source->isUnpublished());
    }
}
