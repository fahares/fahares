<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Subject;
use App\Models\User;
use App\Models\Work;
use Tests\TestCase;

/** The panel's subject actions keep a parent's count: the works of the subject and its sub-subjects, each once (step 14.947). */
class SubjectCountsTest extends TestCase
{
    private Subject $parent;

    private Subject $child;

    private Subject $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        [$one, $two, $three] = array_map(fn () => $this->work(), range(1, 3));
        $this->parent = $this->subject([$one, $two]);
        // the second work is under both, and counts once for the parent
        $this->child = $this->subject([$two, $three], $this->parent);
        $this->other = $this->subject([$this->work()]);
        $this->post('/admin/subjects/recount')->assertRedirect('/admin/subjects');
    }

    private function work(): Work
    {
        return Work::create(['primary_title' => 'اثر شمارش', 'clean_title' => 'اثر شمارش', 'slug' => 'subject-counts-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
    }

    private function subject(array $works, ?Subject $parent = null): Subject
    {
        $subject = Subject::create(['name' => 'موضوع شمارش ' . uniqid(), 'slug' => 'subject-counts-' . uniqid(), 'parent_id' => $parent?->id, 'works_count' => 0]);
        $subject->works()->attach(array_column($works, 'id'));

        return $subject;
    }

    private function assertCounts(int $parent, ?int $child, int $other): void
    {
        $this->assertSame([$parent, $child, $other], array_map(fn ($s) => $s->fresh()?->works_count, [$this->parent, $this->child, $this->other]));
    }

    public function test_the_recount_button_counts_the_sub_subjects_works()
    {
        $this->assertCounts(3, 2, 1);
    }

    public function test_a_merge_and_its_undo_count_the_parents_again()
    {
        $this->post('/admin/subjects/merge', ['source_subject_id' => $this->child->id, 'target_subject_id' => $this->other->id])->assertRedirect('/admin/subjects');
        $this->assertCounts(2, null, 3);

        $log = AuditLog::where(['auditable_type' => Subject::class, 'auditable_id' => $this->other->id, 'action' => 'merge'])->latest('id')->first();
        $this->assertSame(3, $log->new_values['new_works_count']);
        $this->post("/admin/audit-logs/{$log->id}/rollback");
        $this->assertCounts(3, 2, 1);
    }

    public function test_a_merge_into_a_parent_keeps_its_childrens_works()
    {
        $this->post('/admin/subjects/merge', ['source_subject_id' => $this->other->id, 'target_subject_id' => $this->parent->id]);
        $this->assertSame([4, 2], [$this->parent->fresh()->works_count, $this->child->fresh()->works_count]);
    }

    public function test_a_subject_moved_under_another_parent_changes_both()
    {
        $this->put("/admin/subjects/{$this->child->id}", ['name' => $this->child->name, 'parent_id' => $this->other->id])->assertRedirect('/admin/subjects');
        $this->assertCounts(2, 2, 3);
    }
}
