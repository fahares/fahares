<?php

namespace Tests\Feature;

use App\Sources\Extractors\EarlyMajlisCatalogueExtractor;
use App\Sources\Extractors\Extractors;
use Tests\TestCase;

/** The older volumes of Marashi, the Majlis, the National Library and Razavi, each in its cataloguer's print (step 14.937). */
class OldPrintsCatalogueTest extends TestCase
{
    private function read(string $format, array $pages, string $shelfmark, int $page, string $title = ''): array
    {
        $found = Extractors::for($format)->extract($pages, $shelfmark, $page, ['title' => $title]);

        return $found ? [$found['entry_text'], $found['copy_text']] : [null, null];
    }

    /** A volume needs its many copies to be known by its print. */
    private function many(int $from, int $to, callable $copy): string
    {
        return implode("\n", array_map($copy, range($from, $to)));
    }

    /** One copy of the Majlis volume, with its print told first. */
    private function majlis(string $print, array $pages, string $shelfmark, int $page, string $title = ''): array
    {
        $this->assertSame($print, EarlyMajlisCatalogueExtractor::format($pages));

        return $this->read('shelfmark_headings', $pages, $shelfmark, $page, $title);
    }

    public function test_the_first_volumes_of_marashi_head_a_copy_with_its_number_in_brackets(): void
    {
        $pages = [
            99 => $this->many(1580, 1706, fn ($n) => "($n)\nکتاب دیگر (فقه - عربی)\nنسخ ، بی‌تاریخ .\n۲۰ گ ، ۱۷ س"),
            100 => "(۱۷۰۷)\nالملل فی فن الکلام (کلام - عربی)\nآغاز : « هذا الاعتقاد » .\nنسخ نازیبا ، احمد بن محمد .\n۱۷۹ گ ، سطور مختلف\n(۱۷۰۸)\nمجموعه :\n۱ ـ الکشاف (تفسیر - عربی)\nاز : زمخشری\n۲ ـ الاعتقادات (کلام - عربی)\nانجام : « والسلام » .",
            101 => "نستعلیق ، محمد علی .\n۲۱۲ گ ، ۱۷ س\n(۱۷۰۹)\nمسالك الافهام (فقه - عربی)\nنسخ .\n۲۰۹ گ",
        ];
        $this->assertSame(["الملل فی فن الکلام (کلام - عربی)\nآغاز : « هذا الاعتقاد » .", "نسخ نازیبا ، احمد بن محمد .\n۱۷۹ گ ، سطور مختلف"], $this->read('marashi', $pages, '1707', 100));
        $this->assertSame(["۲ ـ الاعتقادات (کلام - عربی)\nانجام : « والسلام » .", "نستعلیق ، محمد علی .\n۲۱۲ گ ، ۱۷ س"], $this->read('marashi', $pages, '1708/2', 100));
        $this->assertSame([null, null], $this->read('marashi', $pages, '1709', 90));
    }

    public function test_majlis_vols_39_and_51(): void
    {
        $pages = [
            59 => $this->many(40, 101, fn ($n) => "$n || کتاب دیگر\nخط: نسخ.\n(ثبت ۲۱۱۷$n)"),
            60 => "۱۰۲ || حاشیة معالم الاصول\n(اصول ـ عربی)\nخط: نستعلیق.\n(ثبت ۲۱۱۸۲۵)\n۱۰۳ || مجموعه\n۱. شرح کتابی فقهی\n(فقه ـ عربی)\n۲. الحدود والدیات\n(فقه ـ فارسی)\nکاتب: غازی بن مساعد.",
            61 => "تاریخ: ۱۰۹۶ه.\n(ثبت ۲۱۱۸۲۶)\n۱۰۴ || دیوان\nخط: نسخ.",
        ];
        $this->assertSame(["۱۰۲ || حاشیة معالم الاصول\n(اصول ـ عربی)", "خط: نستعلیق.\n(ثبت ۲۱۱۸۲۵)"], $this->majlis('barred', $pages, '102', 60));
        $this->assertSame(["۲. الحدود والدیات\n(فقه ـ فارسی)", "کاتب: غازی بن مساعد.\nتاریخ: ۱۰۹۶ه.\n(ثبت ۲۱۱۸۲۶)"], $this->majlis('barred', $pages, '103/2', 60));
    }

    public function test_majlis_vol_4_numbers_the_text_and_the_volume_that_holds_it(): void
    {
        $pages = [
            99 => $this->many(1262, 1330, fn ($n) => "$n (1261)\nکتاب دیگر\nقطع : وزیری شمارۀ دفتر ۱۳$n"),
            100 => "۱۳۳۱\nمدارك\nمؤلف : سید محمد\nقطع : وزیری شمارۀ دفتر ۱۴۳۰۰\n۱۳۳۲ (۱۳۳۱)\nنهایة\nمتن کامل فقه\n۱۳۳۳\nهدایه الامة\nقطع : خشتی شمارۀ دفتر ۱۴۳۰۱",
        ];
        // what the first text of the volume says of the copy is the second's too
        $this->assertSame(["۱۳۳۲ (۱۳۳۱)\nنهایة\nمتن کامل فقه", 'قطع : وزیری شمارۀ دفتر ۱۴۳۰۰'], $this->majlis('grouped', $pages, '1332', 100));
        $this->assertSame("۱۳۳۳\nهدایه الامة", $this->majlis('grouped', $pages, '1333', 100)[0]);
    }

    public function test_majlis_vols_5_6_and_18_close_the_title_with_the_number(): void
    {
        $five = [
            200 => $this->many(1700, 1799, fn ($n) => "کتاب دیگر\n$n\nاز ناشناخته\nمشخصات نسخۀ شمارۀ $n:\nنسخ\nشمارۀ دفتر ثبت : ۲۷$n"),
            201 => "حدوث عالم\n۱۸۰۱\nاز صدرالمتالهین شیرازی\nمشخصات نسخۀ شمارۀ۱۸۰۱:\nنسخه‌ایست بخط نسخ\nشمارۀ دفتر ثبت : ۲۷۸۹۶\nدیوان\n۱۸۰۲\nاز ناشناخته",
        ];
        $this->assertSame(["حدوث عالم\n۱۸۰۱\nاز صدرالمتالهین شیرازی", "مشخصات نسخۀ شمارۀ۱۸۰۱:\nنسخه‌ایست بخط نسخ\nشمارۀ دفتر ثبت : ۲۷۸۹۶"], $this->majlis('specified', $five, '1801', 201));

        $six = [
            85 => $this->many(2000, 2097, fn ($n) => "کتاب دیگر $n\nآغاز : بسمله .\n۲۰ در ۱۳ سانتی متر ، بخط نسخ .\nشمارۀ دفتر 1$n"),
            86 => "مجمل الحکمة ۲۰۹۸\nنسخه‌ای دیگر .\n۱۸ در ۱۲ سانتی‌متر ، بخط تحریری .\nشماره دفتر ۱۴۱۰۷\nتهذیب ۲۰۹۹\nتألیف خبیصی\n۲۰ در ۱۳ سانتی متر\nشمارۀ دفتر ۲۲۵۲۴",
        ];
        $this->assertSame(["مجمل الحکمة ۲۰۹۸\nنسخه‌ای دیگر .", "۱۸ در ۱۲ سانتی‌متر ، بخط تحریری .\nشماره دفتر ۱۴۱۰۷"], $this->majlis('sized', $six, '2098', 86));

        $eighteen = [
            10 => $this->many(1, 5, fn ($n) => "دیوان دیگری از او $n\nآغاز:\nخط نستعلیق - اندازه ۱۲۰×۲۲۰ میلیمتر - اندازه نوشته ۸۰×۱۴۰"),
            11 => "دیوان اهلی شیرازی    ۶\nدیوان محمد اهلی شیرازی است .\nآغاز:\nخط نستعلیق کتابت - اندازه نوشته ۸۰×۱۵۰\nدیوان خالص    ۷\nسید حسین متخلص بخالص\nخط نسخ - اندازه نوشته ۸۰×۱۵۰",
            12 => $this->many(8, 20, fn ($n) => "دیوان دیگری از او $n\nآغاز:\nخط نستعلیق - اندازه ۱۲۰×۲۲۰ میلیمتر - اندازه نوشته ۸۰×۱۴۰"),
        ];
        // the list of printed books after the last copy is not its description
        $eighteen[13] = "دیوان آخر    ۲۱\nآغاز:\nخط نسخ - اندازه نوشته ۸۰×۱۵۰\n" . $this->many(1, 60, fn () => 'آتشکدۀ آذر، چاپ بمبئی .');
        $this->assertSame('خط نسخ - اندازه نوشته ۸۰×۱۵۰', $this->majlis('measured', $eighteen, '21 معیری', 13)[1]);
        $this->assertSame(["دیوان خالص    ۷\nسید حسین متخلص بخالص", 'خط نسخ - اندازه نوشته ۸۰×۱۵۰'], $this->majlis('measured', $eighteen, '7 معیری', 11));
    }

    public function test_majlis_vol_3_gives_the_copies_above_their_work(): void
    {
        $three = [
            299 => $this->many(900, 1060, fn ($n) => "$n\nاین نسخه بخط نسخ .\nشمارۀ برگها ۱۰۰ . شمارۀ دفتر ۱۳$n\nدیوان دیگر\nاز شاعری دیگر"),
            300 => "۱۰۶۲\nاین نسخه بخط نستعلیق .\nشمارۀ برگها ۱۳۷ . شمارۀ دفتر ۱۴۰۶۲\n۱۰۶۳\nنسخۀ دیگر او .\nشمارۀ برگها ۲۰۴ . شمارۀ دفتر ۱۴۰۶۳",
            301 => "دیوان مختاری\nمختاری تخلص عثمان غزنوی است\n۱۰۶۴\nاین نسخه دو کتاب دارد .\nشمارۀ برگها ۲۰ . شمارۀ دفتر ۱۴۰۶۴\nکلیات عطار\n"
                . "۱ - اسرارنامه ، مثنوی است .\n۲ - اشترنامه ، مثنوی دیگر است .\n۳ - مصیبت نامه ، سومین آنهاست .",
        ];
        $work = "دیوان مختاری\nمختاری تخلص عثمان غزنوی است";
        $this->assertSame([$work, "۱۰۶۲\nاین نسخه بخط نستعلیق .\nشمارۀ برگها ۱۳۷ . شمارۀ دفتر ۱۴۰۶۲"], $this->majlis('leaves', $three, '1062', 300));
        $this->assertSame([$work, "۱۰۶۳\nنسخۀ دیگر او .\nشمارۀ برگها ۲۰۴ . شمارۀ دفتر ۱۴۰۶۳"], $this->majlis('leaves', $three, '1063', 300));
        $this->assertStringStartsWith('کلیات عطار', $this->majlis('leaves', $three, '1064', 301)[0]);
        // the poems are numbered as the poet's, not as the copy's: the title tells them
        $this->assertSame('۳ - مصیبت نامه ، سومین آنهاست .', $this->majlis('leaves', $three, '1064/2', 301, 'مصیبت نامه')[0]);
    }

    public function test_majlis_vol_3_gives_each_treatise_its_own_account(): void
    {
        $three = [
            299 => $this->many(900, 1060, fn ($n) => "$n\nاین نسخه بخط نسخ .\nشمارۀ برگها ۱۰۰ . شمارۀ دفتر ۱۳$n\nدیوان دیگر\nاز شاعری دیگر"),
            // the list begins on the register's line, and its numbers are the copy's own
            555 => "۱۱۰۹\nدفتریست بقلم نستعلیق .\nشماره ثبت قدیم ۵۰۷۱۱ جدید ۹۱۲۰ مجموعه ایست شامل :\n۱- نان و حلوا (ص ۱-۲۶ دفتر)\nاز شیخ بهائی .\n۲- غزلیات (ص ۲۷-۳۸ دفتر)\nاز مغربی .",
            564 => "۱۱۲۲\nدفتریست بقلم شکسته .\nشماره ثبت قدیم : ۶۱۹۴۹ جدید : ۸۳۱۰\nمجموعه شامل :\n۱- دیوان مغربی (ص ۱-۳ دفتر)\nچند غزل .\n۲- حکایت (ص ۴-۹ دفتر)\nچند حکایت .",
            // a treatise with a heading of its own
            600 => "(۸۱۷/۴)\nاین نسخه که شامل متن و شرح است بخط نستعلیق نگارش نویسندۀ نسخۀ شمارۀ ۸۱۷ میباشد که بسال ۸۶۵ نوشته شده\nالملتقط و شرح آن\nقصیده‌ای در تجوید .\n"
                . "۹۳۱و۹۳۲\nاین دو نسخه بخط نسخ .\nشمارۀ دفتر ۱۳۲۲۲\nریاض الفتیان\nفرهنگ است .\n۲) غنیة الشبان\nمنظوم است .",
        ];
        $this->assertSame("۲- غزلیات (ص ۲۷-۳۸ دفتر)\nاز مغربی .", $this->majlis('leaves', $three, '1109/2', 555, 'دیوان مغربی')[0]);
        $this->assertSame("۲- حکایت (ص ۴-۹ دفتر)\nچند حکایت .", $this->majlis('leaves', $three, '1122/2', 564, 'حکایات')[0]);
        $this->assertSame("الملتقط و شرح آن\nقصیده‌ای در تجوید .", $this->majlis('leaves', $three, '817/4', 600)[0]);
        $this->assertSame("ریاض الفتیان\nفرهنگ است .", $this->majlis('leaves', $three, '931/1', 600)[0]);
    }

    public function test_majlis_vols_7_and_21_give_the_copies_under_their_work(): void
    {
        $seven = [
            199 => $this->many(40, 160, fn ($n) => "کتاب دیگر (فارسی)\nاز ناشناخته\n[$n]\nبخط نسخ . شمارۀ ثبت ۶۳$n"),
            200 => "غایة المرام (عربی)\nسید نعمة الله\n[۱۶۱]\nبخط نسخ . شمارۀ ثبت ۶۳۱۸۵\nغنیة الانام (عربی)\nنگارش فیض کاشانی\n[ ۳/۱۷۰ ]\nنسخه ش ۳ دفترست . شمارۀ ثبت ۶۳۱۸۶",
        ];
        $this->assertSame(["غنیة الانام (عربی)\nنگارش فیض کاشانی", "[ ۳/۱۷۰ ]\nنسخه ش ۳ دفترست . شمارۀ ثبت ۶۳۱۸۶"], $this->majlis('bracketed', $seven, '170/3', 200));
        $this->assertStringStartsWith('غایة المرام', $this->majlis('bracketed', $seven, '161', 200)[0]);

        $register = 'شماره ثبت قدیم ۴۴۴۲۰ جدید ۵۱۸۴ .';
        $twenty = [
            200 => $this->many(100, 190, fn ($n) => "کتاب دیگر : (فارسی)\nاز ناشناخته\n$n\nبخط نسخ . $register"),
            201 => "پریشان‌نامه (کردی)\nمنظومه‌ای در معارف\n۵۶\nدفتری است با چند قلم .\n$register",
        ];
        $this->assertSame(["پریشان‌نامه (کردی)\nمنظومه‌ای در معارف", "۵۶\nدفتری است با چند قلم .\n$register"], $this->majlis('registered', $twenty, '56', 201));
    }

    public function test_the_volumes_read_before_keep_their_reader(): void
    {
        $this->assertNull(EarlyMajlisCatalogueExtractor::format([1 => $this->many(6000, 6300, fn ($n) => "$n\nکتاب دیگر (فقه ـ عربی)\nخط: نسخ.\n(ثبت ۴۹$n)")]));
    }

    public function test_the_national_library_letters_a_number_with_or_without_its_slash(): void
    {
        $text = $this->many(1, 149, fn ($n) => "$n/ف (شعر)\nدیوان\nنستعلیق، قرن سیزدهم.");
        $pages = [59 => $text, 60 => "۱۵۰ف (تاریخ)\nجهانگشا\nنسخ، قرن دهم.\n۱۵۱/رف (دینی)\nقرآن\nنسخ، قرن نهم.\n۱۵۲/ف (شعر)\nدیوان"];
        $this->assertStringContainsString('جهانگشا', $this->read('headed_copies', $pages, '150-ف', 60)[0]);
        $this->assertStringContainsString('قرآن', $this->read('headed_copies', $pages, '151-رف', 60)[0]);

        // the index after the last copy
        $pages[61] = "نسخ، قرن دهم.\nحروف آ\nآداب عباسی ۳۶۸";
        $this->assertSame('نسخ، قرن دهم.', $this->read('headed_copies', $pages, '152-ف', 60)[1]);

        // «۴۸۱ عُدّة …»: a title whose first letter has a vowel sign is no letter of the shelf
        $text = $this->many(300, 480, fn ($n) => "$n کتاب دیگر (فقه - عربی)\nنسخ ۱۷ سطری.");
        $pages = [394 => $text, 395 => "۴۸۱ عُدّة الدّاعی (ادعیه – عربی)\nتألیف ابن فهد\nنسخ ۱۷ سطری.\n۴۸۲ مجموعه\nنسخ."];
        $this->assertStringContainsString('عُدّة', $this->read('headed_copies', $pages, '481', 395)[0]);
    }

    public function test_razavi_vol_1_leaves_the_number_without_brackets_and_vol_10_names_the_language_beside_it(): void
    {
        $text = $this->many(100, 260, fn ($n) => "$n\nکتاب دیگر\n(9$n)\nنسخ، ۲۰ برگ.");
        $one = [59 => $text, 60 => "۲۶۱\nتذکرۀ شیخ صفی الدین اردبیلی\n۵۹\n(ترکی)\nکتابی است در تصوف.\nنسخ، ۱۰ برگ.\n۲۶۲\nاثبات الواجب\nضمیمۀ ۲۷۱\n(عربی)\nکتابی است در کلام.\nنسخ، ۱۲ برگ."];
        $this->assertStringStartsWith('تذکرۀ شیخ صفی', $this->read('razavi', $one, '59', 60)[0]);
        $this->assertStringStartsWith('اثبات الواجب', $this->read('razavi', $one, '271', 60)[0]);

        $ten = [100 => $text, 101 => "۲۶۱\nمجموعه\nفارسی (۱۲۱۷۶)\nمشتملست بردو رساله\nنسخ، ۲۰ برگ.\n۲۶۲\nدیوان\n(۲۰۰۱۸ و ۲۰۰۱۹)\nدو نسخه.\nنسخ، ۳۰ برگ."];
        $this->assertStringStartsWith('مجموعه', $this->read('razavi', $ten, '12176', 101)[0]);
        $this->assertSame($this->read('razavi', $ten, '20018', 101), $this->read('razavi', $ten, '20019', 101));
        $this->assertStringStartsWith('دیوان', $this->read('razavi', $ten, '20019', 101)[0]);
    }
}
