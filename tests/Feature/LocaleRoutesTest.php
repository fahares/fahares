<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\User;
use App\Models\Work;
use App\Routing\LocalizedRoute;
use App\Support\Indexing;
use App\Support\Locales;
use App\Support\PageViews;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Step 14.552: the public pages under a language prefix (/ar/…), the first step of docs/plans/i18n-arabic.md. Arabic is
 * a beta language in the tests (phpunit.xml); most tests here open it to everyone first.
 */
class LocaleRoutesTest extends TestCase
{
    private Work $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = Work::create(['primary_title' => 'کتاب زبان آزمایشی', 'clean_title' => 'کتاب زبان آزمایشی', 'slug' => 'loc-'.uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        // written in Arabic, so its Arabic page is one the language indexes (step 14.641)
        $this->work->languages()->attach(\App\Models\Language::firstOrCreate(['name' => 'عربی'], ['slug' => 'loc-lang-' . uniqid()])->id);
        \App\Support\Indexing::forget();
    }

    private function open(): void
    {
        config(['locales.supported.ar.status' => 'public']);
    }

    private function workPath(): string
    {
        return '/ar/works/' . rawurlencode($this->work->getRouteKey());
    }

    public function test_every_public_route_has_a_copy_and_the_rest_have_one_address(): void
    {
        $routes = Route::getRoutes();
        foreach (['home', 'search', 'works.show', 'manuscripts.show', 'people.show', 'libraries.index', 'login', 'contact.store', 'my.suggestions'] as $name) {
            $copy = $routes->getByName('ar.' . $name);
            $this->assertInstanceOf(LocalizedRoute::class, $copy, $name);
            $this->assertSame(trim('ar/' . trim($routes->getByName($name)->uri(), '/'), '/'), $copy->uri());
        }
        foreach (['admin.dashboard', 'sitemap.index', 'works.permalink', 'notifications.unsubscribe', 'verification.verify',
            'search.export.file', 'auth.google.callback', 'visits.beacon', 'visits.overflow', 'page-images.show'] as $name) {
            $this->assertNotNull($routes->getByName($name), $name);
            $this->assertNull($routes->getByName('ar.' . $name), $name);
        }
    }

    public function test_the_persian_page_is_what_it_was(): void
    {
        $html = $this->get('/fa/works/' . rawurlencode($this->work->getRouteKey()))->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="fa" dir="rtl"', $html);
        $this->assertStringContainsString('<meta property="og:locale" content="fa_IR">', $html);
        $this->assertStringContainsString('href="' . route('search') . '"', $html);
        $this->assertStringNotContainsString('/ar/', $html);
    }

    public function test_a_page_under_the_prefix_is_in_that_language_and_links_stay_in_it(): void
    {
        $this->open();
        $response = $this->get($this->workPath())->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('<html lang="ar" dir="rtl"', $html);
        $this->assertStringContainsString('<meta property="og:locale" content="ar_AR">', $html);
        $base = rtrim(config('app.url'), '/');
        // the menu, the canonical address and og:url
        $this->assertStringContainsString('href="' . url('/ar/search') . '"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="' . $base . $this->workPath() . '">', $html);
        $this->assertMatchesRegularExpression('#<meta property="og:url" content="' . preg_quote(url('/ar/works/' . $this->work->id), '#') . '-[^"]+">#', $html);
        // what has one address keeps it
        $this->assertStringContainsString(url('/w/' . $this->work->id), $html);
        $this->assertFalse($response->headers->has('X-Robots-Tag'));
    }

    public function test_route_is_answers_to_the_plain_name(): void
    {
        $this->open();
        $this->get('/ar')->assertOk();
        $this->assertTrue(request()->routeIs('home'));
        $this->assertTrue(request()->routeIs('ar.home'));
        $this->assertFalse(request()->routeIs('search'));
        $this->assertSame('home', Locales::routeName(request()->route()));
        $this->assertSame('ar', app()->getLocale());
    }

    public function test_a_wrong_slug_moves_within_the_language(): void
    {
        $this->open();
        $key = rawurlencode($this->work->getRouteKey());
        $this->get('/ar/works/' . $this->work->id . '-x')->assertRedirect(url('/ar/works/' . $key));
        $this->get('/fa/works/' . $this->work->id . '-x')->assertRedirect(url('/fa/works/' . $key));
    }

    public function test_sign_in_stays_in_the_language(): void
    {
        $this->open();
        $this->get('/ar/my/suggestions')->assertRedirect(url('/ar/login'));
        $user = User::firstOrCreate(['email' => 'loc-user@fahares.net'], ['name' => 'کاربر', 'password' => 'password123', 'role' => 'user']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->post('/ar/login', ['email' => $user->email, 'password' => 'password123'])->assertRedirect(url('/ar/my/suggestions'));
    }

    public function test_paging_keeps_the_prefix_and_the_filters(): void
    {
        $this->open();
        foreach (range(1, 31) as $i) {
            Library::create(['name' => "کتابخانۀ زبان {$i}", 'city' => 'قم', 'country' => 'ایران', 'slug' => "loc-lib-{$i}-" . uniqid()]);
        }
        $html = $this->get('/ar/libraries?city=' . rawurlencode('قم'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#href="' . preg_quote(url('/ar/libraries'), '#') . '\?city=[^"]*page=2"#', $html);
    }

    public function test_a_signed_link_has_one_address_and_stays_valid(): void
    {
        $this->open();
        app()->setLocale('ar');
        $url = URL::signedRoute('notifications.unsubscribe', ['user' => 1, 'type' => 'x', 'channel' => 'mail']);
        $this->assertStringNotContainsString('/ar/', $url);
        $this->assertTrue(URL::hasValidSignature(Request::create($url)));
        // and a plain route, made while an Arabic page or message is built, is Arabic
        $this->assertSame(url('/ar/search'), route('search'));
        $this->assertSame(url('/admin'), route('admin.dashboard'));
    }

    public function test_an_address_in_another_language_can_be_made_from_anywhere(): void
    {
        $key = rawurlencode($this->work->getRouteKey());
        $this->assertSame(url('/ar/works/' . $key), Locales::route('ar', 'works.show', $this->work));
        $this->assertSame(url('/fa/works/' . $key), Locales::route('fa', 'works.show', $this->work));
        $this->assertSame('fa', app()->getLocale());
        // the sitemap, which has one address, lists Persian addresses under /fa
        $this->get('/sitemap-works-1.xml')->assertOk()->assertSee('/fa/works/' . $this->work->id, false)->assertDontSee('/ar/', false);
    }

    public function test_private_paths_and_the_visit_count_ignore_the_prefix(): void
    {
        $this->open();
        $this->assertTrue(Indexing::isPrivate(Request::create('/ar/login')));
        $this->assertTrue(Indexing::isPrivate(Request::create('/ar/my/suggestions')));
        $this->assertFalse(Indexing::isPrivate(Request::create('/ar/works/5')));
        $this->assertFalse(Indexing::isPrivate(Request::create('/articles/login')));
        $this->get('/ar/login')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get($this->workPath())->assertOk();
        $this->assertSame(['work', (string) $this->work->id], PageViews::subject(request()));
    }

    public function test_a_beta_language_is_for_staff_and_key_holders_and_is_not_indexed(): void
    {
        $this->get('/ar')->assertNotFound();
        $this->get($this->workPath())->assertNotFound();
        $this->get('/fa')->assertOk();

        $this->get('/ar?preview=wrong')->assertNotFound();
        $this->get('/ar?preview=test-preview-key')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        // the key is kept for the session
        $this->get($this->workPath())->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_staff_see_a_beta_language(): void
    {
        $admin = User::firstOrCreate(['email' => 'loc-admin@fahares.net'], ['name' => 'مدیر', 'password' => 'password123', 'role' => 'admin']);
        $admin->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($admin)->get('/ar')->assertOk();
        $member = User::firstOrCreate(['email' => 'loc-member@fahares.net'], ['name' => 'عضو', 'password' => 'password123', 'role' => 'user']);
        $this->actingAs($member)->get('/ar')->assertNotFound();
    }

    public function test_a_language_that_is_off_has_no_address(): void
    {
        config(['locales.supported.ar.status' => 'off']);
        $this->assertArrayNotHasKey('ar', Locales::active());
        $this->assertArrayHasKey('fa', Locales::active());
    }

    /** Every Disallow of robots.txt must be there for each public language's prefix too, or /ar/login is crawled. */
    public function test_robots_txt_names_the_private_paths_of_every_public_language(): void
    {
        $lines = array_map('trim', file(public_path('robots.txt')));
        $paths = [];
        $prefixes = implode('|', array_filter(array_column(config('locales.supported'), 'prefix')));
        foreach ($lines as $line) {
            if (preg_match('#^Disallow: (/[a-z][^*?]*)$#', $line, $m) && ! preg_match('#^/(admin|api)#', $m[1]) && ! preg_match("#^/($prefixes)/#", $m[1])) {
                $paths[] = $m[1];
            }
        }
        $this->assertNotEmpty($paths);
        foreach (config('locales.supported') as $locale) {
            if ($locale['status'] !== 'public' || $locale['prefix'] === null) {
                continue;
            }
            foreach ($paths as $path) {
                if (! str_starts_with($path, '/' . $locale['prefix'] . '/')) {
                    $this->assertContains('Disallow: /' . $locale['prefix'] . $path, $lines);
                }
            }
        }
    }
}
