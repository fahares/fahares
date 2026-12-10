<?php

namespace Tests\Feature;

use App\Models\Subject;
use App\Models\Translation;
use App\Models\User;
use App\Support\Translations;
use App\Support\Vocab;
use Tests\TestCase;

/** The vocabulary's names in the site's other languages (step 14.632, backlog item 138) */
class VocabularyTranslationsTest extends TestCase
{
    private function subject(string $name): Subject
    {
        return Subject::create(['name' => $name, 'slug' => 'vt-' . uniqid()]);
    }

    public function test_a_name_is_the_written_translation_then_the_vocabulary_draft_then_itself(): void
    {
        $known = $this->subject('فقه');
        $unknown = $this->subject('واژۀ بی ترجمۀ آزمون');
        $this->assertTrue(Vocab::has('فقه', 'ar'), 'the vocabulary file has the common subjects');

        // the Persian page: the value itself, whatever is written
        $this->assertSame('فقه', $known->tr('name'));
        $this->assertSame('fa', $known->trLanguage('name'));

        app()->setLocale('ar');
        $this->assertSame(Vocab::term('فقه', 'ar'), $known->tr('name'));
        $this->assertNotSame('فقه', $known->tr('name'));
        $this->assertSame('ar', $known->trLanguage('name'));
        $this->assertSame('واژۀ بی ترجمۀ آزمون', $unknown->tr('name'));
        $this->assertSame('fa', $unknown->trLanguage('name'));

        $unknown->setTranslation('name', 'ar', ' كلمة الاختبار ');
        $known->setTranslation('name', 'ar', 'علم الفقه');
        $this->assertSame('كلمة الاختبار', $unknown->tr('name'));
        $this->assertSame('ar', $unknown->trLanguage('name'));
        $this->assertSame('علم الفقه', $known->tr('name'), 'what is written in the panel stands above the draft');

        // an empty value takes the written one away
        $known->setTranslation('name', 'ar', '');
        $this->assertSame(Vocab::term('فقه', 'ar'), $known->tr('name'));
        $this->assertSame(1, Translation::count());
        app()->setLocale('fa');
        $this->assertSame('واژۀ بی ترجمۀ آزمون', $unknown->tr('name'));
    }

    public function test_a_list_of_names_asks_the_table_once(): void
    {
        $subjects = collect(range(1, 5))->map(fn ($n) => $this->subject('موضوع آزمون ' . $n));
        $subjects[0]->setTranslation('name', 'ar', 'موضوع الاختبار');
        Translations::forget();
        app()->setLocale('ar');
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $names = $subjects->map->tr('name')->all();
        $this->assertCount(1, \Illuminate\Support\Facades\DB::getQueryLog());
        $this->assertSame('موضوع الاختبار', $names[0]);
        $this->assertSame('موضوع آزمون 2', $names[1]);
        app()->setLocale('fa');
    }

    public function test_the_vocabulary_words_and_lists(): void
    {
        $this->assertSame('قم', Vocab::term('قم'));
        $this->assertSame('نسخ، نستعلیق', Vocab::terms('نسخ، نستعلیق'));
        $this->assertNull(Vocab::term(null));

        app()->setLocale('ar');
        $this->assertSame(Vocab::term('نسخ') . '، ' . Vocab::term('نستعلیق'), Vocab::terms('نسخ، نستعلیق'));
        $this->assertNotSame('نستعلیق', Vocab::term('نستعلیق'));
        $this->assertSame('جایی که در واژگان نیست', Vocab::term('جایی که در واژگان نیست'));
        $this->assertSame('fa', Vocab::language('جایی که در واژگان نیست'));
        $this->assertSame('ar', Vocab::language('نستعلیق'));
        app()->setLocale('fa');
    }

    public function test_the_vocabulary_file_is_written_in_arabic_letters(): void
    {
        $words = Vocab::words('ar');
        $this->assertGreaterThan(1000, count($words));
        $wrong = array_filter($words, fn ($value) => ! is_string($value) || $value === '' || preg_match('/[پچژگکی۰-۹\x{200C}\'"<>&\\\\]/u', $value));
        $this->assertSame([], $wrong, 'lang/ar/vocab.php: a value with a Persian letter or digit, a ZWNJ or a markup character');
    }

    public function test_the_panel_lists_writes_and_removes_translations(): void
    {
        $admin = User::create(['name' => 'مدیر', 'email' => 'vt-' . uniqid() . '@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $editor = User::create(['name' => 'ویراستار', 'email' => 'vt-' . uniqid() . '@fahares.net', 'password' => 'password123', 'role' => 'editor']);
        $known = $this->subject('فقه');
        $unknown = $this->subject('واژۀ بی ترجمۀ آزمون');

        $this->actingAs($editor)->get('/admin/translations')->assertForbidden();
        $this->actingAs($admin)->get('/admin/translations')->assertOk()
            ->assertSee('واژۀ بی ترجمۀ آزمون')->assertSee('placeholder="' . Vocab::term('فقه', 'ar') . '"', false)->assertSee('placeholder="ترجمه ندارد"', false);
        $this->get('/admin/translations?missing=1')->assertOk()->assertSee('واژۀ بی ترجمۀ آزمون')->assertDontSee('name="values[' . $known->id . '][name]"', false);

        $this->put('/admin/translations', ['kind' => 'subjects', 'locale' => 'ar', 'values' => [$unknown->id => ['name' => 'كلمة الاختبار'], $known->id => ['name' => '']]])
            ->assertRedirect()->assertSessionHas('success', '۱ ترجمه ذخیره شد.');
        $this->assertDatabaseHas('translations', ['translatable_type' => Subject::class, 'translatable_id' => $unknown->id, 'field' => 'name', 'locale' => 'ar', 'value' => 'كلمة الاختبار', 'updated_by' => $admin->id]);
        $this->get('/admin/translations?missing=1')->assertOk()->assertDontSee('واژۀ بی ترجمۀ آزمون');

        $this->put('/admin/translations', ['kind' => 'subjects', 'locale' => 'ar', 'values' => [$unknown->id => ['name' => '']]])->assertRedirect();
        $this->assertSame(0, Translation::count());
        $this->put('/admin/translations', ['kind' => 'subjects', 'locale' => 'fa', 'values' => []])->assertSessionHasErrors('locale');
    }
}
