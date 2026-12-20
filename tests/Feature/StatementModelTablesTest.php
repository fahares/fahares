<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Property;
use App\Models\Statement;
use App\Models\Work;
use App\Statements\Registry;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Step 14.790 (backlog item 206): the statement model's tables and models hold what the plan says they hold. Nothing
 * of the site writes them yet.
 */
class StatementModelTablesTest extends TestCase
{
    private function person(): Person
    {
        $name = 'شخص ' . uniqid();

        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'sm-' . uniqid()]);
    }

    private function copy(): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی', 'city' => 'قم', 'slug' => 'sm-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'sm-work-' . uniqid()]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id]);
    }

    public function test_a_record_has_one_entity_made_on_first_use(): void
    {
        $copy = $this->copy();
        $person = $this->person();

        $entity = Entity::for($copy);

        $this->assertSame(Entity::MANUSCRIPT, $entity->type);
        $this->assertSame($copy->id, $entity->record_id);
        $this->assertTrue(Entity::for($copy)->is($entity));
        $this->assertSame(Entity::PERSON, Entity::for($person)->type);
        $this->assertSame(2, Entity::query()->count());
        $this->assertTrue($entity->record()->is($copy));
    }

    public function test_a_model_that_is_not_an_entity_type_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Entity::for(Property::query()->create(Registry::get('scribe')->row()));
    }

    public function test_a_merge_is_one_column_and_is_followed_to_its_end(): void
    {
        [$a, $b, $c] = array_map(fn () => Entity::for($this->person()), [1, 2, 3]);
        $a->update(['merged_into_id' => $b->id]);
        $b->update(['merged_into_id' => $c->id]);

        $this->assertTrue($a->fresh()->current()->is($c));
        $this->assertTrue($c->fresh()->current()->is($c));

        $a->update(['merged_into_id' => null]);
        $this->assertTrue($a->fresh()->current()->is($a));
    }

    public function test_an_entity_is_stale_while_its_projection_is_behind(): void
    {
        $entity = Entity::for($this->copy());
        $this->assertFalse($entity->isStale());

        $entity->increment('statements_version');
        $this->assertTrue($entity->fresh()->isStale());

        $entity->update(['projected_version' => $entity->fresh()->statements_version]);
        $this->assertFalse($entity->fresh()->isStale());
    }

    public function test_an_attestation_a_statement_and_a_judgement_hold_together(): void
    {
        Registry::sync();
        $property = Property::byKey('scribe');
        $copy = Entity::for($this->copy());
        $scribe = Entity::for($this->person());

        $statement = Statement::query()->create([
            'subject_entity_id' => $copy->id, 'property_id' => $property->id,
            'value_entity_id' => $scribe->id, 'value_text' => 'محمد بن علی', 'value_key' => 'e:' . $scribe->id,
        ]);
        $attestation = Attestation::query()->create([
            'kind' => Attestation::KIND_USER, 'subject_entity_id' => $copy->id, 'property_id' => $property->id,
            'value_text' => 'محمد بن علی', 'value_key' => 'n:محمد بن علی', 'method' => 'manual',
            'statement_id' => $statement->id,
        ]);
        $judgement = Judgement::query()->create([
            'statement_id' => $statement->id, 'verdict' => Judgement::ACCEPT, 'decided_at' => now(),
        ]);
        $judgement->attestations()->attach($attestation);

        $this->assertSame(Statement::STATUS_CANDIDATE, $statement->fresh()->status);
        $this->assertSame(Attestation::STANCE_ASSERTS, $attestation->fresh()->stance);
        $this->assertTrue($statement->attestations->first()->is($attestation));
        $this->assertTrue($judgement->attestations->first()->is($attestation));
        $this->assertTrue($copy->statements->first()->is($statement));
        $this->assertTrue($statement->property->is($property));
        $this->assertSame('scribe', $statement->property->definition()->key);
    }

    public function test_a_statement_is_unique_by_subject_property_and_value_key(): void
    {
        Registry::sync();
        $row = [
            'subject_entity_id' => Entity::for($this->copy())->id,
            'property_id' => Property::byKey('scribe')->id, 'value_text' => 'زید', 'value_key' => 'n:زید',
        ];
        Statement::query()->create($row);

        $this->expectException(QueryException::class);
        Statement::query()->create($row);
    }

    public function test_an_entity_with_statements_cannot_be_deleted(): void
    {
        Registry::sync();
        $copy = Entity::for($this->copy());
        Statement::query()->create(['subject_entity_id' => $copy->id, 'property_id' => Property::byKey('scribe')->id,
            'value_key' => 'absent']);

        $this->expectException(QueryException::class);
        $copy->delete();
    }
}
