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

    /**
     * Step 14.606: the hadith union catalogue's «[فهرست الهیات تهران: ۷۳۸/۱]», page before volume; a copy line's
     * shelfmark «قم، گلپایگانی: ۱۸/۳۹» reads nothing.
     */
    public function test_the_hadith_union_catalogues_page_and_volume_are_read()
    {
        $hadith = Source::create(['code' => 'hadith-test', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 10, 'title' => 'فهرستگان حدیث']);
        $ilahiyat = Source::create(['code' => 'ilahiyat-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست الهیات', 'volumes_count' => 1]);
        SourceVolume::create(['source_id' => $ilahiyat->id, 'volume_number' => 1, 'facsimile_code' => 'ilahiyat-img', 'page_first' => 2, 'page_last' => 1227]);
        SourceCitationForm::create(['cited_source_id' => $ilahiyat->id, 'citing_source_id' => $hadith->id, 'context' => 'page_text',
            'names' => ['فهرست الهیات تهران'], 'options' => ['volumes' => 1]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'hadith-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['ilahiyat-test', 1, 738]], $cites('«173 ر - 180» 8 برگ [فهرست الهیات تهران: 738/1].'));
        $this->assertSame([], $cites('قم، گلپایگانی: 18/39، مقدمه و شرح دعای'));
    }

    /**
     * Step 14.607: the Malek catalogue's «سپه ۵: ۴۷۹» and «فیلمها ۶۸۲:۱», in the order that is a page of the catalogue.
     */
    public function test_the_malek_catalogue_reads_either_order()
    {
        $malek = Source::create(['code' => 'malek-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست ملک']);
        $films = Source::create(['code' => 'films-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست فیلمها', 'volumes_count' => 3]);
        SourceVolume::create(['source_id' => $films->id, 'volume_number' => 1, 'facsimile_code' => 'films-img', 'page_first' => 1, 'page_last' => 800]);
        SourceCitationForm::create(['cited_source_id' => $films->id, 'citing_source_id' => $malek->id, 'context' => 'page_text',
            'names' => ['فیلمها'], 'options' => ['volumes' => 3, 'pairs_after_name' => true, 'pairs_by_fit' => true]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'malek-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['films-test', 1, 682]], $cites('(ذریعه ۱۸: ۳۳۴ ـ فیلمها ۶۸۲:۱)'));
        $this->assertSame([['films-test', 1, 682]], $cites('(فیلمها ۱: ۶۸۲)'));
    }

    /**
     * Step 14.769: the Malek catalogue cites Sezgin's GAS by the German volume and page, in either order («سزگین ۳: ۲۵۱»,
     * «سزگین ۳۸۴:۷»): the Arabic page the margins' map places it on (database/data/citation_forms_malek_sezgin_step14_769.php).
     * A volume the site lacks (7) reads nothing, and the Arabic printing it cites beside it («ترجمۀ عربی ۲:۸۵») is not read.
     */
    public function test_the_malek_catalogue_reads_sezgin_by_the_german_page()
    {
        Source::create(['code' => 'catalogue-7ac531af190e', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست ملک']);
        Source::firstOrCreate(['code' => 'sezgin'], ['kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 10, 'title' => 'تاریخ التراث العربی', 'volumes_count' => 10]);
        ob_start();
        require base_path('database/data/citation_forms_malek_sezgin_step14_769.php');
        $this->assertStringStartsWith('1 form;', ob_get_clean());

        $viewer = fn (string $text) => array_values(array_map(fn ($s) => [$s['viewer']['catalog'], $s['viewer']['volume'], $s['viewer']['page']],
            array_filter(BibliographyLinks::inProse($text, 'catalogue-7ac531af190e'), fn ($s) => isset($s['viewer']))));
        // German III 251 is Arabic 386, I 439 is in the third part of vol. 1
        $this->assertSame([['sezgin', 3, 386]], $viewer('(بروکلمن ذیل ۱ ص ۳۶ ـ سزگین ۳: ۲۵۱)'));
        $this->assertSame([['sezgin-p3', 1, 91]], $viewer('(سزگین ۱:۴۳۹، ترجمۀ عربی ۲:۸۵)'));
        $this->assertSame([['sezgin', 8, 288]], $viewer('(سزگین ۱۶۱:۸)'));
        $this->assertSame([], $viewer('(سزگین ۳۸۴:۷ ـ فیلمها)'));
    }

    /**
     * Steps 14.610 and 14.612: Rawdat al-jannat's «ريحانة الادب 79:5» and the Damghan catalogue's «مرعشی٧٦/١», page
     * before volume.
     */
    public function test_rawdat_and_damghan_read_page_before_volume()
    {
        $rawdat = Source::create(['code' => 'rawdat-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'روضات']);
        $damghan = Source::create(['code' => 'damghan-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست دامغان']);
        $rayhana = Source::firstOrCreate(['code' => 'rayhana'], ['kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'ریحانة الادب', 'volumes_count' => 8]);
        $marashi = Source::create(['code' => 'marashi-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مرعشی', 'volumes_count' => 38]);
        SourceVolume::create(['source_id' => $marashi->id, 'volume_number' => 1, 'page_first' => 17, 'page_last' => 431]);
        SourceCitationForm::create(['cited_source_id' => $rayhana->id, 'citing_source_id' => $rawdat->id, 'context' => 'page_text',
            'names' => ['ريحانة الادب'], 'options' => ['volumes' => 8, 'pairs_after_name' => true]]);
        SourceCitationForm::create(['cited_source_id' => $marashi->id, 'citing_source_id' => $damghan->id, 'context' => 'page_text',
            'names' => ['مرعشی', 'فهرست مرعشی'], 'options' => ['volumes' => 38, 'pairs_after_name' => true, 'pairs_by_fit' => true]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text, string $citing) => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, $citing), fn ($s) => isset($s['cite']))));
        $this->assertSame([['rayhana', 5, 79]], $cites('ريحانة الادب 79:5', 'rawdat-test'));
        $this->assertSame([['marashi-test', 1, 76]], $cites('[مرعشی٧٦/١؛ التراث العربی١٥١/١]', 'damghan-test'));
        $this->assertSame([], $cites('[مرعشی٧٦/١]', 'rawdat-test'));
    }

    /**
     * Step 14.618: a volume_map keyed by name. Fuqaha's «الكرام البررة 590/2» is the Tabaqat's volume 11, its «نقباء
     * البشر 1097/3» volume 15.
     */
    public function test_a_volume_map_is_chosen_by_the_name_before_the_pair()
    {
        $fuqaha = Source::create(['code' => 'fuqaha-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 10, 'title' => 'طبقات الفقهاء']);
        $tabaqat = Source::create(['code' => 'tabaqat-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 10, 'title' => 'طبقات أعلام الشیعة', 'volumes_count' => 17]);
        foreach ([10 => 461, 11 => 834, 12 => 650, 13 => 465, 14 => 901, 15 => 1278, 16 => 1661, 17 => 608] as $v => $last) {
            SourceVolume::create(['source_id' => $tabaqat->id, 'volume_number' => $v, 'page_first' => 1, 'page_last' => $last]);
        }
        SourceCitationForm::create(['cited_source_id' => $tabaqat->id, 'citing_source_id' => $fuqaha->id, 'context' => 'page_text',
            'names' => ['الكرام البررة', 'نقباء البشر'], 'options' => ['volumes' => 17, 'volume_map' => [
                'الكرام البررة' => [1 => [10], 2 => [11], 3 => [12]],
                'نقباء البشر' => [1 => [13], 2 => [14], 3 => [15], 4 => [16], 5 => [17]],
            ]]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'fuqaha-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([[11, 590], [15, 1097]], $cites('الكرام البررة 590/2، نقباء البشر 1097/3'));
        $this->assertSame([[13, 39]], $cites('نقباء البشر 39/1'));
        // a page past the part's volume
        $this->assertSame([], $cites('الكرام البررة 700/1'));
    }

    /**
     * Step 14.625: a dash between two words of a name, the Kalam heritage's «ملك - طهران 1:56(1292، …)».
     */
    public function test_a_name_with_a_dash_in_it_is_read()
    {
        $kalam = Source::create(['code' => 'kalam-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 10, 'title' => 'معجم التراث الکلامی']);
        $malek = Source::create(['code' => 'malek-dash', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست ملک', 'volumes_count' => 10]);
        SourceVolume::create(['source_id' => $malek->id, 'volume_number' => 1, 'facsimile_code' => 'malek-img', 'page_first' => 1, 'page_last' => 623]);
        SourceCitationForm::create(['cited_source_id' => $malek->id, 'citing_source_id' => $kalam->id, 'context' => 'page_text',
            'regex' => 'ملک\\s*-?\\s*طهران', 'options' => ['volumes' => 10, 'pairs_after_name' => true, 'volume_first' => true]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'kalam-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['malek-dash', 1, 56]], $cites('ملك - طهران 1:56(1292، 1065 ه‍، 72 ورقة).'));
        $this->assertSame([['malek-dash', 1, 56]], $cites('ملك طهران 1:56'));
        $this->assertSame([], $cites('مكتبة دهخدا - طهران (273/5، 1228 ه‍).'));
    }

    public function test_monzavi_reads_the_history_of_tazkiras_page_before_volume()
    {
        $monzavi = Source::create(['code' => 'monzavi-tz', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 10, 'title' => 'فهرستواره']);
        $tazkira = Source::create(['code' => 'tazkira-tz', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 10, 'title' => 'تاریخ تذکره‌های فارسی', 'volumes_count' => 2]);
        SourceVolume::create(['source_id' => $tazkira->id, 'volume_number' => 1, 'facsimile_code' => 'tz-img', 'page_first' => 1, 'page_last' => 765]);
        SourceVolume::create(['source_id' => $tazkira->id, 'volume_number' => 2, 'facsimile_code' => 'tz-img', 'page_first' => 1, 'page_last' => 867]);
        SourceCitationForm::create(['cited_source_id' => $tazkira->id, 'citing_source_id' => $monzavi->id, 'context' => 'page_text',
            'names' => ['تاریخ تذکره‌ها', 'تاریخ تذکره ها', 'تاریخ تذکره'], 'options' => ['volumes' => 2]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'monzavi-tz'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['tazkira-tz', 1, 303]], $cites('ذریعه‌ای نیست؛ تاریخ تذکره‌ها 303/1.'));
        $this->assertSame([['tazkira-tz', 2, 644]], $cites('آستان قدس؛ تاریخ تذکره 644/2.'));
    }
}
