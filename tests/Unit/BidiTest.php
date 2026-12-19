<?php

namespace Tests\Unit;

use App\Support\Bidi;
use PHPUnit\Framework\TestCase;

/** A left-to-right code inside right-to-left text keeps its order (the shelfmark «437(m)» showed as «(m)437») */
class BidiTest extends TestCase
{
    public function test_a_shelfmark_with_a_latin_letter_is_isolated_whole(): void
    {
        $this->assertSame("\u{2066}437(m)\u{2069}", Bidi::isolate('437(m)'));
        $this->assertSame("\u{2066}Or. 1234\u{2069}", Bidi::isolate('Or. 1234'));
    }

    public function test_a_shelfmark_of_digits_alone_and_an_isolated_one_are_left_as_they_are(): void
    {
        $this->assertSame('280/31', Bidi::isolate('280/31'));
        $this->assertNull(Bidi::isolate(null));
        $once = Bidi::isolate('437(m)');
        $this->assertSame($once, Bidi::isolate($once));
    }

    public function test_codes_in_a_sentence_are_isolated_one_by_one(): void
    {
        $this->assertSame("نسخۀ شمارۀ \u{2066}437(m)\u{2069} و \u{2066}12/3(b)\u{2069} ثبت شد.",
            Bidi::isolateCodes('نسخۀ شمارۀ 437(m) و 12/3(b) ثبت شد.'));
        $this->assertSame("جلدسازی — کتابخانۀ دولتی \u{2066}437(m)\u{2069}", Bidi::isolateCodes('جلدسازی — کتابخانۀ دولتی 437(m)'));
    }

    public function test_text_without_such_a_code_is_unchanged(): void
    {
        foreach (['شمارۀ نسخه «No. ۴۳۷ (m)» است.', 'رسالۀ ۲۸۰/۳۱', 'فنخا (ج ۶)', 'see https://fahares.net/m/63579'] as $text) {
            $this->assertSame($text, Bidi::isolateCodes($text));
        }
        $once = Bidi::isolateCodes('شمارۀ 437(m)');
        $this->assertSame($once, Bidi::isolateCodes($once));
    }

    public function test_a_double_number_is_laid_out_right_to_left_each_number_left_to_right(): void
    {
        $this->assertSame("\u{2067}\u{2066}6824/4\u{2069}-\u{2066}35/4\u{2069}\u{2069}", Bidi::pair('6824/4-35/4'));
        $this->assertSame("\u{2067}\u{2066}1050/2\u{2069} - \u{2066}6/140\u{2069}\u{2069}", Bidi::pair('1050/2 - 6/140'));
        $this->assertSame("\u{2067}\u{2066}980ض\u{2069}-\u{2066}6/70\u{2069}\u{2069}", Bidi::pair('980ض-6/70'));
        $this->assertSame("\u{2067}\u{2066}۶۸۲۴/۴\u{2069}-\u{2066}۳۵/۴\u{2069}\u{2069}", Bidi::pair('۶۸۲۴/۴-۳۵/۴'));
    }

    public function test_a_value_that_is_not_a_double_number_is_left_as_it_is(): void
    {
        foreach (['6824/4', '1-7865/ 53/75', '11/96-1 و 1996/3', '1: 7670/10-52', 'ع-2897', 'Ar 1-7', ''] as $value) {
            $this->assertSame($value, Bidi::pair($value));
        }
        $this->assertNull(Bidi::pair(null));
        $once = Bidi::pair('4106-21/26');
        $this->assertSame($once, Bidi::pair($once));
    }
}
