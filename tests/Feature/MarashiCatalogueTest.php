<?php

namespace Tests\Feature;

use App\Sources\Extractors\Extractors;
use App\Sources\Extractors\MarashiCatalogueExtractor;
use Tests\TestCase;

/** The Marashi catalogue from volume 28 on: each copy an entry, closed by its shelfmark. */
class MarashiCatalogueTest extends TestCase
{
    private const PAGES = [
        99 => "۱۲۹ رساله اثبات الواجب کلام، عربی.\nاز: نصیرالدین طوسی.\nآغاز: «الحمد للّه».",
        100 => "انجام: «و حسن توفیقه».\nگزارش نسخه: نوع خط: نستعلیق □ تعداد برگ: ۲ «از ۴۳ تا ۴۴».\n⇐ الذریعة، ج ۲، ص ۲۲۶.\n«شمارۀ ۱۱۰۷۰/۴ مجموعه»\n"
            . "۱۳۰ رساله تهلیلیّه عرفان، فارسی.\nاز: جلال‌الدین دوانی.\nگزارش متن: در چند فصل است:\n۲۴. فصل، در محاسن.\nاز آن جمله است.\n"
            . "گزارش نسخه: نوع خط: نسخ.\n« شمارۀ ۱۱۰۷۰/۵ مجموعه »\n---\n۱. پانوشت.",
        101 => "۱۳۱. ذخیرۀ خوارزمشاهی طبّ، فارسی\nاز: جرجانی.\nگزارش نسخه: *نوع خط: نسخ.\n⇦ الذّریعة: ۴۰۷/۱. «شمارۀ ۱۱۰۷۱»\n***\n"
            . "۱۳۲. رضوان الآملین\nاز: سیّد محمّد.\nبنگرید به نسخه شمارۀ «۱۷۲۳» در همین فهرست.\nگزارش نسخه: *نوع خط: نسخ.\nشمارۀ: «۱۱۱۰۷۲»[؟]",
    ];

    private function read(string $shelfmark, int $page, string $title = '', array $hints = []): ?array
    {
        return app(MarashiCatalogueExtractor::class)->extract(self::PAGES, $shelfmark, $page, ['title' => $title] + $hints);
    }

    public function test_the_source_has_its_reader(): void
    {
        $this->assertInstanceOf(MarashiCatalogueExtractor::class, Extractors::for('marashi'));
    }

    public function test_the_shelfmark_closes_the_entry_above_it(): void
    {
        $found = $this->read('11070/4', 99, 'اثبات الواجب');
        $this->assertStringStartsWith('۱۲۹ رساله اثبات الواجب', $found['entry_text']);
        $this->assertStringEndsWith('توفیقه».', $found['entry_text']);
        $this->assertStringStartsWith('گزارش نسخه', $found['copy_text']);
        $this->assertStringEndsWith('«شمارۀ ۱۱۰۷۰/۴ مجموعه»', $found['copy_text']);
        $this->assertSame([99, 100, 100, 129], [$found['page_start'], $found['page_end'], $found['shelfmark_page'], $found['entry_number']]);
        $this->assertEquals($found, $this->read('11070/4', 100, 'اثبات الواجب'));
        $this->assertNull($this->read('11070/4', 101, 'اثبات الواجب'));
    }

    public function test_a_numbered_line_of_the_text_is_no_title(): void
    {
        $found = $this->read('11070/5', 100, 'تهلیلیه');
        $this->assertStringStartsWith('۱۳۰ رساله تهلیلیّه', $found['entry_text']);
        $this->assertSame(130, $found['entry_number']);
        $this->assertStringNotContainsString('پانوشت', $found['copy_text']);
    }

    public function test_the_shelfmark_at_the_end_of_the_references_and_one_with_a_digit_too_many(): void
    {
        $this->assertSame(131, $this->read('11071', 101)['entry_number']);
        $this->assertSame(132, $this->read('11072', 101)['entry_number']);
        $this->assertNull($this->read('1723', 101));
    }

    public function test_a_treatise_the_print_does_not_count_needs_its_title(): void
    {
        $this->assertSame(131, $this->read('11071/2', 101, 'ذخیره خوارزمشاهی')['entry_number']);
        $this->assertNull($this->read('11071/2', 101, 'مفتاح العلوم'));
        $this->assertNull($this->read('11071/2', 101, 'ذخیره خوارزمشاهی', ['strict_part' => true]));
        $this->assertNull($this->read('11070/9', 100, 'تهلیلیه'));
    }
}
