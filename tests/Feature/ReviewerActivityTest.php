<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\TextLink;
use App\Models\User;
use App\Models\Work;
use App\Review\CollectiveReview;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Step 14.611: every reviewer's decision is in the audit log, and «فعالیت کاربران» counts them per user. */
class ReviewerActivityTest extends TestCase
{
    private function user(string $role = 'user', string $name = 'کاربر'): User
    {
        return User::create(['name' => $name, 'email' => $role . '-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => $role]);
    }

    private function suggestion(array $extra = []): FieldSuggestion
    {
        $work = Work::create(['primary_title' => 'اثر آزمون فعالیت', 'clean_title' => 'اثر آزمون فعالیت', 'slug' => 'act-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $m = Manuscript::create(['work_id' => $work->id, 'shelfmark' => '۱', 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);

        return FieldSuggestion::create($extra + ['suggestable_type' => Manuscript::class, 'suggestable_id' => $m->id, 'kind' => 'field', 'field_name' => 'copy_place',
            'suggested_value' => 'مشهد', 'rationale_citation' => 'فهرست کتابخانه', 'status' => 'pending', 'user_id' => $this->user()->id]);
    }

    public function test_a_rejected_suggestion_is_logged_with_its_reviewer_and_note(): void
    {
        Notification::fake();
        $editor = $this->user('editor', 'داور یکم');
        $s = $this->suggestion();

        $this->actingAs($editor)->post(route('admin.suggestions.reject', $s), ['public_note' => 'مستند کافی نبود'])->assertRedirect();

        $log = AuditLog::where('auditable_type', FieldSuggestion::class)->where('auditable_id', $s->id)->sole();
        $this->assertSame('reject', $log->action);
        $this->assertSame($editor->id, $log->user_id);
        $this->assertSame(['status' => 'pending'], $log->old_values);
        $this->assertSame('rejected', $log->new_values['status']);
        $this->assertSame('مستند کافی نبود', $log->new_values['public_note']);
        $this->assertSame('rejected', $log->decisionKind());
    }

    public function test_opinions_settled_by_collective_review_and_changes_of_no_user_are_not_logged(): void
    {
        Notification::fake();
        $editor = $this->user('editor');
        $opinion = $this->suggestion(['review_queue' => 'catalog', 'review_item_id' => 77, 'review_answer' => 'same']);

        $this->actingAs($editor);
        CollectiveReview::settle('catalog', 77, 'other', $editor);
        $this->assertSame('rejected', $opinion->fresh()->status);

        auth()->logout();
        $other = $this->suggestion();
        $other->update(['status' => 'rejected', 'reviewed_by' => $editor->id, 'reviewed_at' => now()]);

        $this->assertSame(0, AuditLog::where('action', 'reject')->count());
    }

    public function test_a_queue_that_kept_its_reviewer_only_in_its_own_table_now_logs_the_decision(): void
    {
        $editor = $this->user('editor');
        Notification::fake();
        $work = $this->suggestion()->suggestable->work;
        $link = TextLink::create(['user_id' => $this->user()->id, 'linkable_type' => Work::class, 'linkable_id' => $work->id, 'quote' => 'متن',
            'target_type' => Work::class, 'target_id' => $work->id, 'status' => 'pending']);

        $this->actingAs($editor)->post(route('admin.text-links.review', $link), ['decision' => 'reject', 'review_note' => 'بی‌ربط'])->assertRedirect();

        $log = AuditLog::where('auditable_type', TextLink::class)->sole();
        $this->assertSame(['reject', $editor->id, 'بی‌ربط'], [$log->action, $log->user_id, $log->new_values['review_note']]);
        $this->assertSame('پیوند خواننده', $log->typeLabel());
        $this->assertSame('رد', $log->actionLabel());
    }

    public function test_the_audit_log_filters_by_user_and_decision_and_the_activity_page_counts_them(): void
    {
        $admin = $this->user('admin', 'مدیر');
        $first = $this->user('editor', 'داور یکم');
        $second = $this->user('editor', 'داور دوم');
        $log = fn (User $u, string $action, array $new = []) => AuditLog::create(['user_id' => $u->id, 'auditable_type' => FieldSuggestion::class,
            'auditable_id' => random_int(1000, 9999), 'action' => $action, 'new_values' => $new + ['marker' => $u->name . '-' . $action]]);
        $log($first, 'verify');
        $log($first, 'reject');
        $log($first, 'reject');
        $log($first, 'update');
        $log($second, 'approve');
        AuditLog::create(['user_id' => $second->id, 'auditable_type' => \App\Models\SourceEntry::class, 'auditable_id' => 5, 'action' => 'review', 'new_values' => ['status' => 'rejected']]);
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => 1, 'action' => 'update', 'new_values' => ['marker' => 'system-update']]);
        AuditLog::create(['user_id' => $first->id, 'auditable_type' => Work::class, 'auditable_id' => 1, 'action' => 'corpus_update', 'new_values' => ['marker' => 'corpus']]);

        $this->actingAs($admin);
        $this->get(route('admin.audit-logs.index', ['user' => $first->id, 'decision' => 'rejected']))->assertOk()
            ->assertSee('داور یکم-reject')->assertDontSee('داور یکم-verify')->assertDontSee('داور دوم-approve');
        $this->get(route('admin.audit-logs.index', ['user' => 'people']))->assertOk()
            ->assertSee('داور دوم-approve')->assertDontSee('system-update')->assertDontSee('corpus');
        $this->get(route('admin.audit-logs.index', ['user' => 'system']))->assertOk()
            ->assertSee('system-update')->assertSee('corpus')->assertDontSee('داور یکم-reject');
        $this->assertSame(3, AuditLog::decision('rejected')->count()); // two rejections and a match's rejected review

        $page = $this->get(route('admin.activity.index', ['period' => '7']))->assertOk()->assertSee('داور یکم')->assertSee('داور دوم');
        $rows = $page->viewData('activity')->keyBy(fn ($r) => $r['user']->name);
        $this->assertSame([1, 2, 0, 1], [$rows['داور یکم']['approved'], $rows['داور یکم']['rejected'], $rows['داور یکم']['decided'], $rows['داور یکم']['other']]);
        $this->assertSame([1, 1], [$rows['داور دوم']['approved'], $rows['داور دوم']['rejected']]);
        $this->assertSame('داور یکم', $page->viewData('activity')->first()['user']->name);
    }

    public function test_an_editor_sees_the_activity_page_and_a_researcher_does_not(): void
    {
        $this->actingAs($this->user('editor'))->get(route('admin.activity.index'))->assertOk();
        $this->actingAs($this->user())->get(route('admin.activity.index'))->assertForbidden();
    }

    public function test_the_backfill_writes_past_decisions_once(): void
    {
        $editor = $this->user('editor');
        $s = $this->suggestion();
        // decided before the log held rejections: no user signed in, so no row
        $s->update(['status' => 'rejected', 'reviewed_by' => $editor->id, 'reviewed_at' => now()->subYear()]);
        $settled = $this->suggestion(['status' => 'rejected', 'reviewed_by' => $editor->id, 'resolution' => ['applied' => false, 'collective' => true]]);
        $this->assertSame(0, AuditLog::count());

        $this->artisan('audit:backfill-review-decisions', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, AuditLog::count());

        $this->artisan('audit:backfill-review-decisions')->assertSuccessful();
        $log = AuditLog::sole();
        $this->assertSame([FieldSuggestion::class, $s->id, 'reject', $editor->id, true],
            [$log->auditable_type, $log->auditable_id, $log->action, $log->user_id, $log->new_values['backfilled']]);
        $this->assertTrue($log->created_at->lt(now()->subMonths(11)));
        $this->assertNotSame($settled->id, $log->auditable_id);

        $this->artisan('audit:backfill-review-decisions')->assertSuccessful();
        $this->assertSame(1, AuditLog::count());
    }
}
