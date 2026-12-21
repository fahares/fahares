<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Statements\Projector;
use App\Statements\Readers\RecordFill;
use App\Statements\Rebuild;
use App\Statements\Registry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.803 (backlog item 206, phase 2 step 2): the attestations read from the records' columns are kept in step
 * with the columns, and a run that finds nothing new writes nothing.
 */
class StatementFillTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'sf-' . uniqid()]);
    }

    private function copy(array $columns = []): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'sf-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'sf-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id] + $columns);
        if (! SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->where('is_primary', 1)->exists()) {
            $source = Source::create(['code' => 'sf-' . uniqid(), 'kind' => Source::KIND_UNION_CATALOGUE,
                'rank' => Source::KIND_RANKS[Source::KIND_UNION_CATALOGUE], 'title' => 'منبع آزمایشی']);
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
                'origin' => SourceEntry::ORIGIN_FANKHA, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => true]);
        }

        return $copy;
    }

    private function fill(array $ids, bool $dry = false): array
    {
        return array_diff_key((new RecordFill())->scribes($ids, $dry), ['refused' => 0]);
    }

    private function written(): array
    {
        return [DB::table('attestations')->count(), DB::table('attestations')->max('updated_at'), DB::table('attestation_qualifiers')->count(),
            DB::table('entities')->sum('statements_version')];
    }

    public function test_the_first_run_attests_and_the_second_writes_nothing(): void
    {
        $scribe = $this->person('محمد بن علی قمی');
        $ids = [$this->copy(['scribe_id' => $scribe->id, 'scribe_name' => 'محمد بن علی القمی', 'scribe_hedge_raw' => 'گویا', 'scribe_certainty' => 'probable'])->id,
            $this->copy(['is_bika' => true])->id, $this->copy(['scribe_name' => 'حسن بن حسین'])->id, $this->copy()->id];

        $this->assertSame(['copies' => 4, 'kept' => 0, 'added' => 3, 'retracted' => 0], $this->fill($ids));
        $before = $this->written();
        $this->assertSame(['copies' => 4, 'kept' => 3, 'added' => 0, 'retracted' => 0], $this->fill($ids));
        $this->assertSame($before, $this->written());

        foreach ($ids as $id) {
            $entity = Entity::for(Manuscript::query()->find($id));
            (new Rebuild())->of($entity);
            $this->assertSame([], (new Projector())->differences($entity));
        }
    }

    public function test_a_dry_run_counts_and_writes_nothing(): void
    {
        $id = $this->copy(['scribe_name' => 'حسن بن حسین'])->id;

        $this->assertSame(['copies' => 1, 'kept' => 0, 'added' => 1, 'retracted' => 0], $this->fill([$id], dry: true));
        $this->assertSame(0, DB::table('attestations')->count());
    }

    public function test_a_column_that_changed_retracts_the_old_reading_and_attests_the_new(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $this->fill([$copy->id]);
        $old = Attestation::query()->sole();

        $copy->update(['scribe_name' => 'حسن بن حسین تبریزی']);
        $this->assertSame(['copies' => 1, 'kept' => 0, 'added' => 1, 'retracted' => 1], $this->fill([$copy->id]));
        $this->assertNotNull($old->fresh()->retracted_at);
        $this->assertSame('حسن بن حسین تبریزی', Attestation::query()->standing()->sole()->value_text);

        // and a scribe the record no longer names at all
        $copy->update(['scribe_name' => null, 'is_bika' => true]);
        $this->assertSame(['copies' => 1, 'kept' => 0, 'added' => 1, 'retracted' => 1], $this->fill([$copy->id]));
        $this->assertSame(Attestation::STANCE_ABSENT, Attestation::query()->standing()->sole()->stance);
        $entity = Entity::for($copy);
        (new Rebuild())->of($entity);
        $this->assertSame([], (new Projector())->differences($entity));
    }

    public function test_an_attestation_of_another_method_is_left_alone(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $entry = SourceEntry::query()->where('citable_id', $copy->id)->where('citable_type', Manuscript::class)->sole();
        $other = (new \App\Statements\Gateway())->attest('scribe', Attestation::KIND_SOURCE, 'rule', \App\Statements\Value::name('علی بن احمد'), entry: $entry);
        $this->fill([$copy->id]);
        $copy->update(['scribe_name' => null]);

        $this->assertSame(['copies' => 1, 'kept' => 0, 'added' => 0, 'retracted' => 1], $this->fill([$copy->id]));
        $this->assertNull($other->fresh()->retracted_at);
    }

    public function test_the_command_goes_by_id_and_says_where_to_go_on(): void
    {
        $ids = [$this->copy(['is_bika' => true])->id, $this->copy(['is_bika' => true])->id, $this->copy(['is_bika' => true])->id];

        $this->artisan('statements:fill', ['property' => 'scribe', '--from' => $ids[0], '--to' => $ids[1], '--chunk' => 1])
            ->expectsOutputToContain('2 copies: 0 kept, 2 added, 0 retracted, 0 refused. To go on from here: --from=' . ($ids[1] + 1))
            ->assertSuccessful();
        $this->artisan('statements:fill', ['property' => 'scribe', '--from' => $ids[0], '--dry-run' => true])
            ->expectsOutputToContain('[dry run] 3 copies: 2 kept, 1 added')->assertSuccessful();
        $this->assertSame(2, DB::table('attestations')->count());
        $this->artisan('statements:fill', ['property' => 'author'])->assertFailed();
    }
}
