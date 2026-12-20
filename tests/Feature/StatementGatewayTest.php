<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Property;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\Work;
use App\Statements\Gateway;
use App\Statements\Refused;
use App\Statements\Registry;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.794 (backlog item 206): the gateway writes what the registry allows, refuses the rest and writes nothing
 * then, and marks the subject of every write as changed.
 */
class StatementGatewayTest extends TestCase
{
    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->gateway = new Gateway();
    }

    private function person(string $name = 'محمد بن علی'): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'gw-' . uniqid()]);
    }

    private function work(): Work
    {
        return Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'gw-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
    }

    private function copy(): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'gw-lib-' . uniqid()]);

        return Manuscript::create(['work_id' => $this->work()->id, 'sequence_number' => 1, 'volume_number' => 1,
            'page_start' => 1, 'library_id' => $library->id]);
    }

    private function entry(Manuscript $copy): SourceEntry
    {
        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id,
            'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY]);
    }

    public function test_a_sources_attestation_is_tied_to_its_entry_and_marks_the_record_changed(): void
    {
        $copy = $this->copy();

        $attestation = $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('محمد  ابن علي'),
            entry: $this->entry($copy), more: ['raw_text' => 'به خط محمد ابن علي', 'certainty' => 'probable', 'hedge_raw' => 'گویا']);

        $this->assertNull($attestation->subject_entity_id);
        $this->assertSame('محمد ابن علي', $attestation->value_text);
        $this->assertSame('n:محمدبنعلی', $attestation->value_key);
        $this->assertSame('probable', $attestation->certainty);
        $this->assertNull($attestation->statement_id);
        $entity = Entity::for($copy);
        $this->assertSame(1, $entity->statements_version);
        $this->assertTrue($entity->isStale());
        $this->assertTrue($this->gateway->subjectOf($attestation)->is($entity));
    }

    public function test_a_users_attestation_names_its_subject_and_may_name_the_person(): void
    {
        $copy = Entity::for($this->copy());
        $person = Entity::for($this->person());

        $attestation = $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('محمد بن علی', $person->id),
            subject: $copy, qualifiers: ['part' => ['value_text' => '1-50', 'raw_text' => 'برگ ۱ تا ۵۰'], 'order' => ['value_number' => 2]],
            more: ['author_id' => null, 'reason' => 'انجامۀ نسخه']);

        $this->assertSame($copy->id, $attestation->subject_entity_id);
        $this->assertSame("e:{$person->id}|part=1-50", $attestation->value_key);
        $this->assertSame(2, DB::table('attestation_qualifiers')->where('attestation_id', $attestation->id)->count());
        $this->assertSame(1, $copy->fresh()->statements_version);
        $this->assertSame(0, $person->fresh()->statements_version);
    }

    public function test_absence_is_an_attestation_without_a_value(): void
    {
        $attestation = $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'record',
            stance: Attestation::STANCE_ABSENT, entry: $this->entry($this->copy()));

        $this->assertSame('absent', $attestation->value_key);
        $this->assertNull($attestation->value_text);
    }

    public function test_what_the_registry_does_not_allow_is_refused_and_nothing_is_written(): void
    {
        $copy = $this->copy();
        $entry = $this->entry($copy);
        $subject = Entity::for($copy);
        $person = Entity::for($this->person());
        $before = $subject->fresh()->statements_version;
        $name = Value::name('زید');

        $refused = [
            'an unknown property' => fn () => $this->gateway->attest('colour', Attestation::KIND_USER, 'manual', $name, subject: $subject),
            'a subject of another type' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', $name, subject: $person),
            'a value of another type' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::number(5), subject: $subject),
            'a value entity of another type' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('زید', $subject->id), subject: $subject),
            'no value' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', subject: $subject),
            'an empty name' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name(' '), subject: $subject),
            'none, with a value' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', $name, Attestation::STANCE_ABSENT, subject: $subject),
            'an unknown stance' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', $name, 'maybe', subject: $subject),
            'an unknown kind' => fn () => $this->gateway->attest('scribe', 'rumour', 'manual', $name, subject: $subject),
            'neither entry nor subject' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', $name),
            'both entry and subject' => fn () => $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', $name, entry: $entry, subject: $subject),
            'a user tied to an entry' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', $name, entry: $entry),
            'a source with no address' => fn () => $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'manual', $name, subject: $subject),
            'a qualifier the property does not take' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', $name, subject: $subject, qualifiers: ['time' => ['value_from' => 1100]]),
            'an empty qualifier' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', $name, subject: $subject, qualifiers: ['part' => ['value_text' => '']]),
            'a column that is not the caller\'s' => fn () => $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', $name, subject: $subject, more: ['statement_id' => 1]),
        ];
        foreach ($refused as $what => $write) {
            try {
                $write();
                $this->fail("Accepted: {$what}");
            } catch (Refused) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Attestation::query()->count());
        $this->assertSame($before, $subject->fresh()->statements_version);
    }

    public function test_a_source_without_an_entry_keeps_its_citation_as_written(): void
    {
        $attestation = $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'manual', Value::name('زید'),
            subject: Entity::for($this->copy()), more: ['citation_raw' => 'فهرست کتابخانۀ فلان، ج ۲، ص ۱۴']);

        $this->assertSame('فهرست کتابخانۀ فلان، ج ۲، ص ۱۴', $attestation->citation_raw);
    }

    public function test_retracting_keeps_the_row_and_marks_the_record_changed_once(): void
    {
        $copy = $this->copy();
        $attestation = $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('زید'), entry: $this->entry($copy));

        $this->gateway->retract($attestation);
        $this->gateway->retract($attestation->fresh());

        $this->assertNotNull($attestation->fresh()->retracted_at);
        $this->assertSame(0, Attestation::query()->standing()->count());
        $this->assertSame(2, Entity::for($copy)->statements_version);
    }

    public function test_a_judgement_keeps_the_attestations_the_reviewer_saw(): void
    {
        $copy = Entity::for($this->copy());
        $seen = $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('زید'), subject: $copy);
        $gone = $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('زید'), subject: $copy);
        // what the rebuild of step 4 will do
        $statement = Statement::query()->create(['subject_entity_id' => $copy->id, 'property_id' => Property::byKey('scribe')->id,
            'value_text' => 'زید', 'value_key' => $seen->value_key]);
        Attestation::query()->whereKey([$seen->id, $gone->id])->update(['statement_id' => $statement->id]);
        $this->gateway->retract($gone->fresh());
        $before = $copy->fresh()->statements_version;

        $judgement = $this->gateway->judge($statement, Judgement::ACCEPT, null, ['reason' => 'انجامۀ نسخه']);

        $this->assertSame([$seen->id], $judgement->attestations->pluck('id')->all());
        $this->assertSame($statement->id, $judgement->statement_id);
        $this->assertFalse($judgement->fresh()->needs_review);
        $this->assertNotNull($judgement->decided_at);
        $this->assertSame($before + 1, $copy->fresh()->statements_version);
    }

    public function test_a_statement_nothing_stands_behind_and_an_unknown_verdict_are_refused(): void
    {
        $copy = Entity::for($this->copy());
        $statement = Statement::query()->create(['subject_entity_id' => $copy->id, 'property_id' => Property::byKey('scribe')->id,
            'value_key' => 'n:زید']);

        foreach ([fn () => $this->gateway->judge($statement, Judgement::ACCEPT, null),
            fn () => $this->gateway->judge($statement, 'shrug', null),
            fn () => $this->gateway->judge($statement, Judgement::ACCEPT, null, ['needs_review' => true])] as $write) {
            try {
                $write();
                $this->fail('Accepted.');
            } catch (Refused) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Judgement::query()->count());
    }

    public function test_a_merge_is_one_column_marks_both_changed_and_is_undone_whole(): void
    {
        [$a, $b, $c] = array_map(fn () => Entity::for($this->person('شخص ' . uniqid())), [1, 2, 3]);
        $copy = $this->copy();
        $attestation = $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('زید'), entry: $this->entry($copy));
        $other = Entity::for($this->copy());

        $this->gateway->merge($a, $b);
        $this->gateway->merge($b->fresh(), $c);
        $this->assertTrue($a->fresh()->current()->is($c));
        $this->assertSame(1, $a->fresh()->statements_version);
        $this->assertSame(2, $b->fresh()->statements_version);

        // a record merged into another: its entry's attestation is about the other one now, untouched
        $this->gateway->merge(Entity::for($copy), $other);
        $this->assertTrue($this->gateway->subjectOf($attestation->fresh())->is($other));
        $this->assertSame($attestation->updated_at->toDateTimeString(), $attestation->fresh()->updated_at->toDateTimeString());

        $this->gateway->unmerge(Entity::for($copy));
        $this->assertTrue($this->gateway->subjectOf($attestation->fresh())->is(Entity::for($copy)));
    }

    public function test_a_merge_across_types_or_into_itself_is_refused(): void
    {
        $a = Entity::for($this->person());
        $b = Entity::for($this->person());
        $copy = Entity::for($this->copy());
        $this->gateway->merge($a, $b);

        foreach ([fn () => $this->gateway->merge($a, $copy), fn () => $this->gateway->merge($b, $b),
            fn () => $this->gateway->merge($b->fresh(), $a->fresh())] as $write) {
            try {
                $write();
                $this->fail('Accepted.');
            } catch (Refused) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($b->fresh()->merged_into_id);
    }
}
