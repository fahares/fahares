<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Statements\Gateway;
use App\Statements\Rebuild;
use App\Statements\Registry;
use App\Statements\ShadowLog;
use App\Statements\Value;
use Tests\TestCase;

/**
 * Step 14.930 (backlog item 206): the cutover command lays out only the records that differ, only once the property is
 * live, and only with --apply.
 */
class StatementsCutoverCommandTest extends TestCase
{
    private function differing(): Manuscript
    {
        Registry::sync();
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'co-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'co-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id, 'scribe_name' => 'نام کهنه']);
        $source = Source::create(['code' => 'co-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE,
            'rank' => Source::KIND_RANKS[Source::KIND_LIBRARY_CATALOGUE], 'title' => 'منبع آزمایشی']);
        $entry = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
            'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => true]);
        (new Gateway())->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('نام فهرست'), entry: $entry, more: ['raw_text' => 'نام فهرست']);
        (new Rebuild())->of(Entity::for($copy));
        // the shadow period saw the difference
        (new ShadowLog())->compare([Entity::for($copy)]);

        return $copy;
    }

    public function test_in_shadow_it_only_counts_and_refuses_to_apply(): void
    {
        $copy = $this->differing();

        $this->artisan('statements:cutover')->expectsOutputToContain('records whose columns differ from the statements: 1')->assertSuccessful();
        $this->artisan('statements:cutover --apply')->assertFailed();
        $this->assertSame('نام کهنه', $copy->fresh()->scribe_name);
    }

    public function test_live_it_lays_out_the_differing_records_only_with_apply(): void
    {
        $copy = $this->differing();
        config(['statements.live' => ['scribe']]);

        $this->artisan('statements:cutover')->expectsOutputToContain('Nothing written')->assertSuccessful();
        $this->assertSame('نام کهنه', $copy->fresh()->scribe_name);

        $this->artisan('statements:cutover --apply')->expectsOutputToContain('1 records laid out, 1 changed')->assertSuccessful();
        $this->assertSame('نام فهرست', $copy->fresh()->scribe_name);
        // and the shadow log finds nothing left
        (new ShadowLog())->compare([Entity::for($copy)]);
        $this->assertSame(0, ShadowLog::open()->where('entity_id', Entity::for($copy)->id)->count());
    }
}
