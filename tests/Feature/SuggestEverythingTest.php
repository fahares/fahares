<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Step 14.689 (backlog item 193, docs/plans/suggest-everything.md): data the record pages showed with no way to suggest
 * a correction. For each: the button is on the page, a suggestion is stored, the approval changes the data, the page
 * shows it, and the audit log's rollback puts the earlier value back.
 */
class SuggestEverythingTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->member = User::create(['name' => 'پژوهشگر', 'email' => 'se-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        $this->member->markEmailAsVerified();
        $this->admin = User::create(['name' => 'داور', 'email' => 'se-admin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->markEmailAsVerified();
    }

    private function work(): Work
    {
        return Work::create(['primary_title' => 'اثر آزمون ' . uniqid(), 'clean_title' => 'اثر آزمون', 'slug' => 'se-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
    }

    private function copy(array $attributes = []): Manuscript
    {
        return Manuscript::create($attributes + ['work_id' => $this->work()->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'shelfmark' => '77']);
    }

    private function library(array $attributes = []): Library
    {
        return Library::create($attributes + ['name' => 'کتابخانۀ آزمون ' . uniqid(), 'city' => 'قم', 'slug' => 'se-lib-' . uniqid()]);
    }

    private function person(array $attributes = []): Person
    {
        return Person::create($attributes + ['name' => 'شخص آزمون ' . uniqid(), 'normalized_name' => 'شخص آزمون', 'slug' => 'se-p-' . uniqid()]);
    }

    private function source(array $attributes = []): Source
    {
        $source = Source::create($attributes + ['code' => 'se-cat-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرست آزمون', 'volumes_count' => 1]);
        SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1]);

        return $source;
    }

    private function suggest(Model $record, string $field, ?string $value, array $extra = [])
    {
        return $this->actingAs($this->member)->postJson('/suggestions', $extra + ['type' => SuggestionRegistry::typeKey($record::class), 'id' => $record->id,
            'kind' => 'field', 'field_name' => $field, 'suggested_value' => $value, 'rationale_citation' => 'مأخذ آزمون']);
    }

    private function approve(Model $record, array $extra = []): FieldSuggestion
    {
        $s = FieldSuggestion::where('suggestable_type', $record::class)->where('suggestable_id', $record->id)->where('status', 'pending')->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), $extra + ['applied_value' => $s->suggested_value, 'revision_category' => 'scholarly_correction'])
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $s->fresh()->status);

        return $s;
    }

    private function rollback(Model $record): void
    {
        $log = AuditLog::where('auditable_type', $record::class)->where('auditable_id', $record->id)->where('action', 'verify')->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
    }

    private function button(string $field): string
    {
        return 'data-suggest-field="' . $field . '"';
    }

    public function test_the_wording_of_a_copys_lines_is_a_field_and_a_new_count_replaces_it(): void
    {
        $copy = $this->copy(['lines' => 18, 'lines_raw' => '18 و 21 سطر']);
        $url = route('manuscripts.show', $copy);
        $this->get($url)->assertOk()->assertSee($this->button('lines_raw'), false)->assertDontSee($this->button('lines'), false);

        // the wording is corrected, and the count follows its first number
        $this->suggest($copy, 'lines_raw', '۱۹ و ۲۱ سطر')->assertOk();
        $this->assertSame('18 و 21 سطر', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($copy);
        $this->assertSame(['۱۹ و ۲۱ سطر', 19], [$copy->fresh()->lines_raw, $copy->fresh()->lines]);
        $this->get($url)->assertSee('۱۹ و ۲۱ سطر');
        $this->rollback($copy);
        $this->assertSame(['18 و 21 سطر', 18], [$copy->fresh()->lines_raw, $copy->fresh()->lines]);

        // a count alone takes the wording away, so the page shows the count that was approved
        $this->suggest($copy, 'lines', '20')->assertOk();
        $this->approve($copy);
        $this->assertSame([null, 20], [$copy->fresh()->lines_raw, $copy->fresh()->lines]);
        $this->get($url)->assertSee('۲۰ سطر')->assertSee($this->button('lines'), false)->assertDontSee($this->button('lines_raw'), false);
        $this->rollback($copy);
        $this->assertSame(['18 و 21 سطر', 18], [$copy->fresh()->lines_raw, $copy->fresh()->lines]);

        // a copy with no wording has only the count's field
        $plain = $this->copy(['lines' => 15]);
        $this->assertArrayNotHasKey('lines_raw', SuggestionRegistry::recordFields($plain));
        $this->get(route('manuscripts.show', $plain))->assertSee($this->button('lines'), false);
    }

    public function test_a_copys_other_numbers_and_the_note_of_its_date_are_fields(): void
    {
        $copy = $this->copy(['copy_date_raw' => '1050', 'copy_date_note' => 'در حیات مؤلف',
            'metadata' => ['other_shelfmarks' => [['shelfmark' => '1200', 'in' => 'fankha']]]]);
        $url = route('manuscripts.show', $copy);
        $this->get($url)->assertOk()->assertSee($this->button('other_shelfmarks'), false)->assertSee($this->button('copy_date_note'), false);

        $this->suggest($copy, 'other_shelfmarks', "1200\n1201")->assertOk();
        $this->assertSame('1200', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($copy);
        // the number that stays keeps where it was read from
        $this->assertSame([['shelfmark' => '1200', 'in' => 'fankha'], ['shelfmark' => '1201']], $copy->fresh()->metadata['other_shelfmarks']);
        $this->get($url)->assertSee('۱۲۰۱');
        $this->rollback($copy);
        $this->assertSame([['shelfmark' => '1200', 'in' => 'fankha']], $copy->fresh()->metadata['other_shelfmarks']);

        $this->suggest($copy, 'copy_date_note', 'در زمان حیات مؤلف')->assertOk();
        $this->approve($copy);
        $this->assertSame('در زمان حیات مؤلف', $copy->fresh()->copy_date_note);
        $this->get($url)->assertSee('در زمان حیات مؤلف');
        $this->rollback($copy);
        $this->assertSame('در حیات مؤلف', $copy->fresh()->copy_date_note);

        // a copy with neither has neither field, nor a button
        $plain = $this->copy();
        $this->assertSame([], array_intersect(['other_shelfmarks', 'copy_date_note'], array_keys(SuggestionRegistry::recordFields($plain))));
        $this->get(route('manuscripts.show', $plain))->assertDontSee($this->button('other_shelfmarks'), false)->assertDontSee($this->button('copy_date_note'), false);
    }

    public function test_the_library_of_a_copy_and_the_short_name_of_a_library_open_their_relation(): void
    {
        $library = $this->library(['full_name' => 'کتابخانۀ بزرگ آزمون']);
        $copy = $this->copy(['library_id' => $library->id, 'library' => $library->name, 'city' => 'قم']);
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee('data-suggest-relation="relocated"', false);
        $this->get(route('libraries.show', $library))->assertOk()->assertSee('data-suggest-relation="renamed"', false);
        $this->assertNotNull(SuggestionRegistry::relation('manuscript', 'relocated'));
        $this->assertNotNull(SuggestionRegistry::relation('library', 'renamed'));
    }

    public function test_the_place_of_a_work_and_of_a_library_in_a_source_is_a_field(): void
    {
        $source = $this->source();
        $volume = $source->volumes()->first();
        $work = $this->work();
        $library = $this->library();
        foreach ([$work, $library] as $record) {
            $entry = SourceEntry::create(['citable_type' => $record::class, 'citable_id' => $record->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'volume_number' => 1, 'page_start' => 40, 'origin' => SourceEntry::ORIGIN_MATCH, 'status' => SourceEntry::STATUS_VERIFIED]);
            $name = SuggestionRegistry::SOURCE_ENTRY_PREFIX . $entry->id;
            $this->assertSame($name, $entry->suggestionField());
            // the button the card has is a field the record's form knows
            $this->assertArrayHasKey($name, SuggestionRegistry::recordFields($record->fresh()));
            $url = route($record instanceof Work ? 'works.show' : 'libraries.show', $record);
            $this->get($url)->assertOk()->assertSee($this->button($name), false);

            $this->suggest($record, $name, 'ج 1، ص 42')->assertOk();
            $this->assertSame('ج ۱، ص ۴۰', FieldSuggestion::latest('id')->first()->current_value);
            $this->approve($record);
            $this->assertSame([42, SourceEntry::ORIGIN_MANUAL], [$entry->fresh()->page_start, $entry->fresh()->origin]);
            $this->rollback($record);
            $this->assertSame([40, SourceEntry::ORIGIN_MATCH], [$entry->fresh()->page_start, $entry->fresh()->origin]);

            // another record's entry is not this record's field
            $other = $record instanceof Work ? $this->work() : $this->library();
            $this->suggest($other, $name, 'ج 1، ص 42')->assertStatus(422);
        }
    }

    public function test_a_persons_ids_in_the_authority_files_misspelt_names_and_first_century_are_fields(): void
    {
        $person = $this->person(['century_hijri' => 10, 'authority_ids' => ['viaf' => '111', 'lc' => 'n80001', 'lc_label' => 'Heading'], 'wrong_names' => ['شخس آزمون']]);
        $url = route('people.show', $person);
        $page = $this->get($url)->assertOk();
        foreach (['authority_viaf', 'authority_wikidata', 'authority_lc', 'wrong_names', 'century_from'] as $field) {
            $page->assertSee($this->button($field), false);
        }

        $this->suggest($person, 'authority_viaf', '222')->assertOk();
        $this->assertSame('111', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($person);
        $this->assertSame(['viaf' => '222', 'lc' => 'n80001', 'lc_label' => 'Heading'], $person->fresh()->authority_ids);
        $this->get($url)->assertSee('https://viaf.org/viaf/222/', false);
        $this->rollback($person);
        $this->assertSame('111', $person->fresh()->authority_ids['viaf']);

        // an id the person had none of
        $this->suggest($person, 'authority_wikidata', 'Q42')->assertOk();
        $this->assertNull(FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($person);
        $this->assertSame('Q42', $person->fresh()->authority_ids['wikidata']);

        // emptied by the reviewer, the id goes, and the LC heading with the LC id
        $this->suggest($person, 'authority_lc', 'این شناسه از شخص دیگری است')->assertOk();
        $this->approve($person, ['applied_value' => '']);
        $this->assertSame(['viaf' => '111', 'wikidata' => 'Q42'], $person->fresh()->authority_ids);
        $this->rollback($person);
        $this->assertSame('Heading', $person->fresh()->authority_ids['lc_label']);

        $this->suggest($person, 'wrong_names', "شخس آزمون\nشخص آزمونی")->assertOk();
        $this->approve($person);
        $this->assertSame(['شخس آزمون', 'شخص آزمونی'], $person->fresh()->wrong_names);
        $this->get($url)->assertSee('«شخص آزمونی»');
        $this->rollback($person);
        $this->assertSame(['شخس آزمون'], $person->fresh()->wrong_names);

        $this->suggest($person, 'century_from', '9')->assertOk();
        $this->approve($person);
        $this->assertSame(9, $person->fresh()->century_from);
        $this->rollback($person);
        $this->assertNull($person->fresh()->century_from);

        // a person with a birth year has no such row: the first century comes from the year
        $born = $this->person(['century_hijri' => 10, 'birth_year_hijri' => 880]);
        $this->get(route('people.show', $born))->assertOk()->assertDontSee($this->button('century_from'), false);
    }

    public function test_the_other_names_of_a_library_are_a_field(): void
    {
        $library = $this->library(['aliases' => ['کتابخانۀ قدیم']]);
        $url = route('libraries.show', $library);
        $this->get($url)->assertOk()->assertSee($this->button('aliases'), false);

        $this->suggest($library, 'aliases', "کتابخانۀ قدیم\nکتابخانۀ مدرسه")->assertOk();
        $this->assertSame('کتابخانۀ قدیم', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($library);
        $this->assertSame(['کتابخانۀ قدیم', 'کتابخانۀ مدرسه'], $library->fresh()->aliases);
        $this->get($url)->assertSee('کتابخانۀ مدرسه');
        $this->rollback($library);
        $this->assertSame(['کتابخانۀ قدیم'], $library->fresh()->aliases);

        // a library with no other name still has the button, for the suggestion mode
        $this->get(route('libraries.show', $this->library()))->assertOk()->assertSee($this->button('aliases'), false);
    }

    public function test_the_label_of_a_sources_printing_and_its_short_name_are_fields(): void
    {
        $source = $this->source(['edition_label' => 'چاپ 1365', 'short_name' => 'آزمون']);
        $url = route('sources.show', $source->code);
        $this->get($url)->assertOk()->assertSee($this->button('edition_label'), false)->assertSee($this->button('short_name'), false);

        $this->suggest($source, 'edition_label', 'چاپ 1366')->assertOk();
        $this->assertSame('چاپ 1365', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($source);
        $this->assertSame('چاپ 1366', $source->fresh()->edition_label);
        $this->get($url)->assertSee('چاپ ۱۳۶۶');
        $this->rollback($source);
        $this->assertSame('چاپ 1365', $source->fresh()->edition_label);

        $this->suggest($source, 'short_name', 'فهرست آزمون کوتاه')->assertOk();
        $this->approve($source);
        $this->assertSame('فهرست آزمون کوتاه', $source->fresh()->short_name);
        $this->rollback($source);
        $this->assertSame('آزمون', $source->fresh()->short_name);
    }

    public function test_a_wrongly_recorded_person_of_a_copy_is_removed_from_its_row_and_restored(): void
    {
        $copy = $this->copy();
        $row = \App\Models\ManuscriptPerson::create(['manuscript_id' => $copy->id, 'name' => 'محمد بن علی', 'role' => 'owner', 'note' => 'مهر بیضی']);
        $kept = \App\Models\ManuscriptPerson::create(['manuscript_id' => $copy->id, 'name' => 'واقف آزمون', 'role' => 'endower']);
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee('data-remove-person-role="' . $row->id . '"', false)->assertSee('پیشنهاد حذف');

        $send = fn (Manuscript $of) => $this->actingAs($this->member)->postJson('/suggestions', ['type' => 'manuscript', 'id' => $of->id, 'kind' => 'relation',
            'field_name' => 'person_role_removed', 'role' => 'owner', 'role_name' => 'محمد بن علی', 'role_row_id' => $row->id, 'rationale_citation' => 'مأخذ آزمون']);
        $send($copy)->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->assertSame($row->id, $s->payload['row_id']);
        // the row of another copy is not kept as this copy's
        $send($this->copy())->assertOk();
        $this->assertArrayNotHasKey('row_id', FieldSuggestion::latest('id')->first()->payload);

        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('شخص مرتبطی که حذف می‌شود')->assertSee('محمد بن علی')->assertSee('اشخاص مرتبط با نسخه');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['role_row_id' => $row->id, 'revision_category' => 'scholarly_correction'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $s->fresh()->status);
        $this->assertNull(\App\Models\ManuscriptPerson::find($row->id));
        $this->assertNotNull(\App\Models\ManuscriptPerson::find($kept->id));
        $this->get(route('manuscripts.show', $copy))->assertOk()
            ->assertDontSee('data-remove-person-role="' . $row->id . '"', false)->assertSee('data-remove-person-role="' . $kept->id . '"', false);

        $this->rollback($copy);
        $back = \App\Models\ManuscriptPerson::find($row->id);
        $this->assertSame(['محمد بن علی', 'owner', 'مهر بیضی'], [$back->name, $back->role, $back->note]);
    }

    public function test_a_wrong_relation_of_two_works_is_removed_from_its_row_and_restored(): void
    {
        $work = $this->work();
        $base = $this->work();
        $other = $this->work();
        $wrong = \Illuminate\Support\Facades\DB::table('work_relations')->insertGetId(['work_id' => $work->id, 'related_work_id' => $base->id, 'type' => 'commentary', 'note' => 'یادداشت رابطه', 'created_at' => now(), 'updated_at' => now()]);
        $kept = \Illuminate\Support\Facades\DB::table('work_relations')->insertGetId(['work_id' => $work->id, 'related_work_id' => $other->id, 'type' => 'translation', 'created_at' => now(), 'updated_at' => now()]);
        $this->get(route('works.show', $work))->assertOk()->assertSee('data-remove-relation="' . $base->id . '"', false);

        $send = fn (Work $to) => $this->actingAs($this->member)->postJson('/suggestions', ['type' => 'work', 'id' => $work->id, 'kind' => 'relation',
            'field_name' => 'work_relation_removed', 'target_id' => $to->id, 'rationale_citation' => 'مأخذ آزمون']);
        // a work this one has no relation with is refused
        $send($this->work())->assertStatus(422)->assertJsonValidationErrors('target_id');
        $send($base)->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->assertSame('work_relation_removed', $s->field_name);

        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('data-remove-relation-rows', false)->assertSee('شرحی است بر')->assertSee('یادداشت رابطه');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['relation_ids' => [$wrong], 'revision_category' => 'scholarly_correction'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $s->fresh()->status);
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('work_relations')->where('id', $wrong)->exists());
        $this->assertTrue(\Illuminate\Support\Facades\DB::table('work_relations')->where('id', $kept)->exists());
        $this->get(route('works.show', $work))->assertOk()->assertDontSee('data-remove-relation="' . $base->id . '"', false)->assertSee('data-remove-relation="' . $other->id . '"', false);

        $this->rollback($work);
        $back = \Illuminate\Support\Facades\DB::table('work_relations')->find($wrong);
        $this->assertSame([$work->id, $base->id, 'commentary', 'یادداشت رابطه'], [(int) $back->work_id, (int) $back->related_work_id, $back->type, $back->note]);
    }

    public function test_a_wrong_relation_of_two_copies_is_offered_on_both_pages(): void
    {
        $copy = $this->copy();
        $source = $this->copy();
        \Illuminate\Support\Facades\DB::table('manuscript_relations')->insert(['manuscript_id' => $copy->id, 'related_manuscript_id' => $source->id, 'type' => 'copied_from', 'created_at' => now(), 'updated_at' => now()]);
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee('data-remove-relation="' . $source->id . '"', false);
        $this->get(route('manuscripts.show', $source))->assertOk()->assertSee('data-remove-relation="' . $copy->id . '"', false);

        // from the other side: no rows picked, all of them go
        $this->actingAs($this->member)->postJson('/suggestions', ['type' => 'manuscript', 'id' => $source->id, 'kind' => 'relation',
            'field_name' => 'manuscript_relation_removed', 'target_id' => $copy->id, 'rationale_citation' => 'مأخذ آزمون'])->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['revision_category' => 'scholarly_correction'])->assertSessionHasNoErrors();
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('manuscript_relations')->where('manuscript_id', $copy->id)->count());
        $this->get(route('manuscripts.show', $source))->assertOk()->assertSee('رابطه با «');
    }

    public function test_each_numbered_incipit_of_a_work_and_a_parts_is_a_field_and_the_first_keeps_the_column(): void
    {
        $work = $this->work();
        $work->update(['incipit_text' => 'آغاز 1: حمد بیحد صانعی را']);
        $first = \App\Models\TextExcerpt::create(['owner_type' => Work::class, 'owner_id' => $work->id, 'kind' => 'incipit', 'n' => 1, 'text' => 'حمد بیحد صانعی را']);
        $second = \App\Models\TextExcerpt::create(['owner_type' => Work::class, 'owner_id' => $work->id, 'kind' => 'incipit', 'n' => 2, 'text' => 'حمد له اما بعد']);
        $part = \App\Models\TextExcerpt::create(['owner_type' => Work::class, 'owner_id' => $work->id, 'kind' => 'explicit', 'is_part' => true, 'label' => 'جلد دوم', 'text' => 'تمت الجلد الثانی']);
        $page = $this->get(route('works.show', $work))->assertOk();
        foreach ([$first, $second, $part] as $row) {
            $page->assertSee($this->button('work_excerpt_' . $row->id), false);
        }
        // a row of another work is no field of this one
        $this->suggest($this->work(), 'work_excerpt_' . $first->id, 'متن')->assertStatus(422);

        $this->suggest($work, 'work_excerpt_' . $first->id, 'حمد بی‌حد صانعی را')->assertOk();
        $this->approve($work);
        $this->assertSame('حمد بی‌حد صانعی را', $first->fresh()->text);
        $this->assertSame('آغاز 1: حمد بی‌حد صانعی را', $work->fresh()->incipit_text);
        $this->get(route('works.show', $work))->assertOk()->assertSee('حمد بی‌حد صانعی را');

        $this->suggest($work, 'work_excerpt_' . $part->id, 'تم الجلد الثانی')->assertOk();
        $this->approve($work);
        $this->assertSame('تم الجلد الثانی', $part->fresh()->text);
        $this->rollback($work);
        $this->assertSame('تمت الجلد الثانی', $part->fresh()->text);

        // the first one's rollback puts back both the row and the column
        $log = AuditLog::where('auditable_type', Work::class)->where('auditable_id', $work->id)->where('action', 'verify')->oldest('id')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame('حمد بیحد صانعی را', $first->fresh()->text);
        $this->assertSame('آغاز 1: حمد بیحد صانعی را', $work->fresh()->incipit_text);
    }

    public function test_a_wrong_period_of_a_persons_life_is_corrected_or_removed_from_its_row_and_restored(): void
    {
        $person = $this->person();
        $period = \App\Models\PersonPeriod::create(['person_id' => $person->id, 'kind' => 'residence', 'place' => 'اصفهان', 'source_text' => 'مأخذ دوره']);
        $this->get(route('people.show', $person))->assertOk()->assertSee('data-period-wrong="' . $period->id . '"', false);
        // no card of its own in the window
        $this->assertNotContains('period_wrong', array_column(\App\Suggestions\ContributeChoices::cards(Person::class), 'key'));

        $send = fn (array $extra) => $this->actingAs($this->member)->postJson('/suggestions', $extra + ['type' => 'person', 'id' => $person->id, 'kind' => 'relation',
            'field_name' => 'period_wrong', 'suggested_value' => 'در شیراز ساکن بود، نه اصفهان', 'rationale_citation' => 'مأخذ آزمون']);
        // a period of another person, or none, is refused
        $other = \App\Models\PersonPeriod::create(['person_id' => $this->person()->id, 'kind' => 'residence', 'place' => 'قم']);
        $send(['role_row_id' => $other->id])->assertStatus(422)->assertJsonValidationErrors('role_row_id');
        $send(['role_row_id' => $period->id])->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->assertSame($period->id, $s->payload['row_id']);

        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('data-period-fix', false)->assertSee('حذف این دوره');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['period_form' => 's' . $s->id, 'kind' => 'residence', 'place' => 'شیراز', 'mode' => 'span', 'source_text' => 'مأخذ دوره'])
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $s->fresh()->status);
        $this->assertSame('شیراز', $period->fresh()->place);
        $this->rollback($person);
        $this->assertSame('اصفهان', $period->fresh()->place);

        // a removal, and its rollback brings the row back with its id
        $send(['role_row_id' => $period->id])->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['period_action' => 'delete'])->assertSessionHasNoErrors();
        $this->assertNull(\App\Models\PersonPeriod::find($period->id));
        $this->get(route('people.show', $person))->assertOk()->assertDontSee('data-period-wrong="' . $period->id . '"', false);
        $this->rollback($person);
        $this->assertSame('اصفهان', \App\Models\PersonPeriod::find($period->id)?->place);
    }

    public function test_whether_a_copys_note_is_the_authors_is_a_field(): void
    {
        $copy = $this->copy();
        $note = \App\Models\ManuscriptNote::create(['manuscript_id' => $copy->id, 'position' => 1, 'type' => 'ownership', 'text' => 'تملک محمد بن علی', 'by_author' => false, 'typed_by' => 'catalogue']);
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee($this->button('note_author_' . $note->id), false);

        $this->suggest($copy, 'note_author_' . $note->id, 'بله')->assertOk();
        $this->assertSame('خیر', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($copy);
        $this->assertTrue($note->fresh()->by_author);
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee('از مؤلف');

        $note->update(['by_author_hedge' => 'ظاهراً']);
        $this->suggest($copy, 'note_author_' . $note->id, 'خیر')->assertOk();
        $this->approve($copy, ['previous_standing' => 'superseded', 'public_note' => 'یادداشت به خط مالک است.']);
        $this->assertFalse($note->fresh()->by_author);
        $this->assertNull($note->fresh()->by_author_hedge);
        $this->rollback($copy);
        $this->assertTrue($note->fresh()->by_author);
        $this->assertSame('ظاهراً', $note->fresh()->by_author_hedge);
    }

    public function test_a_wrong_relation_with_a_work_outside_the_catalogues_is_removed_from_its_row_and_restored(): void
    {
        $work = $this->work();
        $row = \Illuminate\Support\Facades\DB::table('work_text_relations')->insertGetId(['work_id' => $work->id, 'side' => 'related', 'type' => 'commentary', 'text' => 'شرح الکافیة؛ قمولی', 'source' => 'suggestion', 'created_at' => now(), 'updated_at' => now()]);
        $this->get(route('works.show', $work))->assertOk()->assertSee('data-remove-text-relation="' . $row . '"', false);

        $send = fn (Work $of) => $this->actingAs($this->member)->postJson('/suggestions', ['type' => 'work', 'id' => $of->id, 'kind' => 'relation',
            'field_name' => 'work_relation_text_removed', 'role_row_id' => $row, 'rationale_citation' => 'مأخذ آزمون']);
        $send($this->work())->assertStatus(422)->assertJsonValidationErrors('role_row_id');
        $send($work)->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->assertSame($row, $s->payload['row_id']);

        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('data-remove-text-relation', false)->assertSee('شرح الکافیة؛ قمولی');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['revision_category' => 'scholarly_correction'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $s->fresh()->status);
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('work_text_relations')->where('id', $row)->exists());
        // the history of corrections names it; the relation itself is gone
        $this->get(route('works.show', $work))->assertOk()->assertDontSee('data-remove-text-relation="' . $row . '"', false)->assertSee('رابطه با «شرح الکافیة؛ قمولی» حذف شد.');

        $this->rollback($work);
        $this->assertSame('شرح الکافیة؛ قمولی', \Illuminate\Support\Facades\DB::table('work_text_relations')->where('id', $row)->value('text'));
    }

    public function test_the_city_of_a_library_is_a_field_that_its_copies_follow(): void
    {
        $library = $this->library(['city' => 'قم']);
        $copy = $this->copy(['library_id' => $library->id, 'library' => $library->name, 'city' => 'قم']);
        $this->get(route('libraries.show', $library))->assertOk()->assertSee($this->button('city'), false)->assertSee($this->button('country'), false);
        $this->suggest($library, 'city', '')->assertStatus(422);

        $this->suggest($library, 'city', 'مشهد')->assertOk();
        $this->approve($library);
        $this->assertSame('مشهد', $library->fresh()->city);
        $this->assertSame('مشهد', $copy->fresh()->city);
        $this->rollback($library);
        $this->assertSame('قم', $library->fresh()->city);
        $this->assertSame('قم', $copy->fresh()->city);
    }

    public function test_on_the_arabic_page_a_librarys_city_and_country_are_shown_and_taken_as_that_page_writes_them(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $library = $this->library(['city' => 'نجف', 'country' => 'عراق']);
        $page = $this->get('/ar/libraries/' . rawurlencode($library->getRouteKey()))->assertOk()->getContent();
        // the form starts from the word the Arabic page shows, not the stored Persian one
        $this->assertStringContainsString('النجف', $page);
        $this->assertStringContainsString('العراق', $page);
        $this->assertMatchesRegularExpression("/suggestDesk\\(JSON\\.parse\\('(.*?)'\\)\\)/s", $page);
        preg_match("/suggestDesk\\(JSON\\.parse\\('(.*?)'\\)\\)/s", $page, $m);
        $fields = json_decode(json_decode('"' . $m[1] . '"'), true)['fields'];
        // (step 14.710: the form holds the stored word and the picker shows it by the Arabic name of its list)
        $this->assertSame(['نجف', 'عراق'], [$fields['city']['prefill'], $fields['country']['prefill']]);
        $this->assertSame('النجف', $fields['city']['current']);
        $this->assertTrue($fields['city']['vocab']['single']);
        $this->library(['city' => 'کربلا', 'country' => 'عراق']);
        $cities = $this->getJson($fields['city']['vocab']['url'])->assertOk()->json();
        $this->assertContains(['name' => 'نجف', 'label' => 'النجف', 'hint' => null], $cities);
        $this->assertContains(['name' => 'کربلا', 'label' => 'كربلاء', 'hint' => null], $cities);
        $countries = $this->getJson($fields['country']['vocab']['url'])->assertOk()->json();
        $this->assertSame([['name' => 'عراق', 'label' => 'العراق', 'hint' => null]], array_values(array_filter($countries, fn ($c) => $c['name'] === 'عراق')));
        // the Persian page's list is the stored words themselves
        $this->assertContains(['name' => 'نجف', 'label' => 'نجف', 'hint' => null], $this->getJson(route('suggestions.vocab', ['list' => 'cities']))->assertOk()->json());

        // a city written in Arabic is stored as its Persian word; one the vocabulary does not know stays as written
        $this->actingAs($this->member)->postJson('/ar/suggestions', ['type' => 'library', 'id' => $library->id, 'kind' => 'field',
            'field_name' => 'city', 'suggested_value' => 'كربلاء', 'rationale_citation' => 'مأخذ آزمون'])->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->assertSame('کربلا', $s->suggested_value);
        $this->assertSame('نجف', $s->current_value);
        $this->approve($library);
        $this->assertSame('کربلا', $library->fresh()->city);
        $this->rollback($library);
        $this->assertSame('نجف', $library->fresh()->city);
    }

    public function test_the_links_of_a_library_and_a_source_are_a_field_one_to_a_line(): void
    {
        $library = $this->library(['links' => [['kind' => 'portal', 'label' => null, 'url' => 'https://lib.example.org/digital']]]);
        $this->get(route('libraries.show', $library))->assertOk()->assertSee($this->button('links'), false);
        $this->suggest($library, 'links', "https://lib.example.org/digital\nوبگاه کتابخانه: https://lib.example.org")->assertOk();
        $this->assertSame('https://lib.example.org/digital', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($library);
        $this->assertSame([
            ['kind' => 'portal', 'label' => null, 'url' => 'https://lib.example.org/digital'],
            ['kind' => 'other', 'label' => 'وبگاه کتابخانه', 'url' => 'https://lib.example.org'],
        ], $library->fresh()->links);
        $this->get(route('libraries.show', $library))->assertOk()->assertSee('https://lib.example.org"', false);
        $this->rollback($library);
        $this->assertCount(1, $library->fresh()->links);

        // a line with no address is refused by the reviewer's approval
        $source = $this->source();
        $this->get(route('sources.show', $source->code))->assertOk()->assertSee($this->button('links'), false);
        $this->suggest($source, 'links', 'وبگاه بی‌نشانی')->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['applied_value' => $s->suggested_value, 'revision_category' => 'scholarly_correction'])->assertSessionHasErrors();
        $this->assertNull($source->fresh()->links);
    }

    public function test_the_title_and_year_of_a_sources_volume_and_the_title_and_pages_of_a_part_are_fields(): void
    {
        // its volume is made as the catalogue import makes it, not by source()
        $source = Source::create(['code' => 'se-cat-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرست آزمون', 'volumes_count' => 2]);
        // a source volume shares its id with its catalog volume, which the parts point at
        $cv = \App\Models\CatalogVolume::create(['title' => 'فهرست نسخه‌های جلد دوم', 'volume_number' => 2]);
        \Illuminate\Support\Facades\DB::table('source_volumes')->updateOrInsert(['id' => $cv->id], ['source_id' => $source->id, 'volume_number' => 2, 'title' => 'فهرست نسخه‌های جلد دوم', 'publication_year' => '1390', 'created_at' => now(), 'updated_at' => now()]);
        $volume = SourceVolume::findOrFail($cv->id);
        $part = \App\Models\CatalogVolumePart::create(['catalog_volume_id' => $volume->id, 'title' => 'کتابخانۀ مدرسه', 'page_first' => 1, 'page_last' => 40, 'sort' => 1]);
        $page = $this->get(route('sources.show', $source->code))->assertOk();
        foreach (["volume_{$volume->id}_title", "volume_{$volume->id}_year", "part_{$part->id}_title", "part_{$part->id}_pages"] as $name) {
            $page->assertSee($this->button($name), false);
        }
        // a volume of another source is no field of this one
        $this->suggest($this->source(), "volume_{$volume->id}_year", '1391')->assertStatus(422);

        $this->suggest($source, "volume_{$volume->id}_year", '1391')->assertOk();
        $this->assertSame('1390', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($source);
        $this->assertSame('1391', $volume->fresh()->publication_year);
        $this->rollback($source);
        $this->assertSame('1390', $volume->fresh()->publication_year);

        $this->suggest($source, "part_{$part->id}_title", '')->assertStatus(422);
        $this->suggest($source, "part_{$part->id}_title", 'کتابخانۀ مدرسۀ فیضیه')->assertOk();
        $this->approve($source);
        $this->assertSame('کتابخانۀ مدرسۀ فیضیه', $part->fresh()->title);
        $this->get(route('sources.show', $source->code))->assertOk()->assertSee('کتابخانۀ مدرسۀ فیضیه');

        $this->suggest($source, "part_{$part->id}_pages", '۲–۴۲')->assertOk();
        $this->assertSame('۱–۴۰', FieldSuggestion::latest('id')->first()->current_value);
        $this->approve($source);
        $this->assertSame([2, 42], [$part->fresh()->page_first, $part->fresh()->page_last]);
        $this->rollback($source);
        $this->assertSame([1, 40], [$part->fresh()->page_first, $part->fresh()->page_last]);
    }

    public function test_a_sources_library_and_the_source_it_is_a_printing_of_take_a_suggestion_from_their_line(): void
    {
        $library = \App\Models\Library::create(['name' => 'کتابخانۀ نادرست آزمون', 'city' => 'قم', 'slug' => 'se-lib-' . uniqid()]);
        $right = \App\Models\Library::create(['name' => 'کتابخانۀ درست آزمون', 'city' => 'مشهد', 'slug' => 'se-lib-' . uniqid()]);
        $source = $this->source(['library_id' => $library->id]);
        $original = $this->source(['title' => 'چاپ نخست آزمون']);
        $this->get(route('sources.show', $source->code))->assertOk()
            ->assertSee('data-source-link="library_is"', false)->assertSee('data-source-link="edition_of_is"', false);
        $send = fn (string $relation, ?int $target) => $this->actingAs($this->member)->postJson('/suggestions', ['type' => 'source', 'id' => $source->id, 'kind' => 'relation',
            'field_name' => $relation, 'target_id' => $target, 'rationale_citation' => 'مأخذ آزمون']);

        $send('library_is', $right->id)->assertOk();
        $s = FieldSuggestion::latest('id')->first();
        $this->actingAs($this->admin)->get(route('admin.suggestions.show', $s))->assertOk()->assertSee('data-source-link', false)->assertSee('کتابخانۀ درست آزمون');
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), ['revision_category' => 'scholarly_correction'])->assertSessionHasNoErrors();
        $this->assertSame($right->id, $source->fresh()->library_id);
        $this->get(route('sources.show', $source->code))->assertSee('کتابخانۀ درست آزمون');
        $this->rollback($source);
        $this->assertSame($library->id, $source->fresh()->library_id);

        // a printing of itself is refused
        $send('edition_of_is', $source->id)->assertStatus(422);
        $send('edition_of_is', $original->id)->assertOk();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', FieldSuggestion::latest('id')->first()), ['revision_category' => 'scholarly_correction'])->assertSessionHasNoErrors();
        $this->assertSame($original->id, $source->fresh()->edition_of_id);
        $this->get(route('sources.show', $source->code))->assertSee('چاپ نخست آزمون');
        // the source page shows its correction history, as the other record pages do
        $this->assertStringContainsString('این منبع یکی از چاپ‌های «', json_encode(\App\Suggestions\Contributions::forRecord($source->fresh()), JSON_UNESCAPED_UNICODE));
        $this->get(route('sources.show', $source->code))->assertSee('id="correction-history"', false)
            ->assertSee('این منبع یکی از چاپ‌های', false)->assertSee('data-edit-refresh="history"', false);

        // with no source picked, the link is emptied
        $send('edition_of_is', null)->assertOk();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', FieldSuggestion::latest('id')->first()), ['revision_category' => 'scholarly_correction'])->assertSessionHasNoErrors();
        $this->assertNull($source->fresh()->edition_of_id);
    }
}
