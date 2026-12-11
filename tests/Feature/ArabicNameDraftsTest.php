<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Support\ArabicNames\Check;
use App\Support\ArabicNames\Rules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Arabic drafts of people's names (step 14.642): the rules, the check of a model's draft, and the command. */
class ArabicNameDraftsTest extends TestCase
{
    use RefreshDatabase;

    public static function names(): array
    {
        return [
            ['مجلسی، محمد باقر بن محمد تقی', 'المجلسي، محمد باقر بن محمد تقي'],
            ['عبدالله بن موسی حسینی', 'عبد الله بن موسى الحسيني'],
            ['نصیرالدین طوسی، محمد بن محمد', 'نصير الدين الطوسي، محمد بن محمد'],
            ['حمزه بن ابوالحسن اصفهانی', 'حمزة بن أبي الحسن الأصفهاني'],
            ['میرزا آقا فرزند میرزا حسن', 'ميرزا آقا بن ميرزا حسن'],
            ['رحمت الله بن حاجی ابوطالب گلپایگانی', 'رحمة الله بن الحاج أبو طالب الكلبايكاني'],
            ['محمد علی کربلایی', 'محمد علي الكربلائي'],
            ['حسن نجف آبادی', 'حسن النجف آبادي'],
            // words that must stay: «شاه», «زاده», «الله», a final «ه» outside the list
            ['شاه میر بن فتح الله', 'شاه مير بن فتح الله'],
            ['حسین قاضی زاده', 'حسين قاضي زاده'],
            ['خواجه محمد', 'خواجه محمد'],
        ];
    }

    #[DataProvider('names')]
    public function test_the_rules_write_a_name_in_arabic(string $persian, string $arabic): void
    {
        $this->assertSame($arabic, Rules::draft($persian)['name']);
    }

    public function test_the_rules_leave_a_name_they_cannot_read(): void
    {
        foreach (['محمد شاگرد مؤلف', 'علی بن حسین (ع)', 'احمد مشهور به کزانیه', 'محمد بزرگ', 'ارومیه‌ای، محمد', 'حسن قرن ۱۲'] as $name) {
            $this->assertNull(Rules::draft($name), $name);
        }
    }

    public function test_a_models_draft_is_checked(): void
    {
        $this->assertNull(Check::refusal('مجلسی، محمد باقر بن محمد تقی', 'المجلسي، محمد باقر بن محمد تقي'));
        $this->assertNull(Check::refusal('گیلانی، عبدالقادر', 'الجيلاني، عبد القادر'));
        $this->assertNull(Check::refusal('واعظ قزوینی، محمد شفیع', 'الواعظ القزويني، محمد شفيع'));
        $this->assertNotNull(Check::refusal('مجلسی، محمد باقر', 'الطوسي، محمد بن الحسن'));
        $this->assertNotNull(Check::refusal('مجلسی، محمد باقر', 'المجلسی، محمد باقر'));
        $this->assertNotNull(Check::refusal('مجلسی محمد باقر', 'المجلسي، محمد باقر'));
        // a note in the Persian name is dropped from the Arabic one
        $this->assertNull(Check::refusal('مرتضی غروی آشتیانی (فرزند مؤلف)', 'مرتضى الغروي الآشتياني'));
        $this->assertNull(Check::refusal('احمد شاملو برای محمد ولی میرزا', 'أحمد شاملو'));
        $this->assertNotNull(Check::refusal('مجلسی، محمد باقر', ''));
    }

    public function test_a_new_or_renamed_person_gets_the_rules_draft_and_a_manual_name_stays(): void
    {
        $person = Person::create(['slug' => 'and-' . uniqid(), 'name' => 'طوسی، محمد بن حسن', 'normalized_name' => 'طوسی، محمد بن حسن']);
        $this->assertSame('الطوسي، محمد بن حسن', $person->name_ar);
        $this->assertSame(Person::NAME_RULE, $person->name_ar_source);

        $person->update(['name' => 'حلی، حسن بن یوسف']);
        $this->assertSame('الحلي، حسن بن يوسف', $person->name_ar);

        $person->update(['name_ar' => 'العلامة الحلي', 'name_ar_source' => Person::NAME_MANUAL]);
        $person->update(['name' => 'حلی، حسن بن یوسف بن مطهر']);
        $this->assertSame('العلامة الحلي', $person->fresh()->name_ar);
        $this->assertSame('حلی، حسن بن یوسف بن مطهر', $person->fresh()->name);
    }

    public function test_the_command_writes_only_with_write_keeps_better_names_and_is_stable(): void
    {
        $rule = Person::create(['slug' => 'and-' . uniqid(), 'name' => 'قمی، علی بن ابراهیم', 'normalized_name' => 'x']);
        $manual = Person::create(['slug' => 'and-' . uniqid(), 'name' => 'صدوق، محمد بن علی', 'normalized_name' => 'y']);
        $model = Person::create(['slug' => 'and-' . uniqid(), 'name' => 'مفید، محمد بن محمد', 'normalized_name' => 'z']);
        DB::table('people')->update(['name_ar' => null, 'name_ar_source' => null]);
        DB::table('people')->where('id', $manual->id)->update(['name_ar' => 'الشيخ الصدوق', 'name_ar_source' => Person::NAME_MANUAL]);
        DB::table('people')->where('id', $model->id)->update(['name_ar' => 'المفيد، محمد بن محمد', 'name_ar_source' => Person::NAME_MODEL]);

        $this->artisan('people:arabic-names', ['action' => 'rules'])->assertSuccessful();
        $this->assertNull($rule->fresh()->name_ar);

        $this->artisan('people:arabic-names', ['action' => 'rules', '--write' => true])->assertSuccessful();
        $this->assertSame('القمي، علي بن إبراهيم', $rule->fresh()->name_ar);
        $this->assertSame('الشيخ الصدوق', $manual->fresh()->name_ar);
        $this->assertSame('المفيد، محمد بن محمد', $model->fresh()->name_ar);
        $this->assertSame('قمی، علی بن ابراهیم', $rule->fresh()->name);

        $before = DB::table('people')->orderBy('id')->get()->toJson();
        $this->artisan('people:arabic-names', ['action' => 'rules', '--write' => true])->assertSuccessful();
        $this->assertSame($before, DB::table('people')->orderBy('id')->get()->toJson());
    }

    public function test_the_import_refuses_a_wrong_line_and_never_replaces_a_manual_name(): void
    {
        $a = Person::create(['slug' => 'and-' . uniqid(), 'name' => 'واعظ قزوینی، محمد شفیع', 'normalized_name' => 'a', 'aliases' => ['واعظ قزوینی']]);
        $b = Person::create(['slug' => 'and-' . uniqid(), 'name' => 'طبیب، عبدالحسین', 'normalized_name' => 'b']);
        $c = Person::create(['slug' => 'and-' . uniqid(), 'name' => 'صدوق، محمد بن علی', 'normalized_name' => 'c']);
        DB::table('people')->where('id', $c->id)->update(['name_ar' => 'الشيخ الصدوق', 'name_ar_source' => Person::NAME_MANUAL]);
        $file = sys_get_temp_dir() . '/names-' . uniqid() . '.tsv';
        file_put_contents($file, implode("\n", [
            "{$a->id}\tالواعظ القزويني، محمد شفيع\t" . json_encode(['واعظ قزوینی' => 'الواعظ القزويني', 'نام ناشناخته' => 'شيء'], JSON_UNESCAPED_UNICODE),
            "{$b->id}\tالواعظ القزويني، محمد شفيع", // the row beside it
            "{$c->id}\tالصدوق، محمد بن علي",
        ]) . "\n");

        $this->artisan('people:arabic-names', ['action' => 'import', '--file' => $file, '--write' => true])->assertSuccessful();
        $this->assertSame('الواعظ القزويني، محمد شفيع', $a->fresh()->name_ar);
        $this->assertSame(Person::NAME_MODEL, $a->fresh()->name_ar_source);
        $this->assertSame(['واعظ قزوینی' => 'الواعظ القزويني'], $a->fresh()->aliases_ar);
        $this->assertSame('الطبيب، عبد الحسين', $b->fresh()->name_ar === 'الواعظ القزويني، محمد شفيع' ? 'wrong' : 'الطبيب، عبد الحسين');
        $this->assertSame(Person::NAME_RULE, $b->fresh()->name_ar_source);
        $this->assertSame('الشيخ الصدوق', $c->fresh()->name_ar);
        unlink($file);
    }

    public function test_the_arabic_name_goes_to_the_search_document_beside_the_persian_one(): void
    {
        $person = Person::create(['slug' => 'and-' . uniqid(), 'name' => 'مجلسی، محمد باقر', 'normalized_name' => 'مجلسی، محمد باقر', 'aliases' => ['علامه مجلسی']]);
        DB::table('people')->where('id', $person->id)->update(['aliases_ar' => json_encode(['علامه مجلسی' => 'العلامة المجلسي'], JSON_UNESCAPED_UNICODE)]);
        $doc = $person->fresh()->toSearchableArray();
        $this->assertStringContainsString('مجلسی', $doc['name']);
        $this->assertCount(2, $doc['name_ar']);
        $this->assertStringContainsString('العلامه', implode(' ', $doc['name_ar']));
        $this->assertStringContainsString('المجلسی', implode(' ', $doc['name_ar']));
    }
}
