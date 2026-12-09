<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Models\SourceVolume;
use App\Sources\CitationForms;
use App\Support\BibliographyLinks;
use App\Support\PrintedPage;
use Tests\TestCase;

/**
 * Step 14.580: al-Dhari'a's citations of the Majlis and Sepahsalar catalogues. «المجلس 365:3» and «فهرس مدرسة سپهسالار
 * (ج 2 - ص 415)» are pages; «(المجلس 1967)» and «(سپهسالار 684/2)» are shelfmarks (option shelfmarks); «كما في فهرسها
 * 692:3» is a page of the catalogue of the library named before it (config page_links.dharia.contextual). On the page a
 * mark parts the name from its numbers, «WBفهرست المجلس 601:3».
 */
class DhariaLibraryCatalogueTest extends TestCase
{
    public function test_the_majlis_and_sepahsalar_catalogues_are_read()
    {
        $dharia = Source::create(['code' => 'dharia', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 90, 'title' => 'الذریعة']);
        $majlis = Source::create(['code' => 'catalogue-majlis-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مجلس', 'volumes_count' => 10]);
        foreach ([2 => 539, 3 => 782, 10 => 2230] as $volume => $last) {
            SourceVolume::create(['source_id' => $majlis->id, 'volume_number' => $volume, 'facsimile_code' => 'majlis', 'page_first' => 2, 'page_last' => $last]);
        }
        $sepahsalar = Source::create(['code' => 'catalogue-sepahsalar-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست سپهسالار', 'volumes_count' => 5]);
        foreach ([1 => 700, 2 => 795] as $volume => $last) {
            SourceVolume::create(['source_id' => $sepahsalar->id, 'volume_number' => $volume, 'facsimile_code' => 'sepahsalar', 'page_first' => 1, 'page_last' => $last]);
        }
        foreach ([[$majlis, ['المجلس', 'مجلس', 'فهرس المجلس', 'فهرست المجلس']], [$sepahsalar, ['سپهسالار', 'فهرس مدرسة سپهسالار']]] as [$cited, $names]) {
            SourceCitationForm::create(['cited_source_id' => $cited->id, 'citing_source_id' => $dharia->id, 'context' => 'page_text',
                'names' => $names, 'options' => ['volumes' => $cited->volumes_count, 'pairs_by_fit' => true, 'shelfmarks' => true]]);
        }
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text, string $before = '') => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'dharia', $before), fn ($s) => isset($s['cite']))));
        $m = 'catalogue-majlis-test';
        $s = 'catalogue-sepahsalar-test';
        $this->assertSame([[$m, 3, 365], [$s, 2, 645]], $cites('كما استظهر الأخير في فهرسي (المجلس 365:3 و سپهسالار 645:2)'));
        $this->assertSame([[$s, 2, 415]], $cites('كما في فهرس مدرسة سپهسالار (ج 2 - ص 415).'));
        $this->assertSame([[$s, 2, 645]], $cites('سپهسالار (645:2)'));
        // shelfmarks: a number alone, two joined by «/»
        $this->assertSame([], $cites('يوجد في (المجلس 1967) من القرن'));
        $this->assertSame([], $cites('في نسخ متعددة منها في (سپهسالار 684/2)'));
        $this->assertSame([], $cites('في (المجلس 3705/4)'));

        // the library named last before «فهرسها»
        $this->assertSame([[$m, 3, 7]], $cites('في سنة 1117 في مكتبة المجلس كما في فهرسها ج 3 ص 7.'));
        $this->assertSame([[$m, 3, 692]], $cites(' 692:3', 'في (المجلس) كما في فهرسها'));
        $this->assertSame([[$m, 3, 682]], $cites(' (ج 3 - ص 682', 'موجودة بالمجلس كما في فهرسها'));
        $this->assertSame([[$s, 2, 98]], $cites(' ج 2 ص 98', 'في مكتبة (سپهسالار) كما في فهرسها'));
        // another library, or one named after it, the old Sepahsalar school
        $this->assertSame([], $cites(' 136:4', 'في (الرضوية) كما في فهرسها'));
        $this->assertSame([], $cites(' 338:1', 'في (المجلس) و (الملية) كما في فهرسها'));
        $this->assertSame([], $cites(' 3:2', 'في مدرسة سپهسالار القديمة كما في فهرسها'));
        $this->assertSame([], $cites('في مكتبة حالت أفندي كما في فهرسها (ج 2 ص 5)'));

        // on the page, a mark between the name and its numbers
        PrintedPage::citing('dharia');
        $html = (string) PrintedPage::text("و ترجم في (\u{E020}WB\u{E021}الطرائق\u{E022} 187:3) و \u{E020}WB\u{E021}فهرست المجلس\u{E022} 601:3.\n"
            . "توجد في (\u{E020}OB\u{E021}المجلس\u{E022}) كما في \u{E020}WB\u{E021}فهرسها\u{E022} 692:3 و (\u{E020}OB\u{E021}المجلس\u{E022} 3705/4)");
        $this->assertStringContainsString('&quot;catalog&quot;:&quot;majlis&quot;', $html);
        preg_match_all('/&quot;volume&quot;:(\d+),&quot;page&quot;:(\d+)/', $html, $pages);
        $this->assertSame(['601', '692'], $pages[2]);
    }

    /**
     * Step 14.586: the Motahhari school's catalogue writes the old Sepahsalar catalogue's volume and page either way,
     * «سپه 2: 452», «سپه 583: 1»; each is read in the one order that is a page, and a pair that is a page both ways is not.
     */
    public function test_the_motahhari_catalogue_reads_the_old_sepahsalar_catalogue_both_ways()
    {
        $motahhari = Source::create(['code' => 'motahhari-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مطهری']);
        $old = Source::create(['code' => 'catalogue-sepahsalar-old', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست سپهسالار', 'volumes_count' => 5]);
        foreach ([1 => 700, 2 => 795, 3 => 546] as $volume => $last) {
            SourceVolume::create(['source_id' => $old->id, 'volume_number' => $volume, 'facsimile_code' => 'sepahsalar', 'page_first' => 1, 'page_last' => $last]);
        }
        SourceCitationForm::create(['cited_source_id' => $old->id, 'citing_source_id' => $motahhari->id, 'context' => 'page_text',
            'names' => ['سپه', 'فهرست سپهسالار'], 'options' => ['volumes' => 5, 'pairs_by_fit' => true]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'motahhari-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([[2, 452]], $cites('(سپه 2: 452)'));
        $this->assertSame([[1, 583]], $cites('سپه 583: 1- فهرست دانشگاه 961'));
        $this->assertSame([[1, 187]], $cites('در فهرست سپهسالار 1: 187 بنام رساله در قرائت'));
        $this->assertSame([], $cites('سپه 3: 2'));
    }

    /**
     * Step 14.590: a bare page is a page of the one volume that holds it only when every volume's pages are known; of a
     * catalogue with two of its fourteen volumes ranged, «مشترک پاکستان 11-747» is no page of volume 5.
     */
    public function test_a_bare_page_needs_every_volume_ranged()
    {
        $citing = Source::create(['code' => 'golpaygani-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست گلپایگانی']);
        $pakistan = Source::create(['code' => 'pakistan-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مشترک پاکستان', 'volumes_count' => 14]);
        SourceVolume::create(['source_id' => $pakistan->id, 'volume_number' => 3, 'facsimile_code' => 'pakistan', 'page_first' => 1210, 'page_last' => 2133]);
        SourceVolume::create(['source_id' => $pakistan->id, 'volume_number' => 5, 'facsimile_code' => 'pakistan', 'page_first' => 1, 'page_last' => 921]);
        SourceCitationForm::create(['cited_source_id' => $pakistan->id, 'citing_source_id' => $citing->id, 'context' => 'page_text',
            'names' => ['مشترک پاکستان'], 'options' => ['volumes' => 14]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'golpaygani-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([[5, 39]], $cites('فهرست مشترک پاکستان ۳۹/۵'));
        $this->assertSame([], $cites('فهرست مشترک پاکستان ۱۱-۷۴۷'));
        $this->assertSame([], $cites('مشترک پاکستان ۳۹-۴۰'));
    }

    /**
     * Step 14.592: the Tehran University catalogue's volumes 1-7 are another source's (volumes_in); «دانشگاه 240:2» is
     * read in the order that is a page, and «(دانشگاه 1035/25)» is a shelfmark.
     */
    public function test_the_university_catalogue_reads_its_first_volumes_in_the_meshkat_catalogue()
    {
        $citing = Source::create(['code' => 'motahhari-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مطهری']);
        $university = Source::create(['code' => 'university-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست دانشگاه', 'volumes_count' => 17]);
        $meshkat = Source::create(['code' => 'meshkat-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مشکوة', 'volumes_count' => 7]);
        SourceVolume::create(['source_id' => $meshkat->id, 'volume_number' => 2, 'facsimile_code' => 'tehran-univ', 'page_first' => 2, 'page_last' => 898]);
        SourceVolume::create(['source_id' => $university->id, 'volume_number' => 10, 'facsimile_code' => 'tehran-univ', 'page_first' => 1505, 'page_last' => 2000]);
        SourceCitationForm::create(['cited_source_id' => $university->id, 'citing_source_id' => $citing->id, 'context' => 'page_text',
            'names' => ['دانشگاه', 'فهرست دانشگاه'], 'options' => ['volumes' => 17, 'pairs_by_fit' => true, 'shelfmarks' => true,
                'volumes_in' => ['source' => 'meshkat-test', 'to' => 7]]]);
        CitationForms::forget();
        BibliographyLinks::forget();

        $cites = fn (string $text) => array_values(array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_filter(BibliographyLinks::inProse($text, 'motahhari-test'), fn ($s) => isset($s['cite']))));
        $this->assertSame([['meshkat-test', 2, 465]], $cites('(سپه 2: 452 و فهرست دانشگاه 2: 465)'));
        $this->assertSame([['meshkat-test', 2, 240]], $cites('دانشگاه 240:2'));
        $this->assertSame([['university-test', 10, 1700]], $cites('دانشگاه 10: 1700'));
        $this->assertSame([], $cites('(دانشگاه 1035/25)'));
    }
}
