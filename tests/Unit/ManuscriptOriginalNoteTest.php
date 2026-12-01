<?php

namespace Tests\Unit;

use App\Models\Manuscript;
use App\Models\SourceEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Step 14.483 (backlog item 71): the photograph's mother as the catalogue names it, in each spelling Fankha uses */
class ManuscriptOriginalNoteTest extends TestCase
{
    public static function notes(): array
    {
        return [
            'نسخه اصل' => ["قم؛ مرکز احیاء؛ شماره نسخه: 1072\nنسخه اصل: کتابخانه فیض الله افندی - ترکیه 1662؛ خط: نسخ", 'کتابخانه فیض الله افندی - ترکیه 1662'],
            'نسخه اصلی' => ['نسخه اصلی: کتابخانه واتیکان رم 933؛ خط: نسخ معرب [عکسی ف: 1-2]', 'کتابخانه واتیکان رم 933'],
            'نسخه‌های اصل' => ['نسخه‌های اصل: ترکیه نسخه جارالله شماره 1667', 'ترکیه نسخه جارالله شماره 1667'],
            'نسخ اصل' => ['نسخ اصل: کتابخانه نمازی - خوی 546؛ خط: نسخ', 'کتابخانه نمازی - خوی 546'],
            'سخه اصل (OCR)' => ["آغاز: …\nسخه اصل: کتابخانه واتیکان-رم 913؛ خط: نسخ", 'کتابخانه واتیکان-رم 913'],
            'اصل at a line start' => ["آغاز: …\nاصل: کتابخانه ملک، تهران؛ کا: ملک", 'کتابخانه ملک، تهران'],
            'اصل نسخه' => ['اصل نسخه: مینوی ش 144؛ بی‌کا', 'مینوی ش 144'],
            'همان نسخه بالا' => ['نسخه اصلی: همان نسخه بالا [عکسی ف: 1-27]', null],
            'اصل inside a sentence' => ['خط: نسخ؛ در پایان آمده که اصل آن را در شب سه شنبه نوشت', null],
            'حاصل: is not اصل:' => ['خط: نسخ؛ حاصل: سخنی دیگر', null],
        ];
    }

    #[DataProvider('notes')]
    public function test_the_original_is_read_in_each_spelling(string $text, ?string $expected)
    {
        $copy = new Manuscript;
        $copy->setRelation('fankhaEntry', (new SourceEntry)->forceFill(['copy_text' => $text]));

        $this->assertSame($expected, $copy->original_note);
    }
}
