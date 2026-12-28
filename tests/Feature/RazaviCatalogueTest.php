<?php

namespace Tests\Feature;

use App\Sources\Extractors\RazaviCatalogueExtractor;
use Tests\TestCase;

/** The catalogue of the Astan-e Quds-e Razavi library. */
class RazaviCatalogueTest extends TestCase
{
    /** Vols 7 to 26: the number, the title and the shelfmark, each on its line. */
    private const HEADED = [
        99 => "۱۶۴\nالتهاب الاحزان\n(عربی)\nاز شیخ احمد بحرانی .\n(۲۶۱۴۱)\nآغاز: «بسمله، الحمد لله»\nنسخ، کاتب: نامعلوم، تاریخ کتابت: ۱۲۱۹ هـ .ق. ۱۶س،\n---\n۱. پانوشت صفحه.",
        100 => "۴۷گ ۲۲/۴×۱۶، فاقد جلد.\n۱۶۵\nالتهاب الاحزان\n(ض ۱۷۷۷۹)۲\nآغاز: مانند همان (۲۶۱۴۱)\nنستعلیق، ۲۰گ ۲۰×۱۵.\n۱۶۶\nمجموعه\n(۳۹۶۷)\nمشتمل است بر:\n۱ - عوامل\nارجوزه‌ای است .\nآغاز: «بسمله، احمدک»\n۲ - کتاب التصریف\nناظم آن همان است .\nآغاز: «بسمله، الحمد»\nنسخ، کاتب: نامعلوم، ۸۰ گ ۱۰×۱۷.",
        101 => "۱۶۷\nمغنی اللبیب\n(۱۷۷۷۹)\nنسخ، ۱۰گ ۲۰×۱۵.",
    ];

    /** Vols 4 and 6: the title beside the number, and the shelfmark at the end. */
    private const CLOSED = [
        60 => "۴۴۱ جام گیتی نما\nفارسی – مؤلف قاضی میر حسین میبدی . آغاز ( الحمد لله ) انجام ( تمام شد ) خط نسخ ۱۸ سطری - دارای ۲۷ برگ اندازه ۲۰ در ۱۰ - وقفی نائینی - « ۴۰۴ »\n۴۴۲ جام گیتی نما",
        61 => "فارسی - مکرر پیش - خط نستعلیق ۱۲ سطری - دارای ۳۰ برگ - وقفی نائینی « به بینید شماره ۶۶۱ حکمت ص ۳۹ » ( ۵۹۲۶ )\n۴۴۳ شرح تجرید\nعربی . خط نسخ ۲۱ سطری - دو نسخه - وقفی خواجه شیر احمد « ۲۱۸ » و « ۲۱۹ »",
    ];

    private function read(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        // a volume is read once for each set of pages
        return (new RazaviCatalogueExtractor)->extract($pages, $shelfmark, $page, $hints);
    }

    public function test_a_copy_is_the_entry_its_shelfmark_heads(): void
    {
        $copy = $this->read(self::HEADED, '26141', 99);
        $this->assertStringStartsWith('التهاب الاحزان', $copy['entry_text']);
        $this->assertStringStartsWith('(۲۶۱۴۱)', $copy['copy_text']);
        // over the page's end, without the footnotes
        $this->assertStringEndsWith('۴۷گ ۲۲/۴×۱۶، فاقد جلد.', $copy['copy_text']);
        $this->assertStringNotContainsString('پانوشت', $copy['entry_text'] . $copy['copy_text']);
        $this->assertSame([99, 164], [$copy['page_start'], $copy['entry_number']]);

        $this->assertNull($this->read(self::HEADED, '26142', 99));
    }

    public function test_a_private_shelfmark_is_told_from_the_plain_one(): void
    {
        $pages = [100 => self::HEADED[100] . "\n" . self::HEADED[101]];
        $this->assertSame(165, $this->read($pages, 'ض17779', 100)['entry_number']);
        $this->assertSame(167, $this->read($pages, '17779', 100)['entry_number']);
    }

    public function test_a_treatise_is_its_item_of_the_collected_volume(): void
    {
        $second = $this->read(self::HEADED, '3967/2', 100);
        $this->assertStringContainsString('کتاب التصریف', $second['entry_text']);
        $this->assertStringNotContainsString('ارجوزه', $second['entry_text']);
        $this->assertStringContainsString('۸۰ گ', $second['copy_text']);
        $this->assertNull($this->read(self::HEADED, '3967/9', 100, ['strict_part' => true]));
    }

    public function test_a_shelfmark_at_the_end_closes_its_entry(): void
    {
        $first = $this->read(self::CLOSED, '404', 60);
        $this->assertStringContainsString('میبدی', $first['entry_text']);
        $this->assertStringContainsString('۲۷ برگ', $first['copy_text']);
        $this->assertStringNotContainsString('۲۷ برگ', $first['entry_text']);
        $this->assertSame(441, $first['entry_number']);

        // the entry that goes over the page, whose reference to another entry is no shelfmark of it
        $second = $this->read(self::CLOSED, '5926', 60);
        $this->assertSame([442, 60, 61], [$second['entry_number'], $second['page_start'], $second['page_end']]);
        $this->assertNull($this->read(self::CLOSED, '661', 61));

        $this->assertSame(443, $this->read(self::CLOSED, '218', 61)['entry_number']);
        $this->assertSame(443, $this->read(self::CLOSED, '219', 61)['entry_number']);
    }
}
