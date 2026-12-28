<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Support\Seo;
use App\Support\SiteIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** The site names and introduces itself in one wording, kept in SiteIdentity (step 14.874). */
class SiteIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_home_page_uses_one_title_and_introduction_everywhere(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();
        $title = e(SiteIdentity::title());
        $introduction = e(SiteIdentity::introduction());

        $this->assertStringContainsString("<title>{$title}</title>", $html);
        $this->assertStringContainsString('property="og:site_name" content="'.e(SiteIdentity::name()).'"', $html);
        $this->assertStringContainsString('property="og:title" content="'.$title.'"', $html);
        $this->assertStringContainsString('name="twitter:title" content="'.$title.'"', $html);
        $this->assertStringContainsString('name="description" content="'.$introduction.'"', $html);
        $this->assertStringContainsString('name="twitter:description" content="'.$introduction.'"', $html);
        $this->assertSame(SiteIdentity::tagline(), Seo::siteSchema()[0]['alternateName']);
    }

    public function test_the_panel_defaults_are_the_same_title(): void
    {
        $this->assertSame(SiteIdentity::TAGLINE, SiteSetting::DEFAULTS['home.eyebrow']);
        $this->assertSame(SiteIdentity::TAGLINE, SiteSetting::DEFAULTS['mail.subtitle']);
    }

    /** A changed title must reach the introduction, in each language, and the page shown while the site is down. */
    public function test_the_introduction_and_the_down_page_carry_the_title(): void
    {
        foreach (['fa', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->assertStringContainsString(SiteIdentity::tagline(), SiteIdentity::introduction());
        }
        $this->assertStringContainsString(SiteIdentity::TAGLINE, file_get_contents(base_path('docker/down/index.html')));
    }

    /** No template or class writes the title by hand, nor any of the wordings it replaced. */
    public function test_no_code_writes_the_title_by_hand(): void
    {
        $wordings = [
            SiteIdentity::TAGLINE, 'پایگاه جامع کتاب', 'سامانه جامع', 'سامانۀ جامع', 'سامانه و موتور جست', 'فهرستگان نسخ خطی جهان اسلام',
        ];
        $found = [];
        foreach (Finder::create()->files()->name('*.php')->in([app_path(), resource_path('views')]) as $file) {
            foreach ($wordings as $wording) {
                if ($file->getFilename() !== 'SiteIdentity.php' && str_contains($file->getContents(), $wording)) {
                    $found[] = $file->getRelativePathname().': '.$wording;
                }
            }
        }
        $this->assertSame([], $found);
    }
}
