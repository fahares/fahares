<?php

namespace Tests\Feature;

use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\User;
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

        // the forms are chosen from the list by their labels, stored as their keys, and the empty choice takes them away
        $registry = \App\Suggestions\SuggestionRegistry::class;
        $field = $registry::fieldOf($work, 'work_form');
        $this->assertSame('choices', $field['input']);
        $this->assertSame('رساله', $registry::currentValue($work, $field));
        $this->assertSame('منظوم (شعر)', $registry::submittedValue($field, 'منظوم (شعر)'));
        try {
            $registry::submittedValue($field, 'رساله، treatise-ish');
            $this->fail('a value off the list was taken');
        } catch (\Illuminate\Validation\ValidationException) {
        }
        $applier = app(\App\Suggestions\SuggestionApplier::class);
        $applier->apply($work, $field, ['applied_value' => 'منظوم (شعر)']);
        $this->assertSame(['verse'], $work->fresh()->work_form);
        $applier->apply($work->fresh(), $field, ['applied_value' => '']);
        $this->assertSame([], $work->fresh()->work_form);
        $this->assertNull($work->fresh()->getRawOriginal('work_form'));
        $this->expectException(\InvalidArgumentException::class);
        $applier->apply($work->fresh(), $field, ['applied_value' => 'نثر']);
    }

    public function test_a_work_may_have_more_than_one_form()
    {
        // a treatise half in verse (suggestion 970, step 14.707)
        $work = Work::create(['primary_title' => 'اثر دوقالبی', 'clean_title' => 'اثر دوقالبی', 'slug' => 'work-forms-' . uniqid(), 'work_form' => 'verse']);
        $this->assertSame('["verse"]', $work->getRawOriginal('work_form'));
        $registry = \App\Suggestions\SuggestionRegistry::class;
        $field = $registry::fieldOf($work, 'work_form');
        // written in the list's order, whatever order they were ticked in
        $this->assertSame('رساله، منظوم (شعر)', $registry::submittedValue($field, 'منظوم (شعر)، رساله'));
        app(\App\Suggestions\SuggestionApplier::class)->apply($work, $field, ['applied_value' => 'منظوم (شعر)، رساله']);
        $work = $work->fresh();
        $this->assertSame(['treatise', 'verse'], $work->work_form);
        $this->assertSame('رساله، منظوم (شعر)', $registry::currentValue($work, $field));
        $this->assertSame('رساله، منظوم (شعر)', $work->work_form_label);
        $this->get(route('works.show', $work))->assertOk()->assertSee('رساله، منظوم (شعر)');

        // a filter on one form finds it, as on the other
        $this->assertTrue(Work::whereJsonContains('work_form', 'verse')->whereKey($work->id)->exists());
        $this->assertTrue(Work::whereJsonContains('work_form', 'treatise')->whereKey($work->id)->exists());
        $this->assertSame(['treatise', 'verse'], $work->toSearchableArray()['work_form']);

        // a translation types its relations before any other form
        $this->assertSame('translation', \App\Support\WorkRelationLinker::formOf(['verse', 'translation']));
        $this->assertSame('verse', \App\Support\WorkRelationLinker::formOf(['treatise', 'verse']));
        $this->assertNull(\App\Support\WorkRelationLinker::formOf([]));
    }

    public function test_a_cited_page_of_dena_comes_after_the_first_hand_sources()
    {
        // step 14.761: Dena, like Fankha, is compiled from the printed catalogues; its page in the bibliography came first
        Source::firstOrCreate(['code' => 'dena'], ['kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'فهرستوارۀ دست‌نوشته‌های ایران (دنا)', 'short_name' => 'دنا']);
        Source::firstOrCreate(['code' => 'dharia'], ['kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'الذریعة الی تصانیف الشیعة', 'short_name' => 'الذریعة']);
        $work = Work::create(['primary_title' => 'اثر آزمایشی دنا', 'clean_title' => 'اثر آزمایشی دنا', 'slug' => 'work-dena-' . uniqid()]);
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'role' => SourceEntry::ROLE_CITATION, 'origin' => SourceEntry::ORIGIN_FANKHA,
            'citation_text' => 'دنا 347/2 (20 نسخه)', 'sort_order' => 1]);
        $dharia = SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'role' => SourceEntry::ROLE_CITATION, 'origin' => SourceEntry::ORIGIN_FANKHA,
            'citation_text' => 'الذریعة 507/2', 'sort_order' => 2]);

        // an editor sees both: al-Dhari'a first, Dena under the second-hand heading
        $this->actingAs(User::factory()->create(['role' => 'editor']))->get(route('works.show', $work))->assertOk()
            ->assertSeeInOrder(['در مآخذ کتاب‌شناسی', 'دیدن برگه در الذریعة', 'مأخذ دست دوم', 'دیدن برگه در دنا']);
        auth()->logout();

        // a guest who sees al-Dhari'a's page does not get Dena's, a fallback source like Fankha
        $this->get(route('works.show', $work))->assertOk()->assertSee('دیدن برگه در الذریعة')->assertDontSee('دیدن برگه در دنا');

        // nor does Dena's page alone make the page first-hand: with no other page the guest sees it
        $dharia->delete();
        $this->get(route('works.show', $work))->assertOk()->assertSee('دیدن برگه در دنا')->assertSee('مأخذ دست دوم');
    }
}
