<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\Notice;
use App\Support\PageViews;
use App\Support\SiteMetrics;
use App\Support\SurgeWatch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** The alert of a surge of crawlers (step 14.815) */
class SurgeWatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Notification::fake();
        // From noon the last hour is within one day
        $this->travelTo(now(PageViews::TIMEZONE)->setTime(12, 0));
    }

    private function views(int $n, array $values = [], ?callable $each = null): void
    {
        DB::table('page_views')->insert(array_map(fn ($i) => ($each ? $each($i) : []) + $values + ['day' => PageViews::today(), 'type' => 'page', 'ref' => 'compare',
            'visitor' => 'v' . $i, 'referrer' => 'google.com', 'is_mobile' => false, 'is_member' => false, 'country' => 'US',
            'ip' => '10.' . intdiv($i, 200) . '.' . ($i % 200) . '.7', 'noted_at' => now('UTC')->subMinutes(20)], range(1, $n)));
    }

    public function test_many_visitors_on_one_page_by_one_way_in_are_told_once(): void
    {
        $admin = User::create(['name' => 'مدیر هجوم', 'email' => 'surge-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->views(59);
        $this->assertSame([], SurgeWatch::run(), 'below the threshold');
        $this->views(100, [], fn ($i) => ['visitor' => 'other' . $i]);

        $told = SurgeWatch::run();
        $this->assertCount(1, $told);
        $this->assertStringContainsString('«مقایسۀ نسخه‌ها»: ۱۵۹ بازدید مهمان', $told[0]);
        Notification::assertSentTo($admin, Notice::class, fn (Notice $n) => $n->type() === 'system.surge' && str_contains(implode(' ', $n->lines), 'ایالات متحده'));

        $this->assertSame([], SurgeWatch::run(), 'the same surge is not told again');
        Notification::assertSentToTimes($admin, Notice::class, 1);
    }

    public function test_usual_traffic_members_and_few_visitors_are_no_surge(): void
    {
        $this->views(200, ['is_member' => true]);
        $this->views(200, ['referrer' => PageViews::SELF]);
        $this->views(200, ['ref' => 'home'], fn ($i) => ['visitor' => 'same' . $i % 20]);
        $this->views(200, ['noted_at' => now('UTC')->subHours(3)]);
        // a page that had as many each hour of the past week
        $this->views(70, ['ref' => 'about']);
        $this->views(3000, ['ref' => 'about', 'day' => now(PageViews::TIMEZONE)->subDays(3)->toDateString(), 'noted_at' => null]);
        $this->assertSame([], SurgeWatch::found());
    }

    public function test_one_network_of_many_addresses_is_told(): void
    {
        $this->views(80, ['referrer' => PageViews::SELF, 'type' => 'work'], fn ($i) => ['ref' => (string) $i, 'ip' => '47.82.8.' . $i]);
        $this->assertSame(['network|47.82.8.0/24'], array_keys(SurgeWatch::found()));
    }

    public function test_a_load_far_above_the_past_day_and_slow_pages_are_told(): void
    {
        $minutes = fn (int $from, int $to, int $requests, int $slow) => DB::table('traffic_minutes')->insert(array_map(
            fn ($ago) => ['minute' => now('UTC')->startOfMinute()->subMinutes($ago), 'requests' => $requests, 'very_slow' => $slow], range($from, $to)));
        $minutes(20, 300, 900, 5);
        $minutes(3, 13, 1000, 5);
        $this->assertSame([], SurgeWatch::found());

        DB::table('traffic_minutes')->where('minute', '>', now('UTC')->subMinutes(15))->update(['requests' => 2600, 'very_slow' => 400]);
        $this->assertSame(['requests', 'slow'], array_keys(SurgeWatch::found()));
    }

    public function test_the_minute_of_a_view_and_the_requests_of_a_minute_are_kept(): void
    {
        $dir = sys_get_temp_dir() . '/surge-' . uniqid();
        config(['visits.buffer' => "$dir/views", 'visits.metrics_buffer' => "$dir/metrics"]);
        File::ensureDirectoryExists("$dir/views");
        File::ensureDirectoryExists("$dir/metrics");
        file_put_contents("$dir/views/views-202612240730.jsonl", json_encode(['2026-12-24', 'page', 'home', 'abc', null, false, false, uniqid(), 'fa', 'IR', '', '203.0.113.5']) . "\n");
        file_put_contents("$dir/metrics/metrics-202612240731.jsonl", json_encode(['t', '2026-12-24', 'home', 4000]) . "\n" . json_encode(['t', '2026-12-24', 'home', 20]) . "\n");
        PageViews::flush(true);
        SiteMetrics::flush(true);
        File::deleteDirectory($dir);

        $this->assertSame('2026-12-24 07:30:00', (string) DB::table('page_views')->sole()->noted_at);
        $minute = DB::table('traffic_minutes')->sole();
        $this->assertSame(['2026-12-24 07:31:00', 2, 1], [(string) $minute->minute, (int) $minute->requests, (int) $minute->very_slow]);
    }
}
