<?php

namespace Tests\Feature;

use App\Sources\Extractors\Extractors;
use App\Sources\Extractors\NashriyyeCatalogueExtractor;
use Tests\TestCase;

/** The «نشریۀ نسخه‌های خطی» of Tehran University: the lists of many libraries, each in its own form. */
class NashriyyeCatalogueTest extends TestCase
{
    private function read(array $pages, string $shelfmark, int $page, string $title = '', array $hints = []): ?array
    {
        return (new NashriyyeCatalogueExtractor)->extract($pages, $shelfmark, $page, ['title' => $title] + $hints);
    }

    public function test_the_source_has_its_reader(): void
    {
        $this->assertInstanceOf(NashriyyeCatalogueExtractor::class, Extractors::for('nashriyye'));
    }

    public function test_a_numbered_list_says_the_copy_by_its_item(): void
    {
        $pages = [
            340 => "ل\n(۴۰) لطایف لامعی بترکی عثمانی ، ش ۴۸۹۷.\nم\n(۴۱) المثل السائر فی ادب الکاتب : ابن قتیبه ، نوشتۀ ظافر.\nدنبالۀ شرح نسخه.\nن\n(۴۲) مثنوی : سلطان ولد ازسدۀ هفتم.",
            341 => "(۵۷) مجموعه : ربعی، دارای :\n۱ - شرح الفرائض النصیریة : ابیوردی.\n۲ - الاوزان والمقادیر ازهمو، بعربی\n(۵۸) مجموعه : ربعی ، دارای :\n۱ - اصطلاحات الصوفیة : عبدالرزاق کاشی.\n---\n۱ - یاقوت ۵ : ۱۸۲ .",
        ];
        $item = $this->read($pages, '41', 340, 'المثل السائر');
        // down to the next item, without the letter that heads the next part of the list
        $this->assertSame("(۴۱) المثل السائر فی ادب الکاتب : ابن قتیبه ، نوشتۀ ظافر.\nدنبالۀ شرح نسخه.", $item['entry_text']);
        $this->assertSame(41, $item['entry_number']);
        $this->assertNull($item['copy_text']);

        $treatise = $this->read($pages, '57/2', 341, 'الاوزان و المقادیر');
        $this->assertSame('۲ - الاوزان والمقادیر ازهمو، بعربی', $treatise['entry_text']);
        $this->assertSame('(۵۷) مجموعه : ربعی، دارای :', $treatise['copy_text']);
        $this->assertSame('۱ - اصطلاحات الصوفیة : عبدالرزاق کاشی.', $this->read($pages, '58/1', 341, 'اصطلاحات صوفیان')['entry_text']);

        // the same number may be another library's: the title must agree
        $this->assertNull($this->read($pages, '42', 340, 'تحفة الزائر'));
    }

    public function test_a_starred_copy_stands_under_its_work(): void
    {
        $pages = [100 => "اخلاق محسنی یا جواهر الاسرار : حسین کاشفی\n* ۵۹۶ ، نستعلیق سدۀ ۱۱ .\n٭ ۷۸۲ ، نستعلیق شیخ محمد کاتب .\nاخلاق ناصری : طوسی\n* ۱۲۰۰ ، نستعلیق سدۀ ۱۱ .\n"
            . "منشآت فارسی به نظم و نثر\n* ۹۸۰ ، شکسته نستعلیق سدۀ ۱۳ .\nجنگ نظم و نثر فارسی :\n۱ - نزهة الارواح : امیر حسینی .\n۲ - مثنوی : آرتیمانی\n* ۸۵۸ ، نستعلیق سدۀ ۱۱ .\n* ۸۶۶ ، نسخ ، دارای :\n۱ - دیوان وحشی .\n۲ - ترجیع بند هاتف ."];
        $second = $this->read($pages, '782', 100, 'اخلاق محسنی');
        $this->assertSame('اخلاق محسنی یا جواهر الاسرار : حسین کاشفی', $second['entry_text']);
        $this->assertSame('٭ ۷۸۲ ، نستعلیق شیخ محمد کاتب .', $second['copy_text']);
        $this->assertStringStartsWith('منشآت فارسی', $this->read($pages, '980', 100, 'اشعار')['entry_text']);

        // the treatises stand above the number of their volume, or below it
        $above = $this->read($pages, '858/2', 100, 'مثنوی');
        $this->assertSame('۲ - مثنوی : آرتیمانی', $above['entry_text']);
        $this->assertSame("جنگ نظم و نثر فارسی :\n* ۸۵۸ ، نستعلیق سدۀ ۱۱ .", $above['copy_text']);
        $this->assertSame('۲ - ترجیع بند هاتف .', $this->read($pages, '866/2', 100, 'ترجیع بند')['entry_text']);
    }

    public function test_the_shelfmark_within_the_line(): void
    {
        $pages = [
            150 => "الحکمة العرشیة : ابن سینا، ش ۱۵ مجموعۀ ۲۵۹.\nحل مشکلات الاشارات : خواجۀ طوسی، ش ۴۱۶، نسخ سدۀ ۷ (مجلس ش ۴۹۶) .\n* - ش ۴۹۶ ، نسخ سدۀ ۱۱ .\nخلاصة : ابن مالک ، ش ۵۸۳ ، نسخ ۱۰۵۷ .\nحسنیه : ش ۸/ ۲۴۶",
            701 => "منیةاللبیب فی‌شرح‌التذهیب، نستعلیق محمدرضا در ۱۲۴۵ (ش ۱۱).\nنبراس‌الضیاء میرداماد، نسخ قرن دوازدهم (ش ۲۶).",
        ];
        $this->assertStringStartsWith('الحکمة العرشیة', $this->read($pages, '259/15', 150, 'الحكمة العرشية')['entry_text']);
        $second = $this->read($pages, '496', 150, 'حل مشکلات الاشارات');
        $this->assertStringStartsWith('حل مشکلات الاشارات', $second['entry_text']);
        $this->assertSame('* - ش ۴۹۶ ، نسخ سدۀ ۱۱ .', $second['copy_text']);
        $this->assertSame('حسنیه : ش ۸/ ۲۴۶', $this->read($pages, '246/8', 150, 'حسنیه')['entry_text']);
        $this->assertStringStartsWith('نبراس', $this->read($pages, '26', 701, 'نبراس الضیاء')['entry_text']);
    }

    public function test_a_number_closes_the_copy_above_it(): void
    {
        $pages = [360 => "بی‌تا.\nشمارۀ ۴۰۵۸.\nاختیار الرجال (رجال ـ عربی)\nطوسی\nبی‌تا.\nشمارۀ ۴۰۵۹.\nمجموعه:\n۱. شرح دعای جوشن کبیر (ادعیه ـ عربی)\nسبزواری\n۲. حاشیه شرح التجرید (کلام ـ عربی)\nخفری\nمورّخ ۱۲۶۵ ق.\nشمارۀ ۴۰۶۰."];
        $this->assertSame("اختیار الرجال (رجال ـ عربی)\nطوسی\nبی‌تا.\nشمارۀ ۴۰۵۹.", $this->read($pages, '4059', 360, 'اختيار معرفة الرجال')['entry_text']);
        $part = $this->read($pages, '4060/1', 360, 'شرح دعاء الجوشن');
        $this->assertSame("۱. شرح دعای جوشن کبیر (ادعیه ـ عربی)\nسبزواری", $part['entry_text']);
        $this->assertStringEndsWith("مورّخ ۱۲۶۵ ق.\nشمارۀ ۴۰۶۰.", $part['copy_text']);
    }

    public function test_a_copy_without_a_number_is_known_by_its_title_alone(): void
    {
        $pages = [533 => "تنبیهات المنجمین : ملا مظفر گنابادی، نسخۀ سدۀ ۱۱.\nجنگ اشعار فارسی ، بیاضی\nجوامع الجامع : طبرسی ، مورخ ۱۰۹۰.\nقرآن کریم\nنسخ خوش.\nقرآن کریم\nنسخ."];
        $this->assertSame('تنبیهات المنجمین : ملا مظفر گنابادی، نسخۀ سدۀ ۱۱.', $this->read($pages, 'بدون شماره', 533, 'تنبیهات المنجمین')['entry_text']);
        // two copies of one title: which is meant is not known
        $this->assertNull($this->read($pages, 'بدون شماره', 533, 'القرآن الکریم'));
        $this->assertNull($this->read($pages, 'بدون شماره', 533, 'زاد المعاد'));
    }

    public function test_away_from_its_cited_page_a_copy_needs_the_title(): void
    {
        $pages = [100 => "اخلاق ناصری : طوسی\n* ۱۲۰۰ ، نستعلیق سدۀ ۱۱ ."];
        $this->assertNotNull($this->read($pages, '1200', 100, 'اشعار', ['cited' => 100]));
        $this->assertNull($this->read($pages, '1200', 100, 'اشعار', ['cited' => 99]));
        $found = $this->read($pages, '1200', 100, 'اخلاق ناصری', ['cited' => 99]);
        $this->assertNotNull($found);
        $this->assertSame($found, $this->read($pages, '1200', $found['page_start'], 'اخلاق ناصری', ['shelfmark_page' => $found['shelfmark_page'], 'entry_number' => $found['entry_number']]));
    }
}
