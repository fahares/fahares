<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Work;
use App\Routing\LocalizedRoute;
use App\Support\Indexing;
use App\Support\Locales;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Step 14.719: no language owns the addresses without a prefix. Persian is under /fa as Arabic is under /ar; an old
 * address without one moves for good to /fa, and the bare home address goes to the visitor's language.
 */
class BareAddressTest extends TestCase
{
    private Work $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = Work::create(['primary_title' => 'کتاب نشانی آزمایشی', 'clean_title' => 'کتاب نشانی آزمایشی', 'slug' => 'bare-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $this->work->languages()->attach(\App\Models\Language::firstOrCreate(['name' => 'عربی'], ['slug' => 'bare-lang-' . uniqid()])->id);
        Indexing::forget();
    }

    private function key(): string
    {
        return rawurlencode($this->work->getRouteKey());
    }

    public function test_the_default_language_has_a_copy_of_every_public_route_under_its_prefix(): void
    {
        $routes = Route::getRoutes();
        foreach (['home', 'search', 'works.show', 'manuscripts.show', 'people.show', 'login', 'my.suggestions'] as $name) {
            $copy = $routes->getByName('fa.' . $name);
            $this->assertInstanceOf(LocalizedRoute::class, $copy, $name);
            $this->assertSame(trim('fa/' . trim($routes->getByName($name)->uri(), '/'), '/'), $copy->uri());
        }
        foreach (['admin.dashboard', 'sitemap.index', 'works.permalink', 'visits.beacon'] as $name) {
            $this->assertNull($routes->getByName('fa.' . $name), $name);
        }
    }

    public function test_route_gives_the_prefixed_address_and_the_page_is_persian(): void
    {
        $this->assertSame(url('/fa/works/' . $this->key()), route('works.show', $this->work->getRouteKey()));
        $this->assertSame(url('/fa'), route('home'));
        $this->assertSame(url('/fa/my/desk/notes'), Locales::to('/my/desk/notes'));

        $html = $this->get('/fa/works/' . $this->key())->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="fa" dir="rtl"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="' . url('/fa/works/' . $this->key()) . '"', $html);
    }

    public function test_an_old_address_moves_for_good_to_the_prefixed_one_with_its_query(): void
    {
        $this->get('/works/' . $this->key() . '?tab=copies&x=1')
            ->assertStatus(301)
            ->assertRedirect(url('/fa/works/' . $this->key()) . '?tab=copies&x=1');
        $this->get('/search?q=' . rawurlencode('حافظ'))->assertStatus(301)->assertRedirect(url('/fa/search') . '?q=' . rawurlencode('حافظ'));
        $this->get('/about')->assertStatus(301)->assertRedirect(url('/fa/about'));
    }

    public function test_a_private_old_address_moves_before_the_sign_in_check(): void
    {
        $this->get('/my/suggestions')->assertStatus(301)->assertRedirect(url('/fa/my/suggestions'));
        $this->get('/fa/my/suggestions')->assertRedirect(url('/fa/login'));
    }

    public function test_a_form_posted_to_an_old_address_is_still_answered(): void
    {
        // a page opened before the release still posts to the address it was built with
        $response = $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password']);
        $this->assertNotSame(301, $response->getStatusCode());
        $response->assertSessionHasErrors();
    }

    public function test_addresses_that_exist_once_do_not_move(): void
    {
        $this->get('/sitemap.xml')->assertOk();
        $this->get('/w/' . $this->work->id)->assertRedirect(url('/fa/works/' . $this->key()));
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get('/admin')->assertOk();
    }

    public function test_the_bare_home_goes_to_the_root_language_for_a_crawler(): void
    {
        $this->get('/')->assertStatus(302)->assertRedirect(url('/fa'));

        config(['locales.supported.ar.status' => 'public', 'locales.root' => 'ar']);
        $this->get('/')->assertStatus(302)->assertRedirect(url('/ar'));
        // …and a browser that asks for neither language gets the root one too
        $this->get('/', ['Accept-Language' => 'en-US,en;q=0.9', 'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'])
            ->assertRedirect(url('/ar'));
    }

    public function test_the_bare_home_goes_to_the_language_the_browser_asks_for(): void
    {
        config(['locales.supported.ar.status' => 'public', 'locales.root' => 'ar']);
        $agent = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';
        $response = $this->get('/', ['Accept-Language' => 'fa-IR,fa;q=0.9,en;q=0.5', 'User-Agent' => $agent]);
        $response->assertStatus(302)->assertRedirect(url('/fa'));
        $this->assertStringContainsString('Accept-Language', (string) $response->headers->get('Vary'));

        $this->get('/', ['Accept-Language' => 'ar-IQ,ar;q=0.9', 'User-Agent' => $agent])->assertRedirect(url('/ar'));
        // what the visitor chose with the language switch stands above the browser
        $this->withUnencryptedCookie('locale', 'fa')
            ->get('/', ['Accept-Language' => 'ar-IQ,ar;q=0.9', 'User-Agent' => $agent])->assertRedirect(url('/fa'));
    }

    public function test_a_root_language_that_is_not_public_yet_is_not_used(): void
    {
        config(['locales.root' => 'ar']);
        $this->assertSame('fa', Locales::root());
        $this->get('/')->assertRedirect(url('/fa'));
    }

    public function test_the_prefixed_home_stays_where_it_is_whatever_the_browser_asks_for(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $this->get('/fa', ['Accept-Language' => 'ar-IQ,ar;q=0.9', 'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'])->assertOk();
    }

    public function test_x_default_is_the_root_languages_copy(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $fa = url('/fa/works/' . $this->key());
        $ar = url('/ar/works/' . $this->key());

        $html = $this->get('/fa/works/' . $this->key())->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="' . $fa . '"', $html);

        config(['locales.root' => 'ar']);
        $html = $this->get('/fa/works/' . $this->key())->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="' . $ar . '"', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="fa" href="' . $fa . '"', $html);
    }

    public function test_robots_txt_names_the_private_paths_under_the_default_prefix(): void
    {
        $lines = array_map('trim', file(public_path('robots.txt')));
        foreach ($lines as $line) {
            if (str_starts_with($line, 'Disallow: /ar/')) {
                $this->assertContains('Disallow: /fa/' . substr($line, strlen('Disallow: /ar/')), $lines);
            }
        }
        // the old addresses of public pages are not closed: a crawler must be able to follow them to /fa
        $this->assertNotContains('Disallow: /works', $lines);
    }
}
