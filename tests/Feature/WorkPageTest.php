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
        // the page and its suggestion form show «رساله», never the key
        $this->get(route('works.show', $work))->assertOk()->assertSee('رساله')->assertDontSee('treatise');

        // the form is chosen from the list by its label, stored as its key, and the empty choice takes it away
        $registry = \App\Suggestions\SuggestionRegistry::class;
        $field = $registry::fieldOf($work, 'work_form');
        $this->assertSame('choice', $field['input']);
        $this->assertSame('رساله', $registry::currentValue($work, $field));
        $this->assertSame('منظوم (شعر)', $registry::submittedValue($field, 'منظوم (شعر)'));
        try {
            $registry::submittedValue($field, 'treatise-ish');
            $this->fail('a value off the list was taken');
        } catch (\Illuminate\Validation\ValidationException) {
        }
        $applier = app(\App\Suggestions\SuggestionApplier::class);
        $applier->apply($work, $field, ['applied_value' => 'منظوم (شعر)']);
        $this->assertSame('verse', $work->fresh()->work_form);
        $applier->apply($work->fresh(), $field, ['applied_value' => '']);
        $this->assertNull($work->fresh()->work_form);
        $this->expectException(\InvalidArgumentException::class);
        $applier->apply($work->fresh(), $field, ['applied_value' => 'نثر']);
    }
}
