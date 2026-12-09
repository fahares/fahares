<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Models\SourceVolume;
use App\Sources\CitationForms;
use App\Support\BibliographyLinks;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.559: Dena's «[ف: ۱ - ۱۱۶]» is a page of the catalogue of the library its copy line names, «(تهران - ملک ش:
 * ۲۷۳۹)», as the option line_library of Dena's citation form for that catalogue lists it (config
 * page_links.dena.contextual). The copy line may end lines before it; «[اهدائی ف: …]» and a line of a library no form
 * lists read nothing.
 */
class DenaLineCatalogueTest extends TestCase
{
    public function test_the_catalogue_of_the_copy_lines_library_is_read()
    {
        $dena = Source::create(['code' => 'dena', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'دنا', 'short_name' => 'دنا']);
        $volume = SourceVolume::create(['source_id' => $dena->id, 'volume_number' => 3, 'facsimile_code' => 'dena-3']);
        $malek = Source::create(['code' => 'catalogue-malek', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست ملک', 'volumes_count' => 9]);
        SourceVolume::create(['source_id' => $malek->id, 'volume_number' => 1, 'facsimile_code' => 'malek', 'page_first' => 1, 'page_last' => 900]);
        $golestan = Source::create(['code' => 'catalogue-golestan', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست کاخ گلستان', 'volumes_count' => 1]);
        SourceVolume::create(['source_id' => $golestan->id, 'volume_number' => 7, 'facsimile_code' => 'saltanati', 'page_first' => 1, 'page_last' => 823]);
        $form = fn (Source $cited, array $keys) => SourceCitationForm::create(['cited_source_id' => $cited->id, 'citing_source_id' => $dena->id,
            'context' => 'page_text', 'names' => [$cited->title], 'options' => ['volumes' => $cited->volumes_count, 'pairs_after_name' => true,
                'volume_first' => true, 'line_library' => $keys]]);
        $form($malek, ['تهران|ملک']);
        // one volume of a series whose volumes are separate books
        $form($golestan, ['تهران|سلطنتی#7']);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => $s['cite'], array_filter(BibliographyLinks::inProse($text, 'dena'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['source' => 'catalogue-malek', 'volume' => 1, 'page' => 116]],
            $cites('۶۵۹۹۷. (تهران - م لک ش: ۲۷۳۹) نسخ / ۲۰۰ برگ / [ف: ۱ - ۱۱۶]'));
        $this->assertSame([['source' => 'catalogue-golestan', 'volume' => 7, 'page' => 229]],
            $cites('۱۲. (تهران - سلطنتی ش: ۴۰۱) شکسته نستعلیق / ۴۵۷ صفحه / [ف: ۷ - ۲۲۹]'));
        // another volume of the series, a library no form lists, a gift's catalogue, another copy's line in between
        $this->assertSame([], $cites('۱۳. (تهران - سلطنتی ش: ۴۰۲) نستعلیق / [ف: ۵ - ۲۲]'));
        $this->assertSame([], $cites('۱۴. (کرمان - ملی ش: ۴۰۲) نستعلیق / [ف: ۵ - ۲۲]'));
        $this->assertSame([], $cites('۱۵. (تهران - ملک ش: ۴۰۲) نستعلیق / [اهدائی ف: ۱ - ۲۲]'));
        $this->assertSame([], $cites('۱۶. (تهران - ملک ش: ۴۰۲) نستعلیق / ۱۷. (کرمان - ملی ش: ۳) [ف: ۱ - ۲۲]'));

        // on the page the copy line ends a line before its «[ف: …]», which opens the viewer at the Malek page
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 10, 'text' => implode("\n", [
            '• آتشک / پزشکی / فارسی [5]',
            '۶۵۹۹۷. (تهران - ملک ش: ۲۷۳۹) جلال الدین / نسخ / ۲۰۰',
            'برگ / [ف: ۱ - ۱۱۶]',
        ])]);
        $html = $this->get('/sources/dena/3/page/10')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/open-catalog-viewer[^>]*&quot;catalog&quot;:&quot;malek&quot;[^>]*&quot;page&quot;:116/u', $html);
    }
}
