<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Work;
use Tests\TestCase;

/** The order and page size of search results (backlog item 83, phase 3) */
class SearchSortTest extends TestCase
{
    public function test_browsing_is_sorted_by_the_chosen_order_with_undated_last(): void
    {
        $library = Library::create(['name' => 'کتابخانۀ ترتیب', 'city' => 'قم', 'slug' => 'sort-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر ترتیب', 'clean_title' => 'اثر ترتیب', 'slug' => 'sort-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        foreach (['S-900' => 900, 'S-none' => null, 'S-500' => 500] as $shelfmark => $year) {
            Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => $shelfmark, 'copy_date_hijri_year' => $year,
                'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'raw_text' => 'نسخه']);
        }
        $url = fn ($sort) => route('search', ['type' => 'manuscripts', 'library_id' => $library->id, 'sort' => $sort]);

        $this->get($url('oldest'))->assertOk()->assertSeeInOrder(['S-500', 'S-900', 'S-none'])->assertSee('<option value="oldest" selected', false);
        $this->get($url('newest'))->assertOk()->assertSeeInOrder(['S-900', 'S-500', 'S-none']);
        // An unknown order is ignored
        $this->get($url('bogus'))->assertOk()->assertSee('S-900');
    }
    public function test_a_search_says_so_when_the_engine_is_down_instead_of_failing(): void
    {
        config(['scout.driver' => 'meilisearch']);
        $this->app->instance(\Meilisearch\Client::class, new \Meilisearch\Client('http://127.0.0.1:9'));

        $this->get(route('search', ['q' => 'کافی', 'type' => 'works']))->assertOk()->assertSee('جست‌وجو موقتاً در دسترس نیست');
    }

    public function test_any_of_several_parts_is_split_and_survives_an_engine_failure(): void
    {
        $alternatives = \App\Http\Controllers\SearchController::alternatives(...);
        $this->assertSame(['کافی', 'شافی'], $alternatives('کافی | شافی'));
        $this->assertSame(['کافی'], $alternatives('کافی |'), 'one part left is a plain search');
        $this->assertSame([], $alternatives('کافی شافی'));
        $this->assertCount(5, $alternatives('a|b|c|d|e|f|g'));

        config(['scout.driver' => 'meilisearch']);
        $this->app->instance(\Meilisearch\Client::class, new \Meilisearch\Client('http://127.0.0.1:9'));
        $this->get(route('search', ['q' => 'کافی | شافی', 'type' => 'works']))->assertOk()->assertSee('جست‌وجو موقتاً در دسترس نیست');
        $this->get(route('search', ['q' => 'کافی | شافی', 'type' => 'works', 'sort' => 'manuscripts']))->assertOk()->assertSee('جست‌وجو موقتاً در دسترس نیست');
    }

    public function test_persian_quotes_are_an_exact_phrase(): void
    {
        $quotes = \App\Http\Controllers\SearchController::phraseQuotes(...);
        $this->assertSame('"شرح لمعه" -حاشیه', $quotes('«شرح لمعه» -حاشیه'));
        $this->assertSame('"شرح لمعه"', $quotes('“شرح لمعه”'));
        $this->assertSame('شرح لمعه', $quotes('شرح لمعه'));
        // every other kind (step 14.472); a lone single quote is an apostrophe and stays
        foreach (['„شرح لمعه“', '‟شرح لمعه”', '＂شرح لمعه＂', '″شرح لمعه″', '〝شرح لمعه〞', "'شرح لمعه'", '‘شرح لمعه’', '‹شرح لمعه›', '「شرح لمعه」', '‚شرح لمعه‘'] as $q) {
            $this->assertSame('"شرح لمعه"', $quotes($q), $q);
        }
        $this->assertSame('"شرح لمعه" -حاشیه', $quotes('‘شرح لمعه’ -حاشیه'));
        $this->assertSame("Ma'mun", $quotes("Ma'mun"));
        $this->assertSame("Ma'mun Rashid's", $quotes("Ma'mun Rashid's"));

        // the first line of the help under the box, with the help at its end
        $this->get(route('search'))->assertOk()->assertSeeInOrder(['جهت جست‌وجوی عبارت دقیق (بدون موارد مشابه) از گیومه استفاده کنید.', 'راهنمای جست‌وجو', 'یا هر گیومۀ دیگر']);
    }
}
