<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Person;
use App\Models\User;
use App\Suggestions\ProtectedColumns;
use Tests\TestCase;

/**
 * The edit mode of the record pages (backlog item 67, step 14.454): a reviewer edits a field in place through
 * admin.suggestions.direct-edit, which says what the field now holds and which log takes it back; the reviewer may
 * take back their own edit for a quarter of an hour.
 */
class EditModeTest extends TestCase
{
    private array $people = [];
    private array $users = [];

    protected function tearDown(): void
    {
        AuditLog::where('auditable_type', Person::class)->whereIn('auditable_id', $this->people)->delete();
        FieldSuggestion::where('suggestable_type', Person::class)->whereIn('suggestable_id', $this->people)->delete();
        Person::whereIn('id', $this->people)->delete();
        User::whereIn('id', $this->users)->delete();
        parent::tearDown();
    }

    private function person(): Person
    {
        $person = Person::create(['name' => 'شخص حالت ویرایش ' . uniqid(), 'normalized_name' => 'شخص حالت ویرایش', 'slug' => 'test-edit-mode-' . uniqid(), 'bio_notes' => 'متن کهنه']);
        $this->people[] = $person->id;

        return $person;
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
        $this->users[] = $user->id;

        return $user;
    }

    private function edit(Person $person, string $value)
    {
        return $this->postJson(route('admin.suggestions.direct-edit'), ['type' => 'person', 'id' => $person->id, 'field_name' => 'bio_notes', 'suggested_value' => $value]);
    }

    public function test_the_edit_mode_is_offered_to_reviewers_only()
    {
        $person = $this->person();
        $this->actingAs($this->user('editor'))->get(route('people.show', $person))->assertOk()
            ->assertSee('<meta name="edit-mode" content="1">', false)->assertSee('data-edit-mode-toggle', false)->assertSee('data-inline-editor', false);
        $this->actingAs($this->user('user'))->get(route('people.show', $person))->assertOk()
            ->assertDontSee('name="edit-mode"', false)->assertDontSee('data-edit-mode-toggle', false);
    }

    public function test_an_edit_in_place_says_what_the_field_holds_and_can_be_taken_back()
    {
        $person = $this->person();
        $editor = $this->user('editor');
        $data = $this->actingAs($editor)->edit($person, "  متن تازه\r\n")->assertOk()->json();

        $this->assertSame('متن تازه', $person->fresh()->bio_notes);
        $this->assertSame(['current' => 'متن تازه', 'prefill' => 'متن تازه', 'pair' => null], $data['field']);
        $log = AuditLog::findOrFail($data['log_id']);
        $this->assertTrue($log->new_values['direct_edit']);
        // ...protected from the corpus sync like any reviewed correction
        $this->assertSame([], ProtectedColumns::for(Person::class)->strip($person->id, ['bio_notes' => 'متن پیکره']));

        // the same value again changes nothing, and there is nothing to take back
        $this->assertNull($this->edit($person, 'متن تازه')->assertOk()->json('log_id'));

        $this->postJson(route('admin.suggestions.direct-edit.undo', $log))->assertOk();
        $this->assertSame('متن کهنه', $person->fresh()->bio_notes);
        // ...once
        $this->postJson(route('admin.suggestions.direct-edit.undo', $log))->assertStatus(422);
    }

    public function test_only_ones_own_recent_edit_is_taken_back()
    {
        $person = $this->person();
        $first = $this->user('editor');
        $logId = $this->actingAs($first)->edit($person, 'متن یکم')->json('log_id');

        // someone else's edit, or a reader without the permission
        $this->actingAs($this->user('editor'))->postJson(route('admin.suggestions.direct-edit.undo', $logId))->assertForbidden();
        $this->actingAs($this->user('user'))->postJson(route('admin.suggestions.direct-edit.undo', $logId))->assertForbidden();

        // a later edit of the same field comes first
        $this->actingAs($first)->edit($person, 'متن دوم')->assertOk();
        $this->postJson(route('admin.suggestions.direct-edit.undo', $logId))->assertStatus(422);
        $this->assertSame('متن دوم', $person->fresh()->bio_notes);

        // after a quarter of an hour, the audit log undoes it
        $this->travel(16)->minutes();
        $last = AuditLog::where('auditable_type', Person::class)->where('auditable_id', $person->id)->latest('id')->first();
        $this->postJson(route('admin.suggestions.direct-edit.undo', $last))->assertStatus(422)->assertJsonFragment(['message' => 'زمان بازگردانی گذشته است؛ از لاگ ممیزی بازگردانید.']);
    }

    private function reading(Person $person, string $value, array $extra = [])
    {
        return $this->postJson(route('admin.suggestions.direct-reading'), ['type' => 'person', 'id' => $person->id, 'field_name' => 'bio_notes', 'suggested_value' => $value] + $extra);
    }

    /** Phase 2 (step 14.458): a correction of substance is filed as an adopted reading with its source. */
    public function test_a_documented_edit_is_an_adopted_reading_in_the_public_history()
    {
        $person = $this->person();
        $editor = $this->user('editor');
        $this->actingAs($editor)->get(route('people.show', $person))->assertOk()->assertSee('data-inline-documented', false);

        $this->reading($person, 'متن مستند')->assertStatus(422)->assertJsonValidationErrors('rationale_citation');
        $data = $this->reading($person, 'متن مستند', ['rationale_citation' => 'تذکرۀ نصرآبادی، ص ۱۲'])->assertOk()->json();

        $this->assertSame('متن مستند', $person->fresh()->bio_notes);
        $this->assertTrue($data['field']['adopted']);
        $reading = FieldSuggestion::where('suggestable_type', Person::class)->where('suggestable_id', $person->id)->sole();
        $this->assertSame(['approved', 'adopted', 'متن مستند', 'تذکرۀ نصرآبادی، ص ۱۲', $editor->id], [$reading->status, $reading->standing, $reading->applied_value, $reading->rationale_citation, $reading->user_id]);
        $this->assertTrue($reading->payload['direct']);
        // ...in the record's public history as the site's editor
        $this->assertSame(\App\Suggestions\Contributions::STAFF_LABEL, \App\Suggestions\Contributions::contributor($reading)['name']);

        // a second reading of the field needs the reason it is preferred
        $this->reading($person, 'متن سوم', ['rationale_citation' => 'مأخذ دیگر'])->assertStatus(422)->assertJsonValidationErrors('public_note');
        $this->assertSame(1, FieldSuggestion::where('suggestable_type', Person::class)->where('suggestable_id', $person->id)->count());
        $second = $this->reading($person, 'متن سوم', ['rationale_citation' => 'مأخذ دیگر', 'public_note' => 'تصریح مأخذ دیگر', 'previous_standing' => 'alternative'])->assertOk()->json();
        $this->assertSame('alternative', $reading->fresh()->standing);

        // taken back: the earlier reading is adopted again, and the row is «undone», not sent to the queue
        $this->postJson(route('admin.suggestions.direct-edit.undo', $second['log_id']))->assertOk();
        $this->assertSame(['متن مستند', 'adopted'], [$person->fresh()->bio_notes, $reading->fresh()->standing]);
        $this->assertSame('undone', FieldSuggestion::latest('id')->where('suggestable_id', $person->id)->where('suggestable_type', Person::class)->first()->status);
    }

    public function test_a_documented_edit_needs_the_review_permission_too()
    {
        $person = $this->person();
        $this->actingAs($this->user('user'))->reading($person, 'متن', ['rationale_citation' => 'مأخذ'])->assertForbidden();
        $this->assertSame('متن کهنه', $person->fresh()->bio_notes);
    }

    /** Phase 3 (step 14.459): a cataloger, a subject and a source entry's text, each with its own section's permission. */
    public function test_columns_outside_the_registry_are_edited_in_place_with_their_sections_permission()
    {
        \Illuminate\Support\Facades\Queue::fake();
        $cataloger = \App\Models\Cataloger::create(['name' => 'فهرست‌نگار ویرایش', 'slug' => 'edit-mode-' . uniqid(), 'bio' => null]);
        $subject = \App\Models\Subject::create(['name' => 'موضوع ویرایش ' . uniqid(), 'slug' => 'edit-mode-' . uniqid()]);
        $taken = \App\Models\Subject::create(['name' => 'موضوع گرفته ' . uniqid(), 'slug' => 'edit-mode-' . uniqid()]);
        $editor = $this->user('editor');
        try {
            // an editor holds catalogers.edit by default, subjects.edit when given
            \DB::table('role_permissions')->insertOrIgnore(['role' => 'editor', 'permission' => 'subjects.edit']);
            \App\Auth\Permissions::flush();
            $this->actingAs($editor)->get(route('catalogers.show', $cataloger))->assertOk()
                ->assertSee('data-inline-key="cataloger.' . $cataloger->id . '.name"', false)
                ->assertSee('data-inline-key="cataloger.' . $cataloger->id . '.bio"', false)->assertSee('data-inline-desk', false);

            $data = $this->postJson(route('admin.inline.update'), ['target' => 'cataloger', 'id' => $cataloger->id, 'values' => ['bio' => " زندگی‌نامۀ تازه \r\n"]])->assertOk()->json();
            $this->assertSame('زندگی‌نامۀ تازه', $cataloger->fresh()->bio);
            $log = AuditLog::findOrFail($data['log_id']);
            $this->assertSame(['update', ['bio' => null], ['bio' => 'زندگی‌نامۀ تازه']], [$log->action, $log->old_values, $log->new_values]);
            // a column not in the list is not written
            $this->postJson(route('admin.inline.update'), ['target' => 'cataloger', 'id' => $cataloger->id, 'values' => ['slug' => 'x']])->assertStatus(422);
            $this->postJson(route('admin.inline.update'), ['target' => 'cataloger', 'id' => $cataloger->id, 'values' => ['name' => '']])->assertStatus(422);

            $this->postJson(route('admin.suggestions.direct-edit.undo', $log))->assertOk();
            $this->assertNull($cataloger->fresh()->bio);

            // a subject: its name stays unique, and its works are indexed again in the queue
            $this->postJson(route('admin.inline.update'), ['target' => 'subject', 'id' => $subject->id, 'values' => ['name' => $taken->name]])
                ->assertStatus(422)->assertJsonValidationErrors('values.name');
            $this->postJson(route('admin.inline.update'), ['target' => 'subject', 'id' => $subject->id, 'values' => ['name' => 'نام تازۀ موضوع ' . $subject->id]])->assertOk();
            $this->assertSame('نام تازۀ موضوع ' . $subject->id, $subject->fresh()->name);
            \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ReindexWorks::class);

            // without the section's permission
            $reader = $this->user('user');
            $this->actingAs($reader)->postJson(route('admin.inline.update'), ['target' => 'subject', 'id' => $subject->id, 'values' => ['name' => 'نه']])->assertForbidden();
            $this->actingAs($reader)->get(route('subjects.show', $subject->fresh()))->assertOk()->assertDontSee('data-inline-key', false)->assertDontSee('data-inline-desk', false);
        } finally {
            \DB::table('role_permissions')->where(['role' => 'editor', 'permission' => 'subjects.edit'])->delete();
            \App\Auth\Permissions::flush();
            AuditLog::whereIn('auditable_type', [\App\Models\Cataloger::class, \App\Models\Subject::class])->whereIn('auditable_id', [$cataloger->id, $subject->id])->delete();
            $cataloger->delete();
            $subject->delete();
            $taken->delete();
        }
    }

    public function test_a_source_entrys_text_is_fixed_in_place_and_kept_from_automatic_readings()
    {
        $source = \App\Models\Source::create(['code' => 'edit-mode-' . uniqid(), 'kind' => \App\Models\Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرست آزمایشی ویرایش']);
        $work = \App\Models\Work::create(['primary_title' => 'اثر ویرایش', 'clean_title' => 'اثر ویرایش', 'slug' => 'edit-mode-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $entry = \App\Models\SourceEntry::create(['citable_type' => \App\Models\Work::class, 'citable_id' => $work->id, 'source_id' => $source->id,
            'volume_number' => 1, 'page_start' => 7, 'role' => \App\Models\SourceEntry::ROLE_MENTION, 'origin' => \App\Models\SourceEntry::ORIGIN_CATALOGUE, 'entry_text' => 'متن با غلظ']);
        try {
            $this->actingAs($this->user('editor'))->postJson(route('admin.inline.update'), ['target' => 'source_entry', 'id' => $entry->id, 'values' => ['entry_text' => 'متن با غلط']])->assertOk();
            $entry->refresh();
            $this->assertSame(['متن با غلط', \App\Models\SourceEntry::TEXT_EDITED, 7], [$entry->entry_text, $entry->text_status, $entry->text_page]);
        } finally {
            AuditLog::where('auditable_type', \App\Models\SourceEntry::class)->where('auditable_id', $entry->id)->delete();
            $entry->delete();
            $work->delete();
            $source->delete();
        }
    }

    /** Step 14.462: the rest of a cataloger's profile, and a subject's description shown and edited in place. */
    public function test_a_catalogers_years_and_places_and_a_subjects_description_are_edited_in_place()
    {
        $cataloger = \App\Models\Cataloger::create(['name' => 'فهرست‌نگار سال‌ها', 'slug' => 'edit-mode-' . uniqid(), 'metadata' => ['specialty' => 'نسخه‌شناسی', 'external_links' => ['x']]]);
        $subject = \App\Models\Subject::create(['name' => 'موضوع توضیح ' . uniqid(), 'slug' => 'edit-mode-' . uniqid()]);
        $editor = $this->user('editor');
        try {
            \DB::table('role_permissions')->insertOrIgnore(['role' => 'editor', 'permission' => 'subjects.edit']);
            \App\Auth\Permissions::flush();
            $page = $this->actingAs($editor)->get(route('catalogers.show', $cataloger))->assertOk();
            foreach (['birth_year_solar+death_year_solar+birth_year_hijri+death_year_hijri', 'meta__specialty', 'meta__birth_place+meta__death_place+meta__resting_place'] as $key) {
                $page->assertSee('data-inline-key="cataloger.' . $cataloger->id . '.' . $key . '"', false);
            }

            // a year in Persian digits; a place into the metadata, its other keys kept
            $this->postJson(route('admin.inline.update'), ['target' => 'cataloger', 'id' => $cataloger->id, 'values' => ['birth_year_solar' => '۱۳۱۵', 'death_year_solar' => '']])->assertOk();
            $this->postJson(route('admin.inline.update'), ['target' => 'cataloger', 'id' => $cataloger->id, 'values' => ['birth_year_hijri' => 'سال']])->assertStatus(422);
            $log = AuditLog::find($this->postJson(route('admin.inline.update'), ['target' => 'cataloger', 'id' => $cataloger->id,
                'values' => ['meta__birth_place' => 'خمینی‌شهر', 'meta__specialty' => '']])->assertOk()->json('log_id'));
            $cataloger->refresh();
            $this->assertSame(1315, (int) $cataloger->birth_year_solar);
            $this->assertEquals(['external_links' => ['x'], 'birth_place' => 'خمینی‌شهر'], $cataloger->metadata);
            $this->get(route('catalogers.show', $cataloger))->assertSee('متولد ۱۳۱۵')->assertSee('خمینی‌شهر');
            // taken back whole
            $this->postJson(route('admin.suggestions.direct-edit.undo', $log))->assertOk();
            $this->assertEquals(['specialty' => 'نسخه‌شناسی', 'external_links' => ['x']], $cataloger->fresh()->metadata);

            // a subject's description: written in place, then shown to every reader
            $this->get(route('subjects.show', $subject))->assertSee('توضیحی ثبت نشده است.');
            $this->postJson(route('admin.inline.update'), ['target' => 'subject', 'id' => $subject->id, 'values' => ['description' => 'شاخه‌ای از علوم قرآنی.']])->assertOk();
            $this->actingAs($this->user('user'))->get(route('subjects.show', $subject->fresh()))->assertSee('شاخه‌ای از علوم قرآنی.')->assertDontSee('توضیحی ثبت نشده است.');
        } finally {
            \DB::table('role_permissions')->where(['role' => 'editor', 'permission' => 'subjects.edit'])->delete();
            \App\Auth\Permissions::flush();
            AuditLog::whereIn('auditable_type', [\App\Models\Cataloger::class, \App\Models\Subject::class])->whereIn('auditable_id', [$cataloger->id, $subject->id])->delete();
            $cataloger->delete();
            $subject->delete();
        }
    }

    /** Step 14.466: the readings and the correction history are always on the page, as a placeholder when empty, for the edit mode to put back. */
    public function test_the_readings_and_history_sections_are_there_to_be_refreshed()
    {
        $person = $this->person();
        $this->actingAs($this->user('editor'));
        $this->get(route('people.show', $person))->assertOk()
            ->assertSee('<div hidden data-edit-refresh="readings"></div>', false)->assertSee('<div hidden data-edit-refresh="history"></div>', false);

        $this->reading($person, 'متن مستند', ['rationale_citation' => 'تذکرۀ نصرآبادی'])->assertOk();
        $page = $this->get(route('people.show', $person))->assertOk();
        $html = $page->getContent();
        $this->assertMatchesRegularExpression('/<section[^>]*id="suggestion-readings"[^>]*data-edit-refresh="readings"/', $html);
        $this->assertMatchesRegularExpression('/<section[^>]*id="correction-history"[^>]*data-edit-refresh="history"/', $html);
        $page->assertDontSee('<div hidden data-edit-refresh="readings"></div>', false);
    }
}

