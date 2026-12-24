<?php

namespace Tests\Unit;

use App\Statements\Comparison;
use App\Statements\EntityOrNameRule;
use App\Statements\NameForm;
use App\Statements\Value;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Step 14.792 (backlog item 206): the comparison rule of a name. Every pair is from the site's data: a scribe's name
 * on a copy beside the name of the person it is linked to, or beside what a user or a first-hand catalogue said. On
 * the 12,479 copies whose scribe name is not the linked person's name letter for letter, the rule finds 96 in 100 the
 * same or compatible (the rest name several scribes, or are no name: «مؤلف», «ناظم»), and 18 of 200,000 random pairs.
 */
class NameFormTest extends TestCase
{
    public static function same(): array
    {
        return [
            ['محمد هاشم ابن محمد یحیی', 'محمد هاشم بن محمد یحیی'],
            ['غلام محیی الدین', 'غلام محیی‌الدین'],
            ['محمدبن ابوالقاسم حفرئی', 'محمد بن ابوالقاسم حفریی'],
            ['عبدالحسین', 'عبد الحسين'],
            ['بهاءالدین محمد', 'بها الدین محمد'],
        ];
    }

    public static function compatible(): array
    {
        return [
            'turned round' => ['مرتضی طباطبائی', 'طباطبائی، مرتضی'],
            'a title' => ['شیخ محمد حسن بن ملا نظام استرابادی', 'محمد حسن بن نظام استرابادی'],
            'known as, Arabic wording' => ['رسول بن محمد شهیر به کرکابادی', 'رسول بن محمد الشهیر بالکرکابادی'],
            'known as, with the article' => ['سیدعلی حسنی مشتهر به قاری', 'سیدعلی الحسنی المشتهر بقاری'],
            'a lineage cut short' => ['محمد باقر بن احمد هزارجریبی', 'محمد باقر هزارجریبی'],
            'a nisba left out' => ['یاقوت مستعصمی', 'یاقوت مستعصمی مغربی بغدادی'],
            'the father left out' => ['جمال الدین محمد بن محمود انصاری', 'جمال الدین محمد انصاری'],
            'the father and a nisba left out' => ['احمد بن علی مکی شیرازی', 'احمد مکی'],
            'the first of a double name left out' => ['شیخ محمد حسن بن ملا نظام استرابادی', 'شیخ حسن استرابادی'],
            'and with the father too' => ['محمد قاسم بن علیشاه سبزواری', 'قاسم سبزواری'],
            'a nisba in the middle left out' => ['نصرالله بن یحیی موسوی تفرشی', 'نصرالله بن یحیی تفرشی'],
        ];
    }

    public static function incompatible(): array
    {
        return [
            'the short one is the father' => ['محمد ابراهیم بن محمد باقر', 'محمد باقر'],
            'one given name alone' => ['علی بن حسن سرخه ای', 'علی'],
            'another one' => ['حسن', 'حسن بن حیدر شیرازی'],
            'half of the father\'s name' => ['احمد بن محمد رضا خوانساری', 'احمد بن محمد خوانساری'],
            'a generation skipped' => ['علی بن عثمان بن بدیوی', 'علی بن بدیوی'],
            'a generation added' => ['ابوالقاسم جعفر بن حسین حسینی موسوی', 'ابوالقاسم بن جعفر بن حسین حسینی موسوی'],
            'a nisba the other lacks' => ['محمد علی قمی', 'محمد علی بن احمد کاشانی'],
            'a misprint' => ['ابن قاسم عینانی عاملی', 'ابن قاسم عیناثی عاملی'],
            'one letter, another man' => ['حسن بن علی قمی', 'حسین بن علی قمی'],
            'two men' => ['ابراهیم قفطانی', 'محمد حسن بن باقر'],
            'two scribes in one wording' => ['عبدالله تبریزی و حسن خوشنویس همدانی', 'عبد الله تبریزی'],
            'nothing' => ['', 'محمد بن علی'],
        ];
    }

    #[DataProvider('same')]
    public function test_one_name_in_two_spellings_has_one_key(string $a, string $b): void
    {
        $this->assertSame(NameForm::key($a), NameForm::key($b));
        $this->assertSame(Comparison::Same, NameForm::compare($a, $b));
    }

    #[DataProvider('compatible')]
    public function test_two_wordings_of_one_name_are_compatible_and_keep_two_keys(string $a, string $b): void
    {
        $this->assertNotSame(NameForm::key($a), NameForm::key($b));
        $this->assertSame(Comparison::Compatible, NameForm::compare($a, $b));
        $this->assertSame(Comparison::Compatible, NameForm::compare($b, $a));
    }

    #[DataProvider('incompatible')]
    public function test_names_that_may_be_two_people_are_incompatible(string $a, string $b): void
    {
        $this->assertSame(Comparison::Incompatible, NameForm::compare($a, $b));
        $this->assertSame(Comparison::Incompatible, NameForm::compare($b, $a));
    }

    public function test_two_wordings_of_one_copys_scribe_are_one_bearer_when_one_only_adds_to_the_other(): void
    {
        foreach ([
            ['جعفر بن محمد عاملی', 'جعفر بن محمد العاملی'],
            ['علی رضا قمی', 'علی رضا قمی بدرخواست ملا محمد صادق'],
            ['محمد بن فخرالدین حسینی سبزواری', 'محمد بن فخر الدین الحسینی السبزواری'],
            ['عبد الرحیم بن عبدالعظیم طالقانی', 'عبد الرحیم بن عبد العظیم الطالقانی'],
            ['اسمعيل بن مهدی حسینی یزدی', 'اسماعیل بن مهدی حسینی یزدی'],
            ['سلیمان بن شیخ جان طالقانی', 'سلیمان بن شیخ جان طالقانی درکربلا'],
            ['محمدرحیم، ساکن طهران', 'محمد رحیم'],
            ['ابوطالب بن شیخ بختیار', 'ابو طالب بن شیخ بختیار (ساکن قریه ارموت از قرای وسطی طالقان) از اولاد شیخ مفید'],
            ['محمد بن محمد بن حسن، ابن قاسم حسینی عینائی عاملی', 'محمد بن محمد بن حسن'],
            ['مکمل بن میر علی نقی حسینی، مولود پنجاب، ساکن مشهد مقدس', 'مکمل بن میر علی النقی الحسینی'],
        ] as [$a, $b]) {
            $this->assertTrue(NameForm::sameBearer($a, $b), "{$a} / {$b}");
            $this->assertTrue(NameForm::sameBearer($b, $a), "{$b} / {$a}");
        }
        foreach ([
            ['محمد حسن بن علی حسین آشتیانی', 'محمد حسین بن علی حسین آشتیانی'],
            ['محمد باقر محمد طبسی', 'محمد باقر بن محمود طبسی'],
            ['حسن بن ذعل بن زبیدی', 'حسن بن ذعل بن زیبدی'],
            ['موسی بن ابوطالب لارجانی', 'موسی بن ابوطالب لاریجانی'],
            ['عبدالرحیم بن حسن', 'عبدالحکیم بن حسن'],
            ['محمد', 'محمد بن علی قمی'],
            ['ابراهیم', 'ابراهیم بن محمد قمی'],
            ['محمد علی قمی', 'محمد علیرضا قمی'],
        ] as [$a, $b]) {
            $this->assertFalse(NameForm::sameBearer($a, $b), "{$a} / {$b}");
            $this->assertFalse(NameForm::sameBearer($b, $a), "{$b} / {$a}");
        }
    }

    public function test_two_entities_are_the_same_or_incompatible_whatever_their_names(): void
    {
        $this->assertSame(Comparison::Same, EntityOrNameRule::compare(Value::name('زید', 7), Value::name('عمرو', 7)));
        $this->assertSame(Comparison::Incompatible, EntityOrNameRule::compare(Value::name('زید', 7), Value::name('زید', 8)));
    }

    public function test_a_name_and_an_entity_are_compatible_by_any_of_the_entitys_names_and_never_the_same(): void
    {
        $person = Value::name('نیریزی، احمد', 7);

        $this->assertSame(Comparison::Compatible, EntityOrNameRule::compare(Value::name('احمد نیریزی'), $person));
        $this->assertSame(Comparison::Compatible, EntityOrNameRule::compare($person, Value::name('نیریزی، احمد')));
        $this->assertSame(Comparison::Incompatible, EntityOrNameRule::compare(Value::name('میرزا احمد شمس الکتاب'), $person));
        $this->assertSame(Comparison::Compatible,
            EntityOrNameRule::compare(Value::name('میرزا احمد شمس الکتاب'), $person, [], ['احمد شمس الکتاب']));
        $this->assertSame(Comparison::Compatible,
            EntityOrNameRule::compare($person, Value::name('میرزا احمد شمس الکتاب'), ['احمد شمس الکتاب']));
    }
}
