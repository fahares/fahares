<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Models\SourceVolume;
use App\Sources\CitationForms;
use App\Support\BibliographyLinks;
use Tests\TestCase;

/**
 * Step 14.567: a citation form's volume_map. Monzavi's «طبقات 488/12» is page 488 of the twelfth century, the site's
 * volume 9 of Tabaqat; of a century in several volumes, the one whose pages hold the page, and else nothing.
 */
class CitationVolumeMapTest extends TestCase
{
    public function test_the_cited_number_is_mapped_onto_the_volumes_that_hold_the_page()
    {
        $monzavi = Source::create(['code' => 'monzavi-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 50, 'title' => 'فهرستواره']);
        $tabaqat = Source::create(['code' => 'tabaqat-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 50, 'title' => 'طبقات اعلام الشیعه', 'volumes_count' => 4]);
        foreach ([1 => 600, 2 => 400, 3 => 900, 4 => 300] as $volume => $last) {
            SourceVolume::create(['source_id' => $tabaqat->id, 'volume_number' => $volume, 'facsimile_code' => 'tabaqat-test', 'page_first' => 1, 'page_last' => $last]);
        }
        SourceCitationForm::create(['cited_source_id' => $tabaqat->id, 'citing_source_id' => $monzavi->id, 'context' => 'page_text',
            'names' => ['طبقات'], 'options' => ['volumes' => 4, 'volume_map' => [11 => [1], 12 => [2], 13 => [3, 4]]]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'monzavi-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([[2, 388]], $cites('طبقات 388/12'));
        $this->assertSame([[1, 524], [1, 525]], $cites('طبقات 524/11؛ همان‌جا 525/11'), 'ibid read the same way');
        // the thirteenth century's page 700 is only in the third volume; page 200 is in both, page 950 in neither
        $this->assertSame([[3, 700]], $cites('طبقات 700/13'));
        $this->assertSame([], $cites('طبقات 200/13'));
        $this->assertSame([], $cites('طبقات 950/13'));
        // a number the map does not name, not even as one of the book's own volumes
        $this->assertSame([], $cites('طبقات 100/2'));
    }
}
