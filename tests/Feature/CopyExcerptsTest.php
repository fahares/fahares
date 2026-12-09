<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\TextExcerpt;
use App\Models\User;
use App\Models\Work;
use App\Support\CopyExcerpts;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A copy's incipits and explicits as rows of text_excerpts (backlog item 177, step 14.544): the data command that makes
 * them from the metadata lists, a copy it has not reached yet, the rows following a column a writer set, and the
 * rollback of a change logged before the rows.
 */
class CopyExcerptsTest extends TestCase
{
    private function work(): Work
    {
        return Work::create(['primary_title' => 'رسالۀ آزمایشی ۱۷۷', 'clean_title' => 'رسالۀ آزمایشی ۱۷۷', 'slug' => 'test-177-' . uniqid(), 'incipit_text' => 'آغاز خود اثر']);
    }

    /** A copy as it was before the step: its lists in the metadata, no rows. */
    private function legacy(Work $work, ?string $incipit, ?string $explicit, array $metadata): Manuscript
    {
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1]);
        TextExcerpt::where('owner_type', Manuscript::class)->where('owner_id', $copy->id)->delete();
        DB::table('manuscripts')->where('id', $copy->id)->update(['incipit_text' => $incipit, 'explicit_text' => $explicit,
            'metadata' => json_encode($metadata + ['editorial_notes' => ['یادداشت']], JSON_UNESCAPED_UNICODE)]);

        return $copy->fresh();
    }

    private function texts(Manuscript $copy, string $kind): array
    {
        return CopyExcerpts::rowsOf($copy->fresh(), $kind)->pluck('text')->all();
    }

    public function test_the_lists_and_columns_are_read_together()
    {
        $list = [['label' => null, 'text' => 'الف'], ['label' => 'فصل ۲', 'text' => 'ب']];
        $this->assertSame([$list, 'same'], CopyExcerpts::merge($list, "الف\n\nب ", false));
        // the column is the later writing: a list of one takes it, a list of several its lines when they are as many
        $this->assertSame([[['text' => 'الف درست', 'label' => null]], 'column_newer'], CopyExcerpts::merge([$list[0]], 'الف درست', false));
        $this->assertSame('ب درست', CopyExcerpts::merge($list, "الف\nب درست", false)[0][1]['text']);
        $this->assertSame('فصل ۲', CopyExcerpts::merge($list, "الف\nب درست", false)[0][1]['label']);
        // ...else the list the page showed, unless a writer just set the column
        $this->assertSame('list_kept', CopyExcerpts::merge($list, 'الف ب ج', false)[1]);
        $this->assertSame([['text' => 'الف ب ج', 'label' => null]], CopyExcerpts::merge($list, 'الف ب ج', true)[0]);
        $this->assertSame([[['label' => null, 'text' => 'تنها']], 'column'], CopyExcerpts::merge([], ' تنها ', false));
    }

    public function test_the_command_makes_the_rows_once()
    {
        $work = $this->work();
        $two = $this->legacy($work, "آغاز یکم\nآغاز دوم", 'انجام کهنه', [
            'incipits' => [['label' => null, 'text' => 'آغاز یکم'], ['label' => 'دیباچه', 'text' => 'آغاز دوم']],
            'explicits' => [['label' => null, 'text' => 'انجام کهنۀ فهرست']]]);
        $kept = $this->legacy($work, 'یک متن دیگر', null, ['incipits' => [['label' => null, 'text' => 'الف'], ['label' => null, 'text' => 'ب']], 'explicits' => []]);
        $columnOnly = $this->legacy($work, 'برابر 2', null, ['incipits' => [], 'explicits' => []]);
        $target = TextExcerpt::create(['owner_type' => Work::class, 'owner_id' => $work->id, 'kind' => 'incipit', 'n' => 2, 'text' => 'آغاز دوم اثر', 'position' => 2]);
        $pointer = TextExcerpt::create(['owner_type' => Manuscript::class, 'owner_id' => $columnOnly->id, 'kind' => 'incipit', 'same_as_excerpt_id' => $target->id, 'same_as_raw' => 'برابر 2']);

        // before the command the page reads the lists, the column of a list of one being the later text
        $this->assertSame(['آغاز یکم', 'آغاز دوم'], array_column($two->incipits_list, 'text'));
        $this->assertSame(['انجام کهنه'], array_column($two->explicits_list, 'text'));
        $this->get(route('manuscripts.show', $columnOnly))->assertOk()->assertSee('آغاز دوم اثر');

        $this->artisan('fahares:copy-excerpts')->assertSuccessful();
        $this->assertSame(1, TextExcerpt::where('owner_type', Manuscript::class)->count());

        $this->artisan('fahares:copy-excerpts', ['--apply' => true, '--chunk' => 2])->assertSuccessful();
        $this->assertSame(['آغاز یکم', 'آغاز دوم'], $this->texts($two, 'incipit'));
        $this->assertSame('دیباچه', CopyExcerpts::rowsOf($two->fresh(), 'incipit')[1]->label);
        $this->assertSame(['انجام کهنه'], $this->texts($two, 'explicit'));
        $this->assertSame(['editorial_notes' => ['یادداشت']], $two->fresh()->metadata);
        // a list the column does not match is kept, and the column becomes its lines (logged)
        $this->assertSame(['الف', 'ب'], $this->texts($kept, 'incipit'));
        $this->assertSame("الف\nب", $kept->fresh()->incipit_text);
        $this->assertSame('copy-excerpts', AuditLog::where('auditable_id', $kept->id)->where('action', 'corpus_update')->sole()->new_values['corpus_fix']);
        // the old pointer row is the row of its text
        $this->assertSame(['برابر 2', $target->id], [$pointer->fresh()->text, $pointer->fresh()->same_as_excerpt_id]);
        $this->get(route('manuscripts.show', $columnOnly))->assertOk()->assertSee('آغاز دوم اثر');

        // a second run writes nothing
        $count = TextExcerpt::count();
        $this->artisan('fahares:copy-excerpts', ['--apply' => true])->assertSuccessful();
        $this->assertSame($count, TextExcerpt::count());
    }

    public function test_the_rows_follow_a_column_set_alone()
    {
        $copy = Manuscript::create(['work_id' => $this->work()->id, 'sequence_number' => 1, 'incipit_text' => "یکم\nدوم",
            'metadata' => ['incipits' => [['label' => 'بخش ۱', 'text' => 'یکم'], ['label' => 'بخش ۲', 'text' => 'دوم']]]]);
        $ids = CopyExcerpts::rowsOf($copy, 'incipit')->pluck('id')->all();
        $this->assertCount(2, $ids);
        $this->assertArrayNotHasKey('incipits', $copy->fresh()->metadata ?? []);

        // a word patched in the model's column: line by line, the rows keep their ids and labels
        $copy->fresh()->update(['incipit_text' => "یکم درست\nدوم"]);
        $this->assertSame(['یکم درست', 'دوم'], $this->texts($copy, 'incipit'));
        $this->assertSame($ids, CopyExcerpts::rowsOf($copy->fresh(), 'incipit')->pluck('id')->all());
        $this->assertSame('بخش ۱', CopyExcerpts::rowsOf($copy->fresh(), 'incipit')[0]->label);

        // ...and beside the model, as the corpus commands write it
        DB::table('manuscripts')->where('id', $copy->id)->update(['incipit_text' => "یکم درست\nدوم درست"]);
        CopyExcerpts::fromColumns([$copy->id]);
        $this->assertSame(['یکم درست', 'دوم درست'], $this->texts($copy, 'incipit'));

        // a deleted copy takes its rows with it
        $copy->fresh()->delete();
        $this->assertSame(0, TextExcerpt::where('owner_type', Manuscript::class)->where('owner_id', $copy->id)->count());
    }

    public function test_a_change_logged_before_the_rows_is_rolled_back_into_them()
    {
        $admin = User::firstOrCreate(['email' => 'test-admin@fahares.net'], ['name' => 'Admin Tester', 'password' => 'password123', 'role' => 'admin']);
        $copy = $this->legacy($this->work(), 'آغاز تازه', null, ['incipits' => [['label' => null, 'text' => 'آغاز تازه']], 'explicits' => []]);
        // a reviewer's edit as the applier logged it before step 14.544: the column and the whole metadata
        $log = AuditLog::create(['user_id' => $admin->id, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'verify',
            'old_values' => ['incipit_text' => "آغاز کهنه\nآغاز دیگر", 'metadata' => ['incipits' => [['label' => null, 'text' => 'آغاز کهنه'], ['label' => 'ب', 'text' => 'آغاز دیگر']], 'explicits' => []]],
            'new_values' => ['incipit_text' => 'آغاز تازه', 'metadata' => ['incipits' => [['label' => null, 'text' => 'آغاز تازه']], 'explicits' => []], 'direct_edit' => true]]);
        $this->artisan('fahares:copy-excerpts', ['--apply' => true])->assertSuccessful();
        $this->assertSame(['آغاز تازه'], $this->texts($copy, 'incipit'));

        $this->actingAs($admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $copy->refresh();
        $this->assertSame(['آغاز کهنه', 'آغاز دیگر'], $this->texts($copy, 'incipit'));
        $this->assertSame('ب', CopyExcerpts::rowsOf($copy, 'incipit')[1]->label);
        $this->assertSame("آغاز کهنه\nآغاز دیگر", $copy->incipit_text);
        $this->assertArrayNotHasKey('incipits', $copy->metadata);
    }
}
