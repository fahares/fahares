<?php

namespace Tests\Feature;

use App\Auth\Permissions;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\User;
use App\Models\Work;
use App\Support\GeoCountry;
use App\Support\PageViews;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Visit stats (backlog item 103) */
class VisitStatsTest extends TestCase
{
    private const BROWSER = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/131.0', 'Accept-Language' => 'fa-IR,fa;q=0.9'];

    private const IP = '203.0.113.47';

    private string $buffer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buffer = sys_get_temp_dir() . '/page-views-test-' . uniqid();
        // No day of the tests is one of the real crawled days, whatever today is
        config(['visits.buffer' => $this->buffer, 'visits.crawled' => []]);
    }

    protected function tearDown(): void
    {
        GeoCountry::fake(null);
        File::deleteDirectory($this->buffer);
        parent::tearDown();
    }

    /** Opens a page as a browser does: it loads the page, runs it and sends its tag back (step 14.473) */
    private function visit(string $url, array $headers = [], string $ip = self::IP): \Illuminate\Testing\TestResponse
    {
        // The test client keeps the headers of earlier requests
        $response = $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders($headers + self::BROWSER)->get($url);
        if ($tag = $this->tag($response)) {
            // The beacon's own referrer is the page; the page's referrer goes in its body
            $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders(['Referer' => $url] + $headers + self::BROWSER)
                ->post($tag['url'], ['v' => $tag['v'], 'r' => $headers['Referer'] ?? ''])->assertNoContent();
        }

        return $response;
    }

    /** The counted page's tag and the beacon's address, or null */
    private function tag(\Illuminate\Testing\TestResponse $response): ?array
    {
        if (! preg_match('~<meta name="fahares-view" content="([^"]+)" data-url="([^"]+)">~', (string) $response->getContent(), $m)) {
            return null;
        }

        return ['v' => html_entity_decode($m[1]), 'url' => html_entity_decode($m[2])];
    }

    public function test_a_page_counts_only_when_the_browser_sends_its_tag_back(): void
    {
        $library = $this->library();
        $page = route('libraries.show', $library);
        $response = $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders(self::BROWSER)->get($page)->assertOk();
        $tag = $this->tag($response);
        $this->assertNotNull($tag, 'a counted page carries its tag');
        $this->assertSame('', $this->noted(), 'a page read and not run is not counted');

        $beacon = fn (string $v, array $headers = []) => $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->withHeaders($headers + self::BROWSER)->post($tag['url'], ['v' => $v, 'r' => 'https://t.me/'])->assertNoContent();
        // A tag changed to another record, a bad signature, or a crawler's beacon
        [$payload, $signature] = explode('.', $tag['v']);
        $fields = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $this->assertCount(7, $fields, 'record, key, signed in, time given, nonce, language, detail');
        $this->assertSame('fa', $fields[5]);
        $fields[1] = (string) ($library->id + 1);
        $forged = rtrim(strtr(base64_encode(json_encode($fields)), '+/', '-_'), '=');
        $beacon($forged . '.' . $signature);
        $beacon($payload . '.0000');
        $beacon($tag['v'], ['User-Agent' => 'Mozilla/5.0 (compatible; bingbot/2.0)']);
        $this->assertSame('', $this->noted());

        $beacon($tag['v']);
        PageViews::flush(true);
        $view = DB::table('page_views')->sole();
        $this->assertSame(['library', (string) $library->id, 't.me'], [$view->type, $view->ref, $view->referrer]);

        // The beacon sets no cookie and opens no session
        $this->flushHeaders()->withHeaders(self::BROWSER)->post($tag['url'], ['v' => $tag['v']])->assertNoContent()->assertCookieMissing(config('session.cookie'));
    }

    public function test_a_tag_sent_again_counts_once_and_an_old_tag_not_at_all(): void
    {
        // The test travels past TAG_LIFETIME; from noon the day does not change on the way (it failed between 23:29 and
        // midnight Tehran time, when the nonce file of «today» was written the day before)
        $this->travelTo(now(PageViews::TIMEZONE)->setTime(12, 0));
        $library = $this->library();
        $page = route('libraries.show', $library);
        $open = fn () => $this->tag($this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders(self::BROWSER)->get($page));
        $beacon = fn (array $tag) => $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->withHeaders(self::BROWSER)->post($tag['url'], ['v' => $tag['v']])->assertNoContent();

        // One tag sent three times, in the same minute and after a load; a second opening of the page is a view of its own
        $first = $open();
        $beacon($first);
        $beacon($first);
        $this->assertSame(1, PageViews::flush(true));
        $beacon($first);
        $this->assertSame(0, PageViews::flush(true), 'a nonce loaded before is not loaded again');
        $second = $open();
        $this->assertNotSame($first['v'], $second['v'], 'each opening has its own tag');
        $beacon($second);
        $this->assertSame(1, PageViews::flush(true));
        $this->assertSame(2, DB::table('page_views')->count());

        // A tag sent back more than half an hour after the page was made
        $old = $open();
        $this->travel(PageViews::TAG_LIFETIME + 60)->seconds();
        $beacon($old);
        $this->assertSame('', $this->noted());

        // A view noted before step 14.474, with no nonce, still loads
        file_put_contents($this->buffer . '/views-200001010000.jsonl', json_encode([PageViews::today(), 'library', (string) $library->id, 'abc', null, false, false]) . "\n");
        $this->assertSame(1, PageViews::flush(true));

        // The nonces of the day before yesterday are deleted
        $stale = $this->buffer . '/seen-' . now(PageViews::TIMEZONE)->subDays(2)->toDateString();
        file_put_contents($stale, "x\n");
        PageViews::flush(true);
        $this->assertFileDoesNotExist($stale);
        $this->assertFileExists($this->buffer . '/seen-' . PageViews::today());
    }

    public function test_landing_pages_are_folded_by_the_group_of_their_referrer(): void
    {
        $work = Work::create(['primary_title' => 'اثر فرود آزمون', 'clean_title' => 'اثر فرود آزمون', 'slug' => 'landing-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 10]);
        $day = now(PageViews::TIMEZONE)->subDays(2)->toDateString();
        $view = fn (string $visitor, ?string $referrer, string $type = 'work', ?string $ref = null) => ['day' => $day, 'type' => $type, 'ref' => $ref ?? (string) $work->id,
            'visitor' => $visitor, 'referrer' => $referrer, 'is_mobile' => false, 'is_member' => false];
        DB::table('page_views')->insert([
            $view('a', 'google.com'), $view('b', 'google.com'), $view('c', 'com.google.android.gm'),
            $view('d', null), $view('e', PageViews::SELF), $view('f', 'accounts.google.com', 'page', 'home'),
        ]);

        $this->artisan('fahares:aggregate-page-views')->assertSuccessful();
        $landing = DB::table('page_view_daily')->where('type', PageViews::LANDING)->orderBy('ref')->pluck('views', 'ref')->all();
        $this->assertSame(["google|work|{$work->id}" => 2, "messaging|work|{$work->id}" => 1], array_map('intval', $landing));

        // Days folded before the landing pages get them from the views still kept
        DB::table('page_view_daily')->where('type', PageViews::LANDING)->delete();
        $this->artisan('fahares:aggregate-page-views', ['--landing' => true])->assertSuccessful();
        $this->assertSame(2, DB::table('page_view_daily')->where('type', PageViews::LANDING)->count());

        $admin = User::create(['name' => 'مدیر فرود', 'email' => 'landing-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'sources']))->assertOk()
            ->assertSeeInOrder(['صفحه‌های فرود', 'اثر فرود آزمون', 'جست‌وجوی Google ۲، ایمیل و پیام‌رسان ۱', '۳']);
    }

    public function test_a_comparison_is_counted_with_its_copies_and_one_copy_from_outside_is_not(): void
    {
        $work = Work::create(['primary_title' => 'اثر مقایسۀ آمار', 'clean_title' => 'اثر مقایسۀ آمار', 'slug' => 'visit-cmp-' . uniqid(), 'volume_number' => 1, 'page_start' => 10]);
        $library = $this->library();
        [$a, $b] = array_map(fn ($n) => Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => (string) (9100 + $n),
            'volume_number' => 1, 'page_start' => 1, 'sequence_number' => $n]), [1, 2]);
        $google = ['Referer' => 'https://www.google.com/'];

        // One copy from outside the site: a light page with a button, not counted
        $start = $this->visit(route('compare', ['ms' => $a->id]), $google)->assertOk()
            ->assertSee('data-compare-start', false)->assertSee('name="ms" value="' . $a->id . '"', false)->assertDontSee('data-compare-column', false);
        $this->assertNull($this->tag($start));
        $this->visit(route('compare', ['ms' => $a->id]))->assertOk()->assertSee('data-compare-start', false);
        $this->assertSame('', $this->noted());

        // From the copy's page it opens at once; two copies open from anywhere, and their order does not matter
        $this->visit(route('compare', ['ms' => $a->id]), ['Referer' => route('manuscripts.show', $a)])->assertOk()->assertSee('data-compare-column', false);
        $this->visit(route('compare', ['ms' => $a->id]), ['Sec-Fetch-Site' => 'same-origin'])->assertOk()->assertSee('data-compare-column', false);
        $this->visit(route('compare', ['ms' => "{$b->id},{$a->id}"]), $google)->assertOk()->assertSee('data-compare-column', false);
        $this->visit(route('compare', ['ms' => "{$a->id},{$b->id}"]), ['Referer' => 'https://t.me/'])->assertOk();
        $this->assertSame(4, PageViews::flush(true));
        $this->assertSame([(string) $a->id, (string) $a->id, "{$a->id},{$b->id}", "{$a->id},{$b->id}"], DB::table('page_views')->orderBy('id')->pluck('detail')->all());
        $this->assertSame(['compare'], DB::table('page_views')->distinct()->pluck('ref')->all(), 'the page keeps its own total');

        $admin = User::create(['name' => 'مدیر مقایسه', 'email' => 'visit-cmp@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'content']))->assertOk()
            ->assertSee('نسخه‌های مقایسه‌شده')->assertSee(route('compare', ['ms' => "{$a->id},{$b->id}"]), false);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'behaviour']))->assertOk()
            ->assertSee('بازه‌های IP پربازدید')->assertSee('203.0.113.0/24');

        // Folded, the counts stay the same
        $before = PageViews::topDetails('compare', PageViews::today());
        $this->travel(1)->days();
        PageViews::aggregate();
        $this->assertSame(2, (int) DB::table('page_view_daily')->where('type', PageViews::DETAIL)->where('ref', "compare|{$a->id},{$b->id}")->value('views'));
        $this->assertEquals($before, PageViews::topDetails('compare', now(PageViews::TIMEZONE)->subDays(2)->toDateString()));
    }

    public function test_the_place_cited_and_the_topic_are_counted(): void
    {
        $source = Source::create(['code' => 'visit-cite-' . uniqid(), 'title' => 'منبع آمار ارجاع', 'short_name' => 'آمار ارجاع', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 90]);
        $topic = array_key_first(config('insights.topics'));
        $this->visit(route('cite.show', ['source' => $source->code]))->assertOk();
        $this->visit(route('insights.topic', $topic))->assertOk();
        $this->assertSame(2, PageViews::flush(true));
        $this->assertSame([$source->code, $topic], DB::table('page_views')->orderBy('id')->pluck('detail')->all());

        $admin = User::create(['name' => 'مدیر ارجاع', 'email' => 'visit-cite@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'content']))->assertOk()
            ->assertSeeInOrder(['ارجاع‌های بازشده', 'آمار ارجاع', 'موضوع‌های بینش‌ها', config("insights.topics.$topic.name")]);
    }

    private function noted(): string
    {
        return implode('', array_map('file_get_contents', glob($this->buffer . '/views-*') ?: []));
    }

    private function library(): Library
    {
        return Library::create(['name' => 'کتابخانۀ آزمایشی بازدید', 'city' => 'قم', 'slug' => 'visit-library-' . uniqid()]);
    }

    public function test_a_page_view_is_noted_after_the_response_with_its_address_and_loaded_later(): void
    {
        $library = $this->library();

        $this->visit(route('libraries.show', $library), ['Referer' => 'https://www.google.com/search?q=x'])->assertOk();
        $this->visit(route('libraries.show', $library), [
            'Referer' => route('home'),
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Mobile Safari/537.36',
        ])->assertOk();

        // Noted in the buffer, not yet in the table
        $this->assertSame(0, DB::table('page_views')->count());
        $this->assertSame(2, PageViews::flush(true));

        $views = DB::table('page_views')->orderBy('id')->get();
        $this->assertCount(2, $views);
        $this->assertSame(['library', (string) $library->id, 'google.com', 0, 0],
            [$views[0]->type, $views[0]->ref, $views[0]->referrer, (int) $views[0]->is_mobile, (int) $views[0]->is_member]);
        $this->assertSame([PageViews::SELF, 1], [$views[1]->referrer, (int) $views[1]->is_mobile]);
        $this->assertMatchesRegularExpression('~^[0-9a-f]{16}$~', $views[0]->visitor);
        $this->assertNotSame($views[0]->visitor, $views[1]->visitor, 'another browser is another visitor');
        // the address is kept since step 14.813
        $this->assertSame([self::IP, self::IP], $views->pluck('ip')->all());
        $this->assertSame('', $this->noted(), 'the loaded files are removed');
    }

    public function test_bots_prefetches_scripts_the_panel_and_failed_pages_are_not_counted(): void
    {
        $library = $this->library();
        $admin = User::create(['name' => 'مدیر بازدید', 'email' => 'visit-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $page = route('libraries.show', $library);

        $this->visit($page, ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])->assertOk();
        $this->visit($page, ['User-Agent' => 'curl/8.5.0'])->assertOk();
        $this->visit($page, ['Accept-Language' => ''])->assertOk();
        $this->visit($page, ['Sec-Purpose' => 'prefetch'])->assertOk();
        $this->visit($page, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->visit($page, [], '127.0.0.1')->assertOk();
        $this->visit(route('libraries.show', 999999999))->assertNotFound();
        $this->actingAs($admin);
        $this->visit(route('admin.visit-stats.index'))->assertOk();

        $this->assertSame('', $this->noted());
    }

    public function test_a_visitor_is_the_same_within_a_day_and_another_the_next_day(): void
    {
        $library = $this->library();
        $page = route('libraries.show', $library);

        $this->travelTo(now(PageViews::TIMEZONE)->setTime(10, 0));
        $this->visit($page)->assertOk();
        $this->visit($page)->assertOk();
        $this->visit($page, [], '198.51.100.9')->assertOk();
        $this->travel(1)->days();
        $this->visit($page)->assertOk();
        PageViews::flush(true);

        $visitors = DB::table('page_views')->orderBy('id')->pluck('visitor');
        $this->assertSame($visitors[0], $visitors[1]);
        $this->assertNotSame($visitors[0], $visitors[2]);
        $this->assertNotSame($visitors[0], $visitors[3], 'the salt changes each day');
        $this->assertSame([basename(glob($this->buffer . '/salt-*')[0])], ['salt-' . PageViews::today()], 'the past day\'s salt is deleted');
    }

    public function test_the_nightly_command_folds_the_past_days_and_keeps_the_single_views(): void
    {
        $day = fn (int $ago) => now(PageViews::TIMEZONE)->subDays($ago)->toDateString();
        $view = fn (int $ago, string $type, string $ref, string $visitor, ?string $referrer = null, bool $mobile = false) => [
            'day' => $day($ago), 'type' => $type, 'ref' => $ref, 'visitor' => $visitor, 'referrer' => $referrer, 'is_mobile' => $mobile, 'is_member' => false];
        DB::table('page_views')->insert([
            $view(40, 'work', '7', 'a'),
            $view(2, 'work', '7', 'a', 'google.com'),
            $view(2, 'work', '7', 'a', PageViews::SELF),
            $view(2, 'work', '7', 'b', null, true),
            $view(2, 'manuscript', '9', 'b', PageViews::SELF, true),
            $view(1, 'work', '7', 'c'),
            $view(0, 'work', '7', 'd'),
        ]);

        $this->artisan('fahares:aggregate-page-views')->assertSuccessful();

        $daily = fn (int $ago, string $type, string $ref) => DB::table('page_view_daily')->where('day', $day($ago))->where('type', $type)->where('ref', $ref)->first();
        $this->assertSame([3, 2], [(int) $daily(2, 'work', '7')->views, (int) $daily(2, 'work', '7')->visitors]);
        $this->assertSame([4, 2], [(int) $daily(2, PageViews::SITE, '')->views, (int) $daily(2, PageViews::SITE, '')->visitors]);
        $this->assertSame(2, (int) $daily(2, '_device', 'mobile')->views);
        $this->assertSame(1, (int) $daily(2, '_referrer', 'google.com')->views);
        $this->assertSame(2, (int) $daily(2, '_referrer', PageViews::SELF)->views);
        $this->assertSame(1, (int) $daily(40, 'work', '7')->views);
        $this->assertNull($daily(0, 'work', '7'), 'today is not over');
        $this->assertSame(7, DB::table('page_views')->count(), 'the single views stay (step 14.813)');

        // Run again, nothing is counted twice; the record's total adds today's single views
        $this->artisan('fahares:aggregate-page-views')->assertSuccessful();
        $this->assertSame(3, (int) $daily(2, 'work', '7')->views);
        $this->assertSame(6, PageViews::total('work', '7'));
    }

    public function test_the_stats_page_shows_trend_referrers_and_top_records_to_those_allowed(): void
    {
        $work = Work::create(['primary_title' => 'اثر پربازدید آزمون', 'clean_title' => 'اثر پربازدید آزمون', 'slug' => 'visit-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 10]);
        $today = PageViews::today();
        DB::table('page_views')->insert([
            ['day' => $today, 'type' => 'work', 'ref' => (string) $work->id, 'visitor' => 'a', 'referrer' => 'google.com', 'is_mobile' => true, 'is_member' => false],
            ['day' => $today, 'type' => 'work', 'ref' => (string) $work->id, 'visitor' => 'b', 'referrer' => 'example.org', 'is_mobile' => false, 'is_member' => true],
            ['day' => $today, 'type' => 'source_page', 'ref' => 'monzavi/5/3366', 'visitor' => 'a', 'referrer' => null, 'is_mobile' => true, 'is_member' => false],
            ['day' => $today, 'type' => 'work', 'ref' => (string) $work->id, 'visitor' => 'c', 'referrer' => 'com.google.android.gm', 'is_mobile' => true, 'is_member' => false],
            ['day' => $today, 'type' => 'page', 'ref' => 'home', 'visitor' => 'c', 'referrer' => 'accounts.google.com', 'is_mobile' => true, 'is_member' => true],
        ]);

        $admin = User::create(['name' => 'مدیر بازدید', 'email' => 'visit-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.visit-stats.index'))->assertOk()
            ->assertSee('بازدید در هر روز')
            ->assertSee('جست‌وجوی Google')->assertSee('data-visit-chart', false)
            ->assertSee(route('admin.search-stats.index', ['days' => 30]), false);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'sources']))->assertOk()->assertSee('example.org')
            // Gmail is mail, not a search; the way back from signing in with Google is no way into the site
            ->assertSee('ایمیل و پیام‌رسان')->assertSee('Gmail (برنامه)')->assertDontSee('accounts.google.com')
            ->assertSee('۱ بازدید دیگر با کلیک درون خود سایت');
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'content']))->assertOk()
            ->assertSeeInOrder(['پربازدیدترین آثار', 'اثر پربازدید آزمون', 'صفحه‌های منبع پربازدید', 'ج ۵، ص ۳۳۶۶']);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'content', 'kind' => 'work']))->assertOk()
            ->assertSee('اثر پربازدید آزمون')->assertDontSee('ج ۵، ص ۳۳۶۶');
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertSee(route('admin.visit-stats.index'), false);
        // The record's page tells its admins its views
        $this->actingAs($admin)->get(route('works.show', $work))->assertSee('۳ بازدید');

        $editor = User::create(['name' => 'ویراستار بازدید', 'email' => 'visit-editor@fahares.net', 'password' => 'password123', 'role' => 'editor']);
        $this->actingAs($editor)->get(route('admin.visit-stats.index'))->assertForbidden();
        $this->actingAs($editor)->get(route('works.show', $work))->assertDontSee('۳ بازدید');

        Permissions::save(['editor' => array_merge(Permissions::defaults()['editor'], ['visits.stats'])]);
        $this->actingAs($editor)->get(route('admin.visit-stats.index'))->assertOk();
    }

    public function test_the_language_of_a_view_is_noted_and_an_arabic_page_counts_as_the_page_itself(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $work = Work::create(['primary_title' => 'اثر زبان بازدید', 'clean_title' => 'اثر زبان بازدید', 'slug' => 'visit-lang-' . uniqid(), 'volume_number' => 1, 'page_start' => 10]);
        $key = rawurlencode($work->getRouteKey());

        $this->visit('/fa/works/' . $key)->assertOk();
        $arabic = $this->visit('/ar/works/' . $key, ['Accept-Language' => 'ar'])->assertOk();
        $this->assertNotNull($this->tag($arabic), 'an Arabic page carries its tag');
        $this->assertSame(2, PageViews::flush(true));

        $views = DB::table('page_views')->orderBy('id')->get();
        $this->assertSame(['work', 'work'], $views->pluck('type')->all());
        $this->assertSame([(string) $work->id, (string) $work->id], $views->pluck('ref')->all(), 'one record in both languages');
        $this->assertSame(['fa', 'ar'], $views->pluck('locale')->all());

        $rows = collect(PageViews::dayRows(PageViews::today()));
        $this->assertSame(2, (int) $rows->where('type', 'work')->where('ref', (string) $work->id)->sole()['views']);
        $this->assertSame(['ar' => 1, 'fa' => 1], $rows->where('type', '_locale')->pluck('views', 'ref')->sort()->all());
    }

    public function test_a_tag_made_before_the_language_was_added_counts_as_the_default_language(): void
    {
        $library = $this->library();
        $page = route('libraries.show', $library);
        $tag = $this->tag($this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders(self::BROWSER)->get($page));
        [$payload] = explode('.', $tag['v']);
        $fields = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $sign = fn (array $f) => ($p = rtrim(strtr(base64_encode(json_encode($f)), '+/', '-_'), '=')) . '.' . substr(hash_hmac('sha256', 'page-view|' . $p, (string) config('app.key')), 0, 20);
        $send = fn (string $v) => $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders(self::BROWSER)->post($tag['url'], ['v' => $v])->assertNoContent();

        $old = array_slice($fields, 0, 5);
        $send($sign($old));
        // A language that is not supported falls back to the default
        $odd = $fields;
        $odd[4] = 'abcdef123456';
        $odd[5] = 'xx';
        $send($sign($odd));
        $this->assertSame(2, PageViews::flush(true));
        $this->assertSame(['fa', 'fa'], DB::table('page_views')->pluck('locale')->all());

        // A view loaded from a file made before the column has none, and counts as the default
        file_put_contents($this->buffer . '/views-200001010000.jsonl', json_encode([PageViews::today(), 'library', (string) $library->id, 'abc', null, false, false, 'nonce-old']) . "\n");
        $this->assertSame(1, PageViews::flush(true));
        $this->assertNull(DB::table('page_views')->orderByDesc('id')->value('locale'));
        $this->assertSame(['fa' => 3], collect(PageViews::dayRows(PageViews::today()))->where('type', '_locale')->pluck('views', 'ref')->all());
    }

    public function test_the_panel_shows_the_language_breakdown_only_when_there_is_more_than_one(): void
    {
        $today = PageViews::today();
        $row = fn ($locale) => ['day' => $today, 'type' => 'page', 'ref' => 'home', 'visitor' => 'a', 'referrer' => null, 'is_mobile' => false, 'is_member' => false, 'locale' => $locale];
        $admin = User::create(['name' => 'مدیر زبان', 'email' => 'visit-lang@fahares.net', 'password' => 'password123', 'role' => 'admin']);

        DB::table('page_views')->insert([$row('fa'), $row(null)]);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'audience']))->assertOk()->assertDontSee('زبان صفحه');

        DB::table('page_views')->insert([$row('ar')]);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'audience']))->assertOk()->assertSee('زبان صفحه')->assertSee('العربية');
    }

    public function test_the_visitors_country_is_noted_from_the_address(): void
    {
        GeoCountry::fake(fn (string $ip) => ['5.1.2.3' => 'IQ', '203.0.113.47' => 'IR'][$ip] ?? null);
        $library = $this->library();
        $page = route('libraries.show', $library);

        $this->visit($page)->assertOk();
        $this->visit($page, [], '5.1.2.3')->assertOk();
        $this->visit($page, [], '198.51.100.9')->assertOk();
        // through Cloudflare its own header is taken; a request straight to the host cannot forge it
        $this->visit($page, ['CF-Connecting-IP' => '5.1.2.3', 'CF-IPCountry' => 'SA'], '173.245.48.10')->assertOk();
        $this->visit($page, ['CF-Connecting-IP' => '5.1.2.3', 'CF-IPCountry' => 'SA'])->assertOk();
        $this->assertSame(5, PageViews::flush(true));

        $this->assertSame(['IR', 'IQ', null, 'SA', 'IR'], DB::table('page_views')->orderBy('id')->pluck('country')->all());
        $this->assertSame(['' => 1, 'IQ' => 1, 'IR' => 2, 'SA' => 1], collect(PageViews::dayRows(PageViews::today()))->where('type', '_country')->pluck('views', 'ref')->sortKeys()->all());

        // a line written before the country was added loads with none
        file_put_contents($this->buffer . '/views-200001010000.jsonl', json_encode([PageViews::today(), 'library', (string) $library->id, 'abc', null, false, false, 'nonce-nine', 'fa']) . "\n");
        $this->assertSame(1, PageViews::flush(true));
        $this->assertNull(DB::table('page_views')->orderByDesc('id')->value('country'));
    }

    public function test_without_the_database_the_country_is_unknown(): void
    {
        config(['services.geoip.database' => '/nonexistent/geoip-' . uniqid() . '.mmdb']);
        $this->assertNull(GeoCountry::ofIp('5.1.2.3'));
        $this->assertFalse(GeoCountry::available());
        $this->visit(route('libraries.show', $this->library()))->assertOk();
        $this->assertSame(1, PageViews::flush(true));
        $this->assertNull(DB::table('page_views')->value('country'));
    }

    public function test_the_panel_names_the_countries_in_persian(): void
    {
        $today = PageViews::today();
        $row = fn ($country) => ['day' => $today, 'type' => 'page', 'ref' => 'home', 'visitor' => 'a', 'referrer' => null, 'is_mobile' => false, 'is_member' => false, 'locale' => 'fa', 'country' => $country];
        DB::table('page_views')->insert([$row('IR'), $row('IR'), $row('IQ'), $row(null)]);
        $admin = User::create(['name' => 'مدیر کشور', 'email' => 'visit-country@fahares.net', 'password' => 'password123', 'role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'audience']))->assertOk()
            ->assertSee('کشور بازدیدکننده')->assertSeeInOrder(['ایران', 'عراق', 'نامعلوم'])->assertSee('IP Geolocation by DB-IP');
    }

    /** A page opened with these fields in its beacon; returns the tag */
    private function beacon(string $page, array $fields, array $headers = []): array
    {
        $headers += self::BROWSER;
        $tag = $this->tag($this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders($headers)->get($page));
        $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders($headers)->post($tag['url'], ['v' => $tag['v']] + $fields)->assertNoContent();

        return $tag;
    }

    public function test_the_browsers_facts_and_the_reading_time_are_kept(): void
    {
        $page = route('libraries.show', $this->library());
        $reader = str_repeat('ab', 8);
        $tag = $this->beacon($page, ['i' => $reader, 's' => str_repeat('cd', 8), 'w' => 1920, 'c' => 'telegram||نوروز<b>']);
        $this->beacon($page, ['i' => "x' OR 1", 's' => 'short', 'w' => -5], ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Version/18.0 Mobile/15E148 Safari/604.1']);
        // Sent each time the page is hidden, the whole time so far; the greatest stands, and never more than the page's age
        $leave = fn (string $v, int $t, int $d) => $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders(self::BROWSER)
            ->post($tag['url'], ['v' => $v, 't' => $t, 'd' => $d])->assertNoContent();
        $leave($tag['v'], 40, 70);
        $leave($tag['v'], 12, 90);
        $leave($tag['v'] . 'x', 55, 99);

        $this->assertSame(2, PageViews::flush(true), 'a page left is not another view');
        [$first, $second] = DB::table('page_views')->orderBy('id')->get()->all();
        $this->assertSame([$reader, str_repeat('cd', 8), 'Firefox', 'Linux', 1920, 'telegram||نوروزb', 40, 90],
            [$first->reader, $first->session, $first->browser, $first->os, (int) $first->screen, $first->campaign, (int) $first->seconds, (int) $first->scroll]);
        $this->assertSame([null, null, 'Safari', 'iOS', null, null, null], [$second->reader, $second->session, $second->browser, $second->os, $second->screen, $second->campaign, $second->seconds]);
        $leave($tag['v'], 86400, 100);
        PageViews::flush(true);
        $this->assertLessThanOrEqual(120, (int) DB::table('page_views')->orderBy('id')->value('seconds'));
        $this->assertSame([], glob($this->buffer . '/leave-*'));

        $admin = User::create(['name' => 'مدیر رفتار', 'email' => 'visit-facts@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'behaviour']))->assertOk()->assertSee('نشست تک‌صفحه‌ای');
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'audience']))->assertOk()->assertSee('Firefox')->assertSee('iOS')->assertSee('از ۱ مرورگر');
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['tab' => 'sources']))->assertOk()->assertSee('telegram / نوروزb');
    }

    public function test_a_reader_who_comes_back_another_day_is_known(): void
    {
        $row = fn (int $ago, string $reader) => ['day' => now(PageViews::TIMEZONE)->subDays($ago)->toDateString(), 'type' => 'page', 'ref' => 'home', 'visitor' => "v$ago", 'reader' => $reader];
        DB::table('page_views')->insert([$row(40, 'reader-a'), $row(1, 'reader-a'), $row(1, 'reader-b'), $row(1, 'reader-b'), $row(0, 'reader-c'), $row(40, 'reader-d')]);
        $report = new \App\Support\VisitReport(\App\Support\VisitPeriod::fromRequest(request()));
        $this->assertSame(['all' => 3, 'returning' => 1], $report->readers());
    }

    public function test_the_readers_of_crawled_days_are_estimated_and_their_shares_left_out(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-10 12:00', PageViews::TIMEZONE));
        config(['visits.crawled' => [['2026-12-05', '2026-12-06']], 'visits.crawled_base' => ['2026-12-01', '2026-12-04']]);
        $rows = [];
        foreach (range(1, 9) as $d) {
            $crawled = in_array($d, [5, 6], true);
            foreach ([[PageViews::SITE, '', $crawled ? 9000 : 200, $crawled ? 8000 : 80], ['_device', 'mobile', 100, 40], ['_device', 'desktop', $crawled ? 8900 : 100, 40],
                ['_country', $crawled ? 'US' : 'IR', $crawled ? 9000 : 200, 80]] as [$type, $ref, $views, $visitors]) {
                $rows[] = ['day' => "2026-12-0$d", 'type' => $type, 'ref' => $ref, 'views' => $views, 'visitors' => $visitors];
            }
        }
        DB::table('page_view_daily')->insert($rows);
        $period = \App\Support\VisitPeriod::fromRequest(\Illuminate\Http\Request::create('/?from=' . urlencode(\App\Support\Jalali::format(now()->parse('2026-12-04'), 'y/M/d')) . '&to=' . urlencode(\App\Support\Jalali::format(now()->parse('2026-12-07'), 'y/M/d'))));
        $this->assertSame(['2026-12-04', '2026-12-07'], [$period->since(), $period->until()]);

        $report = new \App\Support\VisitReport($period);
        $this->assertSame([200, 200, 200, 200], array_column($report->daily(), 'views'));
        $this->assertSame([false, true, true, false], array_column($report->daily(), 'estimated'));
        $this->assertSame(['IR' => 400], $report->breakdown('_country')->all());
        $raw = new \App\Support\VisitReport($period, true);
        $this->assertSame([200, 9000, 9000, 200], array_column($raw->daily(), 'views'));

        $admin = User::create(['name' => 'مدیر برآورد', 'email' => 'visit-estimate@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        foreach (array_keys(\App\Http\Controllers\Admin\VisitStatsController::TABS) as $tab) {
            $this->actingAs($admin)->get(route('admin.visit-stats.index', ['days' => 7, 'tab' => $tab]))->assertOk()->assertSee('برآورد');
            $this->actingAs($admin)->get(route('admin.visit-stats.index', ['days' => 1, 'tab' => $tab, 'raw' => 1]))->assertOk();
        }
        // Three whole days against the three before them, one of each side estimated: the whole is compared
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['from' => \App\Support\Jalali::format(now()->parse('2026-12-07'), 'y/M/d')]))->assertOk()->assertSee('درصدها در برابر');
        $this->actingAs($admin)->get(route('admin.visit-stats.index', ['days' => 365]))->assertOk()->assertSee('مقایسه نمی‌شود');
    }

    public function test_the_filters_count_only_the_views_they_let_through(): void
    {
        $work = Work::create(['primary_title' => 'اثر فیلتر آزمون', 'clean_title' => 'اثر فیلتر آزمون', 'slug' => 'visit-filter-' . uniqid(), 'volume_number' => 1, 'page_start' => 10]);
        $row = fn (int $ago, string $visitor, array $more = []) => $more + ['day' => now(PageViews::TIMEZONE)->subDays($ago)->toDateString(), 'type' => 'page', 'ref' => 'home', 'visitor' => $visitor . $ago,
            'referrer' => null, 'is_mobile' => false, 'is_member' => false, 'locale' => 'fa', 'country' => 'IR', 'noted_at' => now('UTC')->subDays($ago)->subMinutes(10)->startOfMinute()];
        DB::table('page_views')->insert([
            // Came from Google and went on inside the site: both views are of this way in
            $row(0, 'a', ['referrer' => 'google.com', 'type' => 'work', 'ref' => (string) $work->id]), $row(0, 'a', ['referrer' => PageViews::SELF]),
            $row(0, 'b', ['country' => 'IQ', 'is_mobile' => true, 'locale' => 'ar']), $row(0, 'c', ['country' => null, 'is_member' => true, 'locale' => null]),
            $row(1, 'a', ['type' => 'work', 'ref' => (string) $work->id]), $row(1, 'd', ['type' => 'work', 'ref' => (string) $work->id]),
        ]);
        PageViews::aggregate();
        $views = function (array $query) {
            $request = \Illuminate\Http\Request::create('/', 'GET', $query);
            $report = new \App\Support\VisitReport(\App\Support\VisitPeriod::fromRequest($request), false, \App\Support\VisitFilter::fromRequest($request));
            $this->assertSame($report->totals()['views'], $report->kinds()->sum(), json_encode($query));

            return $report->totals()['views'];
        };
        $this->assertSame([6, 2, 1, 1, 1, 1, 5, 1, 3, 1], array_map($views, [[], ['source' => 'google'], ['country' => 'IQ'], ['country' => 'unknown'], ['device' => 'mobile'], ['member' => 'member'],
            ['locale' => 'fa'], ['locale' => 'ar'], ['page' => "work|{$work->id}"], ['page' => "work|{$work->id}", 'source' => 'google']]));
        $this->assertSame(6, $views(['country' => "' OR 1", 'source' => 'x', 'page' => 'no|1', 'device' => ['mobile']]), 'what is not known is no filter');

        $admin = User::create(['name' => 'مدیر فیلتر', 'email' => 'visit-filter@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin);
        foreach (array_keys(\App\Http\Controllers\Admin\VisitStatsController::TABS) as $tab) {
            $this->get(route('admin.visit-stats.index', ['tab' => $tab, 'source' => 'google', 'country' => 'IR', 'days' => 7]))->assertOk()->assertSee('حذف فیلترها');
        }
        $page = ['page' => "work|{$work->id}"];
        $this->get(route('admin.visit-stats.index', $page))->assertOk()->assertSee('گزارش یک صفحه')->assertSee('اثر فیلتر آزمون')->assertSee('از آغاز آمار: ۳');
        $this->get(route('admin.visit-stats.index', ['page' => 'work|999999999']))->assertOk();
        $this->get(route('admin.visit-stats.index', ['tab' => 'content']))->assertOk()->assertSee(e(route('admin.visit-stats.index', $page)), false);
        $this->get(route('works.show', $work))->assertSee(e(route('admin.visit-stats.index', $page)), false);
        $this->get(route('admin.visit-stats.index', ['tab' => 'live']))->assertOk()->assertSee('بازدیدکننده در ۳۰ دقیقۀ اخیر، با ۴ بازدید');
    }

    public function test_a_filter_leaves_crawled_days_out_unless_it_leaves_the_crawlers_out(): void
    {
        $day = now(PageViews::TIMEZONE)->subDays(1)->toDateString();
        config(['visits.crawled' => [[$day, $day]]]);
        $row = fn (string $day, string $visitor, bool $mobile) => ['day' => $day, 'type' => 'page', 'ref' => 'home', 'visitor' => $visitor, 'is_mobile' => $mobile, 'country' => 'IR'];
        DB::table('page_views')->insert([$row($day, 'a', false), $row($day, 'b', true), $row(PageViews::today(), 'c', false), $row(PageViews::today(), 'd', true)]);
        $daily = function (array $query, bool $raw = false) {
            $request = \Illuminate\Http\Request::create('/', 'GET', $query + ['days' => 7]);

            return array_slice(array_column((new \App\Support\VisitReport(\App\Support\VisitPeriod::fromRequest($request), $raw, \App\Support\VisitFilter::fromRequest($request)))->daily(), 'views'), -2);
        };
        $this->assertSame([null, 2], $daily(['country' => 'IR']));
        $this->assertSame([2, 2], $daily(['country' => 'IR'], true));
        $this->assertSame([1, 1], $daily(['device' => 'mobile']));
    }

    /** Step 14.903 */
    public function test_a_click_on_a_download_of_the_open_data_is_counted_once_an_opening(): void
    {
        GeoCountry::fake(fn () => 'IR');
        $open = function (string $url) {
            $response = $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders(self::BROWSER)->get($url)->assertOk();

            return [$this->tag($response), $response];
        };
        $click = fn (array $tag, string $item, array $more = [], array $headers = []) => $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => self::IP])
            ->withHeaders($headers + self::BROWSER)->post($tag['url'], ['v' => $tag['v'], 'f' => $item] + $more)->assertNoContent();

        [$first, $page] = $open(route('open-data'));
        foreach (['github', 'zenodo', ...array_keys(config('open-data.files'))] as $item) {
            $page->assertSee('data-download="' . $item . '"', false);
        }
        $reader = ['i' => '0123456789abcdef'];
        $click($first, 'csv', $reader);
        $click($first, 'csv', $reader);
        $click($first, 'sqlite', $reader);
        $click($first, 'github', $reader);
        // The same browser on another opening of the page
        $click($open(route('open-data'))[0], 'csv', $reader);
        // No such file, a bad tag, a crawler, and the tag of another page
        $click($first, 'exe');
        $click(['v' => $first['v'] . '0'] + $first, 'jsonl');
        $click($first, 'jsonl', [], ['User-Agent' => 'Mozilla/5.0 (compatible; bingbot/2.0)']);
        $click($open(route('about'))[0], 'jsonl');

        $this->assertSame(['csv', 'csv', 'github', 'sqlite'], DB::table('download_clicks')->orderBy('item')->pluck('item')->all());
        $this->assertSame([config('open-data.release'), 'IR', $reader['i']], array_values((array) DB::table('download_clicks')->select('release', 'country', 'reader')->first()));
        $this->assertSame('', $this->noted(), 'a click is no view');

        $admin = User::create(['name' => 'مدیر دانلود', 'email' => 'visit-downloads@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        foreach ([['tab' => 'content'], ['page' => 'page|open-data']] as $query) {
            $this->actingAs($admin)->get(route('admin.visit-stats.index', $query))->assertOk()
                ->assertSee('۳ کلیک روی پرونده‌ها، از حدود ۱ نفر')->assertSeeInOrder(['کلیک روی هر پیوند', 'CSV', 'کشور دانلودکنندگان', 'ایران']);
        }
    }

    public function test_the_workbook_holds_the_tables(): void
    {
        $library = $this->library();
        DB::table('page_views')->insert(['day' => PageViews::today(), 'type' => 'library', 'ref' => (string) $library->id, 'visitor' => 'a', 'referrer' => 'google.com', 'country' => 'IR']);
        $admin = User::create(['name' => 'مدیر اکسل', 'email' => 'visit-xlsx@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $file = tempnam(sys_get_temp_dir(), 'visit-xlsx');
        file_put_contents($file, $this->actingAs($admin)->get(route('admin.visit-stats.export', ['days' => 7, 'country' => 'IR']))->assertOk()->streamedContent());
        $reader = new \OpenSpout\Reader\XLSX\Reader;
        $reader->open($file);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        unlink($file);
        $this->assertSame(['گزارش', 'روزها', 'راه‌های ورود', 'سایت‌های ارجاع‌دهنده', 'صفحه‌های فرود', 'صفحه‌ها', 'کشورها', 'دستگاه و کاربر', 'مرورگر و سیستم‌عامل', 'مسیرها', 'ساعت دستگاه', 'ساعت‌ها'], array_keys($sheets));
        $this->assertContains(['کشور', 'ایران'], $sheets['گزارش']);
        $this->assertSame(['کتابخانه‌ها', $library->display_name, route('libraries.show', $library), 1, 1], $sheets['صفحه‌ها'][1]);

        $editor = User::create(['name' => 'ویراستار اکسل', 'email' => 'visit-xlsx-ed@fahares.net', 'password' => 'password123', 'role' => 'editor']);
        $this->actingAs($editor)->get(route('admin.visit-stats.export'))->assertForbidden();
    }

    public function test_the_paths_of_the_visits(): void
    {
        $library = $this->library();
        $at = now('UTC')->startOfMinute();
        $day = PageViews::today();
        $visit = function (string $session, array $pages, array $more = []) use ($at, $day) {
            foreach ($pages as [$type, $ref]) {
                DB::table('page_views')->insert($more + ['day' => $day, 'type' => $type, 'ref' => (string) $ref, 'visitor' => $session, 'session' => $session, 'country' => 'IR', 'noted_at' => $at]);
            }
        };
        // The library is loaded twice: one step; a second search is a step
        $visit('a', [['page', 'home'], ['search', 'works'], ['search', 'works'], ['library', $library->id], ['library', $library->id], ['page', 'home']]);
        $visit('b', [['search', 'works']], ['country' => 'IQ']);
        $visit('c', [['library', $library->id], ['search', 'works']]);
        DB::table('page_views')->insert(['day' => $day, 'type' => 'page', 'ref' => 'home', 'visitor' => 'd']); // no session
        $report = function (array $query) {
            $request = \Illuminate\Http\Request::create('/', 'GET', $query + ['days' => 7]);

            return new \App\Support\VisitReport(\App\Support\VisitPeriod::fromRequest($request), false, \App\Support\VisitFilter::fromRequest($request));
        };
        $this->assertEquals(['search' => ['' => 2, 'search' => 1, 'library' => 1], 'page' => ['' => 1, 'search' => 1], 'library' => ['page' => 1, 'search' => 1]], $report([])->paths());
        $this->assertSame(['n' => 3, 'found' => 1, 'searches' => 4, 'opened' => 1, 'ended' => 2], $report([])->searching());
        $this->assertSame(1, $report(['country' => 'IQ'])->searching()['n']);
        $page = $report(['page' => "library|{$library->id}"]);
        $this->assertSame([['search', 'works', 1]], $page->beside('from', 5)->map(fn ($row) => array_values((array) $row))->all());
        $this->assertEqualsCanonicalizing(['page', 'search'], $page->beside('to', 5)->pluck('type')->all());

        $this->actingAs(User::create(['name' => 'مدیر مسیر', 'email' => 'visit-paths@fahares.net', 'password' => 'password123', 'role' => 'admin']));
        $this->get(route('admin.visit-stats.index', ['tab' => 'paths']))->assertOk()->assertSee('data-visit-paths', false)->assertSee('۴ بار جست‌وجو');
        $this->get(route('admin.visit-stats.index', ['tab' => 'paths', 'country' => 'FR']))->assertOk()->assertDontSee('data-visit-paths', false);
        $this->get(route('admin.visit-stats.index', ['page' => "library|{$library->id}"]))->assertOk()->assertSee('پس از این صفحه');
    }

    public function test_the_map_shows_the_countries_of_the_views(): void
    {
        foreach (['IR', 'IR', 'BH', null] as $i => $country) {
            DB::table('page_views')->insert(['day' => PageViews::today(), 'type' => 'page', 'ref' => 'home', 'visitor' => "m$i", 'country' => $country]);
        }
        foreach (['IR', 'IQ', 'BH', 'QA', 'KW', 'PS', 'LB', 'SG', 'HK', 'XK', 'FR', 'NO'] as $code) {
            $this->assertTrue(\App\Support\WorldMap::has($code), $code);
        }
        $this->assertFalse(\App\Support\WorldMap::has(''));
        $this->actingAs(User::create(['name' => 'مدیر نقشه', 'email' => 'visit-map@fahares.net', 'password' => 'password123', 'role' => 'admin']));
        $this->get(route('admin.visit-stats.index', ['tab' => 'audience', 'days' => 7]))->assertOk()->assertSee('data-visit-map', false)
            ->assertSee('<title>ایران: ۲ بازدید</title>', false)->assertSee('<title>بحرین: ۱ بازدید</title>', false)
            ->assertSee('۱ بازدید کشور نامعلوم دارند.')->assertDontSee('<title>عراق', false)
            ->assertSee(e(route('admin.visit-stats.index', ['country' => 'IR', 'tab' => 'audience', 'days' => 7])), false);
    }

    public function test_views_of_days_without_countries_are_of_no_known_country(): void
    {
        $row = fn (string $type, string $ref, int $views, int $ago) => ['day' => now(PageViews::TIMEZONE)->subDays($ago)->toDateString(), 'type' => $type, 'ref' => $ref, 'views' => $views, 'visitors' => $views];
        DB::table('page_view_daily')->insert([$row(PageViews::SITE, '', 10, 3), $row(PageViews::SITE, '', 5, 2), $row('_country', 'IR', 4, 2), $row('_country', '', 1, 2)]);
        $request = \Illuminate\Http\Request::create('/', 'GET', ['days' => 7]);
        $report = new \App\Support\VisitReport(\App\Support\VisitPeriod::fromRequest($request));
        $this->assertSame(['' => 11, 'IR' => 4], $report->breakdown('_country')->all());
    }

    public function test_the_clock_of_the_device_is_kept_beside_the_country_of_the_address(): void
    {
        $this->assertSame(['IR', 'IR', 'IN', '', null, null], array_map(PageViews::zoneCountry(...), ['Asia/Tehran', 'Iran', 'Asia/Calcutta', 'UTC', 'Mars/Base', "Asia/Tehran' --"]));

        $page = route('libraries.show', $this->library());
        $this->beacon($page, ['z' => 'Asia/Tehran']);
        $this->beacon($page, ['z' => '<b>x</b>']);
        $this->beacon($page, []);
        $this->assertSame(3, PageViews::flush(true));
        $this->assertEqualsCanonicalizing(['Asia/Tehran', null, null], DB::table('page_views')->pluck('zone')->all());
        DB::table('page_views')->delete();

        foreach ([['Asia/Tehran', 'DE', 3], ['Iran', 'DE', 1], ['Europe/Berlin', 'DE', 4], ['Asia/Tehran', 'IR', 5], ['UTC', null, 1], [null, 'US', 7]] as [$zone, $country, $n]) {
            for ($i = 0; $i < $n; $i++) {
                DB::table('page_views')->insert(['day' => PageViews::today(), 'type' => 'page', 'ref' => 'home', 'visitor' => "z$i", 'country' => $country, 'zone' => $zone]);
            }
        }
        $this->actingAs(User::create(['name' => 'مدیر ساعت', 'email' => 'visit-zone@fahares.net', 'password' => 'password123', 'role' => 'admin']));
        $this->get(route('admin.visit-stats.index', ['tab' => 'audience', 'days' => 7]))->assertOk()
            ->assertSee('از ۸ بازدید با IP خارجی، <b>۵۰٪</b>', false)->assertSee('از روی IP: ۵، از روی ساعت دستگاه: ۹؛ از ۱۴ بازدیدی');
    }
}
