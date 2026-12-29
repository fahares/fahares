<?php

namespace Tests\Feature;

use App\Sources\Extractors\Extractors;
use Tests\TestCase;

/** The catalogues of the Vaziri library, the brief one of the Majlis and that of the Theology Faculty of Tehran. */
class VaziriMajlisIlahiyatCatalogueTest extends TestCase
{
    private function read(string $format, array $pages, string $shelfmark, int $page, string $title = '', array $hints = []): ?array
    {
        return Extractors::for($format)->extract($pages, $shelfmark, $page, ['title' => $title] + $hints);
    }

    public function test_a_vaziri_copy_of_the_first_volumes_has_its_work_before_the_description(): void
    {
        $pages = [
            144 => "۱۰۸\nالفصول\nاز : ایلاقی\n* * *\nآغاز : بسمله\n* نسخ سدۀ یازدهم ۲۸۹ گ\nشمارۀ عمومی ۱۲۷۰\n۷۱۶\n۱۰۹\nهمان کتاب\nآغاز موجود : البیع\n* نستعلیق ۱۲۲۱\nشمـارۀ عمومـی1200",
            145 => "۱۱۰\nمجموعه\n۱- سراج المنیر (اخلاق - فارسی) گ ۱ - ۱۰\nانجام : خشت .\n۲- صیغ‌العقود (فقه - فارسی) گ ۱۰-۱۵\n* نسخ ۱۳۴۸\nشمارۀ عمومی ۲۱۵۰\n۱۱۱\nالوافی\n* نسخ\nشمارۀ عمومی ۵",
        ];
        $copy = $this->read('vaziri', $pages, '108', 144);
        $this->assertSame("الفصول\nاز : ایلاقی\nآغاز : بسمله", $copy['entry_text']);
        $this->assertSame("* نسخ سدۀ یازدهم ۲۸۹ گ\nشمارۀ عمومی ۱۲۷۰", $copy['copy_text']);
        $this->assertSame("الفصول\nهمان کتاب\nآغاز موجود : البیع", $this->read('vaziri', $pages, '109', 144)['entry_text']);
        $part = $this->read('vaziri', $pages, '110/2', 145);
        $this->assertSame(['۲- صیغ‌العقود (فقه - فارسی) گ ۱۰-۱۵', "* نسخ ۱۳۴۸\nشمارۀ عمومی ۲۱۵۰"], [$part['entry_text'], $part['copy_text']]);
        $this->assertNull($this->read('vaziri', $pages, '716', 144));
        $this->assertNull($this->read('vaziri', $pages, '110/3', 145, '', ['strict_part' => true]));
    }

    public function test_a_vaziri_copy_of_the_later_volumes_has_its_work_after_the_description(): void
    {
        $pages = [
            907 => "۱۲۵۳ * * *\n* نسخ سدۀ دهم\nشمارۀ عمومی ۱۲۱۸۵\nارشادالاذهان : علامه حلی\n۱۴۵۲ [؟] * * *\n* نستعلیق سدۀ یازدهم\nشمارۀ عمومی ۳۴۵\nتحفةالکمال (کلام ـ فارسی)\n***  ۱۲۵۵\nنستعلیق ۲۹گ\nشماره عمومی ۱۸۶۸۱\nزبدةالطریق: کوکهری",
            908 => "۱۲۵۶\n* * *\n* نسخ ۱۲۵۴\nشمارۀ عمومی ۱۳۶۷۹\n۱۲۵۷ * * *\n* نسخ\nشمارۀ عمومی ۷\nمجموعه\n۱ـ کنزالسعادات\n۲ـ مصباح‌الشریعة\n* پایان نسخه‌های خطی موجود تا این تاریخ\nفهرست نام کتاب",
        ];
        $this->assertSame('ارشادالاذهان : علامه حلی', $this->read('vaziri', $pages, '1253', 907)['entry_text']);
        // «۱۴۵۲» is misprinted between ۱۲۵۳ and ۱۲۵۵
        $this->assertSame('تحفةالکمال (کلام ـ فارسی)', $this->read('vaziri', $pages, '1254', 907)['entry_text']);
        $this->assertSame("نستعلیق ۲۹گ\nشماره عمومی ۱۸۶۸۱", $this->read('vaziri', $pages, '1255', 907)['copy_text']);
        // no title of its own: another copy of the work above
        $this->assertSame('زبدةالطریق: کوکهری', $this->read('vaziri', $pages, '1256', 908)['entry_text']);
        $this->assertSame('۲ـ مصباح‌الشریعة', $this->read('vaziri', $pages, '1257/2', 908)['entry_text']);
    }

    public function test_a_copy_of_the_brief_majlis_catalogue_is_its_line_below_its_work(): void
    {
        $pages = [150 => "تخمیس قصیدۀ برده (شعر - فارسی و عربی)\nمولوی\n[۱۳۷۲] ش ۸۹۴۴/۱ (ص ۱ - ۴۴)، نستعلیق\nانجام نسخه افتاده است.\nالاثنی عشریة الصومیه (فقه\nامامیه - عربی)\nشیخ بهایی\n[۱۳۷۳][؟] ش ۱۰۸۲ط، نسخ، ۱۲۸۸ ق.\n[۱۳۷۴] محمد صوفی ش ۱۰۸۲، نسخ"];
        $copy = $this->read('majlis_brief', $pages, '8944/1', 150);
        $this->assertSame("تخمیس قصیدۀ برده (شعر - فارسی و عربی)\nمولوی", $copy['entry_text']);
        $this->assertSame("[۱۳۷۲] ش ۸۹۴۴/۱ (ص ۱ - ۴۴)، نستعلیق\nانجام نسخه افتاده است.", $copy['copy_text']);
        $this->assertSame(1372, $copy['entry_number']);
        $own = $this->read('majlis_brief', $pages, '1082 ط', 150);
        $this->assertSame(["الاثنی عشریة الصومیه (فقه\nامامیه - عربی)\nشیخ بهایی", 1373], [$own['entry_text'], $own['entry_number']]);
        $this->assertSame(1374, $this->read('majlis_brief', $pages, '1082', 150)['entry_number']);
        $this->assertNull($this->read('majlis_brief', $pages, '8944/2', 150, 'کتابی دیگر'));
    }

    public function test_a_collected_volume_of_the_theology_faculty_stands_before_its_treatises(): void
    {
        $pages = [
            224 => "مجموعه: ۵۵د، نسخ\n۱- نثراللئالی : طبرسی\n۲. فقه‌اللغة: ثعالبی\nمجموعۀ : ۶۰د، نسخ سدۀ ۱۳\nکاغذ فرنگی\n۱- رسالۀ هیئت : قوشچی\n۲- سی‌فصل: طوسی\nمجموعه : ۶۰ج ، نستعلیق\n۱- الاکر : طوسی",
            453 => "ارشادالطالبین : سیوری .\n* ش ۲۷۲ د ، نسخ سدۀ ۹\nاساس‌الاصول : تنکابنی .\n* ش ۶ مج ۱۲۴ ج .",
            712 => "مجموعه :\n* ش ۴۱، نسخ چند نویسنده\n۱- مسالک‌الافهام : شهید ثانی\n۲- منتقی‌الجمان : شیخ‌حسن",
        ];
        $part = $this->read('tehran_ilahiyat', $pages, '60/1د', 224, 'حساب');
        $this->assertSame(['۱- رسالۀ هیئت : قوشچی', "مجموعۀ : ۶۰د، نسخ سدۀ ۱۳\nکاغذ فرنگی"], [$part['entry_text'], $part['copy_text']]);
        $this->assertSame('۱- الاکر : طوسی', $this->read('tehran_ilahiyat', $pages, '60/1ج', 224)['entry_text']);
        $this->assertSame('۲- منتقی‌الجمان : شیخ‌حسن', $this->read('tehran_ilahiyat', $pages, '41/2', 712)['entry_text']);
        $this->assertNull($this->read('tehran_ilahiyat', $pages, '41/2ب', 712, 'منتقی الجمان'));
        $this->assertSame('ارشادالطالبین : سیوری .', $this->read('tehran_ilahiyat', $pages, '272د', 453, 'ارشاد الطالبین')['entry_text']);
        // the list of numbers at the end of the book describes nothing
        $this->assertNull($this->read('tehran_ilahiyat', [902 => "۵۲۹- التحفة القوامیة.\n۵۳۰- شرح الهدایة."], '529د', 902, 'التحفة القوامية'));
        // the same number in another collection
        $this->assertNull($this->read('tehran_ilahiyat', $pages, '272ج', 453, 'ارشاد الطالبین'));
    }
}
