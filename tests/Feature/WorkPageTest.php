<?php

namespace Tests\Feature;

use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class WorkPageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_life_span_prefers_exact_years_then_century()
    {
        $this->assertSame('۸۱۷–۸۹۸ ق', (new Person(['birth_year_hijri' => 817, 'death_year_hijri' => 898]))->life_span);
        $this->assertSame('د. ۸۹۸ ق', (new Person(['death_year_hijri' => 898]))->life_span);
        $this->assertSame('سدۀ ۱۰ ق', (new Person(['century_hijri' => 10]))->life_span);
        $this->assertNull((new Person())->life_span);
    }

    public function test_work_page_shows_author_dates_and_the_earliest_plausible_copy()
    {
        $author = Person::create(['name' => 'مؤلف آزمایشی صفحۀ اثر', 'normalized_name' => 'مولف ازمایشی صفحه اثر', 'slug' => 'test-' . uniqid(), 'birth_year_hijri' => 817, 'death_year_hijri' => 898]);
        $work = Work::create([
            'primary_title' => 'اثر آزمایشی صفحۀ اثر',
            'clean_title' => 'اثر آزمایشی صفحۀ اثر',
            'slug' => 'work-page-' . uniqid(),
            'author_id' => $author->id,
            'composition_year_hijri' => 897,
            'volume_number' => 24,
            'page_start' => 439,
        ]);
        foreach ([[1, 'شمارۀ تاریخ نادرست', 450], [2, 'شمارۀ کهن‌ترین', 899], [3, 'شمارۀ متأخر', 1100]] as [$seq, $shelf, $year]) {
            Manuscript::create([
                'work_id' => $work->id, 'sequence_number' => $seq, 'volume_number' => 24, 'page_start' => 439,
                'shelfmark' => $shelf, 'copy_date_hijri_year' => $year, 'copy_date_raw' => "{$year}ق",
            ]);
        }

        $this->assertSame('شمارۀ کهن‌ترین', $work->earliestDatedManuscript()->shelfmark);

        $this->get(route('works.show', $work))
            ->assertOk()
            ->assertSee('(۸۱۷–۸۹۸ ق)', false)
            ->assertSeeInOrder(['کهن‌ترین نسخۀ تاریخ‌دار', 'شمارۀ کهن‌ترین', '۸۹۹ق'])
            ->assertSee('ج ۲۴، ص ۴۳۹');
    }

    public function test_the_form_of_a_work_is_shown_in_persian()
    {
        $this->assertSame('رساله', (new Work(['work_form' => 'treatise']))->work_form_label);
        $this->assertSame('نثر مسجع', (new Work(['work_form' => 'نثر مسجع']))->work_form_label, 'a value an editor typed stands as it is');
        $this->assertNull((new Work())->work_form_label);

        $work = Work::create(['primary_title' => 'اثر آزمایشی قالب', 'clean_title' => 'اثر آزمایشی قالب', 'slug' => 'work-form-' . uniqid(), 'work_form' => 'treatise']);
        // the page shows «رساله»; the suggestion form still holds the stored value to edit
        $this->get(route('works.show', $work))->assertOk()->assertSee('رساله');
    }
}
