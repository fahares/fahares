<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\User;
use App\Models\Work;
use Tests\TestCase;

/** fahares:settle-azhar-guesses (step 14.940): the guessed links are confirmed, moved or given a work, and come back. */
class SettleAzharGuessesTest extends TestCase
{
    private Library $library;

    private Source $source;

    private User $user;

    private string $data;

    private string $backup;

    private int $number = 900000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::create(['name' => 'مکتبة الأزهر', 'city' => 'قاهره', 'slug' => 'azhar-guess-' . uniqid()]);
        $this->source = Source::firstOrCreate(['code' => 'azhar'], ['title' => 'فهرس الأزهر', 'kind' => 'catalogue']);
        $this->user = User::factory()->create(['role' => 'admin']);
        $this->data = storage_path('framework/testing/azhar-guess-' . uniqid() . '.json');
        $this->backup = $this->data . 'l';
        @mkdir(dirname($this->data), 0775, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->data);
        @unlink($this->backup);
        parent::tearDown();
    }

    /** @return array{0: Work, 1: list<int>} the work and the entry numbers of its copies */
    private function work(string $title, int $copies = 0): array
    {
        $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'azhar-guess-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $numbers = [];
        for ($i = 0; $i < $copies; $i++) {
            $numbers[] = ++$this->number;
            $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $this->library->id, 'library' => $this->library->name, 'city' => 'قاهره',
                'shelfmark' => (string) $this->number, 'volume_number' => 1, 'page_start' => 1]);
            SourceEntry::create(['source_id' => $this->source->id, 'citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'entry_number' => $this->number,
                'origin' => SourceEntry::ORIGIN_MATCH, 'match_method' => 'union_work']);
        }

        return [$work, $numbers];
    }

    private function entry(int $number): SourceEntry
    {
        return SourceEntry::where('source_id', $this->source->id)->where('entry_number', $number)->firstOrFail();
    }

    private function under(int $number): int
    {
        return (int) Manuscript::findOrFail($this->entry($number)->citable_id)->work_id;
    }

    private function settle(array $data, array $options = ['--apply' => true]): void
    {
        file_put_contents($this->data, json_encode($data + ['fix' => 'step 14.940', 'confirm' => [], 'moves' => [], 'works' => []]));
        $this->artisan('fahares:settle-azhar-guesses', ['--data' => $this->data, '--backup' => $this->backup, '--user' => $this->user->id] + $options)->assertSuccessful();
    }

    private function moving(Work $from, Work $to, array $entries, bool $sure = true): array
    {
        return ['from' => $from->id, 'from_title' => $from->primary_title, 'to' => $to->id, 'to_title' => $to->primary_title, 'sure' => $sure, 'entries' => $entries];
    }

    public function test_the_links_are_settled_and_come_back(): void
    {
        [$right, $a] = $this->work('الآجرومیة', 2);
        [$wrong, $b] = $this->work('شرح الآجرومیة', 4);
        [$home] = $this->work('حاشیة الآجرومیة');
        $data = ['confirm' => [['work' => $right->id, 'title' => $right->primary_title, 'entries' => $a]],
            'moves' => [$this->moving($wrong, $home, [$b[0]]), $this->moving($wrong, $home, [$b[1]], false)],
            'works' => [['from' => $wrong->id, 'from_title' => $wrong->primary_title, 'title' => 'إعراب الآجرومیة', 'author' => 'الأزهری، خالد', 'entries' => [$b[2], $b[3]]]]];

        $this->settle($data, []);
        $this->assertSame([$wrong->id, 'unverified'], [$this->under($b[0]), $this->entry($a[0])->status], 'a dry run changes nothing');

        $this->settle($data);
        $made = Work::findOrFail($this->under($b[2]));
        $this->assertSame(['إعراب الآجرومیة', 'الأزهری، خالد', 2], [$made->primary_title, $made->author_name, $made->manuscripts_count]);
        $this->assertSame([$home->id, $home->id, $made->id, $right->id], array_map($this->under(...), [$b[0], $b[1], $b[3], $a[0]]));
        $this->assertSame([0, 2], [$wrong->fresh()->manuscripts_count, $home->fresh()->manuscripts_count]);
        $status = fn () => array_map(fn ($n) => $this->entry($n)->status, [...$a, ...$b]);
        $this->assertSame(['verified', 'verified', 'verified', 'unverified', 'verified', 'verified'], $status());
        $this->assertSame($this->user->id, (int) $this->entry($a[0])->reviewed_by);

        $first = $this->backup . '1';
        rename($this->backup, $first);
        $logs = AuditLog::count();
        $this->settle($data);
        $this->assertSame([], AuditLog::latest('id')->limit(AuditLog::count() - $logs)->get()->toArray(), 'a second run finds nothing to do');

        $this->artisan('fahares:settle-azhar-guesses', ['--revert' => $first])->assertSuccessful();
        unlink($first);
        $this->assertSame(array_fill(0, 6, 'unverified'), $status());
        $this->assertSame(array_fill(0, 4, $wrong->id), array_map($this->under(...), $b));
        $this->assertNull(Work::find($made->id));
        $this->assertSame([4, 0], [$wrong->fresh()->manuscripts_count, $home->fresh()->manuscripts_count]);

        // and it can be done again after that
        unlink($this->backup);
        $this->settle($data);
        $this->assertSame('إعراب الآجرومیة', Work::find($this->under($b[2]))->primary_title);
    }

    public function test_what_was_decided_since_is_left_alone(): void
    {
        [$from, $n] = $this->work('الکافیة', 4);
        [$to] = $this->work('شرح الکافیة');
        [$other] = $this->work('الشافیة');
        $this->entry($n[0])->update(['status' => SourceEntry::STATUS_REJECTED]);
        Manuscript::whereKey($this->entry($n[1])->citable_id)->update(['work_id' => $other->id]);
        // a reviewer set the work of the third
        AuditLog::create(['user_id' => $this->user->id, 'auditable_type' => Manuscript::class, 'auditable_id' => $this->entry($n[2])->citable_id, 'action' => 'verify',
            'old_values' => ['work_id' => $other->id], 'new_values' => ['work_id' => $from->id, 'suggestion_id' => 1]]);
        [$renamed, $m] = $this->work('المفصل', 1);

        $this->settle(['moves' => [$this->moving($from, $to, $n)],
            'confirm' => [['work' => $renamed->id, 'title' => 'عنوان دیگر', 'entries' => $m]]]);
        $this->assertSame([$from->id, $other->id, $from->id, $to->id], array_map($this->under(...), $n));
        $this->assertSame(['rejected', 'unverified', 'unverified', 'verified', 'unverified'], array_map(fn ($x) => $this->entry($x)->status, [...$n, ...$m]));
    }

    public function test_a_work_merged_since_is_followed(): void
    {
        [$from, $n] = $this->work('الوافیة', 1);
        [$gone] = $this->work('شرح الوافیة');
        [$kept] = $this->work('شرح علی الوافیة');
        app(\App\Suggestions\RecordMerger::class)->mergeWork($gone, $kept);

        $this->settle(['moves' => [$this->moving($from, $gone, $n)]]);
        $this->assertSame([$kept->id, 'verified'], [$this->under($n[0]), $this->entry($n[0])->status]);
    }

    public function test_writing_needs_a_reviewer(): void
    {
        file_put_contents($this->data, json_encode(['fix' => 'x', 'confirm' => [], 'moves' => [], 'works' => []]));
        $this->artisan('fahares:settle-azhar-guesses', ['--data' => $this->data, '--apply' => true])->assertFailed();
    }

    public function test_the_list_is_whole(): void
    {
        $data = json_decode(file_get_contents(database_path('data/azhar_guessed_links.json')), true);
        $entries = collect([$data['confirm'], $data['moves'], $data['works']])->flatten(1)->pluck('entries')->flatten();
        $this->assertSame($entries->count(), $entries->unique()->count(), 'an entry stands once');
        foreach ($data['moves'] as $move) {
            $this->assertNotSame($move['from'], $move['to']);
            $this->assertNotEmpty($move['to_title']);
        }
    }
}
