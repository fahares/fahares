<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\Work;
use App\Statements\Gateway;
use App\Statements\Projector;
use App\Statements\Readers\ScribeRecord;
use App\Statements\Rebuild;
use App\Statements\Registry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.802 (backlog item 206, phase 2 step 1): what a copy's columns say of its scribe, read as drafts of
 * attestations; and that those drafts, written and built, give back the columns they were read from.
 */
class ScribeRecordReaderTest extends TestCase
{
    private ScribeRecord $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->reader = new ScribeRecord();
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'sr-' . uniqid()]);
    }

    private function copy(array $columns = [], ?Person $author = null): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'sr-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'sr-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'author_id' => $author?->id]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id] + $columns);
        // the record is made from one entry, as every copy of Fankha is
        if (! SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->where('is_primary', 1)->exists()) {
            $source = Source::create(['code' => 'sr-' . uniqid(), 'kind' => Source::KIND_UNION_CATALOGUE,
                'rank' => Source::KIND_RANKS[Source::KIND_UNION_CATALOGUE], 'title' => 'منبع آزمایشی']);
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
                'origin' => SourceEntry::ORIGIN_FANKHA, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => true]);
        }

        return $copy;
    }

    private function row(Manuscript $copy, ?Person $person, ?string $name, int $position, array $more = []): void
    {
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'person_id' => $person?->id, 'name' => $name,
            'role' => ManuscriptPerson::SCRIBE, 'position' => $position, 'created_at' => now(), 'updated_at' => now()] + $more);
    }

    /** The drafts written through the gateway and built: what the projector then finds different from the columns. */
    private function roundTrip(Manuscript $copy): array
    {
        $read = $this->reader->of($copy->id);
        foreach ($read['drafts'] as $draft) {
            (new Gateway())->attest(...$this->reader->arguments($draft, $read, $copy->id));
        }
        (new Rebuild())->of(Entity::for($copy));

        return (new Projector())->differences(Entity::for($copy));
    }

    public function test_a_copy_that_says_nothing_of_its_scribe_gives_no_draft(): void
    {
        $read = $this->reader->of($this->copy()->id);

        $this->assertSame([], $read['drafts']);
        $this->assertSame([], $read['flags']);
        $this->assertNotNull($read['entry_id']);
    }

    public function test_no_scribe_named_is_a_saying_of_its_own(): void
    {
        $copy = $this->copy(['is_bika' => true]);
        $read = $this->reader->of($copy->id);

        $this->assertSame([Attestation::STANCE_ABSENT], array_column($read['drafts'], 'stance'));
        $this->assertSame([], $this->roundTrip($copy));
    }

    public function test_a_scribe_who_is_a_person_keeps_the_sources_wording_and_its_doubt(): void
    {
        $scribe = $this->person('محمد بن علی قمی');
        $copy = $this->copy(['scribe_id' => $scribe->id, 'scribe_name' => 'محمد بن علی القمی', 'scribe_certainty' => 'probable',
            'scribe_hedge_raw' => 'گویا']);
        $read = $this->reader->of($copy->id);

        $this->assertCount(1, $read['drafts']);
        $this->assertSame(['محمد بن علی القمی', $scribe->id, 1, 'محمد بن علی القمی', 'probable', 'گویا'],
            array_values(array_intersect_key($read['drafts'][0], array_flip(['name', 'person_id', 'order', 'raw_text', 'certainty', 'hedge_raw']))));
        $this->assertSame([], $read['flags']);
        $this->assertSame([], $this->roundTrip($copy));
    }

    public function test_a_bare_name_is_a_draft_with_no_person(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین تبریزی']);
        $read = $this->reader->of($copy->id);

        $this->assertSame([['حسن بن حسین تبریزی', null, null]], array_map(fn ($d) => [$d['name'], $d['person_id'], $d['order']], $read['drafts']));
        $this->assertSame([], $read['flags']);
        $this->assertSame([], $this->roundTrip($copy));
    }

    public function test_several_scribes_are_one_draft_each_in_their_order_with_the_whole_wording(): void
    {
        $one = $this->person('احمد بن حسن');
        $copy = $this->copy(['scribe_id' => $one->id, 'scribe_name' => 'احمد بن حسن و علی بن محمد']);
        DB::table('manuscript_people')->where('manuscript_id', $copy->id)->update(['name' => null]);
        $this->row($copy, null, 'علی بن محمد', 2);
        $read = $this->reader->of($copy->id);

        $this->assertSame([[1, $one->id], [2, null]], array_map(fn ($d) => [$d['order'], $d['person_id']], $read['drafts']));
        $this->assertSame('علی بن محمد', $read['drafts'][1]['name']);
        $this->assertSame(['احمد بن حسن و علی بن محمد', 'احمد بن حسن و علی بن محمد'], array_column($read['drafts'], 'raw_text'));
        $this->assertSame([], $read['flags']);
        $this->assertSame([], $this->roundTrip($copy));
    }

    public function test_the_scribe_named_as_the_author_is_kept_as_the_person_and_marked(): void
    {
        $author = $this->person('بهاءالدین محمد عاملی');
        $copy = $this->copy(['scribe_id' => $author->id, 'is_autograph' => true], $author);
        $read = $this->reader->of($copy->id);

        $this->assertSame([[$author->id, 'author']], array_map(fn ($d) => [$d['person_id'], $d['named_as']], $read['drafts']));
        $this->assertSame([], $read['flags']);
        $this->assertSame([], $this->roundTrip($copy));
        // the word the source used is on the attestation and is no part of what is claimed
        $statement = Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->sole();
        $this->assertSame('e:' . Entity::for($author)->id, $statement->value_key);
        $this->assertSame('author', DB::table('attestation_qualifiers')->where('qualifier', 'named_as')->value('value_term'));
        $this->assertSame(0, DB::table('statement_qualifiers')->where('statement_id', $statement->id)->count());
    }

    public function test_an_authors_own_hand_with_another_scribe_or_none_is_reported(): void
    {
        $author = $this->person('مؤلف آزمایشی');
        $other = $this->person('کاتب دیگر');

        $this->assertSame([ScribeRecord::AUTOGRAPH_OTHER_SCRIBE],
            $this->reader->of($this->copy(['scribe_id' => $other->id, 'is_autograph' => true], $author)->id)['flags']);
        $this->assertSame([ScribeRecord::AUTOGRAPH_NO_SCRIBE], $this->reader->of($this->copy(['is_autograph' => true])->id)['flags']);
    }

    public function test_what_does_not_fit_is_reported_and_still_read(): void
    {
        $scribe = $this->person('کاتب آزمایشی');
        $both = $this->reader->of($this->copy(['is_bika' => true, 'scribe_id' => $scribe->id])->id);
        $this->assertContains(ScribeRecord::BIKA_AND_SCRIBE, $both['flags']);
        $this->assertCount(2, $both['drafts']);

        $flag = fn (string $name) => $this->reader->of($this->copy(['scribe_name' => $name])->id)['flags'];
        $this->assertSame([ScribeRecord::ROLE_WORD], $flag('به خط مؤلف'));
        $this->assertSame([ScribeRecord::ROLE_WORD], $flag('مترجم'));
        $this->assertSame([ScribeRecord::KIN_OF_ROLE], $flag('فرزند مؤلف'));
        $this->assertSame([ScribeRecord::NOT_A_NAME], $flag('نامشخص'));
        $this->assertSame([ScribeRecord::MAYBE_SEVERAL], $flag('محمد بن علی و حسن بن حسین'));
        $this->assertSame([], $flag('محمد بن علی معروف به ملا و شیخ'));

        $shared = $this->copy();
        $this->row($shared, null, 'الف بن ب', 0);
        $this->row($shared, null, 'ج بن د', 0);
        $this->assertContains(ScribeRecord::SHARED_POSITION, $this->reader->of($shared->id)['flags']);
    }

    public function test_a_copy_made_from_a_librarys_catalogue_speaks_through_that_entry(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن علی']);
        SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)
            ->update(['is_primary' => false, 'origin' => SourceEntry::ORIGIN_CATALOGUE]);
        $entry = SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->sole();

        $this->assertSame($entry->id, $this->reader->of($copy->id)['entry_id']);
        $this->assertSame([], $this->roundTrip($copy));
        $this->assertSame($entry->id, Attestation::query()->sole()->source_entry_id);
    }

    public function test_many_copies_are_read_in_a_fixed_number_of_queries(): void
    {
        $ids = [$this->copy(['is_bika' => true])->id, $this->copy(['scribe_name' => 'حسن'])->id, $this->copy()->id];
        DB::enableQueryLog();
        $read = $this->reader->many($ids);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($ids, array_keys($read));
        $this->assertSame(5, $queries);
    }

    public function test_rows_a_merged_record_brought_to_a_copy_with_no_scribe_are_not_its_own_saying(): void
    {
        $copy = $this->copy(['is_bika' => true]);
        $this->row($copy, $this->person('کاتبِ رکورد ادغام‌شده'), null, 1);
        $read = $this->reader->of($copy->id);

        $this->assertSame([Attestation::STANCE_ABSENT], array_column($read['drafts'], 'stance'));
        $this->assertSame([ScribeRecord::MERGED_ROWS], $read['flags']);
    }
}
