<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\BotTrap;
use App\Support\GeoCountry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The bot trap (step 14.789): a hidden, forbidden link; whoever opens it is refused for a day */
class BotTrapTest extends TestCase
{
    /** @var list<string> */
    private array $ips = [];

    protected function tearDown(): void
    {
        foreach ($this->ips as $ip) {
            @unlink(BotTrap::file($ip));
        }
        GeoCountry::fake(null);
        parent::tearDown();
    }

    /** A documentation address of its own for each test, since the bans are files shared by the parallel processes */
    private function ip(string $prefix = '198.51.100.'): string
    {
        return $this->ips[] = $prefix . random_int(1, 254);
    }

    private function client(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_every_page_holds_the_hidden_forbidden_link(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="http://[^/"]+/fa/stacks/\d+" rel="nofollow" tabindex="-1" aria-hidden="true" class="hidden" data-bot-trap>#', $html);
        $robots = file_get_contents(public_path('robots.txt'));
        foreach (['/stacks/', '/fa/stacks/', '/ar/stacks/'] as $path) {
            $this->assertStringContainsString("Disallow: $path\n", $robots);
        }
    }

    public function test_an_address_that_opens_it_is_counted_and_refused_for_a_day(): void
    {
        $ip = $this->ip();
        $other = $this->ip('192.0.2.');
        $this->client($ip)->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/131'])->get('/fa/stacks/1234')->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $row = DB::table('bot_trap_daily')->where('ip', $ip)->first();
        $this->assertSame(1, (int) $row->hits);
        $this->assertSame(1, (int) $row->banned);
        $this->assertSame('Mozilla/5.0 Chrome/131', $row->user_agent);

        $this->client($ip)->get(route('home'))->assertStatus(429)->assertHeader('Retry-After', '3600')->assertSee('fahares-data/releases/latest');
        $this->client($other)->get(route('home'))->assertOk();

        // a day later it is let in again
        touch(BotTrap::file($ip), time() - (BotTrap::BAN_HOURS * 3600 + 60));
        $this->client($ip)->get(route('home'))->assertOk();
        $this->client($ip)->get('/fa/stacks/77')->assertOk();
        $this->assertSame(2, (int) DB::table('bot_trap_daily')->where('ip', $ip)->value('hits'));
    }

    public function test_cloudflare_and_iran_addresses_are_counted_but_not_refused(): void
    {
        $warp = $this->ip('104.28.7.');
        $this->client($warp)->get('/fa/stacks/5')->assertOk();
        $this->client($warp)->get(route('home'))->assertOk();
        $cloudflare = $this->ip('172.64.9.');
        $this->client($cloudflare)->get('/fa/stacks/5')->assertOk();
        $this->client($cloudflare)->get(route('home'))->assertOk();
        $this->assertSame(0, (int) DB::table('bot_trap_daily')->where('ip', $cloudflare)->value('banned'));

        $google = $this->ip('66.249.66.');
        $this->client($google)->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])->get('/fa/stacks/5')->assertOk();
        $this->client($google)->get(route('home'))->assertOk();
        $this->assertSame(0, (int) DB::table('bot_trap_daily')->where('ip', $google)->value('banned'));

        $iran = $this->ip('203.0.113.');
        GeoCountry::fake(fn () => 'IR');
        $this->client($iran)->get('/fa/stacks/5')->assertOk();
        $this->client($iran)->get(route('home'))->assertOk();
        $this->assertSame('IR', DB::table('bot_trap_daily')->where('ip', $iran)->value('country'));
        $this->assertSame(0, (int) DB::table('bot_trap_daily')->where('ip', $iran)->value('banned'));
    }

    public function test_the_panel_lists_the_trapped_addresses_and_old_rows_are_kept(): void
    {
        $ip = $this->ip();
        DB::table('bot_trap_daily')->insert(['day' => now('Asia/Tehran')->toDateString(), 'ip' => $ip, 'country' => 'US',
            'user_agent' => 'TrapTestAgent', 'hits' => 7, 'banned' => true, 'first_at' => now(), 'last_at' => now()]);
        DB::table('bot_trap_daily')->insert(['day' => now('Asia/Tehran')->subDays(400)->toDateString(), 'ip' => $ip,
            'country' => 'US', 'user_agent' => '', 'hits' => 1, 'banned' => true, 'first_at' => now(), 'last_at' => now()]);
        $admin = User::create(['name' => 'مدیر', 'email' => 'trap-admin-' . uniqid() . '@example.com', 'password' => 'secret1234', 'role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.member-stats.index'))->assertOk()
            ->assertSee('تلۀ ربات‌ها')->assertSee($ip)->assertSee('TrapTestAgent')->assertSee('data-bot-trap', false);

        // the addresses are kept for good (step 14.813)
        BotTrap::prune();
        $this->assertSame(2, DB::table('bot_trap_daily')->where('ip', $ip)->count());
    }
}
