<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Statements\Checks\AbsentAndNamed;
use App\Statements\Checks\ScribeOutsideCopyDate;
use App\Statements\Gateway;
use App\Statements\Rebuild;
use App\Statements\Registry;
use App\Statements\Value;
use Tests\TestCase;

/**
 * Step 14.821 (backlog item 206): the checks point at a copy whose sources disagree on whether a scribe is named, and
 * at a scribe who did not live when the copy was written; they change nothing, and a reviewer's decision ends them.
 */
class StatementChecksTest extends TestCase
{
    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->gateway = new Gateway();
    }

    private function copy(array $more = []): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'ck-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'ck-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);

        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id]);
        // the range is read from the wording when a copy is saved; the check reads the range
        \Illuminate\Support\Facades\DB::table('manuscripts')->where('id', $copy->id)->update($more + ['updated_at' => now()]);

        return $copy;
    }

    private function entry(Manuscript $copy): SourceEntry
    {
        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id,
            'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY]);
    }

    /** @return list<int> */
    private function found(object $check): array
    {
        return array_column(iterator_to_array($check->find(), false), 'record');
    }

    public function test_a_copy_one_source_calls_unsigned_and_another_gives_a_scribe_is_listed_until_decided(): void
    {
        $copy = $this->copy();
        $named = $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('زید بن علی'), entry: $this->entry($copy));
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', stance: Attestation::STANCE_ABSENT, entry: $this->entry($copy));
        // one source that says both is another matter (backlog item 211)
        $both = $this->copy();
        $entry = $this->entry($both);
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('عمرو'), entry: $entry);
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', stance: Attestation::STANCE_ABSENT, entry: $entry);
        (new Rebuild())->of(Entity::for($copy));
        (new Rebuild())->of(Entity::for($both));

        $this->assertSame([$copy->id], $this->found(new AbsentAndNamed()));

        $this->gateway->judge($named->fresh()->statement, Judgement::ACCEPT, null);
        (new Rebuild())->of(Entity::for($copy));

        $this->assertSame([], $this->found(new AbsentAndNamed()));
    }

    public function test_a_scribe_dead_long_before_the_copy_or_born_long_after_it_is_listed(): void
    {
        $person = fn (int $death) => Entity::for(Person::create(['name' => 'کاتب ' . uniqid(), 'normalized_name' => 'کاتب', 'slug' => 'ck-' . uniqid(),
            'death_year_hijri' => $death, 'death_from' => $death, 'death_to' => $death]));
        $says = function (Manuscript $copy, Entity $who): void {
            $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('کاتب', $who->id), entry: $this->entry($copy));
            (new Rebuild())->of(Entity::for($copy));
        };
        $late = $this->copy(['copy_date_from' => 450, 'copy_date_to' => 450]);
        $says($late, $person(40));
        $early = $this->copy(['copy_date_from' => 900, 'copy_date_to' => 900]);
        $says($early, $person(1100));
        $fine = $this->copy(['copy_date_from' => 1000, 'copy_date_to' => 1000]);
        $says($fine, $person(1040));
        $near = $this->copy(['copy_date_from' => 1003, 'copy_date_to' => 1003]);
        $says($near, $person(1000));

        $this->assertSame([$late->id, $early->id], $this->found(new ScribeOutsideCopyDate()));
    }

    public function test_the_dated_copies_of_a_scribe_further_apart_than_a_working_life_are_all_listed(): void
    {
        $person = fn () => Entity::for(Person::create(['name' => 'کاتب ' . uniqid(), 'normalized_name' => 'کاتب', 'slug' => 'ck-' . uniqid()]));
        $copies = function (Entity $who, array $years): array {
            return array_map(function (?int $year) use ($who) {
                $copy = $this->copy($year ? ['copy_date_from' => $year, 'copy_date_to' => $year] : []);
                $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('کاتب', $who->id), entry: $this->entry($copy));
                (new Rebuild())->of(Entity::for($copy));

                return $copy->id;
            }, $years);
        };
        $namesakes = $copies($person(), [735, 1008, null, 1293]);
        $copies($person(), [1200, 1265]);

        $found = iterator_to_array((new \App\Statements\Checks\ScribeCopiesFarApart())->find(), false);

        $this->assertSame([$namesakes[0], $namesakes[1], $namesakes[3]], array_column($found, 'record'));
        $this->assertStringContainsString('3 dated copies from 735 to 1293 (558 years); this one 735', $found[0]['why']);
    }

    public function test_the_command_lists_and_exports_and_writes_nothing_else(): void
    {
        $file = storage_path('app/review-list-' . uniqid() . '.tsv');
        $this->artisan('statements:review-list', ['--export' => $file])->assertSuccessful();
        $this->assertStringStartsWith("check\trecord\twhy", file_get_contents($file));
        unlink($file);
        $this->artisan('statements:review-list', ['--check' => 'none'])->assertFailed();
    }
}
