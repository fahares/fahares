<?php

namespace Tests\Feature;

use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Support\Indexing;
use App\Support\Translations;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Step 14.642 (backlog item 138): a person's name on the public pages is shown through `tr('name')`, so an Arabic page
 * prints `name_ar` where the person has one. Only what is shown changes; the address stays the Persian slug.
 */
class PersonArabicNameTest extends TestCase
{
    private Person $person;

    private Work $work;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'locales.supported.ar.status' => 'public']);
        \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost');
        Cache::flush();
        Indexing::forget();
        Translations::forget();
        $this->person = $this->person('شیخ طوسی', 'الشيخ الطوسي', ['ابوجعفر طوسی' => 'أبو جعفر الطوسي']);
        $this->work = Work::create(['primary_title' => 'کتاب آزمایشی نام', 'clean_title' => 'کتاب آزمایشی نام', 'slug' => 'pan-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'author_id' => $this->person->id, 'author_name' => 'شیخ طوسی']);
        $this->work->languages()->attach(\App\Models\Language::firstOrCreate(['name' => 'عربی'], ['slug' => 'pan-lang-' . uniqid()])->id);
        Indexing::forget();
    }

    private function person(string $name, ?string $ar, array $aliasesAr = []): Person
    {
        $person = Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'pan-' . uniqid(), 'aliases' => array_keys($aliasesAr) ?: null]);
        // set after creation: a new person gets a rule-made draft, and the test needs known values
        Person::whereKey($person->id)->update(['name_ar' => $ar, 'aliases_ar' => $aliasesAr ? json_encode($aliasesAr, JSON_UNESCAPED_UNICODE) : null]);

        return $person->fresh();
    }

    private function path(string $prefix = '/fa'): string
    {
        return $prefix . '/people/' . rawurlencode($this->person->getRouteKey());
    }

    public function test_the_arabic_person_page_shows_the_arabic_name_and_the_persian_page_the_persian_one(): void
    {
        $ar = $this->get($this->path('/ar'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<h1[^>]*>.*الشيخ الطوسي.*</h1>#us', $ar);
        $this->assertMatchesRegularExpression('#<title>[^<]*الشيخ الطوسي#u', $ar);

        $fa = $this->get($this->path())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<h1[^>]*>.*شیخ طوسی.*</h1>#us', $fa);
        $this->assertMatchesRegularExpression('#<title>[^<]*شیخ طوسی#u', $fa);
        $this->assertStringNotContainsString('الشيخ الطوسي', $fa);
    }

    public function test_a_person_without_an_arabic_name_shows_the_persian_one_on_the_arabic_page(): void
    {
        $plain = $this->person('خواجه نصیر', null);
        $html = $this->get('/ar/people/' . rawurlencode($plain->getRouteKey()))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<h1[^>]*>.*خواجه نصیر.*</h1>#us', $html);
    }

    public function test_the_arabic_alias_is_shown_on_the_arabic_page_only(): void
    {
        $this->assertStringContainsString('أبو جعفر الطوسي', $this->get($this->path('/ar'))->assertOk()->getContent());
        $fa = $this->get($this->path())->assertOk()->getContent();
        $this->assertStringContainsString('ابوجعفر طوسی', $fa);
        $this->assertStringNotContainsString('أبو جعفر الطوسي', $fa);
    }

    public function test_the_address_is_the_same_in_both_languages(): void
    {
        $this->assertSame(route('people.show', $this->person), url($this->path()));
        $this->assertSame(url($this->path('/ar')), route('ar.people.show', $this->person));
        $key = $this->person->getRouteKey();
        app()->setLocale('ar');
        $this->assertSame($key, $this->person->fresh()->getRouteKey());
    }

    public function test_the_work_page_shows_the_authors_arabic_name_on_the_arabic_page(): void
    {
        $path = '/works/' . rawurlencode($this->work->getRouteKey());
        $ar = $this->get('/ar' . $path)->assertOk()->getContent();
        $this->assertStringContainsString('الشيخ الطوسي', $ar);
        $this->assertStringNotContainsString('>شیخ طوسی<', $ar);
        $fa = $this->get('/fa' . $path)->assertOk()->getContent();
        $this->assertStringContainsString('شیخ طوسی', $fa);
        $this->assertStringNotContainsString('الشيخ الطوسي', $fa);
    }

    public function test_the_author_label_follows_the_page_language_and_a_stored_name_does_not(): void
    {
        $this->assertSame('شیخ طوسی', $this->work->fresh()->author_label);
        app()->setLocale('ar');
        $this->assertSame('الشيخ الطوسي', $this->work->fresh()->author_label);
        $this->assertSame('شیخ طوسی', $this->work->fresh()->author_name);
    }

    public function test_scribe_label(): void
    {
        $m = Manuscript::create(['work_id' => $this->work->id, 'shelfmark' => 'pan-' . uniqid(), 'scribe_id' => $this->person->id, 'scribe_name' => 'شیخ طوسی']);
        $load = fn () => Manuscript::with('scribe')->find($m->id);

        $this->assertSame('شیخ طوسی', $load()->scribe_label, 'the default language keeps the stored text');
        app()->setLocale('ar');
        $this->assertSame('الشيخ الطوسي', $load()->scribe_label);
        $this->assertSame('شیخ طوسی', Manuscript::find($m->id)->scribe_label, 'relation not loaded: no query, the stored text');

        Manuscript::whereKey($m->id)->update(['scribe_name' => 'کاتب دیگر']);
        $this->assertSame('کاتب دیگر', $load()->scribe_label, 'a text that is not the person\'s name stays');

        Manuscript::whereKey($m->id)->update(['scribe_name' => 'شیخ طوسی', 'has_other_scribes' => true]);
        $this->assertSame('شیخ طوسی', $load()->scribe_label, 'several scribes: the text stays');

        Manuscript::whereKey($m->id)->update(['has_other_scribes' => false, 'scribe_id' => null]);
        $this->assertSame('شیخ طوسی', $load()->scribe_label, 'no linked scribe');
    }
}
