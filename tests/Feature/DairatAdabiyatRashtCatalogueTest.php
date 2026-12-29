<?php

namespace Tests\Feature;

use App\Sources\Extractors\Extractors;
use Tests\TestCase;

/** The catalogues of the Center for the Great Islamic Encyclopaedia, the Faculty of Letters of Tehran, and Rasht and Hamadan. */
class DairatAdabiyatRashtCatalogueTest extends TestCase
{
    private function read(string $format, array $pages, string $shelfmark, int $page, string $title = ''): ?array
    {
        return Extractors::for($format)->extract($pages, $shelfmark, $page, ['title' => $title]);
    }

    public function test_a_copy_of_the_encyclopaedia_center_stands_below_its_work(): void
    {
        $pages = [
            100 => "خواص الاشیاء فارسی، طبیعی\nxavāss-ol-'ašyā'\nاز ناشناس.\nانجام: ... تمام شد...\n(۲)۲۷۴، شکسته نستعلیق، در مجموعه (گ ۷ر- ۱۸پ). شم ۶۶۵۰۰\n۷۰۴(۱۰)، نسخ، ۲۲۲ گ.\nشمۀ ۵۷۷۰۸\nکامل الصناعة\nعربی، پزشکی\nkāmil-uṣ-ṣinā‘a\nاز علی بن عباس.\n۷۵۸، نستعلیق تحریری.\nشم ۵۷۸۶۱\n(۶)۵۳۴/۱، تحریری پخته. شم ۶۶۴۰۰",
            101 => "جنگ فارسی، شعر\njong\nاز ناشناس.\n۵۶۱، ثلث خوش. دارای: ۱. خطبه، ۲. سخنان کوتاه عرفانی. شم ۹۰۰۰۱",
        ];
        $copy = $this->read('dairat', $pages, '274/2', 100);
        $this->assertSame(["خواص الاشیاء فارسی، طبیعی\nxavāss-ol-'ašyā'\nاز ناشناس.\nانجام: ... تمام شد...", '(۲)۲۷۴، شکسته نستعلیق، در مجموعه (گ ۷ر- ۱۸پ). شم ۶۶۵۰۰'], [$copy['entry_text'], $copy['copy_text']]);
        $this->assertSame("۷۰۴(۱۰)، نسخ، ۲۲۲ گ.\nشمۀ ۵۷۷۰۸", $this->read('dairat', $pages, '704/100', 100)['copy_text']);
        $this->assertNull($this->read('dairat', $pages, '704/10-عکسی', 100));
        $this->assertStringStartsWith("کامل الصناعة\nعربی، پزشکی", $this->read('dairat', $pages, '758', 100)['entry_text']);
        $this->assertStringStartsWith('(۶)۵۳۴/۱', $this->read('dairat', $pages, '1/534/6', 100)['copy_text']);
        // a treatise named in the account of a volume told as one, and one that is not
        $this->assertStringStartsWith('جنگ', $this->read('dairat', $pages, '561/2', 101, 'سخنان کوتاه عرفانی')['entry_text']);
        $this->assertNull($this->read('dairat', $pages, '561/8', 101, 'لوح محفوظ'));
        $this->assertNull($this->read('dairat', $pages, '274/3', 100, 'خواص الاشیاء'));
    }

    public function test_the_shelfmark_closes_an_account_of_the_faculty_of_letters(): void
    {
        $text = '';
        foreach (range(1, 62) as $n) {
            $text .= "کتاب نخست\nاز ناشناس است .\n[" . $n . " - ب]\nنسخ سدۀ ۱۲ .\n۱۱۸گ ۱۸×۲۸ - ۲۰س۱۱×۲۱.\n";
        }
        $pages = [10 => $text, 11 => "گلشن راز\nاز شبستری است .\n[۱۵ - ج]\nش۴دفتر(۱۳پ-۱۴ر) .\nحسنیه\nترجمه‌ایست از رساله‌ای عربی .\n[۵۵-د]\nنستعلیق سدۀ ۱۱ .\n۱۵۹گ ۱۲×۱۸ - ۱۴س۷×۱۲،\n[۵۶ - د]\nنسخ .\n۲۰گ ۱۲×۱۸ - ۱۴س۷×۱۲،"];
        $copy = $this->read('tehran_adabiyat', $pages, '15/4 - ج', 11);
        $this->assertSame(["گلشن راز\nاز شبستری است .", "[۱۵ - ج]\nش۴دفتر(۱۳پ-۱۴ر) ."], [$copy['entry_text'], $copy['copy_text']]);
        $this->assertNull($this->read('tehran_adabiyat', $pages, '15/4 - د', 11));
        $this->assertSame("حسنیه\nترجمه‌ایست از رساله‌ای عربی .", $this->read('tehran_adabiyat', $pages, '55 - د', 11)['entry_text']);
        // another copy of the same work
        $second = $this->read('tehran_adabiyat', $pages, '56 ـ د', 11);
        $this->assertSame(["حسنیه\nترجمه‌ایست از رساله‌ای عربی .", "[۵۶ - د]\nنسخ .\n۲۰گ ۱۲×۱۸ - ۱۴س۷×۱۲،"], [$second['entry_text'], $second['copy_text']]);
        // the volumes without bracketed shelfmarks
        $this->assertStringStartsWith('دیوان: حافظ', $this->read('tehran_adabiyat', [18 => "دیوان: حافظ ، ش ۴۵ ، نستعلیق ریز ."], '45 حکمت', 18, 'دیوان حافظ شیرازی')['entry_text']);
    }

    public function test_rasht_and_hamadan_have_collected_volumes_and_bracketed_shelfmarks(): void
    {
        $brackets = '';
        foreach (range(1, 8) as $n) {
            $brackets .= "کتاب دیگر [$n]\nاز ناشناس\n* نسخ .\n";
        }
        $pages = [
            1500 => "۴۵۵۴- شکسته‌نستعلیق ، وزیری ، دارای دوکتاب :\n۱- الحکمة المتعالیة : صدرای شیرازی .\n۲- شوارق الالهام : لاهیجی .\n(نسخ).\n۴۵۶۴ = نسخ ، دارای دورساله :\n۱- شرح تصریف : تفتازانی .",
            1766 => $brackets . "مفاتیح الشرایع [۷۶]\nازملامحسن فیض‌کاشانی\n* نسخ حاجی‌علی اکبر .\n[۷۷]\n* نسخ محمدکاظم .\nمجموعۀ [۸۱] - دارای دورساله :\n۱- حاشیة شرح الشمسیة: ملاعماد .\n۲- شرح دیباجه .\n* نسخ ، ۱۴۳ برگ .",
        ];
        $part = $this->read('rasht_hamedan', $pages, '4554/2', 1500);
        $this->assertSame(["۲- شوارق الالهام : لاهیجی .\n(نسخ).", '۴۵۵۴- شکسته‌نستعلیق ، وزیری ، دارای دوکتاب :'], [$part['entry_text'], $part['copy_text']]);
        $copy = $this->read('rasht_hamedan', $pages, '77', 1766);
        $this->assertSame(["مفاتیح الشرایع [۷۶]\nازملامحسن فیض‌کاشانی", '* نسخ محمدکاظم .'], [$copy['entry_text'], $copy['copy_text']]);
        $part = $this->read('rasht_hamedan', $pages, '81/1', 1766);
        $this->assertSame(['۱- حاشیة شرح الشمسیة: ملاعماد .', '* نسخ ، ۱۴۳ برگ .'], [$part['entry_text'], $part['copy_text']]);
        $this->assertNull($this->read('rasht_hamedan', $pages, '90', 1766, 'مفاتیح الشرایع'));
        $this->assertNull($this->read('rasht_hamedan', $pages, '77الف', 1766));
    }
}
