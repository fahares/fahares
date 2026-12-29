<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Statements\Projector;
use App\Statements\Readers\RecordFill;
use App\Statements\Readers\ScribeRecord;
use App\Statements\Rebuild;
use App\Statements\Registry;
use App\Statements\Value;
use App\Statements\ValueKey;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.803 (backlog item 206, phase 2 step 2): the attestations read from the records' columns are kept in step
 * with the columns, and a run that finds nothing new writes nothing.
 */
class StatementFillTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'sf-' . uniqid()]);
    }

    private function copy(array $columns = []): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'sf-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'sf-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id] + $columns);
        if (! SourceEntry::query()->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->where('is_primary', 1)->exists()) {
            $source = Source::create(['code' => 'sf-' . uniqid(), 'kind' => Source::KIND_UNION_CATALOGUE,
                'rank' => Source::KIND_RANKS[Source::KIND_UNION_CATALOGUE], 'title' => 'منبع آزمایشی']);
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
                'origin' => SourceEntry::ORIGIN_FANKHA, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => true]);
        }

        return $copy;
    }

    private function fill(array $ids, bool $dry = false): array
    {
        return array_diff_key((new RecordFill())->scribes($ids, $dry), ['refused' => 0, 'echoed' => 0]);
    }

    private function written(): array
    {
        return [DB::table('attestations')->count(), DB::table('attestations')->max('updated_at'), DB::table('attestation_qualifiers')->count(),
            DB::table('entities')->sum('statements_version')];
    }

    public function test_the_first_run_attests_and_the_second_writes_nothing(): void
    {
        $scribe = $this->person('محمد بن علی قمی');
        $ids = [$this->copy(['scribe_id' => $scribe->id, 'scribe_name' => 'محمد بن علی القمی', 'scribe_hedge_raw' => 'گویا', 'scribe_certainty' => 'probable'])->id,
            $this->copy(['is_bika' => true])->id, $this->copy(['scribe_name' => 'حسن بن حسین'])->id, $this->copy()->id];

        $this->assertSame(['copies' => 4, 'kept' => 0, 'added' => 3, 'retracted' => 0], $this->fill($ids));
        $before = $this->written();
        $this->assertSame(['copies' => 4, 'kept' => 3, 'added' => 0, 'retracted' => 0], $this->fill($ids));
        $this->assertSame($before, $this->written());

        foreach ($ids as $id) {
            $entity = Entity::for(Manuscript::query()->find($id));
            (new Rebuild())->of($entity);
            $this->assertSame([], (new Projector())->differences($entity));
        }
    }

    public function test_a_word_for_not_known_in_the_place_of_the_name_is_not_attested(): void
    {
        $unknown = $this->copy(['scribe_name' => 'نامعلوم']);
        $named = $this->copy(['scribe_name' => 'نامعلوم بن علی']);

        $this->assertSame(['copies' => 2, 'kept' => 0, 'added' => 1, 'retracted' => 0], $this->fill([$unknown->id, $named->id]));
        $this->assertSame('نامعلوم بن علی', Attestation::query()->sole()->value_text);
    }

    public function test_and_others_after_the_name_is_said_beside_it_and_not_part_of_the_name(): void
    {
        $scribe = $this->person('آقا بزرگ تهرانی');
        $linked = $this->copy(['scribe_id' => $scribe->id, 'scribe_name' => 'شیخ آقا بزرگ و دیگران', 'has_other_scribes' => true]);
        $bare = $this->copy(['scribe_name' => 'محمد بن محمد زمان و احتمالاً دیگران', 'has_other_scribes' => true]);
        $two = $this->copy(['scribe_name' => 'سید محمد طباطبائی و عبد المجید حسینی', 'has_other_scribes' => true]);

        $this->assertSame(['copies' => 3, 'kept' => 0, 'added' => 5, 'retracted' => 0], $this->fill([$linked->id, $bare->id, $two->id]));
        $this->assertSame(['copies' => 3, 'kept' => 5, 'added' => 0, 'retracted' => 0], $this->fill([$linked->id, $bare->id, $two->id]));

        $of = fn (Manuscript $copy) => Attestation::query()->whereIn('source_entry_id', SourceEntry::query()
            ->where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->pluck('id'))->orderBy('id')->get();
        [$name, $others] = $of($bare)->all();
        $this->assertSame(['محمد بن محمد زمان', 'محمد بن محمد زمان و احتمالاً دیگران'], [$name->value_text, $name->raw_text]);
        $this->assertSame([ValueKey::OTHERS, null, Value::OTHERS, 'احتمالاً', 'probable'],
            [$others->value_key, $others->value_text, $others->value_term, $others->hedge_raw, $others->certainty]);
        $this->assertSame(['شیخ آقا بزرگ', ValueKey::OTHERS], $of($linked)->map(fn ($a) => $a->value_text ?? $a->value_key)->all());
        // two names and no word for others: the copy has two scribes at most, and the flag on the record is wrong
        $this->assertSame(1, $of($two)->count());

        foreach ([[$linked, []], [$bare, []], [$two, ['scribe.has_other_scribes']]] as [$copy, $differing]) {
            $entity = Entity::for($copy);
            (new Rebuild())->of($entity);
            $this->assertSame($differing, array_keys((new Projector())->differences($entity)));
        }
        foreach (['حسن و غیره' => 'حسن', 'ابراهیم و کاتبان دیگر' => 'ابراهیم', 'عبدالکریم خالدی و برادرش' => 'عبدالکریم خالدی',
            'محمد الطریحی و ...' => 'محمد الطریحی', 'علی اکبر و حسین بن منصور' => null, 'و دیگران' => null,
            'جعفر بن غازی رازی با دو پسرش' => 'جعفر بن غازی رازی', 'ولد ملا ... بیدرون کوکو ...' => null,
            'مجدالدین اصفهانی (تا پایان) و بقیه از کاتبان دیگر' => 'مجدالدین اصفهانی (تا پایان)'] as $wording => $named) {
            $this->assertSame([$named ?? $wording, $named !== null], array_slice(ScribeRecord::splitOthers($wording), 0, 2), $wording);
        }
    }

    public function test_a_dry_run_counts_and_writes_nothing(): void
    {
        $id = $this->copy(['scribe_name' => 'حسن بن حسین'])->id;

        $this->assertSame(['copies' => 1, 'kept' => 0, 'added' => 1, 'retracted' => 0], $this->fill([$id], dry: true));
        $this->assertSame(0, DB::table('attestations')->count());
    }

    public function test_a_column_that_changed_retracts_the_old_reading_and_attests_the_new(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $this->fill([$copy->id]);
        $old = Attestation::query()->sole();

        $copy->update(['scribe_name' => 'حسن بن حسین تبریزی']);
        $this->assertSame(['copies' => 1, 'kept' => 0, 'added' => 1, 'retracted' => 1], $this->fill([$copy->id]));
        $this->assertNotNull($old->fresh()->retracted_at);
        $this->assertSame('حسن بن حسین تبریزی', Attestation::query()->standing()->sole()->value_text);

        // and a scribe the record no longer names at all
        $copy->update(['scribe_name' => null, 'is_bika' => true]);
        $this->assertSame(['copies' => 1, 'kept' => 0, 'added' => 1, 'retracted' => 1], $this->fill([$copy->id]));
        $this->assertSame(Attestation::STANCE_ABSENT, Attestation::query()->standing()->sole()->stance);
        $entity = Entity::for($copy);
        (new Rebuild())->of($entity);
        $this->assertSame([], (new Projector())->differences($entity));
    }

    public function test_an_attestation_of_another_method_is_left_alone(): void
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن حسین']);
        $entry = SourceEntry::query()->where('citable_id', $copy->id)->where('citable_type', Manuscript::class)->sole();
        $other = (new \App\Statements\Gateway())->attest('scribe', Attestation::KIND_SOURCE, 'rule', \App\Statements\Value::name('علی بن احمد'), entry: $entry);
        $this->fill([$copy->id]);
        $copy->update(['scribe_name' => null]);

        $this->assertSame(['copies' => 1, 'kept' => 0, 'added' => 0, 'retracted' => 1], $this->fill([$copy->id]));
        $this->assertNull($other->fresh()->retracted_at);
    }

    public function test_the_command_goes_by_id_and_says_where_to_go_on(): void
    {
        $ids = [$this->copy(['is_bika' => true])->id, $this->copy(['is_bika' => true])->id, $this->copy(['is_bika' => true])->id];

        $this->artisan('statements:fill', ['property' => 'scribe', '--from' => $ids[0], '--to' => $ids[1], '--chunk' => 1])
            ->expectsOutputToContain('2 copies: 0 kept, 2 added, 0 retracted, 0 refused. To go on from here: --from=' . ($ids[1] + 1))
            ->assertSuccessful();
        $this->artisan('statements:fill', ['property' => 'scribe', '--from' => $ids[0], '--dry-run' => true])
            ->expectsOutputToContain('[dry run] 3 copies: 2 kept, 1 added')->assertSuccessful();
        $this->assertSame(2, DB::table('attestations')->count());
        $this->artisan('statements:fill', ['property' => 'author'])->assertFailed();
    }
}
