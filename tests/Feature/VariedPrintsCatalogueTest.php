<?php

namespace Tests\Feature;

use App\Sources\Extractors\Extractors;
use App\Sources\Extractors\VariedCatalogueExtractor;
use Tests\TestCase;

/** The catalogues that name the shelfmark in words or in a place of their own, and those with a bracketed number (step 14.959). */
class VariedPrintsCatalogueTest extends TestCase
{
    /** @return array{0: ?string, 1: ?string}|null */
    private function read(array $pages, string $shelfmark, int $page, string $title = '', string $format = 'varied'): ?array
    {
        $copy = Extractors::for($format)->extract($pages, $shelfmark, $page, ['title' => $title]);

        return $copy ? [$copy['entry_text'], $copy['copy_text']] : null;
    }

    private function many(int $from, int $to, callable $text): string
    {
        return implode("\n", array_map($text, range($from, $to)));
    }

    private function assertFormat(string $format, array $pages): void
    {
        $this->assertSame($format, VariedCatalogueExtractor::format($pages));
    }

    public function test_a_record_names_its_shelfmark_in_words(): void
    {
        $row = [
            1 => $this->many(1, 105, fn ($n) => "شماره ردیف $n ثبت 5$n\nکتابی دیگر\nجلد : تیماج"),
            2 => "شماره ردیف ۶۴۱ ثبت ۱۶۹۵\nسی پاره\nکلام الله عربی\nجلد : تیماج مشکی ، عدد سطور ۱۴\nشماره ردیف ۶۴۲ ثبت ۱۷۰۰\nمجموعه\nف ۱ منطق\nاز ناشناس\nف ۲ حکمت\nاز دیگری\nجلد : تیماج",
        ];
        $this->assertFormat('row', $row);
        $this->assertSame(["شماره ردیف ۶۴۱ ثبت ۱۶۹۵\nسی پاره\nکلام الله عربی", 'جلد : تیماج مشکی ، عدد سطور ۱۴'], $this->read($row, '1695', 2));
        $this->assertStringStartsWith("ف ۱ منطق\nاز ناشناس", $this->read($row, '1700/1', 2)[0]);
        $this->assertStringNotContainsString('حکمت', $this->read($row, '1700/1', 2)[0]);
        $this->assertNull($this->read($row, '641', 2));

        $section = [
            1 => $this->many(1, 105, fn ($n) => "شماره میکروفیلم : $n\nشماره بخش : 5$n\nقرآن\nقرآن به خط نسخ"),
            2 => "شماره میکروفیلم : ۲ - ۱۲۰\nشماره بخش : ۳۶۴۰\nقرآن\nقرآن به خط نسخ بدون رقم سده ۱۰",
            // the table of the volume is not its last copy
            3 => "شماره بخش | نام کتاب | تاریخ تحریر | نام مولف\n" . $this->many(1, 15, fn ($n) => "36$n | قرآن | سده ۱۰ | -"),
        ];
        $this->assertSame(["شماره میکروفیلم : ۲ - ۱۲۰\nشماره بخش : ۳۶۴۰\nقرآن", 'قرآن به خط نسخ بدون رقم سده ۱۰'], $this->read($section, '3640', 2));
    }

    public function test_a_record_has_its_shelfmark_in_a_place_of_its_own(): void
    {
        $shelved = [
            1 => $this->many(1, 105, fn ($n) => "$n\nکتابی دیگر\n(" . (500 + $n) . ")\nخط نسخ ۲۰ سطری"),
            2 => "۱۰۶\nفصول الغرویه\n(۱۸۰)\nمانند قبل.\nخط نسخ ۲۹ سطری، کاتب: سیدهاشم\n۱۰۷\nکافی\n(۴۲۹)\nخط نسخ ۲۹ سطری",
        ];
        $this->assertFormat('shelved', $shelved);
        $this->assertSame(["۱۰۶\nفصول الغرویه\n(۱۸۰)\nمانند قبل.", 'خط نسخ ۲۹ سطری، کاتب: سیدهاشم'], $this->read($shelved, '180', 2));

        $abridged = [
            1 => $this->many(300, 404, fn ($n) => "$n\nدیوان دیگر\nت.ک. ندارد\nج . تیماج"),
            2 => "۴۰۵\nدیوان معزی شعر فارسی\nاز : امیر معزی\nآغاز : ستاره سجده برد\nج. تیماج زرد ، ص . ۲۴۸",
        ];
        $this->assertSame(["۴۰۵\nدیوان معزی شعر فارسی\nاز : امیر معزی\nآغاز : ستاره سجده برد", 'ج. تیماج زرد ، ص . ۲۴۸'], $this->read($abridged, '405', 2));

        $library = [
            1 => $this->many(1, 205, fn ($n) => "($n)\nکتابی دیگر\nجلد تیماج. نمرۀ کتابخانه (" . (3000 + $n) . ')'),
            2 => "(۲۰۶)\nحاشیه شیخ بهائی بر تفسیر بیضاوی\nاین نسخه بخط نستعلیق است.\nجلد تیماج. کاغذ سمرقندی.\nقطع ربعی. نمرۀ کتابخانه (۲۰۹۹)",
        ];
        $this->assertFormat('library', $library);
        $this->assertSame(["(۲۰۶)\nحاشیه شیخ بهائی بر تفسیر بیضاوی\nاین نسخه بخط نستعلیق است.", "جلد تیماج. کاغذ سمرقندی.\nقطع ربعی. نمرۀ کتابخانه (۲۰۹۹)"], $this->read($library, '2099', 2, format: 'sepahsalar'));
    }

    public function test_the_copies_stand_below_their_work(): void
    {
        $shown = [
            1 => $this->many(1, 205, fn ($n) => "کتابی دیگر (فقه، عربی)\nاز ناشناس\n* ش 5{$n}، وزیری."),
            2 => "شرائع الاسلام (فقه، عربی)\nاز محقّق حلّی\n* ش ۱۳۸۸، وزیری، تحریر ۱۱۱۴.\n* ش ۶۹، رحلی، تحریر ۱۱۱۶.\nشرح لمعه (فقه، عربی)\n* ش ۷۰، رحلی.",
        ];
        $work = "شرائع الاسلام (فقه، عربی)\nاز محقّق حلّی";
        $this->assertFormat('shown', $shown);
        $this->assertSame([$work, '* ش ۱۳۸۸، وزیری، تحریر ۱۱۱۴.'], $this->read($shown, '1388', 2));
        $this->assertSame([$work, '* ش ۶۹، رحلی، تحریر ۱۱۱۶.'], $this->read($shown, '69', 2));

        $dashed = [
            1 => $this->many(1, 105, fn ($n) => "کتابی دیگر (فقه ـ عربی)\nاز: ناشناس\n" . (500 + $n) . ' - این نسخه در قرن ۱۳ نوشته شده.'),
            2 => "حاشیه بر ارشاد الاذهان (فقه ـ عربی)\nاز: فخرالدین\n۳۲۹ - این نسخه را فضل‌الله بن سیف نوشته، خط نسخ.\n۲۶۳ برگ، ۲۶/۵×۱۶.\nهدیة النملة (عقاید ـ عربی)\nاز: همدانی\n۲۱۰ - این نسخه را مؤلف نوشته، خط نسخ.\n۴۷ برگ، ۱۶/۵×۱۰.",
            3 => "فهرست الفبائی کتابهای معرفی شده\nاثبات امامت ..... ۱۱۰\n" . $this->many(1, 20, fn ($n) => "کتاب دیگر ..... $n"),
        ];
        $this->assertFormat('dashed', $dashed);
        $this->assertSame(["حاشیه بر ارشاد الاذهان (فقه ـ عربی)\nاز: فخرالدین", "۳۲۹ - این نسخه را فضل‌الله بن سیف نوشته، خط نسخ.\n۲۶۳ برگ، ۲۶/۵×۱۶."], $this->read($dashed, '329', 2));
        // the last copy ends before the index
        $this->assertSame("۲۱۰ - این نسخه را مؤلف نوشته، خط نسخ.\n۴۷ برگ، ۱۶/۵×۱۰.", $this->read($dashed, '210', 2)[1]);

        $ended = [
            1 => $this->many(1, 405, fn ($n) => "کتابی دیگر : ناشناس\n* نسخ ، خشتی (" . (500 + $n) . ')'),
            2 => "روضة المتقین : محمد تقی مجلسی\n* نستعلیق سدۀ ۱۱ ، خشتی (۳۰)\nرضوان الآملین : شهشهانی\n* نسخ خوش ، وزیری ، جلد\nیکم است ومیرسد به اوامر (۲۵)",
        ];
        $this->assertFormat('ended', $ended);
        $this->assertSame(['روضة المتقین : محمد تقی مجلسی', '* نستعلیق سدۀ ۱۱ ، خشتی (۳۰)'], $this->read($ended, '30', 2));
        $this->assertSame(['رضوان الآملین : شهشهانی', "* نسخ خوش ، وزیری ، جلد\nیکم است ومیرسد به اوامر (۲۵)"], $this->read($ended, '25', 2));
    }

    public function test_the_number_of_a_copy_stands_in_brackets_and_begins_anew_in_each_library(): void
    {
        $library = fn (string $title) => $this->many(1, 12, fn ($n) => "($n)\n$title $n (فقه - عربی)\nاز: ناشناس\n* نسخ، سدۀ ۱۳.\n۱۰گ، ۲۰س.");
        $pages = [
            1 => $library('کتاب نخست'),
            2 => $library('کتاب دوم'),
            3 => "فهرستها\n(۱)\nفهرست الفبائی کتابها\n" . $this->many(1, 20, fn ($n) => "کتاب دیگر $n"),
        ];
        $this->assertSame(["کتاب نخست 5 (فقه - عربی)\nاز: ناشناس", "* نسخ، سدۀ ۱۳.\n۱۰گ، ۲۰س."], $this->read($pages, '5', 1, format: 'bracket_headed'));
        $this->assertStringStartsWith('کتاب دوم 5', $this->read($pages, '5', 2, format: 'bracket_headed')[0]);
        $this->assertSame("* نسخ، سدۀ ۱۳.\n۱۰گ، ۲۰س.", $this->read($pages, '12', 2, format: 'bracket_headed')[1]);
        // one work under its numbers in each volume
        $this->assertStringStartsWith('کتاب دوم 7', $this->read($pages, '90عکسی و 7عکسی', 2, format: 'bracket_headed')[0]);
        $this->assertNull($this->read($pages, '13', 2, format: 'bracket_headed'));
    }

    public function test_majlis_vol_24_gives_the_copy_below_its_work_and_vol_3_is_still_told_by_its_leaves(): void
    {
        $below = [
            1 => $this->many(1, 205, fn ($n) => "کتابی دیگر (فقه - عربی)\nاز ناشناس\n$n\nاین نسخه به خط نسخ است."),
            2 => "جامع المقال (درایه - عربی)\nاز طریحی\n۷۱۶\nاین نسخه به خط نسخ بسطامی است.",
        ];
        $this->assertFormat('below', $below);
        $this->assertSame(["جامع المقال (درایه - عربی)\nاز طریحی", "۷۱۶\nاین نسخه به خط نسخ بسطامی است."], $this->read($below, '716', 2, format: 'shelfmark_headings'));

        $leaves = [
            1 => $this->many(800, 1010, fn ($n) => "دیوان دیگر\nاز شاعری دیگر\n$n\nاین نسخه بخط نسخ .\nشمارۀ برگها ۱۰۰ . شمارۀ دفتر 13$n"),
            2 => "برهان جامع\nتألیف سرابی\n۱۰۱۲\nاین نسخه بخط نستعلیق .\nشمارۀ برگها ۱۳۷ . شمارۀ دفتر ۱۴۰۶۲",
        ];
        $this->assertSame(["برهان جامع\nتألیف سرابی", "۱۰۱۲\nاین نسخه بخط نستعلیق .\nشمارۀ برگها ۱۳۷ . شمارۀ دفتر ۱۴۰۶۲"], $this->read($leaves, '1012', 2, format: 'shelfmark_headings'));
    }
}
