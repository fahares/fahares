<?php

namespace Tests\Feature;

use App\Models\Page;
use Tests\TestCase;

/** The «دادۀ باز فهارس» page (backlog item 203, step 14.700). */
class OpenDataPageTest extends TestCase
{
    public function test_the_page_links_the_release_the_doi_and_every_file()
    {
        $od = config('open-data');

        $this->get('/fa/open-data')->assertOk()
            ->assertSee('<h1', false)
            ->assertSee('دادۀ باز فهارس')
            ->assertSee($od['releases'] . '/tag/' . $od['release'], false)
            ->assertSee('https://doi.org/' . $od['doi'], false)
            ->assertSee('https://doi.org/' . $od['release_doi'], false)
            ->assertSee('CC BY 4.0')
            ->assertSee($od['releases'] . '/download/' . $od['release'] . '/' . $od['files']['csv'][0], false)
            ->assertSee($od['releases'] . '/download/' . $od['release'] . '/' . $od['files']['sqlite'][0], false)
            ->assertSee($od['releases'] . '/download/' . $od['release'] . '/' . $od['files']['parquet'][0], false)
            // the footer of every page
            ->assertSee('href="' . route('open-data') . '"', false);
    }

    public function test_the_page_describes_the_release_as_a_dataset()
    {
        $html = $this->get('/fa/open-data')->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<script type="application/ld\+json">\s*(\{.*?"@type": "Dataset".*?\})\s*</script>~s', $html, $m));
        $data = json_decode($m[1], true);
        $od = config('open-data');
        $this->assertSame(['https://doi.org/' . $od['doi'], $od['release'], true], [$data['@id'], $data['version'], $data['isAccessibleForFree']]);
        $this->assertCount(count($od['files']), $data['distribution']);
        $this->assertSame($od['releases'] . '/download/' . $od['release'] . '/' . $od['files']['csv'][0], $data['distribution'][0]['contentUrl']);
    }

    /** What crawlers are told (step 14.816): the download in robots.txt, llms.txt and the text of a refusal */
    public function test_crawlers_are_told_of_the_download()
    {
        $od = config('open-data');
        foreach (['robots.txt', 'llms.txt', 'refused.txt'] as $file) {
            $this->assertStringContainsString($od['releases'] . '/latest', file_get_contents(public_path($file)), $file);
        }
        $guide = file_get_contents(public_path('llms.txt'));
        $this->assertStringContainsString($od['doi'], $guide);

        // Its pages open, and its record addresses are routes of the site
        preg_match_all('~https://fahares\.net(/fa/[a-z-]+)~', $guide, $m);
        $this->assertGreaterThan(6, count(array_unique($m[1])));
        foreach (array_unique($m[1]) as $path) {
            $this->get($path)->assertOk();
        }
        foreach (['m' => 'manuscripts', 'w' => 'works', 'p' => 'people', 'l' => 'libraries', 's' => 'subjects'] as $letter => $records) {
            $this->assertStringContainsString("https://fahares.net/$letter/{id}", $guide);
            $this->assertTrue(\Illuminate\Support\Facades\Route::has("$records.permalink"));
        }

        // The rounded numbers it gives are still about right: else renew them
        foreach (['manuscripts' => 380000, 'works' => 95000, 'people' => 67000] as $table => $said) {
            $this->assertStringContainsString(number_format($said), $guide);
            $this->assertEqualsWithDelta($od['counts'][$table], $said, $said * 0.1, "llms.txt: the number of $table");
        }
    }

    public function test_the_about_page_and_the_sitemap_link_it()
    {
        Page::updateOrCreate(['slug' => 'about'], ['title' => 'درباره ما', 'body' => 'متن فارسی دربارۀ فهارس.']);

        $this->get('/fa/about')->assertOk()->assertSee('صفحۀ <a href="' . e(route('open-data')) . '"', false);
        $this->get('/sitemap-static-1.xml')->assertOk()->assertSee(route('open-data'), false);
    }
}
