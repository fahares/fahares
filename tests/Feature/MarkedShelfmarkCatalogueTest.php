<?php

namespace Tests\Feature;

use App\Sources\Extractors\MarkedShelfmarkCatalogueExtractor as Marked;
use App\Sources\Extractors\ShelfmarkHeadedCatalogueExtractor;
use Tests\TestCase;

/** The volumes of the Majlis catalogue whose shelfmarks are not headings of their own (vols 8–10, 15–17, 19, 22, 23). */
class MarkedShelfmarkCatalogueTest extends TestCase
{
    /** Vol. 10: the work first, then its shelfmark and description; ۳۲۲۲ is a misprint of 3322. */
    private const CLOSING = [
        10 => "کتاب نخست (عربی)\nاز مؤلف نخست .\nآغاز : بسمله .\n[۳۳۲۰]\nنسخه‌ایست بخط نسخ مورخ ۱۲۰۱ .\nقطع : رقعی ۱۲ × ۱۹ ج : تیماج . صفحات : ۱۱۲\nکاغذ : فرنگی . شماره ثبت قدیم : ۷۴۱۴۰ . جدید : ۶۵۰۷\n"
            . "۱ - شرح ثمره (ص ۱ - ۸۸ دفتر) (فارسی)\nاز خواجه نصیر .\n۱ - الکلمة الاولی از فهرست کلمه‌ها .\n۲ - الکلمة الثانیه .",
        11 => "۲ - احکام کسوف (ص ۸۹ - ۹۰ دفتر) (عربی)\nاز ابومعشر .\n[ ۳۳۲۱ - مجموعه ]\nدفتریست بخط نستعلیق .\nقطع : وزیری ۲۰ × ۲۶\nشماره ثبت ۷۸۱۶۳\nکتاب سوم (فارسی)\nاز مؤلف سوم .",
        12 => "[۳۲۲۲]\nنسخه‌ایست بخط نسخ .\nقطع : رقعی\nشماره ثبت ۱۲۳۴۵\n---\n(۱) پانوشت کتاب سوم .",
        13 => "کتاب چهارم (عربی)\n[۳۳۲۳]\nنسخه‌ایست بخط نسخ .\nقطع : رقعی\nشماره ثبت ۱۲۳۴۶",
    ];

    /** Vol. 9: the shelfmark first; the treatises of 1805 stand by themselves, under their numbers in the volume. */
    private const LEADING = [
        331 => "[۱۸۰۴]\nنسخه شمارۀ ۱۷ (ص ۹۰ - ۹۵ دفتر) است .\nقبله (عربی)\nاز مؤلفی دیگر .\n[۱۸۰۵]\nنسخه شمارۀ ۱ (ص ۱-۱۵ دفتر) است.\nغنیة الانام (عربی)\nتألیف فیض کاشانی .",
        332 => "[۱۸۰۵]\nاین نسخه‌شمارۀ ۱۰ (ص۱۵-۱۷دفتر) است .\nاختیارات الایام (فارسی)\nاز مجلسی .\n[۱۰۸۵]\nنسخه شماره ۱۲ (ص۳۲-۳۴) دفتراست.\nمنتخب السامی فی‌الاسامی (لغت‌عربی بفارسی)\nگزیده‌ای در سه بخش .\n"
            . "[۱۸۰۵]\nنسخه شماره ۱۳ (ص۳۵-۳۸) دفتراست.\nتفسیر سورۀ فاتحه (عربی)\nاز یکی از علما .",
    ];

    /** Vol. 22: «۱۰۱ : دفتریست …» after the treatises. */
    private const COLON = [
        5 => "دیوان نخست (فارسی)\nاز شاعر نخست .\n۴۰ : دفتریست به خط نسخ .\nقطع خشتی ۱۴×۲۰\nشماره ثبت : ۳۰۸۲۹\n۱- رسالۀ اول (گ ۱ - ۲۰)\nمتن اول .\n۲- رسالۀ دوم (گ ۲۱ - ۴۰)\nمتن دوم .",
        6 => "۴۳ : مجموعه‌ایست به قلم نستعلیق .\nقطع وزیری\nشماره ثبت : ۳۰۸۳۰\nدیوان سوم (فارسی)\n۴۷ : نسخه‌ایست به خط نسخ .\nقطع وزیری\nشماره ثبت : ۳۰۸۳۱",
    ];

    /** Vol. 16: the number with the title. */
    private const NUMBER_TITLE = [
        20 => "۵۲۰۷ - الشفاء (عربی)\nاز ابن سینا .\nخط نسخ ، ۱۵۸ برگ .\nشمارۀدفتر : ۶۶۷۵۶\n۵۲۰۸ - مجموعه\nدارای دو بخش .\n۱ - ادعیه : (عربی)\nدعا .",
        21 => "۲ - نامه‌ها : (فارسی)\nاز همو .\nخط نستعلیق ، ۲۰ برگ .\nشمارۀدفتر : ۶۶۷۵۷\n۵۲۰۹ - خلاصة المنهج (فارسی)\nاز کاشانی .\nخط نسخ .\nشمارۀدفتر : ۶۶۷۵۸",
    ];

    /** Vol. 8: the title with the number; «انشاء» is the first of a second part that is numbered anew. */
    private const TITLE_NUMBER = [
        418 => "دیوان منوچهری ۲۶۶۴\nاز منوچهری .\nخط نستعلیق - رقم ندارد - اندازه ۱۰۰ × ۱۵۰ میلیمتر .\nمجموعه ۲۶۶۵\nمشتمل بر منتخبی از نظم و نثر .\n۱- لیلی ومجنون (۴۶تا۱۰۴).\n۲- سوز و گداز (۱۰۵تا۱۱۰).",
        419 => "۳- قضا و قدر (۱۱۱تا۱۲۰).",
        423 => "۱ ـ انشاء نصیرا (۴۳۲تا ۴۳۴).\n۲ ـ دیباچه (۴۳۵تا ۴۳۶).\nخط شکسته - رقم ندارد - کاغذ ختایی .\nگلشن راز ۲۶۶۶\nاز شبستری .\nخط نسخ - تاریخ تحریر ۱۲۰۴ - کاغذ فرنگی .",
    ];

    private function read(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        return app(ShelfmarkHeadedCatalogueExtractor::class)->extract($pages, $shelfmark, $page, $hints);
    }

    public function test_the_five_formats_are_told_apart(): void
    {
        $this->assertSame(['closing', 'leading', 'colon', 'number_title', 'title_number'], array_map([Marked::class, 'format'],
            [self::CLOSING, self::LEADING, self::COLON, self::NUMBER_TITLE, self::TITLE_NUMBER]));
        $this->assertNull(Marked::format([1 => "۶۵۴۶\nشرح تجرید (کلام ـ عربی)\nخط: نسخ.\n(ثبت ۶۱۹۶۴)\n۶۵۴۷\nهیئت\nخط: نسخ."]));
    }

    public function test_a_shelfmark_after_its_work_closes_the_entry(): void
    {
        $first = $this->read(self::CLOSING, '3320', 10);
        $this->assertStringStartsWith('کتاب نخست', $first['entry_text']);
        $this->assertStringNotContainsString('شرح ثمره', $first['entry_text']);
        $this->assertStringEndsWith('جدید : ۶۵۰۷', $first['copy_text']);

        // a numbered list inside a treatise is not its volume's second treatise
        $treatise = $this->read(self::CLOSING, '3321/1', 10);
        $this->assertStringContainsString('الکلمة الثانیه', $treatise['entry_text']);
        $this->assertStringNotContainsString('کسوف', $treatise['entry_text']);
        $this->assertSame([10, null], [$treatise['page_start'], $treatise['page_end']]);
        $this->assertSame(11, $this->read(self::CLOSING, '3321/2', 11)['page_start']);
        $this->assertStringContainsString('کسوف', $this->read(self::CLOSING, '2/3321/1', 11)['entry_text']);

        // the number a misprint stands for
        $this->assertStringStartsWith('کتاب سوم', $this->read(self::CLOSING, '3322', 11)['entry_text']);
        $this->assertStringStartsWith('کتاب چهارم', $this->read(self::CLOSING, '3323', 13)['entry_text']);
    }

    public function test_treatises_that_stand_by_themselves(): void
    {
        $this->assertStringStartsWith('غنیة الانام', $this->read(self::LEADING, '1805/1', 331)['entry_text']);
        $this->assertSame("[۱۸۰۵]\nاین نسخه‌شمارۀ ۱۰ (ص۱۵-۱۷دفتر) است .", $this->read(self::LEADING, '1805/10', 332)['copy_text']);
        // Fankha counts them anew: the title tells which it is, and stands above a number that is another's
        $this->assertStringStartsWith('منتخب السامی', $this->read(self::LEADING, '1805/4', 332, ['title' => fn () => 'السامی فی الاسامی (منتخب)'])['entry_text']);
        $this->assertStringStartsWith('تفسیر سورۀ فاتحه', $this->read(self::LEADING, '1805/10', 332, ['title' => 'تفسیر سورة الفاتحة'])['entry_text']);
        $this->assertNull($this->read(self::LEADING, '1805/4', 332, ['title' => 'السامی', 'strict_part' => true]));
    }

    public function test_a_number_with_a_colon(): void
    {
        $treatise = $this->read(self::COLON, '43/2-طباطبائی', 5);
        $this->assertSame("۲- رسالۀ دوم (گ ۲۱ - ۴۰)\nمتن دوم .", $treatise['entry_text']);
        $this->assertStringStartsWith('۴۳ : مجموعه‌ایست', $treatise['copy_text']);
        $this->assertStringStartsWith('دیوان نخست', $this->read(self::COLON, '40ط', 5)['entry_text']);
    }

    public function test_a_number_in_the_title_s_line(): void
    {
        $this->assertSame("خط نسخ ، ۱۵۸ برگ .\nشمارۀدفتر : ۶۶۷۵۶", $this->read(self::NUMBER_TITLE, '5207', 20)['copy_text']);
        $treatise = $this->read(self::NUMBER_TITLE, '5208/2', 21);
        $this->assertStringContainsString('نامه‌ها', $treatise['entry_text']);
        $this->assertStringNotContainsString('ادعیه', $treatise['entry_text']);
        $this->assertStringStartsWith('گلشن راز', $this->read(self::TITLE_NUMBER, '2666', 423)['entry_text']);
        // the first of the part on the page cited, not the first of the volume
        $this->assertStringContainsString('لیلی', $this->read(self::TITLE_NUMBER, '2665/1', 418)['entry_text']);
        $prose = $this->read(self::TITLE_NUMBER, '2665/1', 423);
        $this->assertStringContainsString('انشاء نصیرا', $prose['entry_text']);
        $this->assertStringNotContainsString('لیلی', $prose['entry_text']);
        $this->assertSame(423, $prose['page_start']);
    }

    public function test_the_indexes_belong_to_no_copy(): void
    {
        $index = array_fill_keys(range(20, 45), implode("\n", array_fill(0, 12, '۶۱۲ - آتشکده فارسی ۶۵۰')));
        $pages = self::CLOSING + [19 => "فهرست نام کتابها\nبخش نخست"] + $index;
        ksort($pages);
        $entry = $this->read($pages + [46 => "کتاب پنجم (عربی)\n[۳۳۲۴]\nنسخه‌ایست بخط نسخ .\nقطع : رقعی\nشماره ثبت ۱۲۳۴۷"] + array_fill_keys(range(47, 120), 'متن'), '3324', 46);
        $this->assertSame('کتاب پنجم (عربی)', $entry['entry_text']);
    }
}
