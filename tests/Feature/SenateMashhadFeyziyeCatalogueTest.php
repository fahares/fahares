<?php

namespace Tests\Feature;

use App\Sources\Extractors\Extractors;
use Tests\TestCase;

/** The catalogues of the Senate library, the Theology Faculty of Mashhad and the Feyziye school of Qom. */
class SenateMashhadFeyziyeCatalogueTest extends TestCase
{
    private function read(string $format, array $pages, string $shelfmark, int $page, string $title = '', array $hints = []): ?array
    {
        return Extractors::for($format)->extract($pages, $shelfmark, $page, ['title' => $title] + $hints);
    }

    public function test_a_senate_copy_is_described_before_its_work(): void
    {
        $pages = [
            73 => "۱۴۷\nنسخ سدۀ ۱۱ ، عنوان شنگرف (۱۴۲۹۰) .\nتفصیل وسائل الشیعة (عربی ـ فقه)\nازشیخ‌حر عاملی\n۱۴۸\nنستعلیق ۱۲۵۴، در۱۱۴ گ\n۱۴ س (۱۴۲۹۱)\nمجموعه ، دارای دو رساله (عربی ـ کلام)\n۱ـ الرسالة الخاقانیة: احسائی،۱ـ۵۴\n۲ـ الاعتقادات : مجلسی",
            74 => "۱۵۰و۱۴۹\nنستعلیق سدۀ ۱۲ (۱۴۲۹۲)\nشرف‌نامه (فارسی ـ لغت)\n۲۵۱ [؟]\nنسخ (۱۴۲۹۳)\nگلستان (فارسی ـ ادب)\n۱۵۲\nنسخ (۱۴۲۹۴)\nبوستان (فارسی ـ ادب)\n---\nپانوشت",
            90 => 'فهرست نام کتابها',
        ];
        $copy = $this->read('majlis_sena', $pages, '147', 73);
        $this->assertSame(["تفصیل وسائل الشیعة (عربی ـ فقه)\nازشیخ‌حر عاملی", 'نسخ سدۀ ۱۱ ، عنوان شنگرف (۱۴۲۹۰) .'], [$copy['entry_text'], $copy['copy_text']]);
        $part = $this->read('majlis_sena', $pages, '148/2', 73);
        $this->assertSame(['۲ـ الاعتقادات : مجلسی', "نستعلیق ۱۲۵۴، در۱۱۴ گ\n۱۴ س (۱۴۲۹۱)"], [$part['entry_text'], $part['copy_text']]);
        $this->assertSame('۲ـ الاعتقادات : مجلسی', $this->read('majlis_sena', $pages, '1/148/2', 73)['entry_text']);
        $this->assertSame('شرف‌نامه (فارسی ـ لغت)', $this->read('majlis_sena', $pages, '149', 74)['entry_text']);
        // «۲۵۱» between ۱۵۰ and ۱۵۲
        $this->assertSame('گلستان (فارسی ـ ادب)', $this->read('majlis_sena', $pages, '151', 74)['entry_text']);
        $this->assertSame('بوستان (فارسی ـ ادب)', $this->read('majlis_sena', $pages, '152', 74)['entry_text']);
    }

    public function test_the_second_senate_volume_has_the_number_on_the_line_of_the_description(): void
    {
        $pages = [91 => "۹۱۴ـ نسخ سدۀ ۱۳، در ۱۸۰ گ (۱۶۹۶۱)\nالواح (فارسی- فرق مذهبی)\n۹۱۵، نستعلیق سدۀ ۱۳، در ۹۱گ (۱۶۹۶۲)\nمناجات (عربی- ادعیه)\n۱۰۳- تلگراف سردار ملی"];
        $copy = $this->read('majlis_sena', $pages, '915', 91);
        $this->assertSame(["مناجات (عربی- ادعیه)\n۱۰۳- تلگراف سردار ملی", '۹۱۵، نستعلیق سدۀ ۱۳، در ۹۱گ (۱۶۹۶۲)'], [$copy['entry_text'], $copy['copy_text']]);
    }

    public function test_an_entry_of_mashhad_is_closed_by_its_shelfmark(): void
    {
        $pages = [181 => "۳۶۰\nشرح منظومه (عربی - حکمت)\nنسخه‌دیگری است .\nبخط نسخ ۱۷ سطری ، ۱۵۵گ .\n[شماره ۳۱۷]\n۳۶۱\nمجموعه ۲ رساله\n۱ـ طلب‌شفا : فارسی .\nنسخ ۱۲ سطری .\n۲ـ حساب : ازقوشچی .\nشکسته ۲۰ سطری ، ۳۰گ .\n[۳۱۸]\n۳۶۲\nزادالمعاد (دعا)\nنستعلیق . [۳۱۹]"];
        $copy = $this->read('mashhad_ilahiyat', $pages, '317', 181);
        $this->assertSame(["شرح منظومه (عربی - حکمت)\nنسخه‌دیگری است .", "بخط نسخ ۱۷ سطری ، ۱۵۵گ .\n[شماره ۳۱۷]", 360], [$copy['entry_text'], $copy['copy_text'], $copy['entry_number']]);
        $first = $this->read('mashhad_ilahiyat', $pages, '318/1', 181);
        $this->assertSame(["۱ـ طلب‌شفا : فارسی .\nنسخ ۱۲ سطری .", "شکسته ۲۰ سطری ، ۳۰گ .\n[۳۱۸]"], [$first['entry_text'], $first['copy_text']]);
        $this->assertSame('زادالمعاد (دعا)', $this->read('mashhad_ilahiyat', $pages, '319', 181)['entry_text']);
        $this->assertNull($this->read('mashhad_ilahiyat', $pages, '360', 181));
    }

    public function test_a_feyziye_copy_is_a_starred_line_or_a_collected_volume(): void
    {
        $pages = [91 => "حاشیه کشاف زمخشری (تفسیر)\nاز : میرسید شریف جرجانی .\n○ ش ۱۱۴۲ ، نسخ سید محمد ،\n۱۶۰ گ ۲۲ س .\n○ ش ۱۸۵۳ ، نستعلیق ۱۰۵۴ .\nحاشیه محاکمات (فلسفه)\n○ ش ۱۲۵۱ ، نستعلیق ."];
        $copy = $this->read('feyziye', $pages, '1853', 91, 'حاشیة الکشاف');
        $this->assertStringStartsWith('حاشیه کشاف زمخشری', $copy['entry_text']);
        $this->assertStringEndsWith('ش ۱۸۵۳ ، نستعلیق ۱۰۵۴ .', $copy['copy_text']);

        $lines = '';
        foreach (range(1, 70) as $n) {
            $lines .= strtr((string) (1000 + $n), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'])
                . ($n === 5 ? 'ف ع۱: ۴۲۶' : '') . "\n۱- مشاعر .\n۲ـ رساله در حدوث عالم .\n○ نسخ ، ۲۳۰گ .\n";
        }
        $part = $this->read('feyziye', [52 => $lines], '1005/2', 52);
        $this->assertSame(['۲ـ رساله در حدوث عالم .', '○ نسخ ، ۲۳۰گ .', 1005], [$part['entry_text'], $part['copy_text'], $part['entry_number']]);
    }
}
