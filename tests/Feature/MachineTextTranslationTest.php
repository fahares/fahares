<?php

namespace Tests\Feature;

use App\Models\MachineTextTranslation;
use App\Models\MachineTranslation;
use App\Models\Manuscript;
use App\Models\Work;
use App\Support\MachineTranslations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Step 14.666: the notes of a copy have their translation by the text, one row for the words many copies share; the
 * Arabic page shows it in place of the note, with the note itself closed below it.
 */
class MachineTextTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const RESIDUAL = 'فائدۀ نخست در طب.';

    private const RESIDUAL_2 = 'فائدۀ دوم در نحو.';

    private const NOTE = 'نسخه‌ای است خوش‌خط.';

    private const NOTE_2 = 'یادداشت بدون ترجمه.';

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        config(['locales.supported.ar.status' => 'public']);
        $this->file = 'storage/framework/testing/mtt-' . uniqid() . '.jsonl';
        @mkdir(dirname(base_path($this->file)), 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink(base_path($this->file));
        parent::tearDown();
    }

    private function copy(array $metadata): Manuscript
    {
        $work = Work::create(['primary_title' => 'اثر آزمون یادداشت', 'clean_title' => 'اثر آزمون یادداشت', 'slug' => 'mtt-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'shelfmark' => '2897/2', 'metadata' => $metadata]);
    }

    private function translate(string $text, string $value, array $more = []): MachineTextTranslation
    {
        return MachineTextTranslation::create(array_merge(['source_hash' => MachineTranslations::hash($text), 'locale' => 'ar', 'value' => $value], $more));
    }

    private function write(array ...$lines): void
    {
        file_put_contents(base_path($this->file), implode("\n", array_map(fn ($line) => json_encode($line, JSON_UNESCAPED_UNICODE), $lines)) . "\n");
    }

    public function test_the_arabic_page_shows_the_translation_of_a_note_in_its_place(): void
    {
        $copy = $this->copy(['residual_notes' => [self::RESIDUAL, self::RESIDUAL_2], 'editorial_notes' => [self::NOTE, self::NOTE_2]]);
        $this->assertTrue($copy->keepsOldNotes());
        $this->translate(self::RESIDUAL, 'فائدة أولى في الطب.');
        $this->translate(self::NOTE, 'نسخة جميلة الخط.');
        $key = rawurlencode($copy->getRouteKey());

        // off: the page is as it was
        $this->get('/ar/manuscripts/' . $key)->assertOk()->assertSee(self::RESIDUAL . ' ؛ ' . self::RESIDUAL_2)->assertSee(self::NOTE)
            ->assertDontSee('فائدة أولى في الطب.')->assertDontSee('data-translation', false);

        config(['locales.supported.ar.machine_translation' => true]);
        $page = $this->get('/ar/manuscripts/' . $key)->assertOk();
        $page->assertSee('data-translation="machine">فائدة أولى في الطب.</div>', false)
            ->assertSee('data-translation="machine">نسخة جميلة الخط.</span>', false)
            ->assertSee('data-translation-source', false)->assertSee('النص الأصلي بالفارسية')
            ->assertSee(self::RESIDUAL)->assertSee(self::RESIDUAL_2)->assertSee(self::NOTE)->assertSee(self::NOTE_2)
            ->assertSee('>ترجمة آلية</span>', false);
        // the untranslated one stands as before, with its own language
        $page->assertSee('lang="fa">' . self::NOTE_2 . '</span>', false);
        // the rest of the page stands after the notes
        $page->assertSeeInOrder(['data-translation-source', self::NOTE, self::NOTE_2, '</footer>', '</html>'], false);
        $this->assertGreaterThan(0, substr_count($page->getContent(), 'rubric'));

        // the Persian page never shows it
        $this->get('/fa/manuscripts/' . $key)->assertOk()->assertSee(self::RESIDUAL . ' ؛ ' . self::RESIDUAL_2)
            ->assertDontSee('فائدة أولى في الطب.')->assertDontSee('data-translation', false);
    }

    public function test_the_notes_a_copy_shares_have_one_translation_and_a_note_without_one_is_as_before(): void
    {
        config(['locales.supported.ar.machine_translation' => true]);
        $copy = $this->copy(['residual_notes' => self::RESIDUAL_2, 'editorial_notes' => [self::NOTE_2]]);
        $this->translate(self::NOTE, 'نسخة جميلة الخط.');
        $page = $this->get('/ar/manuscripts/' . rawurlencode($copy->getRouteKey()))->assertOk();
        $page->assertSee(self::RESIDUAL_2)->assertSee(self::NOTE_2)->assertDontSee('data-translation', false)
            ->assertSee('data-text-language', false);

        $map = MachineTranslations::texts([self::NOTE, self::NOTE_2, '  ', 5], null, 'ar');
        $this->assertSame([MachineTranslations::hash(self::NOTE)], array_keys($map));
        $this->assertSame('نسخة جميلة الخط.', MachineTranslations::textOf($map, self::NOTE . "\n")->value);
        $this->assertNull(MachineTranslations::textOf($map, self::NOTE_2));
        // not for a text of another language, nor for the default locale, nor without a text
        $this->assertSame([], MachineTranslations::texts([self::NOTE], 'ar', 'ar'));
        $this->assertSame([], MachineTranslations::texts([self::NOTE], null, 'fa'));
        $this->assertSame([], MachineTranslations::texts([' '], null, 'ar'));
        config(['locales.supported.ar.machine_translation' => false]);
        $this->assertSame([], MachineTranslations::texts([self::NOTE], null, 'ar'));
    }

    public function test_the_import_writes_the_translation_of_a_text_once(): void
    {
        $work = Work::create(['primary_title' => 'اثر', 'clean_title' => 'اثر', 'slug' => 'mtt-' . uniqid(), 'volume_number' => 1,
            'page_start' => 1, 'description' => 'رساله‌ای است.']);
        $note = fn (string $text, string $value) => ['type' => 'manuscript_note', 'field' => 'notes', 'locale' => 'ar',
            'hash' => MachineTranslations::hash($text), 'ids' => [1, 2], 'value' => $value, 'model' => 'claude-opus-5-5', 'prompt' => 'fa-ar-2'];
        $edited = $this->translate(self::NOTE_2, 'ترجمة محرَّرة', ['origin' => MachineTextTranslation::ORIGIN_EDITED]);
        $this->write(
            $note(self::NOTE, 'نسخة جميلة الخط.'),
            $note(self::NOTE_2, 'ترجمة آلية أخرى'),
            ['type' => 'work', 'field' => 'description', 'locale' => 'ar', 'hash' => MachineTranslations::hash('رساله‌ای است.'),
                'ids' => [$work->id], 'value' => 'رسالة.', 'model' => 'm', 'prompt' => 'p'],
            ['type' => 'manuscript_note', 'field' => 'notes', 'locale' => 'ar', 'hash' => 'xyz', 'ids' => [], 'value' => 'x'],
        );

        $this->artisan('mt:import', ['file' => $this->file])->expectsOutputToContain('dry run')->assertSuccessful();
        $this->assertSame(1, MachineTextTranslation::count());
        $this->assertSame(0, MachineTranslation::count());

        $this->artisan('mt:import', ['file' => $this->file, '--write' => true])->assertSuccessful();
        $this->assertSame(2, MachineTextTranslation::count());
        $row = MachineTextTranslation::where('source_hash', MachineTranslations::hash(self::NOTE))->first();
        $this->assertSame(['نسخة جميلة الخط.', 'ar', 'machine', 'claude-opus-5-5', 'fa-ar-2'],
            [$row->value, $row->locale, $row->origin, $row->model, $row->prompt_version]);
        $this->assertSame('ترجمة محرَّرة', $edited->fresh()->value, 'a text a person wrote is kept');
        $this->assertSame(1, MachineTranslation::count(), 'a work line still goes to its own table');

        // a second run changes nothing; a better translation of the same text replaces a machine's
        $stamp = $row->updated_at;
        $this->artisan('mt:import', ['file' => $this->file, '--write' => true])->assertSuccessful();
        $this->assertEquals($stamp, $row->fresh()->updated_at);
        $this->write($note(self::NOTE, 'نسخة حسنة الخط.'));
        $this->artisan('mt:import', ['file' => $this->file, '--write' => true])->assertSuccessful();
        $this->assertSame('نسخة حسنة الخط.', $row->fresh()->value);
        $this->assertSame(2, MachineTextTranslation::count());
    }

    /** Step 14.667: most copies show their notes from manuscript_notes; the translation of a note's text shows there too */
    public function test_a_typed_note_of_the_copy_shows_the_translation_of_its_text(): void
    {
        $copy = $this->copy([]);
        \App\Models\ManuscriptNote::create(['manuscript_id' => $copy->id, 'position' => 1, 'type' => 'contents', 'text' => self::NOTE, 'typed_by' => 'sonnet']);
        \App\Models\ManuscriptNote::create(['manuscript_id' => $copy->id, 'position' => 2, 'type' => 'contents', 'text' => self::NOTE_2, 'typed_by' => 'sonnet']);
        // a note of an online catalogue in English is not a text of the site's language, though a row has its hash
        \App\Models\ManuscriptNote::create(['manuscript_id' => $copy->id, 'position' => 3, 'type' => 'contents', 'text' => 'Bound in leather.', 'typed_by' => 'catalogue', 'lang' => 'en']);
        $this->translate(self::NOTE, 'نسخة حسنة الخط.');
        $this->translate('Bound in leather.', 'مجلّد بالجلد.');
        $key = rawurlencode($copy->getRouteKey());

        $this->get('/ar/manuscripts/' . $key)->assertOk()->assertSee(self::NOTE)->assertDontSee('نسخة حسنة الخط.')->assertDontSee('data-translation', false);

        config(['locales.supported.ar.machine_translation' => true]);
        $page = $this->get('/ar/manuscripts/' . $key)->assertOk();
        $page->assertSee('data-translation="machine">نسخة حسنة الخط.', false)->assertSee('>ترجمة آلية</span>', false)
            ->assertSeeInOrder(['data-translation-source', 'lang="fa">' . self::NOTE . '</span>'], false)
            ->assertSee(self::NOTE_2)->assertSee('Bound in leather.')->assertDontSee('مجلّد بالجلد.');
        $this->assertSame(1, substr_count($page->getContent(), 'data-translation-source'));

        $this->get('/fa/manuscripts/' . $key)->assertOk()->assertSee(self::NOTE)->assertDontSee('نسخة حسنة الخط.')->assertDontSee('data-translation', false);
    }
}
