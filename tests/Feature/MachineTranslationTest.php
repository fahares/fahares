<?php

namespace Tests\Feature;

use App\Models\MachineTranslation;
use App\Models\Source;
use App\Models\Work;
use App\Support\MachineTranslations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Step 14.664: a work's description has a translation for the page of another language, shown only where the language
 * has it on and only while it is the translation of the text as it stands; the text itself is never changed.
 */
class MachineTranslationTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        config(['locales.supported.ar.status' => 'public']);
        $this->file = 'storage/framework/testing/mt-' . uniqid() . '.jsonl';
        @mkdir(dirname(base_path($this->file)), 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink(base_path($this->file));
        parent::tearDown();
    }

    private function work(string $description, string $title = 'اثر آزمون ترجمه'): Work
    {
        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'mt-' . uniqid(), 'volume_number' => 1,
            'page_start' => 1, 'author_name' => 'محمد بن علی', 'description' => $description]);
    }

    private function translate(Work $work, string $value, array $more = []): MachineTranslation
    {
        return MachineTranslation::create(array_merge(['translatable_type' => Work::class, 'translatable_id' => $work->id, 'field' => 'description',
            'locale' => 'ar', 'value' => $value, 'source_hash' => MachineTranslations::hash($work->description)], $more));
    }

    /** @return array<int, array<string, mixed>> */
    private function lines(): array
    {
        return array_map(fn ($line) => json_decode($line, true), array_filter(explode("\n", file_get_contents(base_path($this->file)))));
    }

    private function write(array ...$lines): void
    {
        file_put_contents(base_path($this->file), implode("\n", array_map(fn ($line) => json_encode($line, JSON_UNESCAPED_UNICODE), $lines)) . "\n");
    }

    public function test_the_arabic_page_shows_the_translation_only_where_the_language_has_it_on(): void
    {
        $work = $this->work('رساله‌ای است در آداب کتابت.');
        $this->translate($work, 'رسالة في آداب الكتابة.');
        $key = rawurlencode($work->getRouteKey());

        // off: the page is as it was
        $this->get('/ar/works/' . $key)->assertOk()->assertSee('رساله‌ای است در آداب کتابت.')->assertDontSee('رسالة في آداب الكتابة.')
            ->assertSee('data-text-language>النص بالفارسية</span>', false)->assertDontSee('data-translation', false);

        config(['locales.supported.ar.machine_translation' => true]);
        $page = $this->get('/ar/works/' . $key)->assertOk();
        $page->assertSee('data-translation="machine">رسالة في آداب الكتابة.</div>', false)
            ->assertSee('>ترجمة آلية</span>', false)->assertSee('ولم يراجعه أحد')
            ->assertDontSee('data-text-language', false);
        // the text itself is on the page, closed, with its language
        $page->assertSee('data-translation-source', false)->assertSee('النص الأصلي بالفارسية')
            ->assertSee('text-justify whitespace-pre-line" lang="fa">رساله‌ای است در آداب کتابت.</div>', false);
        // the rest of the page stands after the section
        $page->assertSeeInOrder(['data-translation-source', 'لم تُسجَّل أي نسخة لهذا الأثر.'], false);
        // the description of the page for a search engine is the translation
        $page->assertSee('رسالة في آداب الكتابة.">', false);

        // the Persian page never shows it
        $this->get('/fa/works/' . $key)->assertOk()->assertSee('رساله‌ای است در آداب کتابت.')->assertDontSee('رسالة في آداب الكتابة.')
            ->assertDontSee('data-translation', false);
    }

    public function test_a_translation_of_another_wording_is_not_shown(): void
    {
        config(['locales.supported.ar.machine_translation' => true]);
        $work = $this->work('رساله‌ای است در آداب کتابت.');
        $this->translate($work, 'رسالة في آداب الكتابة.');
        $key = rawurlencode($work->getRouteKey());
        $this->get('/ar/works/' . $key)->assertOk()->assertSee('رسالة في آداب الكتابة.');

        // a line end or a space around the text is not another wording
        $work->update(['description' => "رساله‌ای است در آداب کتابت.\r\n"]);
        $this->get('/ar/works/' . $key)->assertOk()->assertSee('رسالة في آداب الكتابة.');

        $work->update(['description' => 'رساله‌ای است در آداب کتابت و خوشنویسی.']);
        $this->get('/ar/works/' . $key)->assertOk()->assertDontSee('رسالة في آداب الكتابة.')
            ->assertSee('رساله‌ای است در آداب کتابت و خوشنویسی.')->assertSee('data-text-language>النص بالفارسية</span>', false);
    }

    public function test_a_translation_a_person_has_read_says_so_and_a_text_of_another_language_has_none(): void
    {
        config(['locales.supported.ar.machine_translation' => true]);
        $work = $this->work('رساله‌ای است در آداب کتابت.');
        $row = $this->translate($work, 'رسالة في آداب الكتابة.', ['origin' => MachineTranslation::ORIGIN_EDITED]);
        $key = rawurlencode($work->getRouteKey());
        $this->get('/ar/works/' . $key)->assertOk()->assertSee('data-translation="edited"', false)
            ->assertSee('>ترجمة عن الفارسية</span>', false)->assertDontSee('ترجمة آلية');

        // the description of a work taken from an Arabic catalogue is Arabic already
        $source = Source::create(['code' => 'mt-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرس الاختبار', 'language' => 'ar']);
        $work->sourceEntries()->delete();
        $work->sourceEntries()->create(['source_id' => $source->id, 'role' => 'entry', 'origin' => 'catalogue']);
        $this->get('/ar/works/' . $key)->assertOk()->assertDontSee('data-translation', false)->assertDontSee('رسالة في آداب الكتابة.');
        $this->assertSame([$work->id => 'ar'], MachineTranslations::workLanguages([$work->id]));
        $this->assertNotNull($row->fresh());
    }

    public function test_the_export_holds_the_texts_without_a_translation_of_their_present_wording(): void
    {
        $new = $this->work('رساله‌ای است در آداب کتابت.', 'آداب کتابت');
        $twin = $this->work('رساله‌ای است در آداب کتابت.', 'آداب کتابت، نسخۀ دیگر');
        $done = $this->work('شرحی است بر کافیه.');
        $this->translate($done, 'شرح على الكافية.');
        $stale = $this->work('حاشیه‌ای است بر مطول.');
        $this->translate($stale, 'ترجمة قديمة', ['source_hash' => sha1('متن پیشین')]);
        $edited = $this->work('منظومه‌ای است در نحو.');
        $this->translate($edited, 'منظومة في النحو', ['source_hash' => sha1('متن پیشین'), 'origin' => MachineTranslation::ORIGIN_EDITED]);
        $arabic = $this->work('رسالة في المنطق.');
        $source = Source::create(['code' => 'mt-test-2', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرس الاختبار', 'language' => 'ar']);
        $arabic->sourceEntries()->delete();
        $arabic->sourceEntries()->create(['source_id' => $source->id, 'role' => 'entry', 'origin' => 'catalogue']);
        Work::create(['primary_title' => 'بی معرفی', 'clean_title' => 'بی معرفی', 'slug' => 'mt-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);

        $this->artisan('mt:export', ['--file' => $this->file])->assertSuccessful();
        $lines = collect($this->lines())->keyBy('hash');
        $this->assertCount(2, $lines);
        $line = $lines[MachineTranslations::hash('رساله‌ای است در آداب کتابت.')];
        $this->assertSame([$new->id, $twin->id], $line['ids']);
        $this->assertSame(['work', 'description', 'ar', 'آداب کتابت', 'محمد بن علی', 'رساله‌ای است در آداب کتابت.'],
            [$line['type'], $line['field'], $line['locale'], $line['title'], $line['author'], $line['text']]);
        $this->assertSame([$stale->id], $lines[MachineTranslations::hash('حاشیه‌ای است بر مطول.')]['ids']);
        $this->assertSame(5, MachineTranslation::count() + 2, 'the export writes no row');

        $this->artisan('mt:export', ['--file' => $this->file, '--limit' => 1])->assertSuccessful();
        $this->assertCount(1, $this->lines());
        $this->artisan('mt:export', ['type' => 'person', '--file' => $this->file])->assertFailed();
        $this->artisan('mt:export', ['locale' => 'fa', '--file' => $this->file])->assertFailed();
    }

    public function test_the_import_writes_a_translation_only_for_the_wording_that_was_translated(): void
    {
        $one = $this->work('رساله‌ای است در آداب کتابت.');
        $two = $this->work('رساله‌ای است در آداب کتابت.');
        $changed = $this->work('متن تازه.');
        $edited = $this->work('منظومه‌ای است در نحو.');
        $this->translate($edited, 'منظومة في النحو', ['origin' => MachineTranslation::ORIGIN_EDITED]);
        $read = $this->work('شرحی است بر کافیه.');
        $this->translate($read, 'شرح على الكافية.', ['reviewed_at' => now()]);
        $hash = MachineTranslations::hash('رساله‌ای است در آداب کتابت.');
        $line = fn (array $ids, string $text, string $value) => ['type' => 'work', 'field' => 'description', 'locale' => 'ar',
            'hash' => MachineTranslations::hash($text), 'ids' => $ids, 'value' => $value, 'model' => 'claude-opus-5-5', 'prompt' => 'fa-ar-1'];
        $this->write(
            $line([$one->id, $two->id, 999999], 'رساله‌ای است در آداب کتابت.', 'رسالة في آداب الكتابة.'),
            $line([$changed->id], 'متن پیشین.', 'نص قديم.'),
            $line([$edited->id], 'منظومه‌ای است در نحو.', 'ترجمة آلية أخرى'),
            $line([$read->id], 'شرحی است بر کافیه.', 'ترجمة آلية أخرى'),
            ['type' => 'work', 'field' => 'primary_title', 'locale' => 'ar', 'hash' => $hash, 'ids' => [$one->id], 'value' => 'x'],
            ['type' => 'work', 'field' => 'description', 'locale' => 'ar', 'hash' => $hash, 'ids' => [$one->id], 'value' => ' '],
            ['type' => 'work', 'field' => 'description', 'locale' => 'fa', 'hash' => $hash, 'ids' => [$one->id], 'value' => 'x'],
        );

        $this->artisan('mt:import', ['file' => $this->file])->expectsOutputToContain('dry run')->assertSuccessful();
        $this->assertSame(2, MachineTranslation::count());

        $this->artisan('mt:import', ['file' => $this->file, '--write' => true])->assertSuccessful();
        $this->assertSame(4, MachineTranslation::count());
        $row = MachineTranslation::where('translatable_id', $one->id)->first();
        $this->assertSame(['رسالة في آداب الكتابة.', $hash, 'machine', 'claude-opus-5-5', 'fa-ar-1'],
            [$row->value, $row->source_hash, $row->origin, $row->model, $row->prompt_version]);
        $this->assertSame('رسالة في آداب الكتابة.', MachineTranslation::where('translatable_id', $two->id)->value('value'));
        $this->assertFalse(MachineTranslation::where('translatable_id', $changed->id)->exists(), 'the text is no longer the one translated');
        $this->assertSame('منظومة في النحو', MachineTranslation::where('translatable_id', $edited->id)->value('value'));
        $this->assertSame('شرح على الكافية.', MachineTranslation::where('translatable_id', $read->id)->value('value'));
        $this->assertSame('رساله‌ای است در آداب کتابت.', $one->fresh()->description, 'the text itself is only read');

        // a second run changes nothing, and a better translation of the same wording replaces a machine's
        $stamp = $row->updated_at;
        $this->artisan('mt:import', ['file' => $this->file, '--write' => true])->assertSuccessful();
        $this->assertEquals($stamp, $row->fresh()->updated_at);
        $this->write($line([$one->id], 'رساله‌ای است در آداب کتابت.', 'رسالة في آداب النسخ.'));
        $this->artisan('mt:import', ['file' => $this->file, '--write' => true])->assertSuccessful();
        $this->assertSame('رسالة في آداب النسخ.', $row->fresh()->value);
        $this->artisan('mt:import', ['file' => 'storage/framework/testing/none.jsonl'])->assertFailed();
    }
}
