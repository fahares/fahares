<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\Work;
use App\Statements\Gateway;
use App\Statements\Refresh;
use App\Statements\Registry;
use App\Statements\ShadowLog;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.975 (backlog item 206): the order of a copy's sources may move without a word to the model (entries
 * confirmed in one statement). Its stored choice among its sayings is stale then, and a stale choice hides a
 * difference from the shadow compare. The nightly sweep finds such copies, a copy built again is stamped so the
 * compare reads it, and the cutover compares every copy before it lays out.
 */
class StatementStaleChoiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
    }

    /** A copy the union catalogue names «نام فنخا» for, with a library catalogue's unconfirmed entry that says «نام فهرست». */
    private function copy(): array
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'sc-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'sc-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id, 'scribe_name' => 'نام فنخا']);
        $entries = [];
        foreach ([[Source::KIND_UNION_CATALOGUE, SourceEntry::ORIGIN_FANKHA, 'نام فنخا'], [Source::KIND_LIBRARY_CATALOGUE, SourceEntry::ORIGIN_MATCH, 'نام فهرست']] as [$kind, $origin, $name]) {
            $source = Source::create(['code' => 'sc-' . uniqid(), 'kind' => $kind, 'rank' => Source::KIND_RANKS[$kind], 'title' => 'منبع آزمایشی']);
            $entry = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
                'origin' => $origin, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => $origin === SourceEntry::ORIGIN_FANKHA]);
            (new Gateway())->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name($name), entry: $entry, more: ['raw_text' => $name]);
            $entries[] = $entry;
        }
        (new Refresh())->entity(Entity::for($copy));

        return [$copy, $entries[1]];
    }

    private function inEffect(Manuscript $copy): array
    {
        return Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->whereNotNull('basis')->pluck('value_text')->all();
    }

    public function test_entries_confirmed_without_the_models_events_leave_a_stale_choice_that_the_sweep_finds(): void
    {
        [$copy, $match] = $this->copy();
        $entity = Entity::for($copy);
        $this->assertSame(['نام فنخا'], $this->inEffect($copy));
        $this->assertSame([], (new Gateway())->staleChoices());

        // a batch confirms the tie: no model event, so nothing is marked
        DB::table('source_entries')->where('id', $match->id)->update(['status' => SourceEntry::STATUS_VERIFIED]);
        $this->assertSame(0, Refresh::stale()->count());
        (new ShadowLog())->compare([$entity->fresh()]);
        $this->assertSame(0, ShadowLog::open()->count(), 'the stale choice hides the difference');

        $this->assertSame([$entity->id], (new Gateway())->staleChoices());
        $this->assertSame([$entity->id], Refresh::stale()->pluck('id')->all());
        (new Refresh())->entity($entity->fresh());
        $this->assertSame(['نام فهرست'], $this->inEffect($copy));
        $this->assertSame([], (new Gateway())->staleChoices());
    }

    public function test_the_nightly_sweep_builds_a_stale_choice_again_and_logs_its_difference(): void
    {
        [$copy, $match] = $this->copy();
        $this->artisan('statements:nightly', ['--baseline' => true])->assertSuccessful();
        $this->assertSame(0, ShadowLog::open()->count());

        DB::table('source_entries')->where('id', $match->id)->update(['status' => SourceEntry::STATUS_VERIFIED]);
        $this->artisan('statements:nightly', ['--no-fill' => true])->expectsOutputToContain('1 copy(ies) with a stale choice')->assertSuccessful();
        $this->assertSame(['نام فهرست'], $this->inEffect($copy));
        $this->assertSame([Entity::for($copy)->id], ShadowLog::unexplained()->pluck('entity_id')->all());
    }

    public function test_a_copy_built_again_by_hand_is_stamped_so_the_nightly_compare_reads_it(): void
    {
        [$copy] = $this->copy();
        $entity = Entity::for($copy);
        DB::table('entities')->where('id', $entity->id)->update(['updated_at' => now()->subDays(5)]);
        $version = $entity->fresh()->statements_version;

        (new Refresh())->entity($entity->fresh());
        $this->assertSame($version, $entity->fresh()->statements_version);
        $this->assertTrue($entity->fresh()->updated_at->gt(now()->subMinute()));
        $this->assertSame($entity->fresh()->statements_version, $entity->fresh()->projected_version);
    }

    public function test_the_cutover_lays_out_a_copy_the_shadow_log_never_saw(): void
    {
        [$copy, $match] = $this->copy();
        DB::table('source_entries')->where('id', $match->id)->update(['status' => SourceEntry::STATUS_VERIFIED]);
        $this->assertSame(0, ShadowLog::open()->count());
        config(['statements.live' => ['scribe']]);

        $this->artisan('statements:cutover --apply')->expectsOutputToContain('1 copies with a stale choice')->assertSuccessful();
        $this->assertSame('نام فهرست', $copy->fresh()->scribe_name);
    }
}
