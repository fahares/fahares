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
use App\Models\User;
use App\Models\Work;
use App\Statements\Projector;
use App\Statements\Readers\RecordFill;
use App\Statements\Readers\ReviewedFill;
use App\Statements\Registry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.804 (backlog item 206, phase 2 step 2): decisions about the scribe made before the model. The record's
 * entry keeps what the record held before a reviewer changed it, and the reviewer's saying is accepted.
 */
class StatementReviewedFillTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
    }

    private function copy(array $columns = []): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'rf-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'rf-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id] + $columns);
        $this->entry($copy, true);

        return $copy;
    }

    private function entry(Manuscript $copy, bool $primary): SourceEntry
    {
        $source = Source::create(['code' => 'rf-' . uniqid(), 'kind' => Source::KIND_UNION_CATALOGUE,
            'rank' => Source::KIND_RANKS[Source::KIND_UNION_CATALOGUE], 'title' => 'منبع آزمایشی']);

        return SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->where('is_primary', $primary)->first()
            ?? SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
                'origin' => SourceEntry::ORIGIN_FANKHA, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => $primary]);
    }

    private function decided(Manuscript $copy, array $old, array $new, ?int $user): void
    {
        DB::table('audit_logs')->insert(['user_id' => $user, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'verify',
            'old_values' => json_encode($old), 'new_values' => json_encode($new), 'created_at' => '2026-11-01 10:00:00']);
    }

    private function differences(Manuscript $copy): array
    {
        return (new Projector())->differences(Entity::for($copy));
    }

    public function test_a_scribe_a_reviewer_wrote_is_his_saying_and_the_entry_keeps_what_it_said(): void
    {
        $reviewer = User::factory()->create();
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین تبریزی']);
        (new RecordFill())->scribes([$copy->id]);
        $this->decided($copy, ['scribe_name' => 'حسن بن حسین'], ['scribe_name' => 'حسن بن حسین تبریزی', 'direct_edit' => true], $reviewer->id);

        $tally = (new ReviewedFill())->decisions();
        $this->assertSame([1, 1, 1], [$tally['copies'], $tally['attested'], $tally['judged']]);

        $entry = Attestation::query()->standing()->where('method', 'record')->sole();
        $this->assertSame('حسن بن حسین', $entry->value_text);
        $manual = Attestation::query()->standing()->where('method', ReviewedFill::MANUAL)->sole();
        $this->assertSame([Attestation::KIND_REVIEWER, 'حسن بن حسین تبریزی', null], [$manual->kind, $manual->value_text, $manual->source_entry_id]);
        $judgement = Judgement::query()->sole();
        $this->assertSame([Judgement::ACCEPT, $reviewer->id, '2026-11-01 10:00:00'], [$judgement->verdict, $judgement->user_id, (string) $judgement->decided_at]);
        $this->assertSame(Statement::STATUS_ACCEPTED, Statement::query()->find($manual->statement_id)->status);
        $this->assertSame([], $this->differences($copy));

        // again: nothing is written twice
        $before = [DB::table('attestations')->count(), DB::table('judgements')->count()];
        $again = (new ReviewedFill())->decisions();
        $this->assertSame([0, 0], [$again['attested'], $again['judged']]);
        $this->assertSame($before, [DB::table('attestations')->count(), DB::table('judgements')->count()]);
        // and the fill from the columns leaves the entry's old saying alone
        $this->assertSame(0, (new RecordFill())->scribes([$copy->id])['added']);
    }

    public function test_a_scribe_a_reviewer_took_away_is_rejected(): void
    {
        $reviewer = User::factory()->create();
        $copy = $this->copy();
        // the person the record named then is gone since
        $this->decided($copy, ['scribe_id' => 99999999, 'scribe_name' => 'رضاقلی مافی'], ['scribe_id' => null, 'scribe_name' => null], $reviewer->id);

        $tally = (new ReviewedFill())->decisions();
        $this->assertSame([1, 0, 1], [$tally['copies'], $tally['attested'], $tally['judged']]);
        $this->assertSame('رضاقلی مافی', Attestation::query()->standing()->sole()->value_text);
        $this->assertSame(Judgement::REJECT, Judgement::query()->sole()->verdict);
        $this->assertSame([], $this->differences($copy));

        $before = [DB::table('attestations')->count(), DB::table('judgements')->count()];
        (new ReviewedFill())->decisions();
        $this->assertSame($before, [DB::table('attestations')->count(), DB::table('judgements')->count()]);
    }

    public function test_a_name_that_followed_its_person_is_no_decision(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $this->decided($copy, ['scribe_name' => 'حسن'], ['scribe_name' => 'حسن بن حسین', 'followed_person' => 5], null);

        $this->assertSame(0, (new ReviewedFill())->decisions()['copies']);
    }

    public function test_not_known_in_a_merged_records_column_is_no_other_opinion(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $this->entry($copy, false);
        (new RecordFill())->scribes([$copy->id]);
        $row = ['suggestable_type' => Manuscript::class, 'suggestable_id' => $copy->id, 'kind' => 'field', 'field_name' => 'scribe_name',
            'current_value' => 'حسن بن حسین', 'suggested_value' => 'علی بن احمد', 'status' => 'approved', 'standing' => 'alternative',
            'resolution' => json_encode(['applied' => false, 'origin' => 'merge', 'merged_id' => 1]), 'created_at' => now(), 'updated_at' => now()];
        $id = DB::table('field_suggestions')->insertGetId($row);
        (new ReviewedFill())->alternatives();
        $statement = Attestation::query()->where('method', ReviewedFill::MERGED)->sole()->statement_id;

        // an earlier run kept the word as another opinion: its attestation and its decision are taken back
        DB::table('field_suggestions')->where('id', $id)->update(['suggested_value' => 'نامشخص']);
        $tally = (new ReviewedFill())->alternatives();
        $this->assertSame([1, 0, 1], [$tally['suggestions'], $tally['attested'], $tally['says_nothing']]);
        $this->assertSame(0, Attestation::query()->standing()->where('method', ReviewedFill::MERGED)->count());
        $this->assertSame(Statement::STATUS_CANDIDATE, Statement::query()->find($statement)->status);
        $this->assertNull(Statement::query()->find($statement)->basis);
        $this->assertSame(1, \App\Models\Judgement::query()->whereNotNull('undoes_id')->count());

        // and a run from nothing attests nothing of it
        (new ReviewedFill())->alternatives();
        $this->assertSame(1, \App\Models\Judgement::query()->whereNotNull('undoes_id')->count());
        $this->assertSame([], $this->differences($copy));
    }

    public function test_the_kept_scribe_of_a_merged_record_names_his_person_and_one_read_before_is_said_again(): void
    {
        // step 14.984: the copy is «بی‌کا», the merged record named a person, and his row came along
        $reviewer = User::factory()->create();
        $copy = $this->copy(['is_bika' => true]);
        $this->entry($copy, false);
        $person = \App\Models\Person::create(['name' => 'حسینی کرمانی، شکرالله بن امان', 'normalized_name' => 'حسینی کرمانی، شکرالله بن امان', 'slug' => 'rf-' . uniqid()]);
        (new RecordFill())->scribes([$copy->id]);
        $id = DB::table('field_suggestions')->insertGetId(['suggestable_type' => Manuscript::class, 'suggestable_id' => $copy->id, 'kind' => 'field',
            'field_name' => 'scribe_name', 'current_value' => null, 'suggested_value' => 'شکرالله بن ... حسینی کرمانی', 'status' => 'approved',
            'standing' => 'alternative', 'resolution' => json_encode(['applied' => false, 'origin' => 'merge', 'merged_id' => 1]),
            'reviewed_by' => $reviewer->id, 'reviewed_at' => '2026-11-02 09:00:00', 'created_at' => now(), 'updated_at' => now()]);

        // read once before the row was known: a bare name
        (new ReviewedFill())->alternatives();
        $bare = Attestation::query()->where('method', ReviewedFill::MERGED)->sole();
        $this->assertNull($bare->value_entity_id);

        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'person_id' => $person->id, 'role' => 'scribe', 'position' => 1]);
        $tally = (new ReviewedFill())->alternatives();

        $this->assertSame([1, 1, 1], [$tally['named'], $tally['attested'], $tally['judged']]);
        $this->assertNotNull($bare->fresh()->retracted_at);
        $named = Attestation::query()->standing()->where('method', ReviewedFill::MERGED)->sole();
        $this->assertSame([Entity::for($person)->id, $id], [$named->value_entity_id, $named->suggestion_id]);
        $this->assertSame(Statement::STATUS_ALTERNATIVE, Statement::query()->find($named->statement_id)->status);
        $this->assertSame(0, \App\Models\Judgement::query()->where('needs_review', true)->count());
        // the copy is his by another saying, whatever becomes of the row
        config(['statements.live' => ['scribe']]);
        $this->assertContains($copy->id, \App\Statements\OtherSayings::copies());
        config(['statements.live' => []]);

        $again = (new ReviewedFill())->alternatives();
        $this->assertSame([0, 0, 0], [$again['named'], $again['attested'], $again['judged']]);
    }

    public function test_the_authors_hand_of_a_merged_record_is_a_saying_of_its_entry(): void
    {
        // step 14.985: the record that stayed says «بی‌کا», the removed one was the author's hand with no scribe's name
        $copy = $this->copy(['is_bika' => true, 'is_autograph' => true]);
        $merged = $this->entry($copy, false);
        $author = \App\Models\Person::create(['name' => 'مستوفی، محمد بن محمود', 'normalized_name' => 'مستوفی، محمد بن محمود', 'slug' => 'rf-' . uniqid()]);
        Work::query()->whereKey($copy->work_id)->update(['author_id' => $author->id]);
        (new RecordFill())->scribes([$copy->id]);
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'person_id' => $author->id, 'role' => 'scribe', 'position' => 1]);

        // the author's row alone, with no merge that brought it, is not read
        $this->assertSame(0, (new ReviewedFill())->autographs()['copies']);

        DB::table('audit_logs')->insert(['auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'merge',
            'old_values' => json_encode(['source_id' => 1, 'source_snapshot' => ['attributes' => ['scribe_id' => $author->id, 'is_autograph' => 1]]]),
            'new_values' => json_encode(['target_id' => $copy->id]), 'created_at' => now()]);
        $this->assertSame([1, 1], array_slice(array_values((new ReviewedFill())->autographs(true)), 0, 2));
        $this->assertSame(0, Attestation::query()->where('method', ReviewedFill::MERGED)->count());

        $tally = (new ReviewedFill())->autographs();
        $this->assertSame([1, 1, []], [$tally['copies'], $tally['attested'], $tally['refused']]);
        $attestation = Attestation::query()->where('method', ReviewedFill::MERGED)->sole();
        $this->assertSame([$merged->id, Entity::for($author)->id], [$attestation->source_entry_id, $attestation->value_entity_id]);
        $this->assertSame('author', DB::table('attestation_qualifiers')->where('attestation_id', $attestation->id)->where('qualifier', 'named_as')->value('value_term'));
        // nothing is decided by the reader, and the record's own reader leaves the saying alone
        $this->assertSame(0, \App\Models\Judgement::query()->count());
        $this->assertSame(0, (new RecordFill())->scribes([$copy->id])['retracted']);
        $this->assertSame(0, (new ReviewedFill())->autographs()['attested']);
    }

    public function test_the_scribe_of_a_merged_record_is_its_entrys_saying_kept_as_another_opinion(): void
    {
        $reviewer = User::factory()->create();
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $merged = $this->entry($copy, false);
        (new RecordFill())->scribes([$copy->id]);
        $id = DB::table('field_suggestions')->insertGetId(['suggestable_type' => Manuscript::class, 'suggestable_id' => $copy->id, 'kind' => 'field',
            'field_name' => 'scribe_name', 'current_value' => 'حسن بن حسین', 'suggested_value' => 'علی بن احمد', 'status' => 'approved',
            'standing' => 'alternative', 'resolution' => json_encode(['applied' => false, 'origin' => 'merge', 'merged_id' => 1]),
            'reviewed_by' => $reviewer->id, 'reviewed_at' => '2026-11-02 09:00:00', 'created_at' => now(), 'updated_at' => now()]);

        $tally = (new ReviewedFill())->alternatives();
        $this->assertSame([1, 1, 1, 0], [$tally['suggestions'], $tally['attested'], $tally['judged'], $tally['without_entry']]);
        $attestation = Attestation::query()->where('method', ReviewedFill::MERGED)->sole();
        $this->assertSame([$merged->id, 'علی بن احمد', $id], [$attestation->source_entry_id, $attestation->value_text, $attestation->suggestion_id]);
        $this->assertSame(Statement::STATUS_ALTERNATIVE, Statement::query()->find($attestation->statement_id)->status);
        // the record still shows its own scribe
        $this->assertSame([], $this->differences($copy));
        $this->assertSame(0, (new RecordFill())->scribes([$copy->id])['retracted']);

        $again = (new ReviewedFill())->alternatives();
        $this->assertSame([0, 0], [$again['attested'], $again['judged']]);
    }

    public function test_another_opinion_that_turns_out_to_be_the_records_own_scribe_is_taken_back(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $this->entry($copy, false);
        (new RecordFill())->scribes([$copy->id]);
        DB::table('field_suggestions')->insert(['suggestable_type' => Manuscript::class, 'suggestable_id' => $copy->id, 'kind' => 'field',
            'field_name' => 'scribe_name', 'current_value' => 'حسن بن حسین', 'suggested_value' => 'علی بن احمد', 'status' => 'approved',
            'standing' => 'alternative', 'resolution' => json_encode(['applied' => false, 'origin' => 'merge', 'merged_id' => 1]),
            'created_at' => now(), 'updated_at' => now()]);
        (new ReviewedFill())->alternatives();
        $merged = Attestation::query()->where('method', ReviewedFill::MERGED)->sole();

        // another source of the record comes to say the same scribe (as when the two records' persons were merged)
        $other = \App\Models\SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id,
            'source_id' => \App\Models\Source::create(['code' => 'rf-' . uniqid(), 'kind' => \App\Models\Source::KIND_LIBRARY_CATALOGUE,
                'rank' => \App\Models\Source::KIND_RANKS[\App\Models\Source::KIND_LIBRARY_CATALOGUE], 'title' => 'منبع آزمایشی'])->id,
            'origin' => \App\Models\SourceEntry::ORIGIN_MANUAL, 'role' => \App\Models\SourceEntry::ROLE_ENTRY, 'is_primary' => false]);
        (new \App\Statements\Gateway())->attest('scribe', Attestation::KIND_SOURCE, 'rule', \App\Statements\Value::name('علی بن احمد'),
            entry: $other, more: ['raw_text' => 'علی بن احمد']);
        (new \App\Statements\Rebuild())->of(\App\Models\Entity::for($copy));
        $this->assertTrue((bool) \App\Models\Judgement::query()->where('statement_id', $merged->fresh()->statement_id)->value('needs_review'));

        $tally = (new ReviewedFill())->alternatives();

        $this->assertSame([1, 1], [$tally['same_as_record'], $tally['taken_back']]);
        $this->assertSame(Statement::STATUS_CANDIDATE, Statement::query()->find($merged->fresh()->statement_id)->status);
        $this->assertSame(0, \App\Models\Judgement::query()->where('needs_review', true)->whereNotIn('id',
            \App\Models\Judgement::query()->whereNotNull('undoes_id')->select('undoes_id'))->count());
        $this->assertSame(0, (new ReviewedFill())->alternatives()['taken_back']);
    }

    public function test_a_decision_that_keeps_the_person_and_changes_the_wording_shows_the_new_wording(): void
    {
        $reviewer = User::factory()->create();
        $scribe = Person::create(['name' => 'محمد صالح جهرمی', 'normalized_name' => 'محمد صالح جهرمی', 'slug' => 'rf-' . uniqid()]);
        $copy = $this->copy(['scribe_id' => $scribe->id, 'scribe_name' => 'محمد صالح بن عباس جهرمی']);
        $this->decided($copy, ['scribe_name' => 'محمد صالح بن عباس جهرمی کاشانی'], ['scribe_name' => 'محمد صالح بن عباس جهرمی', 'direct_edit' => true], $reviewer->id);

        (new ReviewedFill())->decisions();

        // one person, one statement, two wordings: the reviewer's is the one in effect
        $this->assertSame(1, Statement::query()->count());
        $this->assertSame([], $this->differences($copy));
    }

    public function test_of_two_entries_of_one_rank_the_one_the_record_was_made_from_speaks_first(): void
    {
        $copy = $this->copy();
        // the merged record's entry is the older one
        SourceEntry::query()->where('citable_id', $copy->id)->where('citable_type', Manuscript::class)->delete();
        $merged = $this->entry($copy, false);
        $own = $this->entry($copy, true);
        $copy->update(['scribe_name' => 'حسن بن حسین']);
        (new RecordFill())->scribes([$copy->id]);
        (new \App\Statements\Gateway())->attest('scribe', Attestation::KIND_SOURCE, ReviewedFill::MERGED, \App\Statements\Value::name('علی بن احمد'), entry: $merged);
        (new \App\Statements\Rebuild())->of(Entity::for($copy));

        $this->assertLessThan($own->id, $merged->id);
        $this->assertSame($own->id, Attestation::query()->where('method', 'record')->sole()->source_entry_id);
        $this->assertSame([], $this->differences($copy));
    }
}
