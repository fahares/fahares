<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\User;
use App\Models\Work;
use App\Statements\Gateway;
use App\Statements\Rebuild;
use App\Statements\Registry;
use App\Statements\Value;
use Tests\TestCase;

/**
 * Step 14.932 (backlog item 206): the judgements of an approved list are recorded as the user's, only with --apply,
 * and a copy that is no longer as it was read is left alone.
 */
class StatementsJudgeListCommandTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->file = 'test-' . uniqid() . '.tsv';
    }

    protected function tearDown(): void
    {
        @unlink(base_path('database/data/statements/' . $this->file));
        parent::tearDown();
    }

    /** @return array{0: Manuscript, 1: Person, 2: Statement, 3: Statement} a copy whose library catalogue says «بی‌کا» and Fankha a person */
    private function copy(): array
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'jl-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'jl-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $person = Person::create(['name' => 'بکر بن زید قمی', 'normalized_name' => 'بکر بن زید قمی', 'slug' => 'jl-' . uniqid()]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id, 'scribe_id' => $person->id, 'scribe_name' => 'بکر بن زید قمی']);
        $gateway = new Gateway();
        $entry = function (string $kind, bool $primary) use ($copy) {
            $source = Source::create(['code' => 'jl-' . uniqid(), 'kind' => $kind, 'rank' => Source::KIND_RANKS[$kind], 'title' => 'منبع آزمایشی']);

            return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
                'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => $primary]);
        };
        $named = $gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('بکر بن زید قمی', Entity::for($person)->id),
            entry: $entry(Source::KIND_UNION_CATALOGUE, true), more: ['raw_text' => 'بکر بن زید قمی']);
        $absent = $gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', stance: Attestation::STANCE_ABSENT, entry: $entry(Source::KIND_LIBRARY_CATALOGUE, false));
        (new Rebuild())->of(Entity::for($copy));

        return [$copy, $person, Statement::findOrFail($named->fresh()->statement_id), Statement::findOrFail($absent->fresh()->statement_id)];
    }

    private function write(array ...$rows): void
    {
        file_put_contents(base_path('database/data/statements/' . $this->file),
            "manuscript_id\tgroup\tperson_id\tperson\n" . implode('', array_map(fn ($r) => implode("\t", $r) . "\n", $rows)));
    }

    public function test_without_apply_nothing_is_recorded_and_apply_needs_the_reviewer(): void
    {
        [$copy, $person] = $this->copy();
        $this->write([$copy->id, 'collection', $person->id, 'x']);

        $this->artisan("statements:judge-list {$this->file}")->expectsOutputToContain('Would record: 1 judged')->assertSuccessful();
        $this->artisan("statements:judge-list {$this->file} --apply")->assertFailed();
        $this->assertSame(0, Judgement::query()->count());
    }

    public function test_the_person_is_accepted_and_the_absence_kept_as_another_saying(): void
    {
        config(['statements.live' => ['scribe']]);
        [$copy, $person, $named, $absent] = $this->copy();
        $user = User::factory()->create();
        $this->write([$copy->id, 'autograph', $person->id, 'x']);

        $this->artisan("statements:judge-list {$this->file} --user={$user->id} --apply")->expectsOutputToContain('Recorded: 1 judged')->assertSuccessful();

        $this->assertSame([Statement::STATUS_ACCEPTED, Statement::STATUS_ALTERNATIVE], [$named->fresh()->status, $absent->fresh()->status]);
        $this->assertSame([$user->id, 'panel'], [Judgement::query()->where('statement_id', $named->id)->value('user_id'), Judgement::query()->where('statement_id', $named->id)->value('via')]);
        $this->assertSame([$person->id, false], [$copy->fresh()->scribe_id, (bool) $copy->fresh()->is_bika]);

        // a second run finds the copy decided and leaves it alone
        $this->artisan("statements:judge-list {$this->file} --user={$user->id} --apply")->expectsOutputToContain('0 judged, 1 decided already')->assertSuccessful();
        $this->assertSame(2, Judgement::query()->count());
    }

    public function test_a_copy_whose_person_is_no_longer_said_is_left_alone(): void
    {
        [$copy] = $this->copy();
        $other = Person::create(['name' => 'عمرو', 'normalized_name' => 'عمرو', 'slug' => 'jl-' . uniqid()]);
        Entity::for($other);
        $this->write([$copy->id, 'same_person', $other->id, 'x']);

        $this->artisan("statements:judge-list {$this->file} --user=" . User::factory()->create()->id . ' --apply')
            ->expectsOutputToContain('0 judged, 0 decided already, 1 person not said')->assertSuccessful();
        $this->assertSame(0, Judgement::query()->count());
    }
    public function test_a_copy_left_to_the_order_of_sources_is_not_judged_and_its_item_is_closed(): void
    {
        [$copy, $person, $named] = $this->copy();
        $item = \Illuminate\Support\Facades\DB::table(\App\Statements\ReviewList::TABLE)->insertGetId(['entity_id' => $named->subject_entity_id,
            'property' => 'scribe', 'reason' => 'absent_and_named', 'why' => 'x', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->write([$copy->id, 'leave', $person->id, 'x']);

        $this->artisan("statements:judge-list {$this->file} --user=" . User::factory()->create()->id . ' --apply')
            ->expectsOutputToContain('1 left to the order of sources')->assertSuccessful();

        $this->assertSame(0, Judgement::query()->count());
        $this->assertNotNull(\Illuminate\Support\Facades\DB::table(\App\Statements\ReviewList::TABLE)->where('id', $item)->value('closed_at'));
    }

    public function test_a_copy_that_was_read_keeps_every_other_saying_beside_the_accepted_person(): void
    {
        [$copy, $person, $named, $absent] = $this->copy();
        $this->write([$copy->id, 'read', $person->id, 'x']);

        $this->artisan("statements:judge-list {$this->file} --user=" . User::factory()->create()->id . ' --apply')->assertSuccessful();

        $this->assertSame([Statement::STATUS_ACCEPTED, Statement::STATUS_ALTERNATIVE], [$named->fresh()->status, $absent->fresh()->status]);
    }
    public function test_a_saying_with_no_person_is_accepted_or_rejected_by_its_group(): void
    {
        [$copy, , $named, $absent] = $this->copy();
        [$other, , $phrase] = $this->copy();
        $user = User::factory()->create();
        $this->write([$copy->id, 'said', '', ''], [$other->id, 'not_a_scribe', '', '']);

        \Illuminate\Support\Facades\Artisan::call("statements:judge-list {$this->file} --user={$user->id} --apply");
        $this->assertStringContainsString('Recorded: 2 judged', \Illuminate\Support\Facades\Artisan::output());

        $this->assertSame([Statement::STATUS_ACCEPTED, Statement::STATUS_ALTERNATIVE], [$named->fresh()->status, $absent->fresh()->status]);
        // what the verdict then does to the statement is the rebuild's own matter (StatementDecidedTest)
        $this->assertSame([Judgement::REJECT, $user->id], [Judgement::query()->where('statement_id', $phrase->id)->value('verdict'),
            Judgement::query()->where('statement_id', $phrase->id)->value('user_id')]);
        $this->assertSame(0, Judgement::query()->where('statement_id', '!=', $phrase->id)->whereIn('statement_id',
            Statement::query()->where('subject_entity_id', $phrase->subject_entity_id)->select('id'))->count());
    }
}
