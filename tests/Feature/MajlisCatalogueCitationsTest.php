<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Models\SourceVolume;
use App\Sources\CitationForms;
use App\Support\BibliographyLinks;
use Tests\TestCase;

/**
 * Step 14.601: the Majlis catalogue's «نک:» lists cite books by volume and page right after the name, «دنا، ج ۹، ص
 * ۱۱۶۰»، «مرکز احیاء، ۴/ ۳۷۳»; a name that only begins another, «التراث العربی المخطوط»، reads nothing.
 */
class MajlisCatalogueCitationsTest extends TestCase
{
    public function test_volume_and_page_after_the_name_are_read()
    {
        $majlis = Source::create(['code' => 'majlis-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مجلس']);
        $dena = Source::create(['code' => 'dena-test', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 10, 'title' => 'دنا', 'volumes_count' => 12]);
        $ehya = Source::create(['code' => 'ehya-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مرکز احیاء', 'volumes_count' => 8]);
        SourceVolume::create(['source_id' => $dena->id, 'volume_number' => 9, 'facsimile_code' => 'dena-img', 'page_first' => 1, 'page_last' => 1300]);
        SourceVolume::create(['source_id' => $ehya->id, 'volume_number' => 4, 'facsimile_code' => 'ehya-img', 'page_first' => 1, 'page_last' => 600]);
        foreach ([[$dena, ['دنا']], [$ehya, ['مرکز احیاء', 'مرکز احیاء میراث']]] as [$cited, $names]) {
            SourceCitationForm::create(['cited_source_id' => $cited->id, 'citing_source_id' => $majlis->id, 'context' => 'page_text',
                'names' => $names, 'options' => ['volumes' => $cited->volumes_count, 'pairs_after_name' => true, 'volume_first' => true]]);
        }
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'majlis-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['dena', 9, 1160], ['ehya-test', 4, 373]], $cites('خدیویه مصر، ج ۴، ص ۱۹۰؛ دنا، ج ۹، ص ۱۱۶۰ـ۱۱۶۱؛ مرکز احیاء، ۴/ ۳۷۳.'));
        $this->assertSame([], $cites('التراث العربی المخطوط، ج ۸، ص ۱۹۸'));
    }

    /**
     * Step 14.605: Kahhala's «البداية 14: 29»، «فهرس المخطوطات المصورة 1: 102- 105», volume and page after the name.
     */
    public function test_kahhalas_volume_and_page_after_the_name_are_read()
    {
        $kahhala = Source::create(['code' => 'kahhala-test', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 10, 'title' => 'معجم المؤلفین']);
        $bidaya = Source::create(['code' => 'bidaya-test', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 10, 'title' => 'البدایة و النهایة', 'volumes_count' => 14]);
        SourceCitationForm::create(['cited_source_id' => $bidaya->id, 'citing_source_id' => $kahhala->id, 'context' => 'page_text',
            'names' => ['البداية'], 'options' => ['volumes' => 14, 'pairs_after_name' => true]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'kahhala-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['bidaya-test', 10, 315]], $cites('ابن كثير: البداية 10: 315، مختصر دول الاسلام 1: 111'));
        $this->assertSame([], $cites('البدر الطالع 2: 288'));
    }
}
