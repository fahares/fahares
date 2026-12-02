<?php

namespace Tests\Feature;

use App\Console\Commands\SplitAdabAlMashqCommand as Split;
use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * works:split-adab-al-mashq (step 14.506): the original «آداب المشق» of باباشاه and its forged recension, and the role
 * of a person a work is falsely attributed to (WorkPerson::FALSELY_ATTRIBUTED).
 */
class SplitAdabAlMashqTest extends TestCase
{
    private Work $original;

    private Work $forged;

    private Work $sharifWork;

    private Person $babaShah;

    private Person $mirEmad;

    private Person $sharif;

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => TextNormalizer::normalize($name), 'slug' => 'test-am-' . uniqid()]);
    }

    private function work(string $title, ?Person $author, array $attributes = []): Work
    {
        return Work::create($attributes + ['primary_title' => $title, 'clean_title' => $title, 'slug' => 'test-am-' . uniqid(),
            'author_id' => $author?->id, 'author_name' => $author?->name]);
    }

    private function copy(Work $work, array $copy): Manuscript
    {
        return Manuscript::create(['work_id' => $work->id, 'library' => $copy[0], 'shelfmark' => $copy[1], 'raw_text' => implode('؛ ', $copy)]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->babaShah = $this->person(Split::BABA_SHAH);
        $this->mirEmad = $this->person(Split::MIR_EMAD);
        $this->sharif = $this->person(Split::SHARIF);

        $this->original = $this->work(Split::TITLE, $this->babaShah, ['print_info' => 'به کوشش نجیب مایل هروی، مشهد، 1372']);
        $this->copy($this->original, Split::ORIGINAL_COPY);
        // suggestion 668 gave the forged recension باباشاه too
        $this->forged = $this->work(Split::TITLE, $this->babaShah, ['incipit_text' => 'بسمله. صبا بعطرآمیزی رقم مشکین']);
        $this->copy($this->forged, Split::FORGED_COPY);
        $this->copy($this->forged, Split::MOVE_COPY);
        $this->copy($this->forged, Split::SHARIF_COPY);
        $this->sharifWork = $this->work(Split::SHARIF_TITLE, $this->sharif);
        $this->copy($this->sharifWork, Split::SHARIF_COPY);
        DB::table('work_relations')->insert(['work_id' => $this->forged->id, 'related_work_id' => $this->original->id, 'type' => 'related',
            'source' => 'suggestion', 'created_at' => now(), 'updated_at' => now()]);
        Person::recountMany([$this->babaShah->id, $this->mirEmad->id, $this->sharif->id]);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->artisan('works:split-adab-al-mashq')->expectsOutputToContain('Dry run: nothing written')->assertSuccessful();

        $this->assertSame($this->babaShah->id, $this->forged->fresh()->author_id);
        $this->assertSame(0, AuditLog::count());
        $this->assertNotNull(Work::find($this->sharifWork->id));
    }

    public function test_it_parts_the_two_recensions_and_runs_again(): void
    {
        $this->artisan('works:split-adab-al-mashq --apply')->assertSuccessful();

        $forged = $this->forged->fresh();
        // the merge would have given it شریف استرآبادی as author: the author is cleared after it
        $this->assertNull($forged->author_id);
        $this->assertNull($forged->author_name);
        $this->assertSame(0, $forged->workPeople()->where('role', WorkPerson::AUTHOR)->count());
        $false = $forged->workPeople()->where('role', WorkPerson::FALSELY_ATTRIBUTED)->sole();
        $this->assertSame($this->mirEmad->id, $false->person_id);
        $this->assertSame(Split::FALSE_NOTE, $false->note);
        $this->assertSame($this->sharif->id, $forged->workPeople()->where('role', 'other')->value('person_id'));

        // a false attribution is no authorship
        $this->assertSame(0, $this->mirEmad->fresh()->works_count);
        $this->assertFalse((bool) $this->mirEmad->fresh()->is_author);
        $this->assertSame(1, $this->babaShah->fresh()->works_count);

        $this->assertSame(['recension'], DB::table('work_relations')->where('work_id', $forged->id)->pluck('type')->all());

        $original = $this->original->fresh();
        $this->assertSame(Split::ORIGINAL_INCIPIT, $original->incipit_text);
        $this->assertSame(Split::ORIGINAL_EXPLICIT, $original->explicit_text);
        $this->assertSame('به کوشش نجیب مایل هروی، مشهد، 1372؛ ' . Split::ORIGINAL_EDITION, $original->print_info);
        $this->assertSame($original->id, Manuscript::where('shelfmark', Split::MOVE_COPY[1])->value('work_id'));

        // شریف استرآبادی's «آداب مشق» is merged, its one copy folded into the same copy of the forged work
        $this->assertNull(Work::find($this->sharifWork->id));
        $this->assertSame(1, Manuscript::where('shelfmark', Split::SHARIF_COPY[1])->count());

        $logs = AuditLog::count();
        $this->artisan('works:split-adab-al-mashq --apply')->expectsOutputToContain('already 9')->assertSuccessful();
        $this->assertSame($logs, AuditLog::count());
    }

    public function test_the_relation_it_replaced_comes_back_on_a_rollback(): void
    {
        $this->artisan('works:split-adab-al-mashq --apply')->assertSuccessful();
        $log = AuditLog::where('auditable_id', $this->forged->id)->get()->first(fn ($l) => isset($l->new_values['added_record_relation']));

        $this->assertSame('related', $log->old_values['removed_record_relations']['rows'][0]['type']);
    }

    public function test_the_work_page_and_the_person_page_show_the_false_attribution(): void
    {
        $this->artisan('works:split-adab-al-mashq --apply')->assertSuccessful();

        $this->get(route('works.show', $this->forged->fresh()))->assertOk()
            ->assertSee('پدیدآور ناشناخته')
            ->assertSee('به نادرستی منسوب به', false)
            ->assertSee(Split::MIR_EMAD);
        $this->get(route('people.show', $this->mirEmad->fresh()))->assertOk()
            ->assertSee(WorkPerson::PERSON_TABS[WorkPerson::FALSELY_ATTRIBUTED]);
    }

    public function test_a_false_attribution_can_be_suggested(): void
    {
        $this->assertArrayHasKey(WorkPerson::FALSELY_ATTRIBUTED, SuggestionRegistry::personRoles(Work::class));
    }
}
