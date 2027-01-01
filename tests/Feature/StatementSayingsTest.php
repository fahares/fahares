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
use App\Statements\Gateway;
use App\Statements\Rebuild;
use App\Statements\Registry;
use App\Statements\Sayings;
use App\Statements\Value;
use Tests\TestCase;

/**
 * Step 14.919 (backlog item 206): what the scribe row of a copy's page says of its sources and of their other sayings.
 */
class StatementSayingsTest extends TestCase
{
    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->gateway = new Gateway();
        config(['statements.live' => ['scribe']]);
    }

    private function copy(): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'sy-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'sy-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'library_id' => $library->id]);
    }

    private function entry(Manuscript $copy, string $title, bool $union = false, string $origin = SourceEntry::ORIGIN_MANUAL): SourceEntry
    {
        $kind = $union ? Source::KIND_UNION_CATALOGUE : Source::KIND_LIBRARY_CATALOGUE;
        $source = Source::create(['code' => 'sy-' . uniqid(), 'kind' => $kind, 'rank' => Source::KIND_RANKS[$kind], 'title' => $title]);

        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id,
            'origin' => $origin, 'role' => SourceEntry::ROLE_ENTRY, 'is_primary' => $union, 'volume_number' => 3, 'page_start' => 40]);
    }

    private function says(SourceEntry $entry, Value $value): Attestation
    {
        return $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', $value, entry: $entry);
    }

    private function sayings(Manuscript $copy): ?array
    {
        (new Rebuild())->of(Entity::for($copy));

        return Sayings::of($copy, 'scribe');
    }

    public function test_nothing_is_said_while_the_property_is_in_shadow(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('بکر'));
        (new Rebuild())->of(Entity::for($copy));
        config(['statements.live' => []]);

        $this->assertNull(Sayings::of($copy, 'scribe'));
    }

    public function test_a_second_hand_source_that_agrees_is_neither_written_nor_counted(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('بکر بن زید'));
        $this->says($this->entry($copy, 'فهرست کتابخانه'), Value::name('بکر بن زید'));

        $sayings = $this->sayings($copy);
        $this->assertCount(1, $sayings['sources']);
        $this->assertStringContainsString('فهرست کتابخانه', $sayings['sources'][0]['label']);
        $this->assertSame([], $sayings['others']);
        $this->assertSame(1, $sayings['independent']);
    }

    public function test_what_a_union_catalogue_alone_says_is_by_the_catalogue_it_cites(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('بکر بن زید'));
        $this->entry($copy, 'فهرست مرعشی آزمایشی', origin: SourceEntry::ORIGIN_FANKHA_CITATION);

        $sources = $this->sayings($copy)['sources'];
        $this->assertCount(1, $sources);
        $this->assertStringContainsString('فهرست مرعشی آزمایشی', $sources[0]['label']);
        $this->assertSame('فنخای آزمایشی', $sources[0]['via']);
        $this->assertTrue($sources[0]['second_hand']);
    }

    public function test_the_other_saying_of_a_source_stands_under_the_row_with_its_own_source(): void
    {
        $copy = $this->copy();
        $person = Person::create(['name' => 'بکر بن زید قمی', 'normalized_name' => 'بکر بن زید قمی', 'slug' => 'sy-' . uniqid()]);
        // the library's own catalogue names no scribe; Fankha, which cites it, names a person
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('بکر بن زید قمی', Entity::for($person)->id));
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', stance: Attestation::STANCE_ABSENT,
            entry: $this->entry($copy, 'فهرست کتابخانه', origin: SourceEntry::ORIGIN_FANKHA_CITATION));

        $sayings = $this->sayings($copy);
        $this->assertStringContainsString('فهرست کتابخانه', $sayings['sources'][0]['label']);
        $this->assertNull($sayings['sources'][0]['via']);
        $this->assertFalse($sayings['judged']);
        $this->assertCount(1, $sayings['others']);
        $other = $sayings['others'][0];
        $this->assertSame(['بکر بن زید قمی', $person->id, false], [$other['text'], $other['person'], $other['kept']]);
        // Fankha's own saying: the catalogue it cites was read and says otherwise, so it is not «به نقل»
        $this->assertStringContainsString('فنخای آزمایشی', $other['sources'][0]['label']);
        $this->assertNull($other['sources'][0]['via']);

        $html = (string) $this->blade('<x-statement.sayings :record="$copy" property="scribe" />', ['copy' => $copy]);
        $this->assertStringContainsString('اختلاف منابع', $html);
        $this->assertStringContainsString('قول دیگر:', $html);
        $this->assertStringContainsString(route('people.show', $person->id), $html);
    }

    public function test_a_decided_row_says_so_and_a_rejected_saying_is_not_shown(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('بکر'));
        $wrong = $this->says($this->entry($copy, 'فهرست کتابخانه'), Value::name('عمرو'));
        (new Rebuild())->of(Entity::for($copy));
        $this->gateway->judge(Statement::findOrFail($wrong->fresh()->statement_id), Judgement::REJECT, null);

        $sayings = $this->sayings($copy);
        $this->assertSame([], $sayings['others']);
        $this->assertStringContainsString('فنخای آزمایشی', $sayings['sources'][0]['label']);

        $kept = $this->copy();
        $one = $this->says($this->entry($kept, 'فنخای آزمایشی', union: true), Value::name('بکر'));
        $two = $this->says($this->entry($kept, 'فهرست کتابخانه'), Value::name('عمرو'));
        (new Rebuild())->of(Entity::for($kept));
        $this->gateway->judge(Statement::findOrFail($one->fresh()->statement_id), Judgement::ACCEPT, null);
        $sayings = $this->sayings($kept);
        $this->assertTrue($sayings['judged']);
        // what the decision left behind is not a saying of the page, until the reviewer keeps it as «قول دیگر»
        $this->assertSame([], $sayings['others']);
        $this->gateway->judge(Statement::findOrFail($two->fresh()->statement_id), Judgement::ALTERNATIVE, null);
        $sayings = $this->sayings($kept);
        $this->assertSame(['عمرو', true], [$sayings['others'][0]['text'], $sayings['others'][0]['kept']]);
    }

    public function test_the_one_source_the_record_was_made_from_is_not_repeated_under_the_row(): void
    {
        $copy = $this->copy();
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('بکر'));
        $this->sayings($copy);

        $this->assertSame('', trim((string) $this->blade('<x-statement.sayings :record="$copy" property="scribe" />', ['copy' => $copy])));
    }

    public function test_a_copy_whose_scribe_a_person_is_by_another_saying_is_on_his_page_and_in_his_search(): void
    {
        $copy = $this->copy();
        $person = Person::create(['name' => 'بکر بن زید قمی', 'normalized_name' => 'بکر بن زید قمی', 'slug' => 'sy-' . uniqid()]);
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('بکر بن زید قمی', Entity::for($person)->id));
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', stance: Attestation::STANCE_ABSENT, entry: $this->entry($copy, 'فهرست کتابخانه'));
        (new Rebuild())->of(Entity::for($copy));

        $this->assertSame([$copy->id], \App\Statements\OtherSayings::copiesOf($person));
        $this->assertSame([$person->id], \App\Statements\OtherSayings::scribesOf($copy->id));
        $this->assertSame([$person->id], $copy->fresh()->toSearchableArray()['other_scribe_ids']);
        $this->assertStringContainsString("other_scribe_ids = {$person->id}", (string) \App\Support\SearchFilters::fromRequest(
            \Illuminate\Http\Request::create('/', 'GET', ['type' => 'manuscripts', 'scribe_id' => $person->id]), 'manuscripts')->engine());
        $this->get(route('people.show', $person))->assertOk()->assertSee('به قولی دیگر، کاتب این نسخه‌ها')->assertSee(route('manuscripts.show', $copy), false);

        // a saying a reviewer rejected is no saying, and in shadow nothing is listed
        $named = \App\Models\Statement::query()->where('subject_entity_id', Entity::for($copy)->id)->whereNotNull('value_entity_id')->firstOrFail();
        $this->gateway->judge($named, Judgement::REJECT, null);
        (new Rebuild())->of(Entity::for($copy));
        $this->assertSame([], \App\Statements\OtherSayings::copiesOf($person));

        config(['statements.live' => []]);
        $this->assertStringNotContainsString('other_scribe_ids', (string) \App\Support\SearchFilters::fromRequest(
            \Illuminate\Http\Request::create('/', 'GET', ['type' => 'manuscripts', 'scribe_id' => $person->id]), 'manuscripts')->engine());
    }
    public function test_each_source_shows_its_own_wording_where_they_word_one_scribe_differently(): void
    {
        $copy = $this->copy();
        $person = \App\Models\Person::create(['name' => 'ابوالقاسم حسینی تفرشی', 'normalized_name' => 'ابوالقاسم حسینی تفرشی', 'slug' => 'sy-' . uniqid()]);
        $named = Entity::for($person)->id;
        $this->says($this->entry($copy, 'فهرست کتابخانه'), Value::name('ابوالقاسم حسینی تفرشی', $named));
        // a second-hand source that words the name otherwise is listed with its wording; one that agrees would not be
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('ابوالقاسم حسینی تفریشی', $named));

        $sayings = $this->sayings($copy);

        $this->assertSame([], $sayings['others']);
        $this->assertSame(['ابوالقاسم حسینی تفرشی', 'ابوالقاسم حسینی تفریشی'], array_column($sayings['sources'], 'wording'));
        $this->assertSame([false, true], array_column($sayings['sources'], 'second_hand'));
        $html = \Illuminate\Support\Facades\Blade::render('<x-statement.sayings :record="$copy" property="scribe" />', ['copy' => $copy]);
        $this->assertStringContainsString('«<span class="text-ink/80">ابوالقاسم حسینی تفریشی</span>»', $html);
        $this->assertStringNotContainsString('اختلاف منابع', $html);
    }

    public function test_a_difference_of_spacing_is_no_other_wording(): void
    {
        $copy = $this->copy();
        $person = \App\Models\Person::create(['name' => 'محمد رضا بن علی', 'normalized_name' => 'محمد رضا بن علی', 'slug' => 'sy-' . uniqid()]);
        $named = Entity::for($person)->id;
        $this->says($this->entry($copy, 'فهرست کتابخانه'), Value::name('محمد رضا بن علی', $named));
        $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('محمدرضا ابن علی', $named));

        $sayings = $this->sayings($copy);

        $this->assertCount(1, $sayings['sources']);
        $this->assertNull($sayings['sources'][0]['wording']);
    }

    public function test_the_words_of_a_source_stay_under_a_name_a_reviewer_shortened(): void
    {
        // step 14.977: the name is what names the scribe; the rest of what the catalogue wrote stays as its wording
        $copy = $this->copy();
        $long = $this->says($this->entry($copy, 'فهرست کتابخانه'), Value::name('پدر مرحوم حاج محمد رمضانی واقف هزاران جلد نسخه'));
        $short = $this->gateway->attest('scribe', Attestation::KIND_REVIEWER, 'manual', Value::name('پدر حاج محمد رمضانی'), subject: Entity::for($copy));
        (new Rebuild())->of(Entity::for($copy));
        $this->gateway->judge(Statement::findOrFail($short->fresh()->statement_id), Judgement::ACCEPT, null);

        $sayings = $this->sayings($copy);

        $this->assertTrue($sayings['judged']);
        $this->assertSame([], $sayings['others']);
        $this->assertSame(['پدر مرحوم حاج محمد رمضانی واقف هزاران جلد نسخه'], array_column($sayings['written'], 'wording'));
        $this->assertStringContainsString('فهرست کتابخانه', $sayings['written'][0]['label']);
        $html = \Illuminate\Support\Facades\Blade::render('<x-statement.sayings :record="$copy" property="scribe" />', ['copy' => $copy]);
        $this->assertStringContainsString('در مأخذ:', $html);
        $this->assertStringContainsString('«<span class="text-ink/80">پدر مرحوم حاج محمد رمضانی واقف هزاران جلد نسخه</span>»', $html);
        $this->assertStringNotContainsString('قول دیگر', $html);

        // a saying the reviewer rejected is not the source's wording of this scribe: it is not shown
        $this->gateway->judge(Statement::findOrFail($long->fresh()->statement_id), Judgement::REJECT, null);
        $this->assertSame([], $this->sayings($copy)['written']);
    }

    public function test_a_source_shows_its_wording_where_a_reviewer_wrote_the_persons_name_otherwise(): void
    {
        $copy = $this->copy();
        $person = \App\Models\Person::create(['name' => 'محمد بن درویش فتح علی نوری', 'normalized_name' => 'محمد بن درویش فتح علی نوری', 'slug' => 'sy-' . uniqid()]);
        $named = Entity::for($person)->id;
        $said = $this->says($this->entry($copy, 'فنخای آزمایشی', union: true), Value::name('فتح علی نوری', $named));
        $this->gateway->attest('scribe', Attestation::KIND_REVIEWER, 'manual', Value::name('محمد بن درویش فتح علی نوری', $named), subject: Entity::for($copy));
        (new Rebuild())->of(Entity::for($copy));
        $this->gateway->judge(Statement::findOrFail($said->fresh()->statement_id), Judgement::ACCEPT, null);

        $sayings = $this->sayings($copy);

        $this->assertSame(['فتح علی نوری'], array_column($sayings['sources'], 'wording'));
        $this->assertSame([], $sayings['written']);
    }
}
