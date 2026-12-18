<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\FieldSuggestionRevision;
use App\Models\Manuscript;
use App\Models\User;
use App\Models\Work;
use App\Notifications\Notice;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** The submitter edits a suggestion until it is approved, and takes it back while it waits (backlog item 33, step 14.481). */
class SuggestionEditTest extends TestCase
{
    protected User $admin;
    protected User $user;
    protected array $works = [];
    protected array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::firstOrCreate(['email' => 'test-admin@fahares.net'], ['name' => 'Admin Tester', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->forceFill(['role' => 'admin', 'email_verified_at' => $this->admin->email_verified_at ?? now()])->save();
        $this->user = $this->user();
    }

    protected function tearDown(): void
    {
        $workIds = array_map(fn ($w) => $w->id, $this->works);
        $msIds = Manuscript::whereIn('work_id', $workIds)->pluck('id')->all();
        $ids = FieldSuggestion::whereIn('user_id', array_map(fn ($u) => $u->id, $this->users))->pluck('id');
        AuditLog::where('auditable_type', FieldSuggestion::class)->whereIn('auditable_id', $ids)->delete();
        FieldSuggestion::whereIn('id', $ids)->delete();
        AuditLog::where('auditable_type', Manuscript::class)->whereIn('auditable_id', $msIds)->delete();
        Manuscript::whereIn('id', $msIds)->delete();
        Work::whereIn('id', $workIds)->delete();
        User::whereIn('id', array_map(fn ($u) => $u->id, $this->users))->delete();

        parent::tearDown();
    }

    protected function user(): User
    {
        $user = $this->users[] = User::create(['name' => 'پژوهشگر ویرایش', 'email' => 'edit-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        $user->markEmailAsVerified();

        return $user;
    }

    protected function work(): Work
    {
        return $this->works[] = Work::create(['primary_title' => 'اثر آزمون ویرایش ' . uniqid(), 'clean_title' => 'اثر آزمون ویرایش', 'slug' => 'test-edit-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
    }

    protected function manuscript(array $attributes = []): Manuscript
    {
        return Manuscript::create($attributes + ['work_id' => $this->work()->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
    }

    /** A field correction of the copy place, sent by the user */
    protected function suggestPlace(Manuscript $m, string $value = 'هرات'): FieldSuggestion
    {
        $this->actingAs($this->user)->postJson('/suggestions', [
            'type' => 'manuscript', 'id' => $m->id, 'kind' => 'field', 'field_name' => 'copy_place',
            'suggested_value' => $value, 'rationale_citation' => 'ترقیمۀ نسخه',
        ])->assertOk();

        return FieldSuggestion::where('user_id', $this->user->id)->latest('id')->firstOrFail();
    }

    protected function edit(FieldSuggestion $s, array $data)
    {
        return $this->actingAs($this->user)->postJson("/my/suggestions/{$s->id}/edit", $data);
    }

    public function test_a_pending_suggestion_is_edited_and_a_decision_on_the_older_text_is_refused()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $s = $this->suggestPlace($m);

        // only its submitter edits it, and only with a change
        $this->actingAs($this->user())->postJson("/my/suggestions/{$s->id}/edit", ['suggested_value' => 'بلخ'])->assertForbidden();
        $this->edit($s, ['suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمۀ نسخه'])->assertStatus(422)->assertJsonValidationErrors('form');
        // the citation is checked as for a new suggestion
        $this->edit($s, ['suggested_value' => 'بلخ', 'rationale_citation' => ''])->assertStatus(422)->assertJsonValidationErrors('rationale_citation');

        // the kind and the field stay, whatever the form sends
        $this->edit($s, ['kind' => 'general', 'field_name' => 'shelfmark', 'suggested_value' => 'بلخ', 'rationale_citation' => 'ترقیمۀ نسخه، برگ آخر'])
            ->assertOk()->assertJsonPath('message', 'ویرایش شما ذخیره شد؛ داور نسخۀ تازه را می‌بیند.');
        $s->refresh();
        $this->assertSame(['field', 'copy_place', 'بلخ', 'ترقیمۀ نسخه، برگ آخر', 'pending', 1], [$s->kind, $s->field_name, $s->suggested_value, $s->rationale_citation, $s->status, $s->revision]);
        $this->assertNotNull($s->edited_at);
        $revision = FieldSuggestionRevision::where('field_suggestion_id', $s->id)->sole();
        $this->assertSame(['edit', 'pending', 'هرات', 'تبریز'], [$revision->action, $revision->status_before, $revision->before['suggested_value'], $revision->before['current_value']]);
        $this->assertSame('هرات', AuditLog::where('auditable_type', FieldSuggestion::class)->where('auditable_id', $s->id)->where('action', 'suggestion_edit')->sole()->old_values['suggested_value']);
        Notification::assertSentTo($this->admin, Notice::class, fn (Notice $n) => $n->noticeType === 'suggestion.edited');

        // the reviewer sees the change, and a decision taken on the page of the older text is refused
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()
            ->assertSee('data-revisions', false)->assertSee('پیشنهاددهنده ۱ بار ویرایش کرده است')
            ->assertSee('name="revision" value="1"', false);
        $this->post("/admin/suggestions/{$s->id}/approve", ['applied_value' => 'هرات', 'outcome' => 'adopt', 'revision_category' => 'scholarly_correction', 'revision' => 0])
            ->assertRedirect("/admin/suggestions/{$s->id}")->assertSessionHas('error');
        $this->assertSame('pending', $s->fresh()->status);
        $this->assertSame('تبریز', $m->fresh()->copy_place);
        $this->post("/admin/suggestions/{$s->id}/approve", ['applied_value' => 'بلخ', 'outcome' => 'adopt', 'revision_category' => 'scholarly_correction', 'revision' => 1])
            ->assertRedirect('/admin/suggestions');
        $this->assertSame('بلخ', $m->fresh()->copy_place);

        // approved: no longer edited
        $this->edit($s, ['suggested_value' => 'سمرقند', 'rationale_citation' => 'ترقیمۀ نسخه'])->assertStatus(409);
        $this->actingAs($this->user)->get('/fa/my/suggestions')->assertOk()->assertDontSee('data-edit-suggestion', false);
    }

    public function test_an_edit_reopens_a_rejected_suggestion()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $s = $this->suggestPlace($m);
        $this->actingAs($this->admin)->post("/admin/suggestions/{$s->id}/reject", ['public_note' => 'مستند ناکافی', 'revision' => 0])->assertRedirect('/admin/suggestions');

        $this->actingAs($this->user)->get('/fa/my/suggestions')->assertOk()
            ->assertSee('ویرایش و ارسال دوباره')->assertDontSee('data-retract-suggestion', false)
            ->assertSee('edit_suggestion=' . $s->id, false);

        // a rejected suggestion goes back only with a change
        $this->edit($s, ['suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمۀ نسخه'])->assertStatus(422);
        $this->edit($s, ['suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمۀ نسخه، برگ ۲۱۰ب'])
            ->assertOk()->assertJsonPath('message', 'پیشنهاد ویرایش شد و دوباره به صف داوری رفت.');
        $s->refresh();
        $this->assertSame('pending', $s->status);
        $this->assertNull($s->reviewed_by);
        $this->assertNull($s->reviewed_at);
        $this->assertNull($s->public_note);
        $revision = $s->revisions()->sole();
        $this->assertSame(['rejected', 'مستند ناکافی'], [$revision->status_before, $revision->before['public_note']]);
        $this->assertTrue(FieldSuggestion::inQueue()->whereKey($s->id)->exists());
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('یادداشت داور در رد پیشین');
    }

    public function test_a_suggestion_is_taken_back_and_sent_again()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $s = $this->suggestPlace($m);
        $s->update(['awaiting_reply_since' => now()]);

        $this->actingAs($this->user)->post("/my/suggestions/{$s->id}/retract")->assertRedirect()->assertSessionHas('success');
        $s->refresh();
        $this->assertSame([FieldSuggestion::RETRACTED, 1], [$s->status, $s->revision]);
        $this->assertNull($s->reviewed_at);
        $this->assertNull($s->awaiting_reply_since);
        $this->assertFalse(FieldSuggestion::inQueue()->whereKey($s->id)->exists());
        $this->actingAs($this->user)->post("/my/suggestions/{$s->id}/retract")->assertStatus(409);
        // a reviewer's decision taken on the page before it was taken back
        $this->actingAs($this->admin)->post("/admin/suggestions/{$s->id}/reject", ['public_note' => 'نه', 'revision' => 0])->assertSessionHas('error');
        $this->assertSame(FieldSuggestion::RETRACTED, $s->fresh()->status);

        // sent again as it was
        $this->edit($s, ['suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمۀ نسخه'])->assertOk();
        $this->assertSame(['pending', 2], [$s->fresh()->status, $s->fresh()->revision]);
    }

    public function test_an_edit_answers_the_reviewers_question()
    {
        $s = $this->suggestPlace($this->manuscript(['copy_place' => 'تبریز']));
        $s->update(['awaiting_reply_since' => now()]);
        $this->assertFalse(FieldSuggestion::inQueue()->whereKey($s->id)->exists());

        $this->edit($s, ['suggested_value' => 'بلخ', 'rationale_citation' => 'ترقیمۀ نسخه'])->assertOk();
        $s->refresh();
        $this->assertNull($s->awaiting_reply_since);
        $this->assertSame('answered', $s->reply_state);
        $this->assertTrue(FieldSuggestion::inQueue()->whereKey($s->id)->exists());
    }

    public function test_the_target_of_a_relation_is_changed_and_the_record_page_opens_the_form_for_it()
    {
        $m = $this->manuscript();
        [$first, $second] = [$this->work(), $this->work()];
        $this->actingAs($this->user)->postJson('/suggestions', [
            'type' => 'manuscript', 'id' => $m->id, 'kind' => 'relation', 'field_name' => 'move_to_work',
            'target_id' => $first->id, 'suggested_value' => '', 'rationale_citation' => 'مقایسۀ دو فهرست',
        ])->assertOk();
        $s = FieldSuggestion::where('user_id', $this->user->id)->latest('id')->firstOrFail();

        // the form opens on the record's page, for its submitter only
        // the form's config is JSON inside JSON.parse('…'): its slashes are escaped twice
        $form = fn () => str_replace("\\", "", $this->get(route('manuscripts.show', $m) . '?edit_suggestion=' . $s->id)->assertOk()->getContent());
        $this->actingAs($this->user);
        $this->assertStringContainsString("my/suggestions/{$s->id}/edit", $form());
        $this->actingAs($this->user());
        $this->assertStringNotContainsString("my/suggestions/{$s->id}/edit", $form());

        $this->edit($s, ['target_id' => $second->id, 'suggested_value' => '', 'rationale_citation' => 'مقایسۀ دو فهرست'])->assertOk();
        $s->refresh();
        $this->assertSame([$second->id, 'move_to_work'], [$s->payload['target_id'], $s->field_name]);
        $this->assertSame($first->id, $s->revisions()->sole()->before['payload']['target_id']);
        // ...checked as a new one: a relation needs its target
        $this->edit($s, ['target_id' => null, 'suggested_value' => '', 'rationale_citation' => 'مقایسۀ دو فهرست'])->assertStatus(422)->assertJsonValidationErrors('target_id');
    }

    public function test_site_feedback_is_edited_from_the_users_page()
    {
        $this->actingAs($this->user)->postJson('/feedback', ['category' => 'bug', 'message' => 'جستجو کار نمی‌کند'])->assertOk();
        $s = FieldSuggestion::where('user_id', $this->user->id)->where('kind', 'feedback')->sole();

        $this->get('/fa/my/suggestions')->assertOk()->assertSee('data-edit-suggestion', false)->assertSee(route('my.suggestions.update', $s), false);
        $this->post("/my/suggestions/{$s->id}/edit", ['suggested_value' => 'جستجوی عنوان با «ال» کار نمی‌کند'])->assertRedirect('/fa/my/suggestions');
        $this->assertSame(['جستجوی عنوان با «ال» کار نمی‌کند', 'bug', 1], [$s->fresh()->suggested_value, $s->fresh()->field_name, $s->fresh()->revision]);
    }
}
