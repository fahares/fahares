<?php

namespace Tests\Feature;

use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Support\BibliographyLinks;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The text page of a printed page (plan docs/plans/source-page-text.md): /sources/monzavi/6/page/361. Monzavi's
 * fixtures are volume 6 pp. 360-362 from Noor; the al-Dhari'a-like source keeps its text by entry only.
 */
class SourcePageViewTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/monzavi/';

    public function test_a_page_shows_its_text_cut_at_its_entries_with_the_pages_around_it()
    {
        $volume = $this->monzavi();
        $items = SourceItem::where('source_volume_id', $volume->id)->get()->keyBy('item_key');

        $response = $this->get('/fa/sources/monzavi/6/page/361')->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false)
            // the path above the page leads to the sources, the source and its volume
            ->assertSee('<a href="' . route('sources.index') . '" class="hover:text-cinnabar">منابع</a>', false)
            ->assertSee('<a href="' . route('sources.show', 'monzavi') . '#v6" class="hover:text-cinnabar">ج ۶</a>', false)
            ->assertSee('فهرستواره کتاب‌های فارسی، ج ۶، ص ۳۶۱', false)
            // the entry that runs on from p. 360, its label leading to that page; then the three that start here,
            // whose headings link no work yet and so are not links: the entry's own page is only in the head above the sheet
            ->assertSee('href="' . url('/fa/sources/monzavi/6/page/360') . '" class="book-sheet__cont"', false)
            ->assertSee('ادامۀ «تحفة الامیر» از ص ۳۶۰', false)
            ->assertSee('<span class="book-sheet__heading" data-entry-heading>*تحفة الایادی.</span>', false)
            ->assertSee('href="' . $items['361#2']->url() . '" class="text-ink hover:text-cinnabar" data-page-entry', false)
            ->assertDontSee('data-work-link', false)
            ->assertSee('همان سراینده و نویسندۀ پرکاری', false)
            ->assertSee('/sources/monzavi/6/page/360', false)
            ->assertSee('/sources/monzavi/6/page/362', false)
            ->assertDontSee('noor.example', false);
        $this->assertSame(['361#1', '361#2', '361#3'], $this->headings($response->getContent()));
        $this->assertSame(1, substr_count($response->getContent(), 'data-entry-continued'));

        // the page before the first entry is front matter; the volume's first page has no page before it
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 5, 'text' => "مقدمه\nسخن مؤلف"]);
        $this->get('/fa/sources/monzavi/6/page/5')->assertOk()->assertSee('پیش‌گفتار جلد ۶', false)
            ->assertSee('/sources/monzavi/6/page/360', false)->assertDontSee('rel="prev"', false);
        $this->get('/fa/sources/monzavi/6/page/360')->assertOk()->assertSee('/sources/monzavi/6/page/5', false);

        // a blank printed page
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 6, 'text' => '']);
        $this->get('/fa/sources/monzavi/6/page/6')->assertOk()->assertSee('این صفحه در چاپ متنی ندارد', false);
    }

    public function test_the_last_page_of_a_volume_turns_to_the_next_volume()
    {
        $volume = $this->monzavi();
        $seven = SourceVolume::create(['source_id' => $volume->source_id, 'volume_number' => 7, 'facsimile_code' => 'monzavi']);
        DB::table('source_pages')->insert(['source_volume_id' => $seven->id, 'page' => 1, 'text' => 'جلد هفتم']);

        $this->get('/fa/sources/monzavi/6/page/362')->assertOk()->assertSee('/sources/monzavi/7/page/1', false)->assertSee('ج ۷، ص ۱', false);
        $this->get('/fa/sources/monzavi/7/page/1')->assertOk()->assertSee('/sources/monzavi/6/page/362', false);
    }

    public function test_a_missing_page_is_not_found_and_a_page_cited_in_the_volume_before_moves_to_its_own()
    {
        $this->monzavi();

        $this->get('/fa/sources/monzavi/6/page/400')->assertNotFound();
        $this->get('/fa/sources/monzavi/9/page/361')->assertNotFound();
        $this->get('/fa/sources/nothing/1/page/1')->assertNotFound();
        // volumes 1-5 run on: page 3366 is volume 5's (config/bibliography.php)
        $this->get('/fa/sources/monzavi/4/page/3366')->assertRedirect('/fa/sources/monzavi/5/page/3366')->assertStatus(301);
    }

    public function test_a_source_kept_by_entry_gives_its_entries_parts_with_the_page_image()
    {
        $source = Source::create(['code' => 'dharia-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'الذریعة']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3, 'facsimile_code' => 'dharia-test']);
        $item = fn (string $key, int $position, int $from, int $to, string $text, array $breaks = []) => SourceItem::create([
            'source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 3, 'item_key' => $key, 'position' => $position,
            'kind' => SourceItem::KIND_ENTRY, 'entry_number' => (int) $key, 'title' => 'التحفة', 'title_normalized' => 'التحفه', 'page_start' => $from, 'page_end' => $to,
            'text' => $text, 'metadata' => ['page_breaks' => $breaks]]);
        $item('1447', 1, 402, 403, "( 1447 : التحفة ) في الطب وكثير\nمن مجرباته .", [[mb_strlen("( 1447 : التحفة ) في الطب وكثير\n"), 403]]);
        $item('1448', 2, 403, 403, '( 1448 : التحفة ) أرجوزة في المبدأ والمعاد .');

        $response = $this->get('/fa/sources/dharia-test/3/page/403')->assertOk()
            ->assertSee('ادامۀ «التحفة» از ص ۴۰۲', false)
            ->assertSee('من مجرباته', false)
            ->assertSee('أرجوزة في المبدأ والمعاد', false)
            ->assertDontSee('في الطب وكثير', false)
            ->assertSee('دیدن برگه', false)
            ->assertSee('catalogs/dharia-test/v03/p0403.webp', false)
            ->assertSee('/sources/dharia-test/3/page/402', false);
        $this->assertSame(['1448'], $this->headings($response->getContent()));
        // the page after the last entry's is not there
        $this->get('/fa/sources/dharia-test/3/page/404')->assertNotFound();
        // the entry page links its pages' texts
        $this->get('/fa/sources/dharia-test/3/1447')->assertOk()->assertSee('/sources/dharia-test/3/page/403', false);
    }

    public function test_an_entry_whose_number_is_printed_on_its_own_line_is_found_and_its_title_linked()
    {
        // al-Dhari'a's volume 26 from Noor: «[ 972 ]», then the title in parentheses, where the entry reads «( 972 : …»
        $source = Source::create(['code' => 'dharia-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'الذریعة']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 26, 'facsimile_code' => 'dharia-test']);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 194,
            'text' => "هر بعض مطبوعاته.\n\n[ 972 ]\n\n( ترجمه تاريخ عباسه ) أصله لجرجى زيدان و المترجم ميرزا"]);
        $item = SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 26, 'item_key' => '972',
            'position' => 1, 'kind' => SourceItem::KIND_ENTRY, 'entry_number' => 972, 'title' => 'ترجمه تاريخ عباسه', 'title_normalized' => 'ترجمه تاريخ عباسه',
            'page_start' => 194, 'page_end' => 194, 'text' => '( 972 : ترجمه تاريخ عباسه ) أصله لجرجى زيدان و المترجم ميرزا']);

        $response = $this->get('/fa/sources/dharia-test/26/page/194')->assertOk()
            ->assertSee('<span class="book-sheet__heading" data-entry-heading>[ ۹۷۲ ]</span>', false)
            ->assertSee('<span class="book-sheet__heading">( ترجمه تاريخ عباسه )</span> أصله لجرجى زيدان', false);
        $this->assertSame(['972'], $this->headings($response->getContent()));

        // tied to a work, the title in parentheses leads to it, with ⓘ while the tie is a machine's
        $work = Work::create(['primary_title' => 'ترجمه تاريخ عباسه', 'clean_title' => 'ترجمه تاريخ عباسه', 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
            'source_item_id' => $item->id, 'volume_number' => 26, 'page_start' => 194, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_MATCH,
            'status' => SourceEntry::STATUS_UNVERIFIED, 'confidence' => 80]);
        $html = $this->get('/fa/sources/dharia-test/26/page/194')->assertOk()
            ->assertSee('<span class="book-sheet__heading" data-entry-heading>[ ۹۷۲ ]</span>', false)
            ->assertSee('<a href="' . route('works.show', $work) . '" class="book-sheet__heading book-sheet__heading--work" title="ترجمه تاريخ عباسه" data-work-link>( ترجمه تاريخ عباسه )</a>', false)
            ->getContent();
        // ⓘ by the heading and by the work beside the sheet
        $this->assertSame(2, substr_count($html, 'rounded-full text-sky-700'));
    }

    public function test_a_bibliographys_footnotes_are_set_at_the_foot_of_its_page()
    {
        // al-Dhari'a's volume 1 p. 10: the paragraphs closing the page that open with a number marked in the text above
        $source = Source::create(['code' => 'dharia-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'الذریعة']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'dharia-test']);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 10,
            'text' => "( 47 : كتاب الآداب ) للواقدي يكثر النقل عنه في فهرسه ( 1 )\n\n( 1 ) قال ابن النديم في فهرسه\n( 2 ) صوابه (الساقى)."]);
        SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 1, 'item_key' => '47',
            'position' => 1, 'kind' => SourceItem::KIND_ENTRY, 'entry_number' => 47, 'title' => 'كتاب الآداب', 'title_normalized' => 'كتاب الآداب',
            'page_start' => 10, 'page_end' => 10, 'text' => '( 47 : كتاب الآداب ) للواقدي يكثر النقل عنه في فهرسه ( 1 )']);

        $html = $this->get('/fa/sources/dharia-test/1/page/10')->assertOk()->getContent();
        [$body, $notes] = explode('data-footnotes', $html, 2);
        $this->assertStringContainsString('يكثر النقل عنه في فهرسه ( ۱ )', $body);
        $this->assertStringNotContainsString('قال ابن النديم', $body);
        $this->assertStringContainsString("( ۱ ) قال ابن النديم في فهرسه\n( ۲ ) صوابه (الساقى).", $notes);

        // a closing paragraph whose number is marked nowhere above (Monzavi's index heading «1 - نام نگارندگان») stays
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 11, 'text' => "سخن مؤلف\n\n1 - نام نگارندگان"]);
        $this->get('/fa/sources/dharia-test/1/page/11')->assertOk()->assertSee('نام نگارندگان', false)->assertDontSee('data-footnotes', false);
    }

    public function test_a_catalogue_page_links_its_works_headings_and_copies_lines_in_two_columns()
    {
        // Fankha vol. 2 p. 926 in short: two works with the same heading line, and their copies. Saving a record
        // makes Fankha's source and volume (App\Sources\SourceEntrySync), so the pages come after the records.
        $works = [];
        $authors = [];
        foreach (['الاربعون حديثاً (قمی)' => 'قمی، علیقلی بن قره چغای', 'الاربعون حديثاً (یادگار)' => 'محمد جعفر بن میرزا یادگار'] as $title => $name) {
            $authors[] = $author = \App\Models\Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid(), 'is_author' => true]);
            $works[] = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 2, 'page_start' => 926,
                'author_id' => $author->id, 'author_name' => $name]);
        }
        $copies = [
            Manuscript::create(['work_id' => $works[0]->id, 'shelfmark' => '7728', 'volume_number' => 2, 'page_start' => 926]),
            Manuscript::create(['work_id' => $works[1]->id, 'shelfmark' => '13448', 'volume_number' => 2, 'page_start' => 926]),
        ];
        $source = Source::firstOrCreate(['code' => 'fankha'], ['kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'فهرستگان نسخه‌های خطی ایران (فنخا)']);
        $volume = SourceVolume::firstOrCreate(['source_id' => $source->id, 'volume_number' => 2], ['facsimile_code' => 'fankha']);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 926, 'text' => implode("\n", [
            'انجام: و اما الكلمات اللائى فى الادب.',
            '', '● الاربعون حديثاً / حدیث / عربی', 'al-arba‘ūn-a ḥadīṯā', '', 'قمی، علیقلی بن قره چغای، 1020؟ق', '',
            '1. تهران؛ مجلس؛ شماره نسخه: 7728', 'خط: نستعلیق، کاتب = مؤلف',
            '', '● الاربعون حديثاً / حدیث / عربی', 'al-arba‘ūn-a ḥadīṯā', '', 'محمد جعفر بن میرزا یادگار، ق 11 قمری', '',
            'قم؛ مرعشی؛ شماره نسخه: 13448', 'آغاز: الحديث الثانى',
        ])]);
        foreach ($works as $i => $work) {
            $this->entry($source, $volume, $work, ['entry_text' => "● الاربعون حديثاً / حدیث / عربی\nal-arba‘ūn-a ḥadīṯā\n\n" . ['قمی، علیقلی بن قره چغای، 1020؟ق', 'محمد جعفر بن میرزا یادگار، ق 11 قمری'][$i]]);
        }
        $this->entry($source, $volume, $copies[0], ['copy_text' => "1. تهران؛ مجلس؛ شماره نسخه: 7728\nخط: نستعلیق"]);
        $this->entry($source, $volume, $copies[1], ['copy_text' => 'قم؛ مرعشی؛ شماره نسخه: 13448']);

        $html = $this->get('/fa/sources/fankha/2/page/926')->assertOk()
            ->assertSee('book-sheet--columns', false)
            ->assertSee('آثار این صفحه', false)
            ->assertSee('<a href="' . route('manuscripts.show', $copies[0]) . '" class="book-sheet__mark book-sheet__mark--manuscript"', false)
            ->assertSee('data-record-link="manuscript">۱. تهران؛ مجلس؛ شماره نسخه: ۷۷۲۸</a>', false)
            // a transliteration reads left to right, with its own digits
            ->assertSee('<span dir="ltr" class="book-sheet__latin">al-arba‘ūn-a ḥadīṯā</span>', false)
            ->getContent();
        // the heading printed twice links each work in turn
        preg_match_all('/<a href="([^"]+)" class="book-sheet__mark book-sheet__mark--work"/u', $html, $m);
        $this->assertSame([route('works.show', $works[0]), route('works.show', $works[1])], $m[1]);
        $this->assertSame(2, substr_count($html, 'data-record-link="manuscript"'));
        // each work's author line links the author
        $this->assertStringContainsString('<a href="' . route('people.show', $authors[0]) . '" class="book-sheet__mark book-sheet__mark--person" title="قمی، علیقلی بن قره چغای" data-record-link="person">قمی، علیقلی بن قره چغای، ۱۰۲۰؟ق</a>', $html);
        $this->assertStringContainsString(route('people.show', $authors[1]), $html);

        // a one-column source keeps one column
        $this->assertSame(1, (int) config('catalogs.columns.monzavi', 1));
    }

    public function test_a_copys_citation_of_its_librarys_catalogue_links_that_page()
    {
        $work = Work::create(['primary_title' => 'الاربعون حديثاً', 'clean_title' => 'الاربعون حديثاً', 'slug' => 'w-' . uniqid(), 'volume_number' => 2, 'page_start' => 926]);
        $copies = collect(['7728', '13448', '962'])->map(fn ($n) => Manuscript::create(['work_id' => $work->id, 'shelfmark' => $n, 'volume_number' => 2, 'page_start' => 926]));
        $source = Source::firstOrCreate(['code' => 'fankha'], ['kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'فهرستگان نسخه‌های خطی ایران (فنخا)']);
        $volume = SourceVolume::firstOrCreate(['source_id' => $source->id, 'volume_number' => 2], ['facsimile_code' => 'fankha']);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 926, 'text' => implode("\n", [
            '1. تهران؛ مجلس؛ شماره نسخه: 7728', 'خط: نستعلیق، 189گ [ف: 26 - 218]', '',
            '2. قم؛ مرعشی؛ شماره نسخه: 13448 [ف: 34 - 126]', '',
            '3. قم؛ معصومیه؛ شماره نسخه: 962', 'خط: نسخ [ف: 1 - 118]',
        ])]);
        $this->entry($source, $volume, $copies[0], ['copy_text' => "1. تهران؛ مجلس؛ شماره نسخه: 7728\nخط: نستعلیق"]);
        $this->entry($source, $volume, $copies[1], ['copy_text' => '2. قم؛ مرعشی؛ شماره نسخه: 13448 [ف: 34 - 126]']);
        $this->entry($source, $volume, $copies[2], ['copy_text' => '3. قم؛ معصومیه؛ شماره نسخه: 962']);

        // the first library's catalogue has the page's text, the second its image, the third neither
        $catalogue = function (string $title, ?string $facsimile, int $number) {
            $s = Source::create(['code' => 'catalogue-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => $title]);

            return SourceVolume::create(['source_id' => $s->id, 'volume_number' => $number, 'facsimile_code' => $facsimile]);
        };
        $majlis = $catalogue('فهرست مجلس', null, 26);
        DB::table('source_pages')->insert(['source_volume_id' => $majlis->id, 'page' => 218, 'text' => 'الاربعون حديثاً']);
        $marashi = $catalogue('فهرست مرعشی', 'marashi', 34);
        $masumiyya = $catalogue('فهرست معصومیه', null, 1);
        foreach ([[$copies[0], $majlis, 218, '[ف: 26 - 218]'], [$copies[1], $marashi, 126, '[ف: 34 - 126]'], [$copies[2], $masumiyya, 118, '[ف: 1 - 118]']] as [$copy, $v, $page, $cite]) {
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $v->source_id, 'source_volume_id' => $v->id,
                'volume_number' => $v->volume_number, 'page_start' => $page, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION,
                'status' => SourceEntry::STATUS_UNVERIFIED, 'citation_text' => $cite]);
        }

        $html = $this->get('/fa/sources/fankha/2/page/926')->assertOk()->getContent();
        $this->assertStringContainsString('[<a href="' . route('source-pages.show', [$majlis->source->code, 26, 218]) . '" class="book-sheet__cite"', $html);
        $this->assertStringContainsString('data-cite="catalogue">ف: ۲۶ - ۲۱۸</a>]', $html);
        // on the copy's own line the line's link ends before the citation, which opens the page in the viewer
        $this->assertStringContainsString('data-record-link="manuscript">۲. قم؛ مرعشی؛ شماره نسخه: ۱۳۴۴۸</a>', $html);
        $this->assertMatchesRegularExpression('/<a href="#" class="book-sheet__cite"[^>]*open-catalog-viewer[^>]*&quot;marashi&quot;[^>]*>ف: ۳۴ - ۱۲۶<\/a>/u', $html);
        // a catalogue the site has no page of is left as it is printed
        $this->assertStringContainsString('خط: نسخ [ف: ۱ - ۱۱۸]', $html);
        $this->assertSame(2, substr_count($html, 'data-cite="catalogue"'));
        $this->assertSame(3, substr_count($html, 'data-record-link="manuscript"'));
    }

    public function test_a_citation_of_a_catalogue_the_site_has_no_page_of_links_the_copy_of_the_entrys_work()
    {
        // the Masjid-e A'zam catalogue vol. 3 p. 7 in short (step 14.504): one volume, two works, each citing Marashi,
        // Majlis and Astan Quds volume first, which the site has only as their copies' entries
        $habl = Work::create(['primary_title' => 'الحبل المتین', 'clean_title' => 'الحبل المتین', 'slug' => 'w-' . uniqid()]);
        $wajiza = Work::create(['primary_title' => 'الوجیزة', 'clean_title' => 'الوجیزة', 'slug' => 'w-' . uniqid()]);
        $other = Work::create(['primary_title' => 'مشرق الشمسین', 'clean_title' => 'مشرق الشمسین', 'slug' => 'w-' . uniqid()]);
        $copy = fn (Work $w, string $shelfmark) => Manuscript::create(['work_id' => $w->id, 'shelfmark' => $shelfmark]);
        $source = Source::create(['code' => 'masjid-azam-ostadi', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست نسخه‌های خطی کتابخانه مسجد اعظم قم']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 7, 'text' => implode("\n", [
            '( شماره 5 )', '',
            '1 - حبل المتین «برگ 1 - 143» (فقه - عربی)', 'از: شیخ بهاء الدین محمد بن حسین عاملی (1030 ق)',
            '[مرعشی 3-2، مجلس 25/ 318، آستان قدس 14-584، مرعشی 2-3].', '',
            '2 - الوجیزة (144 - 145) (درایه - عربی)', 'از: شیخ بهاء الدین محمد بن حسین عاملی.',
            '[مرعشی 1-39، مجلس 26-39، آستان قدس 14-584].',
            '145 برگ، 21 × 29',
        ])]);
        $local = [$copy($habl, '5'), $copy($wajiza, '5')];
        foreach ([[$local[0], "1 - حبل المتین «برگ 1 - 143» (فقه - عربی)\nاز: شیخ بهاء الدین"], [$local[1], "2 - الوجیزة (144 - 145) (درایه - عربی)\nاز: شیخ بهاء الدین"]] as [$m, $heading]) {
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $m->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'volume_number' => 3, 'page_start' => 7, 'text_page' => 7, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => 'catalogue',
                'status' => SourceEntry::STATUS_VERIFIED, 'entry_text' => $heading, 'copy_text' => "( شماره 5 )\n145 برگ، 21 × 29"]);
        }

        $catalogue = fn (string $code, string $title, int $volumes) => Source::create(['code' => $code, 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => $title, 'volumes_count' => $volumes]);
        $marashi = $catalogue('catalogue-marashi', 'فهرست مرعشی', 38);
        $majlis = $catalogue('catalogue-majlis', 'فهرست مجلس', 52);
        $astan = $catalogue('catalogue-astan', 'فهرست آستان قدس', 30);
        $cited = function (Source $s, int $volume, int $page, Manuscript $m, ?int $last = null) {
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $m->id, 'source_id' => $s->id, 'volume_number' => $volume,
                'page_start' => $page, 'page_end' => $last, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION,
                'status' => SourceEntry::STATUS_UNVERIFIED, 'citation_text' => "[ف: {$volume} - {$page}]"]);

            return $m;
        };
        $hablMarashi = $cited($marashi, 3, 2, $copy($habl, '1200'));
        $hablMajlis = $cited($majlis, 25, 317, $copy($habl, '8030'), 318);
        $cited($marashi, 1, 39, $copy($other, '310'));
        $wajizaMarashi = $cited($marashi, 1, 39, $copy($wajiza, '311'));
        // Majlis 26-39 holds no copy of al-Wajiza; Astan Quds 14-584 holds two of it and one of al-Habl
        $cited($majlis, 26, 39, $copy($other, '4410'));
        $cited($astan, 14, 584, $copy($wajiza, '2001'));
        $cited($astan, 14, 584, $copy($wajiza, '2002'));
        $hablAstan = $cited($astan, 14, 584, $copy($habl, '2003'));
        // a volume registered twice, whole and in part, holds the pages of both (CitationForms::bounds)
        SourceVolume::create(['source_id' => $astan->id, 'volume_number' => 14, 'page_first' => 1, 'pages_count' => 600]);
        SourceVolume::create(['source_id' => $astan->id, 'volume_number' => 14, 'page_first' => 1, 'page_last' => 300]);
        // «مرعشی 2-3» is volume 2, page 3, which holds a copy of al-Habl only under its other reading
        $cited($marashi, 3, 2, $copy($wajiza, '1201'));
        $cited($marashi, 2, 3, $copy($other, '900'));

        // step 14.505: Marashi's volumes 2 and 3 have their images, the others none
        foreach ([2, 3] as $n) {
            SourceVolume::create(['source_id' => $marashi->id, 'volume_number' => $n, 'facsimile_code' => 'marashi', 'page_first' => 2, 'page_last' => 400]);
        }

        foreach ([[$marashi, ['مرعشی']], [$majlis, ['مجلس']], [$astan, ['آستان قدس']]] as [$s, $names]) {
            \App\Models\SourceCitationForm::create(['cited_source_id' => $s->id, 'citing_source_id' => $source->id, 'context' => 'page_text',
                'names' => $names, 'options' => ['volumes' => $s->volumes_count, 'pairs_after_name' => true, 'volume_first' => true]]);
        }
        \App\Sources\CitationForms::forget();

        $html = $this->get('/fa/sources/masjid-azam-ostadi/3/page/7')->assertOk()->getContent();
        $title = fn (Manuscript $m) => 'نسخۀ ' . $m->work->primary_title . '، ش ' . \App\Support\Fa::digits($m->shelfmark);
        $link = fn (Manuscript $m, string $text) => '<a href="' . route('manuscripts.show', $m) . '" class="book-sheet__cite" title="' . $title($m) . '" data-cite="copy">' . $text . '</a>';
        $tag = fn (Manuscript $m) => '<a href="' . route('manuscripts.show', $m) . '" class="book-sheet__copy" title="' . $title($m) . '" data-cite="copy">نسخه</a>';
        $viewer = fn (int $volume, int $page, string $text) => '<a href="#" class="book-sheet__cite" data-cite onclick="event.preventDefault(); window.dispatchEvent(new CustomEvent(\'open-catalog-viewer\', { detail: '
            . e(json_encode(['catalog' => 'marashi', 'catalogName' => 'فهرست مرعشی', 'volume' => $volume, 'page' => $page], JSON_UNESCAPED_UNICODE)) . ' }))">' . $text . '</a>';
        // the first work's citations: a page of a catalogue whose images the site has opens in the viewer, with its copy
        // beside it (step 14.505); a catalogue with none links the copy; a page whose page_start..page_end holds the page
        // counts; a page holding no copy of the work, in the viewer alone. A citation with its tag is kept on one line
        // with the stops after it (step 14.510)
        $this->assertStringContainsString('[مرعشی <span class="book-sheet__glue">' . $viewer(3, 2, '۳-۲') . $tag($hablMarashi) . '،</span> مجلس ' . $link($hablMajlis, '۲۵/ ۳۱۸')
            . '، آستان قدس ' . $link($hablAstan, '۱۴-۵۸۴') . '، مرعشی ' . $viewer(2, 3, '۲-۳') . '].', $html);
        // the second's: Marashi 1-39 holds one copy of al-Wajiza beside another work's (volume 1 has no images); Majlis
        // 26-39 none; Astan Quds two
        $this->assertStringContainsString('[مرعشی ' . $link($wajizaMarashi, '۱-۳۹') . '، مجلس ۲۶-۳۹، آستان قدس ۱۴-۵۸۴].', $html);
        $this->assertSame(4, substr_count($html, 'data-cite="copy"'));
        $this->assertSame(1, substr_count($html, 'class="book-sheet__copy"'));
    }

    public function test_a_source_printed_in_three_columns_is_set_in_three_and_one_in_two_in_two()
    {
        // measured on the page images (backlog item 129): Zirikli's al-A'lam in three, Kahhala in two
        foreach (['zirikli' => 3, 'kahhala' => 2] as $code => $columns) {
            $source = Source::create(['code' => $code, 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 40, 'title' => $code]);
            $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => $code]);
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 5, 'text' => "احمد بن محمد\nمتن نمونه."]);
            $page = $this->get("/fa/sources/{$code}/1/page/5")->assertOk()->assertSee('book-sheet--columns', false);
            $columns === 3 ? $page->assertSee('book-sheet--columns-3', false) : $page->assertDontSee('book-sheet--columns-3', false);
        }
    }

    public function test_the_columns_of_a_page_are_its_volumes_or_page_ranges()
    {
        config(['catalogs.columns.ranged' => ['all' => 2, 1 => [[1, 4, 1], [90, 99, 3]], 2 => 1], 'catalogs.columns.indexed' => [1 => [[90, 99, 2]]]]);
        $expected = ['ranged' => [1 => [4 => 1, 5 => 2, 90 => 3], 2 => [5 => 1], 3 => [5 => 2]], 'indexed' => [1 => [89 => 1, 90 => 2, 99 => 2], 2 => [90 => 1]]];
        foreach ($expected as $code => $volumes) {
            $source = Source::create(['code' => $code, 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 40, 'title' => $code]);
            foreach ($volumes as $number => $pages) {
                $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => $number]);
                foreach ($pages as $page => $columns) {
                    DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => $page, 'text' => 'متن نمونه.']);
                    $this->assertSame($columns, \App\Support\PrintedPage::find($source, $volume, $page)->columns(), "{$code} {$number}/{$page}");
                }
            }
        }
    }

    public function test_the_columns_of_a_book_in_latin_letters_start_on_the_left()
    {
        foreach (['rieu' => 'en', 'ayan' => 'ar'] as $code => $language) {
            $source = Source::create(['code' => $code, 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 40, 'title' => $code, 'language' => $language]);
            $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1]);
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 5, 'text' => 'Foll. 399']);
            $html = $this->get("/fa/sources/{$code}/1/page/5")->assertOk()->assertSee('book-sheet--columns', false)->getContent();
            $this->assertSame($language === 'en' ? 1 : 0, preg_match('/<div class="book-sheet__body"[^>]* dir="ltr"/', $html));
        }
    }

    public function test_every_column_setting_is_a_number_or_ranges_in_order()
    {
        foreach (config('catalogs.columns') as $code => $set) {
            foreach (is_array($set) ? $set : ['all' => $set] as $volume => $value) {
                $this->assertTrue($volume === 'all' ? is_int($value) : is_int($volume), $code);
                $last = 0;
                foreach (is_array($value) ? $value : [] as [$from, $to, $columns]) {
                    $this->assertTrue($from > $last && $to >= $from && in_array($columns, [1, 2, 3], true), "{$code} {$volume}: {$from}");
                    $last = $to;
                }
            }
        }
    }

    public function test_a_heading_shared_by_a_catalogues_copies_links_their_work_once()
    {
        // Masjid-e A'zam: «1- القرآن الکریم» heads the copies «ش 714…» and «ش 1392…»
        $source = Source::create(['code' => 'masjid-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 30, 'title' => 'فهرست نسخه‌های خطی کتابخانه مسجد اعظم قم']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'masjid-test']);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 17,
            'text' => "1- القرآن الکریم\nش 714، نسخ، بی کا، بی تا.\n\nش 1392، نسخ، بی کا، بی تا. قسمتی از سوره بقره است."]);
        $work = Work::create(['primary_title' => 'القرآن الکریم', 'clean_title' => 'القرآن الکریم', 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        foreach (['714', '1392'] as $shelfmark) {
            $copy = Manuscript::create(['work_id' => $work->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 17]);
            $this->entry($source, $volume, $copy, ['entry_text' => '1- القرآن الکریم', 'copy_text' => "ش {$shelfmark}، نسخ، بی کا، بی تا.", 'page_start' => 17, 'text_page' => 17, 'shelfmark_page' => 17]);
        }

        $html = $this->get('/fa/sources/masjid-test/1/page/17')->assertOk()->assertDontSee('book-sheet--columns', false)->getContent();
        $this->assertSame(1, substr_count($html, 'data-record-link="work"'));
        $this->assertSame(2, substr_count($html, 'data-record-link="manuscript"'));
    }

    public function test_a_poem_is_set_as_verses_without_the_blank_lines_around_it()
    {
        // al-Dhari'a vol. 13 p. 4: the Noor reader writes each verse on its own line, its hemistichs apart by a tab
        $html = (string) \App\Support\PrintedPage::text("أولها:\n\nحمدا لربي واجب الوجود\tالعالم القدير و المريد\nإلى قوله:\n\n"
            . "تم الختام ثامن العشرينا\tمن شهر شعبان من السنينا\nتاسعة و مائة و مرة\tمن بعد ألف من سنين الهجرة\nيعني سنة 1209 ه‍.");

        $this->assertSame('أولها:<span class="book-poem" data-poem><span class="book-poem__h">حمدا لربي واجب الوجود</span><span class="book-poem__h">العالم القدير و المريد</span></span>'
            . 'إلى قوله:<span class="book-poem" data-poem><span class="book-poem__h">تم الختام ثامن العشرينا</span><span class="book-poem__h">من شهر شعبان من السنينا</span>'
            . '<span class="book-poem__h">تاسعة و مائة و مرة</span><span class="book-poem__h">من بعد ألف من سنين الهجرة</span></span>يعني سنة ۱۲۰۹ ه‍.', $html);
    }

    public function test_a_catalogue_copys_author_line_links_its_works_one_author_when_it_names_him()
    {
        // the Masjid-e A'zam catalogue vol. 3 p. 9 in short (step 14.507): two works of one author, each «از:» under its
        // heading; then «از: همو», and a work of two authors
        $source = Source::create(['code' => 'masjid-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => 'فهرست مسجد اعظم']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3, 'facsimile_code' => 'masjid-test']);
        $person = fn (string $name) => \App\Models\Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid(), 'is_author' => true]);
        $yazdi = $person('یزدی، محمد کاظم بن عبدالعظیم');
        $majlisi = $person('مجلسی، محمد باقر بن محمد تقی');
        $other = $person('خوانساری، حسین بن محمد');
        $entries = [
            ['الحاشیة علی المکاسب', $yazdi, "1 - الحاشیة علی المکاسب «1 - 188» (فقه - عربی)\nاز: سید محمد کاظم طباطبائی یزدی (1337 ق).\n[ذریعه 6-220]."],
            ['رسالة فی منجزات المریض', $yazdi, "2 - رسالة فی منجزات المریض «191 - 228» (فقه - عربی)\nاز: سید محمد کاظم طباطبائی یزدی (1337 ق).\nچاپ شده است."],
            ['حق الیقین', $majlisi, "1 - حق الیقین «1 - 105» (اعتقادات - فارسی)\nاز: همو."],
            ['قصص الانبیاء', $majlisi, "2 - قصص الانبیاء «106 - 262» (فارسی)\nاز: علامه محمد باقر بن محمد تقی مجلسی (1111 ق)."],
            // step 14.511: Golpaygani's name line under the heading, and Marvi's «از …» in running prose
            ['شرح بیست باب', $person('گنابادی، مظفر بن محمد قاسم'), "شرح بیست باب (هیئت- فارسی)\nگنابادی ، مظفر بن محمد قاسم، - ۱۰۳۱ ق\nبیست باب کتابی است درمعرفت تقویم."],
            ['فرائد الاصول', $person('انصاری، مرتضی بن محمد امین'), "( ش ۲۴۲ و۷۸۰ )\nفرائد الاصول ـ الرسائل\n( اصول فقه ، عربی )\nاز شیخ مرتضی انصاری متوفای ۱۲۸۱ ، حدود صد سال است که از کتب درسی است ."],
            // a description that only mentions a name is no author line
            ['طب', $person('یزدی، محمد کاظم بن عبدالعظیم'), "طب (طب- فارسی)\nچند فصل کوتاه است در فایده علم طب از سید محمد کاظم طباطبائی یزدی."],
        ];
        $works = [];
        foreach ($entries as $i => [$title, $author, $text]) {
            $works[] = $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
                'author_id' => $author->id, 'author_name' => $author->name]);
            $copy = Manuscript::create(['work_id' => $work->id, 'shelfmark' => (string) (145 + $i), 'volume_number' => 1, 'page_start' => 1]);
            $this->entry($source, $volume, $copy, ['entry_text' => $text, 'page_start' => 9, 'text_page' => 9]);
        }
        // the last work has two authors: its line, though it names one, links neither
        DB::table('work_people')->insert(['work_id' => $works[3]->id, 'person_id' => $other->id, 'role' => \App\Models\WorkPerson::AUTHOR, 'position' => 1]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 9, 'text' => implode("\n", array_column($entries, 2))]);

        $html = $this->get('/fa/sources/masjid-test/3/page/9')->assertOk()->getContent();
        // both of Yazdi's lines, each once, the name alone linked (step 14.511)
        $this->assertSame(2, substr_count($html, 'از: <a href="' . route('people.show', $yazdi) . '" class="book-sheet__mark book-sheet__mark--person" title="یزدی، محمد کاظم بن عبدالعظیم" data-record-link="person">سید محمد کاظم طباطبائی یزدی</a> (۱۳۳۷ ق).'));
        $this->assertStringContainsString('data-record-link="person">گنابادی ، مظفر بن محمد قاسم</a>، - ۱۰۳۱ ق', $html);
        $this->assertStringContainsString('از <a href="' . route('people.show', $works[5]->author_id), $html);
        $this->assertStringContainsString('data-record-link="person">شیخ مرتضی انصاری</a> متوفای ۱۲۸۱', $html);
        $this->assertStringNotContainsString(route('people.show', $works[6]->author_id), $html);
        $this->assertStringNotContainsString(route('people.show', $majlisi), $html);
        $this->assertStringNotContainsString(route('people.show', $other), $html);
        $this->assertStringContainsString(route('works.show', $works[0]), $html);
    }

    public function test_the_majlis_catalogues_copy_number_links_the_copy_and_its_treatise_line_the_work()
    {
        // the Majlis catalogue vol. 29 p. 326 in short (step 14.511): «(۸۹۱۷)» is the copy's number, «شماره ثبت» the
        // accession number of the copy before; the second treatise's line is its work's heading
        $source = Source::create(['code' => 'majlis-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => 'فهرست مجلس']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 29, 'facsimile_code' => 'majlis-test']);
        $hilli = \App\Models\Person::create(['name' => 'علامه حلی، حسن بن یوسف', 'normalized_name' => 'علامه حلی، حسن بن یوسف', 'slug' => 'p-' . uniqid(), 'is_author' => true]);
        $work = Work::create(['primary_title' => 'اجازة للسيد مهنا', 'clean_title' => 'اجازة للسيد مهنا', 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
            'author_id' => $hilli->id, 'author_name' => $hilli->name]);
        $copy = Manuscript::create(['work_id' => $work->id, 'shelfmark' => '8917/2', 'volume_number' => 1, 'page_start' => 1]);
        $this->entry($source, $volume, $copy, ['page_start' => 326, 'text_page' => 326,
            'entry_text' => "(۸۹۱۷)\nمجموعه:\nمؤلف: حسن بن یوسف بن مطهر حلی (۶۴۸ـ۷۲۶ق)\n۲. اجازه به مهنا بن سنان عبیدلی مدنی «۶۵ پ ـ ۶۸ پ» (اجازه ـ عربی)"]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 326, 'text' => implode("\n", [
            'جلد: مقوای بنفش.', '[شماره ثبت: ۷۸۸۴۵]', '(۸۹۱۷)', 'مجموعه:', 'مؤلف: حسن بن یوسف بن مطهر حلی (۶۴۸ـ۷۲۶ق)',
            '۱. اجوبة المسائل المهنائیة الاولی «۱ پ ـ ۶۵ ر»', '(فقه ـ عربی)', 'کامل.', '۲. اجازه به مهنا بن سنان عبیدلی مدنی «۶۵ پ ـ ۶۸ پ» (اجازه ـ عربی)',
        ])]);

        $html = $this->get('/fa/sources/majlis-test/29/page/326')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . route('manuscripts.show', $copy) . '" class="book-sheet__mark book-sheet__mark--manuscript" title="اجازة للسيد مهنا، ش ۸۹۱۷/۲" data-record-link="manuscript">(۸۹۱۷)</a>', $html);
        $this->assertStringContainsString('data-record-link="person">حسن بن یوسف بن مطهر حلی</a> (۶۴۸ـ۷۲۶ق)', $html);
        $this->assertStringContainsString('<a href="' . route('works.show', $work) . '" class="book-sheet__mark book-sheet__mark--work"', $html);
        $this->assertStringContainsString('data-record-link="work">۲. اجازه به مهنا', $html);
        $this->assertStringNotContainsString('data-record-link="work">(۸۹۱۷)', $html);
    }

    public function test_an_author_line_under_a_heading_keeps_the_headings_work_for_the_citations_after_it()
    {
        $block = ['text' => "عنوان\nاز: فلان\n[مرعشی 4-342]", 'work' => 1, 'marks' => [
            ['at' => 0, 'length' => 5, 'url' => '/w/2', 'kind' => 'work', 'title' => 'عنوان', 'work' => 2],
            // the same author's line claimed by another work of the page
            ['at' => 6, 'length' => 8, 'url' => '/p/9', 'kind' => 'person', 'title' => 'فلان', 'work' => 3],
        ]];
        $this->assertSame(2, collect(\App\Support\PrintedPage::pieces($block))->last()['work']);
        // a person's line under no heading takes its own work
        $block['marks'] = [$block['marks'][1]];
        $this->assertSame(3, collect(\App\Support\PrintedPage::pieces($block))->last()['work']);
    }

    /**
     * Step 14.613: a treatise's line in Malek's collections is marked to its end, citations and all; the mark stops at
     * the «(» before them, and they are linked as the rest of the text is.
     */
    public function test_a_marked_line_leaves_its_citations_out_of_the_mark()
    {
        $malek = Source::create(['code' => 'malek-marks', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست ملک']);
        $films = Source::create(['code' => 'films-marks', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست فیلمها', 'volumes_count' => 3]);
        SourceVolume::create(['source_id' => $films->id, 'volume_number' => 1, 'facsimile_code' => 'films-img', 'page_first' => 1, 'page_last' => 800]);
        \App\Models\SourceCitationForm::create(['cited_source_id' => $films->id, 'citing_source_id' => $malek->id, 'context' => 'page_text',
            'names' => ['فیلمها'], 'options' => ['volumes' => 3, 'pairs_after_name' => true, 'pairs_by_fit' => true]]);
        \App\Sources\CitationForms::forget();
        BibliographyLinks::forget();
        \App\Support\PrintedPage::citing('malek-marks');
        try {
            $line = '۱ـ لغزالزبدة از شیخ بهائی. ( فیلمها ۶۸۲:۱) .';
            $block = ['text' => "مجموعه\n{$line}\n۲ـ رساله بی ارجاع", 'work' => 1, 'marks' => [
                ['at' => 7, 'length' => mb_strlen($line), 'url' => '/w/7', 'kind' => 'work', 'title' => 'لغز الزبدة', 'work' => 7],
                ['at' => 8 + mb_strlen($line), 'length' => 17, 'url' => '/w/8', 'kind' => 'work', 'title' => 'رساله', 'work' => 8],
            ]];
            $pieces = \App\Support\PrintedPage::pieces($block);
            $this->assertSame(['مجموعه' . "\n", '۱ـ لغزالزبدة از شیخ بهائی. ', '( فیلمها ۶۸۲:۱) .', "\n", '۲ـ رساله بی ارجاع'], array_column($pieces, 'text'));
            $this->assertSame('/w/7', $pieces[1]['url']);
            $this->assertSame(7, $pieces[2]['work']);
            $this->assertArrayNotHasKey('url', $pieces[2]);
            $this->assertStringContainsString('book-sheet__cite', (string) \App\Support\PrintedPage::text($pieces[2]['text'], null, 7));
        } finally {
            \App\Support\PrintedPage::citing(null);
        }
    }

    public function test_al_dharias_author_mark_links_the_works_author_when_it_names_him()
    {
        $source = Source::create(['code' => 'dharia-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'الذریعة']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 13, 'facsimile_code' => 'dharia-test']);
        $sb = fn (string $name) => "\u{E020}SB\u{E021}{$name}\u{E022}";
        $entries = [
            ['5', 'شارحة الصدور', 'منظومة ' . $sb('للعلامة الشيخ حسين بن محمد بن أحمد آل عصفور البحراني') . ' ابن أخي ' . "\u{E020}FB\u{E021}صاحب الحدائق\u{E022}", 'آل عصفور، حسین بن محمد', null],
            // a commentary tied to the work it comments on: the mark names the commentator, not the work's author
            ['6', 'شرح التجريد', 'شرح ' . $sb('لآية الله العلامة الحلي الشيخ أبي منصور الحسن بن يوسف'), 'نصیرالدین طوسی، محمد بن محمد', null],
            // «ل» on the name, and a name the site keeps among his other names
            ['7', 'الحاوي', 'في الطب ' . $sb('لمحمد بن زكريا الرازي'), 'رازی، محمد بن زکریا', null],
            ['8', 'الأسفار', 'في الحكمة ' . $sb('لصدر المتألهين المولى صدر الشيرازي'), 'صدرالدین شیرازی، محمد بن ابراهیم', ['ملاصدرا', 'صدر المتألهین شیرازی']],
        ];
        $people = [];
        $text = '';
        foreach ($entries as $i => [$number, $title, $body, $author, $aliases]) {
            $line = "( {$number} : {$title} ) {$body}";
            $text .= ($text === '' ? '' : "\n\n") . $line;
            $item = SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 13, 'item_key' => $number,
                'position' => $i + 1, 'kind' => SourceItem::KIND_ENTRY, 'entry_number' => (int) $number, 'title' => $title, 'title_normalized' => $title,
                'page_start' => 4, 'page_end' => 4, 'text' => \App\Support\PageMarks::strip($line)]);
            $people[] = $person = \App\Models\Person::create(['name' => $author, 'normalized_name' => $author, 'slug' => 'p-' . uniqid(), 'is_author' => true,
                'aliases' => $aliases]);
            $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
                'author_id' => $person->id, 'author_name' => $author]);
            SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'source_item_id' => $item->id, 'volume_number' => 13, 'page_start' => 4, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_MATCH,
                'status' => SourceEntry::STATUS_VERIFIED]);
        }
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 4, 'text' => $text]);

        $html = $this->get('/fa/sources/dharia-test/13/page/4')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . route('people.show', $people[0]) . '" class="book-sheet__mark book-sheet__mark--person" title="آل عصفور، حسین بن محمد" data-noor="SB" data-record-link="person">للعلامة الشيخ حسين بن محمد بن أحمد آل عصفور البحراني</a>', $html);
        $this->assertStringNotContainsString(route('people.show', $people[1]), $html);
        $this->assertStringContainsString('<span data-noor="SB">لآية الله العلامة الحلي', $html);
        // another person's mark stays a mark
        $this->assertStringContainsString('<span data-noor="FB">صاحب الحدائق</span>', $html);
        $this->assertStringContainsString('title="رازی، محمد بن زکریا" data-noor="SB" data-record-link="person">لمحمد بن زكريا الرازي</a>', $html);
        $this->assertStringContainsString('title="صدرالدین شیرازی، محمد بن ابراهیم" data-noor="SB" data-record-link="person">لصدر المتألهين المولى صدر الشيرازي</a>', $html);
    }

    public function test_noors_marks_set_a_verse_a_hadith_and_latin_and_run_over_lines()
    {
        $text = "قال \u{E020}ayah 18:46\u{E021}(وَ الْبٰاقِيٰاتُ)\u{E022} و \u{E020}latin\u{E021}A. Storey 1927\u{E022} و \u{E020}hadith\u{E021}قال \u{E020}FB\u{E021}النبي ص\u{E022}\nلا\u{E022} تم";
        $html = (string) \App\Support\PrintedPage::text($text);

        $this->assertStringContainsString('<span class="book-ayah" title="سورۀ کهف، آیۀ ۴۶" data-ayah="18:46">(وَ الْبٰاقِيٰاتُ)</span>', $html);
        // a passage in Latin letters keeps its own digits
        $this->assertStringContainsString('<bdi dir="ltr" class="book-latin">A. Storey 1927</bdi>', $html);
        // the hadith runs over the line break: closed at the line's end, opened again on the next
        $this->assertStringContainsString('<span class="book-hadith">قال <span data-noor="FB">النبي ص</span></span>' . "\n" . '<span class="book-hadith">لا</span> تم', $html);
        // whatever reads a page for its words gets them without the marks
        $this->assertSame("قال (وَ الْبٰاقِيٰاتُ) و A. Storey 1927 و قال النبي ص\nلا تم", \App\Support\PageMarks::strip($text));

        // a line with only a mark's opening is blank: it goes before a poem as a blank line would
        $this->assertStringStartsWith('أولها:<span class="book-poem"', (string) \App\Support\PrintedPage::text("أولها:\n\n\u{E020}IB\u{E021}\nحمدا\tالعالم\u{E022}"));
    }

    public function test_an_entry_whose_first_line_has_marks_is_found_and_its_heading_shows_none()
    {
        // al-Dhari'a vol. 9 p. 218: the heading runs on with its paragraph, whose names Noor tags
        $source = Source::create(['code' => 'dharia-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'الذریعة']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 9, 'facsimile_code' => 'dharia-test']);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 218,
            'text' => "( 1333 : ديوان حاجي أردبيلي ) أورد شعره في (\u{E020}WB\u{E021}گلشن\u{E022} - ص 133)."]);
        SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 9, 'item_key' => '1333', 'position' => 1,
            'kind' => SourceItem::KIND_ENTRY, 'entry_number' => 1333, 'title' => 'ديوان حاجي أردبيلي', 'title_normalized' => 'ديوان حاجي اردبيلي',
            'page_start' => 218, 'page_end' => 218, 'text' => '( 1333 : ديوان حاجي أردبيلي ) أورد شعره في (گلشن - ص 133).']);
        // an unnumbered entry under it: its heading alone is the heading too
        DB::table('source_pages')->where('source_volume_id', $volume->id)->update(['text' => DB::raw("CONCAT(text, '\n\n( ديوان محمد مذهب ) له المعمى باسم جليل.')")]);
        SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 9, 'item_key' => '1333.1', 'position' => 2,
            'kind' => SourceItem::KIND_SUB_ENTRY, 'title' => 'ديوان محمد مذهب', 'title_normalized' => 'ديوان محمد مذهب',
            'page_start' => 218, 'page_end' => 218, 'text' => '( ديوان محمد مذهب ) له المعمى باسم جليل.']);

        $html = $this->get('/fa/sources/dharia-test/9/page/218')->assertOk()
            // only the heading is the heading; its paragraph goes on after it
            ->assertSee('<span class="book-sheet__heading" data-entry-heading>( ۱۳۳۳ : ديوان حاجي أردبيلي )</span>', false)
            ->assertSee('<span class="book-sheet__rest"> أورد شعره في (<span data-noor="WB">گلشن</span> - ص ۱۳۳).</span>', false)
            ->assertSee('<span class="book-sheet__heading" data-entry-heading>( ديوان محمد مذهب )</span>', false)
            ->getContent();
        $this->assertSame(['1333', '1333.1'], $this->headings($html));
        $this->assertStringNotContainsString("\u{E020}", $html);
    }

    public function test_a_citation_inside_a_page_text_links_the_cited_page()
    {
        // the words right before the number name the source, not all the text before it
        $cites = array_values(array_filter(BibliographyLinks::inProse('فی [الذريعة 69/13] و (ذریعه 1004/9)؛ کشف الظنون 1/500 و بدون'), fn ($s) => isset($s['cite'])));
        $this->assertSame([['dharia', 13, 69], ['dharia', 9, 1004], ['kashf', 1, 500]], array_map(fn ($s) => [$s['cite']['source'], $s['cite']['volume'], $s['cite']['page']], $cites));

        // Monzavi's «همان‌جا» cites the book cited right before it, while that is one of the site's
        $cites = array_values(array_filter(BibliographyLinks::inProse('ذریعه 280/9، همان‌جا 453/3 «تحفة...»، همان‌جا 138/19؛ مشترک 46/7، همان‌جا 53/10'), fn ($s) => isset($s['cite'])));
        $this->assertSame([['280/9', 9, 280], ['453/3', 3, 453], ['138/19', 19, 138]], array_map(fn ($s) => [$s['text'], $s['cite']['volume'], $s['cite']['page']], $cites));

        // «ذریعه (3) 791/9»: the part of al-Dhari'a's volume 9 between the name and the citation, also after «همان‌جا»
        $cites = array_values(array_filter(BibliographyLinks::inProse('ذریعه (3) 791/9 «دیوان غلام نبی هندی»؟؛ ذریعه (2) 346/9 «دیوان راز»، همان‌جا (4) 1270/9'), fn ($s) => isset($s['cite'])));
        $this->assertSame([['791/9', 9, 791], ['346/9', 9, 346], ['1270/9', 9, 1270]], array_map(fn ($s) => [$s['text'], $s['cite']['volume'], $s['cite']['page']], $cites));

        // Monzavi's page 360 cites page 361 of its own volume: the page text links it
        $this->monzavi();
        $html = (string) \App\Support\PrintedPage::text('نسخه‌ها؛ فهرستواره 361/6 و ذریعه 9999/9');
        $this->assertStringContainsString('<a href="' . route('source-pages.show', ['monzavi', 6, 361]) . '" class="book-sheet__cite" data-cite>۳۶۱/۶</a>', $html);
        // a citation of a page the site lacks, of a source with no viewer either, stays text
        $this->assertStringNotContainsString('9999/9"', $html);
        $this->assertStringContainsString('۹۹۹۹/۹', $html);
    }

    public function test_citations_of_a_text_source_link_to_the_page_text_in_the_same_tab()
    {
        $html = (string) BibliographyLinks::html('الذریعة 2/1؛ فهرستواره منزوی 361/6 و 3257/4');

        $this->assertStringContainsString('href="' . url('/fa/sources/monzavi/6/page/361') . '" title="متن فهرستواره کتاب‌های فارسی، ج ۶، ص ۳۶۱"', $html);
        $this->assertStringContainsString('href="' . url('/fa/sources/monzavi/5/page/3257') . '"', $html);
        $this->assertSame(1, substr_count($html, 'target="_blank"'));
        $this->assertSame([['monzavi', 6, 361], ['monzavi', 5, 3257]], array_map(fn ($c) => [$c['source'], $c['volume'], $c['page']],
            array_values(array_filter(BibliographyLinks::citations('فهرستواره منزوی 361/6 و 3257/4'), fn ($c) => $c['source'] === 'monzavi'))));
        $this->assertSame([], array_filter(BibliographyLinks::viewerPages(['فهرستواره منزوی 361/6']), fn ($v) => $v['catalog'] === 'monzavi'));
    }

    public function test_the_work_page_links_a_citation_with_no_entry_and_the_place_of_a_found_one()
    {
        $volume = $this->monzavi();
        $unmatched = $this->work('اثری بی‌مدخل', 'فهرستواره منزوی 362/6');
        $this->get(route('works.show', $unmatched))->assertOk()->assertSee('href="' . url('/fa/sources/monzavi/6/page/362') . '"', false);

        $found = $this->work('تحفة الایادی', 'فهرستواره منزوی 361/6');
        $item = SourceItem::where('source_volume_id', $volume->id)->where('item_key', '361#2')->sole();
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $found->id, 'source_id' => $volume->source_id, 'source_volume_id' => $volume->id,
            'source_item_id' => $item->id, 'volume_number' => 6, 'page_start' => 361, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_MATCH,
            'status' => SourceEntry::STATUS_UNVERIFIED, 'confidence' => 90]);
        $this->get(route('works.show', $found))->assertOk()
            ->assertSee('href="' . url('/fa/sources/monzavi/6/page/361') . '" title="متن صفحه در', false)
            ->assertSee($item->url(), false);
        // the entry's heading on the page text leads to the work tied to it, with ⓘ; a second work shows «+۱»
        $other = $this->work('تحفة الایادی (۲)', 'فهرستواره منزوی 361/6');
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $other->id, 'source_id' => $volume->source_id, 'source_volume_id' => $volume->id,
            'source_item_id' => $item->id, 'volume_number' => 6, 'page_start' => 361, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_MATCH,
            'status' => SourceEntry::STATUS_UNVERIFIED, 'confidence' => 70]);
        $html = $this->get('/fa/sources/monzavi/6/page/361')->assertOk()
            ->assertSee('<a href="' . route('works.show', $found) . '" class="book-sheet__heading book-sheet__heading--work" title="تحفة الایادی" data-entry-heading data-work-link>*تحفة الایادی.</a>', false)
            ->assertSee('>+۱</a>', false)
            ->assertSee(route('works.show', $other), false)
            ->getContent();
        $this->assertSame(1, substr_count($html, 'data-work-link'));
    }

    /** Monzavi's volume 6 pp. 360-362, its pages and entries as step 13.69 imports them. */
    private function monzavi(): SourceVolume
    {
        $source = Source::create(['code' => 'monzavi', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'فهرستواره کتاب‌های فارسی',
            'short_name' => 'فهرستواره منزوی', 'unit' => 'صفحه', 'metadata' => ['config' => 'monzavi', 'images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 6, 'facsimile_code' => 'monzavi', 'page_first' => 1,
            'page_last' => 910, 'source_url' => 'https://noor.example/book/11578']);
        $this->artisan('sources:import-pages', ['volume' => 'monzavi', 'pages' => self::FIXTURES . 'v06-p360-362.jsonl', '--volume' => 6])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'monzavi', '--volume' => 6, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'v06-p360-362.entries.jsonl'])->assertSuccessful();

        return $volume;
    }

    private function work(string $title, string $citation): Work
    {
        $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
            'bibliography' => [$citation]]);
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => Source::where('code', 'monzavi')->value('id'),
            'volume_number' => 6, 'page_start' => (int) preg_replace('/\D.*$/u', '', preg_replace('/^\D+/u', '', $citation)), 'role' => SourceEntry::ROLE_CITATION,
            'origin' => SourceEntry::ORIGIN_BIBLIOGRAPHY, 'status' => SourceEntry::STATUS_VERIFIED, 'citation_text' => $citation]);

        return $work;
    }

    /** A catalogue's entry for a work or copy, as the source backfill makes it from the record. */
    private function entry(Source $source, SourceVolume $volume, $record, array $text): SourceEntry
    {
        return SourceEntry::create($text + ['citable_type' => $record::class, 'citable_id' => $record->id, 'source_id' => $source->id,
            'source_volume_id' => $volume->id, 'volume_number' => $volume->volume_number, 'page_start' => 926, 'text_page' => 926,
            'role' => SourceEntry::ROLE_ENTRY, 'origin' => 'fankha', 'status' => SourceEntry::STATUS_VERIFIED]);
    }

    /** The keys of the entries whose headings start on the page, in order. */
    private function headings(string $html): array
    {
        preg_match_all('/<section class="book-sheet__entry"\s+data-entry="([^"]+)"\s*>\s*<div class="book-sheet__headline">/u', $html, $m);

        return $m[1];
    }
}
