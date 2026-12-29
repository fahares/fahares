<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\User;
use App\Models\Work;
use App\Statements\Decided;
use App\Statements\Gateway;
use App\Statements\Projector;
use App\Statements\Readers\RecordFill;
use App\Statements\Refresh;
use App\Statements\Registry;
use App\Statements\Value;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.897, step 7 part 5 of the phase 2 plan (backlog item 206): with the scribe at the stage «live», what other
 * code writes in a copy's scribe columns (a new copy, a batch command, the fix of a misread word) is read as the
 * record's saying before the model writes, and a reviewer's verdict still stands above it.
 */
class StatementWritersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $admin = User::firstOrCreate(['email' => 'sw-admin@fahares.net'], ['name' => 'داور', 'password' => 'password123', 'role' => 'admin']);
        $admin->forceFill(['role' => 'admin', 'email_verified_at' => now()])->save();
        $this->actingAs($admin);
        config(['statements.live' => ['scribe']]);
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name . ' ' . uniqid(), 'normalized_name' => $name, 'slug' => 'sw-' . uniqid(), 'is_scribe' => true]);
    }

    private function copy(array $columns = [], bool $read = true): Manuscript
    {
        $work = Work::create(['primary_title' => 'اثر نویسنده ' . uniqid(), 'clean_title' => 'اثر نویسنده', 'slug' => 'sw-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create($columns + ['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
        if ($read) {
            (new RecordFill())->scribes([$copy->id]);
            (new Refresh())->entity(Entity::for($copy));
        }

        return $copy;
    }

    /** @return array{0: ?int, 1: ?string, 2: array} the scribe after a refresh, and where the columns differ from the statements */
    private function after(Manuscript $copy): array
    {
        (new Refresh())->entity(Entity::for($copy)->fresh());
        $copy = $copy->fresh();

        return [$copy->scribe_id, $copy->scribe_name, (new Projector())->differences(Entity::for($copy))];
    }

    public function test_a_new_copy_is_read_and_keeps_its_scribe(): void
    {
        $x = $this->person('کاتب');
        $copy = $this->copy(['scribe_id' => $x->id, 'scribe_name' => $x->name], read: false);

        Decided::written([$copy->id]);

        $this->assertSame(1, Attestation::query()->standing()->where('method', 'record')->count());
        $this->assertSame([$x->id, $x->name, []], $this->after($copy));
    }

    public function test_a_new_copy_the_model_was_not_told_of_keeps_its_scribe_at_its_first_refresh(): void
    {
        $x = $this->person('کاتب');
        $copy = $this->copy(['scribe_id' => $x->id, 'scribe_name' => $x->name], read: false);

        $this->assertSame([$x->id, $x->name, []], $this->after($copy));
    }

    public function test_a_batch_commands_write_is_read_as_the_records_saying(): void
    {
        $x = $this->person('کاتب');
        $copy = $this->copy(['scribe_name' => 'بی‌کا', 'is_bika' => true]);
        $this->assertSame([], $this->after($copy)[2]);

        // a command writes with the query builder and tells nobody
        DB::table('manuscripts')->where('id', $copy->id)->update(['is_bika' => false, 'scribe_id' => $x->id, 'scribe_name' => $x->name]);
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'person_id' => $x->id, 'role' => 'scribe', 'position' => 1,
            'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame([$x->id, $x->name, []], $this->after($copy));
        // and the night's reader finds nothing more to do
        $tally = (new RecordFill())->scribes([$copy->id]);
        $this->assertSame([0, 0], [$tally['added'], $tally['retracted']]);
    }

    public function test_a_reviewers_verdict_stands_above_a_batch_commands_write(): void
    {
        $x = $this->person('کاتب فهرست');
        $copy = $this->copy(['scribe_name' => 'زید']);
        $source = Source::create(['code' => 'sw-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE,
            'rank' => Source::KIND_RANKS[Source::KIND_LIBRARY_CATALOGUE], 'title' => 'فهرست کتابخانه']);
        $entry = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
            'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => false]);
        $gateway = new Gateway();
        $said = $gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name($x->name, Entity::for($x)->id), entry: $entry);
        (new Refresh())->entity(Entity::for($copy));
        $gateway->judge(Statement::query()->findOrFail($said->fresh()->statement_id), Judgement::ACCEPT, auth()->id());
        $this->assertSame($x->id, $this->after($copy)[0]);

        DB::table('manuscripts')->where('id', $copy->id)->update(['scribe_id' => null, 'scribe_name' => 'عمرو']);
        DB::table('manuscript_people')->where('manuscript_id', $copy->id)->delete();

        // the command's word is kept as what the record says, and the reviewer's choice is still in effect
        $this->assertSame($x->id, $this->after($copy)[0]);
        $this->assertSame('عمرو', Attestation::query()->standing()->where('method', 'record')->sole()->value_text);
    }

    public function test_a_reworded_name_replaces_the_old_reading_and_a_verdict_on_it_waits_for_a_reviewer(): void
    {
        $copy = $this->copy(['scribe_name' => 'محمد حسبن']);
        $old = Attestation::query()->standing()->where('method', 'record')->sole();
        $gateway = new Gateway();
        $judgement = $gateway->judge(Statement::query()->findOrFail($old->statement_id), Judgement::ACCEPT, auth()->id());
        $this->assertSame('محمد حسبن', $this->after($copy)[1]);

        // the fix of a misread word writes the column, as FankhaOcrFix::writeName does
        DB::table('manuscripts')->where('id', $copy->id)->update(['scribe_name' => 'محمد حسین']);
        Decided::written([$copy->id]);

        $this->assertSame([null, 'محمد حسین', []], $this->after($copy));
        $new = Attestation::query()->standing()->where('method', 'record')->sole();
        $this->assertSame($old->id, $new->replaces_id);
        $this->assertNotNull($old->fresh()->retracted_at);
        $judgement->refresh();
        $this->assertTrue((bool) $judgement->needs_review);
    }
}
