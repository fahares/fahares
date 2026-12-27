<?php

namespace Tests\Feature;

use App\Sources\Extractors\LeadingShelfmarkCatalogueExtractor as Leading;
use Tests\TestCase;

/** The University of Tehran catalogue, vols 16 and 17, and its catalogue of microfilms, vols 1 to 3. */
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
}
