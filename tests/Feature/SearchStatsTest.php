<?php

namespace Tests\Feature;

use App\Helpers\TextNormalizer;
use App\Models\Library;
use App\Models\SearchLog;
use App\Models\User;
use Tests\TestCase;

/** Search stats and the search fixes of backlog item 83, phases 0 and 1 */
class SearchStatsTest extends TestCase
{
    private const BROWSER = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/131.0'];

    public function test_a_search_is_logged_anonymously_with_its_filters(): void
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی آمار', 'city' => 'قم', 'slug' => 'stats-library-' . uniqid()]);

        $this->withHeaders(self::BROWSER)->get(route('search', ['type' => 'manuscripts', 'library_id' => $library->id, 'flag' => 'is_autograph']))
            ->assertOk();

        $log = SearchLog::sole();
        $this->assertSame('', $log->query);
        $this->assertSame('manuscripts', $log->type);
        $this->assertSame(['library_id' => [$library->id], 'flags' => ['is_autograph']], $log->filters);
        $this->assertSame(0, $log->results_count);
        $this->assertFalse($log->is_member);
        $this->assertNull($log->clicked_position);
    }

    public function test_bots_prefetches_later_pages_and_bare_browsing_are_not_logged(): void
    {
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])->get(route('search', ['type' => 'manuscripts', 'century' => 11]))->assertOk();
        $this->withHeaders(self::BROWSER + ['Sec-Purpose' => 'prefetch'])->get(route('search', ['type' => 'manuscripts', 'century' => 11]))->assertOk();
        $this->withHeaders(self::BROWSER)->get(route('search', ['type' => 'manuscripts', 'century' => 11, 'page' => 2]))->assertOk();
        $this->withHeaders(self::BROWSER)->get(route('search', ['type' => 'manuscripts']))->assertOk()->assertDontSee('data-search-log', false);

        $this->assertSame(0, SearchLog::count());
    }

    public function test_only_the_first_result_opened_is_recorded(): void
    {
        $log = SearchLog::create(['query' => 'کافی', 'type' => 'works', 'scope' => 'titles_names', 'results_count' => 40]);

        $this->post(route('search.click'), ['log' => $log->id, 'position' => 3])->assertNoContent();
        $this->post(route('search.click'), ['log' => $log->id, 'position' => 1])->assertNoContent();
        $this->assertSame(3, $log->fresh()->clicked_position);

        $old = SearchLog::create(['query' => 'شفا', 'type' => 'works', 'scope' => 'titles_names', 'results_count' => 5, 'created_at' => now()->subDay()]);
        $this->post(route('search.click'), ['log' => $old->id, 'position' => 2])->assertNoContent();
        $this->assertNull($old->fresh()->clicked_position);
    }

    public function test_the_stats_page_shows_frequent_empty_and_unopened_searches(): void
    {
        $admin = User::create(['name' => 'مدیر آمار', 'email' => 'stats-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        foreach ([['کافی', 40, 1], ['کافی', 40, null], ['واژۀ ناپیدا', 0, null], ['بی‌کلیک', 7, null], ['بی‌کلیک', 7, null], ['کافی', 0, null]] as $i => [$q, $n, $pos]) {
            SearchLog::create(['query' => $q, 'type' => 'works', 'scope' => 'titles_names', 'results_count' => $n, 'clicked_position' => $pos,
                'filters' => $q === 'کافی' ? ['century' => $i === 5 ? '2' : '4'] : null]);
        }

        // «کافی» in a century with no work is the filter's doing, not a search that found nothing (step 14.533)
        $this->actingAs($admin)->get(route('admin.search-stats.index'))->assertOk()
            ->assertSeeInOrder(['پرتکرارترین جست‌وجوها', 'کافی', 'جست‌وجوهای بی‌نتیجه', 'واژۀ ناپیدا', 'نتیجه‌دار ولی بی‌کلیک', 'بی‌کلیک'])
            ->assertViewHas('empty', fn ($rows) => $rows->pluck('query')->all() === ['واژۀ ناپیدا'])
            ->assertSee('سده')->assertSee('۵');

        $editor = User::create(['name' => 'ویراستار آمار', 'email' => 'stats-editor@fahares.net', 'password' => 'password123', 'role' => 'editor']);
        $this->actingAs($editor)->get(route('admin.search-stats.index'))->assertForbidden();
    }

    public function test_a_users_searches_are_kept_with_the_account_until_turned_off(): void
    {
        $user = User::create(['name' => 'پژوهشگر سابقه', 'email' => 'history-user@fahares.net', 'password' => 'password123', 'role' => 'user']);
        $user->markEmailAsVerified();
        $search = fn () => $this->actingAs($user)->withHeaders(self::BROWSER)->get(route('search', ['type' => 'manuscripts', 'century' => 11]))->assertOk();

        $search();
        $this->assertSame($user->id, SearchLog::sole()->user_id);

        $this->actingAs($user)->get(route('profile'))->assertOk()->assertSee('سابقۀ جست‌وجو')->assertSee('خاموش کردن');
        $this->actingAs($user)->post(route('profile.search-history'), ['search_history' => 0])->assertRedirect();
        $this->assertFalse($user->fresh()->search_history);
        $this->assertNull(SearchLog::sole()->user_id, 'turning it off detaches the searches kept so far');

        $search();
        $this->assertSame(0, SearchLog::whereNotNull('user_id')->count());
        $this->assertSame(2, SearchLog::where('is_member', true)->count());
    }

    public function test_the_admin_sees_a_users_recent_searches(): void
    {
        $admin = User::create(['name' => 'مدیر سابقه', 'email' => 'history-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $user = User::create(['name' => 'جستجوگر', 'email' => 'history-searcher@fahares.net', 'password' => 'password123', 'role' => 'user']);
        SearchLog::create(['query' => 'تجرید', 'type' => 'works', 'scope' => 'titles_names', 'results_count' => 90, 'user_id' => $user->id, 'is_member' => true, 'clicked_position' => 2]);

        $this->actingAs($admin)->get(route('admin.users.edit', $user))->assertOk()
            ->assertSee('جست‌وجوهای اخیر')->assertSee('تجرید')->assertSee('رتبۀ ۲ باز شد');
        $this->actingAs($admin)->get(route('admin.search-stats.index'))->assertOk()->assertSee('۱ کاربر یکتا');
    }

    public function test_digits_are_latin_and_titles_are_indexed_without_the_article(): void
    {
        $this->assertSame('1189/4', TextNormalizer::normalize('۱۱۸۹/۴'));
        $this->assertSame('1189', TextNormalizer::normalize('١١٨٩'));

        $this->assertSame('کافی الکافی', TextNormalizer::expandVariants('الکافی'));
        $this->assertSame('شفا الشفا', TextNormalizer::expandVariants('الشفاء'));
        $this->assertSame('روضه الروضه بهیه البهیه الروضت البهیت', TextNormalizer::expandVariants('الروضة البهیة'));
        // Too short to carry the article: «الله», «الی»
        $this->assertSame('رساله الی الله', TextNormalizer::expandVariants('رساله الی الله'));
    }
}
