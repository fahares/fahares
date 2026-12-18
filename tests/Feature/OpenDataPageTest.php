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

    public function test_the_about_page_and_the_sitemap_link_it()
    {
        Page::updateOrCreate(['slug' => 'about'], ['title' => 'درباره ما', 'body' => 'متن فارسی دربارۀ فهارس.']);

        $this->get('/fa/about')->assertOk()->assertSee('صفحۀ <a href="' . e(route('open-data')) . '"', false);
        $this->get('/sitemap-static-1.xml')->assertOk()->assertSee(route('open-data'), false);
    }
}
