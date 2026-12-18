<?php

namespace Tests\Feature;

use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * fahares:reviewed-drift (step 14.679): the reviewed corrections whose value a later batch command took away.
 */
class ReviewedDriftCommandTest extends TestCase
{
    private function work(string $title): Work
    {
        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'test-rd-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
    }

    private function verify(string $type, int $id, array $new, ?int $user = null): AuditLog
    {
        return AuditLog::create(['user_id' => $user, 'auditable_type' => $type, 'auditable_id' => $id, 'action' => 'verify', 'old_values' => [], 'new_values' => $new]);
    }

    public function test_it_lists_a_reviewed_value_a_batch_command_changed_and_nothing_else(): void
    {
        $reviewer = User::factory()->create()->id;
        $moved = $this->work('اثر آزمایشی بازبینی‌شده');
        $kept = $this->work('اثر آزمایشی دست‌نخورده');
        $rolled = $this->work('اثر آزمایشی برگشته');
        $person = Person::create(['name' => 'آزمایشی، شخص', 'normalized_name' => TextNormalizer::normalize('آزمایشی، شخص'), 'slug' => 'test-rd-' . uniqid()]);

        DB::table('works')->where('id', $moved->id)->update(['author_name' => 'نام بازبینی‌شده']);
        $this->verify(Work::class, $moved->id, ['author_name' => 'نام بازبینی‌شده', 'suggestion_id' => 13], $reviewer);
        DB::table('works')->where('id', $kept->id)->update(['author_name' => 'نام درست']);
        $this->verify(Work::class, $kept->id, ['author_name' => 'نام درست', 'direct_edit' => true]);
        // a batch log is no reviewed value, and a later reviewed one stands over an earlier
        $this->verify(Work::class, $kept->id, ['author_name' => 'نام دسته‌ای', 'corpus_fix' => 'test.json']);
        $log = $this->verify(Work::class, $rolled->id, ['author_name' => 'نام برگشته', 'suggestion_id' => 14], $reviewer);
        AuditLog::create(['user_id' => $reviewer, 'auditable_type' => Work::class, 'auditable_id' => $rolled->id, 'action' => 'rollback_verify',
            'old_values' => ['author_name' => 'نام برگشته', 'rolled_back_log_id' => $log->id], 'new_values' => ['author_name' => null]]);
        $this->verify(Person::class, $person->id, ['death_year_hijri' => null, 'suggestion_id' => 36], $reviewer);

        $this->artisan('fahares:reviewed-drift')->expectsOutputToContain('Every reviewed correction still holds')->assertSuccessful();

        // a corpus fix moves the work's author back; a command fills the death year with no log
        DB::table('works')->where('id', $moved->id)->update(['author_name' => 'نام فهرست']);
        DB::table('people')->where('id', $person->id)->update(['death_year_hijri' => 485]);

        $this->artisan('fahares:reviewed-drift')
            ->expectsOutputToContain('2 reviewed value(s) differ')
            ->expectsOutputToContain('نام فهرست')
            ->expectsOutputToContain('485')
            ->assertFailed();
        $this->artisan('fahares:reviewed-drift --type=manuscript')->assertSuccessful();
    }

    /** A reviewer's later merge into the record stands over the corrections before it; a batch merge or a merge rolled back does not (step 14.718) */
    public function test_a_reviewers_later_merge_stands_over_earlier_corrections(): void
    {
        $reviewer = User::factory()->create()->id;
        $merged = $this->work('اثر آزمایشی ادغام بازبین');
        $batch = $this->work('اثر آزمایشی ادغام دسته‌ای');
        $rolled = $this->work('اثر آزمایشی ادغام برگشته');
        foreach ([$merged, $batch, $rolled] as $w) {
            $this->verify(Work::class, $w->id, ['alternative_titles' => null, 'direct_edit' => true], $reviewer);
            DB::table('works')->where('id', $w->id)->update(['alternative_titles' => json_encode([['title' => 'تعلیم خط']])]);
        }
        $merge = fn (Work $w, ?int $user) => AuditLog::create(['user_id' => $user, 'auditable_type' => Work::class, 'auditable_id' => $w->id, 'action' => 'merge',
            'old_values' => ['source_id' => 1], 'new_values' => ['target_id' => $w->id]]);
        $merge($merged, $reviewer);
        $merge($batch, null);
        $log = $merge($rolled, $reviewer);
        AuditLog::create(['user_id' => $reviewer, 'auditable_type' => Work::class, 'auditable_id' => $rolled->id, 'action' => 'rollback_merge',
            'old_values' => ['rolled_back_log_id' => $log->id], 'new_values' => ['restored_id' => 1]]);

        $this->artisan('fahares:reviewed-drift --type=work')
            ->expectsOutputToContain('2 reviewed value(s) differ')
            ->doesntExpectOutputToContain('| ' . $merged->id . ' ')
            ->expectsOutputToContain('| ' . $batch->id . ' ')
            ->expectsOutputToContain('| ' . $rolled->id . ' ')
            ->assertFailed();
    }
}
