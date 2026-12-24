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

    public function test_a_person_is_stale_when_what_a_copy_says_of_him_changes_and_not_otherwise(): void
    {
        $person = Entity::for(\App\Models\Person::create(['name' => 'زید', 'normalized_name' => 'زید', 'slug' => 'rf-' . uniqid()]));
        $copy = $this->copy('عمرو');
        $refresh = new Refresh();
        $said = $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('زید', $person->id), subject: $copy);

        $refresh->entity($copy);
        $this->assertSame([$person->id], Refresh::stale()->pluck('id')->all());
        $refresh->entity($person);

        // built again with nothing new said: the person is left alone
        $refresh->entity($copy);
        $this->assertSame(0, Refresh::stale()->count());

        // the suggestion is accepted: what the copy says of the person has changed
        $this->gateway->judge($said->fresh()->statement, \App\Models\Judgement::ACCEPT, null);
        $refresh->entity($copy);
        $this->assertSame([$person->id], Refresh::stale()->pluck('id')->all());
    }

    public function test_merging_a_person_makes_the_copies_that_name_him_stale(): void
    {
        $make = fn (string $name) => Entity::for(\App\Models\Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'rf-' . uniqid()]));
        [$zayd, $twin] = [$make('زید بن علی'), $make('زید بن علی کاشانی')];
        $copy = $this->copy('عمرو');
        $other = $this->copy('بکر');
        $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('زید بن علی کاشانی', $twin->id), subject: $copy);
        $refresh = new Refresh();
        foreach ([$copy, $other, $zayd, $twin] as $entity) {
            $refresh->entity($entity);
        }
        $this->assertSame(0, Refresh::stale()->count());

        $this->gateway->merge($twin, $zayd);

        $this->assertEqualsCanonicalizing([$copy->id, $zayd->id, $twin->id], Refresh::stale()->pluck('id')->all());
        $this->artisan('statements:rebuild')->assertSuccessful();
        $this->assertSame(1, Statement::query()->where('subject_entity_id', $copy->id)->where('value_key', "e:{$zayd->id}")->count());

        $this->gateway->unmerge($twin->fresh());
        $this->assertContains($copy->id, Refresh::stale()->pluck('id')->all());
        $this->assertNotContains($other->id, Refresh::stale()->pluck('id')->all());
    }

    public function test_an_entry_that_moves_or_whose_tie_is_decided_makes_its_records_stale(): void
    {
        $from = $this->copy('زید');
        $to = $this->copy('عمرو');
        $refresh = new Refresh();
        $refresh->entity($from);
        $refresh->entity($to);
        $entry = SourceEntry::query()->findOrFail(Attestation::query()->orderBy('id')->value('source_entry_id'));

        // a column the statements do not read
        $entry->update(['entry_text' => 'متن مدخل']);
        $this->assertSame(0, Refresh::stale()->count());

        $entry->update(['status' => SourceEntry::STATUS_REJECTED]);
        $this->assertSame([$from->id], Refresh::stale()->pluck('id')->all());
        $refresh->entity($from);
        $this->assertNull(Statement::query()->where('subject_entity_id', $from->id)->value('basis'));

        $entry->update(['citable_id' => $to->record_id, 'status' => SourceEntry::STATUS_VERIFIED]);
        $this->assertEqualsCanonicalizing([$from->id, $to->id], Refresh::stale()->pluck('id')->all());
        $this->artisan('statements:rebuild')->assertSuccessful();
        $this->assertSame(0, Statement::query()->where('subject_entity_id', $from->id)->count());
        $this->assertSame(2, Statement::query()->where('subject_entity_id', $to->id)->count());

        // an entry with no attestation costs nothing and marks nothing
        $bare = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $to->record_id,
            'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY]);
        $bare->update(['citable_id' => $from->record_id]);
        $bare->delete();
        $this->assertSame(0, Refresh::stale()->count());
    }

    public function test_the_attestations_of_a_deleted_entry_keep_what_they_were_about(): void
    {
        $copy = $this->copy('زید');
        (new Refresh())->entity($copy);
        $entry = SourceEntry::query()->findOrFail(Attestation::query()->value('source_entry_id'));

        $entry->delete();

        $attestation = Attestation::query()->first();
        $this->assertNull($attestation->source_entry_id);
        $this->assertSame($copy->id, $attestation->subject_entity_id);
        $this->assertTrue($this->gateway->subjectOf($attestation)->is($copy));
        (new Refresh())->entity($copy);
        $this->assertSame(['n:زید'], Statement::query()->where('subject_entity_id', $copy->id)->pluck('value_key')->all());
        $this->assertSame(0, Refresh::stale()->count());
    }
}
