<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PageOverflows;
use App\Support\SiteMetrics;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The overflow watch (step 14.881) */
class PageOverflowsTest extends TestCase
{
    private const PHONE = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/131.0 Mobile'];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/page-overflows-' . uniqid();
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

    private function report(array $fields = [], array $headers = self::PHONE): void
    {
        $this->withHeaders($headers)->post('/visits/overflow', $fields + ['p' => '/fa/sources', 'e' => 'a.text-sm', 'o' => 'div.flex',
            't' => 'https://example.org/a-long-link', 'w' => 375, 'b' => 120])->assertNoContent();
    }

    public function test_reports_of_one_element_are_one_problem(): void
    {
        $this->report();
        $this->report(['b' => 200]);
        SiteMetrics::flush(all: true);
        $this->report(['b' => 90, 't' => '']);
        SiteMetrics::flush(all: true);

        $row = DB::table('page_overflows')->sole();
        $this->assertSame(['sources.index', 'a.text-sm', 'div.flex', '/fa/sources', 'https://example.org/a-long-link', 3, 200],
            [$row->route, $row->element, $row->container, $row->path, $row->sample, (int) $row->hits, (int) $row->over]);
    }

    public function test_bots_unknown_addresses_and_wide_screens_are_left_out(): void
    {
        $this->report(headers: ['User-Agent' => 'Googlebot/2.1']);
        $this->report(['p' => '/no/such/page']);
        $this->report(['w' => 1400]);
        $this->report(['b' => 0]);
        $this->report(['p' => ['x']]);
        SiteMetrics::flush(all: true);

        $this->assertSame(0, DB::table('page_overflows')->where('route', '!=', 'home')->count());
    }

    public function test_a_readers_own_page_keeps_no_address_or_text_and_the_panel_no_text(): void
    {
        $this->report(['p' => '/fa/shared/secret-token']);
        $this->report(['p' => parse_url(route('my.suggestions'), PHP_URL_PATH)]);
        $this->report(['p' => '/admin/users']);
        SiteMetrics::flush(all: true);

        $rows = DB::table('page_overflows')->get()->keyBy('route');
        $this->assertSame(['', ''], [$rows['shared.show']->path, $rows['shared.show']->sample]);
        $this->assertSame(['', ''], [$rows['my.suggestions']->path, $rows['my.suggestions']->sample]);
        $this->assertSame(['/admin/users', ''], [$rows['admin.users.index']->path, $rows['admin.users.index']->sample]);
    }

    public function test_a_mended_problem_seen_again_is_open_again_and_an_old_one_is_dropped(): void
    {
        $admin = User::create(['name' => 'مدیر', 'email' => 'overflow-admin-' . uniqid() . '@example.com', 'password' => 'secret1234', 'role' => 'admin']);
        $this->report();
        SiteMetrics::flush(all: true);
        $id = DB::table('page_overflows')->value('id');

        $this->actingAs($admin)->get(route('admin.page-overflows.index'))->assertOk()->assertSee('/fa/sources')->assertSee('a.text-sm')->assertSee('برطرف شد');
        $this->actingAs($admin)->post(route('admin.page-overflows.mend', $id))->assertRedirect();
        $this->assertNotNull(DB::table('page_overflows')->value('mended_at'));
        $this->actingAs($admin)->get(route('admin.page-overflows.index'))->assertDontSee('a.text-sm');
        $this->actingAs($admin)->get(route('admin.page-overflows.index', ['show' => 'mended']))->assertSee('a.text-sm');

        $this->travel(1)->hours();
        $this->report();
        SiteMetrics::flush(all: true);
        $this->assertNull(DB::table('page_overflows')->value('mended_at'));

        $this->travel(PageOverflows::KEEP_DAYS + 1)->days();
        $this->assertSame(1, PageOverflows::prune());
    }

    public function test_only_a_guests_page_sends_its_text_and_a_member_does_not_see_the_list(): void
    {
        $this->assertMatchesRegularExpression('~<meta name="fahares-overflow" content="/visits/overflow"\s+data-text~', $this->get(route('home'))->getContent());

        $member = User::create(['name' => 'عضو', 'email' => 'overflow-member-' . uniqid() . '@example.com', 'password' => 'secret1234', 'role' => 'user']);
        $this->assertMatchesRegularExpression('~<meta name="fahares-overflow" content="/visits/overflow"\s*>~', $this->actingAs($member)->get(route('home'))->getContent());
        $this->actingAs($member)->get(route('admin.page-overflows.index'))->assertForbidden();
    }
}
