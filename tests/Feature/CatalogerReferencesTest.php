<?php

namespace Tests\Feature;

use App\Models\Cataloger;
use App\Models\Source;
use Tests\TestCase;

/**
 * A cataloger's bibliographies and books of lives (step 14.478, backlog item 41): `sources:link-catalogers` ties
 * al-Dhari'a to Aqa Buzurg; his page lists it apart from library catalogues, and the source's page links him.
 */
class CatalogerReferencesTest extends TestCase
{
    public function test_a_bibliography_is_tied_and_shown_on_both_pages()
    {
        Source::where('code', 'dharia')->delete();
        Cataloger::where('slug', 'علامه-آقابزرگ-طهرانی')->delete();
        $source = Source::create(['code' => 'dharia', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 1, 'title' => 'الذریعة الی تصانیف الشیعة',
            'compiler' => 'آقابزرگ تهرانی', 'volumes_count' => 26]);
        $cataloger = Cataloger::create(['name' => 'علامه آقابزرگ طهرانی', 'slug' => 'علامه-آقابزرگ-طهرانی']);

        $this->artisan('sources:link-catalogers', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, $source->catalogers()->count());
        $this->artisan('sources:link-catalogers')->assertSuccessful();
        $this->artisan('sources:link-catalogers')->assertSuccessful();
        $this->assertSame([$cataloger->id], $source->catalogers()->pluck('catalogers.id')->all());

        // no volumes: the references stand in the first tab, not the «no volumes» line
        $this->get(route('catalogers.show', $cataloger))->assertOk()
            ->assertSee('کتاب‌شناسی‌ها و مآخذ', false)
            ->assertSee('href="' . route('sources.show', 'dharia') . '"', false)
            ->assertSee('۲۶ جلد', false)
            ->assertDontSee('مجلدی برای این فهرست‌نگار ثبت نشده است', false)
            ->assertSee("activeTab: 'volumes'", false);

        $this->get(route('sources.show', 'dharia'))->assertOk()
            ->assertSee('href="' . route('catalogers.show', $cataloger) . '" class="text-ink hover:text-cinnabar" data-source-cataloger>آقابزرگ تهرانی</a>', false);
    }

    public function test_a_cataloger_without_references_has_no_section()
    {
        $cataloger = Cataloger::create(['name' => 'فهرست‌نگار آزمون', 'slug' => 'test-cat-' . uniqid()]);

        $this->get(route('catalogers.show', $cataloger))->assertOk()
            ->assertDontSee('کتاب‌شناسی‌ها و مآخذ', false)
            ->assertSee('مجلدی برای این فهرست‌نگار ثبت نشده است', false);
    }
}
