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
 * lists read nothing. Step 14.562: a catalogue the line names by a name of its own, «[عکسی ف: …]», by «series@city|library».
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

        // step 14.562: a catalogue the line calls by a name of its own, «[عکسی ف: …]», by the key «series@city|library»
        $akasi = Source::create(['code' => 'catalogue-marashi-akasi', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست عکسی مرعشی', 'volumes_count' => 3]);
        $form($akasi, ['عکسیف@قم|مرعشی']);
        CitationForms::forget();
        BibliographyLinks::forget();
        $this->assertSame([['source' => 'catalogue-marashi-akasi', 'volume' => 2, 'page' => 40]],
            $cites('۱۸. (قم - مرعشی ش: ۲۲۰) نسخ / [عک سی ف: ۲ - ۴۰]'));
        // not of another library's line, nor «ف» alone of a library the series key alone names
        $this->assertSame([], $cites('۱۹. (تهران - ملک ش: ۲۲۰) نسخ / [عکسی ف: ۲ - ۴۰]'));
        $this->assertSame([], $cites('۲۰. (قم - مرعشی ش: ۲۲۰) نسخ / [ف: ۲ - ۴۰]'));

        // on the page the copy line ends a line before its «[ف: …]», which opens the viewer at the Malek page
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 10, 'text' => implode("\n", [
            '• آتشک / پزشکی / فارسی [5]',
            '۶۵۹۹۷. (تهران - ملک ش: ۲۷۳۹) جلال الدین / نسخ / ۲۰۰',
            'برگ / [ف: ۱ - ۱۱۶]',
        ])]);
        $html = $this->get('/fa/sources/dena/3/page/10')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/open-catalog-viewer[^>]*&quot;catalog&quot;:&quot;malek&quot;[^>]*&quot;page&quot;:116/u', $html);
    }

    /**
     * Step 14.595: Fankha's own page texts, whose copy line is «۱۴. تهران؛ ملک؛ شماره نسخه: ۱۸۹۵» and ends its lines with
     * «[ف: ۱ - ۲۵۰]», read the library's catalogue as Dena's, by Fankha's copy of Dena's form.
     */
    public function test_fankhas_copy_lines_are_read_too()
    {
        $fankha = Source::create(['code' => 'fankha', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'فنخا', 'short_name' => 'فنخا']);
        $malek = Source::create(['code' => 'catalogue-malek', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست ملک', 'volumes_count' => 9]);
        SourceVolume::create(['source_id' => $malek->id, 'volume_number' => 1, 'facsimile_code' => 'malek', 'page_first' => 1, 'page_last' => 900]);
        SourceCitationForm::create(['cited_source_id' => $malek->id, 'citing_source_id' => $fankha->id, 'context' => 'page_text',
            'names' => [$malek->title], 'options' => ['volumes' => 9, 'pairs_after_name' => true, 'volume_first' => true, 'line_library' => ['تهران|ملک']]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => $s['cite'], array_filter(BibliographyLinks::inProse($text, 'fankha'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['source' => 'catalogue-malek', 'volume' => 1, 'page' => 250]],
            $cites("۱۴. تهران؛ ملک؛ شماره نسخه: ۱۸۹۵\nآغاز و انجام: برابر\nخط: نسخ، ۱۳۳گ، ۱۹ سطر [ف: ۱ - ۲۵۰]"));
        // another library, and a later copy whose line the pattern does not read
        $this->assertSame([], $cites("۱۵. کرمان؛ ملی؛ شماره نسخه: ۴۰۲\nخط: نسخ [ف: ۱ - ۲۵۰]"));
        $this->assertSame([], $cites("۱۴. تهران؛ ملک؛ شماره نسخه: ۱۸۹۵\nخط: نسخ\n\n۱۵. کرمان؛ ملی؛ بی‌شماره\nخط: نسخ [ف: ۱ - ۲۵۰]"));

        // step 14.600: a series of its own, without «ف», «[مؤید: ۳ - ۲۹۷]», by the key «series@city|library»
        $moayyed = Source::create(['code' => 'catalogue-moayyed', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مؤید', 'volumes_count' => 3]);
        SourceCitationForm::create(['cited_source_id' => $moayyed->id, 'citing_source_id' => $fankha->id, 'context' => 'page_text',
            'names' => [$moayyed->title], 'options' => ['volumes' => 3, 'pairs_after_name' => true, 'volume_first' => true, 'line_library' => ['مؤید@مشهد|شیخعلیحیدر']]]);
        CitationForms::forget();
        BibliographyLinks::forget();
        $this->assertSame([['source' => 'catalogue-moayyed', 'volume' => 3, 'page' => 297]],
            $cites("مشهد؛ شیخ علی حیدر؛ شماره نسخه: ۱۳۶۰/۶\nخط: نستعلیق، ۶۳گ [مؤید: ۳-۲۹۷]"));
        $this->assertSame([], $cites("۱۴. تهران؛ ملک؛ شماره نسخه: ۱۸۹۵\nخط: نسخ [مؤید: ۳-۲۹۷]"));
    }

    public function test_the_senates_catalogue_with_the_sign_before_its_f(): void
    {
        $dena = Source::firstOrCreate(['code' => 'dena'], ['kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'دنا', 'short_name' => 'دنا']);
        $senate = Source::create(['code' => 'catalogue-senate', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مجلس سنا', 'volumes_count' => 2]);
        SourceVolume::create(['source_id' => $senate->id, 'volume_number' => 1, 'facsimile_code' => 'senate', 'page_first' => 1, 'page_last' => 900]);
        SourceCitationForm::create(['cited_source_id' => $senate->id, 'citing_source_id' => $dena->id, 'context' => 'page_text',
            'names' => ['سنا ف'], 'options' => ['volumes' => 2, 'pairs_after_name' => true, 'volume_first' => true]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        foreach (['[سنا ف: ۱ - ۳۹۵]', '[سنا: ف - ۱ - ۳۹۵]', "[سنا:\nف - ۱ - ۳۹۵]"] as $text) {
            $segments = BibliographyLinks::inProse($text, 'dena');
            $this->assertSame([['source' => 'catalogue-senate', 'volume' => 1, 'page' => 395]], array_column($segments, 'cite'), $text);
            // the words stay as they are printed
            $this->assertSame($text, implode('', array_column($segments, 'text')));
        }
    }
}
