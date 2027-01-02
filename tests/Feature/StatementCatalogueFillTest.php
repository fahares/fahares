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
use App\Statements\Readers\CatalogueFill;
use App\Statements\Registry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.804 (backlog item 206, phase 2 step 2): what a library's catalogue says of the scribe, read again from its
 * own line, as attestations of that entry.
 */
class StatementCatalogueFillTest extends TestCase
{
    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->source = Source::create(['code' => 'cf-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE,
            'rank' => Source::KIND_RANKS[Source::KIND_LIBRARY_CATALOGUE], 'title' => 'فهرست آزمایشی']);
    }

    private function entry(string $line, ?Person $author = null, array $more = []): SourceEntry
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'cf-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'cf-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'author_id' => $author?->id]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'library_id' => $library->id]);

        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $this->source->id,
            'origin' => SourceEntry::ORIGIN_FANKHA_CITATION, 'role' => SourceEntry::ROLE_ENTRY, 'copy_text' => $line] + $more);
    }

    private function fill(array $entries, bool $dry = false): array
    {
        return array_diff_key((new CatalogueFill())->scribes($this->source, 'masjid-azam', array_map(fn ($e) => $e->id, $entries), $dry), ['refused' => 0]);
    }

    public function test_a_name_an_absence_and_the_authors_hand_are_read_from_the_line(): void
    {
        $author = Person::create(['name' => 'مؤلف آزمایشی', 'normalized_name' => 'مؤلف آزمایشی', 'slug' => 'cf-' . uniqid()]);
        $named = $this->entry('ش 2220، 92 برگ، 14×22، نسخ (شاید) محمد بن محمدهادی بن مراد موسوی خلخالی در .1356');
        $none = $this->entry('ش 3371، 85 برگ، 13×19، نسخ، بیکا، بیتا. آخرش افتادگی دارد.');
        $own = $this->entry('ش 2482، 192 برگ، 16 × 22، نسخ مؤلف، با مهر بیضوی «صراط علی حق نمسکه» روی برگ اول.', $author);
        $silent = $this->entry('ش 12، 10 برگ، 14×22.');

        $this->assertSame(['entries' => 4, 'said' => 3, 'kept' => 0, 'added' => 3, 'retracted' => 0], $this->fill([$named, $none, $own, $silent]));

        $a = Attestation::query()->where('source_entry_id', $named->id)->sole();
        $this->assertSame(['rule', 'masjid-azam', 'محمد بن محمدهادی بن مراد موسوی خلخالی', null, 'شاید'], [$a->method, $a->reader, $a->value_text, $a->value_entity_id, $a->hedge_raw]);
        $this->assertNull($a->subject_entity_id);
        $this->assertSame(Attestation::STANCE_ABSENT, Attestation::query()->where('source_entry_id', $none->id)->sole()->stance);
        $o = Attestation::query()->where('source_entry_id', $own->id)->sole();
        $this->assertSame(Entity::for($author)->id, $o->value_entity_id);
        $this->assertSame('author', DB::table('attestation_qualifiers')->where('attestation_id', $o->id)->where('qualifier', 'named_as')->value('value_term'));
        $this->assertSame(0, Attestation::query()->where('source_entry_id', $silent->id)->count());
    }

    public function test_the_phrase_under_which_the_records_entry_names_two_scribes_names_both(): void
    {
        // step 14.989: Fankha's record split «صادق حسینی و محمد حسین حسینی» into two persons; the catalogue has the one phrase
        $entry = $this->entry('ش 2220، 92 برگ، 14×22، نسخ صادق حسینی و محمد حسین حسینی در .1356');
        $copy = Manuscript::query()->find($entry->citable_id);
        $fankha = Source::create(['code' => 'cf-' . uniqid(), 'kind' => Source::KIND_UNION_CATALOGUE,
            'rank' => Source::KIND_RANKS[Source::KIND_UNION_CATALOGUE], 'title' => 'فهرستگان آزمایشی']);
        $own = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $fankha->id,
            'origin' => SourceEntry::ORIGIN_FANKHA, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => true]);
        $first = Person::create(['name' => 'صادق حسینی', 'normalized_name' => 'صادق حسینی', 'slug' => 'cf-' . uniqid()]);
        $second = Person::create(['name' => 'محمد حسین حسینی', 'normalized_name' => 'محمد حسین حسینی', 'slug' => 'cf-' . uniqid()]);
        $gateway = new \App\Statements\Gateway();
        foreach ([[$first, 'صادق حسینی و محمد حسین حسینی'], [$second, 'محمد حسین حسینی']] as $n => [$person, $name]) {
            $gateway->attest('scribe', Attestation::KIND_SOURCE, 'record', \App\Statements\Value::name($name, Entity::for($person)->id), entry: $own,
                qualifiers: ['order' => ['value_number' => $n + 1]], more: ['raw_text' => 'صادق حسینی و محمد حسین حسینی']);
        }

        $this->assertSame(['entries' => 1, 'said' => 1, 'kept' => 0, 'added' => 2, 'retracted' => 0], $this->fill([$entry]));
        $said = Attestation::query()->where('source_entry_id', $entry->id)->orderBy('id')->get();
        $this->assertSame([Entity::for($first)->id, Entity::for($second)->id], $said->pluck('value_entity_id')->all());
        (new \App\Statements\Rebuild())->of(Entity::for($copy));
        // the catalogue stands first and its saying is taken whole: both scribes are in effect
        $this->assertSame(2, \App\Models\Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->where('basis', \App\Statements\Effective::SOURCE)->count());
        $this->assertSame(['entries' => 1, 'said' => 1, 'kept' => 2, 'added' => 0, 'retracted' => 0], $this->fill([$entry]));
    }

    public function test_a_second_run_writes_nothing_and_a_line_read_otherwise_replaces_the_reading(): void
    {
        $entry = $this->entry('ش 3371، 85 برگ، 13×19، نسخ، بیکا، بیتا.');
        $this->fill([$entry]);
        $before = [DB::table('attestations')->count(), DB::table('entities')->sum('statements_version')];

        $this->assertSame(['entries' => 1, 'said' => 1, 'kept' => 1, 'added' => 0, 'retracted' => 0], $this->fill([$entry]));
        $this->assertSame($before, [DB::table('attestations')->count(), DB::table('entities')->sum('statements_version')]);

        $entry->forceFill(['copy_text' => 'ش 3371، 85 برگ، 13×19.'])->saveQuietly();
        $this->assertSame(['entries' => 1, 'said' => 0, 'kept' => 0, 'added' => 0, 'retracted' => 1], $this->fill([$entry]));
        $this->assertSame(0, Attestation::query()->standing()->count());
    }

    public function test_a_rejected_entry_and_a_dry_run_write_nothing(): void
    {
        $rejected = $this->entry('ش 3371، 85 برگ، 13×19، نسخ، بیکا، بیتا.', null, ['origin' => SourceEntry::ORIGIN_MATCH, 'status' => SourceEntry::STATUS_REJECTED]);
        $entry = $this->entry('ش 3372، 85 برگ، 13×19، نسخ، بیکا، بیتا.');

        $this->assertSame(['entries' => 1, 'said' => 1, 'kept' => 0, 'added' => 1, 'retracted' => 0], $this->fill([$rejected, $entry], dry: true));
        $this->assertSame(0, DB::table('attestations')->count());
    }

    public function test_the_authors_hand_said_with_doubt_is_the_author_with_that_doubt(): void
    {
        $author = Person::create(['name' => 'مؤلف آزمایشی', 'normalized_name' => 'مؤلف آزمایشی', 'slug' => 'cf-' . uniqid()]);
        $entry = $this->entry('ش 2223، 92 برگ، 14×22، نسخ گویا به خط مؤلف در .1250', $author);
        $this->fill([$entry]);

        $a = Attestation::query()->where('source_entry_id', $entry->id)->sole();
        $this->assertSame([Entity::for($author)->id, 'گویا', 'probable'], [$a->value_entity_id, $a->hedge_raw, $a->certainty]);
        $this->assertSame('author', DB::table('attestation_qualifiers')->where('attestation_id', $a->id)->where('qualifier', 'named_as')->value('value_term'));
        $this->assertNotNull(CatalogueFill::role($a->raw_text));
    }

    public function test_for_whom_the_copy_was_made_is_not_part_of_the_scribes_name(): void
    {
        $entry = $this->entry('ش 2221، 92 برگ، 14×22، نسخ علی رضا قمی بدرخواست ملا محمد صادق در .1250');
        $this->fill([$entry]);

        $a = Attestation::query()->where('source_entry_id', $entry->id)->sole();
        $this->assertSame('علی رضا قمی', $a->value_text);
        $this->assertStringContainsString('بدرخواست ملا محمد صادق', $a->raw_text);
        $this->assertTrue(CatalogueFill::notAName('بدستور میرزا احمد'));
        $this->assertFalse(CatalogueFill::notAName('برایم بن علی'));
    }

    public function test_the_column_takes_the_name_as_read_and_not_the_catalogues_line(): void
    {
        $entry = $this->entry('ش 2221، 92 برگ، 14×22، نسخ ونستعلیق قربان علی بدرخواست ملا محمد صادق در .1250');
        $this->fill([$entry]);
        $entity = \App\Models\Entity::query()->where('type', \App\Models\Entity::MANUSCRIPT)->where('record_id', $entry->citable_id)->sole();
        (new \App\Statements\Rebuild())->of($entity);

        $scribe = (new \App\Statements\Projector())->differences($entity->fresh())['scribe.scribe_name'] ?? null;
        $this->assertSame('قربان علی', $scribe['computed'] ?? null);
    }

    public function test_what_the_line_went_on_to_say_after_the_name_is_cut_off(): void
    {
        foreach (['عبدالله بن محمد حسن هشترودی تبریزی در' => 'عبدالله بن محمد حسن هشترودی تبریزی', 'مرتضی حسینی برغانی که' => 'مرتضی حسینی برغانی',
            'امین الدین محمد بن سیف الله قسمت اول' => 'امین الدین محمد بن سیف الله', 'نجم الدین عراقی)' => 'نجم الدین عراقی'] as $said => $name) {
            $entry = $this->entry('ش 2221، 92 برگ، 14×22، نسخ ' . $said);
            $this->fill([$entry]);
            $this->assertSame($name, Attestation::query()->where('source_entry_id', $entry->id)->sole()->value_text, $said);
        }
    }

    public function test_what_the_reader_took_for_a_scribe_and_is_none_is_not_attested(): void
    {
        foreach (['وسیاق', 'ونستعلیق', 'رجب', 'زیبا', 'بی جلد', 'افتادگی از انجام', 'از روی خط مولف', '(از روی نسخه محمد برادرزاده مولف)', 'به امر آقا محمد مهدی القزوینی', 'به خطهای مختلف', 'شنبه', 'نام کاتب پاک شده'] as $word) {
            $this->assertTrue(CatalogueFill::notAName($word), $word);
        }
        foreach (['محمد رشید', 'احمد بن اسماعیل', 'رجبعلی بن حسن', 'محبعلی بن محمد علی متخلص به (میرزا گلشن) یا(گلش)', 'عبدالله توتونچی'] as $name) {
            $this->assertFalse(CatalogueFill::notAName($name), $name);
        }
        $this->assertSame(['author', 'author', 'author', 'translator', null],
            array_map([CatalogueFill::class, 'role'], ['بخط مولف', 'مولّف', 'به خط شاعر', 'مترجم', 'محمد مولف']));
    }
}
