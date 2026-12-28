<?php

namespace Tests\Feature;

use App\Sources\Extractors\LeadingShelfmarkCatalogueExtractor as Leading;
use Tests\TestCase;

/** The University of Tehran catalogue, vols 8 to 13, 16, 17 and 20, and its catalogue of microfilms, vols 1 to 3. */
class LeadingShelfmarkCatalogueTest extends TestCase
{
    /** Vol. 16: the copy in the line of the number, the work under it. */
    private const COPY_FIRST = [
        40 => "* ۶۵۷۳ ، نسخ در ۱۲۷۱، ۹۰گ ۱۵×۲۱، کاغذ فرنگی، جلد تیماج .\nکتاب نخست: مؤلف نخست .\nآغاز: بسمله .\n"
            . "* ۶۵۷۴، نستعلیق سدۀ ۱۱، عنوان شنگرف، ۱۲۰گ ۱۲×۱۸ .\nمجموعه\n۱- رسالۀ یکم: مؤلف دوم (۱-۲۰).\n۲- رسالۀ دوم (۲۱-۴۰).",
        41 => "۳- رسالۀ سوم (۴۱-۶۰).\n* ۶۵۷۵، نسخ ۱۲۰۰، در آغاز آن آمده که این نسخه را\nکاغذ سپاهانی، جلد مقوایی، ربعی .\nکتاب چهارم: مؤلف سوم .\nانجام: والسلام .",
        42 => "* ۶۰۷۹، نستعلیق، ۲۰۰گ .\nمجموعه\n۱- پنج گنج: نظامی .\n۴- اسکندرنامه: نظامی .",
    ];

    /** Microfilms 2 and 3: the title with the number; the photographs are numbered anew, and 7941 is a misprint of 7141. */
    private const TITLE_FIRST = [
        10 => "* ف ۳۴۷۸ ـ ترجمۀ حال قاآنی\nاز روی اصل، ۹ برگ .\n* ف ۳۴۷۹ و ۳۴۸۰ ـ دیوان دوم\nنستعلیق .\n۳۴۸۱ تا ۳۴۸۳، کتاب سوم: مؤلف سوم\n* مجلس ۱۲۰۴ .",
        11 => "* ف ۳۴۸۴ ـ مجموعه\n۱ـ رسالۀ یکم .\n۲ـ رسالۀ دوم .",
        12 => "فهرست عکسها\n۱ ، مجموعه ایاصوفیا، دارای:\n۱- الهی نامه .\n۲- ده پند .\n۱۳و۳۲، کتاب پنجم: مؤلف پنجم .\n۷۱۱۷، کتاب ششم .\n۷۹۴۱، امثال و حکم .\n۷۱۴۳، کتاب هفتم .\n۷۱۴۵، کتاب هشتم .",
    ];

    /** Microfilms 1: the films under their works, then the collected volumes. */
    private const BY_WORK = [
        58 => "تاریخ نخست : مؤلف نخست .\n* ف ۱۹۸۱ ، کتابخانۀ ملک ش ۳۸۹۰ در ۲۸۰ گ .\nچنین است فهرست آن :\n۱- باب یکم .\n* ف ۱۹۸۲ و ۱۹۸۳، پاریس .\nتاریخ دوم : مؤلف دوم .\n* ف ۲۹۷ (ج ۱) و ۲۹۸ (ج ۲) و ۲۹۹ (ج ۳)، سلیمانیه .",
        440 => "مجموعه : ف ۳۷۳، ایاصوفیا ۱۸۳۸، دارای :\n۱- رسالۀ یکم .\n۵ تا ۸- فال نامه‌ها .\n۹- رسالۀ نهم .\nمجموعه : ۸۴۹، پاریس، دارای :\n۱- رسالۀ دیگر .",
        441 => "مجموعه : ف ۳۷۵، پاریس، دارای :\n۱- کتاب یکم .\nمجموعه : ف ۳۷۶ و ۳۷۷، پاریس، دارای :\n۱- کتاب پنجم .",
    ];

    private function read(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        return app(Leading::class)->extract($pages, $shelfmark, $page, $hints);
    }

    public function test_the_line_of_the_number_is_the_copy_and_the_lines_under_it_the_work(): void
    {
        $first = $this->read(self::COPY_FIRST, '6573', 40);
        $this->assertSame("کتاب نخست: مؤلف نخست .\nآغاز: بسمله .", $first['entry_text']);
        $this->assertStringStartsWith('* ۶۵۷۳ ، نسخ', $first['copy_text']);
        $this->assertSame([40, null], [$first['page_start'], $first['page_end']]);

        // the description runs on over the line's end only with the page
        $this->assertStringNotContainsString('والسلام', $this->read(self::COPY_FIRST, '6575', 41)['copy_text']);
        $this->assertNull($this->read(self::COPY_FIRST, '6599', 40));
    }

    public function test_a_treatise_comes_with_the_head_of_its_volume_and_from_its_own_page(): void
    {
        $treatise = $this->read(self::COPY_FIRST, '6574/2', 40);
        $this->assertSame("مجموعه\n۲- رسالۀ دوم (۲۱-۴۰).", $treatise['entry_text']);
        $this->assertStringContainsString('۱۲۰گ', $treatise['copy_text']);
        $this->assertSame(41, $this->read(self::COPY_FIRST, '6574/3', 41)['page_start']);

        // «۱/۶۰۷۹/۴»: the number stands between the volume and the treatise
        $this->assertStringContainsString('اسکندرنامه', $this->read(self::COPY_FIRST, '1/6079/4', 42)['entry_text']);
    }

    public function test_a_number_with_its_title_is_all_entry(): void
    {
        $film = $this->read(self::TITLE_FIRST, '3478-ف', 10);
        $this->assertStringStartsWith('* ف ۳۴۷۸ ـ ترجمۀ حال قاآنی', $film['entry_text']);
        $this->assertSame('', (string) $film['copy_text']);
        $this->assertStringContainsString('دیوان دوم', $this->read(self::TITLE_FIRST, '3480-ف', 10)['entry_text']);
        $this->assertStringContainsString('کتاب سوم', $this->read(self::TITLE_FIRST, '1204 و 3482-ف', 10)['entry_text']);
        $this->assertStringContainsString('رسالۀ دوم', $this->read(self::TITLE_FIRST, '3484/2-ف', 11)['entry_text']);
    }

    public function test_the_photographs_are_numbered_from_one_and_a_misprint_is_read_by_its_neighbours(): void
    {
        $this->assertStringContainsString('ده پند', $this->read(self::TITLE_FIRST, '1/2-عکس', 12)['entry_text']);
        $this->assertStringContainsString('کتاب پنجم', $this->read(self::TITLE_FIRST, '32-عکس', 12)['entry_text']);
        $this->assertStringContainsString('امثال', $this->read(self::TITLE_FIRST, '7141-عکس', 12)['entry_text']);
        $this->assertSame('۷۱۱۷، کتاب ششم .', $this->read(self::TITLE_FIRST, '7117-عکس', 12)['entry_text']);
    }

    public function test_a_film_is_read_with_the_work_it_stands_under(): void
    {
        $film = $this->read(self::BY_WORK, '1981-ف', 58);
        $this->assertStringStartsWith('تاریخ نخست : مؤلف نخست .', $film['entry_text']);
        $this->assertStringContainsString('باب یکم', $film['entry_text']);
        $this->assertSame('* ف ۱۹۸۱ ، کتابخانۀ ملک ش ۳۸۹۰ در ۲۸۰ گ .', $film['copy_text']);

        // another film of the same work, and the volumes of one film each
        $this->assertSame('تاریخ نخست : مؤلف نخست .', $this->read(self::BY_WORK, '1983-ف', 58)['entry_text']);
        $this->assertSame('تاریخ دوم : مؤلف دوم .', $this->read(self::BY_WORK, '299-ف', 58)['entry_text']);
    }

    public function test_a_collected_film_with_or_without_its_letter_gives_its_treatises(): void
    {
        $range = $this->read(self::BY_WORK, '373/6-ف', 440);
        $this->assertStringContainsString('فال نامه‌ها', $range['entry_text']);
        $this->assertStringNotContainsString('رسالۀ نهم', $range['entry_text']);
        $this->assertStringContainsString('رسالۀ دیگر', $this->read(self::BY_WORK, '849/1-ف', 440)['entry_text']);
        $this->assertStringContainsString('کتاب پنجم', $this->read(self::BY_WORK, '377/1-ف', 441)['entry_text']);
    }

    /** Vols 8 to 13: the number alone, the copy with its measures, the work; 1062 is a misprint of 1602. */
    private const ALONE = [
        198 => "۱۵۹۹\nنسخ .\nکتاب پیشین\n۱۶۰۰\nنسخ سدۀ ۱۱ .\n۱۵س ۶×۱۲ ، ۹۰گ ۱۲×۱۸ ، کاغذ فرنگی ـ جلد مقوا .\n۱۶۰۱\nنستعلیق سدۀ ۱۲ .\n۱۸س ۶×۱۶ ، ۱۵۶گ ۱۲×۲۱ ، کاغذ سپاهانی ـ جلد تیماج .\nکتاب یکم\nشرحی است از مؤلف یکم .",
        199 => "۱۰۶۲\nنستعلیق ۱۰۸۸ .\n۱۹س ۵×۱۶ ، ۲۴۷گ ۱۴×۲۵ ، کاغذ سپاهانی .\nکتاب دوم\n۱۶۰۳\nنسخ ۱۲۶۲ .\n۲۱س ۹×۱۵ ، ۱۹۵گ ۱۶×۲۲ ، کاغذ فرنگی .\nمجموعه\n۱ـ رسالۀ یکم (۱-۲۰) .",
        200 => 'آغاز کتاب دیگر ش ۱۴۱۷',
        201 => "۲ـ رسالۀ دوم (۲۱-۴۰) .\n۱۶۰۴/۱\nنسخ سدۀ ۱۱ (ج۱) .\n۲۱س ۱۱×۱۸ ، ۴۸۹گ ۱۷×۲۶ ، کاغذ سپاهانی .\n۱۶۰۴/۲\nنسخ سدۀ ۱۲ (ج۲) .\n۲۱س ۱۱×۱۸ ، ۴۷۴گ ۱۷×۲۶ ، کاغذ فرنگی .\nکتاب پنجم",
        202 => "۱۶۰۵\nبهمان خط و کاغذ .\nکتاب ششم\nخط مؤلف ش ۱۶۰۶\n۱۶۰۶\nنسخ ۱۱۰۰ .\n۲۰س ۱۱×۱۸ ، ۷۴گ ۱۷×۲۶ ، کاغذ فرنگی .\nخط مؤلف ش ۱۶۰۶\n۱۶۰۶\nکتاب هفتم\n۱۶۰۷\nنسخ .\n۲۰س ۱۱×۱۸ ، ۷۴گ ۱۷×۲۶ ، کاغذ فرنگی .\nکتاب هشتم",
    ];

    /** Vol. 20: the number in brackets, the work, and the copy last. */
    private const COPY_LAST = [
        119 => "(۱۰۶۶۴)\nکتاب الف\n(۱۰۶۶۵)\nکتاب ب\n(۱۰۶۶۶)\nکتاب ج",
        120 => "(۱۰۶۶۷)\nکتاب یکم\nاز مؤلف یکم .\nآغاز: بسمله .\nنسخ محمد، ۱۲۰۰ .\n۹۰ برگ، ۱۵ سطر، ۱۲×۱۸ .\n(۱۰۶۶۸)\nکتاب دوم\nانجام: والسلام .\nنستعلیق، سدۀ ۱۳ .\n۴۰ برگ، ۲۰ سطر .",
        121 => "(۱۰۶۶۹)\nمجموعه\n۱. رسالۀ یکم (۱-۱۰)\n۲. رسالۀ دوم (۱۱-۲۰)\nنسخ، سدۀ ۱۲ .\n۲۰ برگ، ۱۷ سطر .\n(۱۰۶۷۰)\nکتاب د\n(۱۰۶۷۱)\nکتاب ه",
    ];

    public function test_a_number_alone_on_its_line_has_the_copy_and_then_the_work(): void
    {
        $copy = $this->read(self::ALONE, '1601', 198);
        $this->assertSame("کتاب یکم\nشرحی است از مؤلف یکم .", $copy['entry_text']);
        $this->assertStringEndsWith('جلد تیماج .', $copy['copy_text']);

        // two copies of one work: the first takes the work under the second, and keeps its own description
        $first = $this->read(self::ALONE, '1600', 198);
        $this->assertStringStartsWith('کتاب یکم', $first['entry_text']);
        $this->assertStringContainsString('جلد مقوا', $first['copy_text']);

        $this->assertStringStartsWith('کتاب ششم', $this->read(self::ALONE, '1605', 202)['entry_text']);
        $this->assertSame("۱۶۰۵\nبهمان خط و کاغذ .", $this->read(self::ALONE, '1605', 202)['copy_text']);
    }

    public function test_misprints_plates_halves_and_numbers_printed_twice(): void
    {
        $this->assertSame('کتاب دوم', $this->read(self::ALONE, '1602', 199)['entry_text']);
        $this->assertNull($this->read(self::ALONE, '1062', 199));

        // the caption of a plate between two treatises
        $this->assertStringNotContainsString('۱۴۱۷', $this->read(self::ALONE, '1603', 199)['entry_text']);
        $this->assertSame("مجموعه\n۲ـ رسالۀ دوم (۲۱-۴۰) .", $this->read(self::ALONE, '1603/2', 201)['entry_text']);

        $this->assertStringContainsString('(ج۱)', $this->read(self::ALONE, '1604/1', 201)['copy_text']);
        $this->assertStringContainsString('(ج۲)', $this->read(self::ALONE, '1604/2', 201)['copy_text']);
        $this->assertSame('کتاب پنجم', $this->read(self::ALONE, '1604/1', 201)['entry_text']);

        $twice = $this->read(self::ALONE, '1606', 202);
        $this->assertSame('کتاب هفتم', $twice['entry_text']);
        $this->assertStringContainsString('۷۴گ', $twice['copy_text']);
    }

    public function test_a_number_in_brackets_has_the_work_and_then_the_copy(): void
    {
        $copy = $this->read(self::COPY_LAST, '10667', 120);
        $this->assertSame("کتاب یکم\nاز مؤلف یکم .\nآغاز: بسمله .", $copy['entry_text']);
        $this->assertSame("نسخ محمد، ۱۲۰۰ .\n۹۰ برگ، ۱۵ سطر، ۱۲×۱۸ .", $copy['copy_text']);

        $treatise = $this->read(self::COPY_LAST, '10669/2', 121);
        $this->assertSame("مجموعه\n۲. رسالۀ دوم (۱۱-۲۰)", $treatise['entry_text']);
        $this->assertStringContainsString('۱۷ سطر', $treatise['copy_text']);
    }

    public function test_an_underscore_after_a_number_is_its_dash(): void
    {
        $pages = [42 => "* ۶۰۷۹، نستعلیق، ۲۰۰گ .\nمجموعه\n۱_ رسالۀ یکم (۱_۳۳) .\n۲_ رسالۀ دوم (۳۴_۷۵) .\n۳ـ رسالۀ سوم ."] + self::COPY_FIRST;
        $this->assertSame("مجموعه\n۲_ رسالۀ دوم (۳۴_۷۵) .", $this->read($pages, '6079/2', 42)['entry_text']);
    }
}
