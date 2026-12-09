<?php

namespace Tests\Unit;

use App\Support\Verses;
use PHPUnit\Framework\TestCase;

/** Fankha's verses in the records' fields set as poems when shown (backlog item 120) */
class VersesTest extends TestCase
{
    public function test_a_verse_is_parted_from_the_prose_around_it()
    {
        $this->assertSame([
            'آغاز منظومه: ',
            [['برون آمد از نافه آن مشکناب', 'کزان شد دماغ جهان عطر ناب']],
            'دری آمد',
        ], Verses::pieces('آغاز منظومه: برون آمد از نافه آن مشکناب××کزان شد دماغ جهان عطر ناب / دری آمد'));

        // a stop that ends the hemistich stays with it
        $this->assertSame([[['قبرت کجاست کو کفنت قاتل تو کیست', 'تا حشر درعزای تو میبایدم گریست.']], ' اللهم'],
            Verses::pieces('قبرت کجاست کو کفنت قاتل تو کیست ××تا حشر درعزای تو میبایدم گریست. اللهم'));
    }

    public function test_verses_on_lines_of_the_print_make_one_poem_and_a_stanza_ends_at_three_marks()
    {
        $this->assertSame([[['الف', 'ب'], ['ج', 'د']]], Verses::pieces('الف ×× ب / ج ×× د'));
        $this->assertSame([[['الف', 'ب'], ['ج', '']]], Verses::pieces('الف ×× ب ××× ج'));
        // «× ×» and a lone «×» between words are marks too
        $this->assertSame([[['بگو', 'هر چه می‌خواهی']]], Verses::pieces('بگو × × هر چه می‌خواهی'));
        $this->assertSame([[['ای سرور', 'این نظم']]], Verses::pieces('ای سرور×این نظم'));
    }

    public function test_sizes_and_guillemets_inside_a_hemistich_are_no_marks()
    {
        $this->assertSame(['اندازه: 21×30 سم'], Verses::pieces('اندازه: 21×30 سم'));
        $this->assertFalse(Verses::has('مربع (۳×۳)'));
        $this->assertSame([[['اگر چه «مقبل» دلخسته ذلیل توام', 'تو داخل شهدای و من دخیل توام']]],
            Verses::pieces('اگر چه «مقبل» دلخسته ذلیل توام ×× تو داخل شهدای و من دخیل توام'));
        // a quote of the poem alone loses its guillemets, and the stop after it ends the hemistich
        $this->assertSame(['در آن آمده: ', [['نو بر گلشن', 'زین چمن رنگین است.']]],
            Verses::pieces('در آن آمده: «نو بر گلشن ×× زین چمن رنگین است».'));
    }

    public function test_prose_between_two_hemistichs_parts_two_poems()
    {
        $this->assertSame([
            [['بود هر فلس', 'فتیلی شش نقیر است']],
            '» (32پ) و جای دیگر: ',
            [['آحاد به آحاد', 'ده بفکن']],
        ], Verses::pieces('بود هر فلس ×× فتیلی شش نقیر است» (32پ) و جای دیگر: آحاد به آحاد ×× ده بفکن'));
    }

    public function test_the_html_sets_the_poem_as_the_pages_do_with_no_line_break_around_it()
    {
        $this->assertSame(
            'بیت:<span class="book-poem" data-poem><span class="book-poem__h">سر &lt;بی&gt; عشق</span><span class="book-poem__h">به تن</span></span>پایان',
            (string) Verses::html("بیت:\nسر <بی> عشق ×× به تن\nپایان")
        );
        $this->assertSame('نثر &amp; نثر', (string) Verses::html('نثر & نثر'));
    }
}
