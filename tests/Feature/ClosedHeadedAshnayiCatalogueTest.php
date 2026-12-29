<?php

namespace Tests\Feature;

use App\Sources\Extractors\Extractors;
use Tests\TestCase;

/** Chalus, Qazvin and the shrine of Qom; Goharshad, Nawwab, Khoy and the National Library; the short lists of Qom. */
class ClosedHeadedAshnayiCatalogueTest extends TestCase
{
    private function read(string $format, array $pages, string $shelfmark, int $page, string $title = ''): ?array
    {
        return Extractors::for($format)->extract($pages, $shelfmark, $page, ['title' => $title]);
    }

    public function test_the_shelfmark_closes_the_account_of_a_copy(): void
    {
        $text = implode("\n", array_map(fn ($n) => "کتاب دیگر (فقه - عربی)\nاز ناشناخته\nنسخ، بی‌کا.\n۲۰ برگ، [شمارۀ $n]", range(600, 700)));
        $pages = [9 => $text, 10 => "جامع الاخبار (حدیث - عربی)\nناشناخته\nنستعلیق، بی‌کا (شمارۀ ۲۰۴).\n۱۵۵ برگ، [شماره‌های ۲۰۴ تا ۲۰۷ و ۱۶۷]\nمجموعه\n۱ - الفیة (فقه - عربی)\nشهید اول\n۲ - سی فصل (هیئت - فارسی)\nخواجه نصیر\nنسخ، بی‌کا، ۱۱۹۰ ق.\n۴۰ برگ، [شمارۀ ۲۸۳]"];
        foreach (['204', '206', '167'] as $mark) {
            $copy = $this->read('closed_shelfmarks', $pages, $mark, 10);
            $this->assertSame(["جامع الاخبار (حدیث - عربی)\nناشناخته", "نستعلیق، بی‌کا (شمارۀ ۲۰۴).\n۱۵۵ برگ، [شماره‌های ۲۰۴ تا ۲۰۷ و ۱۶۷]"], [$copy['entry_text'], $copy['copy_text']]);
        }
        $part = $this->read('closed_shelfmarks', $pages, '283/2', 10);
        $this->assertSame(["۲ - سی فصل (هیئت - فارسی)\nخواجه نصیر", "نسخ، بی‌کا، ۱۱۹۰ ق.\n۴۰ برگ، [شمارۀ ۲۸۳]"], [$part['entry_text'], $part['copy_text']]);
        $this->assertNull($this->read('closed_shelfmarks', $pages, '210', 10, 'جامع الاخبار'));
    }

    public function test_the_shrine_of_qom_gives_the_shelf_and_the_number(): void
    {
        $text = implode("\n", array_map(fn ($n) => "کتاب دیگر\nاز ناشناس .\n* نسخ .\n(۱ : $n - ۴$n)", range(100, 220)));
        $pages = [20 => "۱۴ـ قرآن\nآیه‌هایی از سورۀ بقره .\n* کوفی .\n(۱۳۸)\nوقف شاه عباس .\n۱۵ـ قرآن\nسی پاره .\n* نسخ .\n(۲۰۶تا۲۱۰)", 90 => $text, 129 => "رشحات علویه\nاز علی بن محمد رشتی .\n* نسخ مهدی بن ابراهیم .\n(۴ : ۱۳۵-۵۸۴۲)"];
        $this->assertSame(["رشحات علویه\nاز علی بن محمد رشتی .", "* نسخ مهدی بن ابراهیم .\n(۴ : ۱۳۵-۵۸۴۲)"], array_values(array_slice($this->read('closed_shelfmarks', $pages, '135/4-5842', 129), 0, 2)));
        $this->assertStringContainsString('سی پاره', $this->read('closed_shelfmarks', $pages, '208', 20)['entry_text']);
        $quran = $this->read('closed_shelfmarks', $pages, '138', 20);
        $this->assertStringContainsString('سورۀ بقره', $quran['entry_text']);
        $this->assertStringEndsWith('وقف شاه عباس .', $quran['copy_text']);
    }

    public function test_the_shelfmark_heads_the_account_of_a_copy(): void
    {
        $text = implode("\n", array_map(fn ($n) => "$n\nکتاب دیگر (فقه - عربی)\nنسخ ۱۷ سطری، ۲۰ گ.", range(700, 853)));
        $pages = [1160 => $text, 1161 => "۸۵۴\nمجموعه :\n۱- نحو (عربی)\nآغاز : بسمله .\n۲- صرف (عربی)\nانجام : تمت .\nرساله اول نسخ ۱۷ سطری ۶×۱۲ س، رساله دوم نستعلیق .\n۸۵۵\nمسالک الافهام (فقه ـ عربی)\nنستعلیق ۲۰ سطری .\n۸۵۶\nمعانی الاخبار\nنسخ ۱۳ سطری ."];
        $part = $this->read('headed_copies', $pages, '854/2', 1161);
        $this->assertSame(["۲- صرف (عربی)\nانجام : تمت .", 'رساله اول نسخ ۱۷ سطری ۶×۱۲ س، رساله دوم نستعلیق .'], [$part['entry_text'], $part['copy_text']]);
        $this->assertSame('مسالک الافهام (فقه ـ عربی)', $this->read('headed_copies', $pages, '855', 1161)['entry_text']);
        $this->assertNull($this->read('headed_copies', $pages, '855', 1300));
    }

    public function test_the_volumes_of_one_work_in_khoy_share_its_title(): void
    {
        $text = implode("\n", array_map(fn ($n) => "($n)\nکتاب دیگر (فقه، عربی)\nنسخ، ۱۷ سطر.", range(200, 278)));
        $pages = [140 => $text, 141 => "مفتاح الکرامة (فقه، عربی)\nاز: سیدمحمد جواد عاملی (۱۲۲۶)\nش ۲۷۹: از اول کتاب.\nنسخ، ۲۵ سطر.\nش ۲۸۰: تا آخر صلاة میت.\nنسخ، ۲۴ سطر.\n(۲۹۰)\nتلخیص البحار (حدیث، عربی)\nنسخ، ۲۰ سطر."];
        $copy = $this->read('headed_copies', $pages, '280', 141);
        $this->assertSame(["مفتاح الکرامة (فقه، عربی)\nاز: سیدمحمد جواد عاملی (۱۲۲۶)\nش ۲۸۰: تا آخر صلاة میت.", 'نسخ، ۲۴ سطر.'], [$copy['entry_text'], $copy['copy_text']]);
    }

    public function test_the_national_library_heads_each_treatise(): void
    {
        $text = implode("\n", array_map(fn ($n) => "$n/ف (شعر)\nدیوان\nنستعلیق، قرن سیزدهم.", range(2400, 2549)));
        $pages = [59 => $text, 60 => "۲۵۵۰/ف (دینی)\nمجموعه\nنسخ، قرن سیزدهم.\n۲۵۵۰/ف/۷ (مطالب گوناگون)\nجنگ دینی\n۲۵۵۰/ف (دینی)\n۸\nمسائل مذهبی\n۲۵۵۰/ف (دینی)\nجنگ\n۲۵۵۱/ف (شعر)\nدیوان"];
        $this->assertSame(["۲۵۵۰/ف (دینی)\n۸\nمسائل مذهبی", 'نسخ، قرن سیزدهم.'], array_values(array_slice($this->read('headed_copies', $pages, '2550/8-ف', 60), 0, 2)));
        $this->assertStringEndsWith("(دینی)\nجنگ", $this->read('headed_copies', $pages, '2550/9-ف', 60)['entry_text']);
        $this->assertStringContainsString('جنگ دینی', $this->read('headed_copies', $pages, '2550/7-ف', 60)['entry_text']);
    }

    public function test_the_short_lists_of_qom(): void
    {
        $pages = [
            211 => "حاشیۀ معالم\nاز ملا میرزا شیروانی .\n۶۳ - نسخ ۱۲۲۹ ، خشتی .\nمجموعه\n۱ ) رجال ابن داود .\n۲ ) بندی در اجتهاد .\n۶۴ - به چند قلم :\nش ۱ نسخ ، مقابله شده .",
            337 => "مختلف الشیعة (فقه)\nاز : علامه حلی .\n○ ش ۱۷۱ - نسخ عباس بن علی .",
        ];
        $copy = $this->read('ashnayi', $pages, '63', 211);
        $this->assertSame(["حاشیۀ معالم\nاز ملا میرزا شیروانی .", '۶۳ - نسخ ۱۲۲۹ ، خشتی .'], [$copy['entry_text'], $copy['copy_text']]);
        $part = $this->read('ashnayi', $pages, '64/2', 211);
        $this->assertSame(['۲ ) بندی در اجتهاد .', "۶۴ - به چند قلم :\nش ۱ نسخ ، مقابله شده ."], [$part['entry_text'], $part['copy_text']]);
        $this->assertSame("مختلف الشیعة (فقه)\nاز : علامه حلی .", $this->read('ashnayi', $pages, '171', 337)['entry_text']);
        // the numbers alone, before the titles
        $list = [112 => "۱) رسالۀ فضائل قم ، از حاج شیخ عباس قمی .\n۲) کلیات سعدی . نستعلیق .\n۳) مجموعۀ دو رساله :\n۱ - مفتاح الغرر .\n۲ - صیغ العقود .\n۴) منطق فارسی ."];
        $this->assertSame('۲) کلیات سعدی . نستعلیق .', $this->read('ashnayi', $list, '2', 112)['entry_text']);
        $this->assertSame('۲ - صیغ العقود .', $this->read('ashnayi', $list, '3/2', 112)['entry_text']);
    }

    public function test_the_ordinal_of_a_treatise_in_the_faculty_of_law(): void
    {
        $text = '';
        foreach (range(1, 62) as $n) {
            $text .= "کتاب نخست\nاز ناشناس است .\n[$n - ب]\nنسخ سدۀ ۱۲ .\n۱۱۸گ ۱۸×۲۸ - ۲۰س۱۱×۲۱.\n";
        }
        $pages = [488 => $text, 489 => "المیراث\nاز محمدتقی هروی .\n[۹۵ - ج]\nشمارۀ دوم دفتر است و بخط نستعلیق .\nنفس الامر\nخواجۀ طوسی .\n[۹۵ - ج]\nشمارۀ سوم دفتر است و بخط نستعلیق ."];
        $this->assertSame("نفس الامر\nخواجۀ طوسی .", $this->read('tehran_adabiyat', $pages, '95/3 - ج', 489)['entry_text']);
        $this->assertSame("المیراث\nاز محمدتقی هروی .", $this->read('tehran_adabiyat', $pages, '95/2 - ج', 489)['entry_text']);
    }
}
