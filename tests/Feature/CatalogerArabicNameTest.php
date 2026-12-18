<?php

namespace Tests\Feature;

use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\User;
use App\Models\Work;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Step 14.696 (backlog item 138): a cataloguer's name on the public pages is shown through `tr('name')`, so an Arabic
 * page prints `name_ar` where there is one. Only what is shown changes; the address stays the Persian slug.
 */
class CatalogerArabicNameTest extends TestCase
{
    private Cataloger $cataloger;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'locales.supported.ar.status' => 'public']);
        URL::forceRootUrl('http://localhost');
        Cache::flush();
        $this->cataloger = Cataloger::create(['name' => 'محمدتقی دانش‌پژوه', 'slug' => 'ca-' . uniqid(), 'name_ar' => 'محمد تقي دانش بژوه', 'name_ar_source' => 'manual']);
    }

    private function path(string $prefix = '/fa'): string
    {
        return $prefix . '/catalogers/' . rawurlencode($this->cataloger->getRouteKey());
    }

    public function test_the_data_file_has_106_names_and_none_empty(): void
    {
        $names = require database_path('data/cataloger_names_ar.php');
        // 107 at first; «مهدی والئی» was «مهدی ولائی» mis-extracted, and the two were merged (step 14.701)
        $this->assertCount(106, $names);
        foreach ($names as $persian => $arabic) {
            $this->assertNotSame('', trim($persian));
            $this->assertNotSame('', trim($arabic), $persian);
        }
        $this->assertSame('أحمد منزوي', $names['احمد منزوی']);
    }

    public function test_the_migration_fills_a_listed_name_and_leaves_others_alone(): void
    {
        $listed = Cataloger::create(['name' => 'احمد منزوی', 'slug' => 'ca-' . uniqid()]);
        $other = Cataloger::create(['name' => 'فهرست‌نگار بیرون از فهرست', 'slug' => 'ca-' . uniqid()]);
        $kept = Cataloger::create(['name' => 'سید محمود مرعشی', 'slug' => 'ca-' . uniqid(), 'name_ar' => 'مرعشي (نوشتۀ دستی)', 'name_ar_source' => 'model']);

        $migration = require database_path('migrations/2026_12_18_100001_add_name_ar_to_catalogers_table.php');
        $this->assertSame(1, $migration::fill());

        $this->assertSame('أحمد منزوي', $listed->fresh()->name_ar);
        $this->assertSame('manual', $listed->fresh()->name_ar_source);
        $this->assertNull($other->fresh()->name_ar);
        $this->assertNull($other->fresh()->name_ar_source);
        $this->assertSame('مرعشي (نوشتۀ دستی)', $kept->fresh()->name_ar);
        $this->assertSame('model', $kept->fresh()->name_ar_source);
        $this->assertSame(0, $migration::fill());
    }

    public function test_tr_follows_the_page_language_and_falls_back_to_the_name(): void
    {
        $this->assertSame('محمد تقي دانش بژوه', $this->cataloger->tr('name', 'ar'));
        $this->assertSame('محمدتقی دانش‌پژوه', $this->cataloger->tr('name', 'fa'));
        $plain = new Cataloger(['name' => 'بی عربی']);
        $this->assertSame('بی عربی', $plain->tr('name', 'ar'));
        $plain->name_ar = '';
        $this->assertSame('بی عربی', $plain->tr('name', 'ar'));
        app()->setLocale('ar');
        $this->assertSame('محمد تقي دانش بژوه', $this->cataloger->tr('name'));
        $this->assertSame($this->cataloger->bio, $this->cataloger->tr('bio'));
    }

    public function test_the_cataloger_page_shows_the_arabic_name_on_the_arabic_page_only(): void
    {
        $ar = $this->get($this->path('/ar'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<h1[^>]*>.*محمد تقي دانش بژوه.*</h1>#us', $ar);
        $this->assertMatchesRegularExpression('#<title>[^<]*محمد تقي دانش بژوه#u', $ar);

        $fa = $this->get($this->path())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<h1[^>]*>.*محمدتقی دانش‌پژوه.*</h1>#us', $fa);
        $this->assertStringNotContainsString('محمد تقي دانش بژوه', $fa);
    }

    public function test_the_address_is_the_same_in_both_languages(): void
    {
        $key = $this->cataloger->getRouteKey();
        app()->setLocale('ar');
        $this->assertSame($key, $this->cataloger->fresh()->getRouteKey());
        $this->assertStringEndsWith($this->path(''), route('catalogers.show', $this->cataloger));
        $this->assertStringContainsString(rawurlencode($key), route('ar.catalogers.show', $this->cataloger));
    }

    public function test_the_index_page_shows_the_arabic_name_on_the_arabic_page_only(): void
    {
        $ar = $this->get('/ar/catalogers')->assertOk()->getContent();
        $this->assertStringContainsString('محمد تقي دانش بژوه', $ar);
        $this->assertStringNotContainsString('>محمدتقی دانش‌پژوه<', $ar);

        $fa = $this->get('/fa/catalogers')->assertOk()->getContent();
        $this->assertStringContainsString('محمدتقی دانش‌پژوه', $fa);
        $this->assertStringNotContainsString('محمد تقي دانش بژوه', $fa);
    }

    public function test_the_index_search_finds_a_cataloger_by_the_arabic_name(): void
    {
        Cataloger::create(['name' => 'دیگری ناهمنام', 'slug' => 'ca-' . uniqid()]);
        $ar = $this->get('/ar/catalogers?q=' . rawurlencode('دانش بژوه'))->assertOk()->getContent();
        $this->assertStringContainsString('محمد تقي دانش بژوه', $ar);
        $this->assertStringNotContainsString('دیگری ناهمنام', $ar);
    }

    public function test_a_manuscript_page_names_its_cataloger_in_the_page_language(): void
    {
        $work = Work::create(['primary_title' => 'اثر آزمایشی نام فهرست‌نگار', 'clean_title' => 'اثر آزمایشی نام فهرست‌نگار', 'slug' => 'ca-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی', 'city' => 'قم', 'slug' => 'ca-' . uniqid()]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'metadata' => ['catalog_citation' => '[ف: 1 - 1]']]);
        $copy->forceFill(['library_id' => $library->id, 'cataloger_id' => $this->cataloger->id])->save();
        $path = '/manuscripts/' . $copy->getRouteKey();

        $ar = $this->get('/ar' . $path)->assertOk()->getContent();
        $this->assertStringContainsString('محمد تقي دانش بژوه', $ar);
        $this->assertStringNotContainsString('>محمدتقی دانش‌پژوه<', $ar);

        $fa = $this->get('/fa' . $path)->assertOk()->getContent();
        $this->assertStringContainsString('محمدتقی دانش‌پژوه', $fa);
        $this->assertStringNotContainsString('محمد تقي دانش بژوه', $fa);
    }

    public function test_arabic_names_of_a_list_are_empty_on_a_persian_page(): void
    {
        $this->assertSame([], Cataloger::arabicNames([$this->cataloger->id], 'fa'));
        $this->assertSame([$this->cataloger->id => 'محمد تقي دانش بژوه'], Cataloger::arabicNames([$this->cataloger->id], 'ar'));
    }

    public function test_the_panel_form_saves_the_arabic_name_as_manual_and_an_empty_one_clears_it(): void
    {
        $admin = User::create(['name' => 'مدیر آزمایشی', 'email' => 'cataloger-ar-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $plain = Cataloger::create(['name' => 'شهاب طاهری', 'slug' => 'ca-' . uniqid()]);

        $this->actingAs($admin)->get('/admin/catalogers/' . $plain->id . '/edit')->assertOk()->assertSee('نام عربی');
        $this->actingAs($admin)->put('/admin/catalogers/' . $plain->id, ['name' => 'شهاب طاهری', 'name_ar' => '  شهاب طاهري '])->assertRedirect();
        $plain->refresh();
        $this->assertSame('شهاب طاهري', $plain->name_ar);
        $this->assertSame('manual', $plain->name_ar_source);
        $this->assertSame('شهاب طاهری', $plain->name);

        $this->actingAs($admin)->put('/admin/catalogers/' . $plain->id, ['name' => 'شهاب طاهری', 'name_ar' => ''])->assertRedirect();
        $plain->refresh();
        $this->assertNull($plain->name_ar);
        $this->assertNull($plain->name_ar_source);
    }
}
