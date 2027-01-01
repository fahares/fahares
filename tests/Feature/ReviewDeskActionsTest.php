<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\ReviewDesk;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The review of suggestions away from the panel (step 14.887): each action is the panel's own, a rehearsal leaves
 * nothing behind, and a committed one is what the panel would have done.
 */
class ReviewDeskActionsTest extends TestCase
{
    private User $admin;

    private User $researcher;

    private Work $work;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->admin = User::create(['name' => 'داور دور', 'email' => uniqid('rd-admin-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
        $this->researcher = User::create(['name' => 'پژوهشگر', 'email' => uniqid('rd-') . '@example.test', 'password' => 'password123', 'role' => 'user']);
        $this->work = Work::create(['primary_title' => 'اثر میز داوری', 'clean_title' => 'اثر میز داوری', 'slug' => 'rd-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
    }

    private function titleSuggestion(string $value = 'اثر میز داوری نو'): FieldSuggestion
    {
        return FieldSuggestion::create(['suggestable_type' => Work::class, 'suggestable_id' => $this->work->id, 'kind' => 'field',
            'field_name' => 'primary_title', 'current_value' => $this->work->primary_title, 'suggested_value' => $value,
            'user_id' => $this->researcher->id, 'guest_name' => 'پژوهشگر', 'status' => 'pending']);
    }

    public function test_a_rehearsal_reports_the_change_and_leaves_nothing(): void
    {
        $suggestion = $this->titleSuggestion();
        $jobs = DB::table('jobs')->count();
        $logs = AuditLog::count();

        $result = app(ReviewDesk::class)->run($this->admin, 'approve', $suggestion->id, ['applied_value' => 'اثر میز داوری نو'], false);

        $this->assertTrue($result['ok'], json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertFalse($result['committed']);
        $this->assertSame('pending', $result['suggestion']['before']['status']);
        $this->assertSame('approved', $result['suggestion']['after']['status']);
        $this->assertNotEmpty($result['changes']);
        $this->assertSame('pending', $suggestion->fresh()->status);
        $this->assertSame('اثر میز داوری', $this->work->fresh()->primary_title);
        $this->assertSame($logs, AuditLog::count());
        $this->assertSame($jobs, DB::table('jobs')->count());
    }

    public function test_a_committed_approval_is_the_panels_own(): void
    {
        $suggestion = $this->titleSuggestion();

        $result = app(ReviewDesk::class)->run($this->admin, 'approve', $suggestion->id,
            ['applied_value' => 'اثر میز داوری نو', 'public_note' => 'با سپاس از شما.'], true);

        $this->assertTrue($result['committed']);
        $this->assertSame('اثر میز داوری نو', $this->work->fresh()->primary_title);
        $fresh = $suggestion->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertSame($this->admin->id, (int) $fresh->reviewed_by);
        $this->assertSame('با سپاس از شما.', $fresh->public_note);
        $this->assertTrue(AuditLog::where('auditable_type', Work::class)->where('auditable_id', $this->work->id)->where('user_id', $this->admin->id)->exists());
    }

    public function test_a_refused_action_commits_nothing_and_says_why(): void
    {
        $suggestion = $this->titleSuggestion();
        $suggestion->update(['revision' => 2]);

        // the submitter edited it since the reviewer read it
        $result = app(ReviewDesk::class)->run($this->admin, 'approve', $suggestion->id, ['applied_value' => 'اثر میز داوری نو', 'revision' => 1], true);

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['committed']);
        $this->assertNotEmpty($result['errors']);
        $this->assertSame('pending', $suggestion->fresh()->status);
        $this->assertSame('اثر میز داوری', $this->work->fresh()->primary_title);
    }

    public function test_reject_and_a_question_to_the_submitter(): void
    {
        $desk = app(ReviewDesk::class);
        $asked = $this->titleSuggestion('عنوان پرسیده');
        $result = $desk->run($this->admin, 'ask', $asked->id, ['body' => 'منبع این عنوان چیست؟'], true);
        $this->assertTrue($result['committed'], json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('pending', $asked->fresh()->status);
        $this->assertNotNull($asked->fresh()->awaiting_reply_since);
        $this->assertSame('منبع این عنوان چیست؟', $desk->show($asked->fresh())['conversation'][0]['body']);

        $rejected = $this->titleSuggestion('عنوان ردشده');
        $result = $desk->run($this->admin, 'reject', $rejected->id, ['public_note' => 'با سپاس از شما؛ پذیرفته نشد.'], true);
        $this->assertTrue($result['committed']);
        $this->assertSame('rejected', $rejected->fresh()->status);
    }

    public function test_two_people_are_merged_through_the_panels_tool(): void
    {
        $kept = Person::create(['name' => 'شخص ماندنی', 'normalized_name' => 'شخص ماندنی', 'slug' => 'rd-p-' . uniqid()]);
        $twin = Person::create(['name' => 'شخص تکراری', 'normalized_name' => 'شخص تکراری', 'slug' => 'rd-p-' . uniqid()]);
        $input = ['source_id' => $twin->id, 'target_id' => $kept->id, 'compared' => $twin->id . '-' . $kept->id, 'fields' => ['name' => 'alias']];

        $rehearsal = app(ReviewDesk::class)->run($this->admin, 'merge-people', null, $input, false);
        $this->assertTrue($rehearsal['ok'], json_encode($rehearsal['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertNotNull(Person::find($twin->id));

        $result = app(ReviewDesk::class)->run($this->admin, 'merge-people', null, $input, true);
        $this->assertTrue($result['committed']);
        $this->assertNull(Person::find($twin->id));
        $this->assertContains('شخص تکراری', (array) $kept->fresh()->aliases);
    }

    /**
     * Scout writes to the index at once, inside the transaction: a rehearsal, and a refused run, must not reach it,
     * and a committed one reaches it only with what the database now holds.
     */
    public function test_the_search_index_hears_only_of_what_was_committed(): void
    {
        $spy = new class extends \Laravel\Scout\Engines\NullEngine
        {
            public array $updated = [];

            public array $deleted = [];

            public function update($models)
            {
                foreach ($models as $model) {
                    $this->updated[] = class_basename($model) . '#' . $model->getKey();
                }
            }

            public function delete($models)
            {
                foreach ($models as $model) {
                    $this->deleted[] = class_basename($model) . '#' . $model->getKey();
                }
            }
        };
        app(\Laravel\Scout\EngineManager::class)->extend('spy', fn () => $spy);
        app(\Laravel\Scout\EngineManager::class)->forgetEngines();
        config(['scout.driver' => 'spy']);

        $suggestion = $this->titleSuggestion();
        $kept = Person::create(['name' => 'شخص ماندنی', 'normalized_name' => 'شخص ماندنی', 'slug' => 'rd-p-' . uniqid()]);
        $twin = Person::create(['name' => 'شخص تکراری', 'normalized_name' => 'شخص تکراری', 'slug' => 'rd-p-' . uniqid()]);
        $merge = ['source_id' => $twin->id, 'target_id' => $kept->id, 'compared' => $twin->id . '-' . $kept->id, 'fields' => ['name' => 'alias']];
        $spy->updated = $spy->deleted = [];
        $desk = app(ReviewDesk::class);

        $rehearsal = $desk->run($this->admin, 'approve', $suggestion->id, ['applied_value' => 'اثر میز داوری نو'], false);
        $this->assertTrue($rehearsal['ok']);
        $this->assertGreaterThan(0, $rehearsal['index']);
        $this->assertTrue($desk->run($this->admin, 'merge-people', null, $merge, false)['ok']);
        // refused: the submitter's edit came in between
        $this->assertFalse($desk->run($this->admin, 'approve', $suggestion->id, ['applied_value' => 'اثر میز داوری نو', 'revision' => 5], true)['ok']);
        $this->assertSame([[], []], [$spy->updated, $spy->deleted]);
        $this->assertSame('spy', config('scout.driver'));

        $this->assertTrue($desk->run($this->admin, 'approve', $suggestion->id, ['applied_value' => 'اثر میز داوری نو'], true)['committed']);
        $this->assertContains('Work#' . $this->work->id, $spy->updated);

        $this->assertTrue($desk->run($this->admin, 'merge-people', null, $merge, true)['committed']);
        $this->assertContains('Person#' . $twin->id, $spy->deleted);
        $this->assertNotContains('Person#' . $twin->id, $spy->updated);
    }

    public function test_a_rehearsed_rejection_keeps_the_notes_uploaded_file_and_the_letters_go_out_again_after_it(): void
    {
        // a real disk of this test's own: the run's stand-in must not be the one the file is on
        config(['filesystems.disks.public.root' => sys_get_temp_dir() . '/' . uniqid('rd-disk-')]);
        \Illuminate\Support\Facades\Storage::forgetDisk('public');
        $path = 'notes/' . uniqid('rd-') . '.txt';
        \Illuminate\Support\Facades\Storage::disk('public')->put($path, 'x');
        $root = \Illuminate\Support\Facades\Storage::disk('public')->path('');
        $note = FieldSuggestion::create(['suggestable_type' => Work::class, 'suggestable_id' => $this->work->id, 'kind' => 'note',
            'field_name' => 'edition', 'suggested_value' => 'چاپ', 'payload' => ['title' => 'چاپ', 'files' => [$path]],
            'user_id' => $this->researcher->id, 'guest_name' => 'پژوهشگر', 'status' => 'pending']);
        $mailer = \Illuminate\Support\Facades\Mail::getFacadeRoot();

        $this->assertTrue(app(ReviewDesk::class)->run($this->admin, 'reject', $note->id, [], false)['ok']);

        $this->assertFileExists($root . $path);
        $this->assertSame($mailer, \Illuminate\Support\Facades\Mail::getFacadeRoot());
    }

    public function test_a_user_without_the_permission_and_an_unknown_action_are_refused(): void
    {
        $suggestion = $this->titleSuggestion();
        try {
            app(ReviewDesk::class)->run($this->researcher, 'approve', $suggestion->id, ['applied_value' => 'x'], true);
            $this->fail('A plain user decided a suggestion.');
        } catch (InvalidArgumentException) {
            $this->assertSame('pending', $suggestion->fresh()->status);
        }

        $this->expectException(InvalidArgumentException::class);
        app(ReviewDesk::class)->run($this->admin, 'drop-everything', null, [], true);
    }

    public function test_the_command_lists_shows_and_rehearses_unless_told_to_commit(): void
    {
        $suggestion = $this->titleSuggestion();

        $this->assertSame(0, Artisan::call('suggestions:review', ['action' => 'list']));
        $this->assertContains($suggestion->id, array_column(json_decode(Artisan::output(), true), 'id'));

        $this->assertSame(0, Artisan::call('suggestions:review', ['action' => 'show', 'id' => $suggestion->id]));
        $shown = json_decode(Artisan::output(), true);
        $this->assertSame('اثر میز داوری', $shown['record']['title']);
        $this->assertSame(0, $shown['revision']);

        $input = json_encode(['applied_value' => 'اثر میز داوری نو'], JSON_UNESCAPED_UNICODE);
        $this->assertSame(0, Artisan::call('suggestions:review', ['action' => 'approve', 'id' => $suggestion->id, '--as' => $this->admin->id, '--input' => $input]));
        $this->assertFalse(json_decode(Artisan::output(), true)['committed']);
        $this->assertSame('pending', $suggestion->fresh()->status);

        $this->assertSame(0, Artisan::call('suggestions:review', ['action' => 'approve', 'id' => $suggestion->id, '--as' => $this->admin->id, '--input' => $input, '--commit' => true]));
        $this->assertTrue(json_decode(Artisan::output(), true)['committed']);
        $this->assertSame('اثر میز داوری نو', $this->work->fresh()->primary_title);

        // no reviewer named and none configured
        config(['services.review_desk.user' => null]);
        $this->assertSame(2, Artisan::call('suggestions:review', ['action' => 'reject', 'id' => $suggestion->id]));
    }

    /** What the reviewer found with no suggestion behind it joins the queue (step 14.910), and a merge decided at the
     *  approval may keep the place the copy left */
    public function test_the_reviewer_raises_a_suggestion_and_keeps_the_former_place_at_its_approval(): void
    {
        $u = uniqid();
        $old = \App\Models\Library::create(['name' => 'کتابخانۀ پیشین ' . $u, 'city' => 'مشهد', 'slug' => 'rd-old-' . $u]);
        $now = \App\Models\Library::create(['name' => 'کتابخانۀ کنونی ' . $u, 'city' => 'مشهد', 'slug' => 'rd-now-' . $u]);
        $copy = fn (\App\Models\Library $l, string $shelfmark) => \App\Models\Manuscript::create(['work_id' => $this->work->id, 'library_id' => $l->id,
            'library' => $l->name, 'city' => 'مشهد', 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1]);
        $removed = $copy($old, '829/2');
        $kept = $copy($now, '38060');
        $input = ['kind' => 'relation', 'target_type' => 'manuscript', 'target_ref' => (string) $removed->id, 'field_name' => 'duplicate',
            'relation_target' => (string) $kept->id, 'suggested_value' => 'این دو یک نسخه‌اند.', 'credit_name' => 'سنجش دو فهرست'];

        $rehearsal = app(ReviewDesk::class)->run($this->admin, 'raise', null, $input, false);
        $this->assertTrue($rehearsal['ok'], json_encode($rehearsal['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $rehearsal['made']);
        $this->assertFalse(FieldSuggestion::where('suggestable_id', $removed->id)->where('field_name', 'duplicate')->exists());

        $made = app(ReviewDesk::class)->run($this->admin, 'raise', null, $input, true)['made'][0];
        $raised = FieldSuggestion::find($made['id']);
        $this->assertSame(['pending', null, 'سنجش دو فهرست', $kept->id, $this->admin->id],
            [$raised->status, $raised->user_id, $raised->credit_name, (int) $raised->payload['target_id'], (int) $raised->payload['opened_by']]);
        $this->assertArrayNotHasKey('derived_from', $raised->payload);

        // without the reviewer's word the place is not kept, as before
        $plain = app(ReviewDesk::class)->run($this->admin, 'approve', $raised->id, ['keep' => 'target'], false);
        $this->assertTrue($plain['ok'], json_encode($plain['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('former_location', collect($plain['changes'])->firstWhere('action', 'merge')['new']);

        $result = app(ReviewDesk::class)->run($this->admin, 'approve', $raised->id,
            ['keep' => 'target', 'keep_place' => true, 'place_note' => 'یک نسخه در دو فهرست'], true);
        $this->assertTrue($result['committed'], json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        $former = $kept->fresh()->metadata['former_locations'][0];
        $this->assertSame(['829/2', 'یک نسخه در دو فهرست'], [$former['shelfmark'], $former['note']]);
        $this->assertNull(\App\Models\Manuscript::find($removed->id));
    }

    public function test_a_raised_suggestion_needs_its_record_and_is_taken_back_by_the_reviewer(): void
    {
        $refused = app(ReviewDesk::class)->run($this->admin, 'raise', null, ['kind' => 'field', 'target_type' => 'work', 'field_name' => 'primary_title', 'suggested_value' => 'عنوان'], true);
        $this->assertFalse($refused['ok']);
        $this->assertSame([], $refused['made']);

        $made = app(ReviewDesk::class)->run($this->admin, 'raise', null, ['kind' => 'field', 'target_type' => 'work', 'target_ref' => (string) $this->work->id,
            'field_name' => 'primary_title', 'suggested_value' => 'اثر میز داوری، یافتۀ داور', 'rationale_citation' => 'فهرست، ج ۱، ص ۱'], true)['made'][0];
        $raised = FieldSuggestion::find($made['id']);
        $this->assertSame(['فهارس', 'اثر میز داوری', false], [$raised->credit_name, $raised->current_value, (bool) $raised->notify_submitter]);

        $result = app(ReviewDesk::class)->run($this->admin, 'discard-derived', $raised->id, [], true);
        $this->assertTrue($result['committed'], json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertNull(FieldSuggestion::find($raised->id));
    }

    /** A film's mother is read from the catalogue's text until a reviewer corrects it (step 14.923): the text stays */
    public function test_a_films_mother_is_corrected_without_touching_the_catalogues_text(): void
    {
        $text = "تهران؛ دانشگاه؛ شماره نسخه: 3637/3-ف\nنسخه اصل: پاریس S. P. 1656؛ بی‌کا، بی‌تا [فیلمها ف: 2-207]";
        $film = \App\Models\Manuscript::create(['work_id' => $this->work->id, 'library' => 'دانشگاه', 'city' => 'تهران', 'shelfmark' => '3637/3-ف',
            'volume_number' => 1, 'page_start' => 1, 'is_facsimile' => true, 'raw_text' => $text]);
        $entry = $film->fresh()->fankhaEntry;
        $this->assertSame($text, $entry->copy_text);
        $plain = \App\Models\Manuscript::create(['work_id' => $this->work->id, 'library' => 'ملک', 'city' => 'تهران', 'shelfmark' => 'rd-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);

        $this->assertSame('پاریس S. P. 1656', $film->fresh()->original_note);
        $names = fn ($copy) => array_column(\App\Suggestions\SuggestionRegistry::fieldChoices('manuscript', $copy), 'name');
        $this->assertContains('original_note', $names($film->fresh()));
        $this->assertNotContains('original_note', $names($plain));

        $made = app(ReviewDesk::class)->run($this->admin, 'raise', null, ['kind' => 'field', 'target_type' => 'manuscript', 'target_ref' => (string) $film->id,
            'field_name' => 'original_note', 'suggested_value' => 'پاریس S. P. 1659', 'rationale_citation' => 'بلوشه، ج ۲، ص ۲۵۸'], true)['made'][0];
        $this->assertSame('پاریس S. P. 1656', FieldSuggestion::find($made['id'])->current_value);

        $result = app(ReviewDesk::class)->run($this->admin, 'approve', $made['id'], ['applied_value' => 'پاریس S. P. 1659'], true);

        $this->assertTrue($result['committed'], json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('پاریس S. P. 1659', $film->fresh()->original_note);
        $this->assertSame($text, $entry->fresh()->copy_text);
        $this->get(route('manuscripts.show', $film))->assertOk()->assertSee(\App\Support\Num::digits('پاریس S. P. 1659'))->assertSee('data-suggest-field="original_note"', false);
    }

    /** A run that made and changed nothing is no success: an unknown field is refused, in a raise and in a conversion */
    public function test_an_unknown_field_is_refused_and_gives_no_empty_success(): void
    {
        // as on the site, where the session is not the array store the run uses (step 14.927): the panel's refusal
        // went to the site's store and the run read its own, so every refusal looked like a success
        config(['session.driver' => 'file']);
        app()->forgetInstance('session.store');
        app()->forgetInstance('redirect');
        $this->assertNotSame(app('session')->driver('array'), app('session.store'));
        $input = ['kind' => 'field', 'target_type' => 'work', 'target_ref' => (string) $this->work->id, 'field_name' => 'no_such_field', 'suggested_value' => 'مقدار'];

        $raised = app(ReviewDesk::class)->run($this->admin, 'raise', null, $input, false);
        $this->assertFalse($raised['ok'], json_encode($raised, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($raised['errors']);

        $general = FieldSuggestion::create(['suggestable_type' => Work::class, 'suggestable_id' => $this->work->id, 'kind' => 'general',
            'suggested_value' => 'متن آزاد', 'user_id' => $this->researcher->id, 'status' => 'pending']);
        $converted = app(ReviewDesk::class)->run($this->admin, 'convert', $general->id, $input, false);
        $this->assertFalse($converted['ok'], json_encode($converted, JSON_UNESCAPED_UNICODE));

        $edit = app(ReviewDesk::class)->run($this->admin, 'direct-edit', null, ['type' => 'work', 'id' => $this->work->id, 'field' => 'no_such_field', 'value' => 'x'], false);
        $this->assertFalse($edit['ok'], json_encode($edit, JSON_UNESCAPED_UNICODE));
    }

    /** A work the site lacks is made as the panel makes it (step 14.981), and a work of the same title stops the run */
    public function test_a_work_is_made_and_a_namesake_work_is_asked_about(): void
    {
        $author = Person::create(['name' => 'ابن حیون آزمایشی', 'normalized_name' => 'ابن حیون ازمایشی', 'slug' => 'rd-author-' . uniqid()]);
        $title = 'الاقتصار آزمایشی ' . uniqid();
        $input = ['title' => $title, 'author_id' => $author->id, 'subject_summary' => 'فقه'];

        $rehearsal = app(ReviewDesk::class)->run($this->admin, 'create-work', null, $input, false);
        $this->assertTrue($rehearsal['ok'], json_encode($rehearsal['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty(collect($rehearsal['changes'])->filter(fn ($c) => str_starts_with($c['record'], 'Work #')));
        $this->assertFalse(Work::where('primary_title', $title)->exists());

        $result = app(ReviewDesk::class)->run($this->admin, 'create-work', null, $input, true);
        $this->assertTrue($result['committed']);
        $work = Work::where('primary_title', $title)->firstOrFail();
        $this->assertSame($author->id, (int) $work->author_id);

        $again = app(ReviewDesk::class)->run($this->admin, 'create-work', null, $input, true);
        $this->assertFalse($again['ok']);
        $this->assertStringContainsString('#' . $work->id, implode(' ', $again['errors']));
        $this->assertSame(1, Work::where('primary_title', $title)->count());

        $this->assertTrue(app(ReviewDesk::class)->run($this->admin, 'create-work', null, $input + ['confirm_duplicate' => true], false)['ok']);
    }
}
