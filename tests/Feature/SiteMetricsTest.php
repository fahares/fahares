<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SiteMetrics;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Members and the site's health (step 14.535) */
class SiteMetricsTest extends TestCase
{
    private const BROWSER = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/131.0'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/site-metrics-' . uniqid();
        config(['visits.metrics_buffer' => $this->dir]);
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->dir}/*") ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function member(string $email): User
    {
        $user = User::create(['name' => 'عضو آزمایشی', 'email' => $email, 'password' => 'secret1234', 'role' => 'user']);
        $user->markEmailAsVerified();

        return $user;
    }

    public function test_a_members_day_is_written_once_and_a_new_day_again(): void
    {
        $user = $this->member('metrics-active-' . uniqid() . '@example.com');

        $this->actingAs($user)->withHeaders(self::BROWSER)->get(route('home'))->assertOk();
        $this->actingAs($user)->withHeaders(self::BROWSER)->get(route('home'))->assertOk();
        $this->assertSame(1, DB::table('member_days')->where('user_id', $user->id)->count());
        $this->assertNotNull($user->fresh()->last_active_at);

        $this->travel(1)->days();
        $this->actingAs($user->fresh())->withHeaders(self::BROWSER)->get(route('home'))->assertOk();
        $this->assertSame(2, DB::table('member_days')->where('user_id', $user->id)->count());
    }

    public function test_sign_ins_failures_and_sign_ups_are_counted_without_names(): void
    {
        $email = 'metrics-login-' . uniqid() . '@example.com';
        $this->member($email);
        $this->post('/login', ['email' => $email, 'password' => 'wrong-password']);
        $this->post('/login', ['email' => $email, 'password' => 'secret1234'])->assertRedirect('/fa');
        $this->post('/logout');
        $this->post('/register', $this->openedForm() + ['name' => 'پژوهشگر تازه', 'email' => 'metrics-new-' . uniqid() . '@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123']);

        $counts = DB::table('auth_events_daily')->where('day', SiteMetrics::today())->pluck('n', 'event');
        $this->assertSame(1, (int) $counts['failed']);
        // the sign-up signs the new member in too
        $this->assertSame(2, (int) $counts['login']);
        $this->assertSame(1, (int) $counts['register']);
        $this->assertSame(1, (int) $counts['logout']);
        $this->assertSame(['day', 'event', 'id', 'n'], collect(array_keys((array) DB::table('auth_events_daily')->first()))->sort()->values()->all());
    }

    public function test_a_readers_404_is_noted_with_its_referrer_and_the_route_times_are_folded(): void
    {
        $this->withHeaders(self::BROWSER + ['Referer' => 'https://www.example.org/a/page'])->get('/manuscripts-old/123')->assertNotFound();
        $this->withHeaders(self::BROWSER)->get('/wp-login.php')->assertNotFound();
        $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->get('/gone-for-bots')->assertNotFound();
        $this->withHeaders(self::BROWSER)->get(route('home'))->assertOk();
        $this->withHeaders(self::BROWSER)->get(route('home'))->assertOk();

        $this->assertGreaterThan(0, SiteMetrics::flush(all: true));
        $missing = DB::table('not_found_daily')->get();
        $this->assertSame(['/manuscripts-old/123'], $missing->pluck('path')->all());
        $this->assertSame('example.org', $missing[0]->referrer);
        $home = DB::table('route_timings_daily')->where('route', 'home')->first();
        $this->assertSame(2, (int) $home->requests);
        $this->assertGreaterThanOrEqual($home->max_ms, (int) $home->total_ms);

        // folding again adds to the day's rows
        $this->withHeaders(self::BROWSER)->get(route('home'))->assertOk();
        SiteMetrics::flush(all: true);
        $this->assertSame(3, (int) DB::table('route_timings_daily')->where('route', 'home')->value('requests'));
        $this->assertTrue(SiteMetrics::isProbePath('/.env'));
        $this->assertFalse(SiteMetrics::isProbePath('/sources/dharia/3/page/402'));
    }

    public function test_the_page_shows_members_the_funnel_events_404s_and_slow_routes(): void
    {
        $admin = User::create(['name' => 'مدیر', 'email' => 'metrics-admin-' . uniqid() . '@example.com', 'password' => 'secret1234', 'role' => 'admin']);
        $member = $this->member('metrics-funnel-' . uniqid() . '@example.com');
        DB::table('member_days')->insert(['user_id' => $member->id, 'day' => now('Asia/Tehran')->addDay()->toDateString()]);
        DB::table('auth_events_daily')->insert(['day' => SiteMetrics::today(), 'event' => 'failed', 'n' => 40]);
        DB::table('not_found_daily')->insert(['day' => SiteMetrics::today(), 'path' => '/works/old-slug', 'referrer' => 'www.google.com', 'hits' => 3]);
        DB::table('route_timings_daily')->insert(['day' => SiteMetrics::today(), 'route' => 'search', 'requests' => 10, 'total_ms' => 15000, 'max_ms' => 4000, 'over_1s' => 6, 'over_3s' => 1]);

        $this->actingAs($admin)->get(route('admin.member-stats.index'))->assertOk()
            ->assertSee('از ثبت‌نام تا کار')->assertSee('ورود ناموفق')->assertSee('۴۰')
            ->assertSee('/works/old-slug')->assertSee('www.google.com')
            ->assertSee('search')->assertSee('۱٬۵۰۰ ms')
            ->assertViewHas('funnel', fn ($f) => $f->sum('returned') === 1 && $f->sum('verified') >= 1);

        $this->actingAs($member)->get(route('admin.member-stats.index'))->assertForbidden();
    }
}
