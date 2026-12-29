<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use App\Services\PersonMerger;
use App\Statements\Projector;
use App\Statements\Readers\RecordFill;
use App\Statements\Refresh;
use App\Statements\Registry;
use App\Suggestions\RecordMerger;
use App\Suggestions\RecordSplitter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.890, step 7 part 4 of the phase 2 plan (backlog item 206): with the scribe at the stage «live», a merge of two people, a
 * split of a person and a merge of two copies are in the statements in the same request, so a later refresh of the
 * copy leaves the columns as the reviewer's act left them.
 */
class StatementMergeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->admin = User::firstOrCreate(['email' => 'sm-admin@fahares.net'], ['name' => 'داور', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->forceFill(['role' => 'admin', 'email_verified_at' => now()])->save();
        $this->actingAs($this->admin);
        config(['statements.live' => ['scribe']]);
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name . ' ' . uniqid(), 'normalized_name' => $name, 'slug' => 'sm-' . uniqid(), 'is_scribe' => true]);
    }

    private function copy(array $columns = [], ?Work $work = null): Manuscript
    {
        $work ??= Work::create(['primary_title' => 'اثر ادغام ' . uniqid(), 'clean_title' => 'اثر ادغام', 'slug' => 'sm-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create($columns + ['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
        (new RecordFill())->scribes([$copy->id]);
        (new Refresh())->entity(Entity::for($copy));

        return $copy;
    }

    /** The copy as a later refresh leaves it: the scribe's person and name, and whether the columns are what the statements give. */
    private function after(Manuscript $copy): array
    {
        (new Refresh())->entity(Entity::for($copy)->fresh());
        $copy = $copy->fresh();

        return [$copy->scribe_id, $copy->scribe_name, (new Projector())->differences(Entity::for($copy))];
    }

    public function test_a_merge_of_two_people_stays_after_a_refresh(): void
    {
        $from = $this->person('کاتب تکراری');
        $into = $this->person('کاتب اصلی');
        $copy = $this->copy(['scribe_id' => $from->id, 'scribe_name' => $from->name]);

        (new PersonMerger())->merge($from, $into, $this->admin->id);

        $this->assertSame([$into->id, $into->name, []], $this->after($copy));
    }

    public function test_a_split_of_a_person_stays_after_a_refresh(): void
    {
        $person = $this->person('محمد');
        $stays = $this->copy(['scribe_id' => $person->id, 'scribe_name' => 'محمد']);
        $moves = $this->copy(['scribe_id' => $person->id, 'scribe_name' => 'محمد']);

        $done = (new RecordSplitter())->splitPerson($person, ['name' => 'محمد دیگر'], ['manuscripts' => [$moves->id]]);

        $this->assertSame([$done['created_id'], 'محمد', []], $this->after($moves));
        $this->assertSame([$person->id, 'محمد', []], $this->after($stays));
    }

    public function test_a_merge_of_two_copies_stays_after_a_refresh(): void
    {
        $x = $this->person('کاتب مبدأ');
        $y = $this->person('کاتب مقصد');
        $target = $this->copy(['scribe_id' => $y->id, 'scribe_name' => $y->name]);
        $source = $this->copy(['scribe_id' => $x->id, 'scribe_name' => $x->name], $target->work);

        (new RecordMerger())->mergeManuscript($source, $target);
        $left = [$target->fresh()->scribe_id, $target->fresh()->scribe_name];

        $this->assertSame([...$left, []], $this->after($target));
    }

    public function test_the_undo_of_a_split_stays_after_a_refresh(): void
    {
        $person = $this->person('محمد');
        $copy = $this->copy(['scribe_id' => $person->id, 'scribe_name' => 'محمد']);
        $splitter = new RecordSplitter();
        $done = $splitter->splitPerson($person, ['name' => 'محمد دیگر'], ['manuscripts' => [$copy->id]]);
        $this->assertSame([$done['created_id'], 'محمد', []], $this->after($copy));

        $splitter->undo(Person::class, $person->id, $done);

        $this->assertSame([$person->id, 'محمد', []], $this->after($copy));
    }

    public function test_a_split_moves_a_copy_whose_scribe_a_reviewer_decided(): void
    {
        $old = $this->person('کاتب پیشین');
        $person = $this->person('محمد');
        $copy = $this->copy(['scribe_id' => $old->id, 'scribe_name' => $old->name]);
        // the reviewer's decision, as the panel writes and logs it
        $copy->forceFill(['scribe_id' => $person->id, 'scribe_name' => 'محمد'])->save();
        \App\Models\AuditLog::create(['user_id' => $this->admin->id, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'verify',
            'old_values' => ['scribe_id' => $old->id, 'scribe_name' => $old->name], 'new_values' => ['scribe_id' => $person->id, 'scribe_name' => 'محمد']]);
        $this->assertSame([$person->id, 'محمد', []], $this->after($copy));

        $done = (new RecordSplitter())->splitPerson($person, ['name' => 'محمد دیگر'], ['manuscripts' => [$copy->id]]);

        $this->assertSame([$done['created_id'], 'محمد', []], $this->after($copy));

        // and the night's readers leave it so
        (new RecordFill())->scribes([$copy->id]);
        $tally = (new \App\Statements\Readers\ReviewedFill())->decisions();
        $this->assertSame([0, 0, 0, []], [$tally['attested'], $tally['judged'], $tally['withdrawn'], $tally['refused']]);
        $this->assertSame([$done['created_id'], 'محمد', []], $this->after($copy));
    }

    public function test_the_undo_of_a_merge_of_two_copies_gives_both_back(): void
    {
        $x = $this->person('کاتب مبدأ');
        $y = $this->person('کاتب مقصد');
        $target = $this->copy(['scribe_id' => $y->id, 'scribe_name' => $y->name]);
        $source = $this->copy(['scribe_id' => $x->id, 'scribe_name' => $x->name], $target->work);
        $merger = new RecordMerger();

        // the merge form has no row for the scribe: the removed copy's scribes are added to the kept one's rows
        $old = $merger->mergeManuscript($source, $target);
        $merged = [$target->fresh()->scribe_id, $target->fresh()->scribe_name];
        $this->assertSame([...$merged, []], $this->after($target));
        $this->assertSame([$y->id, $x->id], DB::table('manuscript_people')->where('manuscript_id', $target->id)->where('role', 'scribe')
            ->orderBy('position')->pluck('person_id')->all());

        $back = $merger->undoManuscriptMerge($target->fresh(), ['source_id' => $source->id] + $old);
        $this->assertSame([$y->id, $y->name, []], $this->after($target));
        $this->assertSame([$x->id, $x->name, []], $this->after($back));
        $this->assertSame([$y->id], DB::table('manuscript_people')->where('manuscript_id', $target->id)->where('role', 'scribe')->pluck('person_id')->all());
    }

    public function test_the_rollback_of_a_merge_of_two_people_stays_after_a_refresh(): void
    {
        $from = $this->person('کاتب تکراری');
        $into = $this->person('کاتب اصلی');
        [$fromName, $fromId] = [$from->name, $from->id];
        $copy = $this->copy(['scribe_id' => $from->id, 'scribe_name' => $from->name]);
        $log = (new PersonMerger())->merge($from, $into, $this->admin->id);
        $this->assertSame([$into->id, $into->name, []], $this->after($copy));

        $this->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');

        $this->assertSame([$fromId, $fromName, []], $this->after($copy));
    }

    public function test_the_model_never_empties_columns_of_which_it_holds_no_saying(): void
    {
        $x = $this->person('کاتب');
        $copy = $this->copy(['scribe_id' => $x->id, 'scribe_name' => $x->name]);
        $this->assertSame([$x->id, $x->name, []], $this->after($copy));
        // what was read is lost, by whatever fault, and the columns are still as the model left them
        $entity = Entity::for($copy);
        DB::table('attestations')->update(['retracted_at' => now()]);
        DB::table('entities')->where('id', $entity->id)->increment('statements_version');

        $this->assertSame([$x->id, $x->name, []], $this->after($copy));
    }
}
