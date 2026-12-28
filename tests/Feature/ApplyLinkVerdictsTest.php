<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use Tests\TestCase;

/** Step 14.855: the verdicts of a file are carried out in a reviewer's name, on the matches still as they were judged. */
class ApplyLinkVerdictsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir() . '/verdicts-' . uniqid() . '.jsonl';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function ties(int $count): array
    {
        $code = 'verdicts-' . uniqid();
        $source = Source::create(['code' => $code, 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 30, 'title' => 'کتابشناسی آزمون', 'short_name' => 'کتابشناسی آزمون']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => $code]);

        return array_map(function (int $n) use ($source, $volume) {
            $item = SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 1, 'item_key' => (string) $n, 'position' => $n,
                'kind' => 'entry', 'page_start' => $n, 'page_end' => $n, 'title' => "مدخل {$n}", 'title_normalized' => "مدخل {$n}", 'text' => "متن {$n}", 'text_status' => 'auto']);
            $work = Work::create(['primary_title' => "اثر {$n}", 'clean_title' => "اثر {$n}", 'slug' => 'verdict-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);

            return SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'source_item_id' => $item->id, 'volume_number' => 1, 'page_start' => $n, 'role' => SourceEntry::ROLE_ENTRY, 'entry_text' => "متن {$n}", 'text_status' => 'auto',
                'text_volume_number' => 1, 'text_page' => $n, 'origin' => SourceEntry::ORIGIN_MATCH, 'match_method' => 'title_author', 'confidence' => 95,
                'status' => SourceEntry::STATUS_UNVERIFIED]);
        }, range(1, $count));
    }

    private function line(SourceEntry $entry, string $verdict, array $over = []): string
    {
        return json_encode($over + ['id' => $entry->id, 'q' => 'W', 'record' => $entry->citable_id, 'item' => $entry->source_item_id, 'page' => $entry->page_start,
            'role' => 'entry', 'v' => $verdict]);
    }

    private function admin(): User
    {
        $admin = User::firstOrCreate(['email' => 'verdicts-admin@fahares.net'], ['name' => 'داور', 'password' => 'password123', 'role' => 'admin']);
        $admin->forceFill(['role' => 'admin'])->save();

        return $admin;
    }

    public function test_the_verdicts_are_carried_out_once_and_taken_back(): void
    {
        [$yes, $mention, $no, $moved, $reviewed, $twin] = $ties = $this->ties(6);
        $reviewed->update(['status' => SourceEntry::STATUS_VERIFIED]);
        SourceEntry::create(['role' => 'mention', 'status' => 'unverified'] + $twin->only(['citable_type', 'citable_id', 'source_id', 'source_volume_id', 'source_item_id', 'volume_number', 'page_start', 'origin']));
        file_put_contents($this->file, implode("\n", [$this->line($yes, 'yes'), $this->line($mention, 'mention'), $this->line($no, 'no'),
            $this->line($moved, 'yes', ['item' => $yes->source_item_id]), $this->line($reviewed, 'no'), $this->line($twin, 'mention')]));
        $state = fn () => array_map(fn ($e) => $e->fresh()->only(['status', 'role', 'entry_text', 'text_status', 'text_page', 'page_start', 'reviewed_by']), $ties);
        $before = $state();
        $run = fn (array $options = []) => $this->artisan('sources:apply-link-verdicts', ['file' => $this->file] + $options);

        $run()->expectsOutputToContain('Dry run')->assertSuccessful();
        $run(['--apply' => true])->assertFailed();
        $reader = User::firstOrCreate(['email' => 'verdicts-user@fahares.net'], ['name' => 'کاربر', 'password' => 'password123', 'role' => 'user']);
        $run(['--apply' => true, '--user' => $reader->id])->assertFailed();
        $this->assertSame($before, $state());

        $admin = $this->admin();
        $run(['--apply' => true, '--user' => $admin->id])->assertSuccessful();
        $after = $state();
        $this->assertSame(['verified', 'verified', 'rejected', 'unverified', 'verified', 'unverified'], array_column($after, 'status'));
        $this->assertSame(['entry', 'mention', 'entry', 'entry', 'entry', 'entry'], array_column($after, 'role'));
        $this->assertNull($after[1]['entry_text']);
        $this->assertSame([$admin->id, $admin->id, $admin->id, null, null, null], array_column($after, 'reviewed_by'));

        $logs = AuditLog::count();
        $run(['--apply' => true, '--user' => $admin->id])->assertSuccessful();
        $this->assertSame([$after, $logs], [$state(), AuditLog::count()]);

        $run(['--undo' => true, '--user' => $admin->id])->assertSuccessful();
        $this->assertSame($after, $state());
        $run(['--undo' => true, '--apply' => true, '--user' => $admin->id])->assertSuccessful();
        $this->artisan('catalogs:revert-bulk-verify', ['batch' => SourceEntry::lastBulkVerify('source-links')->id, '--force' => true])->assertSuccessful();
        $this->assertSame($before, $state());
    }

    public function test_a_review_made_since_is_not_taken_back(): void
    {
        [$mention, $no] = $this->ties(2);
        file_put_contents($this->file, $this->line($mention, 'mention') . "\n" . $this->line($no, 'no'));
        $admin = $this->admin();
        $this->artisan('sources:apply-link-verdicts', ['file' => $this->file, '--apply' => true, '--user' => $admin->id])->assertSuccessful();
        $this->travel(1)->minutes();
        $mention->fresh()->review($admin, SourceEntry::STATUS_VERIFIED);
        $no->fresh()->review($admin, SourceEntry::STATUS_VERIFIED);
        $this->artisan('sources:apply-link-verdicts', ['file' => $this->file, '--undo' => true, '--apply' => true, '--user' => $admin->id])->assertSuccessful();
        $this->assertSame(['verified', 'verified'], [$mention->fresh()->status, $no->fresh()->status]);
        $this->assertSame('mention', $mention->fresh()->role);
    }

    public function test_a_file_with_a_line_that_is_no_verdict_writes_nothing(): void
    {
        [$entry] = $this->ties(1);
        $admin = $this->admin();
        foreach ([$this->line($entry, 'maybe'), $this->line($entry, 'mention', ['role' => 'mention']), $this->line($entry, 'no') . "\n" . $this->line($entry, 'yes'), '{', ''] as $text) {
            file_put_contents($this->file, $text);
            $this->artisan('sources:apply-link-verdicts', ['file' => $this->file, '--apply' => true, '--user' => $admin->id])->assertFailed();
        }
        $this->assertSame('unverified', $entry->fresh()->status);
    }
}
