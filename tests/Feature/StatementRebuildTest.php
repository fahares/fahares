<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\Work;
use App\Statements\Gateway;
use App\Statements\Rebuild;
use App\Statements\Registry;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.795 (backlog item 206): an entity's statements are built from its attestations, the same every time, and a
 * reviewer's decision follows the attestations it rested on (question 12 of the plan, with the made-up merges and
 * splits of phase 0's prototype).
 */
class StatementRebuildTest extends TestCase
{
    private Gateway $gateway;

    private Rebuild $rebuild;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->gateway = new Gateway();
        $this->rebuild = new Rebuild();
    }

    private function person(string $name): Entity
    {
        return Entity::for(Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'rb-' . uniqid()]));
    }

    private function copy(): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'rb-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'rb-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id]);
    }

    private function entry(Manuscript $copy): SourceEntry
    {
        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id,
            'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY]);
    }

    private function says(SourceEntry $entry, string $name, ?Entity $person = null): Attestation
    {
        return $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name($name, $person?->id), entry: $entry);
    }

    private function suggests(Manuscript $copy, string $name, ?Entity $person = null): Attestation
    {
        return $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name($name, $person?->id), subject: Entity::for($copy));
    }

    /** @return array<string, string> value key => status, of the copy's statements */
    private function statements(Manuscript $copy): array
    {
        $this->rebuild->of(Entity::for($copy));

        return Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->orderBy('id')->pluck('status', 'value_key')->all();
    }

    private function rebuildAndFind(Manuscript $copy, Attestation $attestation): int
    {
        $this->rebuild->of(Entity::for($copy));

        return (int) $attestation->fresh()->statement_id;
    }

    private function snapshot(): array
    {
        return [
            Statement::query()->orderBy('id')->get(['id', 'subject_entity_id', 'value_key', 'value_entity_id', 'value_text', 'status', 'support'])->toArray(),
            Attestation::query()->orderBy('id')->pluck('statement_id', 'id')->all(),
            Judgement::query()->orderBy('id')->get(['id', 'statement_id', 'needs_review', 'review_why'])->toArray(),
        ];
    }

    public function test_attestations_of_one_value_stand_behind_one_statement(): void
    {
        $copy = $this->copy();
        $zayd = $this->person('زید بن علی');
        $this->says($this->entry($copy), 'زید بن علی', $zayd);
        $this->says($this->entry($copy), 'زيد  ابن علي');
        $this->says($this->entry($copy), 'عمرو');
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('زید بن علی کاشانی'), entry: $this->entry($copy),
            more: ['certainty' => 'probable']);

        $statements = $this->statements($copy);

        // the longer wording of another source of this copy is the same scribe (step 14.806)
        $this->assertSame(["e:{$zayd->id}", 'n:عمرو'], array_keys($statements));
        $first = Statement::query()->where('value_key', "e:{$zayd->id}")->first();
        $this->assertSame(3, $first->support['attestations']);
        $this->assertSame(3, $first->support['sources']);
        $this->assertSame($zayd->id, $first->value_entity_id);
        $this->assertSame('زید بن علی', $first->value_text);
        $this->assertSame('probable', $first->support['doubt']);
        $this->assertSame(0, Attestation::query()->whereNull('statement_id')->count());
    }

    public function test_another_wording_of_a_copys_scribe_is_the_person_one_source_was_linked_to(): void
    {
        $copy = $this->copy();
        $ali = $this->person('علی رضا قمی');
        $this->says($this->entry($copy), 'علی رضا قمی', $ali);
        $this->says($this->entry($copy), 'علی رضا القمی بدرخواست ملا محمد صادق');
        // one word of the name differs: one of the two sources is wrong, and no rule says which
        $this->says($this->entry($copy), 'علی رضا کاشانی');

        $this->assertSame(["e:{$ali->id}", 'n:علیرضاکاشانی'], array_keys($this->statements($copy)));
        $this->assertSame(2, Statement::query()->where('value_key', "e:{$ali->id}")->first()->support['attestations']);
    }

    public function test_a_bare_name_that_is_the_linked_persons_own_name_is_that_person_and_its_decision_waits(): void
    {
        $copy = $this->copy();
        $javad = $this->person('ابن رمضان');
        // the source's wording is far from the person's name; the merged record's wording was kept as another opinion
        $this->says($this->entry($copy), 'محمد جعفر حاجی رمضان', $javad);
        $other = $this->says($this->entry($copy), 'محمد جواد بن حاجی رمضان');
        $this->gateway->judge(Statement::query()->findOrFail($this->rebuildAndFind($copy, $other)), Judgement::ALTERNATIVE, null);
        $this->assertCount(2, $this->statements($copy));

        // the site comes to hold that wording as one of the person's names
        Person::query()->whereKey($javad->record_id)->update(['aliases' => json_encode(['محمد جواد بن حاجی رمضان'])]);

        $this->assertSame(["e:{$javad->id}" => Statement::STATUS_CANDIDATE], $this->statements($copy));
        $judgement = Judgement::query()->sole();
        $this->assertTrue((bool) $judgement->needs_review);
        $this->assertSame(Judgement::WHY_NEW_SUPPORT, $judgement->review_why);
    }

    public function test_a_removed_record_says_nothing_and_speaks_again_when_it_is_restored(): void
    {
        $copy = $this->copy();
        $ali = $this->person('علی رضا قمی');
        $said = $this->says($this->entry($copy), 'علی رضا قمی', $ali);
        $this->gateway->judge(Statement::query()->findOrFail($this->rebuildAndFind($copy, $said)), Judgement::ACCEPT, null);
        $entity = Entity::for($copy);
        $this->assertSame(["e:{$ali->id}" => Statement::STATUS_ACCEPTED], $this->statements($copy));
        $versions = fn () => [$entity->fresh()->statements_version, $ali->fresh()->statements_version];

        $remover = new \App\Suggestions\RecordRemover();
        $before = $versions();
        $old = $remover->remove($copy);
        // the copy's entity is to be built again, and its rebuild tells the person it named
        $this->assertSame([$before[0] + 1, $before[1]], $versions());
        $this->rebuild->of($entity->fresh());
        $this->assertSame($before[1] + 1, $versions()[1]);
        // nothing is said of a record that is not there; the decision waits beside, as after a merge
        $this->assertSame(0, Statement::query()->where('subject_entity_id', $entity->id)->count());
        $this->assertSame([null, true], [Judgement::query()->sole()->statement_id, Judgement::query()->sole()->needs_review]);
        $this->assertSame(1, Attestation::query()->whereKey($said->id)->whereNull('retracted_at')->count());

        $remover->undo(Manuscript::class, $old);
        $this->rebuild->of($entity->fresh());
        $statement = Statement::query()->where('subject_entity_id', $entity->id)->sole();
        $this->assertSame([1, Statement::STATUS_ACCEPTED], [$statement->support['attestations'], $statement->status]);
        $this->assertNotNull($statement->basis);
        $this->assertSame([$statement->id, false], [Judgement::query()->sole()->statement_id, Judgement::query()->sole()->needs_review]);
    }

    public function test_a_record_removed_behind_the_models_back_is_found_by_the_sweep(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy), 'علی رضا قمی');
        $this->statements($copy);
        $entity = Entity::for($copy);
        $version = $entity->fresh()->statements_version;

        \Illuminate\Support\Facades\DB::table('manuscripts')->where('id', $copy->id)->delete();
        $this->assertSame(1, $this->gateway->removedRecords());
        $this->assertSame($version + 1, $entity->fresh()->statements_version);
        $this->rebuild->of($entity->fresh());
        $this->assertSame(0, Statement::query()->where('subject_entity_id', $entity->id)->count());
        // and it is found once: nothing is left that says anything
        $this->assertSame(0, $this->gateway->removedRecords());
    }

    public function test_two_names_one_source_gives_are_two_scribes(): void
    {
        $copy = $this->copy();
        $entry = $this->entry($copy);
        $this->says($entry, 'جلال الدین محمد بن علی', $this->person('جلال الدین محمد بن علی'));
        $this->says($entry, 'جلال الدین محمد');

        $this->assertArrayHasKey('n:جلالالدینمحمد', $this->statements($copy));
    }

    public function test_a_wording_that_fits_two_of_the_copys_scribes_is_neither(): void
    {
        $copy = $this->copy();
        $entry = $this->entry($copy);
        $this->says($entry, 'محمد حسین بن علی قمی', $this->person('محمد حسین بن علی قمی'));
        $this->says($entry, 'محمد حسین بن علی کاشانی', $this->person('محمد حسین بن علی کاشانی'));
        $this->says($this->entry($copy), 'محمد حسین بن علی');

        $this->assertArrayHasKey('n:محمدحسینبنعلی', $this->statements($copy));
    }

    public function test_a_rebuild_run_again_changes_nothing_and_keeps_every_id(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy), 'زید', $this->person('زید'));
        $this->suggests($copy, 'عمرو');
        $this->statements($copy);
        $this->gateway->judge(Statement::query()->where('value_key', 'n:عمرو')->first(), Judgement::ALTERNATIVE, null);
        $this->statements($copy);
        $before = $this->snapshot();

        $this->statements($copy);
        $this->statements($copy);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_rebuild_returns_the_version_it_started_from(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy), 'زید');
        $this->suggests($copy, 'عمرو');

        $this->assertSame(2, $this->rebuild->of(Entity::for($copy)));
    }

    public function test_absence_and_qualifiers_make_their_own_statements(): void
    {
        $copy = $this->copy();
        $zayd = $this->person('زید');
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'record', stance: Attestation::STANCE_ABSENT, entry: $this->entry($copy));
        $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('زید', $zayd->id), subject: Entity::for($copy),
            qualifiers: ['part' => ['value_text' => '1-50'], 'order' => ['value_number' => 1]]);
        $this->suggests($copy, 'زید');

        $statements = $this->statements($copy);

        $this->assertSame(['absent', "e:{$zayd->id}|part=1-50", "e:{$zayd->id}"], array_keys($statements));
        $withPart = Statement::query()->where('value_key', "e:{$zayd->id}|part=1-50")->first();
        $this->assertSame(['part'], DB::table('statement_qualifiers')->where('statement_id', $withPart->id)->pluck('qualifier')->all());
    }

    public function test_a_retracted_reading_no_longer_stands_and_its_statement_goes_unless_judged(): void
    {
        $copy = $this->copy();
        $kept = $this->says($this->entry($copy), 'زید');
        $gone = $this->says($this->entry($copy), 'عمرو');
        $judged = $this->says($this->entry($copy), 'بکر');
        $this->statements($copy);
        $this->gateway->judge(Statement::query()->where('value_key', 'n:بکر')->first(), Judgement::REJECT, null);

        $this->gateway->retract($gone);
        $this->gateway->retract($judged);
        $statements = $this->statements($copy);

        $this->assertSame(['n:زید' => 'candidate', 'n:بکر' => 'rejected'], $statements);
        $this->assertSame(0, Statement::query()->where('value_key', 'n:بکر')->first()->support['attestations']);
        $this->assertNotNull($kept->fresh()->statement_id);
    }

    public function test_the_last_decision_in_force_says_what_a_statement_is(): void
    {
        $copy = $this->copy();
        $this->suggests($copy, 'زید');
        $this->statements($copy);
        $statement = Statement::query()->first();

        $reject = $this->gateway->judge($statement, Judgement::REJECT, null);
        $this->assertSame(['n:زید' => 'rejected'], $this->statements($copy));

        $accept = $this->gateway->judge($statement, Judgement::ACCEPT, null);
        $this->gateway->judge($statement, Judgement::PREFER, null);
        $this->assertSame(['n:زید' => 'accepted'], $this->statements($copy));
        $this->assertTrue($statement->fresh()->preferred);
        $this->assertFalse($reject->fresh()->needs_review);

        // the acceptance is taken back: the rejection before it is in force again
        $this->gateway->judge($statement, Judgement::REOPEN, null, ['undoes_id' => $accept->id]);
        $this->assertSame(['n:زید' => 'candidate'], $this->statements($copy));
    }

    public function test_a_name_recognised_as_another_person_takes_its_judgement_along(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy), 'زید', $this->person('زید'));
        $alternative = $this->suggests($copy, 'عمرو');
        $this->statements($copy);
        $judgement = $this->gateway->judge($alternative->fresh()->statement, Judgement::ALTERNATIVE, null);
        $amr = $this->person('عمرو بن بکر');

        // what identification will do in phase 2
        DB::table('attestations')->where('id', $alternative->id)->update(['value_entity_id' => $amr->id]);
        $statements = $this->statements($copy);

        $this->assertSame('alternative', $statements["e:{$amr->id}"]);
        $this->assertArrayNotHasKey('n:عمرو', $statements);
        $this->assertFalse($judgement->fresh()->needs_review);
        $this->assertSame($alternative->fresh()->statement_id, $judgement->fresh()->statement_id);
    }

    public function test_a_decision_against_a_value_does_not_fall_on_what_a_source_says(): void
    {
        $copy = $this->copy();
        $zayd = $this->person('زید بن علی');
        $this->says($this->entry($copy), 'زید بن علی', $zayd);
        $alternative = $this->suggests($copy, 'ابن علی');
        $this->statements($copy);
        $judgement = $this->gateway->judge($alternative->fresh()->statement, Judgement::ALTERNATIVE, null);

        // the other name turns out to be the record's own scribe
        DB::table('attestations')->where('id', $alternative->id)->update(['value_entity_id' => $zayd->id]);
        $statements = $this->statements($copy);

        $this->assertSame(["e:{$zayd->id}" => 'candidate'], $statements);
        $this->assertTrue($judgement->fresh()->needs_review);
        $this->assertSame(Judgement::WHY_NEW_SUPPORT, $judgement->fresh()->review_why);
    }

    public function test_two_decisions_a_merge_brings_together_wait_and_come_back_when_it_is_undone(): void
    {
        [$a, $b] = [$this->copy(), $this->copy()];
        $this->says($this->entry($a), 'بکر');
        $rejected = $this->suggests($a, 'زید');
        $accepted = $this->suggests($b, 'زید');
        $this->statements($a);
        $this->statements($b);
        $reject = $this->gateway->judge($rejected->fresh()->statement, Judgement::REJECT, null);
        $accept = $this->gateway->judge($accepted->fresh()->statement, Judgement::ACCEPT, null);
        $this->assertSame(['n:بکر' => 'candidate', 'n:زید' => 'rejected'], $this->statements($a));
        $this->assertSame(['n:زید' => 'accepted'], $this->statements($b));
        $before = $this->snapshot();

        $this->gateway->merge(Entity::for($b), Entity::for($a));
        $this->assertSame([], $this->statements($b));
        $this->assertSame(['n:بکر' => 'candidate', 'n:زید' => 'candidate'], $this->statements($a));
        foreach ([$reject, $accept] as $judgement) {
            $this->assertTrue($judgement->fresh()->needs_review);
            $this->assertSame(Judgement::WHY_CONFLICT, $judgement->fresh()->review_why);
        }
        $this->assertSame(2, Statement::query()->where('value_key', 'n:زید')->first()->support['attestations']);

        $this->gateway->unmerge(Entity::for($b));
        $this->statements($a);
        $this->statements($b);
        $this->statements($a);
        $after = $this->snapshot();

        // the same statements, with the same decisions in force; b's statement is a new row
        $this->assertSame(array_column($before[0], 'status', 'subject_entity_id'), array_column($after[0], 'status', 'subject_entity_id'));
        $this->assertSame(['n:بکر' => 'candidate', 'n:زید' => 'rejected'], $this->statements($a));
        $this->assertSame(['n:زید' => 'accepted'], $this->statements($b));
        $this->assertFalse($reject->fresh()->needs_review);
        $this->assertFalse($accept->fresh()->needs_review);
    }

    public function test_a_later_decision_that_saw_the_earlier_ones_ground_replaces_it_without_review(): void
    {
        [$a, $b] = [$this->copy(), $this->copy()];
        $this->suggests($a, 'زید');
        $this->suggests($b, 'زید');
        $this->statements($a);
        $this->statements($b);
        foreach (Statement::all() as $i => $statement) {
            $this->gateway->judge($statement, $i ? Judgement::ACCEPT : Judgement::REJECT, null);
        }
        $this->gateway->merge(Entity::for($b), Entity::for($a));
        $this->assertSame(['n:زید' => 'candidate'], $this->statements($a));

        // a reviewer looks at the merged statement, with both attestations, and decides
        $this->gateway->judge(Statement::query()->where('subject_entity_id', Entity::for($a)->id)->first(), Judgement::ACCEPT, null);

        $this->assertSame(['n:زید' => 'accepted'], $this->statements($a));
        $this->assertSame(0, Judgement::query()->where('needs_review', true)->count());
    }

    public function test_a_decision_whose_attestations_part_ways_waits_for_a_reviewer(): void
    {
        [$a, $b] = [$this->copy(), $this->copy()];
        $zayd = $this->person('زید');
        $first = $this->entry($a);
        $second = $this->entry($a);
        $this->says($first, 'زید', $zayd);
        $this->says($second, 'زید');
        $this->statements($a);
        $judgement = $this->gateway->judge(Statement::query()->first(), Judgement::ACCEPT, null);
        $this->assertSame(["e:{$zayd->id}" => 'accepted'], $this->statements($a));

        // the second entry turns out to describe another copy
        $second->update(['citable_id' => $b->id]);
        $statements = $this->statements($a);
        $this->statements($b);
        $this->statements($a);

        $this->assertSame(["e:{$zayd->id}" => 'candidate'], $statements);
        $this->assertTrue($judgement->fresh()->needs_review);
        $this->assertSame(Judgement::WHY_SPLIT, $judgement->fresh()->review_why);
        $this->assertNull($judgement->fresh()->statement_id);
        $this->assertSame(['n:زید' => 'candidate'], $this->statements($b));
    }

    public function test_a_person_merged_into_another_is_the_other_in_every_statement(): void
    {
        $copy = $this->copy();
        [$zayd, $twin] = [$this->person('زید بن علی'), $this->person('زید بن علی کاشانی')];
        $this->says($this->entry($copy), 'زید بن علی', $zayd);
        $this->says($this->entry($copy), 'زید بن علی کاشانی', $twin);
        $this->assertCount(2, $this->statements($copy));

        $this->gateway->merge($twin, $zayd);
        $this->assertSame(["e:{$zayd->id}"], array_keys($this->statements($copy)));

        $this->gateway->unmerge($twin->fresh());
        $this->assertSame(["e:{$zayd->id}", "e:{$twin->id}"], array_keys($this->statements($copy)));
    }
}
