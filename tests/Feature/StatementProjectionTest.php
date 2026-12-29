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

    public function test_a_property_at_the_stage_live_is_written_from_the_statements_when_the_entity_is_refreshed(): void
    {
        $zayd = $this->person('زید بن علی');
        $amr = $this->person('عمرو');
        $copy = $this->copy(['scribe_id' => $zayd->id, 'scribe_name' => 'زید بن علی', 'is_bika' => false]);
        DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('person_id', $zayd->id)->update(['note' => 'نیمۀ نخست']);
        // the record's own columns are read as its first entry's saying; the library's own catalogue names two
        $this->entry($copy, primary: true);
        (new \App\Statements\Readers\RecordFill())->scribes([$copy->id]);
        $entry = $this->entry($copy);
        $this->says($entry, 'زید بن علی', $zayd, 1, ['raw_text' => 'زید بن علی و عمرو']);
        $this->says($entry, 'عمرو', $amr, 2, ['raw_text' => 'زید بن علی و عمرو']);
        $entity = Entity::for($copy);

        // at the stage «shadow» a refresh writes nothing
        (new \App\Statements\Refresh())->entity($entity);
        $this->assertSame('زید بن علی', $copy->fresh()->scribe_name);
        $this->assertSame(1, DB::table('manuscript_people')->where('manuscript_id', $copy->id)->count());

        config(['statements.live' => ['scribe']]);
        (new \App\Statements\Refresh())->entity($entity);

        $this->assertSame('زید بن علی و عمرو', $copy->fresh()->scribe_name);
        $rows = DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('role', 'scribe')->orderBy('position')->get();
        $this->assertSame([$zayd->id, $amr->id], $rows->pluck('person_id')->all());
        // the row that stays keeps what the statements do not hold
        $this->assertSame('نیمۀ نخست', $rows[0]->note);
        $this->assertSame([], (new Projector())->differences($entity));
        $log = \App\Models\AuditLog::query()->where('action', 'projection')->where('auditable_id', $copy->id)->sole();
        $this->assertSame('زید بن علی', $log->old_values['scribe_name']);

        // nothing differs now: a second refresh writes nothing
        (new \App\Statements\Refresh())->entity($entity);
        $this->assertSame(1, \App\Models\AuditLog::query()->where('action', 'projection')->count());
    }

    public function test_a_live_property_takes_a_reviewers_decision_to_the_columns_at_once(): void
    {
        config(['statements.live' => ['scribe']]);
        $zayd = $this->person('زید بن علی');
        $copy = $this->copy(['scribe_name' => 'عمرو']);
        $first = $this->says($this->entry($copy, primary: true), 'عمرو');
        $second = $this->says($this->entry($copy), 'زید بن علی', $zayd);
        $entity = Entity::for($copy);
        (new \App\Statements\Refresh())->entity($entity);

        $statement = \App\Models\Statement::query()->findOrFail($second->fresh()->statement_id);
        $this->gateway->judge($statement, \App\Models\Judgement::ACCEPT, null);
        (new \App\Statements\Refresh())->entity($entity->fresh());

        $this->assertSame([$zayd->id, false], [$copy->fresh()->scribe_id, (bool) $copy->fresh()->is_bika]);
        $this->assertSame([$zayd->id], DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('role', 'scribe')->pluck('person_id')->all());
        $this->assertNotNull($first->fresh());
    }

    public function test_with_the_scribe_live_the_record_reader_does_not_read_the_models_own_columns_back(): void
    {
        $zayd = $this->person('زید بن علی');
        $copy = $this->copy(['scribe_name' => 'عمرو']);
        $this->entry($copy, primary: true);
        $fill = new \App\Statements\Readers\RecordFill();
        $this->assertSame(1, $fill->scribes([$copy->id])['added']);
        // an attestation read from the record follows its entry
        $record = Attestation::query()->standing()->where('method', 'record')->sole();
        $second = $this->says($this->entry($copy), 'زید بن علی', $zayd);
        $entity = Entity::for($copy);
        (new \App\Statements\Refresh())->entity($entity);

        config(['statements.live' => ['scribe']]);
        $this->gateway->judge(\App\Models\Statement::query()->findOrFail($second->fresh()->statement_id), \App\Models\Judgement::ACCEPT, null);
        (new \App\Statements\Refresh())->entity($entity->fresh());
        $this->assertSame($zayd->id, $copy->fresh()->scribe_id);

        // the nightly reader finds the column changed; the record's entry still said «عمرو»
        $tally = $fill->scribes([$copy->id]);
        $this->assertSame([0, 0, 1], [$tally['added'], $tally['retracted'], $tally['echoed']]);
        $this->assertNull($record->fresh()->retracted_at);
        $this->assertSame(1, Attestation::query()->standing()->where('method', 'record')->count());

        // columns written by other code differ from the statements, and are read as before
        DB::table('manuscripts')->where('id', $copy->id)->update(['scribe_id' => null, 'scribe_name' => 'بکر']);
        DB::table('manuscript_people')->where('manuscript_id', $copy->id)->delete();
        $tally = $fill->scribes([$copy->id]);
        $this->assertSame([1, 1, 0], [$tally['added'], $tally['retracted'], $tally['echoed']]);
    }

    public function test_a_bare_name_a_few_letters_from_a_linked_wording_does_not_take_its_place(): void
    {
        $person = $this->person('ابن قاسم عینانی عاملی');
        $copy = $this->copy(['scribe_id' => $person->id, 'scribe_name' => 'ابن قاسم عینانی عاملی']);
        // Fankha, which the record was made from, names the person; the library's own catalogue writes one letter otherwise
        $this->says($this->entry($copy, primary: true), 'ابن قاسم عینانی عاملی', $person, more: ['raw_text' => 'ابن قاسم عینانی عاملی']);
        $this->says($this->entry($copy), 'ابن قاسم عیناثی عاملی');

        $effect = $this->effect($copy);
        // not folded: two statements, for a reviewer to say which is right
        $this->assertCount(2, $effect);
        $this->assertSame(['ابن قاسم عینانی عاملی', Effective::SOURCE], [$effect[0][0], $effect[0][1]]);
        $this->assertNull($effect[1][1]);
        $this->assertSame([], (new Projector())->differences(Entity::for($copy)));

        // a name that is another man's stands as before: the library's own catalogue is in effect
        $other = $this->copy(['scribe_id' => $person->id, 'scribe_name' => 'ابن قاسم عینانی عاملی']);
        $this->says($this->entry($other, primary: true), 'ابن قاسم عینانی عاملی', $person);
        $this->says($this->entry($other), 'محمد باقر بن اسماعیل خاتون آبادی');
        $effect = $this->effect($other);
        $this->assertSame(['محمد باقر بن اسماعیل خاتون آبادی', Effective::SOURCE], [$effect[0][0], $effect[0][1]]);
    }
}
