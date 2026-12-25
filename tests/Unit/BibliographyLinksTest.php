<?php

namespace Tests\Unit;

use App\Support\BibliographyLinks;
use Tests\TestCase;

class BibliographyLinksTest extends TestCase
{
    private function links(string $entry): array
    {
        return array_values(array_map(
            fn ($s) => [$s['text'], $s['url']],
            array_filter(BibliographyLinks::segments($entry), fn ($s) => isset($s['url']))
        ));
    }

    public function test_page_volume_citations_of_known_sources_are_linked()
    {
        $this->assertSame([
            ['90/25', 'https://lib.eshia.ir/71602/25/90'],
            ['107/8', 'https://lib.eshia.ir/71602/8/107'],
            ['369/4', 'https://lib.eshia.ir/10984/4/369'],
        ], $this->links('دنتا 2/ 207؛ الذریعة 90/25 و 107/8؛ ریحانة الادب 369/4'));
    }

    public function test_only_citations_is_a_line_of_source_names_and_linked_citations()
    {
        $this->assertTrue(BibliographyLinks::onlyCitations('الذریعة 326/15، 297/23'));
        $this->assertTrue(BibliographyLinks::onlyCitations('الذریعة 326/15 و 297/23'));
        $this->assertTrue(BibliographyLinks::onlyCitations('ریحانة الأدب 375/4'));
        $this->assertTrue(BibliographyLinks::onlyCitations('الذریعة، ج 15، ص 326'));
        $this->assertFalse(BibliographyLinks::onlyCitations('الذریعة 326/15 (چاپ نجف)'));
        $this->assertFalse(BibliographyLinks::onlyCitations('الذریعة 326/15؛ دنتا 1102/1'));
        $this->assertFalse(BibliographyLinks::onlyCitations('دنتا 1102/1 (8 نسخه)'));
        $this->assertFalse(BibliographyLinks::onlyCitations('کتاب‌شناسی آثار فیض 138'));
    }

    public function test_spellings_bare_continuations_and_ranges()
    {
        $this->assertSame([
            ['865/9', 'https://lib.eshia.ir/71602/9/865'],
            ['221/2', 'https://lib.eshia.ir/71602/2/221'],
            ['287/26', '#'],
        ], $this->links('الذريعة 865/9؛ 221/2؛ 287/26'));

        $this->assertCount(2, $this->links('الذریعه 509/2 رقم 1998 و 60/20'));
        $this->assertSame([['13/19', 'https://lib.eshia.ir/71602/19/13']], $this->links('ذریعه 13/19-15'));
        $this->assertSame([['417/3', 'https://lib.eshia.ir/10984/3/417']], $this->links('ریحانه 417/3-420'));
    }

    public function test_a_bare_page_after_va_is_in_the_volume_of_the_citation_before_it()
    {
        $this->assertSame([
            ['109/20', 'https://lib.eshia.ir/71602/20/109'],
            ['130/24', 'https://lib.eshia.ir/71602/24/130'],
            ['131', 'https://lib.eshia.ir/71602/24/131'],
            ['162/5', 'https://lib.eshia.ir/71602/5/162'],
            ['317', 'https://lib.eshia.ir/71602/5/317'],
        ], $this->links('الذريعة 109/20 و 130/24 و 131 و 162/5 و 317'));

        $this->assertCount(3, $this->links('الذریعة 130/24 و 131 و 135'));
        $this->assertSame([], $this->links('دنتا 2/207 و 208'));                  // not a linked source
        $this->assertCount(1, $this->links('الذریعة 509/2 رقم 1998 و 20'));      // follows a number, not a citation
        $this->assertCount(1, $this->links('الذریعة 509/2؛ 20'));                 // only «و» joins a bare page
        $this->assertCount(1, $this->links('الذریعة 13/19-15 و 20'));
        $this->assertCount(1, $this->links('الذریعة 374/1 و 13: 366'));          // «volume: page», not a page of volume 1
    }

    public function test_other_sources_are_not_linked_even_after_a_known_one()
    {
        // «دنتا» is not linked; Monzavi, a text source since step 13.69, opens its page text (step 13.73)
        $this->assertSame([['549/7', url('/fa/sources/monzavi/7/page/549')]], $this->links('دنتا 1177/2؛ فهرستواره منزوی 549/7'));
        // Sarkis's «معجم المطبوعات» is a text source since step 14.18; the Najaf one is another book
        $this->assertSame([['865/9', 'https://lib.eshia.ir/71602/9/865']], $this->links('الذریعة 865/9، معجم المطبوعات النجفیة 23/1'));
        $this->assertSame([], $this->links('الذریعة 287/27'));
    }

    public function test_notes_in_parentheses_keep_the_source_and_text_is_preserved()
    {
        $entry = 'الذریعة 11/1 (1نسخه) و 23/2؛ مرقوم پنجم (چاپی)';
        $this->assertCount(2, $this->links($entry));
        $this->assertSame($entry, implode('', array_column(BibliographyLinks::segments($entry), 'text')));
    }

    public function test_html_escapes_text_and_uses_persian_digits()
    {
        $html = (string) BibliographyLinks::html('الذریعة 90/25 <b>نکته</b>');
        $this->assertStringContainsString('&lt;b&gt;نکته&lt;/b&gt;', $html);
        $this->assertStringContainsString('href="https://lib.eshia.ir/71602/25/90"', $html);
        $this->assertStringContainsString('>۹۰/۲۵</a>', $html);
    }

    public function test_dharia_citations_open_the_page_viewer_unless_the_scan_lacks_the_page()
    {
        $viewer = fn (string $entry) => array_values(array_filter(
            array_map(fn ($s) => $s['viewer'] ?? null, BibliographyLinks::segments($entry))
        ));

        $this->assertSame(
            [['catalog' => 'dharia', 'catalogName' => 'الذریعة', 'volume' => 3, 'page' => 402]],
            $viewer('الذریعة 402/3')
        );
        $this->assertSame([], $viewer('الذریعة 98/9'));      // missing from the scan
        $this->assertSame([], $viewer('الذریعة 600/3'));     // past the last page of volume 3

        // volume 26 (the Mustadrakat) is not on eshia: it opens the viewer and has no eshia link
        $this->assertSame(
            [['catalog' => 'dharia', 'catalogName' => 'الذریعة', 'volume' => 26, 'page' => 287]],
            $viewer('الذریعه 287/26')
        );
        $this->assertSame([], $this->links('الذریعة 408/26'));   // past the last page of volume 26
        $this->assertStringNotContainsString('71602/26', (string) BibliographyLinks::html('الذریعة 287/26'));

        $html = (string) BibliographyLinks::html('الذریعة 402/3');
        $this->assertStringContainsString('href="https://lib.eshia.ir/71602/3/402"', $html);
        $this->assertStringContainsString("open-catalog-viewer", $html);
        $this->assertStringContainsString('&quot;catalog&quot;:&quot;dharia&quot;', $html);
    }

    public function test_rayhana_citations_open_the_viewer_and_keep_the_link_past_the_scan()
    {
        $viewer = fn (string $entry) => array_values(array_filter(
            array_map(fn ($s) => $s['viewer'] ?? null, BibliographyLinks::segments($entry))
        ));

        $this->assertSame(
            [['catalog' => 'rayhana', 'catalogName' => 'ریحانة الادب', 'volume' => 2, 'page' => 422]],
            $viewer('ریحانة الادب 422/2')
        );
        $this->assertSame([], $viewer('ریحانة الادب 456/2')); // last page of volume 2, not in the scan
        $this->assertSame([], $viewer('ریحانة الادب 404/6'));
        $this->assertSame([], $viewer('ریحانة الادب 3/6'));   // missing from the scan
        $this->assertSame([['456/2', 'https://lib.eshia.ir/10984/2/456'], ['3/6', 'https://lib.eshia.ir/10984/6/3']],
            $this->links('ریحانة الادب 456/2؛ 3/6'));

        $html = (string) BibliographyLinks::html('ریحانه 422/2');
        $this->assertStringContainsString('href="https://lib.eshia.ir/10984/2/422"', $html);
        $this->assertStringContainsString('&quot;catalog&quot;:&quot;rayhana&quot;', $html);
    }

    public function test_kashf_columns_open_the_viewer_and_have_no_link_otherwise()
    {
        $viewer = fn (string $entry) => array_values(array_filter(
            array_map(fn ($s) => $s['viewer'] ?? null, BibliographyLinks::segments($entry))
        ));

        $this->assertSame(
            [
                ['catalog' => 'kashf', 'catalogName' => 'کشف الظنون', 'volume' => 1, 'page' => 500],
                ['catalog' => 'kashf', 'catalogName' => 'کشف الظنون', 'volume' => 2, 'page' => 1342],
            ],
            $viewer('كشف الظنون 500/1 و 1342/2')
        );
        // volume 2 starts at column 945; 23/2 and 1544/1 are not in this edition
        $this->assertSame([], $this->links('کشف الظنون 23/2؛ 1544/1'));

        $html = (string) BibliographyLinks::html('کشف الظنون: 1075/2');
        $this->assertStringContainsString('href="#" title="دیدن برگۀ کشف الظنون، ج ۲، ستون ۱۰۷۵"', $html);
        $this->assertStringContainsString('&quot;catalog&quot;:&quot;kashf&quot;', $html);
    }

    public function test_idah_and_hadiyya_columns_open_the_viewer_under_all_their_names()
    {
        $viewer = fn (string $entry) => array_map(
            fn ($v) => [$v['catalog'], $v['volume'], $v['page']],
            array_values(array_filter(array_map(fn ($s) => $s['viewer'] ?? null, BibliographyLinks::segments($entry))))
        );

        $this->assertSame([['idah', 1, 302], ['idah', 2, 23], ['idah', 2, 504]],
            $viewer('ایضاح المكنون 302/1؛ ذیل کشف الظنون 23/2؛ ذیل چلبی 504/2'));
        $this->assertSame([['hadiyya', 1, 406], ['hadiyya', 2, 39], ['hadiyya', 1, 249]],
            $viewer('هدية العارفين 406/1 و 39/2؛ بغدادی، هدیه 249/1'));
        $this->assertSame([], $viewer('ایضاح المکنون 659/1؛ هدیة العارفین 590/2')); // past the last column
        $this->assertSame([['kashf', 1, 500]], $viewer('کشف الظنون 500/1'));
    }

    public function test_kahhala_opens_the_viewer_under_all_its_names_and_forms()
    {
        $viewer = fn (string $entry) => array_map(
            fn ($v) => [$v['catalog'], $v['volume'], $v['page']],
            array_values(array_filter(array_map(fn ($s) => $s['viewer'] ?? null, BibliographyLinks::segments($entry))))
        );

        $this->assertSame([['kahhala', 5, 128], ['kahhala', 3, 105], ['kahhala', 11, 291], ['kahhala', 9, 285]],
            $viewer('معجم المؤلفین 128/5؛ کحاله 105/3؛ معجم المؤلفین، کحاله 291/11؛ معجم المؤلفين 285/9'));
        $this->assertSame([['kahhala', 12, 46], ['kahhala', 6, 162], ['kahhala', 4, 216]],
            $viewer('معجم المولفین 46/12؛ معجم المؤلفين كحالة 162/6؛ معجم المؤلفین عمر رضا کحاله: 216/4'));
        $this->assertSame([['kahhala', 13, 304], ['kahhala', 9, 87], ['kahhala', 11, 196]],
            $viewer('معجم المؤلفین 13/ 304؛ معجم المؤلفين 87/9 و 196/11'));

        // «volume: page» or «page: volume», «volume-page» and «ج/ص» right after the name
        $this->assertSame([['kahhala', 9, 15], ['kahhala', 7, 108], ['kahhala', 11, 314], ['kahhala', 12, 218]],
            $viewer('معجم المؤلفين 9: 15؛ معجم المولفین 108: 7؛ معجم المؤلفين 11-314؛ معجم المؤلفين، ج 12، ص 218-219'));

        // the four-volume Risala edition, other books named alike, pages past the volume
        $this->assertSame([], $viewer('معجم المؤلفین، کحاله (چاپ جدید) 334/3؛ کحاله (چاپ جدید)130/2؛ معجم المؤلفين، کحاله چاپ جدید 346/2'));
        $this->assertSame([], $viewer('معجم المؤلفین العراقیین 120/2؛ تكملة معجم المؤلفين 45/1؛ مستدرک علی معجم المؤلفین 527/1'));
        $this->assertSame([], $viewer('معجم المؤلفین 321/11؛ معجم المؤلفین 779/3'));
        $this->assertSame([['kahhala', 13, 421]], $viewer('کحاله 421/13'));

        // the other sources keep reading a colon or a dash only as before
        $this->assertSame([], $this->links('الذریعة 13-15'));
        $this->assertStringContainsString('href="#" title="دیدن برگۀ معجم المؤلفین، ج ۳، ص ۱۰۵"', (string) BibliographyLinks::html('کحاله 105/3'));
    }

    public function test_zirikli_opens_the_viewer_under_all_its_names_and_not_for_other_alam_books()
    {
        $viewer = fn (string $entry) => array_map(
            fn ($v) => [$v['catalog'], $v['volume'], $v['page']],
            array_values(array_filter(array_map(fn ($s) => $s['viewer'] ?? null, BibliographyLinks::segments($entry))))
        );

        $this->assertSame([['zirikli', 6, 80], ['zirikli', 2, 103], ['zirikli', 4, 30], ['zirikli', 7, 22]],
            $viewer('الاعلام زرکلی 80/6؛ زرکلی 103/2؛ الأعلام 30/4؛ اعلام زرکلی 22/7'));
        $this->assertSame([['zirikli', 1, 193], ['zirikli', 8, 195], ['zirikli', 3, 321], ['zirikli', 5, 24]],
            $viewer('زرکلی، الاعلام 193/1؛ زركلى اعلام 195/8؛ الاعلام، زرکلی: 321/3؛ الاعلام (زرکلی) 24/5'));
        $this->assertSame([['zirikli', 6, 21], ['zirikli', 2, 196], ['zirikli', 6, 279], ['zirikli', 1, 94]],
            $viewer('الاعلام للزرکلی 21/6؛ الأعلام، 196/2؛ الاعلام 6: 279؛ الاعلام 94/1-95'));
        $this->assertSame([['zirikli', 3, 273], ['zirikli', 3, 274], ['zirikli', 1, 240]],
            $viewer('الاعلام 273/3 و 274؛ الاعلام، ج1، ص 240'));

        // «اعلام» alone is another book numbered past page 1,000; titles that contain the word are other books
        $this->assertSame([], $viewer('اعلام 1884/3؛ اعلام 64/1؛ اعلام 1: 410'));
        $this->assertSame([], $viewer('اعلام الشیعة 120/2؛ طبقات اعلام الشیعه 45/1؛ قاموس الاعلام 30/4؛ سیر اعلام النبلاء 22/7'));
        $this->assertSame([], $viewer('اعلام المؤلفين الزيدية ص 75؛ الاعلام فیما اتفقت علیه الامامیة 2/3'));
        // the second edition's volumes 9-10, pages past the volume
        $this->assertSame([], $viewer('زرکلی الاعلام 172/9؛ اعلام زرکلی 9: 162؛ زرکلی 857/3؛ اعلام زرکلی 373/4'));
    }

    public function test_citations_without_the_page_volume_form()
    {
        $viewer = fn (string $entry) => array_map(
            fn ($v) => [$v['catalog'], $v['volume'], $v['page']],
            array_values(array_filter(array_map(fn ($s) => $s['viewer'] ?? null, BibliographyLinks::segments($entry))))
        );

        // «ج N، ص M» in any source, and a bare «و» page after it
        $this->assertSame([['kashf', 1, 185], ['idah', 2, 669], ['zirikli', 6, 41], ['hadiyya', 1, 244]],
            $viewer('کشف الظنون ج 1، ص 185؛ ایضاح المکنون: ج2ص669، الأعلام للزرکلی: ج6ص41؛ هدیة العارفین ج 1-ستون 244'));
        $this->assertSame([['kashf', 1, 195], ['kashf', 1, 196]], $viewer('کشف الظنون ج 1-195 و 196'));
        $this->assertSame([['https://lib.eshia.ir/71602/3/402']], array_map(fn ($l) => [$l[1]], $this->links('الذریعة ج 3، ص 402')));

        // Kashf counts its columns on across both volumes, so a bare column tells its volume
        $this->assertSame([['kashf', 2, 1266]], $viewer('کشف الظنون 1266'));
        $this->assertSame([['kashf', 1, 135], ['kashf', 2, 1855], ['kashf', 2, 1857]],
            $viewer('کشف الظنون (چاپ استانبول) 135؛ کشف الظنون: 1855 و 1857'));
        $this->assertSame([], $viewer('کشف الظنون (100.1 چاپ مصر)'));
        $this->assertSame([], $viewer('ايضاح المكنون: 324'));       // columns restart in each volume of Idah

        // «volume-column» and «volume: column» after the name of a column book
        $this->assertSame([['kashf', 1, 93], ['hadiyya', 2, 268]], $viewer('کشف الظنون 1-93؛ هدیة العارفین 2- 268'));
        $this->assertSame([['kashf', 1, 127]], $viewer('کشف الظنون (چاپ استانبول) 1: 127'));
        $this->assertSame([], $this->links('الذریعة 13-15'));
        $this->assertSame([['15/19', 'https://lib.eshia.ir/71602/19/15']], $this->links('الذریعة 13-15/19'));

        // the Beirut reprint numbers Idah 3-4 and Hadiyya 5-6
        $this->assertSame([['idah', 1, 417], ['hadiyya', 1, 343], ['hadiyya', 2, 369]],
            $viewer('ذیل کشف الظنون 417/3؛ هدية العارفين 343/5؛ هدیة العارفین 369/6'));
        $this->assertSame([], $viewer('هدية العارفين 554/4'));
        $this->assertSame([['hadiyya', 2, 6]], $viewer('هدیة العارفین 2/6')); // own volume first

        // a bare number after «و» belongs to the citation before it, never to a source named earlier
        $this->assertSame([], $viewer('کشف الظنون 72: 2 و 273'));
        $this->assertSame([['kashf', 1, 94]], $viewer('کشف الظنون 1: 94 و 2'));
        $this->assertSame([['kashf', 1, 741], ['kashf', 1, 484]], $viewer('کشف الظنون 741/1 و 1-484'));
        $this->assertCount(1, $this->links('الذریعه 116/13 و 117: نشانی 7'));
        $this->assertSame([['kashf', 1, 557]], $viewer('کشف الظنون ص 557'));
    }

    public function test_viewer_pages_lists_each_showable_page_once()
    {
        $this->assertSame(
            [
                ['catalog' => 'dharia', 'catalogName' => 'الذریعة', 'volume' => 3, 'page' => 402],
                ['catalog' => 'dharia', 'catalogName' => 'الذریعة', 'volume' => 5, 'page' => 10],
            ],
            BibliographyLinks::viewerPages(['الذریعة 402/3 و 98/9؛ ریحانة الادب 456/2', 'الذریعة 402/3، 10/5'])
        );
    }

    public function test_the_note_of_a_line_is_what_it_says_besides_its_citations()
    {
        $this->assertSame('', BibliographyLinks::note('الذریعة 326/15 و 297/23'));
        $this->assertSame('', BibliographyLinks::note('مشار، فارسی 299/1'));
        $this->assertSame('با انتساب به قوام الدین یوسف فرزند حسن', BibliographyLinks::note('فهرستواره منزوی 663/6 با انتساب به قوام الدین یوسف فرزند حسن'));
        // a number or a printing is not a note to move; nor is a line without a citation
        $this->assertNull(BibliographyLinks::note('دنتا 1102/1 (8 نسخه)، الذریعة 2/1'));
        $this->assertNull(BibliographyLinks::note('الذریعة 403/3 (چاپ نجف)'));
        $this->assertNull(BibliographyLinks::note('در دنتا به جهت تفاوت بسیار در ثبت اثر'));
    }

    public function test_a_pairs_by_fit_source_reads_a_pair_after_its_name_in_the_one_order_that_fits()
    {
        $cites = fn (string $entry) => array_map(fn ($c) => [$c['volume'], $c['page']],
            array_values(array_filter(BibliographyLinks::citations($entry), fn ($c) => $c['source'] === 'dharia')));

        // without the rule, a colon after al-Dhari'a's name is not read (step 14.101)
        $this->assertSame([], $cites('الذریعه 15: 276'));

        config(['bibliography.sources.dharia.pairs_by_fit' => true]);
        \App\Sources\CitationForms::forget();
        try {
            // volume first, or page first: the one order whose volume al-Dhari'a has, within its pages
            $this->assertSame([[15, 276]], $cites('الذریعه 15: 276'));
            $this->assertSame([[4, 387]], $cites('الذریعه 387: 4'));
            $this->assertSame([[3, 300]], $cites('الذریعة ج 300: 3'), '«ج» tells no order: Fankha writes «ج 24: 7» for volume 7');
            $this->assertSame([], $cites('الذریعه ج 24: 7'));
            $this->assertSame([[21, 352]], $cites('الذریعة 352-21'));
            $this->assertSame([[5, 300]], $cites('الذریعه: 300: 5'));
            // both orders fit, or neither: not read
            $this->assertSame([], $cites('الذریعه 11: 9'));
            $this->assertSame([], $cites('الذریعة 13-15'));
            $this->assertSame([], $cites('الذریعه 2: 600'), 'volume 2 has 519 pages');
            $this->assertSame([[16, 16]], $cites('الذریعه 16: 16'));
            // a pair right after a linked one, joined by «و» or «،», is the same book's
            $this->assertSame([[18, 311], [6, 60]], $cites('الذریعه 18: 311 و 6: 60'));
            $this->assertSame([[3, 432], [13, 368], [2, 57]], $cites('الذریعة 3-432، 13-368، 2-57'));
            $this->assertSame([[3, 432]], $cites('الذریعة 3-432، 10-368، 2-57'), 'volume 10 has 261 pages, and what follows it is unread');
            $this->assertSame([[24, 437], [24, 337]], $cites('الذریعه 437/24 و 337: 24، کشف الظنون 1994/2'));
            // Fankha's «page/volume» is read as before
            $this->assertSame([[25, 90], [8, 107]], $cites('الذریعة 90/25 و 107/8'));
            // another source after it does not take the pair
            $this->assertSame([], $cites('ریحانة الادب 1: 210'));
        } finally {
            config(['bibliography.sources.dharia.pairs_by_fit' => null]);
            \App\Sources\CitationForms::forget();
        }
    }

    public function test_a_volume_before_sad_sad_is_read()
    {
        $cites = fn (string $entry) => array_map(fn ($c) => [$c['source'], $c['volume'], $c['page']], BibliographyLinks::citations($entry));

        // «صص» (pages) after «ج» as «ص» is (step 14.101)
        $this->assertSame([['mushar-fa', 1, 1235]], $cites('مشار فارسی ج1، صص 1235'));
        $this->assertSame([['mushar-fa', 2, 1513]], $cites('مشار فارسی، ج 2، صص 1513-1514'));
    }

    public function test_a_volume_and_page_after_a_name_in_a_page_text()
    {
        $cites = fn (string $text, string $citing) => array_map(fn ($s) => [$s['text'], $s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_values(array_filter(BibliographyLinks::inProse($text, $citing), fn ($s) => isset($s['cite']))));

        // step 14.103: «ج N ص N» after the name, and another after «و»; the name in parentheses
        $this->assertSame([['ج 1 ص 286', 'rayhana', 1, 286], ['ج 3 ص 467', 'dharia', 3, 467], ['ج 4 ص 52', 'dharia', 4, 52]],
            $cites('(ریحانة الادب ج 1 ص 286، اعیان الشیعة ج 2، الذریعة ج 3 ص 467 و ج 4 ص 52)', 'mushar-authors'));
        $this->assertSame([['ج 9 ص 258', 'dharia', 9, 258]], $cites('ذكرناه في (الذريعة) ج 9 ص 258.', 'tabaqat'));
        $this->assertSame([['ج 1، صص 592', 'mushar-ar', 1, 592]], $cites('مشار عربی ج 1، صص 592', 'fankha'));
        // as before: «791/9», ibid, and «ج» with no page is no citation
        $this->assertSame([['791/9', 'dharia', 9, 791], ['453/3', 'dharia', 3, 453]], $cites('ذریعه (3) 791/9 و همان‌جا 453/3', 'monzavi'));
        $this->assertSame([], $cites('کشف الظنون ج 1', 'ayan'));
        // step 14.125: the pairs joined to a linked one by «و» or «،» are the same book's, as in a bibliography line
        $this->assertSame([['105/19', 'dharia', 19, 105], ['183/17', 'dharia', 17, 183], ['967/9', 'dharia', 9, 967]],
            array_values(array_filter($cites('[فهرست مشترک پاکستان 39/5 و 14/14؛ الذریعة 105/19 و 183/17 و 967/9؛ فرهنگ سخنوران 513]', 'fankha'), fn ($c) => $c[1] === 'dharia')));
        $this->assertSame([['90/25', 'dharia', 25, 90], ['107/8', 'dharia', 8, 107]], $cites('(ذریعه 90/25، 107/8)', 'monzavi'));
        // a name after «و» is no pair of the book before it
        $this->assertSame([['69/13', 'dharia', 13, 69]], $cites('الذریعة 69/13 و مشترک 46/7', 'monzavi'));
    }

    public function test_a_dash_pair_after_a_name_in_a_page_text()
    {
        $cites = fn (string $text) => array_map(fn ($s) => [$s['text'], $s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_values(array_filter(BibliographyLinks::inProse($text, 'masjid-azam-ostadi'), fn ($s) => isset($s['cite']))));

        config(['bibliography.sources.dharia.pairs_by_fit' => true]);
        \App\Sources\CitationForms::forget();
        try {
            // step 14.502: the Masjid-e A'zam catalogue's «ذریعه 6-240», volume and page, read as in a bibliography line
            $this->assertSame([['6-240', 'dharia', 6, 240], ['302', 'mushar-ar', 1, 302]],
                $cites('[ذریعه 6-240، مرعشی 3-2، مجلس 25-318، مشار عربی: 302].'));
            $this->assertSame([['3-404', 'dharia', 3, 404], ['23-200', 'dharia', 23, 200]], $cites('[الذریعه 3-404]. [الذریعه 23-200، آستان قدس 14-584]'));
            // the pairs after it, joined by «،»; a pair whose orders both fit is not read
            $this->assertSame([['3-432', 'dharia', 3, 432], ['13-368', 'dharia', 13, 368]], $cites('الذریعة 3-432، 13-368'));
            $this->assertSame([], $cites('ذریعه 6-20'));
            // «page/volume» and a dash after it, as before
            $this->assertSame([['240/6', 'dharia', 6, 240]], $cites('ذریعه 240/6-241'));
            // a range of columns: the first one's
            $this->assertSame([['624-625', 'mushar-ar', 1, 624]], $cites('مشار عربی 624-625'));
            $this->assertSame([['871-96', 'mushar-ar', 1, 871]], $cites('مشار عربی 871-96'), 'a range written short');
            $this->assertSame([], BibliographyLinks::citations('مشار عربی 871-96'), 'as before in a bibliography line');
        } finally {
            config(['bibliography.sources.dharia.pairs_by_fit' => null]);
            \App\Sources\CitationForms::forget();
        }
    }
    public function test_a_volume_first_source_reads_a_slash_pair_volume_first()
    {
        $cites = fn (string $text) => array_map(fn ($s) => [$s['text'], $s['cite']['volume'], $s['cite']['page']],
            array_values(array_filter(BibliographyLinks::inProse($text, 'masjid-azam-ostadi'), fn ($s) => isset($s['cite']) && $s['cite']['source'] === 'test-marashi')));
        $marashi = ['pattern' => 'مرعشی', 'label' => 'فهرست مرعشی', 'volumes' => 38, 'pairs_after_name' => true, 'plain' => ['first_pages' => [], 'last_pages' => []]];

        config(['bibliography.sources.test-marashi' => $marashi]);
        \App\Sources\CitationForms::forget();
        try {
            // Fankha's «page/volume»: «1/ 21» is volume 21
            $this->assertSame([['1/ 21', 21, 1], ['3-2', 3, 2]], $cites('[مرعشی 1/ 21، مرعشی 3-2]'));
            // step 14.504: the Masjid-e A'zam catalogue writes the volume first, with a dash or a slash
            config(['bibliography.sources.test-marashi.volume_first' => true]);
            \App\Sources\CitationForms::forget();
            $this->assertSame([['1/ 21', 1, 21], ['16/ 275', 16, 275], ['3-2', 3, 2]], $cites('[مرعشی 1/ 21، مرعشی 16/ 275، مرعشی 3-2]'));
            $this->assertSame([], $cites('مرعشی 275/16'), 'no volume 275');
        } finally {
            config(['bibliography.sources.test-marashi' => null]);
            \App\Sources\CitationForms::forget();
        }
    }

    public function test_monzavi_nuskhe_opens_the_page_viewer_by_the_page_whatever_volume_fankha_names()
    {
        $cites = fn (string $entry) => array_map(fn ($c) => [$c['source'], $c['volume'], $c['page']], BibliographyLinks::citations($entry));

        // the pages run on across the six volumes: Fankha's volume is kept where it holds the page, and else the page tells it
        $this->assertSame([['monzavi-nuskhe', 3, 1902]], $cites('نسخه‌های منزوی 1902/3'));
        $this->assertSame([['monzavi-nuskhe', 4, 3298]], $cites('نسخه‌های منزوی 3298/2'));
        $this->assertSame([['monzavi-nuskhe', 6, 4369]], $cites('نسخه‌های منزوی 4369'));
        $this->assertSame([['monzavi-nuskhe', 1, 1]], $cites('نسخه‌های منزوی 1'));
        $this->assertSame([['monzavi-nuskhe', 6, 4090], ['monzavi-nuskhe', 6, 4215]], $cites('نسخه‌های منزوی 4090/6 و 4215'));
        // its other names and forms
        $this->assertSame([['monzavi-nuskhe', 2, 1287]], $cites('نسخه‌های فارسی منزوی 1287/2'));
        $this->assertSame([['monzavi-nuskhe', 1, 461]], $cites('نسخه‌های خطی فارسی، منزوی 461/1'));
        $this->assertSame([['monzavi-nuskhe', 2, 767]], $cites('نسخه های منزوی 767/2: نشانی 25 نسخه'));
        $this->assertSame([['monzavi-nuskhe', 2, 1111]], $cites('نسخه‌هایمنزوی 1111/2'));
        $this->assertSame([['monzavi-nuskhe', 2, 1697]], $cites('نسخه‌های منزوی ص 1697'));
        $this->assertSame([['monzavi-nuskhe', 6, 4305]], $cites('نسخه‌های منزوی ج 4305/6'));
        $this->assertSame([['monzavi-nuskhe', 2, 1191]], $cites('نسخه‌های منزوی 2: 1191'));
        // a page past the last volume, the pages between two volumes, and his other books are not linked
        $this->assertSame([], $cites('نسخه‌های منزوی 6201/1'));
        $this->assertSame([], $cites('نسخه‌های منزوی 1843'));
        $this->assertSame([], $cites('نسخه‌های منزوی موزه ملی پاکستان 388-390'));
        $this->assertSame([], $cites('گنج بخش منزوی 1531'));
        $this->assertSame([], $cites('گنج بخش، منزوی 2257/3'));
        $this->assertSame([], $cites('فرهنگ نامه‌ها از علی نقی منزوی 238'));
        $this->assertSame([], $cites('مقالات منزوی 3630'));
        // «منزوی» alone and «فهرست منزوی» are this book (backlog item 123)
        $this->assertSame([['monzavi-nuskhe', 3, 1902]], $cites('منزوی 1902/3'));
        $this->assertSame([['monzavi-nuskhe', 3, 2587]], $cites('منزوی 2587'));
        $this->assertSame([['monzavi-nuskhe', 2, 1047]], $cites('فهرست منزوی 1047/2'));
        $this->assertSame([['monzavi-nuskhe', 6, 4168]], $cites('فهرست فارسی منزوی 4168/6، مکتبة امیرالمؤمنین'));
        $this->assertSame([['monzavi-nuskhe', 6, 4090], ['monzavi-nuskhe', 6, 4215]], $cites('منزوی 4090/6 و 4215'));
        $this->assertSame([['monzavi-nuskhe', 1, 551]], $cites('دنتا 187/6، منزوی 551/1'));
        // the فهرستواره is still its own book, also when a comma parts its name from «منزوی»
        $this->assertSame([['monzavi', 5, 3366]], $cites('فهرستواره منزوی 3366/5'));
        $this->assertSame([['monzavi', 2, 1176]], $cites('فهرستواره، منزوی 1176/2'));
        $this->assertSame([], array_filter($cites('فهرستواره فارسی، منزوی 2767/4'), fn ($c) => $c[0] === 'monzavi-nuskhe'));

        $html = (string) BibliographyLinks::html('نسخه‌های منزوی 3298/2');
        $this->assertStringContainsString('title="دیدن برگۀ فهرست نسخه‌های خطی فارسی، ج ۴، ص ۳۲۹۸"', $html);
        $this->assertStringContainsString('&quot;catalog&quot;:&quot;monzavi-nuskhe&quot;', $html);
    }

    public function test_a_source_name_is_read_after_a_waw_written_on_it()
    {
        // step 14.524: «ومعجم المؤلّفين ٨ / ٢٩٦»، «والذریعة»; not a name inside a word that only ends with it
        $cites = fn (string $text) => array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_values(array_filter(BibliographyLinks::inProse($text, 'fankha'), fn ($s) => isset($s['cite']))));

        $this->assertSame([['dharia', 19, 105], ['kashf', 1, 93]], $cites('والذریعة 105/19 وکشف الظنون 1-93'));
        $this->assertSame([], $cites('بالذریعة 105/19'));
        $this->assertSame([], $cites('قالوالذریعة 105/19'));
    }

    public function test_monzavi_nuskhe_in_fankhas_page_text()
    {
        $cites = fn (string $text) => array_map(fn ($s) => [$s['text'], $s['cite']['source'], $s['cite']['volume'], $s['cite']['page']],
            array_values(array_filter(BibliographyLinks::inProse($text, 'fankha'), fn ($s) => isset($s['cite']))));

        // Fankha vol. 1 p. 94: the books the site lacks around it stay plain (Mushtarak Pakistan vol. 5 has page images since step 14.565)
        $this->assertSame([['39/5', 'mushtarak-pakistan', 5, 39], ['1902/3', 'monzavi-nuskhe', 3, 1902]],
            $cites('[فهرست مشترک پاکستان 39/5 و 14/14؛ نسخه‌های فارسی منزوی 1902/3؛ فرهنگ سخنوران 513]'));
        // a bare page after «و» that ends the citation is in the volume before it, as in a bibliography line; a count is not
        $this->assertSame([['4090/6', 'monzavi-nuskhe', 6, 4090], ['4215', 'monzavi-nuskhe', 6, 4215]], $cites('(نسخه‌های منزوی 4090/6 و 4215)'));
        $this->assertSame([['105/19', 'dharia', 19, 105], ['183', 'dharia', 19, 183], ['967/9', 'dharia', 9, 967]],
            $cites('[الذریعة 105/19 و 183 و 967/9؛ فرهنگ سخنوران 513]'));
        $this->assertSame([['69/13', 'dharia', 13, 69]], $cites('الذریعة 69/13 و 5 نسخه دیگر'));
        $this->assertSame([['69/13', 'dharia', 13, 69]], $cites('الذریعة 69/13 و 1350 ق'));
        $this->assertSame([['4369', 'monzavi-nuskhe', 6, 4369]], $cites('[نسخه‌های منزوی 4369]'));
        // «منزوی» alone after a mark, but not after a word that says whose book it is
        $this->assertSame([['1902/3', 'monzavi-nuskhe', 3, 1902]], $cites('[فرهنگ سخنوران 513؛ منزوی 1902/3]'));
        $this->assertSame([], $cites('[گنج بخش، منزوی 2257/3؛ علی نقی منزوی 238؛ گنج بخش منزوی 1531]'));
    }

    public function test_tabaqat_cited_by_century_opens_the_page_of_the_centurys_volume()
    {
        $pages = fn (string $entry) => array_map(fn ($s) => [$s['text'], $s['viewer']['volume'], $s['viewer']['page']],
            array_values(array_filter(BibliographyLinks::segments($entry), fn ($s) => ($s['viewer']['catalog'] ?? null) === 'tabaqat')));

        // a century in one volume: the page is the old printing's, which this one keeps
        $this->assertSame([['8', 7, 8], ['9', 7, 9], ['245', 7, 245], ['246', 7, 246]], $pages('طبقات اعلام الشیعه، قرن 10، ص 8 و 9 و 245 و 246'));
        $this->assertSame([['۱۱۹', 8, 119], ['۱۲۰', 8, 120], ['۵۷۱', 8, 571], ['۵۷۲', 8, 572]], $pages('طبقات اعلام الشیعه، قرن ۱۱، ص ۱۱۹ و ۱۲۰ و ۵۷۱ و ۵۷۲'));
        $this->assertSame([['575', 9, 575]], $pages('طبقات أعلام الشيعة قرن 12 ص 575'));
        $this->assertSame([['645', 9, 645]], $pages('طبقات اعلام الشيعة (قرن 12ق): 645'));
        $this->assertSame([['792', 9, 792]], $pages('طبقات اعلام الشیعه (قرن 12)، ص 792'));
        // a range opens at its first page; the century is not a page («12: 739» is not a pair)
        $this->assertSame([['739', 9, 739]], $pages('طبقات اعلام الشیعة قرن 12: 739-741'));
        // the century by its part's name
        $this->assertSame([['185', 9, 185]], $pages('طبقات اعلام الشيعة، الكواكب المنتشرة في القرن الثاني بعد العشرة: 185-186'));
        $this->assertSame([['102', 7, 102]], $pages('احیاء الداثر 102'));

        // a century in several volumes: the part's volume, or the one volume that holds the page
        $this->assertSame([['245/1', 13, 245]], $pages('نقباء البشر 245/1'));
        $this->assertSame([['ج 1، ص 36', 13, 36]], $pages('طبقات اعلام الشیعه (قرن 14)، ج 1، ص 36'));
        $this->assertSame([['666', 11, 666]], $pages('طبقات اعلام الشیعه (ق.13: ص.666)'));
        $this->assertSame([['1000/3', 15, 1000]], $pages('نقباء البشر 1000/3'));
        $this->assertSame([['1000', 15, 1000]], $pages('طبقات اعلام الشیعه قرن 14، ص 1000'));
        $this->assertSame([['638/3', 12, 638], ['493/2', 11, 493]], $pages('الکرام البررة 638/3؛ اعلام الشیعه (الکرام البرره): 493/2'));
        // «part: page», and a pair in the other order where only that one fits
        $this->assertSame([['1: 349', 13, 349]], $pages('نقباء البشر 1: 349'));
        $this->assertSame([['4/ 1624', 16, 1624]], $pages('نقباء البشر 4/ 1624-1626'));
        $this->assertSame([['143', 5, 143]], $pages('طبقات اعلام الشیعة، قرن 8ق، صفحه 143'));
        $this->assertSame([['739', 9, 739]], $pages('طبقات اعلام الشیعة قرن (12): 739'));
        // two volumes hold the page and no part tells which
        $this->assertSame([], $pages('طبقات اعلام الشیعه قرن 14، ص 389'));

        // no century, a part the century does not have, a page past the volume: left plain
        $this->assertSame([], $pages('طبقات اعلام الشیعه 169/6، کشف الظنون 616/1'));
        $this->assertSame([], $pages('طبقات أعلام الشيعة (قرن 11 هـ): 223/3'));
        $this->assertSame([], $pages('طبقات اعلام الشیعه قرن 10، ص 900'));
        $this->assertSame([], $pages('طبقات اعیان الشیعه قرن 10، ص 8'));

        // the citations around it read as before, and the line is still not a citation of a place in source_entries
        $this->assertSame([['90/25', 'https://lib.eshia.ir/71602/25/90'], ['8', '#'], ['369/4', 'https://lib.eshia.ir/10984/4/369']],
            $this->links('الذریعة 90/25؛ طبقات اعلام الشیعه، قرن 10، ص 8؛ ریحانة الادب 369/4'));
        $this->assertSame([['source' => 'dharia', 'volume' => 25, 'page' => 90]], BibliographyLinks::citations('الذریعة 90/25؛ طبقات اعلام الشیعه، قرن 10، ص 8'));
        $this->assertSame(
            [['text' => 'طبقات اعلام الشیعه 169/6؛ دنتا 5/2']],
            BibliographyLinks::segments('طبقات اعلام الشیعه 169/6؛ دنتا 5/2')
        );
        $this->assertStringContainsString('title="دیدن برگۀ طبقات أعلام الشیعة، ج ۷، ص ۸"', (string) BibliographyLinks::html('طبقات اعلام الشیعه، قرن 10، ص 8'));

        // not in the page texts of the sources, whose citations are read by their own forms
        $this->assertSame([], array_filter(BibliographyLinks::inProse('(طبقات اعلام الشیعه قرن 10 ص 8)', 'fankha'), fn ($s) => isset($s['url'])));
    }

    public function test_sources_given_page_images_in_step_14_519_open_the_viewer_at_the_cited_page()
    {
        $viewer = fn (string $entry) => array_values(array_map(fn ($s) => [$s['viewer']['catalog'], $s['viewer']['volume'], $s['viewer']['page']],
            array_filter(BibliographyLinks::segments($entry), fn ($s) => isset($s['viewer']))));

        // a book of one volume with page images only: the bare page is its page
        $this->assertSame([['hilli', 1, 191]], $viewer('مكتبة العلامة الحلى ص 191'));
        $this->assertSame([], $viewer('مکتبة العلامة الحلی 400'), 'past its last page');
        // Rieu numbers its pages on through three volumes; a page Fankha gives the wrong volume is placed by the page
        $this->assertSame([['rieu', 2, 436]], $viewer('ریو 436/2-440'));
        $this->assertSame([['rieu', 2, 713]], $viewer('ریو 713/1'));
        // Mu'jam al-Tarikh: page 1608 ends volume 2 and begins volume 3
        $this->assertSame([['mujam-tarikh', 3, 1679]], $viewer('معجم التاریخ التراث الاسلامی ج3، ص 1679'));
        // a page the scan lacks keeps no viewer link
        $this->assertSame([], $viewer('برگل 600/2'));
        $this->assertSame([['bregel', 2, 733]], $viewer('برگل 733/2'));
        // step 14.529: DENA, its vol. 5 lacking pp. 1137-1192; Storey's vol. 1, which lacks pp. 59, 60 and 236 since
        // step 14.549 (Section II fascicles 1 and 2) and has nothing past p. 780
        $this->assertSame([['dena', 2, 1097]], $viewer('دنا 1097/2'));
        $this->assertSame([], $viewer('دنا 1150/5'));
        $this->assertSame([['dena', 5, 1200]], $viewer('دنا 1200/5'));
        $this->assertSame([['storey', 1, 200]], $viewer('استوری 200/1'));
        $this->assertSame([], $viewer('استوری 236/1'));
        $this->assertSame([['storey', 1, 454]], $viewer('استوری 454/1'));
        $this->assertSame([], $viewer('استوری 806/1'));
        // step 14.565: Mushtarak Pakistan vol. 5, pp. 1-921
        $this->assertSame([['mushtarak-pakistan', 5, 609]], $viewer('مشترک پاکستان 609/5'));
        $this->assertSame([], $viewer('مشترک پاکستان 3466/5'));
        // step 14.572: Kutub al-Mashayikh vol. 1, pp. 2-270; Storey vol. 2 only its Medicine part, pp. 193-347
        $this->assertSame([['shaykhi', 1, 56]], $viewer('فهرست کتب مشایخ 56/1'));
        $this->assertSame([], $viewer('فهرست کتب مشایخ 424/1'));
        $this->assertSame([['storey', 2, 219]], $viewer('استوری 219/2'));
        $this->assertSame([], $viewer('استوری 119/2'));
        $this->assertSame([], $viewer('استوری 359/2'));
        // step 14.681: Aghaz-nameh, page/volume; its vol. 3 scan lacks pp. 726-727 and 750-751, vol. 4 pp. 230-231
        $this->assertSame([['aghaznameh', 1, 55]], $viewer('آغازنامه 55/1'));
        $this->assertSame([['aghaznameh', 2, 184]], $viewer('آغازنامه 184/2'));
        $this->assertSame([], $viewer('آغازنامه 727/3'));
        $this->assertSame([['aghaznameh', 3, 728]], $viewer('آغازنامه 728/3'));
        $this->assertSame([], $viewer('آغازنامه 230/4'));
        $this->assertSame([], $viewer('آغازنامه 300/4'), 'past its last page');
        // «آغاز نامه» with a space is the opening of a letter in Fankha, not this book
        $this->assertSame([], $viewer('آغاز نامه 13 بیت اول'));
        // step 14.823: the index of the Dharia's names, its pages running on through three volumes; not the Dharia itself
        $this->assertSame([['dharia-alam', 1, 196]], $viewer('فهرس اعلام الذریعه 196/1'));
        $this->assertSame([], $viewer('فهرست اعلام الذریعه، 200/3'));
        $this->assertSame([['dharia-alam', 1, 390]], $viewer('فهرست اعلام الذریعه 390/1'));
        $this->assertSame([['dharia-alam', 3, 2427]], $viewer('فهرس أعلام الذریعة 2427/3'));
        $this->assertSame([], $viewer('فهرس اعلام الذریعه 841/1'), 'blank in the scan');
        $this->assertSame([['dharia', 1, 390]], $viewer('الذریعه 390/1'));
        $this->assertSame([['pakistan-rahnama', 1, 132]], $viewer('راهنمای فهرست مشترک پاکستان ص 132'));
        $this->assertSame([['mushtarak-pakistan', 5, 609]], $viewer('مشترک پاکستان 609/5'));
        // Fankha read Fihris al-Turath in two volumes, not the site's one-volume printing
        $this->assertSame([], $viewer('فهرس التراث 298/1-299'));
    }

    public function test_sezgin_citations_open_the_arabic_page_their_german_page_is_on()
    {
        $viewer = fn (string $entry) => array_values(array_map(fn ($s) => [$s['viewer']['catalog'], $s['viewer']['volume'], $s['viewer']['page']],
            array_filter(BibliographyLinks::segments($entry), fn ($s) => isset($s['viewer']))));

        // the German page in the Arabic edition's margin: «كتاب الميزان» of Jabir, German IV 246, Arabic 344
        $this->assertSame([['sezgin', 4, 344]], $viewer('سزگین 246/4'));
        // vol. 4 from 300 on is cited by its Arabic pages (Jabir's lists), as are pages past the German ones (vol. 8)
        $this->assertSame([['sezgin', 4, 311]], $viewer('تاریخ التراث العربی: 4/ 311'));
        $this->assertSame([['sezgin', 8, 430]], $viewer('سزگین 430/8'));
        // vols. 1 and 2 come in parts paged from 1, each a catalog of its own: German I 540 is in part 3, II 229 in part 2
        $this->assertSame([['sezgin-p3', 1, 291]], $viewer('سزگین 540/1'));
        $this->assertSame([['sezgin-p2', 2, 210]], $viewer('سزگین 229/2'));
        // a page the map does not place has no viewer link: a work that is on neither page, a volume not in hand
        $this->assertSame([], $viewer('سزگین 289/2'));
        $this->assertSame([], $viewer('سزگین 1334/2'));
        $this->assertSame([], $viewer('سزگین 44/7'));
        // vol. 3 (medicine, step 14.549): «كتاب الحيوان», German III 350, Arabic 554
        $this->assertSame([['sezgin', 3, 554]], $viewer('سزگین 350/3'));
    }

    public function test_danishnama_citations_open_its_scanned_volumes_and_still_read_the_others()
    {
        // step 14.765: vol. 1 (Central Asia, pp. 1-1042) and vol. 4 part 1 (pp. 1-921) have page images
        $segments = fn (string $entry) => array_values(array_filter(BibliographyLinks::segments($entry), fn ($s) => isset($s['cite'])));
        $viewer = fn (string $entry) => array_map(fn ($s) => isset($s['viewer']) ? [$s['viewer']['catalog'], $s['viewer']['volume'], $s['viewer']['page']] : null, $segments($entry));

        $this->assertSame([['dabf', 1, 55]], $viewer('دانشنامه ادب فارسی آسیای مرکزی 55/1'));
        $this->assertSame([['dabf', 4, 901]], $viewer('دانشنامه ادب فارسی 901/4'));
        $this->assertSame([['dabf', 1, 539]], $viewer('دانشنامه ادب فارسی، ج1، ص539'));
        // a page past the scan, and a volume with no images: read as citations, not linked to an image
        $this->assertSame([null], $viewer('دانشنامه ادب فارسی 1739/4'));
        $this->assertSame(['source' => 'dabf', 'volume' => 4, 'page' => 1739], $segments('دانشنامه ادب فارسی 1739/4')[0]['cite']);
        $this->assertSame([null], $viewer('دانشنامه ادب فارسی 120/2'));
    }

    public function test_history_of_tazkiras_opens_the_images_of_volume_one_and_the_text_of_volume_two()
    {
        // step 14.780: volume 1 (pp. 1-765) has page images; volume 2 has its page texts only
        $segments = fn (string $entry) => array_values(array_filter(BibliographyLinks::segments($entry), fn ($s) => isset($s['cite'])));

        $one = $segments('تاریخ تذکره‌های فارسی 303/1')[0];
        $this->assertSame(['catalog' => 'tazkira', 'catalogName' => 'تاریخ تذکره‌های فارسی', 'volume' => 1, 'page' => 303], $one['viewer']);
        $two = $segments('تاریخ تذکره‌های فارسی 512/2')[0];
        $this->assertArrayNotHasKey('viewer', $two);
        $this->assertStringEndsWith('/sources/tazkira/2/page/512', $two['url']);
        $this->assertSame(['source' => 'tazkira', 'volume' => 2, 'page' => 512], $two['cite']);
        // a page of volume 2 past volume 1's last is still placed, as in the page texts of other sources
        $this->assertSame([2, 800], BibliographyLinks::place('tazkira', 800, 2));
        $this->assertSame([1, 700], BibliographyLinks::place('tazkira', 700, 1));
    }
}
