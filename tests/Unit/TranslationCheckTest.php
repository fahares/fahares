<?php

namespace Tests\Unit;

use App\Support\MachineTranslation\TranslationCheck;
use PHPUnit\Framework\TestCase;

/**
 * Step 14.709: the checks of mt:translate are those of faults() in scripts/dev/mt-translate. The cases were also run
 * through the script's Python function, which gave the same reasons.
 */
class TranslationCheckTest extends TestCase
{
    private const QUOTE = 'کتاب «الحدائق الناضرة في أحكام العترة الطاهرة» نوشته';

    private const LONG = 'این یک متن به‌اندازۀ کافی بلند است که شصت نویسه را رد کند و باز هم ادامه دارد';

    public function test_a_faithful_translation_passes(): void
    {
        $this->assertSame([], TranslationCheck::faults('در سال ۱۲۳۴ نوشته شد', 'كتب سنة ۱۲۳۴'));
        // ي and ك in a quoted title are allowed, and so is any run of white space
        $this->assertSame([], TranslationCheck::faults(self::QUOTE, 'كتاب «الحدائق الناضرة في أحكام العترة الطاهرة» كتبه'));
        $this->assertSame([], TranslationCheck::faults("x «ab\u{a0}cdefghijklmnopqrstuvwxyz1» y", 'x «ab cdefghijklmnopqrstuvwxyz1» y'));
        $this->assertSame([], TranslationCheck::faults(self::LONG, 'هذا نص طويل بما فيه الكفاية ليتجاوز ستين حرفا ويستمر أيضا '));
    }

    public function test_each_kind_of_fault_is_found(): void
    {
        $this->assertSame(['missing'], TranslationCheck::faults('متن', ''));
        $this->assertSame(['missing'], TranslationCheck::faults('متن', null));
        $this->assertSame(['missing'], TranslationCheck::faults('متن', "  \n"));
        $this->assertSame(['stop:refusal'], TranslationCheck::faults('متن ساده', 'نص بسيط', 'refusal'));
        $this->assertSame(['stop:max_tokens'], TranslationCheck::faults('متن ساده', 'نص بسيط', 'max_tokens'));
        $this->assertSame(['quote changed: الحدائق الناضرة في أحكام العترة الطاهرة'], TranslationCheck::faults(self::QUOTE, 'كتاب «الحدائق الناظرة» كتبه'));
        $this->assertSame(['numbers: -1234,۱۲۳۴ +5678', 'number added'], TranslationCheck::faults('در سال 1234 و 1234 و ۱۲۳۴ نوشته شد', 'كتب سنة 1234 و 5678'));
        $this->assertSame(['number added'], TranslationCheck::faults('نوشته شد در سال هفت', 'كتب سنة 7'));
        $this->assertSame(['number added', 'arabic-indic digits'], TranslationCheck::faults('نوشته شد', 'كتب ٣'));
        $this->assertSame(['latin added'], TranslationCheck::faults('نوشته شد', 'كتب Hello world'));
        $this->assertSame(['persian outside quotes: 5 words'], TranslationCheck::faults('نوشته شد', 'این است که آن را نوشته'));
        $this->assertSame(['length ratio 0.05'], TranslationCheck::faults(self::LONG, 'قصير'));
    }

    public function test_persian_words_inside_a_quotation_are_not_counted(): void
    {
        $fa = 'نوشته شد با «این است که آن را نیز نوشته است و می‌گوید»';
        $this->assertSame([], TranslationCheck::faults($fa, 'كتب «این است که آن را نیز نوشته است و می‌گوید» نيز نوشته'));
    }

    public function test_norm_and_outside_quotes(): void
    {
        $this->assertSame('کتاب ی ه', TranslationCheck::norm("  كتاب\n\tي  ة "));
        $this->assertSame('a   b   c', TranslationCheck::outsideQuotes('a «x» b "y" c'));
    }
}
