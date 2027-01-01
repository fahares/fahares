<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceItem;
use App\Models\SourcePage;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Support\BibliographyLinks;
use App\Support\PageLinks\Titles;
use App\Support\PageMarks;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * sources:link-page-refs (step 13.155): a shelfmark after a library's mark linked to the copy when its work is the
 * entry's, and a reference to a volume and page of the source itself linked to the entry it names there, or the page;
 * the page showing them, and the copy's page its mentions.
 */
class LinkPageRefsTest extends TestCase
{
    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = Source::create(['code' => 'dharia', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'الذریعة', 'short_name' => 'الذریعة']);
    }

    /** A page of the source with its text, and an entry starting on it for each paragraph whose title is given. */
    private function page(int $volume, int $page, string $text = '', array $titles = []): int
    {
        $v = SourceVolume::firstOrCreate(['source_id' => $this->source->id, 'volume_number' => $volume], ['facsimile_code' => "dharia-{$volume}"]);
        foreach ($titles as $n => $title) {
            $this->entry($volume, $page, $title, $title === null ? '' : collect(explode("\n\n", PageMarks::strip($text)))->first(fn ($p) => str_starts_with($p, "( {$title} )")));
        }

        return DB::table('source_pages')->insertGetId(['source_volume_id' => $v->id, 'page' => $page, 'text' => $text]);
    }

    private function entry(int $volume, int $page, string $title, ?string $text = null): SourceItem
    {
        $v = SourceVolume::firstOrCreate(['source_id' => $this->source->id, 'volume_number' => $volume], ['facsimile_code' => "dharia-{$volume}"]);

        return SourceItem::create(['source_id' => $this->source->id, 'source_volume_id' => $v->id, 'volume_number' => $volume,
            'item_key' => (string) ($page * 100 + SourceItem::count()), 'position' => $page, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title,
            'title_normalized' => $title, 'page_start' => $page, 'page_end' => $page, 'text' => $text ?: "( {$title} ) …"]);
    }

    public function test_a_shelfmark_after_a_library_links_the_copy_of_the_entrys_work()
    {
        $library = fn (string $name) => Library::create(['city' => 'تهران', 'name' => $name, 'slug' => 'l-' . uniqid()]);
        [$majlis, $ilahiyat, $sepahsalar, $malek] = [$library('مجلس'), $library('الهیات'), $library('سپهسالار'), $library('ملک')];
        $work = fn (string $title) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $lib, string $shelfmark, Work $w) => Manuscript::create(['work_id' => $w->id, 'library_id' => $lib->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        $khulasa = $work('خلاصة الاحکام');
        $inMajlis = $copy($majlis, '1012', $khulasa);
        $inIlahiyat = $copy($ilahiyat, '799 د', $khulasa);
        $copy($ilahiyat, '799 ب', $work('تجوید قرآن'));
        // an old number, now another work's
        $copy($sepahsalar, '404', $work('دیوان حافظ'));
        // a bound volume: of its parts, the one that is the entry's
        $copy($malek, '5116/1', $work('اشعار'));
        $inMalek = $copy($malek, '5116/2', $khulasa);

        $m = fn (string $text) => "\u{E020}OB\u{E021}{$text}\u{E022}";
        $text = "( مثنوي خلاصة الأحكام ) لصبا الكاشاني، منظومة. منه (" . $m('المجلس') . ' 1012) كتابته 1266 و (' . $m('إلهيات: ')
            . "\n\n799 د) و (" . $m('سپهسالار:') . ' 404) و (' . $m('الملك:') . ' 5116) كلها من القرن الثالث عشر.';
        $page = $this->page(19, 170, $text, ['مثنوي خلاصة الأحكام']);
        foreach ([$majlis, $ilahiyat, $sepahsalar, $malek] as $ordinal => $lib) {
            DB::table('source_page_links')->insert(['source_page_id' => $page, 'ordinal' => $ordinal, 'kind' => 'OB', 'text' => '',
                'target_type' => Library::class, 'target_id' => $lib->id, 'method' => 'form']);
        }

        $this->artisan('sources:link-page-refs', ['source' => 'dharia', '--only' => 'copies'])->assertSuccessful();
        $this->assertSame([
            [0, $inMajlis->id, 'exact', '1012'], [1, $inIlahiyat->id, 'exact', '799 د'], [3, $inMalek->id, 'part', '5116'],
        ], DB::table('source_page_links')->where('target_type', Manuscript::class)->orderBy('ordinal')->get()
            ->map(fn ($l) => [$l->ordinal, $l->target_id, $l->method, $l->span])->all());
        // the library's links stay
        $this->assertSame(4, DB::table('source_page_links')->where('target_type', Library::class)->count());

        $html = $this->get('/fa/sources/dharia/19/page/170')->assertOk()->getContent();
        $url = route('manuscripts.show', $inMajlis->id);
        $this->assertStringContainsString('<a href="' . $url . '" id="m0" class="book-sheet__mark book-sheet__mark--copy"', $html);
        $this->assertMatchesRegularExpression('~<a href="' . preg_quote($url, '~') . '" class="book-sheet__mark book-sheet__mark--copy"[^>]*>۱۰۱۲</a>~u', $html);
        $this->assertStringContainsString('<a href="' . route('libraries.show', $sepahsalar) . '" id="m2" class="book-sheet__mark book-sheet__mark--library"', $html);

        // an editor's rejection of the copy brings the library back, and stays on the next run
        DB::table('source_page_links')->where('target_id', $inMajlis->id)->where('target_type', Manuscript::class)->update(['rejected_at' => now()]);
        $this->artisan('sources:link-page-refs', ['source' => 'dharia', '--only' => 'copies'])->assertSuccessful();
        $this->assertSame(3, DB::table('source_page_links')->where('target_type', Manuscript::class)->count());
        $html = $this->get('/fa/sources/dharia/19/page/170')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . route('libraries.show', $majlis) . '" id="m0" class="book-sheet__mark book-sheet__mark--library"', $html);

        $this->followingRedirects()->get(route('manuscripts.show', $inIlahiyat->id))->assertOk()->assertSee('یادکرد در منابع')
            ->assertSee('/sources/dharia/19/page/170#m1', false)->assertSee('<mark class="bg-transparent text-ink font-bold">إلهيات: ۷۹۹ د</mark>', false);
    }

    public function test_a_reference_to_the_source_itself_links_its_entry_or_page()
    {
        $named = $this->entry(7, 161, 'خسرو و گل');
        $this->entry(7, 161, 'خسرو و شیرین');
        $own = $this->entry(7, 162, 'خسروي‌نامه');
        $this->entry(7, 162, 'خشخاش‌نامه');
        $this->page(7, 161);
        $this->page(7, 162);
        $other = $this->page(18, 232);

        $wb = fn (string $kind, string $text) => "\u{E020}{$kind}\u{E021}{$text}\u{E022}";
        $text = '( مثنوي خسرو و گل ) ' . $wb('SB', 'لعطار النيشابوري') . '، مر في (161:7) بعنوان ' . $wb('WB', 'خسرو و گل')
            . ' و في (232:18) بعنوان ' . $wb('EB', 'گل و خسرو') . " كما مر.\n\n"
            . "( مثنوي خسروي‌نامه ) لآقا محمد إبراهيم النواب، مر (162:7). و ترجمه في لباب الألباب (ج 2 - ص 282) و (7:\n\n182).";
        $page = $this->page(19, 170, $text, ['مثنوي خسرو و گل', 'مثنوي خسروي‌نامه']);

        $this->artisan('sources:link-page-refs', ['source' => 'dharia', '--only' => 'references'])->assertSuccessful();
        $links = DB::table('source_page_links')->where('kind', 'ref')->orderBy('offset')->get();
        $this->assertSame([
            ['(161:7)', SourceItem::class, $named->id, 'title'],
            ['(232:18)', SourcePage::class, $other, 'page-titled'],
            ['(162:7)', SourceItem::class, $own->id, 'context'],
        ], $links->map(fn ($l) => [$l->span, $l->target_type, $l->target_id, $l->method])->all());
        $this->assertSame('(161:7)', mb_substr($text, $links[0]->offset, 7));

        $html = $this->get('/fa/sources/dharia/19/page/170')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . $named->url() . '" id="r' . $links[0]->offset . '" class="book-sheet__mark book-sheet__mark--entry"', $html);
        $this->assertStringContainsString('<a href="' . route('source-pages.show', ['dharia', 18, 232]) . '" id="r' . $links[1]->offset . '" class="book-sheet__mark book-sheet__mark--page"', $html);
        // the reference to another book stays plain
        $this->assertStringNotContainsString('>(ج ۲ - ص ۲۸۲)</a>', $html);

        // the entry named lists the reference
        $this->get($named->url())->assertOk()->assertSee('/sources/dharia/19/page/170#r' . $links[0]->offset, false);

        // a page whose text changed shows no link where the words are no longer those linked
        DB::table('source_pages')->where('id', $page)->update(['text' => 'X' . $text]);
        $html = $this->get('/fa/sources/dharia/19/page/170')->assertOk()->getContent();
        $this->assertStringNotContainsString('book-sheet__mark--page', $html);
    }

    public function test_tabaqats_dh_links_the_dharia_entry_of_its_number_or_the_page()
    {
        // step 14.103: Tabaqat's «ذ» is al-Dhari'a, by page and volume or by volume and entry number
        $numbered = function (int $volume, int $page, int $number, string $title) {
            $item = $this->entry($volume, $page, $title);
            $item->update(['entry_number' => $number]);

            return $item;
        };
        $afyun = $numbered(4, 104, 483, 'ترجمة رسالة الأفيون');
        $numbered(4, 105, 484, 'ترجمة الأفيون الآخر');
        $tahqiqat = $numbered(3, 485, 1805, 'التحقيقات في أحوال الموجودات');
        $salat = $numbered(15, 60, 382, 'رسالة في الصلاة');
        $tahara = $numbered(15, 193, 1275, 'رسالة في الطهارة و الصلاة');
        $this->page(2, 56);
        $other = $this->page(11, 221);
        $this->page(16, 12);
        $this->page(12, 16);

        $tabaqat = Source::create(['code' => 'tabaqat', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'طبقات أعلام الشيعة', 'short_name' => 'طبقات']);
        $v = SourceVolume::create(['source_id' => $tabaqat->id, 'volume_number' => 9, 'facsimile_code' => 'tabaqat-9']);
        $text = 'له «ترجمة الافيون» (ذ 4 رقم 483) و «التحقيقات» (ذ 3 قم 1805) و «الصلاة» (ذ 15 رقم 382 و 1275) '
            . 'و «الرسالة القدسية» (ذ 56:2 و 221:11) و «لعله» (ذ 12:16) و «الشرح» (ذ 4 رقم 999) و (ذ 104:4 رقم 483) و في لباب الألباب 282:2.';
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $v->id, 'page' => 24, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'tabaqat'])->assertSuccessful();
        $links = DB::table('source_page_links')->where('source_page_id', $page)->orderBy('offset')->get();
        $this->assertSame([
            ['ذ 4 رقم 483', SourceItem::class, $afyun->id, 'number'],
            ['ذ 3 قم 1805', SourceItem::class, $tahqiqat->id, 'number'],
            ['ذ 15 رقم 382', SourceItem::class, $salat->id, 'number'],
            ['1275', SourceItem::class, $tahara->id, 'number'],
            ['ذ 56:2', SourcePage::class, DB::table('source_pages')->where('page', 56)->value('id'), 'page'],
            ['221:11', SourcePage::class, $other, 'page'],
            // «ذ 12:16» is page 12 of volume 16 or page 16 of volume 12; «رقم 999» is no entry; the other book stays
            ['ذ 104:4 رقم 483', SourceItem::class, $afyun->id, 'number'],
        ], $links->map(fn ($l) => [$l->span, $l->target_type, $l->target_id, $l->method])->all());

        $html = $this->get('/fa/sources/tabaqat/9/page/24')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . $afyun->url() . '" id="r' . $links[0]->offset . '" class="book-sheet__mark book-sheet__mark--entry"', $html);
        // the entry of al-Dhari'a lists the mention in Tabaqat
        $this->get($afyun->url())->assertOk()->assertSee('/sources/tabaqat/9/page/24#r' . $links[0]->offset, false);
    }

    public function test_titles_agree_and_a_citation_is_placed_by_the_sources_volumes()
    {
        $this->assertTrue(Titles::agree('مثنوي خلاصة الأحكام', 'خلاصة الاحکام'));
        $this->assertTrue(Titles::agree('روضة الواعظين', 'روضة الواعظین و تبصرة المتعظین'));
        // a work made on another, and a poet's name, one word, in another title
        $this->assertFalse(Titles::agree('مقدمه رباعيات أبو سعيد', 'رباعیات ابوسعید'));
        $this->assertFalse(Titles::agree('شرح تجريد الاعتقاد', 'تجرید الاعتقاد'));
        $this->assertFalse(Titles::agree('مكتوب سيد محمد نوربخش', 'دیوان نوربخش'));
        $this->assertFalse(Titles::agree('ملاحظات حول ديوان ناصر خسرو', 'دیوان ناصر خسرو'));
        $this->assertFalse(Titles::agree('اللآلي', 'جلالیة'));
        $this->assertTrue(Titles::agree('رسالة في القضاء و القدر', 'القضاء و القدر'));

        $this->assertSame([7, 161], BibliographyLinks::place('dharia', 161, 7));
        // «(7:182)», the volume first, as only that fits
        $this->assertSame([7, 182], BibliographyLinks::place('dharia', 7, 182));
        $this->assertSame([3, 18], BibliographyLinks::place('dharia', 3, 18, true));
        // a page after the volume's last
        $this->assertNull(BibliographyLinks::place('dharia', 900, 7));
    }

    public function test_the_masjid_catalogues_reference_to_its_own_volume_links_the_page_its_volumes_hold()
    {
        // step 14.513: «به جلد 2 ص 304 رجوع شود», bounded by the source's own volumes (it has no bibliography entry)
        $masjid = Source::create(['code' => 'masjid-azam-ostadi', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => 'فهرست مسجد اعظم']);
        $volume = fn (int $n, int $last) => SourceVolume::create(['source_id' => $masjid->id, 'volume_number' => $n, 'facsimile_code' => 'masjid-azam-ostadi',
            'page_first' => 1, 'page_last' => $last]);
        [$v2, $v3] = [$volume(2, 827), $volume(3, 647)];
        $target = DB::table('source_pages')->insertGetId(['source_volume_id' => $v2->id, 'page' => 304, 'text' => 'ش 120، نسخ']);
        $from = DB::table('source_pages')->insertGetId(['source_volume_id' => $v3->id, 'page' => 9, 'text' => implode("\n", [
            '1 - حق الیقین «1 - 105» (اعتقادات - فارسی)', 'از: علامه مجلسی (1111 ق).', 'به جلد 2 ص 304 رجوع شود.',
            'به ج 2 ص 900 مراجعه شود.', 'به جلد 2 ص 304 ذریعه.', 'ذریعه ج 2 ص 304 رجوع شود.', 'به ج 3 ص 9 همین فهرست رجوع شود.',
        ])]);

        $this->artisan('sources:link-page-refs', ['source' => 'masjid-azam-ostadi', '--only' => 'references'])->assertSuccessful();

        // only the first: p. 900 is past volume 2's pages, the third has no «رجوع», the fourth no «به», the last is its own page
        $links = DB::table('source_page_links')->where('source_page_id', $from)->get();
        $this->assertSame([[SourcePage::class, $target, 'جلد 2 ص 304']], $links->map(fn ($l) => [$l->target_type, $l->target_id, $l->span])->all());
    }

    public function test_kahhalas_citation_of_the_first_printing_of_ayan_links_the_subjects_life_in_its_part()
    {
        // step 14.523: «أعيان الشيعة 5: 102» is part 5 of the 56-part printing, the site's volume 2 pp. 85-250
        // (config bibliography.sources.ayan.earlier.parts); the life there whose heading names the subject and his father
        $ayan = Source::create(['code' => 'ayan', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'أعیان الشیعة']);
        $kahhala = Source::create(['code' => 'kahhala', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'معجم المؤلفین']);
        $av = SourceVolume::create(['source_id' => $ayan->id, 'volume_number' => 2, 'facsimile_code' => 'ayan']);
        $life = fn (int $page, string $title, int $n) => SourceItem::create(['source_id' => $ayan->id, 'source_volume_id' => $av->id, 'volume_number' => 2,
            'item_key' => "2-{$n}", 'position' => $n, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title, 'title_normalized' => $title,
            'page_start' => $page, 'page_end' => $page, 'text' => $title]);
        $right = $life(110, 'أبو اسحق إبراهيم بن احمد بن محمد العدل الطبري', 1);
        // the same nisba, another man; and the right man's name in another part (volume 2 p. 300 is part 7)
        $life(120, 'إبراهيم بن علي الطبري', 2);
        $life(300, 'إبراهيم بن احمد الطبري', 3);
        $kv = SourceVolume::create(['source_id' => $kahhala->id, 'volume_number' => 1, 'facsimile_code' => 'kahhala']);
        $text = "ابراهيم الطبري\n... - 393 ه ... - 1003 م ابراهيم بن احمد بن محمد الطبري. فقيه.\n( ط ) أعيان الشيعة 5: 102، أعيان الشيعة 7: 20\n\n"
            . "جعفر التستري\n... - 1303 ه ... - 1885 م جعفر بن حسين التستري. واعظ.\n( ط ) أعيان الشيعة 5: 140";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $kv->id, 'page' => 5, 'text' => $text]);
        foreach (explode("\n\n", $text) as $n => $entry) {
            SourceItem::create(['source_id' => $kahhala->id, 'source_volume_id' => $kv->id, 'volume_number' => 1, 'item_key' => "1-{$n}", 'position' => $n + 1,
                'kind' => SourceItem::KIND_ENTRY, 'title' => strtok($entry, "\n"), 'title_normalized' => strtok($entry, "\n"), 'page_start' => 5, 'page_end' => 5, 'text' => $entry]);
        }

        $this->artisan('sources:link-page-refs', ['source' => 'kahhala', '--only' => 'earlier'])->assertSuccessful();

        // part 7 holds no life of the right name and father; «جعفر التستري» has none in part 5
        $links = DB::table('source_page_links')->where('source_page_id', $page)->get();
        $this->assertSame([['earlier', SourceItem::class, $right->id, '5: 102']], $links->map(fn ($l) => [$l->kind, $l->target_type, $l->target_id, $l->span])->all());
        $this->assertSame('ابراهيم الطبري ابراهيم بن احمد بن محمد الطبري', \App\Support\PageLinks\EarlierPrinting::subject(SourceItem::where('title', 'ابراهيم الطبري')->first()));
    }

    public function test_kahhalas_page_of_rawdats_lithograph_links_the_life_around_its_place_by_the_anchors()
    {
        // step 14.724: «روضات الجنات 401» is the anchor [401, 4, 404] (config bibliography.sources.rawdat.earlier.lithograph),
        // the life looked for within 100 pages of volume 4 p. 404; «7- 9» lies between [1, 1, 1] and [139, 2, 157], so in
        // volume 1 or 2; «1: 27» is a volume and page of another printing and is not read
        $rawdat = Source::create(['code' => 'rawdat', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'روضات الجنات']);
        $kahhala = Source::create(['code' => 'kahhala', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'معجم المؤلفین']);
        $life = function (int $volume, int $page, string $title, int $n) use ($rawdat) {
            $v = SourceVolume::firstOrCreate(['source_id' => $rawdat->id, 'volume_number' => $volume], ['facsimile_code' => "rawdat-{$volume}"]);

            return SourceItem::create(['source_id' => $rawdat->id, 'source_volume_id' => $v->id, 'volume_number' => $volume, 'item_key' => "{$volume}-{$n}",
                'position' => $n, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title, 'title_normalized' => $title, 'page_start' => $page, 'page_end' => $page, 'text' => $title]);
        };
        $near = $life(4, 420, 'الشيخ ابو الحسن علي بن مؤمن بن محمد الحضرمي المشتهر بابن عصفور', 1);
        // the same man far from the place: not looked at
        $life(4, 40, 'علي بن مؤمن ابن عصفور', 2);
        $early = $life(1, 12, 'الشيخ ابو العباس احمد بن علي بن احمد النجاشي', 3);
        $kv = SourceVolume::create(['source_id' => $kahhala->id, 'volume_number' => 7, 'facsimile_code' => 'kahhala']);
        $text = "علي بن عصفور\n597- 669 ه 1200- 1271 م علي بن مؤمن بن محمد ابن عصفور. نحوي.\n( ط ) الخوانساري: روضات الجنات 401، روضات الجنات 1: 27\n\n"
            . "أحمد النجاشي\n372- 450 ه 982- 1058 م احمد بن علي بن احمد النجاشي. محدث.\n( ط ) الخوانساري: روضات الجنات 7- 9";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $kv->id, 'page' => 251, 'text' => $text]);
        foreach (explode("\n\n", $text) as $n => $entry) {
            SourceItem::create(['source_id' => $kahhala->id, 'source_volume_id' => $kv->id, 'volume_number' => 7, 'item_key' => "7-{$n}", 'position' => $n + 1,
                'kind' => SourceItem::KIND_ENTRY, 'title' => strtok($entry, "\n"), 'title_normalized' => strtok($entry, "\n"), 'page_start' => 251, 'page_end' => 251, 'text' => $entry]);
        }

        $this->artisan('sources:link-page-refs', ['source' => 'kahhala', '--only' => 'earlier'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->orderBy('offset')->get();
        $this->assertSame([[$near->id, '401'], [$early->id, '7- 9']], $links->map(fn ($l) => [$l->target_id, $l->span])->all());
    }

    public function test_musharss_see_reference_links_the_entry_of_that_title()
    {
        // step 14.726: «(رجوع شود به) شمع و جمع» is the book's own entry of that title; a title of two entries, or of none,
        // is left plain
        $mushar = Source::create(['code' => 'mushar-fa', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 30, 'title' => 'فهرست کتاب‌های چاپی فارسی']);
        $volume = SourceVolume::create(['source_id' => $mushar->id, 'volume_number' => 2, 'facsimile_code' => 'mushar-fa']);
        $entry = fn (int $page, string $title, string $text, int $n) => SourceItem::create(['source_id' => $mushar->id, 'source_volume_id' => $volume->id,
            'volume_number' => 2, 'item_key' => "2-{$n}", 'position' => $n, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title, 'title_normalized' => $title,
            'page_start' => $page, 'page_end' => $page, 'text' => $text]);
        $sham = $entry(90, 'شمع و جمع', "شمع و جمع:\nتهران، 1320 ش، سربی", 1);
        $entry(91, 'دیوان بلخ', "دیوان بلخ:\nتهران", 2);
        $entry(92, 'دیوان بلخ', "دیوان بلخ:\nشیراز", 3);
        $text = "دیوان شمع و جمع\n(رجوع شود به) شمع و جمع\n\nداستانهای دیوان بلخ\n(رجوع شود به) دیوان بلخ.\n\nتذکرۀ ادبا:\n(رجوع شود به داستان دوستان)";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 40, 'text' => $text]);
        foreach (explode("\n\n", $text) as $n => $part) {
            $entry(40, strtok($part, "\n"), $part, 10 + $n);
        }

        $this->artisan('sources:link-page-refs', ['source' => 'mushar-fa'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->get();
        $this->assertSame([['ref', $sham->id, 'شمع و جمع', 'see']], $links->map(fn ($l) => [$l->kind, $l->target_id, $l->span, $l->method])->all());
        $this->assertSame('شمع و جمع', mb_substr($text, $links[0]->offset, mb_strlen('شمع و جمع')));
    }

    public function test_maleks_university_number_links_the_copy_whose_work_is_the_items()
    {
        // step 14.728: «(دانشگاه ۱/ ۴۵۷۶)» is copy 4576/1 at the University of Tehran, the numbers in either order; linked when
        // the work's title is the item's, written with or without spaces, or the item's short title starting the work's; another
        // work under that number, and a number of no such copy, are left plain
        $malek = Source::create(['code' => 'catalogue-7ac531af190e', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 30, 'title' => 'فهرست ملک']);
        $volume = SourceVolume::create(['source_id' => $malek->id, 'volume_number' => 5, 'facsimile_code' => 'malek']);
        $uni = \App\Models\Library::create(['city' => 'تهران', 'name' => 'دانشگاه', 'slug' => 'l-' . uniqid()]);
        $copy = function (string $shelfmark, string $title) use ($uni) {
            $work = \App\Models\Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);

            return \App\Models\Manuscript::create(['work_id' => $work->id, 'library_id' => $uni->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        };
        $mufid = $copy('4576/1', 'المفيد في علم التجويد');
        $fawaid = $copy('1687/1', 'الفوائد الحائرية الاصولية القديمة');
        $copy('2099/8', 'طلاق الحائض الحاضر زوجها و تحریمه');
        $text = "۴ ـ المفید فی‌علم التجوید (عربی) : حسن‌بن شجاع در هفت باب (دانشگاه ۱/ ۴۵۷۶) .\n"
            . "۵ ـ الفوائدالحائریة، از وحید بهبهانی (دانشگاه ۱۶۸۷/۱).\n"
            . "۶ ـ طلاق الحائض والغائب عن زوجته: از همو (دانشگاه ۲۰۹۹/۸ - مشار ۸۰۳).\n"
            . "۷ ـ نوروزنامه به‌فارسی (دانشگاه ۷/۳۵۱۳).";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 30, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'catalogue-7ac531af190e', '--only' => 'holdings'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->orderBy('offset')->get();
        $this->assertSame([[$mufid->id, 'دانشگاه ۱/ ۴۵۷۶', 'shelf:exact+title'], [$fawaid->id, 'دانشگاه ۱۶۸۷/۱', 'shelf:exact+squashed']],
            $links->map(fn ($l) => [$l->target_id, $l->span, $l->method])->all());
        $this->assertSame('دانشگاه ۱/ ۴۵۷۶', mb_substr($text, $links[0]->offset, mb_strlen('دانشگاه ۱/ ۴۵۷۶')));
    }

    public function test_moayyeds_see_copy_line_links_the_librarys_copy_of_the_items_work()
    {
        // step 14.729: «يراجع النسخة رقم 554/1» on a line of its own under the item's line: the library's copy 554/1 when its
        // work is the item's; «4 / 454» either order; a number whose copy is another work is left plain
        $source = Source::create(['code' => 'catalogue-b6b3ae39f183', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 30, 'title' => 'فهرس مكتبة المؤيد']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 2, 'facsimile_code' => 'moayyed']);
        $library = \App\Models\Library::create(['city' => 'مشهد', 'name' => 'شیخ علی حیدر', 'slug' => 'l-' . uniqid()]);
        $copy = function (string $shelfmark, string $title) use ($library) {
            $work = \App\Models\Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);

            return \App\Models\Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        };
        $isagoge = $copy('554/1', 'شرح ايساغوجي');
        $barghani = $copy('454/4', 'اجوبة مسائل ملا علی البرغانی');
        $copy('240', 'دیوان حافظ');
        $text = "624\nمجموعة\n\n1- شرح ايساغوجي / لشمس الدين الفناری (3و - 63و) [ المنطق ]\nيراجع النسخة رقم 554/1\n\n"
            . "أجوبة مسائل المولى على البرغانی (108 و 165 و) [العقائد]\nيراجع النسخة رقم 4 / 454 . النسخ والنستعليق.\n"
            . "741\n\nالاستبصار فيما اختلف من الاخبار / للشيخ الطوسي [ الحديث ]\nيراجع النسخة رقم 240، وهذه النسخة ناقصة.";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 134, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'catalogue-b6b3ae39f183', '--only' => 'holdings'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->orderBy('offset')->get();
        $this->assertSame([[$isagoge->id, '554/1'], [$barghani->id, '4 / 454']], $links->map(fn ($l) => [$l->target_id, $l->span])->all());
        $this->assertSame('554/1', mb_substr($text, $links[0]->offset, 5));
    }

    public function test_ayans_yati_biunwan_links_the_entry_of_that_name()
    {
        // step 14.730: «ياتي بعنوان إسماعيل بن أبي زياد مسلم» starts the title of one entry; the name it stands under («…
        // السكوني») shares a word with it. «الحسين البشنوي ياتي بعنوان الحسين بن داود» finds «الحسين بن داود اليعقوبي», whose
        // title lacks «البشنوي»: left plain, as a name of one word
        $ayan = Source::create(['code' => 'ayan', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'أعیان الشیعة']);
        $volume = SourceVolume::create(['source_id' => $ayan->id, 'volume_number' => 3, 'facsimile_code' => 'ayan']);
        $entry = fn (int $page, string $title, int $n) => SourceItem::create(['source_id' => $ayan->id, 'source_volume_id' => $volume->id,
            'volume_number' => 3, 'item_key' => "3-{$n}", 'position' => $n, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title,
            'title_normalized' => $title, 'page_start' => $page, 'page_end' => $page, 'text' => $title]);
        $sakuni = $entry(432, 'إسماعيل بن أبي زياد مسلم و يقال ابن زياد السكوني الشعيري', 1);
        $entry(12, 'الحسين بن داود اليعقوبي', 2);
        $text = "إسماعيل بن زياد السكوني و يقال ابن أبي زياد.\nياتي بعنوان إسماعيل بن أبي زياد مسلم.\n\n"
            . "الحسين البشنوي\nياتي بعنوان الحسين بن داود.\n\nموسى\nياتي بعنوان موسى.";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 300, 'text' => $text]);
        foreach (explode("\n\n", $text) as $n => $part) {
            $entry(300, strtok($part, "\n"), 10 + $n);
        }

        $this->artisan('sources:link-page-refs', ['source' => 'ayan', '--only' => 'references'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->get();
        $this->assertSame([[$sakuni->id, 'إسماعيل بن أبي زياد مسلم', 'see:start']], $links->map(fn ($l) => [$l->target_id, $l->span, $l->method])->all());
    }

    public function test_rayhanas_biunwan_links_the_entry_of_that_name()
    {
        // step 14.733: «بعنوان حافظ ابرو خواهد آمد», «بعنوان دربندی نگارش دادیم» (one word, Rayhana's entries being by the
        // name a man is known by), the start of «ابو یوسف قاضی- یعقوب بن ابراهیم»; another name of the man above is no
        // matter; «شهید ثانی» is not the family «آل الشهید ثانی»
        $rayhana = Source::create(['code' => 'rayhana', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'ریحانة الادب']);
        $volume = SourceVolume::create(['source_id' => $rayhana->id, 'volume_number' => 2, 'facsimile_code' => 'rayhana']);
        $entry = fn (int $page, string $title, int $n) => SourceItem::create(['source_id' => $rayhana->id, 'source_volume_id' => $volume->id,
            'volume_number' => 2, 'item_key' => "2-{$n}", 'position' => $n, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title,
            'title_normalized' => $title, 'page_start' => $page, 'page_end' => $page, 'text' => $title]);
        $hafiz = $entry(9, 'حافظ آبرو', 1);
        $darbandi = $entry(20, 'دربندی', 2);
        $yusuf = $entry(321, 'ابو یوسف قاضی- یعقوب بن ابراهیم', 3);
        $entry(465, 'آل الشهید ثانی', 4);
        $text = "آبرو بعنوان حافظ ابرو خواهد آمد.\nآقا دربندی بعنوان دربندی نگارش دادیم.\n"
            . "انصاری یعقوب بن ابراهیم در باب کنی بعنوان ابو یوسف قاضی خواهد آمد.\nشیخ زین الدین بعنوان شهید ثانی خواهد آمد.";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 100, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'rayhana', '--only' => 'references'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->orderBy('offset')->get();
        $this->assertSame([[$hafiz->id, 'حافظ ابرو'], [$darbandi->id, 'دربندی'], [$yusuf->id, 'ابو یوسف قاضی']],
            $links->map(fn ($l) => [$l->target_id, $l->span])->all());
    }

    public function test_ziriklis_note_links_the_entry_named_in_quotes()
    {
        // step 14.735: «و انظر ترجمة «محمد بن فلاح» الآتي», «في ترجمة «شيبان بن سلمة»»; a name in quotes after no cue is not read
        $zirikli = Source::create(['code' => 'zirikli', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'الأعلام']);
        $volume = SourceVolume::create(['source_id' => $zirikli->id, 'volume_number' => 6, 'facsimile_code' => 'zirikli']);
        $entry = fn (int $page, string $title, int $n) => SourceItem::create(['source_id' => $zirikli->id, 'source_volume_id' => $volume->id,
            'volume_number' => 6, 'item_key' => "6-{$n}", 'position' => $n, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title,
            'title_normalized' => $title, 'page_start' => $page, 'page_end' => $page, 'text' => $title]);
        $falah = $entry(332, 'محمد بن فلاح بن هبة اللَّه، من سلالة الإمام', 1);
        $shayban = $entry(180, 'شيبان بن سلمة السدوسي الحروري', 2);
        $text = "( 2 ) ابن خلدون 4: 333 و انظر ترجمة « محمد بن فلاح » الآتي.\n( 3 ) و قد تقدم ذكر الحرورية في ترجمة « شيبان بن سلمة ».\n"
            . "( 4 ) و سماه « شيبان بن سلمة » خطأ.";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 10, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'zirikli', '--only' => 'references'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->orderBy('offset')->get();
        $this->assertSame([$falah->id, $shayban->id], $links->pluck('target_id')->all());
    }

    public function test_rawdats_fi_tarjama_links_the_entry_whose_long_title_holds_the_name()
    {
        // step 14.737: «سيجيء في ترجمة الشيخ عبد اللّه بن أسعد اليافعى المكي» finds the title that holds «عبد الله بن اسعد», not the
        // words after it; «الحسن بن جعفر بن محمّد الدوريستي» is not the father in another man's line («… بن الحسن بن جعفر»)
        $rawdat = Source::create(['code' => 'rawdat', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'روضات الجنات']);
        $volume = SourceVolume::create(['source_id' => $rawdat->id, 'volume_number' => 5, 'facsimile_code' => 'rawdat']);
        $entry = fn (int $page, string $title, int $n) => SourceItem::create(['source_id' => $rawdat->id, 'source_volume_id' => $volume->id,
            'volume_number' => 5, 'item_key' => "5-{$n}", 'position' => $n, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title,
            'title_normalized' => $title, 'page_start' => $page, 'page_end' => $page, 'text' => $title]);
        $yafii = $entry(20, 'الشيخ ابو السعادات عفيف الدين عبد اللّه بن اسعد التميمى اليافعى المكى', 1);
        $entry(30, 'السيد ابو السعادات هبة اللّه بن على بن الحسن بن جعفر بن محمد الحسنى', 2);
        $text = "و سيجيء في ترجمة الشيخ عبد اللّه بن أسعد المكي إن شاء اللّه.\nو تقدّم في ترجمة الحسن بن جعفر بن محمّد الدوريستي أنّه كان.";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 10, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'rawdat', '--only' => 'references'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->get();
        $this->assertSame([$yafii->id], $links->pluck('target_id')->all());
    }

    public function test_ayans_name_with_no_title_of_its_own_links_the_entry_that_holds_it_as_the_mans_own_name()
    {
        // step 14.768: «ياتي بعنوان أحمد بن علي بن أبي طالب الطبرسي» is in «الشيخ أبو منصور احمد بن علي …», after his honour and
        // kunya. Left plain: a father in another man's line after a title («… علي بن شهاب الدين أحمد بن محمد بن أبي جامع»), a
        // name after words that are not his titles («الشريف أحمد الشاعر الجواد بن الحسن بن داود»), a long line cut short to
        // its start («احمد بن محمد بن محمد بن الحسن» of «… بن سليمان») and a kinsman («ابن عمنا السيد علي»)
        $ayan = Source::create(['code' => 'ayan', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'أعیان الشیعة']);
        $volume = SourceVolume::create(['source_id' => $ayan->id, 'volume_number' => 2, 'facsimile_code' => 'ayan']);
        $entry = fn (int $page, string $title, int $n) => SourceItem::create(['source_id' => $ayan->id, 'source_volume_id' => $volume->id,
            'volume_number' => 2, 'item_key' => "2-{$n}", 'position' => $n, 'kind' => SourceItem::KIND_ENTRY, 'title' => $title,
            'title_normalized' => $title, 'page_start' => $page, 'page_end' => $page, 'text' => $title]);
        $tabrisi = $entry(500, 'الشيخ أبو منصور احمد بن علي بن أبي طالب الطبرسي', 1);
        $entry(510, 'الشيخ رضي الدين بن نور الدين علي بن شهاب الدين أحمد بن محمد بن أبي جامع الحارثي', 2);
        $entry(520, 'الشريف أحمد الشاعر الشجاع الجواد بن الحسن بن داود', 3);
        $entry(530, 'شرف الدين احمد بن محمد بن محمد بن الحسن بن علي بن احمد', 4);
        $entry(540, 'السيد رضا ابن عمنا السيد علي ابن السيد محمد الأمين', 5);
        $text = "أحمد بن أبي طالب الطبرسي\nياتي بعنوان أحمد بن علي بن أبي طالب الطبرسي.\n"
            . "أحمد بن أبي جامع\nياتي بعنوان أحمد بن محمد بن أبي جامع.\nالشيخ جواد\nياتي بعنوان جواد بن حسن بن داود.\n"
            . "احمد بن محمد بن الحسن الزراري\nياتي بعنوان احمد بن محمد بن محمد بن الحسن بن سليمان بن الجهم.\n"
            . "السيد حسين\nمر في ترجمة ابن عمنا السيد علي المذكور.";
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 100, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'ayan', '--only' => 'references'])->assertSuccessful();

        $links = DB::table('source_page_links')->where('source_page_id', $page)->get();
        $this->assertSame([[$tabrisi->id, 'أحمد بن علي بن أبي طالب الطبرسي', 'see:within']], $links->map(fn ($l) => [$l->target_id, $l->span, $l->method])->all());
    }

    public function test_ahl_al_bayts_copy_clauses_give_the_library_number_and_catalogue_page()
    {
        // step 14.528, with the source's own config
        $holdings = \App\Support\PageLinks\ClauseHoldings::in(implode("\n", [
            '٤٧ ـ الأربعون الزاهرة',
            'نسخة في المكتبة الناصرية في لكهنو ، وهي مكتبة العلاّمة صاحب العبقات.',
            'نسخة كتبت سنة ٨٤٩ ، في مكتبة آية الله السيّد المرعشي العامة في قم ، رقم ٤٦٣٨ ، ذكرت في فهرسها ١٢ / ٢٠٦ ، والعربي ١ / ١٥٩.',
            // two libraries in one clause: not read; no number: not read
            'نسخة في مكتبة ملك ثم في مكتبة الأوقاف ببغداد رقم ٥٠ ، ذكرت في فهرسها ١ / ٢.',
            'نسخة في المكتبة المركزية لجامعة طهران ، ذكرت في فهرسها ١٦ / ٤٠٧.',
            'وأخرى في دار الكتب الوطنية في طهران رقم ١٣٥٧ / ع ، كما في فهرسها ٩ / ٣٥٢.',
        ]), config('page_links.ahl-al-bayt.holdings'));

        $this->assertSame([
            ['٤٦٣٨', 'مرعشی', 12, 206, '4638'],
            ['١٣٥٧', 'ملی', 9, 352, '1357'],
        ], array_map(fn ($h) => [$h['span'], $h['form'], $h['volume'], $h['page'], $h['shelfmark']], $holdings));
        $text = "نسخة كتبت سنة ٨٤٩ ، في مكتبة آية الله السيّد المرعشي العامة في قم ، رقم ٤٦٣٨";
        $this->assertSame('٤٦٣٨', mb_substr($text, \App\Support\PageLinks\ClauseHoldings::in($text, config('page_links.ahl-al-bayt.holdings'))[0]['offset'], 4));
    }

    public function test_an_entry_is_tied_to_the_work_of_its_title_whose_author_its_author_line_names()
    {
        // step 14.530: Ahl al-Bayt's «تذكرة الخواصّ …» and «لشمس الدين أبي المظفّر يوسف بن قز أوغلي …»
        $source = Source::create(['code' => 'ahl-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'أهل البيت']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'ahl-test']);
        $person = fn (string $name) => \App\Models\Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid(), 'is_author' => true]);
        $work = fn (string $title, $author) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'author_id' => $author?->id, 'author_name' => $author?->name]);
        $sibt = $person('ابن جوزی، یوسف بن قزاوغلی');
        $tadhkira = $work('تذكرة الخواص من الامة في خصائص الائمة', $sibt);
        // the same title by another author, and a title whose work names nobody in the line
        $work('الأربعون الزاهرة', $person('نوری، حسین بن محمد تقی'));
        $entries = [
            "١٦٤ ـ تذكرة الخواصّ من الأمّة في خصائص الأئمّة\nلشمس الدين أبي المظفّر يوسف بن قز أوغلي بن عبد الله البغدادي ، المعروف بسبط ابن الجوزي ، المتوفّى ٦٥٤.",
            "٤٧ ـ الأربعون الزاهرة\nلشمس الدين ، محمّد بن محمّد الجزري ، المتوفّى ٨٣٣.",
        ];
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 85, 'text' => implode("\n\n", $entries)]);
        foreach ($entries as $n => $text) {
            $title = preg_replace('/^\S+ ـ /u', '', strtok($text, "\n"));
            SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 1, 'item_key' => "85#{$n}", 'position' => $n + 1,
                'kind' => SourceItem::KIND_ENTRY, 'title' => $title, 'title_normalized' => $title, 'page_start' => 85, 'page_end' => 85, 'text' => $text]);
        }

        $this->artisan('sources:tie-items-by-title', ['source' => 'ahl-test'])->assertSuccessful();
        $this->artisan('sources:tie-items-by-title', ['source' => 'ahl-test'])->assertSuccessful();

        $ties = \App\Models\SourceEntry::where('source_id', $source->id)->get();
        $this->assertSame([[Work::class, $tadhkira->id, 'unverified', 'title_author_line']],
            $ties->map(fn ($e) => [$e->citable_type, $e->citable_id, $e->status, $e->match_method])->all());
        $links = DB::table('source_page_links')->where('source_page_id', $page)->get();
        $this->assertSame([['author', \App\Models\Person::class, $sibt->id, 'شمس الدين أبي المظفّر يوسف بن قز أوغلي بن عبد الله البغدادي']],
            $links->map(fn ($l) => [$l->kind, $l->target_type, $l->target_id, $l->span])->all());
        $this->assertSame('حافظ السيوطي ، جلال الدين أبي الفضل', \App\Console\Commands\TieItemsByTitleCommand::authorSpan('للحافظ السيوطي ، جلال الدين أبي الفضل ، المتوفّى ٩١١.'));
        $this->assertNull(\App\Console\Commands\TieItemsByTitleCommand::authorSpan('في مناقب فاطمة ، لأبي السيادة'));
    }

    public function test_kalam_turath_and_idah_entries_are_tied_by_the_author_named_as_himself()
    {
        // step 14.776: معجم التراث الکلامی's name-and-dates line and «المؤلف:», ایضاح المکنون's «- ل…»; a father or a son
        // of the same nisba is not the author
        $source = Source::create(['code' => 'kalam-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'معجم']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'kalam-test']);
        $person = fn (string $name) => \App\Models\Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid(), 'is_author' => true]);
        $work = fn (string $title, $author) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'author_id' => $author->id, 'author_name' => $author->name]);
        $zanjani = $person('زنجانی، محمد باقر بن محمد کاظم');
        $ibtal = $work('ابطال محو الموهوم', $zanjani);
        $farid = $person('داماد، فرید الدین');
        $ithbat = $work('اثبات الواجب', $farid);
        $tunkabuni = $person('تنکابنی، محمد بن سلیمان');
        $tadhkira = $work('تذکرة العلماء', $tunkabuni);
        // «علی بن سلیمان» is the son of the «سليمان … البحراني» the line names
        $work('الإشارات', $person('بحرانی، علی بن سلیمان'));
        $entries = [
            "201. ابطال محو الموهوم\nمحمد باقر بن محمد كاظم رشاد الزنجاني (... - 1400 ه‍).\nوهو رد على السنگلجي.",
            "401. اثبات الواجب\n[بالفارسية]\nالمؤلف: فريد الدين الداماد\nالمخطوط في: سپهسالار 3:38.",
            "تذكرة العلماء\n- لمحمد بن سليمان التنكابنى الشيعى ص اسرار البكاء.",
            "1045. الإشارات\nسليمان بن عبد اللّٰه بن علي الماحوزي البحراني (1075-1121 ه‍)\nأنظر: الذريعة 2:95.",
        ];
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 9, 'text' => implode("\n\n", $entries)]);
        foreach ($entries as $n => $text) {
            $title = preg_replace('/^\d+\. /u', '', strtok($text, "\n"));
            SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 1, 'item_key' => "9#{$n}", 'position' => $n + 1,
                'kind' => SourceItem::KIND_ENTRY, 'title' => $title, 'title_normalized' => $title, 'page_start' => 9, 'page_end' => 9, 'text' => $text]);
        }
        // a tie an earlier run made that this run does not make goes; one a person accepted stays
        $item = SourceItem::where('source_id', $source->id)->where('position', 4)->first();
        foreach (['unverified' => 1, 'verified' => 2] as $status => $id) {
            \App\Models\SourceEntry::create(['legacy_type' => 'title_author_tie', 'legacy_id' => $item->id + 1000 * $id, 'citable_type' => Work::class,
                'citable_id' => $ibtal->id, 'source_id' => $source->id, 'source_item_id' => $item->id, 'role' => 'entry', 'origin' => 'match', 'status' => $status]);
        }

        $this->artisan('sources:tie-items-by-title', ['source' => 'kalam-test'])->assertSuccessful();

        $ties = \App\Models\SourceEntry::where('source_id', $source->id)->orderBy('id')->get();
        $this->assertSame([['verified', $ibtal->id], ['unverified', $ibtal->id], ['unverified', $ithbat->id], ['unverified', $tadhkira->id]],
            $ties->map(fn ($e) => [$e->status, $e->citable_id])->all());
        $links = DB::table('source_page_links')->where('source_page_id', $page)->orderBy('offset')->get();
        $this->assertSame([
            [$zanjani->id, 'محمد باقر بن محمد كاظم رشاد الزنجاني'],
            [$farid->id, 'فريد الدين الداماد'],
            [$tunkabuni->id, 'محمد بن سليمان التنكابنى الشيعى'],
        ], $links->map(fn ($l) => [$l->target_id, $l->span])->all());
        $this->assertTrue(\App\Console\Commands\TieItemsByTitleCommand::ownNameIn('اصفهانی، میرزا مهدی', 'مهدي الغروي الاصفهاني (1303-1365 ه‍)'));
        $this->assertTrue(\App\Console\Commands\TieItemsByTitleCommand::ownNameIn('سماهیجی، عبدالله بن صالح', 'عبد اللّٰه بن صالح السماهيجي'));
        $this->assertFalse(\App\Console\Commands\TieItemsByTitleCommand::ownNameIn('صیمری، مفلح بن حسن', '- لحسين ابن مفلح بن الحسين الصيمرى'));
    }

    public function test_sarkis_books_are_tied_by_the_author_heading_they_stand_under()
    {
        // step 14.777: سرکیس lists an author's printed books under his heading «الباجوري «ابراهيم»», with --under-author
        $source = Source::create(['code' => 'sarkis-test', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'سرکیس']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'sarkis-test']);
        $person = fn (string $name) => \App\Models\Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid(), 'is_author' => true]);
        $work = fn (string $title, $author) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'author_id' => $author->id, 'author_name' => $author->name]);
        $bajuri = $person('باجوری، ابراهیم بن محمد');
        $tuhfa = $work('تحفة المريد على جوهرة التوحيد', $bajuri);
        // the same title by another man of the nisba
        $work('التذكرة في تخطيط الكرة', $person('باجوری، محمود بن عمر'));
        $item = fn (array $a) => SourceItem::create($a + ['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 1,
            'page_start' => 508, 'page_end' => 508, 'title_normalized' => $a['title']]);
        $heading = $item(['item_key' => '508#0', 'position' => 1, 'kind' => SourceItem::KIND_ENTRY, 'title' => 'الباجوري «ابراهيم»',
            'text' => "الباجوري «ابراهيم»\nبن محمد بن احمد الشافعي شيخ الجامع الازهر"]);
        foreach (['تحفة المريد على جوهرة التوحيد', 'التذكرة في تخطيط الكرة'] as $n => $title) {
            $item(['item_key' => '508#' . ($n + 1), 'position' => $n + 2, 'kind' => SourceItem::KIND_SUB_ENTRY, 'parent_id' => $heading->id,
                'title' => $title, 'text' => ($n + 1) . " - {$title}\nمصر 1300"]);
        }

        $this->artisan('sources:tie-items-by-title', ['source' => 'sarkis-test'])->assertSuccessful();
        $this->assertSame(0, \App\Models\SourceEntry::where('source_id', $source->id)->count());
        $this->artisan('sources:tie-items-by-title', ['source' => 'sarkis-test', '--under-author' => true])->assertSuccessful();

        $this->assertSame([$tuhfa->id], \App\Models\SourceEntry::where('source_id', $source->id)->pluck('citable_id')->all());
        $this->assertSame(0, DB::table('source_page_links')->count());
    }

    public function test_a_source_without_forms_is_refused()
    {
        Source::create(['code' => 'hadiyya', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 30, 'title' => 'هدیة العارفین']);
        $this->artisan('sources:link-page-refs', ['source' => 'hadiyya'])->assertFailed();
    }
}
