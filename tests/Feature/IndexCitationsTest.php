<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Models\SourcePage;
use App\Models\SourceVolume;
use App\Sources\CitationForms;
use App\Support\BibliographyLinks;
use App\Support\PrintedPage;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.741: the citations of another source's page that a page's text reads are indexed in source_page_links
 * (kind «cite»), where they stand in the text, and the page cited lists them under «ارجاع منابع به این صفحه».
 */
class IndexCitationsTest extends TestCase
{
    public function test_a_citation_read_in_a_page_is_indexed_and_listed_on_the_page_cited()
    {
        $monzavi = Source::create(['code' => 'monzavi-cite', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 50, 'title' => 'فهرستوارۀ آزمون']);
        $tabaqat = Source::create(['code' => 'tabaqat-cite', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 50, 'title' => 'طبقات آزمون', 'volumes_count' => 2]);
        $citing = SourceVolume::create(['source_id' => $monzavi->id, 'volume_number' => 1, 'facsimile_code' => 'monzavi-cite', 'page_first' => 1, 'page_last' => 10]);
        $cited = SourceVolume::create(['source_id' => $tabaqat->id, 'volume_number' => 2, 'facsimile_code' => 'tabaqat-cite', 'page_first' => 1, 'page_last' => 400]);
        SourceVolume::create(['source_id' => $tabaqat->id, 'volume_number' => 1, 'facsimile_code' => 'tabaqat-cite', 'page_first' => 1, 'page_last' => 400]);
        SourceCitationForm::create(['cited_source_id' => $tabaqat->id, 'citing_source_id' => $monzavi->id, 'context' => 'page_text',
            'names' => ['طبقات'], 'options' => ['volumes' => 2]]);
        // the site shows the cited source as text (config/bibliography.php)
        config(['bibliography.sources.tabaqat-cite' => ['text' => ['catalog' => 'tabaqat-cite', 'name' => 'طبقات آزمون', 'last_pages' => [1 => 400, 2 => 400]]]]);
        CitationForms::forget();
        BibliographyLinks::forget();
        $target = SourcePage::create(['source_volume_id' => $cited->id, 'page' => 388, 'text' => 'شیخ محمد بن علی، صاحب کتاب.']);
        // a page of the cited source with no text (page 50) is not indexed
        $text = "کتاب الصلاة از محمد بن علی (طبقات 388/2؛ طبقات 50/2).";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $citing->id, 'page' => 5, 'text' => $text]);

        $this->artisan('sources:index-citations', ['source' => ['monzavi-cite']])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->get();
        $this->assertCount(1, $links);
        $this->assertSame([PrintedPage::CITATION, SourcePage::class, $target->id], [$links[0]->kind, $links[0]->target_type, (int) $links[0]->target_id]);
        $this->assertSame('388/2', $links[0]->span);
        $this->assertSame('388/2', mb_substr($text, $links[0]->offset, 5));

        // run again: the same index, the one an editor rejected kept as rejected
        DB::table('source_page_links')->where('id', $links[0]->id)->update(['rejected_at' => now()]);
        $this->artisan('sources:index-citations', ['source' => ['monzavi-cite']])->assertSuccessful();
        $this->assertSame(1, DB::table('source_page_links')->where('source_page_id', $page)->count());
        DB::table('source_page_links')->where('source_page_id', $page)->update(['rejected_at' => null]);

        $this->get('/fa/sources/tabaqat-cite/2/page/388')->assertOk()
            ->assertSee('data-page-cited', false)->assertSee('ارجاع منابع به این صفحه')
            ->assertSee(route('source-pages.show', ['monzavi-cite', 1, 5]) . '#r' . $links[0]->offset, false);
        // the citing page draws the citation once, as it reads it, not again from the index
        $this->assertSame(1, substr_count($this->get('/fa/sources/monzavi-cite/1/page/5')->assertOk()->getContent(), '/fa/sources/tabaqat-cite/2/page/388'));
    }
}
