<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\MachineTextTranslation;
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
 * Step 14.683 (backlog item 193): the two old lists of notes of a copy («فوائد و رسائل» and «یادداشت‌های فهرست‌نگار»)
 * take suggestions, and on the Arabic page the suggestion is about the translation of each note.
 */
class OldNoteListsSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private const E1 = 'یادداشت نخست فهرست‌نگار';

    private const E2 = 'یادداشت دوم فهرست‌نگار';

    private const R1 = 'فایدۀ نخست';

    private User $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['locales.supported.ar.status' => 'public', 'locales.supported.ar.machine_translation' => true]);
        Notification::fake();
        $this->member = User::create(['name' => 'باحث', 'email' => 'onl-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        $this->member->markEmailAsVerified();
        $this->admin = User::create(['name' => 'داور', 'email' => 'onl-admin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->markEmailAsVerified();
    }

    private function copy(array $metadata): Manuscript
    {
        $work = Work::create(['primary_title' => 'اثر یادداشت‌ها', 'clean_title' => 'اثر یادداشت‌ها', 'slug' => 'onl-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'shelfmark' => '77/1', 'metadata' => $metadata]);
    }

    private function translate(string $text, string $value, string $origin = 'machine'): MachineTextTranslation
    {
        return MachineTextTranslation::create(['source_hash' => MachineTranslations::hash($text), 'locale' => 'ar', 'value' => $value, 'origin' => $origin, 'model' => 'm']);
    }

    private function suggest(string $prefix, Manuscript $copy, string $field, string $value): FieldSuggestion
    {
        $this->actingAs($this->member)->postJson($prefix . '/suggestions', ['type' => 'manuscript', 'id' => $copy->id, 'kind' => 'field',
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

    private function url(Manuscript $copy, string $prefix = '/fa'): string
    {
        return $prefix . '/manuscripts/' . rawurlencode($copy->getRouteKey());
    }

    public function test_both_sections_have_the_suggest_button_and_the_fields_exist_only_while_the_lists_are_shown(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2], 'residual_notes' => self::R1]);
        $this->get($this->url($copy))->assertOk()->assertSee('data-suggest-field="editorial_notes"', false)->assertSee('data-suggest-field="residual_notes"', false);
        $fields = $this->deskConfig($this->url($copy))['fields'];
        $this->assertSame(self::E1 . "\n" . self::E2, $fields['editorial_notes']['prefill']);
        $this->assertSame(self::R1, $fields['residual_notes']['prefill']);

        // a copy with a typed note of the import has neither list
        $typed = $this->copy(['editorial_notes' => [self::E1], 'residual_notes' => [self::R1]]);
        ManuscriptNote::create(['manuscript_id' => $typed->id, 'position' => 1, 'type' => 'cataloguer', 'text' => 'یادداشت', 'typed_by' => 'import']);
        $this->assertNull(SuggestionRegistry::fieldOf($typed->fresh(), 'editorial_notes'));
        $this->assertNull(SuggestionRegistry::fieldOf($typed->fresh(), 'residual_notes'));
        $this->get($this->url($typed))->assertOk()->assertDontSee('data-suggest-field="editorial_notes"', false);

        // an empty list is no field
        $empty = $this->copy(['editorial_notes' => [], 'residual_notes' => '']);
        $this->assertNull(SuggestionRegistry::fieldOf($empty, 'editorial_notes'));
        $this->assertNull(SuggestionRegistry::fieldOf($empty, 'residual_notes'));
    }

    public function test_a_persian_suggestion_for_each_list_is_approved_and_shown(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2], 'residual_notes' => self::R1]);
        $s = $this->suggest('', $copy, 'editorial_notes', self::E1 . "\nیادداشت سوم");
        $this->assertSame(self::E1 . "\n" . self::E2, $s->current_value);
        $this->approve($s);
        $this->assertSame([self::E1, 'یادداشت سوم'], $copy->fresh()->editorial_notes_list);

        // residual notes stored as one string: read as one item, stored as a list once approved
        $s = $this->suggest('', $copy, 'residual_notes', "فایدۀ نخست اصلاح‌شده\nفایدۀ دوم");
        $this->assertSame(self::R1, $s->current_value);
        $this->approve($s);
        $fresh = $copy->fresh();
        $this->assertSame(['فایدۀ نخست اصلاح‌شده', 'فایدۀ دوم'], $fresh->metadata['residual_notes']);
        $this->assertSame(['فایدۀ نخست اصلاح‌شده', 'فایدۀ دوم'], $fresh->residualNoteParts());
        $this->assertSame('فایدۀ نخست اصلاح‌شده ؛ فایدۀ دوم', $fresh->residual_notes_text);
        $this->get($this->url($copy))->assertOk()->assertSee('فایدۀ دوم')->assertSee('یادداشت سوم');

        // stored as a list already
        $other = $this->copy(['residual_notes' => ['الف', 'ب']]);
        $s = $this->suggest('', $other, 'residual_notes', "الف\nب\nج");
        $this->approve($s);
        $this->assertSame(['الف', 'ب', 'ج'], $other->fresh()->metadata['residual_notes']);
    }

    public function test_the_arabic_form_has_the_translations_and_the_persian_note_where_there_is_none(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2]]);
        $this->translate(self::E1, 'الملاحظة الأولى.');
        $field = SuggestionRegistry::fieldOf($copy, 'editorial_notes');
        $this->assertTrue(LocalForms::isTranslation($copy, $field));
        $this->assertTrue(LocalForms::applies($copy, $field, 'ar'));
        $this->assertFalse(LocalForms::applies($copy, $field, 'fa'));
        $this->assertSame("الملاحظة الأولى.\n" . self::E2, LocalForms::current($copy, $field, 'ar'));
        $this->assertSame("الملاحظة الأولى.\n" . self::E2, $this->deskConfig($this->url($copy, '/ar'))['fields']['editorial_notes']['prefill']);
        $this->assertSame(self::E1 . "\n" . self::E2, $this->deskConfig($this->url($copy))['fields']['editorial_notes']['prefill']);

        // no translation at all: the form is the Persian one, as before
        MachineTextTranslation::query()->delete();
        $this->assertFalse(LocalForms::applies($copy->fresh(), $field, 'ar'));
        // translations turned off
        $this->translate(self::E1, 'الملاحظة الأولى.');
        config(['locales.supported.ar.machine_translation' => false]);
        $this->assertFalse(LocalForms::applies($copy->fresh(), $field, 'ar'));
    }

    public function test_an_arabic_correction_for_itself_changes_only_the_changed_notes_translation(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2]]);
        $this->translate(self::E1, 'الملاحظة الأولى.');
        $metadata = $copy->fresh()->metadata;
        $s = $this->suggest('/ar', $copy, 'editorial_notes', "الملاحظة الأولى.\nالملاحظة الثانية.");
        $this->assertSame('ar', $s->locale);
        $this->assertSame("الملاحظة الأولى.\n" . self::E2, $s->current_value);

        $this->actingAs($this->admin)->get(route('admin.suggestions.show', $s))->assertOk()->assertSee('این متن در صفحۀ عربی ترجمه دارد');
        $this->approve($s, ['forms' => 'own']);

        $this->assertSame($metadata, $copy->fresh()->metadata);
        $this->assertSame(2, MachineTextTranslation::count());
        $first = MachineTextTranslation::where('source_hash', MachineTranslations::hash(self::E1))->first();
        $this->assertSame(['الملاحظة الأولى.', 'machine'], [$first->value, $first->origin]);
        $second = MachineTextTranslation::where('source_hash', MachineTranslations::hash(self::E2))->first();
        $this->assertSame(['الملاحظة الثانية.', 'edited', $this->admin->id], [$second->value, $second->origin, $second->reviewed_by]);
        $this->assertNotNull($second->reviewed_at);
        $this->get($this->url($copy, '/ar'))->assertOk()->assertSee('الملاحظة الثانية.');
    }

    public function test_a_correction_for_both_changes_the_persian_list_and_keys_the_arabic_lines_to_the_new_notes(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2]]);
        $this->translate(self::E1, 'الملاحظة الأولى.');
        $s = $this->suggest('/ar', $copy, 'editorial_notes', "الملاحظة الأولى.\nالملاحظة الثانية.");
        $this->approve($s, ['forms' => 'both', 'other_value' => self::E1 . "\nیادداشت دوم اصلاح‌شده"]);

        $this->assertSame([self::E1, 'یادداشت دوم اصلاح‌شده'], $copy->fresh()->editorial_notes_list);
        $row = MachineTextTranslation::where('source_hash', MachineTranslations::hash('یادداشت دوم اصلاح‌شده'))->first();
        $this->assertSame(['الملاحظة الثانية.', 'edited'], [$row->value, $row->origin]);
        $this->assertSame('الملاحظة الأولى.', MachineTextTranslation::where('source_hash', MachineTranslations::hash(self::E1))->value('value'));
        $this->get($this->url($copy, '/ar'))->assertOk()->assertSee('الملاحظة الثانية.');

        // a Persian suggestion for both: the Arabic of the new list, line by line
        $s = $this->suggest('', $copy, 'editorial_notes', self::E1 . "\nیادداشت سوم");
        $this->assertNull($s->locale);
        $this->approve($s, ['forms' => 'both', 'other_value' => "الملاحظة الأولى.\nالملاحظة الثالثة.", 'previous_standing' => 'superseded', 'public_note' => 'تصحیح']);
        $this->assertSame([self::E1, 'یادداشت سوم'], $copy->fresh()->editorial_notes_list);
        $this->assertSame('الملاحظة الثالثة.', MachineTextTranslation::where('source_hash', MachineTranslations::hash('یادداشت سوم'))->value('value'));

        // both with another count of lines than the new list is refused, and nothing changes
        $s = $this->suggest('', $copy, 'editorial_notes', self::E1);
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => self::E1, 'outcome' => 'adopt', 'forms' => 'both',
            'other_value' => "الأولى\nالثانية", 'previous_standing' => 'superseded', 'public_note' => 'تصحیح']);
        $this->assertSame('pending', $s->fresh()->status);
        $this->assertSame([self::E1, 'یادداشت سوم'], $copy->fresh()->editorial_notes_list);
    }

    public function test_a_wrong_count_of_lines_or_an_emptied_line_is_refused(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2]]);
        $this->translate(self::E1, 'الملاحظة الأولى.');
        $s = $this->suggest('/ar', $copy, 'editorial_notes', 'ملاحظة واحدة فقط.');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => $s->suggested_value, 'outcome' => 'adopt', 'forms' => 'own']);
        $this->assertSame('pending', $s->fresh()->status);
        $this->assertSame(1, MachineTextTranslation::count());
        $this->assertSame('الملاحظة الأولى.', MachineTextTranslation::first()->value);

        $field = SuggestionRegistry::fieldOf($copy, 'editorial_notes');
        $this->expectExceptionMessage('شمار سطرها باید با شمار یادداشت‌های رکورد یکی باشد');
        LocalForms::write($copy, $field, 'ar', 'واحد', $this->admin->id);
    }

    public function test_a_correction_of_translations_no_longer_shown_is_not_approved(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2]]);
        $this->translate(self::E1, 'الملاحظة الأولى.');
        $s = $this->suggest('/ar', $copy, 'editorial_notes', "الملاحظة الأولى.\nالملاحظة الثانية.");
        MachineTextTranslation::query()->delete();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => $s->suggested_value, 'outcome' => 'adopt', 'forms' => 'own']);
        $this->assertSame('pending', $s->fresh()->status);
        $this->assertSame([self::E1, self::E2], $copy->fresh()->editorial_notes_list);
    }

    public function test_an_emptied_line_throws(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2, 'سوم']]);
        $this->translate(self::E1, 'الملاحظة الأولى.');
        $field = SuggestionRegistry::fieldOf($copy, 'editorial_notes');
        $this->expectExceptionMessage('نمی‌تواند خالی بماند');
        LocalForms::write($copy, $field, 'ar', "الأولى\n\nالثالثة", $this->admin->id);
    }

    public function test_a_note_with_line_breaks_is_one_line_of_the_form(): void
    {
        $note = "سطر یک\nسطر دو";
        $copy = $this->copy(['residual_notes' => [$note, 'ب']]);
        $field = SuggestionRegistry::fieldOf($copy, 'residual_notes');
        $this->assertSame("سطر یک سطر دو\nب", SuggestionRegistry::currentValue($copy, $field));
        $this->translate($note, "السطر الأول\nالسطر الثاني");
        $this->assertSame("السطر الأول السطر الثاني\nب", LocalForms::current($copy, $field, 'ar'));
        // an untouched line writes nothing, so a note with line breaks keeps its translation
        $written = LocalForms::write($copy, $field, 'ar', "السطر الأول السطر الثاني\nباء", $this->admin->id);
        $this->assertCount(1, $written['new']['machine_translation']['rows']);
        $this->assertSame("السطر الأول\nالسطر الثاني", MachineTextTranslation::where('source_hash', MachineTranslations::hash($note))->value('value'));
        $this->assertSame('باء', MachineTextTranslation::where('source_hash', MachineTranslations::hash('ب'))->value('value'));
    }

    public function test_the_rollback_puts_the_translations_back(): void
    {
        $copy = $this->copy(['editorial_notes' => [self::E1, self::E2]]);
        $this->translate(self::E1, 'الملاحظة الأولى.');
        $before = MachineTextTranslation::first()->only(['value', 'origin', 'source_hash']);

        $s = $this->suggest('/ar', $copy, 'editorial_notes', "الملاحظة الأولى المصححة.\nالملاحظة الثانية.");
        $this->approve($s, ['forms' => 'own']);
        $this->assertSame(2, MachineTextTranslation::count());
        $this->actingAs($this->admin)->post(route('admin.audit-logs.rollback', AuditLog::activeForSuggestion($s->id)))->assertSessionHasNoErrors();
        $this->assertSame(1, MachineTextTranslation::count());
        $this->assertSame($before, MachineTextTranslation::first()->only(['value', 'origin', 'source_hash']));

        // both: the list and the translations come back
        $s = $this->suggest('/ar', $copy, 'editorial_notes', "الملاحظة الأولى.\nالثانية.");
        $this->approve($s, ['forms' => 'both', 'other_value' => self::E1 . "\nدومی", 'previous_standing' => 'superseded', 'public_note' => 'تصحیح']);
        $this->assertSame([self::E1, 'دومی'], $copy->fresh()->editorial_notes_list);
        $this->actingAs($this->admin)->post(route('admin.audit-logs.rollback', AuditLog::activeForSuggestion($s->id)))->assertSessionHasNoErrors();
        $this->assertSame([self::E1, self::E2], $copy->fresh()->editorial_notes_list);
        $this->assertSame(1, MachineTextTranslation::count());
        $this->assertSame($before, MachineTextTranslation::first()->only(['value', 'origin', 'source_hash']));
    }

    public function test_the_old_single_row_log_shape_is_still_restored(): void
    {
        $this->translate(self::E1, 'قديم', 'edited');
        $key = ['source_hash' => MachineTranslations::hash(self::E1), 'locale' => 'ar'];
        $row = MachineTextTranslation::where($key)->first()->getAttributes();
        MachineTextTranslation::where($key)->update(['value' => 'جديد']);
        LocalForms::restoreTranslation(['table' => 'machine_text_translations', 'key' => $key, 'row' => $row]);
        $this->assertSame('قديم', MachineTextTranslation::where($key)->value('value'));
    }
}
