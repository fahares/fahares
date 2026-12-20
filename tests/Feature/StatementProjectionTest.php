<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\Work;
use App\Statements\Effective;
use App\Statements\Gateway;
use App\Statements\Projector;
use App\Statements\Rebuild;
use App\Statements\Registry;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.796 (backlog item 206): which statements are in effect, and the scribe's columns computed from them and
 * compared with what the tables hold. Nothing is written to today's tables.
 */
class StatementProjectionTest extends TestCase
{
    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->gateway = new Gateway();
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'pj-' . uniqid()]);
    }

    private function copy(array $columns = []): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'pj-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'pj-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id] + $columns);
    }

    /** An entry of the library's own catalogue (`primary`: of Fankha, which the record was made from). */
    private function entry(Manuscript $copy, bool $primary = false): SourceEntry
    {
        $kind = $primary ? Source::KIND_UNION_CATALOGUE : Source::KIND_LIBRARY_CATALOGUE;
        $source = Source::create(['code' => 'pj-' . uniqid(), 'kind' => $kind, 'rank' => Source::KIND_RANKS[$kind], 'title' => 'منبع آزمایشی']);

        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
            'origin' => SourceEntry::ORIGIN_MANUAL, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => $primary]);
    }

    private function says(SourceEntry $entry, string $name, ?Person $person = null, ?int $order = null, array $more = []): Attestation
    {
        return $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name($name, $person ? Entity::for($person)->id : null),
            entry: $entry, qualifiers: $order === null ? [] : ['order' => ['value_number' => $order]], more: $more);
    }

    /** @return list<array{0: string, 1: ?string, 2: int}> the text, basis and position of the copy's statements */
    private function effect(Manuscript $copy): array
    {
        (new Rebuild())->of(Entity::for($copy));

        return Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->orderByRaw('basis IS NULL')->orderBy('position')
            ->orderBy('id')->get()->map(fn (Statement $s) => [$s->value_text ?? $s->value_key, $s->basis, $s->position])->all();
    }

    public function test_without_a_decision_the_librarys_own_catalogue_is_in_effect_whole_and_in_its_own_order(): void
    {
        $copy = $this->copy();
        $fankha = $this->entry($copy, primary: true);
        $own = $this->entry($copy);
        $this->says($fankha, 'بکر');
        $this->says($own, 'عمرو', order: 2);
        $this->says($own, 'زید', order: 1);
        $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('خالد'), subject: Entity::for($copy));

        $this->assertSame([['زید', Effective::SOURCE, 0], ['عمرو', Effective::SOURCE, 1], ['بکر', null, 0], ['خالد', null, 0]], $this->effect($copy));
    }

    public function test_fankha_is_in_effect_where_no_other_source_says_anything_of_the_property(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy, primary: true), 'بکر');
        $this->entry($copy);

        $this->assertSame([['بکر', Effective::SOURCE, 0]], $this->effect($copy));
    }

    public function test_a_catalogue_tied_by_an_unconfirmed_match_comes_after_fankha_until_the_link_is_confirmed(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy, primary: true), 'بکر');
        $matched = $this->entry($copy);
        $matched->update(['origin' => SourceEntry::ORIGIN_MATCH, 'status' => SourceEntry::STATUS_UNVERIFIED]);
        $this->says($matched, 'زید');

        $this->assertSame([['بکر', Effective::SOURCE, 0], ['زید', null, 0]], $this->effect($copy));

        $matched->update(['status' => SourceEntry::STATUS_VERIFIED]);
        $this->assertSame([['زید', Effective::SOURCE, 0], ['بکر', null, 0]], $this->effect($copy));

        // a link a reviewer rejected says nothing of this copy
        $matched->update(['status' => SourceEntry::STATUS_REJECTED]);
        $this->assertSame([['بکر', Effective::SOURCE, 0], ['زید', null, 0]], $this->effect($copy));
    }

    public function test_what_a_reviewer_accepted_is_in_effect_and_nothing_else(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy, primary: true), 'زید');
        $suggested = $this->gateway->attest('scribe', Attestation::KIND_USER, 'manual', Value::name('خالد'), subject: Entity::for($copy));
        $this->effect($copy);
        $this->gateway->judge($suggested->fresh()->statement, Judgement::ACCEPT, null);

        $this->assertSame([['خالد', Effective::JUDGED, 0], ['زید', null, 0]], $this->effect($copy));
    }

    public function test_a_rejected_saying_of_the_first_source_leaves_the_next_source_in_effect(): void
    {
        $copy = $this->copy();
        $first = $this->says($this->entry($copy), 'زید');
        $this->says($this->entry($copy, primary: true), 'بکر');
        $this->effect($copy);
        $this->gateway->judge($first->fresh()->statement, Judgement::REJECT, null);

        $this->assertSame([['بکر', Effective::SOURCE, 0], ['زید', null, 0]], $this->effect($copy));
    }

    public function test_the_scribes_columns_come_out_as_the_tables_hold_them(): void
    {
        $zayd = $this->person('زید بن علی');
        $copy = $this->copy(['scribe_id' => $zayd->id, 'scribe_name' => 'زید بن علی کاتب', 'scribe_certainty' => 'probable',
            'scribe_hedge_raw' => 'گویا']);
        $amr = $this->person('عمرو');
        // the first scribe's row is made by the record itself; the second scribe's by the parser
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'person_id' => $amr->id, 'role' => 'scribe', 'position' => 1]);
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'name' => 'بانی', 'role' => 'patron', 'position' => 0]);
        $entry = $this->entry($copy);
        $this->says($entry, 'عمرو', $amr, 2, ['raw_text' => 'زید بن علی کاتب']);
        $this->says($entry, 'زید بن علی', $zayd, 1, ['raw_text' => 'زید بن علی کاتب', 'certainty' => 'probable', 'hedge_raw' => 'گویا']);
        // with more than one scribe, one who was not recognised has a row too, under his name
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'name' => 'خالد', 'role' => 'scribe', 'position' => 2]);
        $this->says($entry, 'خالد', order: 3);
        // Fankha names the same person in its own words: the columns keep the first source's wording
        $this->says($this->entry($copy, primary: true), 'زید بن علی الکاتب', $zayd);
        $this->effect($copy);

        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
    }

    public function test_a_copy_said_to_name_no_scribe(): void
    {
        $copy = $this->copy(['is_bika' => true]);
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'record', stance: Attestation::STANCE_ABSENT,
            entry: $this->entry($copy, primary: true));
        $this->effect($copy);

        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));
    }

    public function test_a_difference_is_reported_and_nothing_is_written(): void
    {
        $copy = $this->copy(['scribe_name' => 'زید']);
        $this->says($this->entry($copy, primary: true), 'عمرو');
        $this->effect($copy);

        $differences = (new Projector())->differences(Entity::for($copy));

        $this->assertSame(['computed' => 'عمرو', 'current' => 'زید'], $differences['scribe.scribe_name']);
        // a single scribe who is not a person has no row of today's child table
        $this->assertSame(['scribe.scribe_name'], array_keys($differences));
        $this->assertSame('زید', $copy->fresh()->scribe_name);
        $this->assertSame(0, DB::table('manuscript_people')->where('manuscript_id', $copy->id)->count());
        $this->assertSame(0, Entity::for($copy)->projected_version);
    }
}
