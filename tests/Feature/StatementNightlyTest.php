<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\Work;
use App\Services\PersonMerger;
use App\Statements\Registry;
use App\Statements\ShadowLog;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.845 (backlog item 206, phase 2 step 5): during the shadow period the nightly sweep brings the statements in
 * step with what today's code wrote in the columns and logs where the two differ; a person folded into another takes
 * his entity along.
 */
class StatementNightlyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'sn-' . uniqid()]);
    }

    private function copy(array $columns = []): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'sn-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'sn-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id] + $columns);
        if (! SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->where('is_primary', 1)->exists()) {
            $source = Source::create(['code' => 'sn-' . uniqid(), 'kind' => Source::KIND_UNION_CATALOGUE,
                'rank' => Source::KIND_RANKS[Source::KIND_UNION_CATALOGUE], 'title' => 'منبع آزمایشی']);
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
                'origin' => SourceEntry::ORIGIN_FANKHA, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => true]);
        }

        return $copy;
    }

    public function test_the_sweep_follows_a_column_written_without_the_model_and_logs_only_what_differs(): void
    {
        $this->assertSame('shadow', Registry::get('scribe')->stage);
        $plain = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $flagged = $this->copy(['scribe_name' => 'سید محمد طباطبائی و عبد المجید حسینی', 'has_other_scribes' => true]);

        $this->assertFalse(ShadowLog::begun());
        $this->artisan('statements:nightly', ['--baseline' => true])->assertSuccessful();
        $this->assertTrue(ShadowLog::begun());
        $this->assertSame(1, Statement::query()->where('subject_entity_id', Entity::for($plain)->id)->count());
        // the flag that says «and others» where the wording names none is a difference read before the period began
        $this->assertSame([[Entity::for($flagged)->id, 1]], DB::table(ShadowLog::TABLE)->get()->map(fn ($r) => [$r->entity_id, (int) $r->baseline])->all());
        $this->assertSame(0, ShadowLog::unexplained()->count());

        // today's code writes the column with no model event
        DB::table('manuscripts')->where('id', $plain->id)->update(['scribe_name' => 'حسن بن حسین قمی']);
        $this->artisan('statements:nightly')->assertSuccessful();
        $this->assertSame('حسن بن حسین قمی', Attestation::query()->standing()->whereNotNull('value_text')
            ->whereIn('source_entry_id', SourceEntry::query()->where('citable_id', $plain->id)->where('citable_type', Manuscript::class)->pluck('id'))->sole()->value_text);
        $this->assertSame(0, ShadowLog::unexplained()->count());

        // a flag put right closes its difference
        DB::table('manuscripts')->where('id', $flagged->id)->update(['has_other_scribes' => false]);
        $this->artisan('statements:nightly')->assertSuccessful();
        $this->assertSame(0, ShadowLog::open()->count());
        $this->artisan('statements:nightly', ['--report' => true])->expectsOutputToContain('0 difference(s) since the baseline')->assertSuccessful();
    }

    public function test_a_person_folded_into_another_takes_his_entity_along(): void
    {
        $gone = $this->person('محمد بن علی قمی');
        $kept = $this->person('محمد بن علی القمی');
        $copy = $this->copy(['scribe_id' => $gone->id, 'scribe_name' => 'محمد بن علی قمی']);
        $this->artisan('statements:nightly')->assertSuccessful();
        $entity = Entity::for($gone);

        (new PersonMerger())->merge($gone, $kept);
        $this->assertSame(Entity::for($kept)->id, $entity->fresh()->merged_into_id);

        $this->artisan('statements:nightly')->assertSuccessful();
        $this->assertSame(Entity::for($kept)->id, Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->sole()->value_entity_id);
        $this->assertSame(0, ShadowLog::open()->count());
    }
}
