<?php

namespace Tests\Feature;

use App\Console\Commands\MarkDistinctCopiesCommand;
use App\Console\Commands\SeedFaharesDataCommand;
use App\Models\Manuscript;
use Illuminate\Support\Facades\DB;
use Tests\Support\InsertRecords;
use Tests\TestCase;

/**
 * fahares:mark-distinct-copies and the loader: a copy listed under a «غیر همانند» entry carries
 * metadata.is_distinct_work (backlog item 12, step 14.479)
 */
class MarkDistinctCopiesCommandTest extends TestCase
{
    private array $works = [];
    private array $manuscripts = [];
    private string $file;
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'distinct') . '.json';
        $this->log = tempnam(sys_get_temp_dir(), 'distinct') . '.tsv';
    }

    protected function tearDown(): void
    {
        DB::table('audit_logs')->where('auditable_type', Manuscript::class)->whereIn('auditable_id', $this->manuscripts)->delete();
        DB::table('source_entries')->where('legacy_type', 'manuscript')->whereIn('legacy_id', $this->manuscripts)->delete();
        DB::table('manuscripts')->whereIn('id', $this->manuscripts)->delete();
        DB::table('works')->whereIn('id', $this->works)->delete();
        @unlink($this->file);
        @unlink($this->log);
        parent::tearDown();
    }

    private function copy(string $shelfmark, ?array $metadata = null): int
    {
        $work = $this->works[] = InsertRecords::work([
            'primary_title' => 'اثر آزمایشی غیر همانند', 'clean_title' => 'اثر آزمایشی غیر همانند',
            'slug' => 'test-distinct-' . uniqid(), 'volume_number' => 99, 'page_start' => 1,
        ]);

        return $this->manuscripts[] = InsertRecords::copy([
            'work_id' => $work, 'volume_number' => 99, 'page_start' => 1,
            'shelfmark' => $shelfmark, 'metadata' => $metadata === null ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function run_(array $copies, bool $apply = true)
    {
        file_put_contents($this->file, json_encode(['copies' => $copies], JSON_UNESCAPED_UNICODE));

        return $this->artisan('fahares:mark-distinct-copies', ['--file' => $this->file, '--log' => $this->log] + ($apply ? ['--apply' => true] : []));
    }

    private function flag(int $id): mixed
    {
        return json_decode((string) DB::table('manuscripts')->where('id', $id)->value('metadata'), true)['is_distinct_work'] ?? null;
    }

    public function test_the_flag_is_added_to_matching_copies_only_and_a_second_run_writes_nothing()
    {
        $plain = $this->copy('1234/5', ['incipits' => [], 'editorial_notes' => ['یادداشت']]);
        $empty = $this->copy('88');
        $moved = $this->copy('77');
        $volume = $this->copy('66');
        $records = [
            ['id' => $plain, 'volume' => 99, 'shelfmark' => '1234/5', 'v2' => 'v99-1#0'],
            ['id' => $empty, 'volume' => 99, 'shelfmark' => ' 88 ', 'v2' => 'v99-1#1'],
            // the id is now another copy's: its shelfmark or its volume differs
            ['id' => $moved, 'volume' => 99, 'shelfmark' => '78', 'v2' => 'v99-1#2'],
            ['id' => $volume, 'volume' => 98, 'shelfmark' => '66', 'v2' => 'v99-1#3'],
            ['id' => 2000000000, 'volume' => 99, 'shelfmark' => '1', 'v2' => 'v99-1#4'],
        ];

        $this->run_($records, false)->expectsOutputToContain('Would flag 2 copies.')->assertExitCode(0);
        $this->assertNull($this->flag($plain));

        $this->run_($records)->expectsOutputToContain('Flagged 2 copies.')->assertExitCode(0);
        $this->assertTrue($this->flag($plain));
        $this->assertTrue($this->flag($empty));
        $this->assertNull($this->flag($moved));
        $this->assertNull($this->flag($volume));
        // the rest of the metadata is kept, and the page reads the flag
        $this->assertSame(['یادداشت'], json_decode(DB::table('manuscripts')->where('id', $plain)->value('metadata'), true)['editorial_notes']);
        $this->assertTrue(Manuscript::find($plain)->is_distinct_work);
        $this->assertFalse(Manuscript::find($moved)->is_distinct_work);

        $audit = DB::table('audit_logs')->where('auditable_type', Manuscript::class)->where('auditable_id', $plain)->where('action', 'corpus_update')->sole();
        $this->assertSame(MarkDistinctCopiesCommand::FIX, json_decode($audit->new_values, true)['corpus_fix']);

        $log = file($this->log, FILE_IGNORE_NEW_LINES);
        $this->assertCount(6, $log);
        $this->assertStringEndsWith("\tset", $log[1]);
        $this->assertStringEndsWith("\tskipped: another volume or shelfmark", $log[3]);
        $this->assertStringEndsWith("\tskipped: no such copy", $log[5]);

        $this->run_($records)->expectsOutputToContain('Flagged 0 copies.')->assertExitCode(0);
        $this->assertSame(2, DB::table('audit_logs')->where('auditable_type', Manuscript::class)->whereIn('auditable_id', $this->manuscripts)->count());
    }

    public function test_a_file_without_a_key_is_refused_before_any_write()
    {
        $id = $this->copy('5');
        $this->run_([['id' => $id, 'volume' => 99, 'shelfmark' => '5'], ['id' => $id, 'shelfmark' => '5']])
            ->expectsOutputToContain('Record 1: no id, volume or shelfmark.')->assertExitCode(1);
        $this->assertNull($this->flag($id));
    }

    public function test_the_loader_carries_the_parser_s_flag_into_the_metadata()
    {
        $this->assertTrue(SeedFaharesDataCommand::copyMetadata(['is_distinct_work' => true])['is_distinct_work']);
        $this->assertArrayNotHasKey('is_distinct_work', SeedFaharesDataCommand::copyMetadata(['is_distinct_work' => false]));
        $this->assertArrayNotHasKey('is_distinct_work', SeedFaharesDataCommand::copyMetadata([]));
    }
}
