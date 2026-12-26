<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Sources\Extractors\StarredCopyCatalogueExtractor;
use App\Sources\Extractors\Extractors;
use App\Sources\Extractors\ListedShelfmarkCatalogueExtractor;
use App\Sources\Extractors\SerialShelfmarkCatalogueExtractor;
use App\Sources\Extractors\ShelfmarkHeadedCatalogueExtractor;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Catalogues read by their copies' shelfmarks (backlog item 147): the Majlis catalogue's headings and Marvi's lists. */
class ShelfmarkCataloguesTest extends TestCase
{
    /** Pages 119-121 of Majlis vol. 20, shortened: a copy, a composite volume run onto the next page, and the next copy. */
    private const MAJLIS = [
        119 => "۶۵۴۶\nشرح تجرید (کلام ـ عربی)\nخط: نسخ.\n(ثبت ۶۱۹۶۴)\n۶۵۴۷\nهیئت = فتحیه (هیئت ـ فارسی)\nاز: علاءالدین علی بن محمّد قوشچی (۸۷۹ ه).\n"
            . "نک: ش ۶/ ۶۴۵۵.\nخط: نستعلیق. تاریخ کتابت: ۱۰۱۰ه .\nجلد: تیماج قهوه‌ای.\n۹/۵ × ۱۶/۵ سم. ۴۸ گ. ۱۶ س.\n(ثبت ۴۹۲۸۸)\n",
        120 => "۶۵۴۸\nمجموعه\n۱. القصیدة الدالیة (شعر، ادب ـ عربی)\n(۱ پ ـ ۱۳ ر)\nاز: مرتضی قلی خان.\n۲. صغری (منطق ـ فارسی)\n(۱۴ پ ـ ۱۸ پ)\n"
            . "خط خوش در این رساله.\n۳. الایساغوجی (منطق ـ عربی)\n(۱۹ ر ـ ۲۴ پ)\nاز: اثیرالدین ابهری (۶۶۳ه).\n",
        121 => "خط: رسالۀ اول نسخ معرب زیبا. کاتب: مهدی بن شیخ علی.\nجلد: تیماج.\n۱۰ × ۱۵ سم. ۱۰۴ گ.\n(ثبت ۵۰۱۲۳)\n۷۰\n(۶۵۴۹)\nمجموعه:\n۱. [ادعیه] «۱ پ ـ ۱۸ پ» (دعا ـ عربی)\n",
    ];

    /** Pages 262 and 290 of the Marvi catalogue: a work with two copies, footnotes, and composite volumes. */
    private const MARVI = [
        262 => "( ش ۲۱۱ )\nنهایة المرام ( فقه ، عربی )\n* ش ۲۱۱ ، رحلی ، تحریر ۱۲۲۶ .\n( ش ۳۹۱ و۳۹۴ )\nنهج البلاغة ( حدیث ، عربی )\n"
            . "گردآوری سیدرضی متوفای ۴۰۶ .\n* ش ۳۹۱ ، وزیری ، تحریر ۱۱۰۷ .\n* ش ۳۹۴ ، وزیری ، تحریر سده ۱۱ و۱۲ .\n---\n(۱) ش ۳۹۴ در فهرست دیگر.",
        263 => "( ش ۰۰۰[؟] )\nبحارالانوار (حدیث ،عربی)\n* ش ۹۳ ،رحلی،جلد اول ودوم .\n* ش ۱۲۴ رحلی ، جلد یازدهم .\n( ش ۹۶۳ )\nبه خط نسخ ، تاریخ ۱۲۳۱ .\n",
        290 => "( ش ۶۵۱ - خشتی )\n۱ - اکسیرالعارفین ملاصدرا ، تحریر ۱۲۷۹ .\n۲ - رسالة فی خلق الاعمال از ملا صدرا ، تحریر ۱۲۷۹ .\n( ش۶۵۷ - خشتی )\n۱ - خرائج راوندی ، تحریر ۱۲۷۱ .\n",
    ];

    /** Pages of Malek vols. 6–9, shortened (step 14.808): the ways its numbers are printed. */
    private const MALEK = [
        92 => "۹۷۵\n۳۸۴۶ نستعلیق سدۀ یازدهم ، انجام افتاده .\n۱- نامۀ شاه عباس\n۷- پاسخ سلطان محمد",
        93 => "۸- نامه‌ای دیگر\n۹۷۶ [؟]\n۳۸۵۰ نسخ سدۀ ۱۲، ۶۶ گ.\n۱- تجوید",
        94 => "۳۸۵۳ به‌چند شکسته نستعلیق ونسخ باتاریخ .\n۱- اشجار و اثمار\n۹۷۷\nجنگ علیقلی میرزا اعتضاد السلطنه\n۳۸۶۱ نسخ چندکاتب ، بایك فهرست .\n۱- وصایا",
        95 => "۹۷۸\nشکستۀ خوش سدۀ ۱۳ ، ۱۳۲ گ.\n۱- دیوان نورعلیشاه\n۹۷۹\n۳۸۷۲ نسخ سدۀ ۱۰ .\n۹۸۰\n۳۸۸۹ نسخ ابوالقاسم شریف .\n۱- مرآت الحق\n۹۸۱\n۳۸۸۲ نسخ سدۀ ۱۴ .\n۹۸۲\n۳۸۹۵ نسخ سدۀ ۱۱ .",
    ];

    /** Pages of Malek vol. 1, shortened: works by title, their copies starred lines, some without star or bracket. */
    private const MALEK_STARRED = [
        12 => "ب\nاثبات الواجب\nتألیف دوانی (دانشگاه ۳: ۱۵۵)\nآغاز : بسمله ...،\n* ۷۱۵) نسخ سدۀ ۱۱، ۴۱گ ۱۷س، ۱۲/۷×۲۱/۲، کاغذ ترمه .\n"
            . "آغاز (افتاده) : القسم الثانی ... .\n۲۳۶۳) نسخ از روی خط شارح ، ۳۰۱ گ .",
        13 => "* ۱۹۳۴ نسخ شوال ۱۰۹۶ ، در نسخه‌ای آمده (درگذشتۀ\n۹۱۱) در هشت باب .\n۱۲۸گ ۱۲س، کاغذ چوبی .\nاثولوجیا\nمتن از ارسطو است .\n* ۱۲۹۵) نسخ سدۀ دوازدهم .\n---\n۱- نام او چنین آمده است .",
        14 => "* نسخ سدۀ ۱۲ ، ۱۶۶گ .\nالاجازة (رسالة فی -) :\nتألیف علامه\n* ۱۰۱۰/۲) نسخ ۱۰۸۰ .\nادعیة الاسبوع\n* ۷۱۵) نسخ محمد شفیع .",
    ];

    private function starred(string $shelfmark, int $page): ?array
    {
        return (new SerialShelfmarkCatalogueExtractor)->extract(self::MALEK_STARRED, $shelfmark, $page);
    }

    public function test_a_starred_copy_is_read_under_its_work_s_title()
    {
        $found = $this->starred('715', 12);
        $this->assertSame("اثبات الواجب\nتألیف دوانی (دانشگاه ۳: ۱۵۵)\nآغاز : بسمله ...،", $found['entry_text']);
        $this->assertSame("* ۷۱۵) نسخ سدۀ ۱۱، ۴۱گ ۱۷س، ۱۲/۷×۲۱/۲، کاغذ ترمه .\nآغاز (افتاده) : القسم الثانی ... .", $found['copy_text']);
        $this->assertSame([12, null, 12, null], [$found['page_start'], $found['page_end'], $found['shelfmark_page'], $found['entry_number']]);
        // the same number under another work, on its own page
        $this->assertSame('ادعیة الاسبوع', $this->starred('715', 14)['entry_text']);
        $this->assertNull($this->starred('1295', 12));
    }

    public function test_a_copy_printed_without_its_star_or_its_bracket_is_a_copy()
    {
        $this->assertSame('۲۳۶۳) نسخ از روی خط شارح ، ۳۰۱ گ .', $this->starred('2363', 12)['copy_text']);
        // cited by the page of its work's title; «۹۱۱)» closes a bracket and is no copy, and the leaves go on with it
        $found = $this->starred('1934', 12);
        $this->assertStringEndsWith("(درگذشتۀ\n۹۱۱) در هشت باب .\n۱۲۸گ ۱۲س، کاغذ چوبی .", $found['copy_text']);
        $this->assertSame([12, 13, 13], [$found['page_start'], $found['page_end'], $found['shelfmark_page']]);
        $this->assertNull($this->starred('911', 13));
    }

    public function test_a_starred_work_ends_at_the_next_title()
    {
        // the footnote is no part of the copy, and the copy with no number is not its going on
        $found = $this->starred('1295', 13);
        $this->assertSame(["اثولوجیا\nمتن از ارسطو است .", '* ۱۲۹۵) نسخ سدۀ دوازدهم .'], [$found['entry_text'], $found['copy_text']]);
        $this->assertSame("الاجازة (رسالة فی -) :\nتألیف علامه", $this->starred('1010/2', 14)['entry_text']);
        $this->assertNull($this->starred('1010/3', 14));
        // a verse of a copy's incipit is no title, and a title turned round is one, whatever goes on after it
        $pages = [216 => "دیوان\nاز نوایی\n* ۴۸۰۰) نستعلیق .\nآغاز :\nاشرقت من عکس شمس الکاس\nیارعکسین می‌داکور\nانجام :\nدم خیر    ورخیر\n* ۵۴) نسخ .\n"
            . "الدعاء (کتاب -) در این کتابخانه چندین نسخه است که شناسانده میشود:\n* ۵۷) دارای سورۀ یس .\n* ۶۳) دارای دعا ."];
        $read = fn (string $shelfmark) => (new SerialShelfmarkCatalogueExtractor)->extract($pages, $shelfmark, 216);
        $this->assertStringEndsWith('ورخیر', $read('4800')['copy_text']);
        $this->assertSame("دیوان\nاز نوایی", $read('54')['entry_text']);
        $this->assertStringStartsWith('الدعاء (کتاب -)', $read('63')['entry_text']);
    }

    private function malek(string $shelfmark, int $page): ?array
    {
        return (new SerialShelfmarkCatalogueExtractor)->extract(self::MALEK, $shelfmark, $page);
    }

    private function majlis(string $shelfmark, int $page, array $hints = []): ?array
    {
        return (new ShelfmarkHeadedCatalogueExtractor)->extract(self::MAJLIS, $shelfmark, $page, $hints);
    }

    private function marvi(string $shelfmark, int $page): ?array
    {
        return (new ListedShelfmarkCatalogueExtractor)->extract(self::MARVI, $shelfmark, $page);
    }

    public function test_a_majlis_copy_is_its_heading_and_its_description()
    {
        $found = $this->majlis('6547', 119);
        $this->assertSame("۶۵۴۷\nهیئت = فتحیه (هیئت ـ فارسی)\nاز: علاءالدین علی بن محمّد قوشچی (۸۷۹ ه).\nنک: ش ۶/ ۶۴۵۵.", $found['entry_text']);
        $this->assertSame("خط: نستعلیق. تاریخ کتابت: ۱۰۱۰ه .\nجلد: تیماج قهوه‌ای.\n۹/۵ × ۱۶/۵ سم. ۴۸ گ. ۱۶ س.\n(ثبت ۴۹۲۸۸)", $found['copy_text']);
        $this->assertSame([119, null, 119], [$found['page_start'], $found['page_end'], $found['shelfmark_page']]);
        // the page it does not stand on
        $this->assertNull($this->majlis('6547', 121));
    }

    public function test_a_majlis_treatise_is_read_with_its_volume_and_the_volume_s_description()
    {
        $found = $this->majlis('6548/2', 120);
        $this->assertSame("۶۵۴۸\nمجموعه\n۲. صغری (منطق ـ فارسی)\n(۱۴ پ ـ ۱۸ پ)\nخط خوش در این رساله.", $found['entry_text']);
        $this->assertStringStartsWith('خط: رسالۀ اول نسخ', $found['copy_text']);
        $this->assertStringEndsWith('(ثبت ۵۰۱۲۳)', $found['copy_text']);
        $this->assertSame([120, 121, 120], [$found['page_start'], $found['page_end'], $found['shelfmark_page']]);
        // the last treatise ends where the volume's description begins; Fankha cites it on the next page too
        $last = $this->majlis('6548/3', 121);
        $this->assertStringEndsWith("از: اثیرالدین ابهری (۶۶۳ه).", $last['entry_text']);
        // a stray number line is no heading; the next copy is headed in brackets
        $this->assertStringStartsWith("(۶۵۴۹)\nمجموعه:\n۱. [ادعیه]", $this->majlis('6549/1', 121)['entry_text']);
        // a corrected shelfmark names a treatise the volume does not list: nothing is taken for it
        $this->assertNull($this->majlis('6548/9', 120, ['strict_part' => true]));
        $this->assertStringStartsWith("۶۵۴۸\nمجموعه\n۱. القصیدة", $this->majlis('6548/9', 120)['entry_text']);
    }

    public function test_a_majlis_treatise_headed_on_its_own_is_its_own_entry()
    {
        // pages 15-16 of vol 2/40 (step 14.755), shortened: the text layer gives «۴۰۳/۱» as «1 / 403», and «3.» is the
        // book's running number; each treatise has its own «نسخه شناسی:» and register number
        $pages = [
            15 => "(ثبت 210786)\n1 / 403\n2\n3. شرح الفرائض السرا جیة = شرح السید\nاز: ابوالحسن جرجانی\nموضوع: فقه اهل سنّت (حنفی)\n"
                . '2. حاجی خلیفه؛ کشف الظنون: ج 2، ص 1248.',
            16 => "که اواخر ذی الحجه ی سال 811 هـ شرح گردیده است.\nنسخه شناسی: نـوع خـط: نـسخ ترکـی، نـام کاتب: نامعلوم،\n"
                . "قطع: رقعی.\n(ثبت: 210787)\n2 / 403\n4\n4. الفرائض = فرائض شهاب الدین\nاز: ناشناخته\n"
                . "نسخه شناسی: نوع خط: نسخ.\n(ثبت: 210787)\n404/1\n5. جهة الوحدة\n",
        ];
        $read = fn (string $shelfmark, int $page) => (new ShelfmarkHeadedCatalogueExtractor)->extract($pages, $shelfmark, $page);

        $first = $read('403/1', 15);
        $this->assertSame("1 / 403\n2\n3. شرح الفرائض السرا جیة = شرح السید\nاز: ابوالحسن جرجانی\nموضوع: فقه اهل سنّت (حنفی)\n"
            . "2. حاجی خلیفه؛ کشف الظنون: ج 2، ص 1248.\nکه اواخر ذی الحجه ی سال 811 هـ شرح گردیده است.", $first['entry_text']);
        $this->assertSame("نسخه شناسی: نـوع خـط: نـسخ ترکـی، نـام کاتب: نامعلوم،\nقطع: رقعی.\n(ثبت: 210787)", $first['copy_text']);
        $this->assertSame([15, 16, 15], [$first['page_start'], $first['page_end'], $first['shelfmark_page']]);
        // the second treatise starts on page 16 under its own heading, not the running number «4.»
        $this->assertStringStartsWith("2 / 403\n4\n4. الفرائض", $read('403/2', 16)['entry_text']);
        // a treatise Fankha cites a page off is still the one its shelfmark names
        $this->assertSame(16, $read('403/2', 15)['page_start']);
        $this->assertStringStartsWith("404/1\n5. جهة الوحدة", $read('404/1', 16)['entry_text']);
        // a treatise the volume does not head is not taken for another
        $this->assertNull($read('403/3', 16));
    }

    public function test_a_marvi_copy_is_its_work_and_its_own_line()
    {
        $found = $this->marvi('394', 262);
        $this->assertSame("( ش ۳۹۱ و۳۹۴ )\nنهج البلاغة ( حدیث ، عربی )\nگردآوری سیدرضی متوفای ۴۰۶ .", $found['entry_text']);
        $this->assertSame('* ش ۳۹۴ ، وزیری ، تحریر سده ۱۱ و۱۲ .', $found['copy_text']);
        // a copy under a heading the print left unreadable, with no comma after its number
        $this->assertSame('* ش ۱۲۴ رحلی ، جلد یازدهم .', $this->marvi('124', 263)['copy_text']);
        // a Quran, described in its entry alone
        $quran = $this->marvi('963', 263);
        $this->assertSame(['( ش ۹۶۳ )', 'به خط نسخ ، تاریخ ۱۲۳۱ .'], [$quran['entry_text'], $quran['copy_text']]);
        // a footnote is no copy line, and a number on another page is not found
        $this->assertNull($this->marvi('394', 290));
    }

    public function test_a_marvi_treatise_is_read_with_its_volume_s_heading()
    {
        $found = $this->marvi('651/2', 290);
        $this->assertSame('۲ - رسالة فی خلق الاعمال از ملا صدرا ، تحریر ۱۲۷۹ .', $found['entry_text']);
        $this->assertSame("( ش ۶۵۱ - خشتی )\n۲ - رسالة فی خلق الاعمال از ملا صدرا ، تحریر ۱۲۷۹ .", $found['copy_text']);
        $this->assertSame('۱ - خرائج راوندی ، تحریر ۱۲۷۱ .', $this->marvi('657/1', 290)['entry_text']);
    }

    public function test_a_malek_copy_is_read_however_its_numbers_are_printed()
    {
        // a doubtful series number, and the copy ends where the one with no series number begins
        $this->assertSame('۱- تجوید', $this->malek('3850/1', 93)['entry_text']);
        $this->assertSame(976, $this->malek('3850/1', 93)['entry_number']);
        // no series number: the copy stands in its place between its neighbours
        $this->assertSame(['۱- اشجار و اثمار', null], [$this->malek('3853/1', 94)['entry_text'], $this->malek('3853/1', 94)['entry_number']]);
        // a title line between the two numbers stays with the copy's description
        $this->assertSame("جنگ علیقلی میرزا اعتضاد السلطنه\n۳۸۶۱ نسخ چندکاتب ، بایك فهرست .", $this->malek('3861/1', 94)['copy_text']);
    }

    public function test_a_malek_copy_cited_by_a_number_the_volume_does_not_print()
    {
        // the series number in place of the shelfmark
        $this->assertSame('۷- پاسخ سلطان محمد', $this->malek('975/7', 92)['entry_text']);
        $this->assertSame($this->malek('3846/8', 93), $this->malek('975/8', 93));
        // no shelfmark printed, and one printed out of order: the number falls in its place
        $this->assertSame('۱- دیوان نورعلیشاه', $this->malek('3870/1', 95)['entry_text']);
        $this->assertSame('۱- مرآت الحق', $this->malek('3881/1', 95)['entry_text']);
        // a digit away from a number in its order: another copy
        $this->assertNull($this->malek('3854/1', 94));
        $this->assertNull($this->malek('3894', 95));
    }

    public function test_the_command_reads_a_one_volume_catalogue_s_citation_of_a_page_alone()
    {
        $library = Library::create(['name' => 'مروی', 'city' => 'تهران', 'slug' => 'marvi-' . uniqid()]);
        $source = Source::create(['code' => 'catalogue-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مروی', 'library_id' => $library->id]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'marvi-test', 'page_first' => 4, 'page_last' => 334]);
        foreach (self::MARVI as $page => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => $page, 'text' => $text]);
        }
        $cite = function (string $shelfmark, ?int $page, string $citation) use ($library, $source, $volume) {
            $work = Work::create(['primary_title' => 'اثر ' . $shelfmark, 'clean_title' => 'اثر ' . $shelfmark, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
            $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1]);

            return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'page_start' => $page, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION,
                'status' => SourceEntry::STATUS_UNVERIFIED, 'citation_text' => $citation]);
        };
        $paged = $cite('211', 262, '[ف: 1-262]');
        $alone = $cite('651/2', null, '[ف: 290]');
        $nothing = $cite('657/1', null, '[ف]'); // no page at all: sought through the volume (backlog item 140)

        $this->artisan('sources:take-texts', ['source' => $source->code, '--extractor' => 'listed_shelfmarks'])
            ->expectsTable(['', 'count'], [['without text', '3'], ['no page or pages', '0'], ['not found', '0'], ['taken', '3'], ['page from the citation', '1'], ['volume or page moved', '1'], ['by a misprint', '0'], ['address changed', '0']])
            ->assertSuccessful();
        $this->assertSame([SourceEntry::TEXT_AUTO, 262], [$paged->fresh()->text_status, $paged->fresh()->page_start]);
        $alone->refresh();
        $this->assertSame([SourceEntry::TEXT_AUTO, 290, 290], [$alone->text_status, $alone->page_start, $alone->shelfmark_page]);
        $this->assertSame([SourceEntry::TEXT_AUTO, 290], [$nothing->fresh()->text_status, $nothing->fresh()->page_start]);
        // the rollback gives the page back as it was: none
        $log = AuditLog::where('auditable_type', SourceEntry::class)->where('auditable_id', $alone->id)->latest('id')->firstOrFail();
        $this->assertNull($log->old_values['page_start']);
        // the page view marks the copy's line, though Fankha's citation names no volume
        Extractors::forget();
        $this->get("/fa/sources/{$source->code}/1/page/290")->assertOk()
            ->assertSee('<a href="' . route('manuscripts.show', $alone->citable) . '" class="book-sheet__mark book-sheet__mark--manuscript"', false);
    }

    public function test_a_verse_quoted_on_its_own_lines_is_no_title()
    {
        $pages = [
            304 => "دیوان صائب\n(فرهنگ سخنوران ۳۲۱)\n* ۵۰۶) نستعلیق ۱۰۸۳، ۲۱۰ گ ۱۵ س\nغزلیات است به ترتیب تهجی\nآغاز :\nیارب از دل مشرق نور هدایت کن مرا\nانجام (افتاده) :\nمیدهد میدان به سیل تند رو ازسادگی\nرشتۀ عالم را سپه درچشم سوزن میکند\n* ۵۳۶۰) نستعلیق ۱۰۹۷، ۱۹۰ گ\nآغاز :\nای لاله‌زار و داغ تو صحرای سینه‌ها\nوی ساحت چمن ز کلکت آبگینه‌ها\nاز پرتو خیال تو ای صاحب جمال\nدیوان صافی\nاز صافی اصفهانی (ذریعه ۹ : ۵۸۷).\n* ۵۵۳۸) نستعلیق سدۀ ۱۳",
            385 => "آغاز :\nگردولت‌صبح وصل او میخواهی\nآه سحر و گریۀ شب می‌باید\nذ\nذخیرۀ خوارزمشاهی\nسیداسماعیل گرگانی.\n* ۴۴۹۳) نسخ ۶۷۳، ۵۲۸ گ\nذخیرۀ نظام شاهی\nرستم گرگانی.",
            386 => "[افتادگی: برگی از چاپ در تصویرها نیست]\nآغاز :\nالحمدلله القادر\n* ۶۳۸۹) نسخ ۱۳۱۵\nاستدراکات\nص ۲ س ۵ : به آب چشمۀ تیغش کند پاك",
        ];
        $read = StarredCopyCatalogueExtractor::read($pages);
        $works = array_map(fn ($w) => [$read['lines'][$w['from']]['text'], array_column($w['copies'], 'number')], $read['works']);
        $this->assertSame([['دیوان صائب', [506, 5360]], ['دیوان صافی', [5538]], ['ذخیرۀ خوارزمشاهی', [4493]], ['آغاز :', [6389]]], $works);
        // the corrections after the last copy are not of its text
        $found = (new StarredCopyCatalogueExtractor)->extract($pages, '6389', 386);
        $this->assertSame('* ۶۳۸۹) نسخ ۱۳۱۵', $found['copy_text']);
    }

    public function test_a_title_is_known_by_the_author_on_its_next_line()
    {
        $pages = [
            696 => "ـ گ ـ\nگلشن توحید\nاز شاهدی (ذریعه ۱۸: ۲۲۷)\n* ۵۵۳۲) نستعلیق سدۀ ۱۱، ۴۰ گ\nانجام\nخود نوشته است ختم کردش آن زمان\nنهصدو چهل سال بد تاریخ آن\nگلشن حکمت\nاز محمد معالی مدنی در پزشکی و ستاره شناسی و صناعات مبتنی بر احکام و عقاید\n* ۴۵۱۹) نسخ سدۀ ۱۳",
            849 => "هشت بهشت\nاز امیرخسرو\n* ۴۸۰۶) نستعلیق سدۀ ۱۳، ۱۸۲ گ ۲۰ س، ۱۸×۲۹، جلد میشن سیاه لایی.\nهفت اقلیم\nازامین احمد رازی (تاشکند ۸: ۷۸۹، ایوانف ۲: ۴۶۹ س ۷۰۶)\n* ۴۳۱۳) نستعلیق ۱۰۳۰\nدراین نسخه «فصل سوم» است با عنوان باب\nدارای:\n۱- دیباچه\nآغاز وانجام(تذکره)\nتألیف خواجه نصیر\n* ۲۵۵۳) نسخ ۱۲۹۹",
        ];
        $read = StarredCopyCatalogueExtractor::read($pages);
        $works = array_map(fn ($w) => [$read['lines'][$w['from']]['text'], array_column($w['copies'], 'number')], $read['works']);
        $this->assertSame([['گلشن توحید', [5532]], ['گلشن حکمت', [4519]], ['هشت بهشت', [4806]], ['هفت اقلیم', [4313]], ['آغاز وانجام(تذکره)', [2553]]], $works);
    }

    public function test_a_treatise_of_a_collected_volume_is_read_alone()
    {
        $pages = [
            669 => "کلیات نعمةالله ولی کرمانی\nاز شاه نعمةالله (ذریعه ۹: ۱۲۱۵)\n* ۴۱۸۴) نستعلیق سدۀ ۱۱، ۳۱۰گ ۱۷س\n۱ ـ شرح فصوص (۲ر ـ ۲۹ر)\n۲ ـ مناسك حج (۲۹ر ـ ۳۳ر)",
            670 => "۳ ـ اصطلاحات (۳۳ر ـ ۹۷ر) در یك باب:\n۱ ـ دیباچه\n۵ ـ دایره (۱۱۳پ ـ ۱۲۳پ)\n۶ ـ خلوت (۱۳۰ر)\n* ۴۲۶۲) نسخ سدۀ ۱۲",
        ];
        $extractor = new StarredCopyCatalogueExtractor;

        $found = $extractor->extract($pages, '4184/2', 669);
        $this->assertSame("* ۴۱۸۴) نستعلیق سدۀ ۱۱، ۳۱۰گ ۱۷س\n۲ ـ مناسك حج (۲۹ر ـ ۳۳ر)", $found['copy_text']);
        $found = $extractor->extract($pages, '4184/6', 670);
        $this->assertSame("* ۴۱۸۴) نستعلیق سدۀ ۱۱، ۳۱۰گ ۱۷س\n۶ ـ خلوت (۱۳۰ر)", $found['copy_text']);
        $this->assertSame([669, 670, 670], [$found['page_start'], $found['page_end'], $found['shelfmark_page']]);
        // the fourth is missing from the print, so the third may hold it: the whole list is given for either
        $whole = $extractor->extract($pages, '4184', 669)['copy_text'];
        $this->assertStringContainsString('۱ ـ دیباچه', $whole);
        $this->assertSame($whole, $extractor->extract($pages, '4184/3', 670)['copy_text']);
        $this->assertSame($whole, $extractor->extract($pages, '4184/4', 670)['copy_text']);
    }

    public function test_majlis_volumes_36_to_38_with_bracketed_headings_and_unlabelled_descriptions()
    {
        $x = new \App\Sources\Extractors\ShelfmarkHeadedCatalogueExtractor;
        $pages = [
            177 => "﴿ ۱۲۶۵۹ ﴾\nجنگ (جفر - فارسی)\nنسخ؛ بی‌کا، بی‌تا؛ جلد : تیماج.\n۲۳۴ برگ؛ ۱۱×۲۱ سانتی متر؛ ۱۳ سطر؛ [ثبت ۸۷۱۰۱].",
            228 => "«۱۳۰۵۱»\nمجموعه\n۱ ـ عوامل («۱ پ ـ ۶۰ ر»)\nآغاز : «رب اشرح لی».\n۲ ـ البلد الامین («۶۳ پ ـ ۸۳ ر»)\nنسخ؛ محمد جعفر، ۱۲۹۷؛ جلد : میشن.\n۸۳ برگ؛ ۹×۱۴/۵ سانتی متر؛ [ثبت ۸۶۸۳۴].",
            229 => "«۱۳۱۴۳»\nدیوان\nآغاز :\nبیتی",
            // two pages the scan lacks: the end of another copy
            232 => "بازماندۀ نسخه‌ای دیگر\n۱۰ برگ؛ [ثبت ۸۶۰۰۰].\n«۱۳۱۴۶»\nکلیات\nنستعلیق؛ بی‌کا؛ جلد : مقوا.\n۵ برگ؛ [ثبت ۸۶۰۰۱].\nنمایۀ نام‌ها\nابراهیم ۱۲",
        ];

        $found = $x->extract($pages, '12659', 177);
        $this->assertStringStartsWith('نسخ؛ بی‌کا', $found['copy_text']);
        $found = $x->extract($pages, '13051/2', 228);
        $this->assertSame("«۱۳۰۵۱»\nمجموعه\n۲ ـ البلد الامین («۶۳ پ ـ ۸۳ ر»)", $found['entry_text']);
        $this->assertStringStartsWith('نسخ؛ محمد جعفر', $found['copy_text']);
        $this->assertSame("«۱۳۱۴۳»\nدیوان\nآغاز :\nبیتی", $x->extract($pages, '13143', 229)['entry_text']);
        $this->assertStringEndsWith('[ثبت ۸۶۰۰۱].', $x->extract($pages, '13146', 232)['copy_text']);
    }

    public function test_majlis_misprinted_and_shared_headings()
    {
        $x = new \App\Sources\Extractors\ShelfmarkHeadedCatalogueExtractor;
        $pages = [125 => "۹۴۲۶\nدیوان قدسی\n(ثبت ۸۵۶۲۱)\n۹۴۲۴\nانیس العارفین\n(ثبت ۸۵۶۲۶)\n۹۴۲۸\nفتح الابواب\n(ثبت ۸۵۶۲۷)\n۹۴۲۹ و ۹۴۳۰\nتاریخ الکساندر\n(ثبت ۸۵۶۲۸)\n۹۴۳۱\nدیوان"];
        $this->assertStringContainsString('انیس العارفین', $x->extract($pages, '9427', 125)['entry_text']);
        $this->assertStringContainsString('تاریخ الکساندر', $x->extract($pages, '9430', 125)['entry_text']);
        $this->assertStringNotContainsString('دیوان', $x->extract($pages, '9430', 125)['entry_text']);
    }

    public function test_a_copy_cited_on_a_wrong_page_is_found_by_its_number_and_title()
    {
        $library = Library::create(['name' => 'ملک', 'city' => 'تهران', 'slug' => 'malek-' . uniqid()]);
        $source = Source::create(['code' => 'catalogue-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست ملک',
            'library_id' => $library->id, 'extractor' => 'serial_shelfmarks']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'malek-test', 'page_first' => 1, 'page_last' => 623]);
        foreach (self::MALEK_STARRED + [434 => "کشف الالتباس عن موجزابی العباس\nتألیف صیمری\n* ۱۲۲۴) نسخ سدۀ۱۱ ."] as $page => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => $page, 'text' => $text]);
        }
        $cite = function (string $shelfmark, string $title) use ($library, $source, $volume) {
            $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
            $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => $shelfmark]);

            return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'volume_number' => 1, 'page_start' => 343, 'citation_text' => '[ف: 1-343]', 'origin' => 'fankha_citation', 'text_status' => SourceEntry::TEXT_NONE]);
        };
        $wrong = $cite('1224', 'كشف الالتباس عن موجز ابى العباس');
        $other = $cite('1295', 'نهج البلاغة'); // the number is there, under another title
        $twice = $cite('715', 'اثبات الواجب'); // the number stands at two places

        $this->artisan('sources:take-texts', ['source' => $source->code])->assertSuccessful();
        $this->assertSame(SourceEntry::TEXT_NONE, $wrong->fresh()->text_status);

        $this->artisan('sources:take-texts', ['source' => $source->code, '--by-title' => true])->assertSuccessful();
        $wrong->refresh();
        $this->assertSame([SourceEntry::TEXT_AUTO, 434, '[ف: 1-343]'], [$wrong->text_status, $wrong->page_start, $wrong->citation_text]);
        $this->assertSame([SourceEntry::TEXT_NONE, SourceEntry::TEXT_NONE], [$other->fresh()->text_status, $twice->fresh()->text_status]);
        $log = AuditLog::where('auditable_type', SourceEntry::class)->where('auditable_id', $wrong->id)->latest('id')->firstOrFail();
        $this->assertSame(343, $log->old_values['page_start']);
    }

    public function test_a_misprinted_shelfmark_is_corrected_or_claimed_from_the_print()
    {
        $library = Library::create(['name' => 'مروی', 'city' => 'تهران', 'slug' => 'marvi-' . uniqid()]);
        $source = Source::create(['code' => 'catalogue-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مروی',
            'library_id' => $library->id, 'extractor' => 'listed_shelfmarks']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'marvi-test', 'page_first' => 4, 'page_last' => 334]);
        foreach (self::MARVI as $page => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => $page, 'text' => $text]);
        }
        $copy = function (string $shelfmark, string $title) use ($library) {
            $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);

            return Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1]);
        };
        $cite = fn (Manuscript $ms) => SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $ms->id, 'source_id' => $source->id,
            'source_volume_id' => $volume->id, 'page_start' => 262, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION,
            'status' => SourceEntry::STATUS_UNVERIFIED, 'citation_text' => '[ف: 1-262]']);
        $misprint = $cite($copy('3910', 'نهج البلاغة'));   // a 0 too many: ۳۹۱ is printed under the work's title
        $unsure = $cite($copy('2111', 'رسالۀ دیگر'));      // ۲۱۱ is printed there, under another title
        $twice = $cite($copy('3944', 'نهج البلاغة'));      // ۳۹۴ is printed there, and is a record of its own
        $copy('394', 'نهج البلاغة');

        $this->artisan('sources:shelfmark-claims', ['source' => $source->code])->assertSuccessful();
        $this->assertSame(0, Claim::count());

        $this->artisan('sources:shelfmark-claims', ['source' => $source->code, '--apply' => true, '--correct' => true])
            ->expectsTable(['', 'count'], [['without text', '3'], ['claimed', '1'], ['claimed, title not seen', '1'], ['another record has it', '1'],
                ['more than one', '0'], ['none found', '0'], ['corrected', '1']])
            ->assertSuccessful();
        $this->assertSame('391', $misprint->citable->fresh()->shelfmark);
        $accepted = Claim::where('source_entry_id', $misprint->id)->firstOrFail();
        $this->assertSame([Claim::STATUS_ACCEPTED, '391', '3910', 80], [$accepted->status, $accepted->value_text, $accepted->current_text, $accepted->certainty]);
        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $misprint->citable_id)->latest('id')->firstOrFail();
        $this->assertSame(['3910', '391'], [$log->old_values['shelfmark'], $log->new_values['shelfmark']]);
        // the copy without its title in the print waits for review, with the printed line; the record stays as it was
        $claim = Claim::where('source_entry_id', $unsure->id)->firstOrFail();
        $this->assertSame([Claim::STATUS_CANDIDATE, '211', 50, '* ش ۲۱۱ ، رحلی ، تحریر ۱۲۲۶ .'], [$claim->status, $claim->value_text, $claim->certainty, $claim->raw_text]);
        $this->assertSame('2111', $unsure->citable->fresh()->shelfmark);
        $this->assertNull(Claim::where('source_entry_id', $twice->id)->first());

        // the corrected copy now takes its text
        Extractors::forget();
        $this->artisan('sources:take-texts', ['source' => $source->code])->assertSuccessful();
        $this->assertSame('* ش ۳۹۱ ، وزیری ، تحریر ۱۱۰۷ .', $misprint->fresh()->copy_text);
        $this->assertSame(SourceEntry::TEXT_NONE, $unsure->fresh()->text_status);
    }
}
