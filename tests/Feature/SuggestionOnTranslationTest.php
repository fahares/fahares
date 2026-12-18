<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\MachineTextTranslation;
use App\Models\MachineTranslation;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\LocalForms;
use App\Suggestions\SuggestionRegistry;
use App\Support\MachineTranslations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Step 14.669: where the Arabic page shows a translation of a long text, the suggestion form shows and corrects that
 * translation; the reviewer says whether the Persian text changes too (LocalForms).
 */
class SuggestionOnTranslationTest extends TestCase
{
    use RefreshDatabase;

    private const TEXT = 'رساله‌ای است در آداب کتابت.';

    private const NOTE = 'نسخه‌ای است خوش‌خط.';

    private User $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['locales.supported.ar.status' => 'public', 'locales.supported.ar.machine_translation' => true]);
        Notification::fake();
        $this->member = User::create(['name' => 'باحث', 'email' => 'sot-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        $this->member->markEmailAsVerified();
        $this->admin = User::create(['name' => 'داور', 'email' => 'sot-admin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->markEmailAsVerified();
    }

    private function work(): Work
    {
        $work = Work::create(['primary_title' => 'اثر آزمون ترجمه', 'clean_title' => 'اثر آزمون ترجمه', 'slug' => 'sot-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'description' => self::TEXT]);
        MachineTranslation::create(['translatable_type' => Work::class, 'translatable_id' => $work->id, 'field' => 'description', 'locale' => 'ar',
            'value' => 'رسالة في آداب الكتابة.', 'source_hash' => MachineTranslations::hash(self::TEXT), 'origin' => 'machine', 'model' => 'm']);

        return $work;
    }

    private function note(): ManuscriptNote
    {
        $work = Work::create(['primary_title' => 'اثر یادداشت', 'clean_title' => 'اثر یادداشت', 'slug' => 'sot-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'shelfmark' => '2897/2']);
        MachineTextTranslation::create(['source_hash' => MachineTranslations::hash(self::NOTE), 'locale' => 'ar', 'value' => 'نسخة جميلة الخط.']);

        return ManuscriptNote::create(['manuscript_id' => $copy->id, 'position' => 1, 'type' => 'cataloguer', 'text' => self::NOTE, 'typed_by' => 'field']);
    }

    private function suggest(string $prefix, string $type, int $id, string $field, string $value): FieldSuggestion
    {
        $this->actingAs($this->member)->postJson($prefix . '/suggestions', ['type' => $type, 'id' => $id, 'kind' => 'field',
            'field_name' => $field, 'suggested_value' => $value, 'rationale_citation' => 'مصدر آزمون'])->assertOk();

        return FieldSuggestion::latest('id')->first();
    }

    private function approve(FieldSuggestion $s, array $extra = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => $s->suggested_value, 'outcome' => 'adopt'] + $extra)
            ->assertSessionHasNoErrors();
    }

    private function deskConfig(string $path): array
    {
        $html = $this->get($path)->assertOk()->getContent();
        preg_match("/suggestDesk\\(JSON\\.parse\\('(.*?)'\\)\\)/s", $html, $m);

        return json_decode((string) json_decode('"' . html_entity_decode($m[1] ?? '', ENT_QUOTES) . '"'), true) ?? [];
    }

    public function test_a_works_form_shows_the_translation_on_the_arabic_page_and_the_text_on_the_persian_one(): void
    {
        $work = $this->work();
        $key = rawurlencode($work->getRouteKey());

        $this->assertSame('رسالة في آداب الكتابة.', $this->deskConfig('/ar/works/' . $key)['fields']['description']['prefill']);
        $this->assertSame(self::TEXT, $this->deskConfig('/fa/works/' . $key)['fields']['description']['prefill']);
    }

    public function test_an_arabic_correction_approved_for_itself_changes_the_translation_alone(): void
    {
        $work = $this->work();
        $s = $this->suggest('/ar', 'work', $work->id, 'description', 'رسالة في آداب كتابة المخطوطات.');
        $this->assertSame('ar', $s->locale);
        $this->assertSame('رسالة في آداب الكتابة.', $s->current_value);
        $this->assertSame(self::TEXT, $s->payload['other_current']);

        $this->actingAs($this->admin)->get(route('admin.suggestions.show', $s))->assertOk()
            ->assertSee('این متن در صفحۀ عربی ترجمه دارد')->assertSee('data-translation-hint', false)
            ->assertSee('فقط متن', false)->assertDontSee('data-likeness', false);
        $this->approve($s, ['forms' => 'own']);

        $row = MachineTranslation::first();
        $this->assertSame(['رسالة في آداب كتابة المخطوطات.', 'edited', MachineTranslations::hash(self::TEXT), $this->admin->id], [$row->value, $row->origin, $row->source_hash, $row->reviewed_by]);
        $this->assertNotNull($row->reviewed_at);
        $this->assertSame(self::TEXT, $work->fresh()->description);
        $this->get('/ar/works/' . rawurlencode($work->getRouteKey()))->assertOk()
            ->assertSee('رسالة في آداب كتابة المخطوطات.')->assertSee('ترجمة عن الفارسية');
        $this->assertSame(['ar'], $s->fresh()->resolution['forms']);
    }

    public function test_an_arabic_correction_approved_for_both_changes_the_text_and_keys_the_translation_to_it(): void
    {
        $work = $this->work();
        $s = $this->suggest('/ar', 'work', $work->id, 'description', 'رسالة في آداب الخط.');
        $this->approve($s, ['forms' => 'both', 'other_value' => 'رساله‌ای است در آداب خط.']);

        $this->assertSame('رساله‌ای است در آداب خط.', $work->fresh()->description);
        $this->assertSame(1, MachineTranslation::count());
        $row = MachineTranslation::first();
        $this->assertSame(['رسالة في آداب الخط.', MachineTranslations::hash('رساله‌ای است در آداب خط.'), 'edited'], [$row->value, $row->source_hash, $row->origin]);
        $this->get('/ar/works/' . rawurlencode($work->getRouteKey()))->assertOk()->assertSee('رسالة في آداب الخط.')->assertSee('ترجمة عن الفارسية');

        // both without the Persian text is refused
        $again = $this->suggest('/ar', 'work', $work->id, 'description', 'رسالة أخرى.');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $again), ['applied_value' => 'رسالة أخرى.', 'outcome' => 'adopt', 'forms' => 'both'])
            ->assertSessionHasErrors();
        $this->assertSame('رسالة في آداب الخط.', MachineTranslation::first()->value);
    }

    public function test_a_persian_suggestion_for_both_gives_the_arabic_of_the_new_text(): void
    {
        $work = $this->work();
        $s = $this->suggest('', 'work', $work->id, 'description', 'رساله‌ای است در آداب خط.');
        $this->assertNull($s->locale);
        $this->approve($s, ['forms' => 'both', 'other_value' => 'رسالة في آداب الخط.']);
        $this->assertSame(['رساله‌ای است در آداب خط.', 'رسالة في آداب الخط.'], [$work->fresh()->description, MachineTranslation::first()->value]);
        $this->get('/ar/works/' . rawurlencode($work->getRouteKey()))->assertOk()->assertSee('رسالة في آداب الخط.');

        // own: the text changes and the translation, now of another wording, is no longer shown
        $s = $this->suggest('', 'work', $work->id, 'description', 'متن فارسی تازه.');
        $this->approve($s, ['forms' => 'own', 'previous_standing' => 'superseded', 'public_note' => 'تصحیح']);
        $this->assertSame('متن فارسی تازه.', $work->fresh()->description);
        $this->get('/ar/works/' . rawurlencode($work->getRouteKey()))->assertOk()->assertSee('متن فارسی تازه.')->assertDontSee('data-translation=', false);
    }

    public function test_a_typed_notes_translation_is_corrected_by_the_text_of_the_note(): void
    {
        $note = $this->note();
        $field = 'note_' . $note->id;
        $this->assertSame('نسخة جميلة الخط.', $this->deskConfig('/ar/manuscripts/' . rawurlencode($note->manuscript->getRouteKey()))['fields'][$field]['prefill'] ?? null);

        $s = $this->suggest('/ar', 'manuscript', $note->manuscript_id, $field, 'نسخة جميلة الخط جدا.');
        $this->actingAs($this->admin)->get(route('admin.suggestions.show', $s))->assertOk()
            ->assertSee('ترجمۀ این یادداشت میان همۀ نسخه‌هایی', false);
        $this->approve($s, ['forms' => 'own']);
        $row = MachineTextTranslation::first();
        $this->assertSame(['نسخة جميلة الخط جدا.', 'edited', MachineTranslations::hash(self::NOTE)], [$row->value, $row->origin, $row->source_hash]);
        $this->assertSame(self::NOTE, $note->fresh()->text);

        $s = $this->suggest('/ar', 'manuscript', $note->manuscript_id, $field, 'نسخة حسنة الخط.');
        $this->approve($s, ['forms' => 'both', 'other_value' => 'نسخه‌ای است نیکوخط.', 'previous_standing' => 'superseded', 'public_note' => 'تصحیح']);
        $this->assertSame('نسخه‌ای است نیکوخط.', $note->fresh()->text);
        $this->assertSame(2, MachineTextTranslation::count());
        $this->assertSame('نسخة حسنة الخط.', MachineTextTranslation::where('source_hash', MachineTranslations::hash('نسخه‌ای است نیکوخط.'))->value('value'));
        $this->get('/ar/manuscripts/' . rawurlencode($note->manuscript->getRouteKey()))->assertOk()->assertSee('نسخة حسنة الخط.');
    }

    public function test_a_text_without_a_shown_translation_is_as_before(): void
    {
        $work = $this->work();
        $key = rawurlencode($work->getRouteKey());
        config(['locales.supported.ar.machine_translation' => false]);
        $this->assertSame(self::TEXT, $this->deskConfig('/ar/works/' . $key)['fields']['description']['prefill']);
        $field = SuggestionRegistry::fieldOf($work, 'description');
        $this->assertTrue(LocalForms::isTranslation($work, $field));
        $this->assertFalse(LocalForms::applies($work, $field, 'ar'));
        $s = $this->suggest('/ar', 'work', $work->id, 'description', 'رسالة.');
        $this->assertSame(self::TEXT, $s->current_value);
        $this->approve($s);
        $this->assertSame('رسالة.', $work->fresh()->description);
        $this->assertSame('رسالة في آداب الكتابة.', MachineTranslation::first()->value);
    }

    public function test_the_rollback_puts_back_the_translation_as_it_was(): void
    {
        $work = $this->work();
        $before = MachineTranslation::first()->only(['value', 'origin', 'source_hash']);
        $s = $this->suggest('/ar', 'work', $work->id, 'description', 'رسالة في آداب الخط.');
        $this->approve($s, ['forms' => 'own']);
        $this->assertSame('edited', MachineTranslation::first()->origin);

        $this->actingAs($this->admin)->post(route('admin.audit-logs.rollback', AuditLog::activeForSuggestion($s->id)))->assertSessionHasNoErrors();
        $this->assertSame($before, MachineTranslation::first()->only(['value', 'origin', 'source_hash']));
        $this->assertSame(1, MachineTranslation::count());

        // a correction of both: the translation of the new text goes, the text and the first translation come back
        $s = $this->suggest('/ar', 'work', $work->id, 'description', 'رسالة أخرى.');
        $this->approve($s, ['forms' => 'both', 'other_value' => 'متن دیگر.']);
        $this->assertSame(1, MachineTranslation::count());
        $this->actingAs($this->admin)->post(route('admin.audit-logs.rollback', AuditLog::activeForSuggestion($s->id)))->assertSessionHasNoErrors();
        $this->assertSame(self::TEXT, $work->fresh()->description);
        $this->assertSame($before, MachineTranslation::first()->only(['value', 'origin', 'source_hash']));
    }

    public function test_an_import_keeps_what_a_person_corrected(): void
    {
        $work = $this->work();
        $s = $this->suggest('/ar', 'work', $work->id, 'description', 'رسالة في آداب الخط.');
        $this->approve($s, ['forms' => 'own']);

        $file = 'storage/framework/testing/sot-' . uniqid() . '.jsonl';
        @mkdir(dirname(base_path($file)), 0777, true);
        file_put_contents(base_path($file), json_encode(['type' => 'work', 'field' => 'description', 'locale' => 'ar', 'hash' => MachineTranslations::hash(self::TEXT),
            'ids' => [$work->id], 'value' => 'ترجمة آلية جديدة', 'model' => 'm', 'prompt' => 'p'], JSON_UNESCAPED_UNICODE) . "\n");
        try {
            $this->artisan('mt:import', ['file' => $file, '--write' => true])->expectsOutputToContain('kept')->assertSuccessful();
        } finally {
            @unlink(base_path($file));
        }
        $this->assertSame('رسالة في آداب الخط.', MachineTranslation::first()->value);
    }

    /** A correction of a translation the page no longer shows is not written into the Persian text */
    public function test_a_correction_of_a_translation_no_longer_shown_is_not_approved(): void
    {
        $work = $this->work();
        $s = $this->suggest('/ar', 'work', $work->id, 'description', 'رسالة في آداب كتابة المخطوطات.');
        // the Persian text changed since: the translation is of another wording now
        $work->update(['description' => 'رساله‌ای است در آداب کتابت و خوشنویسی.']);

        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => $s->suggested_value, 'outcome' => 'adopt', 'forms' => 'own'])
            ->assertSessionHasErrors();
        $this->assertSame('رساله‌ای است در آداب کتابت و خوشنویسی.', $work->fresh()->description);
        $this->assertSame('pending', $s->fresh()->status);
        $this->assertSame('رسالة في آداب الكتابة.', MachineTranslation::first()->value);
    }
}
