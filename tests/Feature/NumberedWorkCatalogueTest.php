<?php

namespace Tests\Feature;

use App\Sources\Extractors\NumberedWorkCatalogueExtractor as Numbered;
use Tests\TestCase;

/** The catalogue of the books Mishkat gave to the University of Tehran, vol. 3. */
class NumberedWorkCatalogueTest extends TestCase
{
    private const PAGES = [
        44 => "[۲۵] الحدود (رسالة فی ...) (عربی)\nاز شیخ رئیس است .\nآغاز : بسمله .\n[۲۷]\n۳۹۸ این نسخه شماره ۱ دفتری است که دارای ۳ رساله است .\nاندازه : ۱۳×۲۰\n[۲۸]\n۱۰۳۰ این نسخه شماره هیجدهم دفتر است .\n---\n۱ ـ پانوشت صفحه .",
        45 => "گ ۳ ب .\n[۲۶] حکمت (فارسی)\nکتابی است دیگر .\n[۲۹]\n۱۰۴۷\nاین نسخه بخط نسخ است .\n[۳۰-۳۱]\n۱۰۳۵ این دو نسخه شماره‌های ۳۵ و ۳۶ دفتر است .",
        46 => "[۲۷] گفتارها (فارسی)\nچند گفتار است :\n۱ ـ از مؤلف یکم .\nآغاز: یکم .\n[۳۲]\n۱۰۳۸ این نسخه شماره ۲ دفتر است .\n۲ ـ از مؤلف دوم .\nآغاز: دوم .\n[۳۳]\n۱۰۳۸ این نسخه شماره ۳ دفتر است .",
    ];

    private function read(string $shelfmark, int $page, array $hints = []): ?array
    {
        return app(Numbered::class)->extract(self::PAGES, $shelfmark, $page, $hints);
    }

    public function test_a_copy_takes_the_work_it_stands_under(): void
    {
        $copy = $this->read('398/1', 44);
        $this->assertSame("[۲۵] الحدود (رسالة فی ...) (عربی)\nاز شیخ رئیس است .\nآغاز : بسمله .", $copy['entry_text']);
        $this->assertSame("۳۹۸ این نسخه شماره ۱ دفتری است که دارای ۳ رساله است .\nاندازه : ۱۳×۲۰", $copy['copy_text']);

        // over the page's end, without the footnotes
        $this->assertSame("۱۰۳۰ این نسخه شماره هیجدهم دفتر است .\nگ ۳ ب .", $this->read('1030/18', 44)['copy_text']);
        $this->assertSame("۱۰۴۷\nاین نسخه بخط نسخ است .", $this->read('1047', 45)['copy_text']);
        $this->assertNull($this->read('399', 44));
    }

    public function test_the_treatise_is_told_by_its_number(): void
    {
        $this->assertStringContainsString('مؤلف یکم', $this->read('1038/2', 46)['entry_text']);
        $second = $this->read('1038/3', 46)['entry_text'];
        $this->assertStringStartsWith("[۲۷] گفتارها (فارسی)\n۲ ـ از مؤلف دوم", $second);
        $this->assertStringNotContainsString('مؤلف یکم', $second);

        $this->assertStringContainsString('این دو نسخه', $this->read('1035/36', 45, ['strict_part' => true])['copy_text']);
        $this->assertStringContainsString('این دو نسخه', $this->read('35/1035/2', 45, ['strict_part' => true])['copy_text']);
        // away from its page another treatise of the volume is not taken
        $this->assertNull($this->read('1030/7', 44, ['strict_part' => true]));
    }

    public function test_a_treatise_out_of_the_long_account_of_a_volume(): void
    {
        $account = str_repeat("درین رساله از چیزهای بسیار سخن رفته است .\n", 60);
        $pages = [500 => "[۲۰۱۹ - ۲۰۲۲] رساله‌های عرفانی (فارسی)\n۱ ـ رسالۀ یکم\n{$account}۲ ـ رسالۀ دوم\n{$account}۳ ـ رسالۀ سوم\n{$account}[۲۲۰۰]\n۱۲۵۷ این نسخه بخط نسخ است ."];
        $entry = app(Numbered::class)->extract($pages, '1257/2', 500)['entry_text'];
        $this->assertStringStartsWith("[۲۰۱۹ - ۲۰۲۲] رساله‌های عرفانی (فارسی)\n۲ ـ رسالۀ دوم", $entry);
        $this->assertStringNotContainsString('رسالۀ سوم', $entry);
        // a number the account does not list gets the whole of it
        $this->assertStringContainsString('رسالۀ یکم', app(Numbered::class)->extract($pages, '1257/9', 500)['entry_text']);
    }
}
