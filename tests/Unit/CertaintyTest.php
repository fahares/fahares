<?php

namespace Tests\Unit;

use App\Models\PersonPeriod;
use App\Models\WorkPerson;
use App\Support\Certainty;
use PHPUnit\Framework\TestCase;

/** The levels and hedge words of backlog item 18 (docs/plans/certainty-policy.md, step 14.756). */
class CertaintyTest extends TestCase
{
    public function test_each_hedge_word_says_its_level()
    {
        foreach (['؟', 'شاید', 'ممکن است', 'یکی از چند انتساب'] as $word) {
            $this->assertSame('doubtful', Certainty::of($word), $word);
        }
        foreach (['محتملاً', 'محتملا', 'احتمالاً', 'احتمالا', 'به احتمال قوی', 'ظاهراً', 'ظاهرا', 'گویا', 'منسوب به', 'به نظر می‌رسد'] as $word) {
            $this->assertSame('probable', Certainty::of($word), $word);
        }
        // any other hedge word is probable; none is no level
        $this->assertSame('probable', Certainty::of('به گمان'));
        $this->assertNull(Certainty::of(null));
        $this->assertNull(Certainty::of('  '));
    }

    public function test_a_dates_hedge()
    {
        $this->assertSame('محتملاً', Certainty::dateHedge('محتملاً قرن 11'));
        $this->assertSame('محتملاً', Certainty::dateHedge('محتملاًقرن11'));
        $this->assertSame('احتمالاً', Certainty::dateHedge('قرن 11 (احتمالاً)'));
        $this->assertSame('؟', Certainty::dateHedge('1050؟'));
        $this->assertNull(Certainty::dateHedge('قرن 11'));
        $this->assertNull(Certainty::dateHedge('شایدی'));
    }

    public function test_the_models_name_the_levels_as_certainty_does()
    {
        $this->assertSame(Certainty::LEVELS, WorkPerson::CERTAINTIES);
        $this->assertSame(array_diff_key(Certainty::LEVELS, [Certainty::CERTAIN => 0]), PersonPeriod::CERTAINTIES);
    }
}
