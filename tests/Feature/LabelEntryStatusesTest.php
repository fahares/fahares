<?php

namespace Tests\Feature;

use App\Console\Commands\LabelEntryStatusesCommand as Label;
use App\Models\AuditLog;
use App\Models\Work;
use App\Support\DateEstimates\EstimateText;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * works:label-entry-statuses (step 14.467, backlog item 130, point 4): Fankha's collective entries get their entry
 * status, and those of more than one copy lose their estimated date of composition.
 */
class LabelEntryStatusesTest extends TestCase
{
    private function work(string $title, string $raw, int $copies = 3, array $attributes = []): Work
    {
        // the list of genre headings names production's ids
        $work = Work::unguarded(fn () => Work::create($attributes + ['primary_title' => $title, 'clean_title' => $title, 'slug' => 'test-les-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
            'raw_text' => "● {$title} / گوناگون / فارسی {$raw}"]));
        DB::table('works')->where('id', $work->id)->update(['manuscripts_count' => $copies]);

        return $work->fresh();
    }

    private function estimate(Work $work): void
    {
        DB::table('date_estimates')->insert(['subject_type' => 'work', 'subject_id' => $work->id, 'field' => 'composition', 'year_from' => null, 'year_to' => 800]);
    }

    public function test_it_labels_by_the_entry_text_and_the_list_and_takes_the_estimates_away(): void
    {
        $probably = $this->work('فقه آزمایشی', 'ناشناخته و ظاهراً غیر همانند:');
        $mixed = $this->work('احکام آزمایشی', 'چندین رساله ناشناس غیر همانند.');
        $partly = $this->work('شرح آزمایشی', 'نامعلوم و بعضاً همانند:');
        $unknown = $this->work('حسن آزمایشی', 'همانندی نامعلوم:');
        $plain = $this->work('رسالۀ آزمایشی همانند', 'همانند:');
        $labelled = $this->work('رمل آزمایشی', 'ناشناخته:', 3, ['entry_status' => 'unidentified']);
        $heading = $this->work('اشعار', '', 2535, ['id' => 5846]);
        $wrongTitle = $this->work('اشعار دیگر', '', 3, ['id' => 5845]);
        $single = $this->work('تک‌نسخۀ آزمایشی', 'غیر همانند:', 1);
        foreach ([$probably, $heading, $labelled, $single, $plain] as $work) {
            $this->estimate($work);
        }

        $this->artisan('works:label-entry-statuses')->expectsOutputToContain('Dry run: nothing written; 6 works to label.')->assertSuccessful();
        $this->assertNull($probably->fresh()->entry_status);
        $this->assertSame(5, DB::table('date_estimates')->count());

        $this->artisan('works:label-entry-statuses --apply')->expectsOutputToContain('not found or changed: #5845')->assertSuccessful();

        $this->assertSame('probably_heterogeneous', $probably->fresh()->entry_status);
        $this->assertSame('heterogeneous', $mixed->fresh()->entry_status);
        $this->assertSame('partly_similar', $partly->fresh()->entry_status);
        $this->assertSame('similarity_unknown', $unknown->fresh()->entry_status);
        $this->assertSame('collective', $heading->fresh()->entry_status);
        $this->assertSame('heterogeneous', $single->fresh()->entry_status);
        $this->assertNull($plain->fresh()->entry_status);
        $this->assertNull($wrongTitle->fresh()->entry_status);
        $this->assertSame('unidentified', $labelled->fresh()->entry_status);
        // the estimates of the entries of many copies go, of a copy alone and of one text stay
        $this->assertEqualsCanonicalizing([$single->id, $plain->id], DB::table('date_estimates')->pluck('subject_id')->all());
        $this->assertNull(EstimateText::for('work', $heading->id, 'composition'));
        $this->get(route('works.show', $heading))->assertOk()->assertSee('مدخل گردآورنده');

        $logs = AuditLog::count();
        $this->artisan('works:label-entry-statuses --apply')->expectsOutputToContain('Labelled 0 works')->assertSuccessful();
        $this->assertSame($logs, AuditLog::count());
    }

    public function test_a_label_comes_undone_from_the_audit_log(): void
    {
        $partly = $this->work('شرح آزمایشی', 'نامعلوم و بعضاً همانند:');
        $this->artisan('works:label-entry-statuses --apply')->assertSuccessful();
        $log = AuditLog::where('auditable_id', $partly->id)->where('action', 'update')->sole();
        $this->assertSame(Label::STEP, $log->new_values['corpus_fix']);

        $admin = \App\Models\User::create(['name' => 'Admin', 'email' => 'les-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $admin->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();

        $this->assertNull($partly->fresh()->entry_status);
    }
}
