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
}
