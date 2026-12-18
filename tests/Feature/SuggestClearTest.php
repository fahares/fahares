<?php

namespace Tests\Feature;

use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A reader may say that a value is wrong and the right one is not known (step 14.690): the suggestion form asks for
 * the field to be emptied, as the reviewer's convert form could since step 14.60.
 */
class SuggestClearTest extends TestCase
{
    protected Manuscript $ms;

    protected Person $scribe;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $work = Work::create(['primary_title' => 'اثر آزمون خالی', 'clean_title' => 'اثر آزمون خالی', 'slug' => 'sc-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $this->scribe = Person::create(['name' => 'کاتب نادرست', 'normalized_name' => 'کاتب نادرست', 'slug' => 'sc-p-' . uniqid()]);
        $this->ms = Manuscript::create(['work_id' => $work->id, 'shelfmark' => '۴۵', 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'scribe_id' => $this->scribe->id, 'scribe_name' => 'کاتب نادرست', 'copy_place' => null]);
        $this->user = User::create(['name' => 'پژوهشگر خالی', 'email' => uniqid('sc-') . '@example.test', 'password' => 'password123', 'role' => 'user']);
        $this->user->markEmailAsVerified();
    }

    protected function suggest(array $data)
    {
        return $this->actingAs($this->user)->postJson('/suggestions', $data + [
            'type' => 'manuscript', 'id' => $this->ms->id, 'kind' => 'field', 'rationale_citation' => 'ترقیمۀ نسخه نام کاتب را ندارد',
        ]);
    }

    public function test_the_form_offers_to_empty_a_field_that_has_a_value()
    {
        $html = $this->actingAs($this->user)->get(route('manuscripts.show', $this->ms))->assertOk()->getContent();
        $this->assertStringContainsString('data-suggest-clear', $html);
        $this->assertMatchesRegularExpression('/"scribe_name":\{[^}]*"clearable":true/u', str_replace('\u0022', '"', $html));
        // an empty field has nothing to empty, a yes/no flag no empty state
        $this->assertMatchesRegularExpression('/"copy_place":\{[^}]*"clearable":false/u', str_replace('\u0022', '"', $html));
        $this->assertMatchesRegularExpression('/"is_autograph":\{[^}]*"clearable":false/u', str_replace('\u0022', '"', $html));
    }

    public function test_a_reader_asks_for_the_scribe_to_be_emptied_and_the_reviewer_approves_it()
    {
        // an empty value still needs the mark
        $this->suggest(['field_name' => 'scribe_name', 'suggested_value' => ''])->assertStatus(422)->assertJsonValidationErrors('suggested_value');

        $this->suggest(['field_name' => 'scribe_name', 'suggested_value' => 'نام فرستاده‌شده', 'person_id' => $this->scribe->id, 'clear' => '1'])->assertOk();
        $s = FieldSuggestion::where('suggestable_id', $this->ms->id)->sole();
        $this->assertSame(['scribe_name', '', 'کاتب نادرست'], [$s->field_name, $s->suggested_value, $s->current_value]);
        $this->assertSame(['clear' => true], $s->payload);

        // the reader's own list shows what was asked
        $this->actingAs($this->user)->get('/fa/my/suggestions')->assertOk()->assertSee(__(\App\Suggestions\SuggestionRegistry::CLEAR_LABEL));

        $admin = User::create(['name' => 'داور خالی', 'email' => uniqid('sc-admin-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('value="clear" checked', false);
        $this->actingAs($admin)->post("/admin/suggestions/{$s->id}/approve", ['person_pick' => 'clear', 'outcome' => 'adopt'])->assertSessionHasNoErrors();
        $this->ms->refresh();
        $this->assertNull($this->ms->scribe_name);
        $this->assertNull($this->ms->scribe_id);
        $this->assertSame('approved', $s->fresh()->status);
    }

    public function test_a_text_field_is_emptied_too()
    {
        $this->ms->update(['copy_place' => 'اصفهان']);
        $this->suggest(['field_name' => 'copy_place', 'clear' => '1'])->assertOk();
        $s = FieldSuggestion::where('suggestable_id', $this->ms->id)->sole();

        $admin = User::create(['name' => 'داور خالی', 'email' => uniqid('sc-admin-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->post("/admin/suggestions/{$s->id}/approve", ['applied_value' => '', 'outcome' => 'adopt'])->assertSessionHasNoErrors();
        $this->assertNull($this->ms->fresh()->copy_place);
    }

    public function test_a_flag_or_an_empty_field_cannot_be_asked_empty()
    {
        $this->suggest(['field_name' => 'is_autograph', 'clear' => '1'])->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->suggest(['field_name' => 'copy_place', 'clear' => '1'])->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        // ...and the ground is still needed
        $this->suggest(['field_name' => 'scribe_name', 'clear' => '1', 'rationale_citation' => ''])->assertStatus(422)->assertJsonValidationErrors('rationale_citation');
        $this->assertSame(0, FieldSuggestion::where('suggestable_id', $this->ms->id)->count());
    }

    public function test_the_submitter_edits_it_back_into_a_value()
    {
        $this->suggest(['field_name' => 'scribe_name', 'clear' => '1'])->assertOk();
        $s = FieldSuggestion::where('suggestable_id', $this->ms->id)->sole();

        // the edit form opens with the box ticked
        $html = $this->actingAs($this->user)->get(route('manuscripts.show', $this->ms) . '?edit_suggestion=' . $s->id)->assertOk()->getContent();
        $this->assertStringContainsString('"clear":true', str_replace('\u0022', '"', $html));

        $this->actingAs($this->user)->postJson(route('my.suggestions.update', $s), ['suggested_value' => 'کاتب درست', 'rationale_citation' => 'ترقیمۀ نسخه'])->assertOk();
        $s->refresh();
        $this->assertSame('کاتب درست', $s->suggested_value);
        $this->assertEmpty($s->payload['clear'] ?? null);
    }
}
