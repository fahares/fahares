<?php

namespace Tests\Feature;

use App\Support\ContributeGuide;
use Tests\TestCase;

/** «راهنمای مشارکت» (step 14.620): the page, its figures and the ways to it. */
class ContributeGuideTest extends TestCase
{
    public function test_the_guide_shows_every_figure_with_a_legend_line_for_each_pin(): void
    {
        $html = $this->get('/fa/guide/contribute')->assertOk()
            ->assertSee('راهنمای مشارکت')->assertSee('همه از یک در')->assertSee('پیشنهاد شما پس از فرستادن کجا می‌رود؟')
            ->getContent();

        foreach (ContributeGuide::FIGURES as $name => $shots) {
            foreach ($shots as $dev => $shot) {
                $this->assertFileExists(public_path("images/guide/contribute/{$name}-{$dev}.webp"));
                $this->assertMatchesRegularExpression('/data-guide-figure="' . $name . '-' . $dev . '"/', $html);
                // the figure's legend has a line for its highest pin
                preg_match('/data-guide-figure="' . $name . '-' . $dev . '".*?<ol[^>]*>(.*?)<\/ol>/s', $html, $m);
                $this->assertSame(max(array_column($shot['pins'], 0)), substr_count($m[1], '<li'), "$name-$dev");
            }
        }
    }

    public function test_the_guide_is_linked_from_the_footer_and_the_contributions_page(): void
    {
        $url = route('guide.contribute');
        $this->get('/fa/contributions')->assertOk()->assertSee('href="' . $url . '"', false);
        $this->get('/fa/contact')->assertOk()->assertSee('href="' . $url . '"', false);
    }

    public function test_the_arabic_guide_is_arabic(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $this->get('/ar/guide/contribute')->assertOk()->assertSee('دليل المساهمة')->assertDontSee('همه از یک در');
    }
}
