<?php

namespace Tests\Feature;

use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\ContributorRelations;
use App\Suggestions\RecordMerger;
use App\Suggestions\ReviewedLock;
use App\Suggestions\ReviewedRecordLocked;
use Tests\TestCase;

/**
 * The lock on reviewed corrections in the shared write paths (step 14.679): a batch run may not move a copy an
 * approved suggestion moved, fold away a record a reviewer corrected, or set an author a reviewer set or cleared.
 */
class ReviewedLockTest extends TestCase
{
    private function work(string $title): Work
    {
        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'test-rl-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
    }

    private function copy(Work $work, string $shelfmark): Manuscript
    {
        return Manuscript::create(['work_id' => $work->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'raw_text' => "شماره نسخه: {$shelfmark}"]);
    }

    private function log(string $type, int $id, array $new, ?int $user = null): void
    {
        AuditLog::create(['user_id' => $user, 'auditable_type' => $type, 'auditable_id' => $id, 'action' => 'verify', 'old_values' => [], 'new_values' => $new]);
    }

    public function test_a_batch_run_may_not_move_back_a_copy_a_suggestion_moved(): void
    {
        $from = $this->work('القضاء و القدر');
        $to = $this->work('القضاء و القدر فی افعال البشر');
        $copy = $this->copy($to, '6319/7');
        $this->log(Manuscript::class, $copy->id, ['work_id' => $to->id, 'suggestion_id' => 13], User::factory()->create()->id);

        try {
            app(RecordMerger::class)->moveManuscript($copy, $from);
            $this->fail('the move went through');
        } catch (ReviewedRecordLocked $e) {
            $this->assertSame(['work_id'], $e->columns);
        }
        $this->assertSame($to->id, $copy->fresh()->work_id);

        // the user's own decision, carried out by a command, and a reviewer in the panel pass
        ReviewedLock::asReviewer(fn () => app(RecordMerger::class)->moveManuscript($copy, $from));
        $this->assertSame($from->id, $copy->fresh()->work_id);
        $this->actingAs(User::factory()->create());
        app(RecordMerger::class)->moveManuscript($copy->fresh(), $to);
        $this->assertSame($to->id, $copy->fresh()->work_id);
    }

    public function test_a_batch_log_locks_nothing_and_a_reviewed_record_is_not_folded_away(): void
    {
        $work = $this->work('رسالۀ آزمایشی');
        $plain = $this->copy($work, '100');
        $this->log(Manuscript::class, $plain->id, ['work_id' => $work->id, 'corpus_fix' => 'test.json']);
        $moved = $this->work('رسالۀ دیگر');
        app(RecordMerger::class)->moveManuscript($plain, $moved);
        $this->assertSame($moved->id, $plain->fresh()->work_id);

        $reviewed = $this->copy($work, '200');
        $kept = $this->copy($work, '201');
        $this->log(Manuscript::class, $reviewed->id, ['dimensions' => '۲۰×۱۵', 'direct_edit' => true]);
        $this->expectException(ReviewedRecordLocked::class);
        app(RecordMerger::class)->mergeManuscript($reviewed, $kept);
    }

    public function test_a_batch_run_may_not_set_an_author_a_reviewer_cleared(): void
    {
        $work = $this->work('خوشنویسی');
        $this->log(Work::class, $work->id, ['author_id' => null, 'author_name' => null, 'direct_edit' => true]);
        $person = Person::create(['name' => 'کلهر، محمد رضا', 'normalized_name' => TextNormalizer::normalize('کلهر، محمد رضا'), 'slug' => 'test-rl-' . uniqid()]);

        $this->expectException(ReviewedRecordLocked::class);
        try {
            app(ContributorRelations::class)->set($work, $person);
        } finally {
            $this->assertNull($work->fresh()->author_id);
        }
    }
}
