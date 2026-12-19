<?php

namespace Tests\Feature;

use App\Models\Language;
use App\Models\User;
use App\Models\Work;
use App\Support\Indexing;
use App\Support\LocaleGuess;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Step 14.641: what opens a second language to the world, the eighth step of docs/plans/i18n-arabic.md: the language
 * switch, hreflang, which pages of the language are indexed, its sitemaps, robots.txt, and the guess of a visitor's
 * language. Arabic is a beta language in the tests (phpunit.xml); most tests here open it to everyone first.
 */
class LocaleReleaseTest extends TestCase
{
    private const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

    private Work $arabic;

    private Work $persian;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost');
        Cache::flush();
        Indexing::forget();
        $this->arabic = $this->work('کتاب عربی آزمایشی', 'عربی');
        $this->persian = $this->work('کتاب فارسی آزمایشی', 'فارسی');
    }

    private function work(string $title, string $language): Work
    {
        $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'rel-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $work->languages()->attach(Language::firstOrCreate(['name' => $language], ['slug' => 'rel-lang-' . uniqid()])->id);

        return $work;
    }

    private function open(): void
    {
        config(['locales.supported.ar.status' => 'public']);
    }

    private function path(Work $work, string $prefix = '/fa'): string
    {
        return $prefix . '/works/' . rawurlencode($work->getRouteKey());
    }

    private function browser(string $languages, array $more = []): static
    {
        return $this->flushHeaders()->withHeaders(['User-Agent' => self::BROWSER, 'Accept-Language' => $languages] + $more);
    }

    public function test_one_language_has_no_switch_no_hreflang_and_no_bar(): void
    {
        config(['locales.supported.ar.status' => 'off']);
        foreach (['/fa', $this->path($this->arabic), '/fa/libraries'] as $path) {
            $html = $this->browser('ar,en;q=0.8')->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('hreflang', $html, $path);
            $this->assertStringNotContainsString('data-language-switch', $html, $path);
            $this->assertStringNotContainsString('data-locale-suggestion', $html, $path);
            $this->assertStringContainsString('<link rel="canonical"', $html, $path);
        }
    }

    public function test_a_beta_language_is_offered_only_to_those_who_may_open_it(): void
    {
        $html = $this->browser('ar')->get('/fa/libraries')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-language-switch', $html);
        $this->assertStringNotContainsString('hreflang', $html);
        $this->assertStringNotContainsString('data-locale-suggestion', $html);
        $this->browser('ar')->get('/fa')->assertOk();

        $admin = User::firstOrCreate(['email' => 'rel-admin@fahares.net'], ['name' => 'مدیر', 'password' => 'password123', 'role' => 'admin']);
        $html = $this->actingAs($admin)->get('/fa/libraries?city=' . rawurlencode('قم'))->assertOk()->getContent();
        $this->assertStringContainsString('data-language-switch="ar"', $html);
        $this->assertStringContainsString('href="http://localhost/ar/libraries?city=' . rawurlencode('قم') . '"', $html);
        // open to staff is not open to search engines
        $this->assertStringNotContainsString('rel="alternate" hreflang', $html);
    }

    public function test_the_switch_leads_to_the_same_page_and_back(): void
    {
        $this->open();
        $html = $this->get($this->path($this->persian) . '?tab=copies')->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost' . $this->path($this->persian, '/ar') . '?tab=copies" lang="ar" hreflang="ar" data-language-switch="ar"', $html);
        $this->assertStringContainsString('>العربية</a>', $html);

        $html = $this->get($this->path($this->persian, '/ar'))->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost' . $this->path($this->persian) . '" lang="fa" hreflang="fa" data-language-switch="fa"', $html);
        $this->assertStringContainsString('>فارسی</a>', $html);
        // the panel has one language
        $admin = User::firstOrCreate(['email' => 'rel-admin@fahares.net'], ['name' => 'مدیر', 'password' => 'password123', 'role' => 'admin']);
        $this->assertStringNotContainsString('data-language-switch', $this->actingAs($admin)->get('/admin')->getContent());
    }

    public function test_a_language_indexes_its_main_pages_and_the_works_in_its_language(): void
    {
        $this->open();
        // a main page: indexed in both, each under its own address, in one hreflang group
        foreach (['/fa/libraries' => '/fa/libraries', '/ar/libraries' => '/ar/libraries'] as $path => $canonical) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('<link rel="canonical" href="http://localhost' . $canonical . '">', $html);
            $this->assertStringContainsString('<link rel="alternate" hreflang="fa" href="http://localhost/fa/libraries">', $html);
            $this->assertStringContainsString('<link rel="alternate" hreflang="ar" href="http://localhost/ar/libraries">', $html);
            $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="http://localhost/fa/libraries">', $html);
            $this->assertStringNotContainsString('name="robots"', $html);
        }
        $html = $this->get('/ar')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="alternate" hreflang="ar" href="http://localhost/ar">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="http://localhost/fa">', $html);

        // a work written in Arabic: both
        foreach (['/fa', '/ar'] as $prefix) {
            $html = $this->get($this->path($this->arabic, $prefix))->assertOk()->getContent();
            $this->assertStringContainsString('<link rel="canonical" href="http://localhost' . $this->path($this->arabic, $prefix) . '">', $html);
            $this->assertStringContainsString('<link rel="alternate" hreflang="ar" href="http://localhost' . $this->path($this->arabic, '/ar') . '">', $html);
            $this->assertStringContainsString('<link rel="alternate" hreflang="fa" href="http://localhost' . $this->path($this->arabic) . '">', $html);
        }
        // a work written in Persian: its Arabic page is noindex and in no group; its Persian page stands alone
        $html = $this->get($this->path($this->persian, '/ar'))->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $html);
        $this->assertStringNotContainsString('rel="canonical"', $html);
        $this->assertStringNotContainsString('rel="alternate" hreflang', $html);
        $html = $this->get($this->path($this->persian))->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="http://localhost' . $this->path($this->persian) . '">', $html);
        $this->assertStringNotContainsString('rel="alternate" hreflang', $html);
        $this->assertStringNotContainsString('name="robots"', $html);

        // a page that says noindex itself is in no group in either language, and a private one neither
        foreach (['/fa/compare', '/ar/compare', '/fa/login', '/ar/login'] as $path) {
            $this->assertStringNotContainsString('rel="alternate" hreflang', $this->get($path)->assertOk()->getContent(), $path);
        }
        // a list of the language that is not one of its main pages waits
        $html = $this->get('/ar/lists')->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $html);
        $this->assertStringNotContainsString('rel="alternate" hreflang', $this->get('/fa/lists')->assertOk()->getContent());
    }

    public function test_the_sitemaps_of_one_language_are_what_they_were(): void
    {
        $index = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('sitemap-ar-', $index);
        $xml = $this->get('/sitemap-works-1.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', $xml);
        $this->assertStringNotContainsString('xhtml', $xml);
        $this->assertStringNotContainsString('xhtml', $this->get('/sitemap-static-1.xml')->assertOk()->getContent());
        // a language that is not public has no sitemap
        $this->get('/sitemap-ar-static-1.xml')->assertNotFound();
        $this->get('/sitemap-ar-works-1.xml')->assertNotFound();
    }

    public function test_each_public_language_has_its_sitemaps_with_the_copies_named(): void
    {
        $this->open();
        $index = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<loc>http://localhost/sitemap-works-1.xml</loc>', $index);
        $this->assertStringContainsString('<loc>http://localhost/sitemap-ar-static-1.xml</loc>', $index);
        $this->assertStringContainsString('<loc>http://localhost/sitemap-ar-works-1.xml</loc>', $index);

        // the sitemaps write the addresses as they always did, unencoded
        $arabic = 'http://localhost/ar/works/' . $this->arabic->getRouteKey();
        $persian = 'http://localhost/fa/works/' . $this->arabic->getRouteKey();
        $links = '<xhtml:link rel="alternate" hreflang="fa" href="' . $persian . '"/>' . "\n"
            . '        <xhtml:link rel="alternate" hreflang="ar" href="' . $arabic . '"/>' . "\n"
            . '        <xhtml:link rel="alternate" hreflang="x-default" href="' . $persian . '"/>';

        $xml = $this->get('/sitemap-ar-works-1.xml')->assertOk()->getContent();
        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertStringContainsString("<loc>{$arabic}</loc>\n        {$links}", $xml);
        $this->assertStringNotContainsString('/works/' . $this->persian->id . '-', $xml);

        $xml = $this->get('/sitemap-works-1.xml')->assertOk()->getContent();
        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertStringContainsString("<loc>{$persian}</loc>\n        {$links}", $xml);
        // the Persian work is listed once, in Persian, with no copy named
        $this->assertStringContainsString('<loc>http://localhost/fa/works/' . $this->persian->getRouteKey() . "</loc>\n        <lastmod>", $xml);
        $this->assertStringNotContainsString('/ar/works/' . $this->persian->id . '-', $xml);

        $xml = $this->get('/sitemap-ar-static-1.xml')->assertOk()->getContent();
        $this->assertNotFalse(simplexml_load_string($xml));
        foreach (['/ar', '/ar/libraries', '/ar/subjects', '/ar/about', '/ar/insights'] as $path) {
            $this->assertStringContainsString("<loc>http://localhost{$path}</loc>", $xml);
        }
        $this->assertStringContainsString('<xhtml:link rel="alternate" hreflang="fa" href="http://localhost/fa/libraries"/>', $xml);
        // not what the language does not index
        $this->assertStringNotContainsString('/ar/search', $xml);
        $this->assertStringNotContainsString('/ar/subjects/', $xml);
        $this->assertStringNotContainsString('/ar/lists', $xml);

        $xml = $this->get('/sitemap-static-1.xml')->assertOk()->getContent();
        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertStringContainsString("<loc>http://localhost/fa/libraries</loc>\n        <xhtml:link", $xml);
        $this->assertStringContainsString('<xhtml:link rel="alternate" hreflang="ar" href="http://localhost/ar/libraries"/>', $xml);
        $this->get('/sitemap-ar-people-1.xml')->assertNotFound();
        $this->get('/sitemap-xx-static-1.xml')->assertNotFound();
    }

    public function test_robots_txt_keeps_crawlers_off_the_same_paths_under_every_prefix(): void
    {
        $robots = file_get_contents(public_path('robots.txt'));
        preg_match_all('/^Disallow: (\/[a-z][^\n*]*)$/m', $robots, $m);
        $prefixes = array_filter(array_column(config('locales.supported'), 'prefix'));
        $this->assertNotEmpty($prefixes);
        $plain = array_filter($m[1], fn ($path) => ! array_filter($prefixes, fn ($p) => str_starts_with($path, "/$p/")) && ! str_starts_with($path, '/admin'));
        $this->assertGreaterThan(10, count($plain));
        foreach ($prefixes as $prefix) {
            foreach ($plain as $path) {
                $this->assertContains("/{$prefix}{$path}", $m[1], "robots.txt has no rule for /{$prefix}{$path}");
            }
        }
        // every private path of the app is covered in every language
        foreach (Indexing::PRIVATE_PATHS as $pattern) {
            $path = '/' . rtrim($pattern, '*');
            if (str_starts_with($path, '/admin')) {
                continue;
            }
            foreach ($prefixes as $prefix) {
                $this->assertNotEmpty(array_filter($m[1], fn ($rule) => str_starts_with(rtrim("/{$prefix}{$path}", '/') . '/', $rule) || str_starts_with("/{$prefix}{$path}", $rule)), "/{$prefix}{$path}");
            }
        }
    }

    public function test_the_home_page_sends_a_visitor_from_outside_to_their_language(): void
    {
        $this->open();
        $this->browser('ar-IQ,ar;q=0.9,en;q=0.8')->get('/')->assertRedirect('http://localhost/ar')->assertStatus(302);
        // the browser's first of the site's languages decides
        $this->browser('fa-IR,fa;q=0.9,ar;q=0.5')->get('/')->assertRedirect('http://localhost/fa')->assertStatus(302);
        $this->browser('en-US,en;q=0.9,ar;q=0.6,fa;q=0.3')->get('/')->assertRedirect('http://localhost/ar');
        $this->browser('en-US,en;q=0.9')->get('/')->assertRedirect('http://localhost/fa');
        // never a crawler, nor one that names no language
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Accept-Language' => 'ar'])->get('/')->assertRedirect('http://localhost/fa');
        $this->withHeaders(['User-Agent' => self::BROWSER, 'Accept-Language' => ''])->get('/')->assertRedirect('http://localhost/fa');
        // the home page of a language is where it is, whatever the browser asks for
        $this->browser('ar,en;q=0.8')->get('/fa')->assertOk();
        // a click inside the site is a choice of this page
        $this->browser('ar', ['Referer' => 'http://localhost/ar/libraries'])->get('/fa')->assertOk();
        // what the visitor chose stands above the browser, both ways
        $this->browser('ar')->withUnencryptedCookie(LocaleGuess::COOKIE, 'fa')->get('/')->assertRedirect('http://localhost/fa');
        $this->browser('fa')->withUnencryptedCookie(LocaleGuess::COOKIE, 'ar')->get('/')->assertRedirect('http://localhost/ar');
        // no other page moves, and the address rules
        $this->browser('ar')->get('/fa/libraries')->assertOk();
        $this->browser('fa')->get('/ar')->assertOk();
    }

    public function test_other_pages_offer_the_language_once(): void
    {
        $this->open();
        $html = $this->browser('ar,en;q=0.8')->get($this->path($this->persian) . '?tab=copies')->assertOk()->getContent();
        $this->assertStringContainsString('data-locale-suggestion="ar"', $html);
        $this->assertStringContainsString('هذا الموقع متاح أيضًا باللغة العربية.', $html);
        $this->assertStringContainsString('<a href="http://localhost' . $this->path($this->persian, '/ar') . '?tab=copies" @click="keep(\'ar\')"', $html);
        // and the other way, in Persian, on an Arabic page
        $html = $this->browser('fa-IR,fa;q=0.9')->get('/ar/libraries')->assertOk()->getContent();
        $this->assertStringContainsString('data-locale-suggestion="fa"', $html);
        $this->assertStringContainsString('این سایت به زبان فارسی نیز در دسترس است.', $html);

        foreach ([
            'the page is in the browser\'s language' => $this->browser('fa,ar;q=0.5')->get('/fa/libraries'),
            'the browser names neither language' => $this->browser('en-US,en')->get('/fa/libraries'),
            'a crawler' => $this->withHeaders(['User-Agent' => 'bingbot/2.0', 'Accept-Language' => 'ar'])->get('/fa/libraries'),
            'the visitor chose' => $this->browser('ar')->withUnencryptedCookie(LocaleGuess::COOKIE, 'fa')->get('/fa/libraries'),
        ] as $case => $response) {
            $this->assertStringNotContainsString('data-locale-suggestion', $response->assertOk()->getContent(), $case);
        }
    }

    public function test_the_country_only_offers_and_only_through_cloudflare(): void
    {
        $this->open();
        // a forged header on a request that did not come from Cloudflare says nothing
        $html = $this->browser('en-US,en', ['CF-IPCountry' => 'IQ', 'CF-Connecting-IP' => '5.1.2.3'])->get('/fa/libraries')->getContent();
        $this->assertStringNotContainsString('data-locale-suggestion', $html);

        $cloudflare = ['REMOTE_ADDR' => '173.245.48.10'];
        $html = $this->withServerVariables($cloudflare)->browser('en-US,en', ['CF-IPCountry' => 'IQ', 'CF-Connecting-IP' => '5.1.2.3'])->get('/fa/libraries')->getContent();
        $this->assertStringContainsString('data-locale-suggestion="ar"', $html);
        // it never moves the visitor, and the browser's own language stands above it
        $this->withServerVariables($cloudflare)->browser('en-US,en', ['CF-IPCountry' => 'IQ', 'CF-Connecting-IP' => '5.1.2.3'])->get('/fa')->assertOk();
        $html = $this->withServerVariables($cloudflare)->browser('fa', ['CF-IPCountry' => 'IQ', 'CF-Connecting-IP' => '5.1.2.3'])->get('/fa/libraries')->getContent();
        $this->assertStringNotContainsString('data-locale-suggestion', $html);
        $html = $this->withServerVariables($cloudflare)->browser('en', ['CF-IPCountry' => 'DE', 'CF-Connecting-IP' => '5.1.2.3'])->get('/fa/libraries')->getContent();
        $this->assertStringNotContainsString('data-locale-suggestion', $html);
    }

    public function test_the_country_from_the_hosts_database_offers_too(): void
    {
        $this->open();
        \App\Support\GeoCountry::fake(fn (string $ip) => $ip === '5.1.2.3' ? 'IQ' : null);
        try {
            $html = $this->withServerVariables(['REMOTE_ADDR' => '5.1.2.3'])->browser('en-US,en')->get('/fa/libraries')->getContent();
            $this->assertStringContainsString('data-locale-suggestion="ar"', $html);
            $html = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->browser('en-US,en')->get('/fa/libraries')->getContent();
            $this->assertStringNotContainsString('data-locale-suggestion', $html);
        } finally {
            \App\Support\GeoCountry::fake(null);
        }
    }
}
