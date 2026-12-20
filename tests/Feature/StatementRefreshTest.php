<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\Work;
use App\Statements\Gateway;
use App\Statements\Refresh;
use App\Statements\Registry;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.798 (backlog item 206): the queue of stale entities, the rebuild command that empties it or goes over all
 * of them, and the sweep that computes a part again and reports what was not as stored.
 */
class StatementRefreshTest extends TestCase
{
    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->gateway = new Gateway();
    }

    private function copy(string $scribe): Entity
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'rf-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'rf-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id]);
        $entry = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id,
            'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY]);
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name($scribe), entry: $entry);

        return Entity::for($copy);
    }

    public function test_a_write_makes_its_subject_stale_and_a_refresh_takes_it_off_the_queue(): void
    {
        $copy = $this->copy('زید');
        $this->assertSame([$copy->id], Refresh::stale()->pluck('id')->all());

        (new Refresh())->entity($copy);

        $this->assertSame(0, Refresh::stale()->count());
        $this->assertSame(1, Statement::query()->where('subject_entity_id', $copy->id)->count());

        $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('عمرو'), subject: $copy);
        $this->assertSame([$copy->id], Refresh::stale()->pluck('id')->all());
    }

    public function test_the_command_takes_the_queue_and_with_all_every_entity_in_batches_that_can_be_gone_on_with(): void
    {
        $copies = [$this->copy('زید'), $this->copy('عمرو'), $this->copy('بکر')];
        (new Refresh())->entity($copies[0]);

        $this->artisan('statements:rebuild', ['--limit' => 1])->expectsOutputToContain('1 rebuilt')->assertSuccessful();
        $this->assertSame([$copies[2]->id], Refresh::stale()->pluck('id')->all());
        $this->artisan('statements:rebuild')->expectsOutputToContain('--from=' . ($copies[2]->id + 1))->assertSuccessful();
        $this->assertSame(0, Refresh::stale()->count());
        $this->artisan('statements:rebuild')->expectsOutputToContain('0 rebuilt')->assertSuccessful();

        // a rule changed: what is stored is put right for every entity, stale or not
        DB::table('statements')->update(['basis' => null]);
        $this->artisan('statements:rebuild', ['--all' => true, '--chunk' => 2, '--from' => $copies[1]->id])
            ->expectsOutputToContain('2 rebuilt')->assertSuccessful();
        $this->assertSame([$copies[0]->id], Statement::query()->whereNull('basis')->pluck('subject_entity_id')->all());
    }

    public function test_the_sweep_passes_what_is_as_stored_and_fails_on_and_repairs_what_is_not(): void
    {
        $copy = $this->copy('زید');
        $stale = $this->copy('عمرو');
        (new Refresh())->entity($copy);

        // a stale entity is not drift: its rebuild was due
        $this->artisan('statements:audit', ['--from' => 1, '--shadow' => true])->expectsOutputToContain('0 drifted')->assertSuccessful();
        $this->assertSame(0, Refresh::stale()->count());

        // something wrote around the gateway
        DB::table('statements')->where('subject_entity_id', $copy->id)->update(['status' => Statement::STATUS_REJECTED]);
        $this->artisan('statements:audit', ['--from' => 1])->expectsOutputToContain('1 drifted')->assertFailed();
        $this->assertSame(Statement::STATUS_CANDIDATE, Statement::query()->where('subject_entity_id', $copy->id)->value('status'));
        $this->artisan('statements:audit', ['--from' => 1])->assertSuccessful();
        $this->assertNotNull($stale->fresh());
    }
}
