<?php

namespace Tests\Unit;

use App\Statements\Value;
use App\Statements\ValueKey;
use App\Statements\ValueType;
use App\Support\DateSpan;
use PHPUnit\Framework\TestCase;

/**
 * Step 14.792 (backlog item 206): the key that puts attestations of one value behind one statement.
 */
class ValueKeyTest extends TestCase
{
    public function test_a_recognised_name_is_keyed_by_its_entity_and_a_bare_one_by_its_spelling(): void
    {
        $this->assertSame('e:7', ValueKey::of(Value::name('محمد بن علی', 7)));
        $this->assertSame('e:7', ValueKey::of(Value::name('ابن علی', 7)));
        $this->assertSame('n:محمدبنعلی', ValueKey::of(Value::name('  محمد  ابن علي ')));
        $this->assertSame('e:7', ValueKey::of(Value::name('محمد بن علی')->withEntity(7)));
        $this->assertSame('n:محمدبنعلی', ValueKey::of(Value::name('محمد بن علی', 7)->withEntity(null)));
    }

    public function test_each_type_has_its_own_keys(): void
    {
        $this->assertSame('e:12', ValueKey::of(Value::entity(12)));
        $this->assertSame('t:1245/2', ValueKey::of(Value::text('۱۲۴۵/۲')));
        $this->assertSame('w:نستعلیق', ValueKey::of(Value::term('نستعليق')));
        $this->assertSame('#:120', ValueKey::of(Value::number(120)));
        $this->assertSame('#:17.5', ValueKey::of(Value::number('17.50')));
        $this->assertSame('flag', ValueKey::of(Value::flag()));
        $this->assertSame('d:1085,1085,,,', ValueKey::of(Value::date(new DateSpan(1085, 1085))));
        $this->assertSame('d:1201,1300,,,between', ValueKey::of(Value::date(new DateSpan(1201, 1300, DateSpan::BETWEEN))));
        $this->assertNotSame(ValueKey::of(Value::text('نسخ')), ValueKey::of(Value::term('نسخ')));
    }

    public function test_a_structured_value_is_keyed_whatever_the_order_of_its_parts(): void
    {
        $this->assertSame(
            ValueKey::of(Value::structured(['height' => 21, 'width' => 14])),
            ValueKey::of(Value::structured(['width' => 14, 'height' => 21])),
        );
        $this->assertNotSame(
            ValueKey::of(Value::structured([15, 17])),
            ValueKey::of(Value::structured([17, 15])),
        );
    }

    public function test_qualifiers_are_part_of_the_claim_and_the_order_is_not(): void
    {
        $scribe = Value::name('زید', 7);

        $this->assertSame('e:7|part=1-50', ValueKey::of($scribe, ['part' => '۱-۵۰']));
        $this->assertSame('e:7|part=1-50|role_label=محرر', ValueKey::of($scribe, ['role_label' => 'محرر', 'part' => '1-50']));
        $this->assertSame('e:7', ValueKey::of($scribe, ['order' => 2, 'part' => null, 'label' => '']));
        $this->assertNotSame(ValueKey::of($scribe), ValueKey::of($scribe, ['part' => '1-50']));
    }

    public function test_a_long_key_is_cut_and_still_tells_two_values_apart(): void
    {
        $long = str_repeat('محمد بن ', 60);
        $a = ValueKey::of(Value::name($long . 'علی'));
        $b = ValueKey::of(Value::name($long . 'حسن'));

        $this->assertSame(190, mb_strlen($a));
        $this->assertNotSame($a, $b);
        $this->assertSame($a, ValueKey::of(Value::name($long . 'علی')));
    }

    public function test_a_value_fills_every_value_column(): void
    {
        $columns = Value::name('زید', 7, 'ar')->columns();

        $this->assertSame(7, $columns['value_entity_id']);
        $this->assertSame('زید', $columns['value_text']);
        $this->assertSame('ar', $columns['value_lang']);
        $this->assertNull($columns['value_term']);
        foreach (ValueType::cases() as $type) {
            $this->assertSame([], array_diff($type->columns(), [...array_keys($columns), 'value_text_id']), $type->value);
        }
        $this->assertSame(1085, Value::date(new DateSpan(1085, 1090, DateSpan::SPAN))->columns()['value_from']);
    }
}
