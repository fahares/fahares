<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Property;
use App\Statements\PropertyDefinition;
use App\Statements\Registry;
use App\Statements\ValueType;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Step 14.790 (backlog item 206): the registry in code is whole, and the `properties` table follows it.
 */
class StatementRegistryTest extends TestCase
{
    public function test_the_scribe_is_defined_as_the_plan_says(): void
    {
        $scribe = Registry::get('scribe');

        $this->assertSame([Entity::MANUSCRIPT], $scribe->subjectTypes);
        $this->assertSame(ValueType::EntityOrName, $scribe->valueType);
        $this->assertSame([Entity::PERSON], $scribe->valueEntityTypes);
        $this->assertSame(PropertyDefinition::SINGLE_PER_PART, $scribe->cardinality);
        $this->assertTrue($scribe->absenceMeaningful);
        $this->assertSame(PropertyDefinition::STAGE_LEGACY, $scribe->stage);
        $this->assertTrue(Registry::has('scribe'));
        $this->assertFalse(Registry::has('manuscript.scribe'));
    }

    public function test_an_unknown_property_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Registry::get('no_such_property');
    }

    public function test_sync_writes_the_rows_once_and_then_changes_nothing(): void
    {
        $this->assertNotSame([], Registry::drift());

        $first = Registry::sync();
        $this->assertSame(array_keys(Registry::all()), $first['created']);
        $this->assertSame([], Registry::drift());
        $this->assertSame(count(Registry::all()), Property::query()->count());

        $second = Registry::sync();
        $this->assertSame(['created' => [], 'updated' => [], 'orphaned' => []], $second);
    }

    public function test_sync_brings_a_changed_row_back_and_reports_a_row_without_a_definition(): void
    {
        Registry::sync();
        Property::byKey('scribe')->update(['cardinality' => PropertyDefinition::SINGLE]);
        Property::query()->create(['key' => 'gone', 'value_type' => 'short_text', 'cardinality' => 'single']);

        $this->assertSame(['scribe.cardinality', 'gone: no definition'], Registry::drift());

        $report = Registry::sync();
        $this->assertSame(['scribe'], $report['updated']);
        $this->assertSame(['gone'], $report['orphaned']);
        $this->assertSame(PropertyDefinition::SINGLE_PER_PART, Property::byKey('scribe')->cardinality);
        $this->assertTrue(Property::query()->where('key', 'gone')->exists());
    }

    public function test_the_command_checks_and_syncs(): void
    {
        $this->artisan('statements:sync-properties --check')->assertFailed();
        $this->artisan('statements:sync-properties')->assertSuccessful();
        $this->artisan('statements:sync-properties --check')->assertSuccessful();
    }

    public function test_a_definition_that_does_not_hold_together_is_refused(): void
    {
        $make = fn (array $over) => new PropertyDefinition(...array_merge([
            'key' => 'thing', 'label' => 'چیز', 'subjectTypes' => [Entity::MANUSCRIPT],
            'valueType' => ValueType::ShortText, 'cardinality' => PropertyDefinition::SINGLE,
        ], $over));

        $this->assertSame('thing', $make([])->key);
        foreach ([
            ['key' => 'manuscript.thing'],
            ['cardinality' => 'many'],
            ['stage' => 'done'],
            ['subjectTypes' => []],
            ['qualifiers' => ['mood']],
            ['cardinality' => PropertyDefinition::SINGLE_PER_PART],
            ['valueEntityTypes' => [Entity::PERSON]],
            ['valueType' => ValueType::Entity],
        ] as $over) {
            try {
                $make($over);
                $this->fail('Accepted: ' . json_encode($over));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_every_value_type_names_its_columns(): void
    {
        foreach (ValueType::cases() as $type) {
            foreach ($type->columns() as $column) {
                $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('statements', $column), $column);
                $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('attestations', $column), $column);
            }
        }
    }
}
