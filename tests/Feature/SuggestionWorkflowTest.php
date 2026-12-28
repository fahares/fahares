<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Suggestions\SuggestionRegistry;
use App\Models\EntityRedirect;
use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\ScholarlyAnnotation;
use App\Models\User;
use App\Models\Work;
use App\Support\HijriYear;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SuggestionWorkflowTest extends TestCase
{
    protected User $admin;
    protected array $works = [];
    protected array $peopleIds = [];
    protected array $libraryIds = [];
    protected array $removedManuscripts = [];
    protected string $tag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tag = 'آزمونک' . random_int(10000, 99999);
        $this->admin = User::firstOrCreate(
            ['email' => 'test-admin@fahares.net'],
            ['name' => 'Admin Tester', 'password' => 'password123', 'role' => 'admin']
        );
        // Verified, so the name asked for beside a suggestion is published at once (HeldCredit)
        $this->admin->forceFill(['role' => 'admin', 'email_verified_at' => $this->admin->email_verified_at ?? now()])->save();
    }

    protected function tearDown(): void
    {
        $workIds = array_map(fn ($w) => $w->id, $this->works);
        $msIds = Manuscript::whereIn('work_id', $workIds)->pluck('id');
        $this->peopleIds = array_merge($this->peopleIds, Person::where('name', 'like', "%{$this->tag}%")->pluck('id')->all());
        // Manuscripts removed by a merge are already gone; their redirects still need cleaning
        $msIds = $msIds->merge($this->removedManuscripts);

        $targets = [Manuscript::class => $msIds->all(), Work::class => $workIds, Person::class => $this->peopleIds, Library::class => $this->libraryIds];
        foreach ($targets as $class => $ids) {
            $suggestionIds = FieldSuggestion::where('suggestable_type', $class)->whereIn('suggestable_id', $ids)->pluck('id');
            ScholarlyAnnotation::whereIn('suggestion_id', $suggestionIds)->delete();
            AuditLog::where('auditable_type', FieldSuggestion::class)->whereIn('auditable_id', $suggestionIds)->delete();
            FieldSuggestion::whereIn('id', $suggestionIds)->delete();
            AuditLog::where('auditable_type', $class)->whereIn('auditable_id', $ids)->delete();
        }
        Library::whereIn('id', $this->libraryIds)->delete();
        foreach (['manuscripts' => $msIds->all(), 'works' => $workIds, 'people' => $this->peopleIds] as $entity => $ids) {
            EntityRedirect::where('entity_type', $entity)->where(fn ($q) => $q->whereIn('source_id', $ids)->orWhereIn('target_id', $ids))->delete();
        }
        Work::whereIn('id', $workIds)->delete();
        Person::whereIn('id', $this->peopleIds)->delete();

        parent::tearDown();
    }

    protected function person(string $name): Person
    {
        $p = Person::create(['name' => "{$name} {$this->tag}", 'normalized_name' => $name, 'slug' => 'test-suggest-' . uniqid(), 'is_scribe' => true]);
        $this->peopleIds[] = $p->id;

        return $p;
    }

    protected function manuscript(array $attributes = []): Manuscript
    {
        $work = $this->works[] = Work::create([
            'primary_title' => 'اثر آزمایشی پیشنهاد ' . uniqid(),
            'clean_title' => 'اثر آزمایشی پیشنهاد',
            'slug' => 'test-suggest-work-' . uniqid(),
            'volume_number' => 1,
            'page_start' => 1,
        ]);

        return Manuscript::create($attributes + [
            'work_id' => $work->id,
            'sequence_number' => 1,
            'volume_number' => 1,
            'page_start' => 1,
        ]);
    }

    protected function work(array $attributes = []): Work
    {
        return $this->works[] = Work::create($attributes + [
            'primary_title' => 'اثر آزمایشی پیشنهاد ' . uniqid(),
            'clean_title' => 'اثر آزمایشی پیشنهاد',
            'slug' => 'test-suggest-work-' . uniqid(),
            'volume_number' => 1,
            'page_start' => 1,
        ]);
    }

    protected function suggest($record, array $data)
    {
        $type = \App\Suggestions\SuggestionRegistry::typeKey($record::class);

        return $this->suggestJson($data + ['type' => $type, 'id' => $record->id, 'kind' => 'field']);
    }

    protected function pendingFor($record): FieldSuggestion
    {
        return FieldSuggestion::where('suggestable_type', $record::class)->where('suggestable_id', $record->id)->where('status', 'pending')->latest('id')->firstOrFail();
    }

    protected function approve(FieldSuggestion $s, array $data = [])
    {
        return $this->actingAs($this->admin)->post("/admin/suggestions/{$s->id}/approve", $data + [
            'applied_value' => $s->suggested_value,
            'revision_category' => 'scholarly_correction',
        ]);
    }

    public function test_hijri_year_parser()
    {
        $cases = [
            'یک‌شنبه ۲۳ ربیع الاول ۱۲۳۶ق' => 1236,
            '1095 هـ.ق' => 1095,
            '1034 تا 1052 ق' => 1034,
            'قرن 13' => null,
            'سدۀ ۱۳' => null,
            // a solar or Gregorian year gives the first Hijri year it spans (step 14.181)
            '1820م' => 1235,
            '۱۳۵۰ش' => 1391,
            '1350ش / 1390ق' => 1390,
            '27 جمادی الثانی 127=1207ق' => 1207,
            'تا برگ 162 از قرن 11 و بقیه ترمیمی سال 1277' => 1277,
        ];
        foreach ($cases as $raw => $year) {
            $this->assertSame($year, HijriYear::parse($raw), $raw);
        }
    }

    public function test_saving_date_text_keeps_year_in_step()
    {
        $m = $this->manuscript(['copy_date_raw' => 'رجب ۹۸۰ق']);
        $this->assertSame(980, $m->fresh()->copy_date_hijri_year);

        $m->update(['copy_date_raw' => 'قرن ۱۱']);
        $this->assertNull($m->fresh()->copy_date_hijri_year);

        // An explicit year set alongside the text wins
        $m->update(['copy_date_raw' => 'بی‌تاریخ، حدود ۱۱۰۰', 'copy_date_hijri_year' => 1105]);
        $this->assertSame(1105, $m->fresh()->copy_date_hijri_year);
    }

    public function test_field_suggestion_is_validated_against_the_registry()
    {
        $m = $this->manuscript(['dimensions' => '۱۰×۱۵']);

        $this->suggest($m, ['field_name' => 'work_id', 'suggested_value' => '1', 'rationale_citation' => 'منبع آزمایشی'])
            ->assertStatus(422)->assertJsonValidationErrors('field_name');
        $this->suggest($m, ['field_name' => 'dimensions', 'suggested_value' => '۱۲×۱۸', 'rationale_citation' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('rationale_citation');

        $this->suggest($m, ['field_name' => 'dimensions', 'suggested_value' => '۱۲×۱۸', 'rationale_citation' => 'منبع آزمایشی', 'current_value' => 'جعلی'])
            ->assertOk();

        $s = FieldSuggestion::where('suggestable_id', $m->id)->sole();
        $this->assertSame('field', $s->kind);
        $this->assertSame('۱۰×۱۵', $s->current_value, 'current value is read from the record, not the request');
    }

    public function test_general_and_legacy_suggestions_need_no_field()
    {
        $m = $this->manuscript();

        $this->suggestJson(['type' => 'manuscript', 'id' => $m->id, 'kind' => 'general', 'suggested_value' => 'این نسخه از اثر دیگری است'])
            ->assertOk();
        // A page cached before the per-field desk posts the class name and the old "other" field
        $this->suggestPost([
            'suggestable_type' => Manuscript::class, 'suggestable_id' => $m->id, 'field_name' => 'other',
            'suggested_value' => 'نکتۀ دیگر', 'rationale_citation' => 'منبع آزمایشی',
        ])->assertRedirect();

        $kinds = FieldSuggestion::where('suggestable_id', $m->id)->where('suggestable_type', Manuscript::class)->pluck('kind', 'suggested_value');
        $this->assertSame(['این نسخه از اثر دیگری است' => 'general', 'نکتۀ دیگر' => 'general'], $kinds->all());
    }

    public function test_approving_a_date_writes_the_numeric_year()
    {
        $m = $this->manuscript(['is_bita' => true]);
        $this->suggest($m, ['field_name' => 'copy_date_raw', 'suggested_value' => '۱۴ رجب ۱۲۳۹ق', 'rationale_citation' => 'ترقیمۀ نسخه'])->assertOk();
        $s = FieldSuggestion::where('suggestable_id', $m->id)->sole();

        $this->get("/admin/suggestions/{$s->id}")->assertRedirect('/fa/login');
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('value="1239"', false);

        $this->approve($s, ['hijri_year' => 1239])->assertRedirect('/admin/suggestions');

        $m->refresh();
        $this->assertSame('۱۴ رجب ۱۲۳۹ق', $m->copy_date_raw);
        $this->assertSame(1239, $m->copy_date_hijri_year);
        $this->assertFalse($m->is_bita);
        $this->assertSame(1239, $s->fresh()->resolution['hijri_year']);
    }

    public function test_approving_a_scribe_links_an_existing_person()
    {
        $old = $this->person('کاتب پیشین');
        $new = $this->person('محمد کاتب');
        $m = $this->manuscript(['scribe_id' => $old->id, 'scribe_name' => $old->name]);
        $old->recountContributions();

        $this->suggest($m, ['field_name' => 'scribe_name', 'suggested_value' => $new->name, 'rationale_citation' => 'ترقیمه', 'person_id' => $new->id])->assertOk();
        $s = FieldSuggestion::where('suggestable_id', $m->id)->sole();
        $this->assertSame($new->id, $s->payload['person_id']);

        $this->approve($s, ['person_pick' => 'p:' . $new->id])->assertRedirect('/admin/suggestions');

        $m->refresh();
        $this->assertSame($new->id, $m->scribe_id);
        $this->assertSame([$new->id], DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', $m->id)->pluck('person_id')->all());
        $this->assertSame(1, $new->fresh()->manuscripts_count);
        $this->assertSame(0, $old->fresh()->manuscripts_count);

        // Rolling back the approval restores the old link and reopens the suggestion
        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->where('action', 'verify')->sole();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame($old->id, $m->fresh()->scribe_id);
        $this->assertSame(1, $old->fresh()->manuscripts_count);
        $this->assertSame('pending', $s->fresh()->status);
    }

    public function test_approving_a_scribe_can_create_a_person_or_store_text_only()
    {
        $m = $this->manuscript();
        $name = "علی بن حسن {$this->tag}";
        $this->suggest($m, ['field_name' => 'scribe_name', 'suggested_value' => $name, 'rationale_citation' => 'ترقیمه'])->assertOk();
        $this->approve(FieldSuggestion::where('suggestable_id', $m->id)->sole(), ['person_pick' => 'create']);

        $created = Person::where('name', $name)->sole();
        $this->assertTrue($created->is_scribe);
        $this->assertSame(1, $created->manuscripts_count);
        $this->assertSame($created->id, $m->fresh()->scribe_id);

        $other = $this->manuscript();
        $this->suggest($other, ['field_name' => 'scribe_name', 'suggested_value' => 'کاتبی ناشناس', 'rationale_citation' => 'ترقیمه'])->assertOk();
        $this->approve(FieldSuggestion::where('suggestable_id', $other->id)->sole(), ['person_pick' => 'text']);
        $other->refresh();
        $this->assertSame('کاتبی ناشناس', $other->scribe_name);
        $this->assertNull($other->scribe_id);
    }

    public function test_metadata_fields_and_general_reports()
    {
        $m = $this->manuscript(['metadata' => ['incipits' => [['label' => null, 'text' => 'آغاز نادرست']]]]);

        $this->suggest($m, ['field_name' => 'incipit_text', 'suggested_value' => 'بسم الله الرحمن الرحیم', 'rationale_citation' => 'برگ نخست'])->assertOk();
        $this->suggest($m, ['field_name' => 'ownership_and_seals', 'suggested_value' => "مهر الف\nتملک ب", 'rationale_citation' => 'برگ نخست'])->assertOk();
        $this->suggest($m, ['field_name' => 'folios', 'suggested_value' => '۱۲۰', 'rationale_citation' => 'شمارش برگ‌ها'])->assertOk();
        $this->suggestJson(['type' => 'manuscript', 'id' => $m->id, 'kind' => 'general', 'suggested_value' => 'رکورد تکراری است'])->assertOk();

        foreach (FieldSuggestion::where('suggestable_id', $m->id)->where('suggestable_type', Manuscript::class)->get() as $s) {
            $this->approve($s)->assertRedirect('/admin/suggestions');
        }

        $m->refresh();
        // the copy's incipits are rows (step 14.544), and the column their text
        $this->assertSame(['بسم الله الرحمن الرحیم'], \App\Support\CopyExcerpts::rowsOf($m, 'incipit')->pluck('text')->all());
        $this->assertSame('بسم الله الرحمن الرحیم', $m->incipit_text);
        $this->assertArrayNotHasKey('incipits', $m->metadata);
        $this->assertSame(['مهر الف', 'تملک ب'], $m->ownership_and_seals_list);
        $this->assertSame(120, $m->folios);

        $general = FieldSuggestion::where('suggestable_id', $m->id)->where('kind', 'general')->sole();
        $this->assertSame('approved', $general->status);
        $this->assertFalse($general->resolution['applied']);
        $this->assertNull(ScholarlyAnnotation::where('suggestion_id', $general->id)->first());
    }

    public function test_invalid_integer_is_rejected_without_changes()
    {
        $m = $this->manuscript(['folios' => 50]);
        $this->suggest($m, ['field_name' => 'folios', 'suggested_value' => 'حدود صد', 'rationale_citation' => 'شمارش'])->assertOk();
        $s = FieldSuggestion::where('suggestable_id', $m->id)->sole();

        $this->approve($s)->assertSessionHasErrors('applied_value');
        $this->assertSame(50, $m->fresh()->folios);
        $this->assertSame('pending', $s->fresh()->status);
    }

    public function test_manuscript_page_renders_the_suggestion_desk()
    {
        $m = $this->manuscript();
        $this->get(route('manuscripts.show', $m))
            ->assertOk()
            ->assertSee('suggestDesk(', false)
            ->assertSee('پیشنهاد اصلاح این فیلد');
    }

    public function test_work_fields_link_author_and_keep_derived_columns()
    {
        $author = $this->person('مؤلف آزمایشی');
        $work = $this->work([
            'alternative_titles' => [['title' => 'عنوان کهن', 'transliteration' => 'ʿunwān-i kuhan']],
        ]);

        $this->suggest($work, ['field_name' => 'author_name', 'suggested_value' => $author->name, 'rationale_citation' => 'مقدمۀ اثر', 'person_id' => $author->id])->assertOk();
        $this->approve($this->pendingFor($work), ['person_pick' => 'p:' . $author->id])->assertRedirect('/admin/suggestions');

        $this->suggest($work, ['field_name' => 'composition_date_raw', 'suggested_value' => 'رمضان ۸۹۵ق', 'rationale_citation' => 'انجامۀ مؤلف'])->assertOk();
        $this->approve($this->pendingFor($work), ['hijri_year' => 895]);

        $this->suggest($work, ['field_name' => 'alternative_titles', 'suggested_value' => "عنوان کهن\nعنوان تازه", 'rationale_citation' => 'فهرست ملی'])->assertOk();
        $this->approve($this->pendingFor($work));

        $this->suggest($work, ['field_name' => 'primary_title', 'suggested_value' => 'عنوان درست', 'rationale_citation' => 'سرلوح نسخه'])->assertOk();
        $this->approve($this->pendingFor($work));

        $work->refresh();
        $this->assertSame($author->id, $work->author_id);
        $this->assertSame([$author->id], DB::table('work_people')->where('role', 'author')->where('work_id', $work->id)->pluck('person_id')->all());
        $this->assertSame(1, $author->fresh()->works_count);
        $this->assertSame(895, $work->composition_year_hijri);
        $this->assertSame([
            ['title' => 'عنوان کهن', 'transliteration' => 'ʿunwān-i kuhan'],
            ['title' => 'عنوان تازه'],
        ], $work->alternative_titles);
        $this->assertSame('عنوان درست', $work->primary_title);
        $this->assertSame('عنوان درست', $work->clean_title);

        // A title cannot be emptied
        $this->suggest($work, ['field_name' => 'primary_title', 'suggested_value' => 'x', 'rationale_citation' => 'آزمون خالی'])->assertOk();
        $this->approve($this->pendingFor($work), ['applied_value' => '', 'previous_standing' => 'superseded', 'public_note' => 'آزمون'])->assertSessionHasErrors('applied_value');
        $this->assertSame('عنوان درست', $work->fresh()->primary_title);
    }

    public function test_person_fields_update_derived_columns_and_respect_ranges()
    {
        $person = $this->person('شخص آزمایشی');

        $this->suggest($person, ['field_name' => 'death_year_hijri', 'suggested_value' => '۶۷۲', 'rationale_citation' => 'تذکره'])->assertOk();
        $this->approve($this->pendingFor($person));
        $this->assertSame(672, $person->fresh()->death_year_hijri);
        $this->assertSame(7, $person->fresh()->century_hijri);

        $this->suggest($person, ['field_name' => 'death_year_gregorian', 'suggested_value' => '20', 'rationale_citation' => 'تذکره'])->assertOk();
        $this->approve($this->pendingFor($person))->assertSessionHasErrors('applied_value');
        $this->assertNull($person->fresh()->death_year_gregorian);

        $newName = "نام درست‌شده {$this->tag}";
        $this->suggest($person, ['field_name' => 'name', 'suggested_value' => $newName, 'rationale_citation' => 'تذکره'])->assertOk();
        $this->approve($this->pendingFor($person));
        $this->assertSame(\App\Helpers\TextNormalizer::normalize($newName), $person->fresh()->normalized_name);

        $this->suggest($person, ['field_name' => 'aliases', 'suggested_value' => "لقب یک\nلقب دو", 'rationale_citation' => 'تذکره'])->assertOk();
        $this->approve($this->pendingFor($person));
        $this->assertSame(['لقب یک', 'لقب دو'], $person->fresh()->aliases);
    }

    /** Step 14.245: the catalogue's wording of a life is corrected, and the death year read from it follows. */
    public function test_the_life_dates_of_a_person_are_corrected_and_the_death_year_follows()
    {
        $person = $this->person('خوشنویس آزمایشی');
        $person->update(['life_dates_raw' => '- 940 ؟ ق', 'death_year_hijri' => 940, 'death_year_gregorian' => 1534]);
        $person->refresh();
        $this->assertSame([940, 940, 10], [$person->death_from, $person->death_to, $person->century_hijri]);

        // A year the person was alive in: the doubtful death year of the old wording goes, the century stays
        $this->suggest($person, ['field_name' => 'life_dates_raw', 'suggested_value' => '930 قمری', 'rationale_citation' => 'مادۀ تاریخ'])->assertOk();
        $s = $this->pendingFor($person);
        $this->assertSame('- 940 ؟ ق', $s->current_value);
        $this->approve($s)->assertRedirect('/admin/suggestions');
        $person->refresh();
        $this->assertSame(['930 قمری', null, null, null, null, 10], [$person->life_dates_raw, $person->death_year_hijri, $person->death_year_gregorian, $person->death_from, $person->death_to, $person->century_hijri]);

        // A wording with a death year sets it
        $this->suggest($person, ['field_name' => 'life_dates_raw', 'suggested_value' => '880 - 951 قمری', 'rationale_citation' => 'تذکره'])->assertOk();
        $this->approve($this->pendingFor($person), ['previous_standing' => 'superseded', 'public_note' => 'تذکره مقدم است'])->assertRedirect('/admin/suggestions');
        $person->refresh();
        $this->assertSame([951, 951, 951, 10], [$person->death_year_hijri, $person->death_from, $person->death_to, $person->century_hijri]);

        // The death year cleared by its own field leaves the wording too, so the model does not read it back (step 14.293)
        $doubtful = $this->person('خوشنویس دوم');
        $doubtful->update(['life_dates_raw' => '- 940 ؟ ق', 'death_year_hijri' => 940, 'death_year_gregorian' => 1534]);
        $this->actingAs($this->admin)->get(route('people.show', $doubtful))->assertOk()->assertSee('data-suggest-field="life_dates_raw"', false)->assertSee('تاریخ زندگی در فهرست');
        $this->suggest($doubtful, ['field_name' => 'death_year_hijri', 'suggested_value' => 'نامشخص', 'rationale_citation' => 'تاریخ معتبری نیست'])->assertOk();
        $this->approve($this->pendingFor($doubtful), ['applied_value' => ''])->assertRedirect('/admin/suggestions');
        $doubtful->refresh();
        $this->assertSame([null, null, null, null, null, 10], [$doubtful->death_year_hijri, $doubtful->death_year_gregorian, $doubtful->life_dates_raw, $doubtful->death_from, $doubtful->death_to, $doubtful->century_hijri]);
        // ...with a birth year the wording keeps it
        $born = $this->person('خوشنویس سوم');
        $born->update(['life_dates_raw' => '817 - 898 قمری', 'birth_year_hijri' => 817, 'death_year_hijri' => 898]);
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'person', 'id' => $born->id, 'field_name' => 'death_year_hijri', 'suggested_value' => ''])->assertOk();
        $born->refresh();
        $this->assertSame([null, '817 - قمری', 817, null], [$born->death_year_hijri, $born->life_dates_raw, $born->birth_year_hijri, $born->death_from]);
        // ...a solar year of death stays in the wording as the Hijri years it spans; only the single year goes
        $solar = $this->person('خوشنویس چهارم');
        $solar->update(['life_dates_raw' => '- 1312 شمسی', 'death_year_hijri' => 1351]);
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'person', 'id' => $solar->id, 'field_name' => 'death_year_hijri', 'suggested_value' => ''])->assertOk();
        $this->assertSame([null, '- 1312 شمسی', 1351, 1352], array_values($solar->fresh()->only(['death_year_hijri', 'life_dates_raw', 'death_from', 'death_to'])));
        // ...and a wording that would still give another year stops the approval, instead of an approval that changes nothing
        $other = $this->person('خوشنویس پنجم');
        $other->update(['life_dates_raw' => '- 940 ؟ ق', 'death_year_hijri' => 945]);
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'person', 'id' => $other->id, 'field_name' => 'death_year_hijri', 'suggested_value' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->assertSame([945, '- 940 ؟ ق'], array_values($other->fresh()->only(['death_year_hijri', 'life_dates_raw'])));

        // A death year a reviewer set apart from the wording is not the wording's to take away
        $person->update(['death_year_hijri' => 955]);
        $this->suggest($person, ['field_name' => 'life_dates_raw', 'suggested_value' => 'قرن 10', 'rationale_citation' => 'تذکره'])->assertOk();
        $this->approve($this->pendingFor($person), ['previous_standing' => 'superseded', 'public_note' => 'تذکره مقدم است'])->assertRedirect('/admin/suggestions');
        $this->assertSame(955, $person->fresh()->death_year_hijri);
    }

    /** Step 14.247: the first century of a life in two centuries, for a person of no birth year. */
    public function test_the_first_century_of_a_life_is_set_for_a_person_of_no_birth_year()
    {
        $person = $this->person('مجنون آزمایشی');
        $person->update(['life_dates_raw' => '- 940 ؟ ق', 'death_year_hijri' => 940]);
        $this->assertArrayHasKey('century_from', \App\Suggestions\SuggestionRegistry::fieldChoices('person', $person));

        // not after the person's century
        $this->suggest($person, ['field_name' => 'century_from', 'suggested_value' => '۱۱', 'rationale_citation' => 'تذکره'])->assertOk();
        $s = $this->pendingFor($person);
        $this->approve($s)->assertSessionHasErrors('applied_value');
        $this->approve($s, ['applied_value' => '16'])->assertSessionHasErrors('applied_value');

        $this->approve($s, ['applied_value' => '۹'])->assertRedirect('/admin/suggestions');
        $person->refresh();
        $this->assertSame([9, 10, [9, 10], 'سده‌های ۹ و ۱۰ ق'], [$person->century_from, $person->century_hijri, $person->lifeCenturies(), $person->centuries_text]);
        $this->assertSame('9', \App\Suggestions\SuggestionRegistry::currentValue($person, \App\Suggestions\SuggestionRegistry::field('person', 'century_from')));
        // a sync from the corpus leaves the reviewed century alone
        $this->assertSame([], \App\Suggestions\ProtectedColumns::for(Person::class)->strip($person->id, ['century_from' => null]));

        // with a birth year the century is the birth's: the birth year is what is corrected
        $person->update(['birth_year_hijri' => 870]);
        $this->suggest($person, ['field_name' => 'century_from', 'suggested_value' => '10', 'rationale_citation' => 'تذکره'])->assertOk();
        $this->approve($this->pendingFor($person), ['previous_standing' => 'superseded', 'public_note' => 'آزمون'])->assertSessionHasErrors('applied_value');
        $this->assertSame(9, $person->fresh()->century_from);

        // and a person of no century has no first century
        $bare = $this->person('بی‌سدۀ آزمایشی');
        $this->suggest($bare, ['field_name' => 'century_from', 'suggested_value' => '9', 'rationale_citation' => 'تذکره'])->assertOk();
        $this->approve($this->pendingFor($bare))->assertSessionHasErrors('applied_value');
    }

    public function test_library_fields_and_record_pages()
    {
        $library = Library::create(['city' => 'شهر آزمون', 'name' => 'کتابخانه آزمون ' . $this->tag, 'slug' => 'test-suggest-lib-' . uniqid()]);
        $this->libraryIds[] = $library->id;

        // Name and city are copied onto manuscripts, so they are not open to field suggestions
        $this->suggest($library, ['field_name' => 'name', 'suggested_value' => 'دیگر', 'rationale_citation' => 'تابلوی کتابخانه'])
            ->assertStatus(422)->assertJsonValidationErrors('field_name');

        $this->suggest($library, ['field_name' => 'description', 'suggested_value' => 'کتابخانه‌ای وقفی', 'rationale_citation' => 'وقف‌نامه'])->assertOk();
        $this->approve($this->pendingFor($library));
        $this->assertSame('کتابخانه‌ای وقفی', $library->fresh()->description);

        $work = $this->work();
        $person = $this->person('شخص صفحه');
        foreach ([route('works.show', $work), route('people.show', $person), route('libraries.show', $library)] as $url) {
            $this->get($url)->assertOk()->assertSee('suggestDesk(', false)->assertSee('پیشنهاد اصلاح این فیلد');
        }
    }

    protected function relate($record, string $key, $other, array $extra = [])
    {
        $type = \App\Suggestions\SuggestionRegistry::typeKey($record::class);

        return $this->suggestJson($extra + [
            'type' => $type, 'id' => $record->id, 'kind' => 'relation', 'field_name' => $key,
            'target_id' => $other?->id, 'suggested_value' => '', 'rationale_citation' => 'مقایسۀ دو فهرست',
        ]);
    }

    public function test_relation_suggestions_are_validated()
    {
        $m = $this->manuscript();
        $work = $this->work();
        $library = Library::create(['city' => 'شهر آزمون', 'name' => 'کتابخانه آزمون ' . $this->tag, 'slug' => 'test-suggest-lib-' . uniqid()]);
        $this->libraryIds[] = $library->id;

        $this->relate($library, 'move_to_work', $work)->assertStatus(422)->assertJsonValidationErrors('field_name');
        $this->relate($library, 'duplicate', $library)->assertStatus(422)->assertJsonValidationErrors('target_id');
        $this->relate($m, 'move_to_work', null)->assertStatus(422)->assertJsonValidationErrors('target_id');
        $this->relate($m, 'duplicate', $m)->assertStatus(422)->assertJsonValidationErrors('target_id');
        $this->relate($m, 'move_to_work', $work, ['rationale_citation' => ''])->assertStatus(422)->assertJsonValidationErrors('rationale_citation');

        $this->relate($m, 'move_to_work', $work)->assertOk();
        $s = $this->pendingFor($m);
        $this->assertSame(['relation', 'move_to_work', $work->id], [$s->kind, $s->field_name, $s->payload['target_id']]);
        $this->assertSame('این نسخه از اثر دیگری است', $s->suggested_value);
        $this->assertSame('انتقال نسخه به اثر دیگر', $s->field_label);

        // The target picker finds records by pasted link or id
        $this->getJson('/fa/api/suggestions/lookup?type=manuscript&q=' . urlencode("https://fahares.net/m/{$m->id}"))->assertOk()->assertJsonPath('0.id', $m->id);
        $this->getJson('/fa/api/suggestions/lookup?type=work&q=' . urlencode('#' . $work->id))->assertOk()->assertJsonPath('0.id', $work->id);
    }

    public function test_moving_a_manuscript_to_another_work_and_back()
    {
        $m = $this->manuscript();
        $from = $m->work;
        $to = $this->work();
        $from->update(['manuscripts_count' => 1]);

        $this->relate($m, 'move_to_work', $to)->assertOk();
        $s = $this->pendingFor($m);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('انتقال نسخه به اثر دیگر');
        $this->approve($s)->assertRedirect('/admin/suggestions');

        $this->assertSame($to->id, $m->fresh()->work_id);
        $this->assertSame(0, $from->fresh()->manuscripts_count);
        $this->assertSame(1, $to->fresh()->manuscripts_count);
        $this->assertSame($to->id, $s->fresh()->resolution['work_id']);

        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->where('action', 'verify')->sole();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame($from->id, $m->fresh()->work_id);
        $this->assertSame(1, $from->fresh()->manuscripts_count);
        $this->assertSame(0, $to->fresh()->manuscripts_count);
        $this->assertSame('pending', $s->fresh()->status);
    }

    /** Step 14.242: the reviewer's evidence is saved without a decision, and a move keeps the public note. */
    public function test_reviewer_notes_are_saved_without_a_decision_and_kept_by_a_move()
    {
        $user = $this->researcher('test-researcher@fahares.net');
        $m = $this->manuscript();
        $to = $this->work();

        $this->actingAs($user);
        $this->relate($m, 'move_to_work', $to)->assertOk();
        $s = $this->pendingFor($m);

        $this->actingAs($this->admin)->post("/admin/suggestions/{$s->id}/reviewer-note", ['public_note' => " آغاز نسخه همان آغاز اثر مقصد است\nسطر دوم ", 'admin_notes' => 'فهرست دیده شد'])
            ->assertRedirect("/admin/suggestions/{$s->id}")->assertSessionHas('success');
        $s->refresh();
        $this->assertSame(['pending', "آغاز نسخه همان آغاز اثر مقصد است\nسطر دوم", 'فهرست دیده شد', null], [$s->status, $s->public_note, $s->admin_notes, $s->reviewed_at]);
        $this->assertSame($m->work_id, $m->fresh()->work_id);

        // Until the decision the note is the reviewer's: the forms start from it, the submitter does not see it
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('آغاز نسخه همان آغاز اثر مقصد است')->assertSee('فهرست دیده شد');
        $this->actingAs($user)->get('/fa/my/suggestions')->assertOk()->assertDontSee('آغاز نسخه همان آغاز اثر مقصد است');

        $this->approve($s, ['public_note' => 'آغاز نسخه همان آغاز اثر مقصد است', 'admin_notes' => 'فهرست دیده شد'])->assertRedirect('/admin/suggestions');
        $s->refresh();
        $this->assertSame(['approved', 'آغاز نسخه همان آغاز اثر مقصد است', $to->id], [$s->status, $s->public_note, $m->fresh()->work_id]);
        $this->actingAs($user)->get('/fa/my/suggestions')->assertOk()->assertSee('آغاز نسخه همان آغاز اثر مقصد است');

        // After the decision the note can still be corrected; a research note has its own form
        $this->actingAs($this->admin)->post("/admin/suggestions/{$s->id}/reviewer-note", ['public_note' => 'متن اصلاح‌شده'])->assertSessionHas('success');
        $this->assertSame(['approved', 'متن اصلاح‌شده', null], [$s->fresh()->status, $s->fresh()->public_note, $s->fresh()->admin_notes]);
        $s->update(['kind' => 'note']);
        $this->actingAs($this->admin)->post("/admin/suggestions/{$s->id}/reviewer-note", ['public_note' => 'x'])->assertNotFound();

        User::whereKey($user->id)->delete();
    }

    /** Step 14.299: each other name of a person has its transliteration and its own field, and one field adds a name. */
    public function test_each_other_name_of_a_person_has_its_transliteration_and_its_own_field()
    {
        $person = $this->person('مجنون رفیقی هروی');
        $person->update(['aliases' => ['مجنون مشهدی'], 'transliteration' => 'majnūn-e rafīqī-e heravī']);
        $first = \App\Suggestions\SuggestionRegistry::aliasName('مجنون مشهدی');
        $this->actingAs($this->admin)->get(route('people.show', $person))->assertOk()
            ->assertSee('data-suggest-field="' . $first . '"', false)->assertSee('data-suggest-field="alias_new"', false);

        // A name is added with its transliteration, and the suggestion stays with the name it made
        $this->suggest($person, ['field_name' => 'alias_new', 'suggested_value' => 'مجنون چپ‌نویس', 'pair_value' => 'majnūn-e čap-nevīs', 'rationale_citation' => 'تحفۀ سامی'])->assertOk();
        $add = $this->pendingFor($person);
        $this->assertSame(['افزودن نام دیگر', 'majnūn-e čap-nevīs'], [$add->field_label, $add->payload['pair']]);
        $this->approve($add, ['pair_value' => 'majnūn-e čap-nevīs'])->assertRedirect('/admin/suggestions');
        $person->refresh();
        $this->assertSame([['مجنون مشهدی', 'مجنون چپ‌نویس'], ['مجنون چپ‌نویس' => 'majnūn-e čap-nevīs']], [$person->aliases, $person->alias_transliterations]);
        $this->assertSame(\App\Suggestions\SuggestionRegistry::aliasName('مجنون چپ‌نویس'), $add->fresh()->field_name);
        $this->get(route('people.show', $person))->assertOk()->assertSee('(majnūn-e čap-nevīs)', false);

        // An existing name gets its transliteration by its own field; the name itself may stay as it is
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'person', 'id' => $person->id, 'field_name' => $first, 'suggested_value' => 'مجنون مشهدی', 'pair_value' => 'majnūn-e mašhadī'])->assertOk();
        $this->assertSame('majnūn-e mašhadī', $person->fresh()->alias_transliterations['مجنون مشهدی']);
        // Renamed, it keeps its transliteration unless another is sent; a name the person has is not added twice
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'person', 'id' => $person->id, 'field_name' => $first, 'suggested_value' => 'مجنون مشهدی هروی'])->assertOk();
        $this->assertEquals(['مجنون مشهدی هروی' => 'majnūn-e mašhadī', 'مجنون چپ‌نویس' => 'majnūn-e čap-nevīs'], $person->fresh()->alias_transliterations);
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'person', 'id' => $person->id, 'field_name' => 'alias_new', 'suggested_value' => 'مجنون چپ‌نویس'])->assertStatus(422);
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'person', 'id' => $person->id, 'field_name' => 'alias_new', 'suggested_value' => $person->name])->assertStatus(422);
        // Emptied, the name goes, and its transliteration with it
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'person', 'id' => $person->id, 'field_name' => \App\Suggestions\SuggestionRegistry::aliasName('مجنون مشهدی هروی'), 'suggested_value' => ''])->assertOk();
        $this->assertSame([['مجنون چپ‌نویس'], ['مجنون چپ‌نویس' => 'majnūn-e čap-nevīs']], [$person->fresh()->aliases, $person->fresh()->alias_transliterations]);

        // The search document holds the transliterations of the other names beside the person's own
        $this->assertSame('majnūn-e rafīqī-e heravī majnūn-e čap-nevīs', $person->fresh()->toSearchableArray()['transliteration']);

        // The panel's form writes «نام | آوانگاری», one name a line
        $this->actingAs($this->admin)->get(route('admin.people.edit', $person))->assertOk()->assertSee('مجنون چپ‌نویس | majnūn-e čap-nevīs');
        $this->put(route('admin.people.update', $person), ['name' => $person->name, 'aliases' => "مجنون مشهدی | majnūn-e mašhadī\nمجنون هروی\nمجنون رفیقی | majnūn-e rafīqī"])->assertSessionHasNoErrors();
        $person->refresh();
        $this->assertEquals([['مجنون مشهدی', 'مجنون هروی', 'مجنون رفیقی'], ['مجنون مشهدی' => 'majnūn-e mašhadī', 'مجنون رفیقی' => 'majnūn-e rafīqī']], [$person->aliases, $person->alias_transliterations]);

        // A merged person's name comes with its transliteration
        $twin = $this->person('مجنون بن محمود رفیقی');
        $twin->update(['transliteration' => 'majnūn ebn-e mahmūd rafīqī']);
        app(\App\Services\PersonMerger::class)->merge($twin, $person);
        $this->assertSame('majnūn ebn-e mahmūd rafīqī', $person->fresh()->alias_transliterations[$twin->name] ?? null);
    }

    /** Step 14.295: a renamed person's works and copies take the new name; pages and the search read the person. */
    public function test_a_renamed_person_is_named_anew_on_their_works_and_copies()
    {
        $person = $this->person('مجنون مشهدی');
        $old = $person->name;
        $work = $this->work(['author_id' => $person->id, 'author_name' => $old, 'raw_text' => "● رسم الخط\n{$old}، - 940 ؟ ق"]);
        $shared = $this->work(['author_id' => $person->id, 'author_name' => "{$old} و دیگری", 'has_other_authors' => true]);
        $longer = $this->work(['author_id' => $person->id, 'author_name' => "منسوب به {$old}"]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'scribe_id' => $person->id, 'scribe_name' => $old, 'library' => 'آزمون', 'shelfmark' => '77/1', 'collection_key' => '77']);
        $sibling = Manuscript::create(['work_id' => $shared->id, 'sequence_number' => 2, 'volume_number' => 1, 'page_start' => 1, 'library' => 'آزمون', 'shelfmark' => '77/2', 'collection_key' => '77']);

        $new = "مجنون رفیقی هروی {$this->tag}";
        $this->suggest($person, ['field_name' => 'name', 'suggested_value' => $new, 'rationale_citation' => 'دیباچۀ سواد الخط'])->assertOk();
        $this->approve($this->pendingFor($person))->assertRedirect('/admin/suggestions');

        // The column that held the old name follows; the catalogue's text, a work of several authors and a longer wording do not
        $this->assertSame([$new, "● رسم الخط\n{$old}، - 940 ؟ ق"], [$work->fresh()->author_name, $work->fresh()->fankhaText()]);
        $this->assertSame(["{$old} و دیگری", "منسوب به {$old}", $new], [$shared->fresh()->author_name, $longer->fresh()->author_name, $copy->fresh()->scribe_name]);
        // ...and it is logged on the work, which keeps a corpus sync from writing the catalogue's name back
        $log = AuditLog::where('auditable_type', Work::class)->where('auditable_id', $work->id)->where('action', 'verify')->sole();
        $this->assertSame([['author_name' => $old], $person->id], [$log->old_values, $log->new_values['followed_person']]);
        $guard = \App\Suggestions\ProtectedColumns::for(Work::class);
        $this->assertSame(['primary_title' => 'x'], $guard->strip($work->id, ['author_name' => $old, 'primary_title' => 'x']));

        // Pages name the author by the linked person: the longer wording too, a work of several authors by its own text
        $this->assertSame([$new, "{$old} و دیگری", $new], [$work->fresh()->author_label, $shared->fresh()->author_label, $longer->fresh()->author_label]);
        $this->get(route('manuscripts.show', $sibling))->assertOk()->assertSee('رساله‌های این مجموعه')->assertSee($new)->assertDontSee("· {$old}<", false);
        // The search document of a work holds the person's name as it is now beside the record's own text
        $this->assertStringContainsString(\App\Helpers\TextNormalizer::normalize($new), $longer->fresh()->toSearchableArray()['author_name']);
        $this->assertContains(\App\Helpers\TextNormalizer::normalize($new), $longer->fresh()->toSearchableArray()['titles_names']);

        // Undoing the rename takes the works and copies back with it
        $rename = AuditLog::where('auditable_type', Person::class)->where('auditable_id', $person->id)->where('action', 'verify')->latest('id')->first();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$rename->id}/rollback")->assertSessionHas('success');
        $this->assertSame([$old, $old, $old], [$person->fresh()->name, $work->fresh()->author_name, $copy->fresh()->scribe_name]);
    }

    /** Step 14.286: a title is corrected with its transliteration, and each other title is a field of its own. */
    public function test_a_title_goes_with_its_transliteration_and_each_other_title_is_its_own_field()
    {
        $work = $this->work(['primary_title' => 'جوهر مسمی', 'clean_title' => 'جوهر مسمی', 'transliteration' => 'jowhar-e mosammā',
            'alternative_titles' => [['title' => 'جوهر سیمی', 'transliteration' => 'jowhar-e sīmī']]]);
        $old = \App\Suggestions\SuggestionRegistry::altTitleName('جوهر سیمی');
        $this->actingAs($this->admin)->get(route('works.show', $work))->assertOk()
            ->assertSee('data-suggest-field="' . $old . '"', false)->assertSee('data-suggest-field="alternative_title_new"', false)->assertSee('data-pair-value', false);

        // The title and its transliteration in one suggestion; the reviewer may correct both
        $this->suggest($work, ['field_name' => 'primary_title', 'suggested_value' => 'جوهریه سیمی', 'pair_value' => 'jowhariye simi', 'rationale_citation' => 'دیباچۀ اثر'])->assertOk();
        $s = $this->pendingFor($work);
        $this->assertSame(['pair' => 'jowhariye simi', 'pair_current' => 'jowhar-e mosammā'], $s->payload);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('data-pair', false)->assertSee('jowhariye simi')->assertSee('name="pair_value"', false);
        $this->approve($s, ['pair_value' => 'jowharīyye-ye sīmī'])->assertRedirect('/admin/suggestions');
        $work->refresh();
        $this->assertSame(['جوهریه سیمی', 'جوهریه سیمی', 'jowharīyye-ye sīmī'], [$work->primary_title, $work->clean_title, $work->transliteration]);

        // A form that sends no transliteration leaves it as it is
        $this->suggest($work, ['field_name' => 'primary_title', 'suggested_value' => 'جوهریۀ سیمی', 'rationale_citation' => 'املای درست'])->assertOk();
        $this->assertNull($this->pendingFor($work)->payload);
        $this->pendingFor($work)->delete();

        // Another title is added, with its transliteration
        $this->suggest($work, ['field_name' => 'alternative_title_new', 'suggested_value' => 'جوهر مسمی', 'pair_value' => 'jowhar-e mosammā', 'rationale_citation' => 'عنوان فهرست'])->assertOk();
        $add = $this->pendingFor($work);
        $this->assertSame('افزودن عنوان دیگر', $add->field_label);
        $this->approve($add, ['pair_value' => 'jowhar-e mosammā'])->assertRedirect('/admin/suggestions');
        $this->assertSame([['title' => 'جوهر سیمی', 'transliteration' => 'jowhar-e sīmī'], ['title' => 'جوهر مسمی', 'transliteration' => 'jowhar-e mosammā']], $work->fresh()->alternative_titles);
        // ...and the suggestion stays with the title it made, so the next addition is no second reading of one field
        $this->assertSame([\App\Suggestions\SuggestionRegistry::altTitleName('جوهر مسمی'), 'alternative_title_new'], [$add->fresh()->field_name, $add->fresh()->resolution['field_was']]);
        $this->suggest($work, ['field_name' => 'alternative_title_new', 'suggested_value' => 'جوهریه', 'pair_value' => '', 'rationale_citation' => 'نام کوتاه'])->assertOk();
        $this->approve($this->pendingFor($work), ['pair_value' => ''])->assertRedirect('/admin/suggestions');
        $this->assertSame(['title' => 'جوهریه'], $work->fresh()->alternative_titles[2]);
        // A title the record already has is not added again
        $this->suggest($work, ['field_name' => 'alternative_title_new', 'suggested_value' => 'جوهریه', 'rationale_citation' => 'نام کوتاه'])->assertOk();
        $this->approve($this->pendingFor($work))->assertSessionHasErrors('applied_value');
        $this->pendingFor($work)->delete();

        // One title is corrected by its own field, the others untouched; emptied, it is removed
        $this->suggest($work, ['field_name' => $old, 'suggested_value' => 'جواهر سیمی', 'pair_value' => 'javāher-e sīmī', 'rationale_citation' => 'خود نسخه'])->assertOk();
        $edit = $this->pendingFor($work);
        $this->assertSame(['جوهر سیمی', 'عنوان دیگر'], [$edit->current_value, $edit->field_label]);
        $this->approve($edit, ['pair_value' => 'javāher-e sīmī'])->assertRedirect('/admin/suggestions');
        $this->assertSame([['title' => 'جواهر سیمی', 'transliteration' => 'javāher-e sīmī'], ['title' => 'جوهر مسمی', 'transliteration' => 'jowhar-e mosammā'], ['title' => 'جوهریه']], $work->fresh()->alternative_titles);
        // The old field is gone with the old title
        $this->suggest($work, ['field_name' => $old, 'suggested_value' => 'x', 'rationale_citation' => 'نسخه نسخه'])->assertStatus(422)->assertJsonValidationErrors('field_name');

        // The titles are one column: an earlier addition is not undone over later changes of it (as for any field)...
        $this->actingAs($this->admin)->post('/admin/audit-logs/' . AuditLog::activeForSuggestion($add->id)->id . '/rollback')->assertSessionMissing('success');
        $this->assertSame('approved', $add->fresh()->status);
        // ...the latest is, and its suggestion returns to the field it was sent for
        $this->assertSame([\App\Suggestions\SuggestionRegistry::altTitleName('جواهر سیمی'), $old], [$edit->fresh()->field_name, $edit->fresh()->resolution['field_was']]);
        $this->actingAs($this->admin)->post('/admin/audit-logs/' . AuditLog::activeForSuggestion($edit->id)->id . '/rollback')->assertSessionHas('success');
        $this->assertSame(['pending', $old], [$edit->fresh()->status, $edit->fresh()->field_name]);
        $this->assertSame(['جوهر سیمی', 'جوهر مسمی', 'جوهریه'], array_column($work->fresh()->alternative_titles, 'title'));
        $this->approve($edit->fresh(), ['pair_value' => 'javāher-e sīmī'])->assertRedirect('/admin/suggestions');

        // The site's own addition: the reviewer adds a title at once, with no suggestion and no reading of anyone's
        $before = FieldSuggestion::where('suggestable_type', Work::class)->where('suggestable_id', $work->id)->count();
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => 'alternative_title_new', 'suggested_value' => 'رسالۀ جوهریه', 'pair_value' => 'resāle-ye jowharīyye'])->assertOk();
        $this->assertSame(['title' => 'رسالۀ جوهریه', 'transliteration' => 'resāle-ye jowharīyye'], collect($work->fresh()->alternative_titles)->last());
        $this->assertSame($before, FieldSuggestion::where('suggestable_type', Work::class)->where('suggestable_id', $work->id)->count());
        $this->assertTrue(AuditLog::where('auditable_type', Work::class)->where('auditable_id', $work->id)->latest('id')->first()->new_values['direct_edit']);
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => 'alternative_title_new', 'suggested_value' => 'رسالۀ جوهریه'])->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => 'alternative_title_new', 'suggested_value' => ''])->assertStatus(422);
        $this->get(route('works.show', $work))->assertOk()->assertSee('رسالۀ جوهریه')->assertSee('افزودن مستقیم');
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => \App\Suggestions\SuggestionRegistry::altTitleName('رسالۀ جوهریه'), 'suggested_value' => ''])->assertOk();

        // A reviewer's direct edit removes a title by emptying its field; the list field takes «عنوان | آوانگاری»
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => \App\Suggestions\SuggestionRegistry::altTitleName('جوهریه'), 'suggested_value' => ''])->assertOk();
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => \App\Suggestions\SuggestionRegistry::altTitleName('جوهر مسمی'), 'suggested_value' => ''])->assertOk();
        $this->assertSame(['جواهر سیمی'], array_column($work->fresh()->alternative_titles, 'title'));
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => 'alternative_titles', 'suggested_value' => "جواهر سیمی\nجوهریه | jowharīyye"])->assertOk();
        $this->assertSame([['title' => 'جواهر سیمی', 'transliteration' => 'javāher-e sīmī'], ['title' => 'جوهریه', 'transliteration' => 'jowharīyye']], $work->fresh()->alternative_titles);
    }

    /** Step 14.248: a suggestion converted with its original left open is closed as «تبدیل‌شده», not rejected. */
    public function test_a_converted_suggestion_left_open_is_closed_as_converted()
    {
        $m = $this->manuscript();
        $this->suggest($m, ['kind' => 'general', 'suggested_value' => 'تاریخ کتابت ۸۹۷ است', 'rationale_citation' => 'ترقیمه'])->assertOk();
        $s = $this->pendingFor($m);

        // Nothing was made from it yet: there is nothing to close it as
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertDontSee('data-close-converted', false);
        $this->post("/admin/suggestions/{$s->id}/close-converted")->assertStatus(422);

        $this->post("/admin/suggestions/{$s->id}/convert", ['target_type' => 'manuscript', 'kind' => 'field', 'field_name' => 'copy_date_raw', 'suggested_value' => '۸۹۷'])->assertRedirect();
        $this->assertSame('pending', $s->fresh()->status);
        $this->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('data-close-converted', false);

        $this->post("/admin/suggestions/{$s->id}/close-converted")->assertRedirect("/admin/suggestions/{$s->id}")->assertSessionHas('success');
        $s->refresh();
        $this->assertSame(['converted', $this->admin->id, null], [$s->status, $s->reviewed_by, $m->fresh()->copy_date_raw]);
        $this->assertNotNull($s->reviewed_at);
        $this->get("/admin/suggestions/{$s->id}")->assertOk()->assertDontSee('data-close-converted', false);
        $this->post("/admin/suggestions/{$s->id}/close-converted")->assertStatus(409);
    }

    /** Step 14.312: the convert form shows what the field holds now, and a suggestion made by converting can be taken back. */
    public function test_convert_shows_the_current_value_and_a_made_suggestion_is_taken_back_without_a_rejection()
    {
        $m = $this->manuscript(['copy_date_raw' => '۹۰۰ق']);
        $this->suggest($m, ['kind' => 'general', 'suggested_value' => 'تاریخ کتابت ۸۹۷ است', 'rationale_citation' => 'ترقیمه'])->assertOk();
        $s = $this->pendingFor($m);

        // The record's own fields carry their current values into the form, and another record's come with its fields
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('data-current-value', false);
        $fields = collect($this->getJson("/admin/suggestions/{$s->id}/convert-fields?type=manuscript&ref={$m->id}")->assertOk()->json('fields'))->keyBy('name');
        $this->assertSame('۹۰۰ق', $fields['copy_date_raw']['current']);
        $this->assertNull($fields['scribe_name']['current']);

        // A suggestion that no reviewer made cannot be taken back
        $this->get("/admin/suggestions/{$s->id}")->assertDontSee('data-discard-derived', false);
        $this->post("/admin/suggestions/{$s->id}/discard-derived")->assertStatus(422);

        // Two made from it, the original closed with the second: taking one back leaves the original closed
        $convert = ['target_type' => 'manuscript', 'kind' => 'field', 'field_name' => 'copy_date_raw', 'suggested_value' => '۸۹۷'];
        $this->post("/admin/suggestions/{$s->id}/convert", $convert)->assertRedirect();
        $this->post("/admin/suggestions/{$s->id}/convert", ['field_name' => 'scribe_name', 'suggested_value' => 'احمد', 'close_original' => 1] + $convert)->assertRedirect();
        [$first, $second] = $s->fresh()->resolution['converted_to'];
        $this->assertSame('converted', $s->fresh()->status);
        $this->get("/admin/suggestions/{$second}")->assertOk()->assertSee('data-discard-derived', false);

        $this->post("/admin/suggestions/{$second}/discard-derived")->assertRedirect("/admin/suggestions/{$s->id}")->assertSessionHas('success');
        $this->assertNull(FieldSuggestion::find($second));
        $this->assertSame(['converted', [$first]], [$s->fresh()->status, $s->fresh()->resolution['converted_to']]);

        // The last one taken back: the original waits for review again, and nothing was rejected or applied
        $this->post("/admin/suggestions/{$first}/discard-derived")->assertRedirect("/admin/suggestions/{$s->id}");
        $s->refresh();
        $this->assertSame(['pending', null, null], [$s->status, $s->reviewed_by, $s->resolution]);
        $this->assertSame(0, FieldSuggestion::where('status', 'rejected')->count());
        $this->assertSame('۹۰۰ق', $m->fresh()->copy_date_raw);
        $this->get("/admin/suggestions/{$s->id}")->assertOk();

        // A decided one is not taken back
        $this->post("/admin/suggestions/{$s->id}/convert", $convert)->assertRedirect();
        $third = FieldSuggestion::find($s->fresh()->resolution['converted_to'][0]);
        $this->approve($third)->assertRedirect('/admin/suggestions');
        $this->post("/admin/suggestions/{$third->id}/discard-derived")->assertStatus(409);
    }

    /** Step 14.423: the incipit's change is taken back after the explicit's, and the explicit stays (suggestion 675). */
    public function test_a_change_of_the_incipit_is_rolled_back_after_a_change_of_the_explicit()
    {
        $m = $this->manuscript(['incipit_text' => 'آغاز کهنه', 'explicit_text' => 'انجام کهنه',
            'metadata' => ['incipits' => [['label' => null, 'text' => 'آغاز کهنه']], 'explicits' => [['label' => null, 'text' => 'انجام کهنه']]]]);
        $this->suggest($m, ['field_name' => 'incipit_text', 'suggested_value' => 'آغاز تازه', 'rationale_citation' => 'خود نسخه'])->assertOk();
        $incipit = $this->pendingFor($m);
        $this->approve($incipit)->assertRedirect('/admin/suggestions');
        $this->actingAs($this->admin)->postJson('/admin/suggestions/direct-edit', ['type' => 'manuscript', 'id' => $m->id, 'field_name' => 'explicit_text', 'suggested_value' => 'انجام تازه'])->assertOk();

        // the two logs share no column (their rows go with the column, step 14.544)
        $logs = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->where('action', 'verify')->orderBy('id')->get();
        $this->assertSame([['incipit_text'], ['explicit_text']], [$logs[0]->changedKeys(), $logs[1]->changedKeys()]);
        $this->assertNull($logs[0]->laterOverlappingChange());

        $this->post("/admin/suggestions/{$incipit->id}/reopen")->assertSessionHas('success');
        $m->refresh();
        $this->assertSame(['pending', 'آغاز کهنه', 'انجام تازه'], [$incipit->fresh()->status, $m->incipit_text, $m->explicit_text]);
        $this->assertSame([['آغاز کهنه'], ['انجام تازه']], [\App\Support\CopyExcerpts::rowsOf($m, 'incipit')->pluck('text')->all(), \App\Support\CopyExcerpts::rowsOf($m, 'explicit')->pluck('text')->all()]);

        // a later change of the same list still stands in the way
        $this->approve($incipit->fresh())->assertRedirect('/admin/suggestions');
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'manuscript', 'id' => $m->id, 'field_name' => 'incipit_text', 'suggested_value' => 'آغاز سوم'])->assertOk();
        $this->post("/admin/suggestions/{$incipit->id}/reopen")->assertSessionHas('error');
        $this->assertSame('آغاز سوم', $m->fresh()->incipit_text);
    }

    /** Step 14.422: an approval as an edit shows the value it replaced, not the new value twice. */
    public function test_an_edit_in_the_history_of_readings_shows_the_value_before_it()
    {
        $m = $this->manuscript(['copy_place' => 'هرات قدیم']);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمۀ نسخه', 'credit' => 1, 'credit_name' => 'پژوهشگر آزمون'])->assertOk();
        $s = $this->pendingFor($m);
        $this->approve($s, ['outcome' => 'ocr_fix'])->assertRedirect('/admin/suggestions');
        $s->refresh();
        $this->assertSame(['edit', 'هرات قدیم', 'هرات'], [$s->standing, $s->current_value, $m->fresh()->copy_place]);
        if ($s->credit_name) {
            $this->get(route('manuscripts.show', $m))->assertOk()
                ->assertSee('ضبط فعلی (پس از ویرایش)')->assertDontSee('ضبط فعلی (فهرست)')
                ->assertSeeInOrder(['data-before-edit', 'پیش از ویرایش:', 'هرات قدیم'], false);
        }
    }

    /**
     * Step 14.419: each incipit and explicit of a copy that has several is a field of its own, and one more is added.
     * Each is a row of text_excerpts, and its field is named by the row (step 14.544).
     */
    public function test_each_incipit_of_a_copy_is_corrected_removed_or_added_by_itself()
    {
        $first = 'ثنای بیحد و عد ایزدیراست';
        $second = 'قال امیرالمؤمنین اعلم ان حسن الخط';
        $m = $this->manuscript(['incipit_text' => "{$first}\n{$second}", 'explicit_text' => 'تمت الرساله',
            'metadata' => ['incipits' => [['label' => null, 'text' => $first], ['label' => null, 'text' => $second]], 'explicits' => [['label' => null, 'text' => 'تمت الرساله']]]]);
        $texts = fn (string $kind) => \App\Support\CopyExcerpts::rowsOf($m->fresh(), $kind)->pluck('text')->all();
        [$one, $two] = \App\Support\CopyExcerpts::rowsOf($m, 'incipit')->map(fn ($row) => 'excerpt_' . $row->id)->all();
        $edit = fn (string $field, string $value) => $this->postJson('/admin/suggestions/direct-edit', ['type' => 'manuscript', 'id' => $m->id, 'field_name' => $field, 'suggested_value' => $value]);

        // two incipits: a button each and one that adds; the one explicit keeps the button of the whole, and can take another
        $this->actingAs($this->admin)->get(route('manuscripts.show', $m))->assertOk()
            ->assertSee('data-suggest-field="' . $one . '"', false)->assertSee('data-suggest-field="' . $two . '"', false)
            ->assertSee('data-suggest-field="incipit_new"', false)->assertDontSee('data-suggest-field="incipit_text"', false)
            ->assertSee('data-suggest-field="explicit_text"', false)->assertSee('data-suggest-field="explicit_new"', false);
        $this->assertSame($second, SuggestionRegistry::currentValue($m, SuggestionRegistry::fieldOf($m, $two)));
        // a field named by the text, as before step 14.544, still finds its item
        $this->assertSame($second, SuggestionRegistry::currentValue($m, SuggestionRegistry::fieldOf($m, SuggestionRegistry::quoteItemName('incipit_text', $second))));

        // one corrected: the other stays, the field keeps its name, and the column follows the rows
        $edit($one, 'بسمله ثنای بیحد و عد ایزدیراست')->assertOk();
        $m->refresh();
        $this->assertSame(['بسمله ثنای بیحد و عد ایزدیراست', $second], $texts('incipit'));
        $this->assertSame("بسمله ثنای بیحد و عد ایزدیراست\n{$second}", $m->incipit_text);
        $edit($one, $second)->assertStatus(422);

        // the second belongs to another record now: emptied, it goes, and the rollback brings it back with its id
        $edit($two, '')->assertOk();
        $m->refresh();
        $this->assertSame([['بسمله ثنای بیحد و عد ایزدیراست'], 'بسمله ثنای بیحد و عد ایزدیراست'], [$texts('incipit'), $m->incipit_text]);
        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->where('action', 'verify')->latest('id')->first();
        $this->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame(['بسمله ثنای بیحد و عد ایزدیراست', $second], $texts('incipit'));
        $this->assertSame("بسمله ثنای بیحد و عد ایزدیراست\n{$second}", $m->fresh()->incipit_text);
        $this->assertSame([$one, $two], \App\Support\CopyExcerpts::rowsOf($m->fresh(), 'incipit')->map(fn ($row) => 'excerpt_' . $row->id)->all());

        // one more explicit added, none twice; a researcher's suggestion of one item is approved the same way
        $edit('explicit_new', 'تمت الرساله')->assertStatus(422);
        $edit('explicit_new', 'تم الکتاب')->assertOk();
        $this->assertSame(['تمت الرساله', 'تم الکتاب'], $texts('explicit'));
        $added = 'excerpt_' . \App\Support\CopyExcerpts::rowsOf($m->fresh(), 'explicit')->last()->id;
        $this->suggest($m, ['field_name' => $added, 'suggested_value' => 'تم الکتاب بعون الله', 'rationale_citation' => 'خود نسخه'])->assertOk();
        $s = $this->pendingFor($m);
        $this->assertSame('تم الکتاب', $s->current_value);
        $this->approve($s)->assertRedirect('/admin/suggestions');
        $this->assertSame(["تمت الرساله\nتم الکتاب بعون الله", $added], [$m->fresh()->explicit_text, $s->fresh()->field_name]);
    }

    /** Step 14.415: a work's subject and language are fields, and their links follow the corrected wording. */
    public function test_a_works_subject_and_language_are_corrected_with_their_links()
    {
        $tag = uniqid();
        $script = \App\Models\Subject::create(['name' => "خط {$tag}", 'slug' => "wt-s-{$tag}"]);
        $ethics = \App\Models\Subject::create(['name' => "اخلاق {$tag}", 'slug' => "wt-e-{$tag}"]);
        $persian = \App\Models\Language::create(['name' => "فارسی {$tag}", 'slug' => "wt-p-{$tag}"]);
        $arabic = \App\Models\Language::create(['name' => "عربی {$tag}", 'slug' => "wt-a-{$tag}"]);
        $work = $this->work();
        $edit = fn (string $field, string $value) => $this->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => $field, 'suggested_value' => $value]);

        // both rows have their button, an empty one in suggestion mode
        $this->actingAs($this->admin)->get(route('works.show', $work))->assertOk()
            ->assertSee('data-suggest-field="subject_summary"', false)->assertSee('data-suggest-field="language_summary"', false);

        // a name the site has is linked and counted; one it lacks is refused, so no second spelling of a subject is born
        $edit('subject_summary', "خوشنویسی {$tag}")->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->assertNull($work->fresh()->subject_summary);
        $edit('subject_summary', "خط {$tag}")->assertOk();
        $edit('language_summary', "فارسی {$tag} و عربی {$tag}")->assertOk();
        $work->refresh();
        $this->assertSame(["خط {$tag}", [$script->id]], [$work->subject_summary, $work->subjects()->pluck('subjects.id')->all()]);
        $this->assertEqualsCanonicalizing([$persian->id, $arabic->id], $work->languages()->pluck('languages.id')->all());
        $this->assertSame([1, 1, 1], [$script->fresh()->works_count, $persian->fresh()->works_count, $arabic->fresh()->works_count]);
        $this->get(route('works.show', $work))->assertOk()->assertSee(route('subjects.show', $script), false);

        // a corrected wording takes the old link away, and the rollback brings both back
        $edit('subject_summary', "اخلاق {$tag}")->assertOk();
        $this->assertSame([[$ethics->id], 0, 1], [$work->subjects()->pluck('subjects.id')->all(), $script->fresh()->works_count, $ethics->fresh()->works_count]);
        $log = AuditLog::where('auditable_type', Work::class)->where('auditable_id', $work->id)->where('action', 'verify')->latest('id')->first();
        $this->assertSame(['subjects' => [$script->id]], $log->old_values['term_links']);
        $this->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame(["خط {$tag}", [$script->id], 1, 0], [$work->fresh()->subject_summary, $work->subjects()->pluck('subjects.id')->all(), $script->fresh()->works_count, $ethics->fresh()->works_count]);

        // a researcher's suggestion goes the same way, and the reviewer approves it with the site's name
        $this->suggest($work, ['field_name' => 'language_summary', 'suggested_value' => 'پارسی', 'rationale_citation' => 'متن اثر'])->assertOk();
        $s = $this->pendingFor($work);
        $this->approve($s)->assertSessionHasErrors('applied_value');
        $this->approve($s, ['applied_value' => "فارسی {$tag}"])->assertRedirect('/admin/suggestions');
        $this->assertSame([[$persian->id], 0], [$work->languages()->pluck('languages.id')->all(), $arabic->fresh()->works_count]);

        // emptied, the links go too
        $edit('language_summary', '')->assertOk();
        $this->assertSame([null, 0, 0], [$work->fresh()->language_summary, $work->languages()->count(), $persian->fresh()->works_count]);
    }

    /**
     * Step 14.682: a subject, a language or a script is chosen from the site's list in the form; a name the list lacks
     * may be proposed, and the site gains it only when the reviewer says so.
     */
    public function test_a_subject_language_or_script_is_chosen_from_the_list_and_a_new_one_needs_the_reviewer()
    {
        $tag = uniqid();
        $fiqh = \App\Models\Subject::create(['name' => "فقه {$tag}", 'slug' => "vp-f-{$tag}"]);
        $usul = \App\Models\Subject::create(['name' => "اصول {$tag}", 'slug' => "vp-u-{$tag}"]);
        // the scripts' names are the cleaner's own, which other tests may have made
        $naskh = \App\Models\Script::firstOrCreate(['name' => 'نسخ'], ['slug' => "vp-n-{$tag}"]);
        $hadNastaliq = \App\Models\Script::where('name', 'نستعلیق')->exists();
        $work = $this->work(['subject_summary' => "اصول {$tag}، فقه {$tag}"]);
        DB::table('subject_work')->insert([['subject_id' => $fiqh->id, 'work_id' => $work->id], ['subject_id' => $usul->id, 'work_id' => $work->id]]);
        $created = $naskh->wasRecentlyCreated ? [$naskh] : [];

        try {
            // the form carries the list, and starts from the linked names in the wording's order
            // (the list comes when the picker opens, not with the page)
            $this->get(route('works.show', $work))->assertOk()->assertSee('x-data="vocabPicker()"', false)
                ->assertSee('subjects?locale=' . config('locales.default'), false);
            $this->getJson(route('suggestions.vocab', ['list' => 'subjects']))->assertOk()->assertJsonFragment(['name' => "فقه {$tag}", 'label' => "فقه {$tag}"]);
            $this->getJson('/fa/api/suggestions/vocab/people')->assertNotFound();
            $field = SuggestionRegistry::fieldOf($work, 'subject_summary');
            $this->assertSame("اصول {$tag}، فقه {$tag}", \App\Suggestions\Vocabularies::prefill($work, $field, $work->subject_summary));
            $this->assertSame(["تاریخ {$tag}"], \App\Suggestions\Vocabularies::unknown('subjects', "فقه {$tag}، تاریخ {$tag}"));

            // on an Arabic page the list shows the Arabic names, in their order without «ال», and still submits the Persian one
            $persian = \App\Models\Language::firstOrCreate(['name' => 'فارسی'], ['slug' => "vp-fa-{$tag}"]);
            $arabic = \App\Models\Language::firstOrCreate(['name' => 'عربی'], ['slug' => "vp-ar-{$tag}"]);
            $created = array_merge($created, array_filter([$persian, $arabic], fn ($l) => $l->wasRecentlyCreated));
            // a list loaded before the languages were made is forgotten (step 14.682: a test of another class, in one process)
            app()->setLocale('ar');
            $stale = \App\Suggestions\Vocabularies::options('languages');
            \App\Models\Language::firstOrCreate(['name' => "کردی {$tag}"], ['slug' => "vp-ku-{$tag}"]);
            $created[] = \App\Models\Language::where('name', "کردی {$tag}")->first();
            \App\Suggestions\Vocabularies::flush();
            $labels = array_column(\App\Suggestions\Vocabularies::options('languages'), 'label', 'name');
            $this->assertCount(count($stale) + 1, $labels);
            app()->setLocale(config('locales.default'));
            $this->assertSame(['العربية', 'الفارسية'], [$labels['عربی'], $labels['فارسی']]);
            $this->assertLessThan(array_search('فارسی', array_keys($labels)), array_search('عربی', array_keys($labels)));

            // a researcher proposes a subject the site lacks; the reviewer must say the site gains it
            $this->suggest($work, ['field_name' => 'subject_summary', 'suggested_value' => "فقه {$tag}، تاریخ {$tag}", 'rationale_citation' => 'متن اثر'])->assertOk();
            $s = $this->pendingFor($work);
            $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('data-new-terms', false)->assertSee('name="create_terms"', false);
            $this->approve($s)->assertSessionHasErrors('applied_value');
            $this->assertNull(\App\Models\Subject::where('name', "تاریخ {$tag}")->first());
            $this->approve($s, ['create_terms' => '1'])->assertRedirect('/admin/suggestions');
            $history = $created[] = \App\Models\Subject::where('name', "تاریخ {$tag}")->firstOrFail();
            $this->assertEqualsCanonicalizing([$fiqh->id, $history->id], $work->subjects()->pluck('subjects.id')->all());
            $this->assertSame([1, 0, null], [$history->fresh()->works_count, $usul->fresh()->works_count, $history->parent_id]);

            // a reviewer's own edit makes a new one only when the picker says it was chosen as new
            $edit = fn (array $data) => $this->postJson('/admin/suggestions/direct-edit', $data + ['type' => 'work', 'id' => $work->id, 'field_name' => 'language_summary']);
            $edit(['suggested_value' => "گیلکی {$tag}"])->assertStatus(422);
            $edit(['suggested_value' => "گیلکی {$tag}", 'create_terms' => '1'])->assertOk();
            $gilaki = $created[] = \App\Models\Language::where('name', "گیلکی {$tag}")->firstOrFail();
            $this->assertSame([$gilaki->id], $work->languages()->pluck('languages.id')->all());

            // a copy's approved «نوع خط» relinks its scripts, and the rollback puts the old links back
            $m = $this->manuscript(['script_names' => 'نستعلیق']);
            \App\Support\CopyScripts::sync($m, 'نستعلیق');
            $nastaliq = \App\Models\Script::where('name', 'نستعلیق')->firstOrFail();
            $this->suggest($m, ['field_name' => 'script_names', 'suggested_value' => 'نسخ و نستعلیق', 'rationale_citation' => 'ترقیمه'])->assertOk();
            $this->approve($this->pendingFor($m))->assertRedirect('/admin/suggestions');
            $this->assertEqualsCanonicalizing([$nastaliq->id, $naskh->id], array_column(\App\Support\CopyScripts::links($m->id), 'script_id'));
            $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->latest('id')->firstOrFail();
            $this->assertSame([['script_id' => $nastaliq->id, 'is_primary' => true]], $log->old_values['script_links']);
            $this->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
            $this->assertSame([['script_id' => $nastaliq->id, 'is_primary' => true]], \App\Support\CopyScripts::links($m->id));
            $this->assertSame('نستعلیق', $m->fresh()->script_names);
        } finally {
            DB::table('subject_work')->where('work_id', $work->id)->delete();
            DB::table('language_work')->where('work_id', $work->id)->delete();
            if (isset($m)) {
                DB::table('manuscript_script')->where('manuscript_id', $m->id)->delete();
            }
            if (! $hadNastaliq) {
                \App\Models\Script::where('name', 'نستعلیق')->delete();
            }
            foreach ([$fiqh, $usul, ...$created] as $term) {
                $term->delete();
            }
        }
    }

    /** Step 14.244: the page count and the place in the volume are corrected like the leaf count, and a sync keeps them. */
    public function test_pages_and_the_place_in_the_volume_are_corrected_and_kept_by_the_extent_sync()
    {
        $m = $this->manuscript(['pages' => 12, 'extent_raw' => '12ص (1-12)', 'range_from' => '1', 'range_to' => '12', 'range_from_number' => 1, 'range_to_number' => 12,
            'raw_text' => "1. تهران؛ ملی؛ شماره نسخه: 1/1\nخط: نستعلیق، بی‌کا؛ کاغذ: دولت آبادی، 12ص (1-12)، 15 سطر [ف: 6-601]"]);
        $this->actingAs($this->admin)->get(route('manuscripts.show', $m))->assertOk()->assertSee('تعداد صفحه')->assertSee('جای نسخه در مجموعه')
            // step 14.317: a copy counted in pages alone has its count on the main row, and buttons for the other two
            ->assertSee('data-suggest-field="pages"', false)->assertSee('data-suggest-field="folios"', false)->assertSee('data-suggest-field="range_from"', false);
        // ...and a reviewer empties a count that the catalogue got wrong, at once
        $counted = $this->manuscript(['pages' => 12, 'folios' => 6]);
        $this->get(route('manuscripts.show', $counted))->assertOk()->assertSee('data-suggest-field="pages"', false)->assertSee('data-suggest-field="range_from"', false);
        $this->postJson('/admin/suggestions/direct-edit', ['type' => 'manuscript', 'id' => $counted->id, 'field_name' => 'pages', 'suggested_value' => ''])->assertOk();
        $this->assertSame([6, null], [$counted->fresh()->folios, $counted->fresh()->pages]);

        $this->suggest($m, ['field_name' => 'range_from', 'suggested_value' => 'برگ ۲ تا ۷', 'rationale_citation' => 'خود نسخه'])->assertOk();
        $s = $this->pendingFor($m);
        $this->assertSame('1–12', $s->current_value);
        $this->approve($s, ['applied_value' => 'نامعلوم'])->assertSessionHasErrors('applied_value');
        $this->approve($s)->assertRedirect('/admin/suggestions');
        $this->assertSame(['2', '7', 2, 7], array_values($m->fresh()->only(['range_from', 'range_to', 'range_from_number', 'range_to_number'])));

        $this->suggest($m, ['field_name' => 'folios', 'suggested_value' => '6', 'rationale_citation' => 'خود نسخه'])->assertOk();
        $this->approve($this->pendingFor($m))->assertRedirect('/admin/suggestions');
        $this->suggest($m, ['field_name' => 'pages', 'suggested_value' => '14', 'rationale_citation' => 'خود نسخه'])->assertOk();
        $this->approve($this->pendingFor($m), ['applied_value' => ''])->assertRedirect('/admin/suggestions');
        $m->refresh();
        $this->assertSame([6, null], [$m->folios, $m->pages]);
        $this->assertSame('۶ برگ (۲–۷)', $m->extentLabel());
        $this->assertSame('برگ‌های ۲ تا ۷', $m->rangeLabel());

        // fahares:fill-extents reads «12ص (1-12)» again from the text and leaves the reviewed columns alone
        $row = \App\Support\EntryColumns::query('manuscripts', ['id', 'folios', 'pages', 'extent_raw', 'range_from', 'range_to', 'range_from_number', 'range_to_number', 'raw_text'])->where('manuscripts.id', $m->id)->first();
        $columns = \App\Support\CopyExtent::columns($row, \App\Suggestions\ProtectedColumns::for(Manuscript::class))['columns'];
        $this->assertEquals(\App\Support\CopyExtent::stored($row), $columns);

        $this->assertSame(['34پ', '43ر', 34, 43], \App\Support\CopyExtent::parseRange('۳۴پ–۴۳ر'));
        $this->assertSame(['271', '271', 271, 271], \App\Support\CopyExtent::parseRange('271'));
        $this->assertNull(\App\Support\CopyExtent::parseRange('برگ ۱ برگ ۲ تا ۷'));
    }

    public function test_merging_a_duplicate_manuscript()
    {
        $scribe = $this->person('کاتب نسخۀ تکراری');
        $kept = $this->manuscript(['shelfmark' => '۱۲۳']);
        $dup = $this->manuscript(['copy_date_raw' => '۱۰۹۵ق', 'scribe_id' => $scribe->id, 'scribe_name' => $scribe->name]);
        $this->removedManuscripts[] = $dup->id;
        $this->suggest($dup, ['field_name' => 'folios', 'suggested_value' => '۱۰', 'rationale_citation' => 'شمارش'])->assertOk();
        $open = $this->pendingFor($dup);

        $this->relate($dup, 'duplicate', $kept)->assertOk();
        $this->approve($this->pendingFor($dup))->assertRedirect('/admin/suggestions');

        $this->assertNull(Manuscript::find($dup->id));
        $this->assertSame($kept->id, EntityRedirect::resolveTargetId('manuscripts', $dup->id));
        $kept->refresh();
        $this->assertSame('۱۰۹۵ق', $kept->copy_date_raw);
        $this->assertSame(1095, $kept->copy_date_hijri_year);
        $this->assertSame($scribe->id, $kept->scribe_id);
        $this->assertSame(1, $scribe->fresh()->manuscripts_count);
        $this->assertSame($kept->id, $open->fresh()->suggestable_id, 'open suggestions follow the kept record');
        $this->assertSame(0, $dup->work->fresh()->manuscripts_count);

        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $kept->id)->where('action', 'merge')->sole();
        $this->assertSame($dup->id, $log->old_values['source_snapshot']['attributes']['id']);
    }

    public function test_merging_a_duplicate_work_keeping_the_suggesting_record()
    {
        $kept = $this->work(['primary_title' => 'عنوان ماندنی ' . $this->tag]);
        $dup = $this->work(['primary_title' => 'عنوان تکراری ' . $this->tag, 'composition_date_raw' => '۹۰۰ق']);
        $same = $this->manuscript(['work_id' => $kept->id, 'city' => 'قم', 'library' => 'مرعشی', 'shelfmark' => '۵۵']);
        $copy = $this->manuscript(['work_id' => $dup->id, 'city' => 'قم', 'library' => 'مرعشی', 'shelfmark' => '۵۵', 'folios' => 80]);
        $other = $this->manuscript(['work_id' => $dup->id, 'city' => 'قم', 'library' => 'مرعشی', 'shelfmark' => '۵۶']);
        $this->removedManuscripts[] = $copy->id;

        // Suggested on the record that should stay; the reviewer keeps it instead of the target
        $this->relate($kept, 'duplicate', $dup)->assertOk();
        $this->approve($this->pendingFor($kept), ['keep' => 'source'])->assertRedirect('/admin/suggestions');

        $this->assertNull(Work::find($dup->id));
        $this->assertSame($kept->id, EntityRedirect::resolveTargetId('works', $dup->id));
        $this->assertSame($kept->id, $other->fresh()->work_id);
        $this->assertNull(Manuscript::find($copy->id), 'the identical copy is folded into the kept one');
        $this->assertSame(80, $same->fresh()->folios);
        $kept->refresh();
        $this->assertSame(2, $kept->manuscripts_count);
        $this->assertSame(900, $kept->composition_year_hijri);
        $this->assertContains('عنوان تکراری ' . $this->tag, array_column($kept->alternative_titles, 'title'));
    }

    public function test_person_duplicates_close_through_the_merge_tool()
    {
        $a = $this->person('شخص یکم');
        $b = $this->person('شخص دوم');
        $this->relate($a, 'duplicate', $b)->assertOk();
        $s = $this->pendingFor($a);

        $this->approve($s)->assertStatus(422);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('suggestion_id=' . $s->id, false);

        $this->actingAs($this->admin)->post('/admin/people/merge', ['source_id' => $a->id, 'target_id' => $b->id, 'suggestion_id' => $s->id])->assertRedirect();
        $s->refresh();
        $this->assertSame('approved', $s->status);
        $this->assertSame(['applied' => true, 'kept_id' => $b->id, 'removed_id' => $a->id], $s->resolution);

        $log = AuditLog::where('auditable_type', Person::class)->where('auditable_id', $b->id)->where('action', 'merge')->sole();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame('pending', $s->fresh()->status);
        AuditLog::where('auditable_type', Person::class)->whereIn('auditable_id', [$a->id, $b->id])->delete();
    }

    public function test_credit_needs_consent_and_shows_only_once_approved()
    {
        $m = $this->manuscript(['copy_date_raw' => 'احتمالاً ۸۹۷', 'copy_date_hijri_year' => 897]);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمۀ نسخه', 'guest_name' => 'بی‌نام آزمون'])->assertOk();
        $this->suggest($m, ['field_name' => 'folios', 'suggested_value' => '25', 'rationale_citation' => 'شمارش برگ‌ها', 'credit_name' => '  پژوهشگر آزمون  '])->assertOk();
        [$anonymous, $credited] = FieldSuggestion::where('suggestable_id', $m->id)->orderBy('id')->get()->all();
        $this->assertNull($anonymous->credit_name);
        $this->assertSame('پژوهشگر آزمون', $credited->credit_name);

        // Pending suggestions are never shown
        $this->get(route('manuscripts.show', $m))->assertOk()->assertDontSee('suggestion-readings', false)
            // The parsed year repeats the catalog text, so it is not shown again in brackets
            ->assertDontSee('(897 هـ.ق)');

        $this->approve($anonymous, ['applied_value' => 'هرات']);
        $this->approve($credited, ['applied_value' => '25']);
        $this->assertSame('adopted', $credited->fresh()->standing);
        $this->assertSame('25', $credited->fresh()->applied_value);
        $this->get(route('manuscripts.show', $m))->assertOk()
            ->assertSee('id="suggestion-readings"', false)
            ->assertSee('اصلاح به پیشنهاد پژوهشگر آزمون')
            ->assertSee('شمارش برگ‌ها')
            ->assertSee('یکی از پژوهشگران')
            ->assertDontSee('بی‌نام آزمون');

        // The reviewer can add a name later, once the submitter agrees, or take it down again
        $this->actingAs($this->admin)->post("/admin/suggestions/{$anonymous->id}/credit", ['credit_name' => 'نام تازه'])->assertSessionHas('success');
        $this->post("/admin/suggestions/{$credited->id}/credit", ['credit_name' => ''])->assertSessionHas('success');
        $this->assertSame('نام تازه', $anonymous->fresh()->credit_name);
        $this->assertNull($credited->fresh()->credit_name);
        $this->get(route('manuscripts.show', $m))->assertSee('نام تازه')->assertDontSee('پژوهشگر آزمون');
    }

    public function test_adopting_a_new_reading_demotes_the_previous_one()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه', 'credit_name' => 'نخستین'])->assertOk();
        $first = $this->pendingFor($m);
        $this->approve($first, ['applied_value' => 'هرات', 'outcome' => 'adopt']);

        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'مشهد', 'rationale_citation' => 'ترقیمۀ رسالۀ دیگر', 'credit_name' => 'دومین'])->assertOk();
        $second = $this->pendingFor($m);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$second->id}")->assertOk()->assertSee('این فیلد مقدار منتخب دارد');

        // The previous adopted reading must be given a standing, and the preference explained
        $this->approve($second, ['applied_value' => 'مشهد', 'outcome' => 'adopt'])->assertSessionHasErrors('previous_standing');
        $this->approve($second, ['applied_value' => 'مشهد', 'outcome' => 'adopt', 'previous_standing' => 'superseded'])->assertSessionHasErrors('public_note');
        $this->assertSame('pending', $second->fresh()->status);

        $this->approve($second, ['applied_value' => 'مشهد', 'outcome' => 'adopt', 'previous_standing' => 'superseded', 'public_note' => 'ترقیمۀ رسالۀ دیگر روشن‌تر است'])->assertRedirect('/admin/suggestions');
        $this->assertSame('مشهد', $m->fresh()->copy_place);
        $this->assertSame('superseded', $first->fresh()->standing);
        $this->assertSame($second->id, $first->fresh()->superseded_by);

        $this->get(route('manuscripts.show', $m))->assertOk()
            ->assertSee('سابقۀ اصلاحات (1)')
            ->assertSee('جای خود را به قول «مشهد» داد')
            ->assertSee('ترقیمۀ رسالۀ دیگر روشن‌تر است')
            // The catalog's own value is a reading too: «تبریز» beside «مشهد»
            ->assertSee('ضبط فهرست پیش از اصلاح')
            ->assertSee('۲ قول');

        // Rolling the approval back restores the demoted reading
        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->where('action', 'verify')->latest('id')->first();
        $this->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame('adopted', $first->fresh()->standing);
        $this->assertNull($first->fresh()->superseded_by);
        $this->assertSame('pending', $second->fresh()->status);
        $this->assertNull($second->fresh()->standing);
    }

    public function test_alternative_readings_stay_beside_the_record_and_can_be_adopted()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'شیراز', 'rationale_citation' => 'فهرست دیگر', 'credit_name' => 'قائل دیگر'])->assertOk();
        $alt = $this->pendingFor($m);

        $this->approve($alt, ['applied_value' => 'شیراز', 'outcome' => 'alternative'])->assertSessionHasErrors('public_note');
        $this->approve($alt, ['applied_value' => 'شیراز', 'outcome' => 'alternative', 'public_note' => 'مستند فهرست چاپی قوی‌تر است'])->assertRedirect('/admin/suggestions');
        $this->assertSame('تبریز', $m->fresh()->copy_place);
        $this->assertSame('alternative', $alt->fresh()->standing);
        $this->assertSame(0, ScholarlyAnnotation::where('suggestion_id', $alt->id)->count());

        $this->get(route('manuscripts.show', $m))->assertOk()
            ->assertSee('ضبط فعلی (فهرست)')->assertSee('قول دیگر')->assertSee('شیراز')
            ->assertSee('مستند فهرست چاپی قوی‌تر است')->assertSee('۲ قول');

        // Later evidence: the alternative is adopted from the same desk, and a rollback returns it to alternative
        $this->actingAs($this->admin)->get("/admin/suggestions/{$alt->id}")->assertOk()->assertSee('انتخاب این «قول دیگر» به‌عنوان مقدار منتخب');
        $this->approve($alt, ['applied_value' => 'شیراز'])->assertRedirect('/admin/suggestions');
        $this->assertSame('شیراز', $m->fresh()->copy_place);
        $this->assertSame('adopted', $alt->fresh()->standing);
        $this->assertSame('مستند فهرست چاپی قوی‌تر است', $alt->fresh()->public_note);

        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->where('action', 'verify')->latest('id')->first();
        $this->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame('تبریز', $m->fresh()->copy_place);
        $this->assertSame('approved', $alt->fresh()->status);
        $this->assertSame('alternative', $alt->fresh()->standing);
    }

    public function test_a_mistaken_rejection_returns_to_the_queue()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه'])->assertOk();
        $s = $this->pendingFor($m);
        $this->actingAs($this->admin)->post("/admin/suggestions/{$s->id}/reopen")->assertStatus(409);

        $this->post("/admin/suggestions/{$s->id}/reject", ['public_note' => 'مستند ناکافی', 'admin_notes' => 'اشتباه'])->assertRedirect('/admin/suggestions');
        $this->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('لغو رد و بازگشت به صف داوری');

        $this->post("/admin/suggestions/{$s->id}/reopen")->assertRedirect("/admin/suggestions/{$s->id}")->assertSessionHas('success');
        $s->refresh();
        $this->assertSame('pending', $s->status);
        $this->assertNull($s->public_note);
        $this->assertNull($s->reviewed_at);
        // the rejection, then its reopen (step 14.611: a rejection is logged too)
        $logs = AuditLog::where('auditable_type', FieldSuggestion::class)->where('auditable_id', $s->id)->orderBy('id')->get();
        $this->assertSame(['reject', 'reopen'], $logs->pluck('action')->all());
        $this->assertSame('rejected', $logs[1]->old_values['status']);

        // Reviewed again, now approved
        $this->approve($s, ['applied_value' => 'هرات', 'outcome' => 'adopt'])->assertRedirect('/admin/suggestions');
        $this->assertSame('هرات', $m->fresh()->copy_place);
    }

    public function test_a_mistaken_approval_is_undone_from_the_suggestion_page()
    {
        $old = $this->person('کاتب پیشین');
        $new = $this->person('کاتب تازه');
        $m = $this->manuscript(['scribe_id' => $old->id, 'scribe_name' => $old->name]);
        $old->recountContributions();
        $this->suggest($m, ['field_name' => 'scribe_name', 'suggested_value' => $new->name, 'rationale_citation' => 'ترقیمه', 'person_id' => $new->id])->assertOk();
        $s = $this->pendingFor($m);
        $this->approve($s, ['person_pick' => 'p:' . $new->id])->assertRedirect('/admin/suggestions');
        $this->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('لغو تأیید و بازگشت به صف داوری');

        $this->post("/admin/suggestions/{$s->id}/reopen")->assertSessionHas('success');
        $this->assertSame($old->id, $m->fresh()->scribe_id);
        $this->assertSame(1, $old->fresh()->manuscripts_count);
        $this->assertSame(0, $new->fresh()->manuscripts_count);
        $this->assertSame('pending', $s->fresh()->status);

        // The audit log refuses to undo the same approval a second time
        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->where('action', 'verify')->sole();
        $this->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('error');
        $this->assertSame($old->id, $m->fresh()->scribe_id);
    }

    public function test_undoing_an_approval_waits_for_later_changes_to_the_same_field()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه'])->assertOk();
        $first = $this->pendingFor($m);
        $this->approve($first, ['applied_value' => 'هرات', 'outcome' => 'adopt']);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'مشهد', 'rationale_citation' => 'ترقیمۀ دیگر'])->assertOk();
        $second = $this->pendingFor($m);
        $this->approve($second, ['applied_value' => 'مشهد', 'outcome' => 'adopt', 'previous_standing' => 'superseded', 'public_note' => 'روشن‌تر است']);

        // The first approval cannot be undone over the second
        $this->post("/admin/suggestions/{$first->id}/reopen")->assertSessionHas('error');
        $this->assertSame('مشهد', $m->fresh()->copy_place);
        $this->assertSame('approved', $first->fresh()->status);

        $this->post("/admin/suggestions/{$second->id}/reopen")->assertSessionHas('success');
        $this->assertSame('هرات', $m->fresh()->copy_place);
        $this->assertSame('adopted', $first->fresh()->standing);
        $this->post("/admin/suggestions/{$first->id}/reopen")->assertSessionHas('success');
        $this->assertSame('تبریز', $m->fresh()->copy_place);
        $this->assertSame('pending', $first->fresh()->status);
    }

    public function test_taking_back_an_adopted_alternative_keeps_it_an_alternative()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'شیراز', 'rationale_citation' => 'فهرست دیگر'])->assertOk();
        $alt = $this->pendingFor($m);
        $this->approve($alt, ['applied_value' => 'شیراز', 'outcome' => 'alternative', 'public_note' => 'مستند فهرست چاپی قوی‌تر است']);
        $this->approve($alt, ['applied_value' => 'شیراز']);
        $this->assertSame('شیراز', $m->fresh()->copy_place);
        $this->get("/admin/suggestions/{$alt->id}")->assertOk()->assertSee('بازگرداندن به «قول دیگر»');

        $this->post("/admin/suggestions/{$alt->id}/reopen")->assertSessionHas('success');
        $this->assertSame('تبریز', $m->fresh()->copy_place);
        $this->assertSame('approved', $alt->fresh()->status);
        $this->assertSame('alternative', $alt->fresh()->standing);

        // Once more: the alternative itself goes back to the queue
        $this->post("/admin/suggestions/{$alt->id}/reopen")->assertSessionHas('success');
        $this->assertSame('pending', $alt->fresh()->status);
        $this->assertNull($alt->fresh()->standing);
        $this->assertSame('تبریز', $m->fresh()->copy_place);
    }

    public function test_edits_fix_values_without_becoming_readings()
    {
        $m = $this->manuscript(['copy_place' => 'تبریز']);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه', 'credit_name' => 'قائل'])->assertOk();
        $reading = $this->pendingFor($m);
        $this->approve($reading, ['applied_value' => 'هرات کهن', 'outcome' => 'adopt']);

        // A user's typo report, approved as an edit, also fixes the adopted reading's value
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات کهنه', 'rationale_citation' => 'غلط تایپی', 'credit_name' => 'ویراستار'])->assertOk();
        $edit = $this->pendingFor($m);
        $this->approve($edit, ['applied_value' => 'هرات کهنه', 'outcome' => 'ocr_fix']);
        $this->assertSame('edit', $edit->fresh()->standing);
        $this->assertSame('هرات کهنه', $m->fresh()->copy_place);
        $this->assertSame('هرات کهنه', $reading->fresh()->applied_value);

        $this->get(route('manuscripts.show', $m))->assertOk()
            ->assertSee('ویرایش به پیشنهاد')->assertSee('ویراستار')
            // The catalog value and the adopted reading; the edit is not a third
            ->assertSee('۲ قول')->assertDontSee('۳ قول');

        // A reviewer's direct edit: reviewers only, no suggestion, logged, and its rollback leaves suggestions alone
        $this->post('/logout');
        $direct = ['type' => 'manuscript', 'id' => $m->id, 'field_name' => 'copy_place', 'suggested_value' => 'هرات کهنهٔ'];
        $this->postJson('/admin/suggestions/direct-edit', $direct)->assertUnauthorized();
        $before = FieldSuggestion::where('suggestable_id', $m->id)->count();
        $this->actingAs($this->admin)->postJson('/admin/suggestions/direct-edit', $direct)->assertOk();
        $this->assertSame('هرات کهنهٔ', $m->fresh()->copy_place);
        $this->assertSame('هرات کهنهٔ', $reading->fresh()->applied_value);
        $this->assertSame($before, FieldSuggestion::where('suggestable_id', $m->id)->count());

        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $m->id)->where('action', 'verify')->latest('id')->first();
        $this->assertTrue($log->new_values['direct_edit']);
        $this->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame('هرات کهنه', $m->fresh()->copy_place);
        $this->assertSame('هرات کهنه', $reading->fresh()->applied_value);
        $this->assertSame('approved', $edit->fresh()->status);
    }

    public function test_users_see_and_manage_their_own_suggestions()
    {
        $user = $this->researcher('test-researcher@fahares.net');
        $other = User::firstOrCreate(['email' => 'test-other@fahares.net'], ['name' => 'دیگری', 'password' => 'password123', 'role' => 'user']);
        $m = $this->manuscript();

        $this->actingAs($user);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه'])->assertOk();
        $mine = $this->pendingFor($m);
        $this->actingAs($other);
        $this->suggest($m, ['field_name' => 'folios', 'suggested_value' => '30', 'rationale_citation' => 'شمارش'])->assertOk();
        $theirs = $this->pendingFor($m);

        $this->post('/logout');
        $this->get('/fa/my/suggestions')->assertRedirect('/fa/login');

        $this->approve($mine, ['applied_value' => 'هرات', 'outcome' => 'adopt', 'public_note' => 'سپاس از دقت شما']);
        $this->actingAs($user)->get('/fa/my/suggestions')->assertOk()
            ->assertSee('مقدار منتخب')->assertSee('سپاس از دقت شما')->assertSee('هرات')
            ->assertDontSee('شمارش');

        $this->post("/my/suggestions/{$mine->id}/credit", ['credit_name' => 'دکتر آزمون'])->assertSessionHas('success');
        $this->assertSame('دکتر آزمون', $mine->fresh()->credit_name);
        $this->post("/my/suggestions/{$theirs->id}/credit", ['credit_name' => 'ربوده'])->assertForbidden();
        $this->assertNull($theirs->fresh()->credit_name);

        User::whereIn('id', [$user->id, $other->id])->delete();
    }

    public function test_corpus_syncs_keep_columns_fixed_by_reviewed_corrections()
    {
        $work = $this->work(['print_info' => 'چاپ فهرست']);
        $this->suggest($work, ['field_name' => 'print_info', 'suggested_value' => 'چاپ تهران ۱۳۲۰', 'rationale_citation' => 'شناسنامۀ چاپ'])->assertOk();
        $this->approve($this->pendingFor($work), ['applied_value' => 'چاپ تهران ۱۳۲۰', 'outcome' => 'adopt']);
        // A reviewer's direct edit is protected too
        $this->actingAs($this->admin)->postJson('/admin/suggestions/direct-edit', ['type' => 'work', 'id' => $work->id, 'field_name' => 'dedication', 'suggested_value' => 'به نام شاه'])->assertOk();

        $guard = \App\Suggestions\ProtectedColumns::for(Work::class);
        $payload = $guard->strip($work->id, ['print_info' => 'از پیکره', 'dedication' => 'از پیکره', 'raw_text' => 'متن تازه']);
        $this->assertSame(['raw_text' => 'متن تازه'], $payload);
        $this->assertSame(['print_info', 'dedication'], $guard->skipped()[$work->id]);
        $this->assertSame(['raw_text' => 'x'], $guard->strip($work->id + 1000000, ['raw_text' => 'x']));
        AuditLog::where('auditable_type', Work::class)->where('auditable_id', $work->id)->delete();
    }

    protected function researcher(string $email, string $role = 'user'): User
    {
        $user = User::firstOrCreate(['email' => $email], ['name' => 'آزمونگر ' . $role, 'password' => 'password123', 'role' => $role]);
        $user->forceFill(['role' => $role, 'email_verified_at' => $user->email_verified_at ?? now()])->save();

        return $user;
    }

    public function test_reviewers_are_notified_of_new_suggestions_by_their_preferences()
    {
        \Illuminate\Support\Facades\Notification::fake();
        config(['notifications.telegram.reviewers_chat_id' => '-100123']);
        $editor = $this->researcher('test-editor@fahares.net', 'editor');
        \App\Notifications\NotificationPreferences::set($editor, 'suggestion.submitted', 'mail', false);
        $m = $this->manuscript();

        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه'])->assertOk();

        $sent = \App\Notifications\SuggestionSubmitted::class;
        \Illuminate\Support\Facades\Notification::assertSentTo($this->admin, $sent, fn ($n, $channels) => $channels === ['database', 'mail']);
        \Illuminate\Support\Facades\Notification::assertSentTo($editor, $sent, fn ($n, $channels) => $channels === ['database']);
        \Illuminate\Support\Facades\Notification::assertSentOnDemand($sent, fn ($n, $channels, $notifiable) => ($notifiable->routes['telegram'] ?? null) === '-100123');

        // A reviewer's own suggestion does not notify them
        \Illuminate\Support\Facades\Notification::fake();
        $this->actingAs($this->admin);
        $this->suggest($m, ['field_name' => 'folios', 'suggested_value' => '12', 'rationale_citation' => 'شمارش'])->assertOk();
        \Illuminate\Support\Facades\Notification::assertNotSentTo($this->admin, $sent);

        $editor->delete();
    }

    public function test_submitters_hear_the_outcome_and_demoted_readings_are_reported()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $user = $this->researcher('test-submitter@fahares.net');
        $m = $this->manuscript();
        $this->actingAs($user);
        $this->suggest($m, ['field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه'])->assertOk();
        $first = $this->pendingFor($m);
        $this->post('/logout');
        $this->approve($first, ['applied_value' => 'هرات', 'outcome' => 'adopt']);

        $reviewed = \App\Notifications\SuggestionReviewed::class;
        \Illuminate\Support\Facades\Notification::assertSentTo($user, $reviewed, fn ($n) => $n->event === 'reviewed' && $n->suggestion->is($first));

        // A guest who opted in, before guests stopped suggesting (backlog item 76), hears by email; one who did not hears nothing
        $this->post('/logout');
        $legacy = ['suggestable_type' => Manuscript::class, 'suggestable_id' => $m->id, 'kind' => 'field', 'status' => 'pending', 'guest_name' => 'پژوهشگر مهمان'];
        $second = FieldSuggestion::create($legacy + ['field_name' => 'copy_place', 'current_value' => 'هرات', 'suggested_value' => 'مشهد', 'rationale_citation' => 'ترقیمۀ دیگر', 'guest_email' => 'guest-yes@example.com', 'notify_submitter' => true]);
        $silent = FieldSuggestion::create($legacy + ['field_name' => 'folios', 'suggested_value' => '9', 'rationale_citation' => 'شمارش', 'guest_email' => 'guest-no@example.com', 'notify_submitter' => false]);

        $this->approve($second, ['applied_value' => 'مشهد', 'outcome' => 'adopt', 'previous_standing' => 'alternative', 'public_note' => 'ترقیمۀ دوم روشن‌تر است']);
        $this->post("/admin/suggestions/{$silent->id}/reject", ['public_note' => 'نادرست']);

        \Illuminate\Support\Facades\Notification::assertSentOnDemand($reviewed, fn ($n, $channels, $notifiable) => ($notifiable->routes['mail'] ?? null) === 'guest-yes@example.com');
        \Illuminate\Support\Facades\Notification::assertNotSentTo(new \Illuminate\Notifications\AnonymousNotifiable, $reviewed, fn ($n, $c, $notifiable) => ($notifiable->routes['mail'] ?? null) === 'guest-no@example.com');
        // The first submitter learns their reading became an alternative, with the reviewer's reason
        \Illuminate\Support\Facades\Notification::assertSentTo($user, $reviewed, function ($n) use ($user, $first) {
            $lines = $n->toArray($user)['body'];

            return $n->event === 'demoted' && $n->suggestion->is($first) && str_contains($lines, 'ترقیمۀ دوم روشن‌تر است');
        });

        $user->delete();
    }

    public function test_notification_pages_settings_and_unsubscribe()
    {
        $user = $this->researcher('test-notified@fahares.net');
        $m = $this->manuscript();
        $s = FieldSuggestion::create(['suggestable_type' => Manuscript::class, 'suggestable_id' => $m->id, 'kind' => 'field', 'field_name' => 'copy_place', 'suggested_value' => 'هرات', 'status' => 'rejected', 'public_note' => 'مستند کافی نبود', 'user_id' => $user->id]);

        // Mail renders right-to-left with an unsubscribe link; database notifications are listed and then read
        $mail = (new \App\Notifications\SuggestionReviewed($s))->toMail($user)->render();
        $this->assertStringContainsString('dir="rtl"', (string) $mail);
        $this->assertStringContainsString('notifications/unsubscribe', (string) $mail);

        $user->notify(new \App\Notifications\SuggestionReviewed($s));
        $this->assertSame(1, $user->unreadNotifications()->count());
        $this->actingAs($user)->get('/fa/notifications')->assertOk()->assertSee('پذیرفته نشد')->assertSee('مستند کافی نبود');
        $this->assertSame(0, $user->unreadNotifications()->count());

        $this->get('/fa/settings/notifications')->assertOk()->assertSee('نتیجۀ داوری پیشنهادهای من')->assertDontSee('پیشنهاد اصلاحی تازه برای داوری');
        $this->post('/settings/notifications', ['enabled' => ['suggestion.reviewed' => ['database' => 1]]])->assertSessionHas('success');
        $this->assertSame(['database'], \App\Notifications\NotificationPreferences::channelsFor($user, 'suggestion.reviewed'));

        $this->post('/logout');
        $url = \Illuminate\Support\Facades\URL::signedRoute('notifications.unsubscribe', ['user' => $user->id, 'type' => 'suggestion.reviewed', 'channel' => 'database']);
        $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
        $this->get($url)->assertOk()->assertSee('اشتراک لغو شد');
        $this->assertSame([], \App\Notifications\NotificationPreferences::channelsFor($user, 'suggestion.reviewed'));

        $user->notifications()->delete();
        $user->delete();
    }

    public function test_verified_email_claims_earlier_guest_suggestions()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $m = $this->manuscript();
        // Sent as a guest before suggestions needed an account (backlog item 76)
        $guest = FieldSuggestion::create(['suggestable_type' => Manuscript::class, 'suggestable_id' => $m->id, 'kind' => 'field', 'field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه', 'status' => 'pending', 'guest_name' => 'پژوهشگر مهمان', 'guest_email' => 'Claimer@Example.com']);

        // Registering sends the verification link but claims nothing: anyone can type someone else's email
        $this->post('/register', $this->openedForm() + ['name' => 'مدعی', 'email' => 'claimer@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertRedirect();
        $user = User::where('email', 'claimer@example.com')->firstOrFail();
        \Illuminate\Support\Facades\Notification::assertSentTo($user, \Illuminate\Auth\Notifications\VerifyEmail::class);
        $this->assertNull($guest->fresh()->user_id);
        $this->get('/fa/my/suggestions')->assertSee('ایمیل حساب شما هنوز تأیید نشده است');

        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get($url)->assertRedirect('/fa/my/suggestions')->assertSessionHas('success', fn ($m) => str_contains($m, '۱ پیشنهادی'));
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertSame($user->id, $guest->fresh()->user_id);
        $this->get('/fa/my/suggestions')->assertSee('هرات')->assertDontSee('ایمیل حساب شما هنوز تأیید نشده است');

        $user->delete();
    }

    protected function fakeGoogle(string $id, string $email, ?bool $verified = true): void
    {
        config(['services.google.client_id' => 'test-client', 'services.google.client_secret' => 'x']);
        $google = (new \Laravel\Socialite\Two\User)->setRaw(['email_verified' => $verified])->map(['id' => $id, 'name' => 'کاربر گوگل', 'email' => $email]);
        $provider = \Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('user')->andReturn($google);
        // A fresh factory each time, so a later call replaces the earlier Google user
        $factory = \Mockery::mock(\Laravel\Socialite\Contracts\Factory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);
        \Laravel\Socialite\Facades\Socialite::swap($factory);
    }

    public function test_google_sign_in_creates_or_links_accounts()
    {
        $m = $this->manuscript();
        $guest = FieldSuggestion::create(['suggestable_type' => Manuscript::class, 'suggestable_id' => $m->id, 'kind' => 'field', 'field_name' => 'copy_place', 'suggested_value' => 'هرات', 'rationale_citation' => 'ترقیمه', 'status' => 'pending', 'guest_name' => 'پژوهشگر مهمان', 'guest_email' => 'g-new@example.com']);

        // The button only appears once a Google client is configured
        config(['services.google.client_id' => null]);
        $this->get('/fa/login')->assertOk()->assertDontSee('ورود با حساب گوگل');
        $this->get('/auth/google')->assertNotFound();

        // A new Google account: created, verified, signed in, and its guest suggestions claimed
        $this->fakeGoogle('g-111', 'G-New@example.com');
        $this->get('/fa/login')->assertSee('ورود با حساب گوگل');
        $this->get('/auth/google/callback')->assertRedirect()->assertSessionHas('success');
        $created = User::where('email', 'g-new@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($created);
        $this->assertSame('g-111', $created->google_id);
        $this->assertTrue($created->hasVerifiedEmail());
        $this->assertSame($created->id, $guest->fresh()->user_id);

        // An existing account with the same email is linked, not duplicated
        $this->post('/logout');
        $existing = $this->researcher('g-old@example.com');
        $this->fakeGoogle('g-222', 'g-old@example.com');
        $this->get('/auth/google/callback')->assertRedirect();
        $this->assertSame('g-222', $existing->fresh()->google_id);
        $this->assertSame(1, User::where('email', 'g-old@example.com')->count());

        // A Google account without a verified email is refused
        $this->post('/logout');
        $this->fakeGoogle('g-333', 'g-unverified@example.com', false);
        $this->get('/auth/google/callback')->assertRedirect('/fa/login');
        $this->assertGuest();
        $this->assertSame(0, User::where('email', 'g-unverified@example.com')->count());

        User::whereIn('email', ['g-new@example.com', 'g-old@example.com'])->delete();
    }

    public function test_forgotten_password_is_reset_by_email_link()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $user = $this->researcher('test-forgot@fahares.net');
        $this->get('/fa/login')->assertSee('گذرواژه را فراموش کرده‌اید؟');

        // The same answer for unknown addresses, so the form does not reveal who has an account
        $this->post('/forgot-password', ['email' => 'nobody-here@example.com'])->assertSessionHas('success');
        $this->post('/forgot-password', ['email' => 'Test-Forgot@fahares.net'])->assertSessionHas('success');

        $token = null;
        \Illuminate\Support\Facades\Notification::assertSentTo($user, \Illuminate\Auth\Notifications\ResetPassword::class, function ($n) use (&$token, $user) {
            $token = $n->token;

            return str_contains((string) $n->toMail($user)->render(), 'dir="rtl"');
        });

        $this->post('/reset-password', ['token' => 'wrong', 'email' => $user->email, 'password' => 'newpassword9', 'password_confirmation' => 'newpassword9'])->assertSessionHasErrors('email');
        $this->get("/fa/reset-password/{$token}?email=" . urlencode($user->email))->assertOk()->assertSee('تعیین گذرواژۀ تازه');
        $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'newpassword9', 'password_confirmation' => 'newpassword9'])->assertRedirect('/fa/login');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('newpassword9', $user->fresh()->password));

        $user->delete();
    }

    protected function addNote($record, string $noteType, array $note, array $extra = [])
    {
        $type = \App\Suggestions\SuggestionRegistry::typeKey($record::class);

        return $this->suggestPost($extra + ['type' => $type, 'id' => $record->id, 'kind' => 'note', 'field_name' => $noteType, 'note' => $note], ['Accept' => 'application/json']);
    }

    public function test_research_notes_are_reviewed_edited_and_published()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $m = $this->manuscript();
        $this->get(route('manuscripts.show', $m))->assertOk()->assertSee('یادداشت‌ها و منابع پژوهشی')->assertSee('افزودن یادداشت یا منبع');

        // Validation: allowed types per record, required fields, http links
        $this->addNote($m, 'link', ['title' => 'x', 'url' => 'https://a.b'])->assertStatus(422)->assertJsonValidationErrors('field_name');
        $this->addNote($m, 'study', ['author' => 'بی‌عنوان'])->assertStatus(422)->assertJsonValidationErrors('note.title');
        $this->addNote($m, 'study', ['title' => 'مقاله', 'url' => 'javascript:alert(1)'])->assertStatus(422)->assertJsonValidationErrors('note.url');

        $this->addNote($m, 'observation', ['text' => "در برگ ۲۰ یادداشتی به خط علامۀ مجلسی است", 'location' => 'برگ ۲۰ پ'], ['credit_name' => 'نسخه‌پژوه آزمون'])->assertOk();
        $note = FieldSuggestion::where('suggestable_id', $m->id)->where('kind', 'note')->sole();
        $this->assertSame('pending', $note->status);
        $this->assertStringContainsString('علامۀ مجلسی', $note->suggested_value);
        \Illuminate\Support\Facades\Notification::assertSentTo($this->admin, \App\Notifications\SuggestionSubmitted::class);
        $this->get(route('manuscripts.show', $m))->assertDontSee('علامۀ مجلسی');

        // The reviewer corrects the text and publishes; the submitter's version is kept
        $this->actingAs($this->admin)->get("/admin/suggestions/{$note->id}")->assertOk()->assertSee('تأیید و انتشار در صفحۀ رکورد');
        $this->post("/admin/suggestions/{$note->id}/note", ['note' => ['text' => 'در برگ ۲۰ یادداشتی به خط علامه محمدباقر مجلسی است', 'location' => 'برگ ۲۰ پ'], 'public_note' => 'خط با نمونه‌های دیگر سنجیده شد'])->assertRedirect();
        $note->refresh();
        $this->assertSame('approved', $note->status);
        $this->assertStringContainsString('علامۀ مجلسی', $note->resolution['original_payload']['text']);
        $this->get(route('manuscripts.show', $m))->assertOk()
            ->assertSee('علامه محمدباقر مجلسی')->assertSee('نسخه‌پژوه آزمون')->assertSee('خط با نمونه‌های دیگر سنجیده شد')->assertSee('مشاهده و نکتۀ پژوهشی');

        // Withdrawn notes leave the page and can be published again
        $this->post("/admin/suggestions/{$note->id}/withdraw")->assertRedirect();
        $this->get(route('manuscripts.show', $m))->assertDontSee('علامه محمدباقر مجلسی');
        $this->post("/admin/suggestions/{$note->id}/note", ['note' => $note->payload])->assertRedirect();
        $this->get(route('manuscripts.show', $m))->assertSee('علامه محمدباقر مجلسی');
    }

    public function test_a_published_note_returns_to_the_queue_from_its_page()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $m = $this->manuscript();
        $this->addNote($m, 'observation', ['text' => 'نسخه به کتابخانۀ دیگری منتقل شده است'])->assertOk();
        $note = FieldSuggestion::where('suggestable_id', $m->id)->where('kind', 'note')->sole();
        $this->actingAs($this->admin)->get("/admin/suggestions/{$note->id}")->assertOk()->assertDontSee('لغو تأیید و بازگشت به صف داوری');
        $this->post("/admin/suggestions/{$note->id}/note", ['note' => ['text' => 'نسخه به کتابخانۀ ملی منتقل شده است']])->assertRedirect();

        // Any reviewer sees the button on a published note and takes the decision back
        $this->get("/admin/suggestions/{$note->id}")->assertOk()->assertSee('لغو تأیید و بازگشت به صف داوری');
        $this->post("/admin/suggestions/{$note->id}/reopen")->assertRedirect("/admin/suggestions/{$note->id}")->assertSessionHas('success');
        $note->refresh();
        $this->assertSame('pending', $note->status);
        $this->assertNull($note->reviewed_by);
        $this->assertArrayHasKey('original_payload', $note->resolution);
        $this->get(route('manuscripts.show', $m))->assertDontSee('کتابخانۀ ملی منتقل');
        $this->get("/admin/suggestions/{$note->id}")->assertOk()->assertSee('تأیید و انتشار در صفحۀ رکورد');

        // A rejected note can be taken back too
        $this->post("/admin/suggestions/{$note->id}/reject", ['public_note' => 'مستند نیست'])->assertRedirect();
        $this->get("/admin/suggestions/{$note->id}")->assertOk()->assertSee('لغو رد و بازگشت به صف داوری');
        $this->post("/admin/suggestions/{$note->id}/reopen")->assertSessionHas('success');
        $this->assertSame('pending', $note->fresh()->status);
    }

    public function test_image_notes_upload_only_for_signed_in_users_and_stay_hidden_until_published()
    {
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Storage::fake('public');
        $m = $this->manuscript();
        // A real 1×1 JPEG: the container has no GD for UploadedFile::fake()->image()
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
        $file = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('page.jpg', $jpeg);

        // Guests send nothing, images or otherwise (backlog item 76)
        $this->post('/suggestions', ['type' => 'manuscript', 'id' => $m->id, 'kind' => 'note', 'field_name' => 'image', 'note' => ['caption' => 'برگ نخست'], 'files' => [$file()], 'rights_confirmed' => 1], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->assertSame(0, FieldSuggestion::where('suggestable_id', $m->id)->where('suggestable_type', Manuscript::class)->count());

        $user = $this->researcher('test-uploader@fahares.net');
        $this->actingAs($user);
        $this->addNote($m, 'image', ['caption' => 'بی‌پیوند و بی‌تصویر'])->assertStatus(422)->assertJsonValidationErrors('note.url');
        $this->addNote($m, 'image', ['caption' => 'برگ نخست'], ['files' => [$file()]])->assertStatus(422)->assertJsonValidationErrors('rights_confirmed');
        $this->addNote($m, 'image', ['caption' => 'برگ نخست'], ['files' => [$file(), $file()], 'rights_confirmed' => 1])->assertOk();
        $note = FieldSuggestion::where('suggestable_id', $m->id)->where('kind', 'note')->sole();
        $this->assertCount(2, $note->payload['files']);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists($note->payload['files'][0]);

        // Before publication only the uploader and reviewers see the files
        $this->get(route('notes.file', [$note, 0]))->assertOk();
        $this->post('/logout');
        $this->get(route('notes.file', [$note, 0]))->assertNotFound();
        $this->actingAs($this->admin)->get(route('notes.file', [$note, 1]))->assertOk();

        // The reviewer drops one image and publishes; the page links the image from its header
        $this->post("/admin/suggestions/{$note->id}/note", ['note' => ['caption' => 'برگ نخست و سرلوح'], 'remove_files' => [1]])->assertRedirect();
        $note->refresh();
        $this->assertCount(1, $note->payload['files']);
        $this->post('/logout');
        $this->get(route('notes.file', [$note, 0]))->assertOk();
        $this->get(route('manuscripts.show', $m))->assertSee('href="#research-notes"', false)->assertSee('تصویر نسخه')->assertSee('برگ نخست و سرلوح');

        // A rejected note's uploads are deleted
        $this->actingAs($user);
        $this->addNote($m, 'image', ['caption' => 'نامربوط'], ['files' => [$file()], 'rights_confirmed' => 1])->assertOk();
        $rejected = FieldSuggestion::where('suggestable_id', $m->id)->where('kind', 'note')->where('status', 'pending')->sole();
        $path = $rejected->payload['files'][0];
        $this->actingAs($this->admin)->post("/admin/suggestions/{$rejected->id}/reject", ['public_note' => 'تصویر از نسخۀ دیگری است']);
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($path);

        $user->delete();
    }

    public function test_reviewer_converts_a_misfiled_suggestion_keeping_the_submitter()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $user = $this->researcher('test-misfiled@fahares.net');
        $m = $this->manuscript();
        $m->update(['copy_date_raw' => '۹۰۰ق']);
        $this->actingAs($user);
        // A scribe's name and a copy date, sent together as a research note
        $this->addNote($m, 'observation', ['text' => 'کاتب این نسخه عبدالله بن محمود است و تاریخ کتابت ۸۹۷ است'], ['credit_name' => 'پژوهشگر آزمون'])->assertOk();
        $note = FieldSuggestion::where('suggestable_id', $m->id)->sole();
        $this->post('/logout');
        \Illuminate\Support\Facades\Notification::fake();

        $this->actingAs($this->admin)->get("/admin/suggestions/{$note->id}")->assertOk()->assertSee('تبدیل به پیشنهاد دیگر');

        // First split: the scribe, keeping the original open
        $this->post("/admin/suggestions/{$note->id}/convert", ['target_type' => 'manuscript', 'kind' => 'field', 'field_name' => 'scribe_name', 'suggested_value' => 'عبدالله بن محمود', 'rationale_citation' => 'یادداشت پژوهشگر'])->assertRedirect();
        $scribe = FieldSuggestion::where('suggestable_id', $m->id)->where('field_name', 'scribe_name')->sole();
        $this->assertSame('pending', $note->fresh()->status);
        $this->assertSame([$user->id, 'پژوهشگر آزمون', $note->id], [$scribe->user_id, $scribe->credit_name, $scribe->payload['derived_from']]);
        $this->assertTrue($scribe->created_at->equalTo($note->created_at));

        // Second split closes the original; a work-level note goes to another record by link
        $this->post("/admin/suggestions/{$note->id}/convert", ['target_type' => 'manuscript', 'kind' => 'field', 'field_name' => 'copy_date_raw', 'suggested_value' => '۸۹۷', 'close_original' => 1])->assertRedirect();
        $this->assertSame('converted', $note->fresh()->status);
        $this->assertCount(2, $note->fresh()->resolution['converted_to']);
        // The derived field suggestion records the field's value at conversion time, not an empty one
        $this->assertSame('۹۰۰ق', FieldSuggestion::where('suggestable_id', $m->id)->where('field_name', 'copy_date_raw')->sole()->current_value);
        $this->post("/admin/suggestions/{$note->id}/convert", ['target_type' => 'manuscript', 'kind' => 'general', 'suggested_value' => 'x'])->assertStatus(409);

        // Converting is the reviewer's own work: no "new suggestion" notifications
        \Illuminate\Support\Facades\Notification::assertNothingSent();

        // Approving the derived suggestion credits the original submitter
        $this->approve($scribe, ['applied_value' => 'عبدالله بن محمود', 'outcome' => 'adopt', 'person_pick' => 'text']);
        $this->get(route('manuscripts.show', $m))->assertSee('اصلاح به پیشنهاد پژوهشگر آزمون');
        \Illuminate\Support\Facades\Notification::assertSentTo($user, \App\Notifications\SuggestionReviewed::class);

        $this->actingAs($user)->get('/fa/my/suggestions')->assertOk()->assertSee('تبدیل شد')->assertSee('ساخته‌شده از پیشنهاد #' . $note->id);

        // A pasted link moves a note to another record, and a type not allowed there is refused
        $other = $this->work();
        $this->actingAs($this->admin);
        $this->addNote($m, 'observation', ['text' => 'این اثر در الذریعه ج ۵ ص ۱۲ معرفی شده']);
        $misplaced = FieldSuggestion::where('suggestable_id', $m->id)->where('kind', 'note')->where('status', 'pending')->latest('id')->first();
        $this->post("/admin/suggestions/{$misplaced->id}/convert", ['target_type' => 'work', 'target_ref' => "https://fahares.net/w/{$other->id}", 'kind' => 'note', 'field_name' => 'image', 'note' => ['url' => 'https://a.b']])->assertSessionHasErrors('field_name');
        $this->post("/admin/suggestions/{$misplaced->id}/convert", ['target_type' => 'work', 'target_ref' => "https://fahares.net/w/{$other->id}", 'kind' => 'note', 'field_name' => 'catalog', 'note' => ['title' => 'الذریعه', 'volume' => '۵', 'page' => '۱۲'], 'close_original' => 1])->assertRedirect();
        $moved = FieldSuggestion::where('suggestable_type', Work::class)->where('suggestable_id', $other->id)->sole();
        $this->assertSame(['catalog', 'الذریعه'], [$moved->field_name, $moved->payload['title']]);

        $user->delete();
    }

    public function test_reviewer_converts_a_note_into_a_relation_keeping_the_submitter()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $user = $this->researcher('test-note-relation@fahares.net');
        $m = $this->manuscript();
        $from = $m->work;
        $to = $this->work();
        $this->actingAs($user);
        // The researcher says, in a note, that the copy belongs to another work
        $this->addNote($m, 'observation', ['text' => "این نسخه از اثر {$to->id} است، نه {$from->id}"], ['credit_name' => 'پژوهشگر آزمون'])->assertOk();
        $note = FieldSuggestion::where('suggestable_id', $m->id)->sole();
        $this->post('/logout');

        $this->actingAs($this->admin);
        $convert = fn (array $data) => $this->post("/admin/suggestions/{$note->id}/convert", $data + ['target_type' => 'manuscript', 'kind' => 'relation', 'field_name' => 'move_to_work', 'close_original' => 1]);
        // The relation must exist for the record type, and its target must be given, readable and not the record itself
        $convert(['field_name' => 'renamed', 'relation_target' => (string) $to->id])->assertSessionHasErrors('field_name');
        $convert([])->assertSessionHasErrors('target_id');
        $convert(['relation_target' => 'fahares.net/x/abc'])->assertSessionHasErrors('relation_target');
        $convert(['field_name' => 'duplicate', 'relation_target' => "https://fahares.net/m/{$m->id}"])->assertSessionHasErrors('target_id');
        $convert(['field_name' => 'manuscript_relation', 'relation_target' => (string) $this->manuscript()->id])->assertSessionHasErrors('role');
        $this->assertSame('pending', $note->fresh()->status);

        $convert(['relation_target' => "https://fahares.net/w/{$to->id}", 'suggested_value' => '', 'rationale_citation' => 'یادداشت پژوهشگر'])->assertRedirect();
        $move = FieldSuggestion::where('suggestable_id', $m->id)->where('kind', 'relation')->sole();
        $this->assertSame(['move_to_work', $to->id, $note->id, 'این نسخه از اثر دیگری است'], [$move->field_name, $move->payload['target_id'], $move->payload['derived_from'], $move->suggested_value]);
        $this->assertSame([$user->id, 'پژوهشگر آزمون'], [$move->user_id, $move->credit_name]);
        $this->assertTrue($move->created_at->equalTo($note->created_at));
        $this->assertSame('converted', $note->fresh()->status);

        // Approving it moves the copy and tells the original researcher
        $this->get("/admin/suggestions/{$move->id}")->assertOk()->assertSee('انتقال نسخه به اثر دیگر');
        $this->approve($move)->assertRedirect('/admin/suggestions');
        $this->assertSame($to->id, $m->fresh()->work_id);
        $this->assertSame('approved', $move->fresh()->status);
        \Illuminate\Support\Facades\Notification::assertSentTo($user, \App\Notifications\SuggestionReviewed::class);

        $user->delete();
    }

    protected function rollbackLatest($record): void
    {
        $log = AuditLog::where('auditable_type', $record::class)->where('auditable_id', $record->id)->where('action', 'verify')->latest('id')->first();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
    }

    public function test_linking_a_manuscript_scribe_to_a_person_and_back()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $person = $this->person('عبدالله بن محمود');
        $m = $this->manuscript(['scribe_name' => 'عبدالله']);
        // The catalog's name, kept as text without a person record
        DB::table('manuscript_people')->insert(['role' => 'scribe', 'manuscript_id' => $m->id, 'person_id' => null, 'name' => 'عبدالله', 'position' => 0]);

        $this->relate($m, 'scribe_is', $person)->assertOk();
        $s = $this->pendingFor($m);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('کاتب اصلی این نسخه');
        $this->approve($s)->assertRedirect('/admin/suggestions');

        $m->refresh();
        $this->assertSame($person->id, $m->scribe_id);
        $this->assertSame('عبدالله', $m->scribe_name);
        $this->assertSame([$person->id], DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', $m->id)->pluck('person_id')->all());
        $this->assertSame(1, $person->fresh()->manuscripts_count);

        $this->rollbackLatest($m);
        $this->assertNull($m->fresh()->scribe_id);
        $this->assertSame(['عبدالله'], DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', $m->id)->pluck('name')->all());
        $this->assertSame(0, $person->fresh()->manuscripts_count);
    }

    public function test_adding_a_second_scribe_and_replacing_an_author()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $first = $this->person('کاتب نخست');
        $second = $this->person('کاتب دوم');
        $m = $this->manuscript(['scribe_name' => $first->name, 'scribe_id' => $first->id]);

        $this->relate($m, 'scribe_also', $second)->assertOk();
        $s = $this->pendingFor($m);
        $this->approve($s, ['contributor_note' => 'از برگ ۴۰ تا پایان'])->assertRedirect('/admin/suggestions');
        $rows = DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', $m->id)->orderBy('position')->get();
        $this->assertSame([$first->id, $second->id], $rows->pluck('person_id')->all());
        $this->assertSame('از برگ ۴۰ تا پایان', $rows[1]->note);
        $this->get(route('manuscripts.show', $m))->assertSee('کاتب دوم')->assertSee('از برگ ۴۰ تا پایان');

        // The same person twice is refused; a rollback removes the added row only
        $this->relate($m, 'scribe_also', $second)->assertOk();
        $this->approve($this->pendingFor($m))->assertSessionHasErrors('applied_value');
        $this->rollbackLatest($m);
        $this->assertSame([$first->id], DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', $m->id)->pluck('person_id')->all());
        $this->assertSame(0, $second->fresh()->manuscripts_count);

        // A work's attribution moves to another person, and both counts follow
        $old = $this->person('مؤلف منسوب');
        $real = $this->person('مؤلف درست');
        $work = $this->work(['author_name' => $old->name, 'author_id' => $old->id]);
        $old->recountContributions();
        $this->relate($work, 'author_is', $real)->assertOk();
        $this->approve($this->pendingFor($work))->assertRedirect('/admin/suggestions');
        $this->assertSame($real->id, $work->fresh()->author_id);
        $this->assertSame([0, 1], [$old->fresh()->works_count, $real->fresh()->works_count]);
        // step 14.420: the name that was the old person's own follows; the rollback brings both back
        $this->assertSame($real->name, $work->fresh()->author_name);
        $this->rollbackLatest($work);
        $this->assertSame([$old->id, $old->name], [$work->fresh()->author_id, $work->fresh()->author_name]);
        // ...and a name of the record's own wording stays beside the new link
        $worded = $this->work(['author_name' => 'منسوب به مؤلف', 'author_id' => $old->id]);
        $this->relate($worded, 'author_is', $real)->assertOk();
        $this->approve($this->pendingFor($worded))->assertRedirect('/admin/suggestions');
        $this->assertSame([$real->id, 'منسوب به مؤلف'], [$worded->fresh()->author_id, $worded->fresh()->author_name]);
    }

    public function test_another_name_of_a_person()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $p = $this->person('محمد بن حسین عاملی');

        // No target to pick: the name itself is required
        $this->relate($p, 'alias', null, ['suggested_value' => ''])->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->relate($p, 'alias', null, ['suggested_value' => 'شیخ بهائی'])->assertOk();
        $s = $this->pendingFor($p);
        $this->assertNull($s->payload['target_id'] ?? null);

        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('افزودن نام دیگر');
        $this->approve($s, ['alias' => 'شیخ بهائی'])->assertRedirect('/admin/suggestions');
        $this->assertContains('شیخ بهائی', $p->fresh()->aliases);

        // A name the person already has is refused
        $this->relate($p, 'alias', null, ['suggested_value' => 'شیخ  بهائی'])->assertOk();
        $this->approve($this->pendingFor($p), ['alias' => 'شیخ  بهائی'])->assertSessionHasErrors('applied_value');

        $this->rollbackLatest($p);
        $this->assertNotContains('شیخ بهائی', (array) $p->fresh()->aliases);
    }

    public function test_site_feedback_from_any_page()
    {
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Storage::fake('public');
        $this->get('/fa')->assertOk()->assertSee('گزارش اشکال یا پیشنهاد');

        // Only the path on this site is kept; guests cannot attach files
        $this->postJson('/feedback', ['category' => 'bug', 'message' => 'x'])->assertStatus(422)->assertJsonValidationErrors('message');
        $this->postJson('/feedback', ['category' => 'bug', 'message' => 'جستجو با ی عربی نتیجه نمی‌دهد', 'page_url' => 'https://evil.example/search?q=کتاب', 'page_title' => 'جستجو', 'guest_email' => 'fb-guest@example.com', 'notify_submitter' => 1])->assertOk();
        $guest = FieldSuggestion::where('kind', 'feedback')->latest('id')->first();
        $this->assertNull($guest->suggestable_type);
        $this->assertSame('/search?q=کتاب', $guest->payload['url']);
        $this->assertTrue($guest->notify_submitter);
        \Illuminate\Support\Facades\Notification::assertSentTo($this->admin, \App\Notifications\SuggestionSubmitted::class, fn ($n) => str_contains($n->toArray($this->admin)['title'], 'بازخورد تازه'));

        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
        $shot = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('shot.jpg', $jpeg);
        $this->postJson('/feedback', ['category' => 'bug', 'message' => 'تصویر پیوست', 'files' => [$shot()]])->assertStatus(422)->assertJsonValidationErrors('files');

        $user = $this->researcher('test-feedback@fahares.net');
        $this->actingAs($user)->postJson('/feedback', ['category' => 'idea', 'message' => 'کاش فیلتر سده هم داشت', 'page_url' => '/subjects', 'page_title' => 'موضوعات', 'files' => [$shot()]])->assertOk();
        $mine = FieldSuggestion::where('kind', 'feedback')->where('user_id', $user->id)->sole();
        $this->get(route('notes.file', [$mine, 0]))->assertOk();
        $this->get('/fa/my/suggestions')->assertSee('صفحه: موضوعات')->assertSee('پیشنهاد برای سایت');

        // Reviewers filter and resolve it; the sender gets the answer; screenshots stay private
        $this->actingAs($this->admin)->get('/admin/suggestions?type=feedback')->assertOk()->assertSee('صفحه: موضوعات');
        $this->get("/admin/suggestions/{$mine->id}")->assertOk()->assertSee('ثبت «رسیدگی شد»')->assertSee('/subjects');
        $this->post("/admin/suggestions/{$mine->id}/resolve", ['public_note' => 'در نسخۀ بعد افزوده می‌شود'])->assertRedirect();
        $this->assertSame('approved', $mine->fresh()->status);
        \Illuminate\Support\Facades\Notification::assertSentTo($user, \App\Notifications\SuggestionReviewed::class, fn ($n) => str_contains($n->toArray($user)['body'], 'در نسخۀ بعد افزوده می‌شود'));
        $this->post('/logout');
        $this->get(route('notes.file', [$mine, 0]))->assertNotFound();

        // A data error reported from a page converts into a record suggestion; a rejected report loses its files
        $m = $this->manuscript();
        $this->actingAs($this->admin)->post("/admin/suggestions/{$guest->id}/convert", ['target_type' => 'manuscript', 'target_ref' => (string) $m->id, 'kind' => 'general', 'suggested_value' => 'جستجو', 'close_original' => 1])->assertRedirect();
        $this->assertSame('converted', $guest->fresh()->status);
        $this->assertSame(1, FieldSuggestion::where('suggestable_id', $m->id)->where('suggestable_type', Manuscript::class)->count());

        $this->actingAs($user)->postJson('/feedback', ['category' => 'other', 'message' => 'نامربوط با تصویر', 'files' => [$shot()]])->assertOk();
        $junk = FieldSuggestion::where('kind', 'feedback')->where('status', 'pending')->latest('id')->first();
        $path = $junk->payload['files'][0];
        $this->actingAs($this->admin)->post("/admin/suggestions/{$junk->id}/reject", []);
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($path);

        FieldSuggestion::where('kind', 'feedback')->whereIn('id', [$guest->id, $mine->id, $junk->id])->delete();
        $user->delete();
    }

    public function test_people_connected_with_a_manuscript_in_other_roles()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $owner = $this->person('محمدحسین تبریزی');
        $m = $this->manuscript();
        $this->get(route('manuscripts.show', $m))->assertOk()->assertSee('اشخاص مرتبط با نسخه')->assertSee('افزودن مالک، واقف، مصحح');

        // A role is required, and a person from the list or a name
        $this->relate($m, 'person_role', null, ['role' => 'owner'])->assertStatus(422)->assertJsonValidationErrors('role_name');
        $this->relate($m, 'person_role', $owner, ['role' => 'king'])->assertStatus(422)->assertJsonValidationErrors('role');
        $this->relate($m, 'person_role', $owner, ['role' => 'owner', 'suggested_value' => 'مهر بیضی ۱۲۴۰ق در برگ نخست', 'credit_name' => 'پژوهشگر آزمون'])->assertOk();
        $linked = $this->pendingFor($m);
        $this->relate($m, 'person_role', null, ['role' => 'endower', 'role_name' => 'حاجیه خانم ناشناس'])->assertOk();
        $named = $this->pendingFor($m);

        $this->actingAs($this->admin)->get("/admin/suggestions/{$linked->id}")->assertOk()->assertSee('اشخاص مرتبط با نسخه');
        $this->approve($linked, ['role' => 'owner', 'role_link' => 'target', 'contributor_note' => 'مهر بیضی ۱۲۴۰ق در برگ نخست'])->assertRedirect('/admin/suggestions');
        $this->approve($named, ['role' => 'endower', 'role_link' => 'name', 'role_name' => 'حاجیه خانم ناشناس'])->assertRedirect('/admin/suggestions');

        $this->get(route('manuscripts.show', $m))->assertOk()
            ->assertSee('مالک')->assertSee('محمدحسین تبریزی')->assertSee('مهر بیضی ۱۲۴۰ق در برگ نخست')->assertSee('به پیشنهاد پژوهشگر آزمون')
            ->assertSee('واقف')->assertSee('حاجیه خانم ناشناس');
        $this->get(route('people.show', $owner))->assertOk()->assertSee('نقش‌های دیگر در نسخه‌ها')->assertSee('مالک');

        // The same person in the same role twice is refused; a rollback removes the row
        $this->relate($m, 'person_role', $owner, ['role' => 'owner'])->assertOk();
        $this->approve($this->pendingFor($m), ['role' => 'owner', 'role_link' => 'target'])->assertSessionHasErrors('applied_value');
        // Rolling back the latest approval (the endower) leaves the owner
        $this->rollbackLatest($m);
        $this->assertSame([$owner->name], \App\Models\ManuscriptPerson::where('manuscript_id', $m->id)->get()->map->display_name->all());
        $this->assertSame('pending', $named->fresh()->status);

        // Rows follow a merged manuscript
        $dup = $this->manuscript();
        \App\Models\ManuscriptPerson::create(['manuscript_id' => $dup->id, 'person_id' => $owner->id, 'role' => 'glossator']);
        app(\App\Suggestions\RecordMerger::class)->mergeManuscript($dup, $m);
        $this->assertSame(2, \App\Models\ManuscriptPerson::where('manuscript_id', $m->id)->count());
        $this->removedManuscripts[] = $dup->id;
    }

    public function test_manuscript_roles_follow_a_person_merge_and_its_rollback()
    {
        $source = $this->person('مالک تکراری');
        $target = $this->person('مالک اصلی');
        $m = $this->manuscript();
        $row = \App\Models\ManuscriptPerson::create(['manuscript_id' => $m->id, 'person_id' => $source->id, 'role' => 'owner']);

        $log = app(\App\Services\PersonMerger::class)->merge($source, $target, $this->admin->id);
        $this->assertSame($target->id, $row->fresh()->person_id);

        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertSame($source->id, $row->fresh()->person_id);
        AuditLog::where('auditable_type', Person::class)->whereIn('auditable_id', [$source->id, $target->id])->delete();
    }

    /** Step 14.280: a relation with a work the site has no record of is a row of text on the work's own page */
    public function test_a_relation_with_a_work_that_has_no_record()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $matn = $this->work(['primary_title' => 'تهذیب المنطق ' . uniqid()]);

        // the kind of relation and the other work's title are both needed; a copy has no such relation
        $this->relate($matn, 'work_relation_text', null, ['role' => '~commentary'])->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->relate($matn, 'work_relation_text', null, ['suggested_value' => 'شرح تهذیب؛ کسی، الف'])->assertStatus(422)->assertJsonValidationErrors('role');
        $this->relate($this->manuscript(), 'work_relation_text', null, ['role' => 'gloss', 'suggested_value' => 'متنی'])->assertStatus(422);
        $this->relate($matn, 'work_relation_text', null, ['role' => '~commentary', 'suggested_value' => 'شرح تهذیب؛ کسی، الف'])->assertOk();

        $s = $this->pendingFor($matn);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('عنوان و پدیدآور آن اثر')->assertSee('اثری که نام می‌برید');
        // the reviewer corrects the title on approval
        $this->approve($s, ['role' => '~commentary', 'alias' => 'شرح تهذیب المنطق؛ کسی، الف (-900)', 'contributor_note' => 'ناتمام'])->assertRedirect('/admin/suggestions');
        $row = DB::table('work_text_relations')->sole();
        $this->assertSame([$matn->id, 'children', 'commentary', 'شرح تهذیب المنطق؛ کسی، الف (-900)', 'ناتمام', $s->id],
            [$row->work_id, $row->side, $row->type, $row->text, $row->note, $row->suggestion_id]);
        $this->assertSame(['applied' => true, 'text_relation_id' => $row->id, 'type' => 'commentary', 'side' => 'children', 'text' => $row->text], $s->fresh()->resolution);

        // the page: under «شروح», as text; the reviewer may take it off, a reader may not
        auth()->logout();
        $this->get(route('works.show', $matn))->assertOk()
            ->assertSeeInOrder(['رابطه با آثار دیگر', 'اثری که در فهارس نیست', 'شروح:', 'شرح تهذیب المنطق؛ کسی، الف (-۹۰۰)', 'ناتمام', 'بی پیوند به رکورد اثر'], false)
            ->assertDontSee('برداشتن</button>', false);
        $this->actingAs($this->admin)->get(route('works.show', $matn))->assertSee('برداشتن</button>', false);
        $reader = User::create(['name' => 'خواننده', 'email' => uniqid('tr-') . '@example.test', 'password' => 'password123', 'role' => 'user']);
        $this->actingAs($reader)->delete(route('admin.work-text-relations.destroy', $row->id))->assertForbidden();
        auth()->logout();
        $reader->delete();

        // the same relation twice is refused
        $this->relate($matn, 'work_relation_text', null, ['role' => '~commentary', 'suggested_value' => 'شرح تهذیب المنطق؛ کسی، الف (-900)'])->assertOk();
        $this->approve($this->pendingFor($matn), ['role' => '~commentary'])->assertSessionHasErrors('applied_value');

        // taken off by the reviewer, brought back by the audit log; the approval itself is undone the same way
        $this->actingAs($this->admin)->delete(route('admin.work-text-relations.destroy', $row->id))->assertRedirect();
        $this->assertSame(0, DB::table('work_text_relations')->count());
        $this->rollbackLatest($matn);
        $this->assertSame($row->text, DB::table('work_text_relations')->sole()->text);
        $approval = AuditLog::where('auditable_type', Work::class)->where('auditable_id', $matn->id)->where('action', 'verify')->oldest('id')->first();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$approval->id}/rollback")->assertSessionHas('success');
        $this->assertSame(0, DB::table('work_text_relations')->count());

        // a merged work's rows go to the work that is kept
        $other = $this->work(['primary_title' => 'تهذیب دیگر ' . uniqid()]);
        app(\App\Suggestions\RecordRelations::class)->addText($matn, 'gloss', 'متنی بی رکورد', null, null);
        \App\Suggestions\RecordRelations::moveOnMerge($matn, $other);
        $this->assertSame($other->id, DB::table('work_text_relations')->sole()->work_id);
        $this->assertSame(['حاشیه‌ای است بر'], \App\Suggestions\RecordRelations::texts($other)->keys()->all());
        DB::table('work_text_relations')->delete();
    }

    public function test_relations_between_works_and_between_manuscripts()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $matn = $this->work(['primary_title' => 'تهذیب المنطق ' . uniqid()]);
        $sharh = $this->work(['primary_title' => 'الحاشیة علی التهذیب ' . uniqid()]);
        // Without relations the section is only a row of the contribution box, not a heading of the record (step 14.132)
        $this->get(route('works.show', $matn))->assertOk()->assertSee('شما هم می‌توانید بیفزایید')
            ->assertSeeInOrder(['id="contribute"', 'رابطه با آثار دیگر', 'افزودن رابطه'], false);

        // From the mother text's page: "the chosen work is a gloss on this work"
        $this->relate($matn, 'work_relation', $sharh, ['role' => 'nonsense'])->assertStatus(422)->assertJsonValidationErrors('role');
        $this->relate($matn, 'work_relation', $sharh, ['role' => '~gloss'])->assertOk();
        $s = $this->pendingFor($matn);
        // The panel says the relation with both works named, in the direction chosen and in the other (step 14.290)
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('نوع رابطه')
            ->assertSeeInOrder(['data-relation-sentence', "«{$sharh->primary_title}» حاشیه‌ای است بر «{$matn->primary_title}»"], false)
            // the relation's own note is told apart from the word to the submitter (step 14.292)
            ->assertSeeInOrder(['data-relation-note', 'در صفحۀ هر دو رکورد، زیر همین رابطه نمایش داده می‌شود', 'name="contributor_note"', 'در صفحۀ رکورد نمایش داده نمی‌شود', 'name="public_note"'], false)
            ->assertSee("«{$matn->primary_title}» حاشیه‌ای است بر «{$sharh->primary_title}»", false);
        $this->assertSame('«الف» تلخیص، مختصر یا گزیده‌ای است از «ب»', \App\Suggestions\RecordRelations::named('work', \App\Suggestions\RecordRelations::options('work')['abridgment'], 'الف', 'ب'));
        $this->assertSame('«ب» تلخیص، مختصر یا گزیده‌ای است از «الف»', \App\Suggestions\RecordRelations::named('work', \App\Suggestions\RecordRelations::options('work')['~abridgment'], 'الف', 'ب'));
        $this->assertSame('این اثر تلخیص، مختصر یا گزیده‌ای است از «ب»', \App\Suggestions\RecordRelations::named('work', \App\Suggestions\RecordRelations::options('work')['abridgment'], null, 'ب'));
        $this->approve($s, ['role' => '~gloss', 'contributor_note' => 'بر بخش منطق'])->assertRedirect('/admin/suggestions');

        $row = DB::table('work_relations')->sole();
        $this->assertSame([$sharh->id, $matn->id, 'gloss'], [$row->work_id, $row->related_work_id, $row->type]);
        $this->get(route('works.show', $matn))->assertSee('حواشی:')->assertSee($sharh->primary_title)->assertSee('بر بخش منطق')
            ->assertSeeInOrder(['رابطه با آثار دیگر', 'حواشی:', 'id="contribute"'], false);
        $this->get(route('works.show', $sharh))->assertSee('حاشیه‌ای است بر:')->assertSee($matn->primary_title);

        // The same relation twice is refused; a rollback removes it
        $this->relate($sharh, 'work_relation', $matn, ['role' => 'gloss'])->assertOk();
        $this->approve($this->pendingFor($sharh), ['role' => 'gloss'])->assertSessionHasErrors('applied_value');
        $this->rollbackLatest($matn);
        $this->assertSame(0, DB::table('work_relations')->count());

        // Manuscripts: «same set» has no direction, and relations follow a merge
        $a = $this->manuscript();
        $b = $this->manuscript();
        $this->relate($a, 'manuscript_relation', $b, ['role' => 'same_set'])->assertOk();
        $this->approve($this->pendingFor($a), ['role' => 'same_set']);
        $this->get(route('manuscripts.show', $b))->assertSee('مجلدهای دیگر از همان دوره');
        $this->relate($b, 'manuscript_relation', $a, ['role' => 'same_set'])->assertOk();
        $this->approve($this->pendingFor($b), ['role' => 'same_set'])->assertSessionHasErrors('applied_value');

        // «Leaves of one codex» (step 14.807) has no direction either, and each leaf's page lists the other
        $leaf = $this->manuscript();
        $other = $this->manuscript();
        $this->relate($leaf, 'manuscript_relation', $other, ['role' => 'same_codex'])->assertOk();
        $this->approve($this->pendingFor($leaf), ['role' => 'same_codex']);
        $this->get(route('manuscripts.show', $other))->assertSee('پاره‌های دیگر همین نسخه');
        $this->get(route('manuscripts.show', $leaf))->assertSee('پاره‌های دیگر همین نسخه');
        DB::table('manuscript_relations')->where('type', 'same_codex')->delete();

        $c = $this->manuscript();
        app(\App\Suggestions\RecordMerger::class)->mergeManuscript($b, $c);
        $this->removedManuscripts[] = $b->id;
        $this->assertSame([$a->id, $c->id], [(int) DB::table('manuscript_relations')->value('manuscript_id'), (int) DB::table('manuscript_relations')->value('related_manuscript_id')]);
        // Merging the two related copies drops the self-relation
        app(\App\Suggestions\RecordMerger::class)->mergeManuscript($c, $a);
        $this->removedManuscripts[] = $c->id;
        $this->assertSame(0, DB::table('manuscript_relations')->count());
        // «Two copies, not one» (step 14.16) takes away the possibly_same link between them; a rollback brings it back
        $d = $this->manuscript();
        $e = $this->manuscript();
        DB::table('manuscript_relations')->insert(['manuscript_id' => $d->id, 'related_manuscript_id' => $e->id, 'type' => 'possibly_same', 'source' => 'fankha', 'created_at' => now(), 'updated_at' => now()]);
        $this->relate($e, 'manuscript_relation', $d, ['role' => 'distinct_from'])->assertOk();
        $this->approve($this->pendingFor($e), ['role' => 'distinct_from']);
        $this->assertSame(['distinct_from'], DB::table('manuscript_relations')->pluck('type')->all());
        $this->get(route('manuscripts.show', $d))->assertSee('نسخه‌های جدایی که با این نسخه یکی نیستند');
        $this->rollbackLatest($e);
        $this->assertSame(['possibly_same'], DB::table('manuscript_relations')->pluck('type')->all());
    }

    public function test_treatises_bound_in_the_same_volume()
    {
        $this->assertSame(['base' => '513', 'collection' => 'طباطبائی', 'part' => '8'], Manuscript::collectionKey('513/8-طباطبائی'));
        $this->assertSame(['base' => '5722', 'collection' => null, 'part' => '2'], Manuscript::collectionKey('5722/2-29/62'));
        $this->assertNull(Manuscript::collectionKey('5722'));

        $lib = 'کتابخانۀ آزمون ' . uniqid();
        $make = fn ($shelfmark) => $this->manuscript(['library' => $lib, 'library_id' => null, 'shelfmark' => $shelfmark, 'shelfmark_key' => $shelfmark, 'folios' => 3]);
        $one = $make('9001/10');
        $make('9001/2');
        $make('9001/1-33/7');
        $make('9001/3-طباطبائی');   // another collection of the library
        $make('90011/1');           // a longer number, not this volume
        $alone = $make('9002/1');

        $this->assertSame(['9001/1-33/7', '9001/2', '9001/10'], $one->collectionSiblings()->pluck('shelfmark')->all());
        $this->get(route('manuscripts.show', $one))->assertOk()->assertSeeInOrder(['رساله‌های این مجموعه', '۳'])->assertSee('(همین نسخه)')->assertDontSee('9001/3-طباطبائی');
        $this->get(route('manuscripts.show', $alone))->assertOk()->assertDontSee('رساله‌های این مجموعه');

        // Volumes of one multi-volume work under one number are shown as such; en dashes read as hyphens
        $this->assertSame(['base' => '111', 'collection' => 'ب', 'part' => '20'], Manuscript::collectionKey('111/20 – ب'));
        $this->assertNull(Manuscript::collectionKey('5679-29/19'));
        $set = $this->work();
        $v1 = $this->manuscript(['library' => $lib, 'library_id' => null, 'shelfmark' => '9003/1', 'shelfmark_key' => '9003/1', 'work_id' => $set->id]);
        $this->manuscript(['library' => $lib, 'library_id' => null, 'shelfmark' => '9003/2', 'shelfmark_key' => '9003/2', 'work_id' => $set->id]);
        $this->get(route('manuscripts.show', $v1))->assertSeeInOrder(['مجلدهای این دوره', '۲'])->assertDontSee('رساله‌های این مجموعه');
    }

    protected function library(string $name): Library
    {
        $library = Library::create(['city' => 'شهر آزمون', 'name' => "{$name} {$this->tag}", 'slug' => 'test-suggest-lib-' . uniqid()]);
        $this->libraryIds[] = $library->id;

        return $library;
    }

    public function test_a_manuscript_moved_to_another_library_or_renumbered()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $from = $this->library('کتابخانۀ پیشین');
        $to = $this->library('کتابخانۀ تازه');
        $m = $this->manuscript(['library_id' => $from->id, 'library' => $from->name, 'city' => $from->city, 'shelfmark' => '1234', 'shelfmark_key' => '1234']);
        $from->update(['manuscripts_count' => 1]);

        // Something must change; the library picker finds libraries by name
        $this->relate($m, 'relocated', null)->assertStatus(422)->assertJsonValidationErrors('shelfmark');
        $this->relate($m, 'relocated', $from, ['shelfmark' => '1234'])->assertStatus(422)->assertJsonValidationErrors('shelfmark');
        $this->getJson('/fa/api/suggestions/lookup?type=library&q=' . urlencode($to->name))->assertOk()->assertJsonPath('0.id', $to->id);

        $this->relate($m, 'relocated', $to, ['shelfmark' => '77/5'])->assertOk();
        $s = $this->pendingFor($m);
        $this->assertSame(['target_id' => $to->id, 'shelfmark' => '77/5'], $s->payload);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('کتابخانۀ پیشنهادی')->assertSee('77/5');
        $this->approve($s, ['library_choice' => 'target', 'shelfmark' => '77/5'])->assertRedirect('/admin/suggestions');

        $m->refresh();
        $this->assertSame([$to->id, $to->name, '77/5', '77/5'], [$m->library_id, $m->library, $m->shelfmark, $m->shelfmark_key]);
        $this->assertSame([0, 1], [$from->fresh()->manuscripts_count, $to->fresh()->manuscripts_count]);
        $this->assertSame([$from->id, $from->name, '1234'], [$m->metadata['former_locations'][0]['library_id'], $m->metadata['former_locations'][0]['library'], $m->metadata['former_locations'][0]['shelfmark']]);
        $this->get(route('manuscripts.show', $m))->assertSee('نشانی پیشین')->assertSee($from->name);

        $this->rollbackLatest($m);
        $m->refresh();
        $this->assertSame([$from->id, '1234', '1234'], [$m->library_id, $m->shelfmark, $m->shelfmark_key]);
        $this->assertArrayNotHasKey('former_locations', $m->metadata ?? []);
        $this->assertSame([1, 0], [$from->fresh()->manuscripts_count, $to->fresh()->manuscripts_count]);
        $this->assertSame('pending', $s->fresh()->status);

        // Only the number changed, or a library fahares does not list yet; the rollback removes that library
        $this->approve($s->fresh(), ['library_choice' => 'keep', 'shelfmark' => '1234'])->assertSessionHasErrors('applied_value');
        $this->approve($s->fresh(), ['library_choice' => 'new', 'library_name' => "کتابخانۀ نوساخته {$this->tag}", 'library_city' => 'شهر آزمون', 'shelfmark' => '9/1']);
        $created = Library::where('name', "کتابخانۀ نوساخته {$this->tag}")->sole();
        $this->libraryIds[] = $created->id;
        $this->assertSame([$created->id, 1], [$m->fresh()->library_id, $created->fresh()->manuscripts_count]);
        $this->rollbackLatest($m);
        $this->assertNull(Library::find($created->id));
        $this->assertSame($from->id, $m->fresh()->library_id);
    }

    public function test_a_duplicate_library_is_merged_and_the_merge_undone()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $kept = $this->library('کتابخانۀ ماندنی');
        $dup = $this->library('کتابخانۀ تکراری');
        $dup->update(['full_name' => "نام رسمی تکراری {$this->tag}", 'description' => 'معرفی']);
        $m = $this->manuscript(['library_id' => $dup->id, 'library' => $dup->name, 'city' => 'شهر قدیم', 'shelfmark' => '12']);
        $moved = $this->manuscript(['library_id' => $kept->id, 'library' => $kept->name, 'city' => $kept->city, 'metadata' => ['former_locations' => [['library_id' => $dup->id, 'library' => $dup->name, 'shelfmark' => '3']]]]);
        $volume = \App\Models\CatalogVolume::create(['title' => "فهرست آزمون {$this->tag}", 'library_id' => $dup->id]);
        $this->suggest($dup, ['field_name' => 'country', 'suggested_value' => 'عراق', 'rationale_citation' => 'فهرست'])->assertOk();
        $open = $this->pendingFor($dup);

        $this->relate($dup, 'duplicate', $kept)->assertOk();
        $s = $this->pendingFor($dup);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('کتابخانۀ مقصد')->assertSee('کدام کتابخانه بماند؟');
        $this->approve($s, ['keep' => 'target'])->assertRedirect('/admin/suggestions');

        $this->assertNull(Library::find($dup->id));
        $this->assertSame($kept->id, EntityRedirect::resolveTargetId('libraries', $dup->id));
        $this->get("/l/{$dup->id}")->assertRedirect();
        $this->get(route('libraries.show', ['id' => $dup->id]))->assertRedirect(route('libraries.show', $kept->fresh()));
        $m->refresh();
        $this->assertSame([$kept->id, $kept->name, $kept->city], [$m->library_id, $m->library, $m->city]);
        $this->assertSame($kept->id, $volume->fresh()->library_id);
        $this->assertSame($kept->id, $moved->fresh()->metadata['former_locations'][0]['library_id']);
        $this->assertSame($kept->id, $open->fresh()->suggestable_id, 'open suggestions follow the kept library');
        $kept->refresh();
        $this->assertSame([$dup->name, $dup->full_name], $kept->aliases);
        $this->assertSame([$dup->full_name, 'معرفی', 2], [$kept->full_name, $kept->description, $kept->manuscripts_count]);
        $this->get(route('libraries.show', $kept))->assertSee('title="نام دیگر"', false)->assertSee($dup->name);
        $this->get('/fa/libraries?q=' . urlencode($dup->name))->assertSee($kept->name);
        $this->getJson('/fa/api/suggestions/lookup?type=library&q=' . urlencode($dup->name))->assertJsonPath('0.id', $kept->id);

        $log = AuditLog::where('auditable_type', Library::class)->where('auditable_id', $kept->id)->where('action', 'merge')->sole();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');

        $restored = Library::findOrFail($dup->id);
        $this->assertSame([$dup->name, $dup->full_name], [$restored->name, $restored->full_name]);
        $this->assertNull(EntityRedirect::resolveTargetId('libraries', $dup->id));
        $m->refresh();
        $this->assertSame([$dup->id, $dup->name, 'شهر قدیم'], [$m->library_id, $m->library, $m->city]);
        $this->assertSame($dup->id, $volume->fresh()->library_id);
        $this->assertSame($dup->id, $moved->fresh()->metadata['former_locations'][0]['library_id']);
        $this->assertSame($dup->id, $open->fresh()->suggestable_id);
        $kept->refresh();
        $this->assertSame([null, null, null, 1], [$kept->aliases, $kept->full_name, $kept->description, $kept->manuscripts_count]);
        $this->assertSame(1, $restored->manuscripts_count);
        $this->assertSame('pending', $s->fresh()->status);
        $volume->delete();
    }

    public function test_a_renamed_library_keeps_its_former_name()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $library = $this->library('کتابخانۀ نام قدیم');
        $other = $this->library('کتابخانۀ همسایه');
        $m = $this->manuscript(['library_id' => $library->id, 'library' => $library->name, 'city' => $library->city]);
        $former = $library->name;
        $new = "کتابخانۀ نام تازه {$this->tag}";

        $this->relate($library, 'renamed', null)->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->relate($library, 'renamed', null, ['suggested_value' => $former])->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->relate($library, 'renamed', null, ['suggested_value' => $new])->assertOk();
        $s = $this->pendingFor($library);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('نام تازه:');

        // Another library of the same city already has that name: a merge, not a rename
        $this->approve($s, ['name' => $other->name, 'keep_former_name' => '1'])->assertSessionHasErrors('applied_value');
        $this->approve($s, ['name' => $new, 'keep_former_name' => '1'])->assertRedirect('/admin/suggestions');

        $library->refresh();
        $this->assertSame([$new, [$former]], [$library->name, $library->aliases]);
        $this->assertSame($new, $m->fresh()->library);

        $this->rollbackLatest($library);
        $library->refresh();
        $this->assertSame([$former, null], [$library->name, $library->aliases]);
        $this->assertSame($former, $m->fresh()->library);
        $this->assertSame('pending', $s->fresh()->status);

        // Only a misspelling: the former name is not kept
        $this->approve($s->fresh(), ['name' => $new, 'keep_former_name' => '0']);
        $this->assertSame([$new, null], [$library->fresh()->name, $library->fresh()->aliases]);

        // The admin form edits other names and brings the copies on manuscripts in step
        $this->actingAs($this->admin)->put(route('admin.libraries.update', $library), [
            'name' => $former, 'city' => $library->city, 'country' => 'ایران', 'aliases' => "نام یک\n\nنام دو",
        ])->assertRedirect();
        $this->assertSame([$former, ['نام یک', 'نام دو']], [$library->fresh()->name, $library->fresh()->aliases]);
        $this->assertSame($former, $m->fresh()->library);
    }

    public function test_undoing_a_manuscript_merge_restores_the_removed_copy()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $scribe = $this->person('کاتب نسخۀ بازگشتی');
        $kept = $this->manuscript(['shelfmark' => '۱۲۳']);
        $dup = $this->manuscript(['copy_date_raw' => '۱۰۹۵ق', 'scribe_id' => $scribe->id, 'scribe_name' => $scribe->name]);
        $third = $this->manuscript();
        $this->removedManuscripts[] = $dup->id;
        $scriptId = DB::table('scripts')->insertGetId(['name' => "خط آزمون {$this->tag}", 'slug' => 'test-script-' . uniqid()]);
        DB::table('manuscript_script')->insert(['manuscript_id' => $dup->id, 'script_id' => $scriptId]);
        $owner = DB::table('manuscript_people')->insertGetId(['manuscript_id' => $dup->id, 'name' => 'مالک', 'role' => 'owner']);
        $relation = DB::table('manuscript_relations')->insertGetId(['manuscript_id' => $dup->id, 'related_manuscript_id' => $third->id, 'type' => 'copied_from']);
        EntityRedirect::recordRedirect('manuscripts', 999999001, $dup->id);
        $this->suggest($dup, ['field_name' => 'folios', 'suggested_value' => '۱۰', 'rationale_citation' => 'شمارش'])->assertOk();
        $open = $this->pendingFor($dup);
        $before = $dup->fresh()->getAttributes();

        $this->relate($dup, 'duplicate', $kept)->assertOk();
        $s = $this->pendingFor($dup);
        $this->approve($s)->assertRedirect('/admin/suggestions');
        $this->assertSame([$kept->id, 1], [DB::table('manuscript_relations')->where('id', $relation)->value('manuscript_id'), $scribe->fresh()->manuscripts_count]);
        $this->assertSame($kept->id, EntityRedirect::resolveTargetId('manuscripts', 999999001));

        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $kept->id)->where('action', 'merge')->sole();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');

        $restored = Manuscript::findOrFail($dup->id);
        $this->assertSame(array_diff_key($before, ['updated_at' => 1]), array_diff_key($restored->getAttributes(), ['updated_at' => 1]));
        $kept->refresh();
        $this->assertSame([null, null, null], [$kept->copy_date_raw, $kept->copy_date_hijri_year, $kept->scribe_id]);
        $this->assertSame(0, DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', $kept->id)->count());
        $this->assertSame([$dup->id], DB::table('manuscript_people')->where('role', 'scribe')->where('person_id', $scribe->id)->pluck('manuscript_id')->all());
        $this->assertTrue(DB::table('manuscript_script')->where(['manuscript_id' => $dup->id, 'script_id' => $scriptId])->exists());
        $this->assertSame($dup->id, DB::table('manuscript_people')->where('id', $owner)->value('manuscript_id'));
        $this->assertSame($dup->id, DB::table('manuscript_relations')->where('id', $relation)->value('manuscript_id'));
        $this->assertSame($dup->id, $open->fresh()->suggestable_id);
        $this->assertNull(EntityRedirect::resolveTargetId('manuscripts', $dup->id));
        $this->assertSame($dup->id, EntityRedirect::resolveTargetId('manuscripts', 999999001));
        $this->assertSame(1, $scribe->fresh()->manuscripts_count);
        $this->assertSame(1, $dup->work->fresh()->manuscripts_count);
        $this->assertSame('pending', $s->fresh()->status);
        $this->get(route('manuscripts.show', $restored))->assertOk();

        // A second undo of the same log finds the record already back
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('error');
        EntityRedirect::where('source_id', 999999001)->delete();
        DB::table('scripts')->where('id', $scriptId)->delete();
    }

    public function test_undoing_a_work_merge_restores_the_work_and_its_copies()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $kept = $this->work(['primary_title' => 'عنوان ماندنی ' . $this->tag]);
        $dup = $this->work(['primary_title' => 'عنوان تکراری ' . $this->tag, 'composition_date_raw' => '۹۰۰ق', 'alternative_titles' => [['title' => 'عنوان دوم ' . $this->tag]]]);
        $same = $this->manuscript(['work_id' => $kept->id, 'city' => 'قم', 'library' => 'مرعشی', 'shelfmark' => '۵۵']);
        $copy = $this->manuscript(['work_id' => $dup->id, 'city' => 'قم', 'library' => 'مرعشی', 'shelfmark' => '۵۵', 'folios' => 80]);
        $other = $this->manuscript(['work_id' => $dup->id, 'city' => 'قم', 'library' => 'مرعشی', 'shelfmark' => '۵۶']);
        $this->removedManuscripts[] = $copy->id;
        $kept->update(['manuscripts_count' => 1]);
        $dup->update(['manuscripts_count' => 2]);
        $author = $this->person('پدیدآور اثر تکراری');
        DB::table('work_people')->insert(['role' => 'author', 'work_id' => $dup->id, 'person_id' => $author->id, 'position' => 0]);
        $subject = \App\Models\Subject::create(['name' => "موضوع آزمون {$this->tag}", 'slug' => 'test-subj-' . uniqid()]);
        $dup->subjects()->attach($subject->id);
        $referral = DB::table('referrals')->insertGetId(['source_title' => 'الف', 'target_title' => 'ب', 'target_work_id' => $dup->id, 'volume_number' => 1, 'page' => 1]);
        $before = $dup->fresh()->getAttributes();

        $this->relate($kept, 'duplicate', $dup)->assertOk();
        $s = $this->pendingFor($kept);
        $this->approve($s, ['keep' => 'source'])->assertRedirect('/admin/suggestions');
        $this->assertSame($kept->id, DB::table('referrals')->where('id', $referral)->value('target_work_id'), 'cross-references follow the kept work');
        $this->assertTrue($kept->subjects()->whereKey($subject->id)->exists());
        $this->assertSame(80, $same->fresh()->folios);

        $log = AuditLog::where('auditable_type', Work::class)->where('auditable_id', $kept->id)->where('action', 'merge')->sole();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');

        $restored = Work::findOrFail($dup->id);
        $this->assertSame(array_diff_key($before, ['updated_at' => 1]), array_diff_key($restored->getAttributes(), ['updated_at' => 1]));
        $this->assertSame([$dup->id, $dup->id], [$other->fresh()->work_id, Manuscript::findOrFail($copy->id)->work_id]);
        $this->assertSame([2, 1], [$restored->manuscripts_count, $kept->fresh()->manuscripts_count]);
        $this->assertNull($same->fresh()->folios);
        $kept->refresh();
        $this->assertSame([null, null, null], [$kept->alternative_titles, $kept->composition_date_raw, $kept->composition_year_hijri]);
        $this->assertFalse($kept->subjects()->whereKey($subject->id)->exists());
        $this->assertTrue($restored->subjects()->whereKey($subject->id)->exists());
        $this->assertSame([$dup->id], DB::table('work_people')->where('role', 'author')->where('person_id', $author->id)->pluck('work_id')->all());
        $this->assertSame($dup->id, DB::table('referrals')->where('id', $referral)->value('target_work_id'));
        $this->assertNull(EntityRedirect::resolveTargetId('works', $dup->id));
        $this->assertNull(EntityRedirect::resolveTargetId('manuscripts', $copy->id));
        $this->assertSame('pending', $s->fresh()->status);
        $this->get(route('works.show', $restored))->assertOk();
        DB::table('referrals')->where('id', $referral)->delete();
        $subject->delete();
    }

    protected function rollbackRemoval($record): void
    {
        $log = AuditLog::where('auditable_type', $record::class)->where('auditable_id', $record->id)->where('action', 'remove')->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
    }

    public function test_a_redundant_manuscript_is_removed_and_restored()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $scribe = $this->person('کاتب رکورد زائد');
        $m = $this->manuscript(['shelfmark' => 'زائد', 'scribe_id' => $scribe->id, 'scribe_name' => $scribe->name]);
        $other = $this->manuscript(['work_id' => $m->work_id]);
        $this->removedManuscripts[] = $m->id;
        $work = $m->work;
        $work->update(['manuscripts_count' => 2]);
        $relation = DB::table('manuscript_relations')->insertGetId(['manuscript_id' => $other->id, 'related_manuscript_id' => $m->id, 'type' => 'collated_with']);
        $before = $m->fresh()->getAttributes();

        // No text is needed beyond the explanation of the source
        $this->relate($m, 'redundant', null, ['rationale_citation' => ''])->assertStatus(422)->assertJsonValidationErrors('rationale_citation');
        $this->relate($m, 'redundant', null)->assertOk();
        $s = $this->pendingFor($m);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('حذف رکورد زائد');
        $this->approve($s)->assertRedirect('/admin/suggestions');

        $this->assertNull(Manuscript::find($m->id));
        $this->assertSame(1, $work->fresh()->manuscripts_count);
        $this->assertSame(0, $scribe->fresh()->manuscripts_count);
        $this->assertFalse(DB::table('manuscript_relations')->where('id', $relation)->exists());
        $this->get(route('manuscripts.show', ['id' => $m->id]))->assertRedirect(route('works.show', $work->fresh()));
        $this->assertSame(['applied' => true, 'removed_id' => $m->id], $s->fresh()->resolution);

        $this->rollbackRemoval($m);
        $restored = Manuscript::findOrFail($m->id);
        $this->assertSame(array_diff_key($before, ['updated_at' => 1]), array_diff_key($restored->getAttributes(), ['updated_at' => 1]));
        $this->assertSame([2, 1], [$work->fresh()->manuscripts_count, $scribe->fresh()->manuscripts_count]);
        $this->assertTrue(DB::table('manuscript_relations')->where('id', $relation)->exists());
        $this->assertSame('pending', $s->fresh()->status);
        $this->get(route('manuscripts.show', $restored))->assertOk();
    }

    public function test_a_redundant_work_or_person_goes_only_once_nothing_depends_on_it()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $work = $this->work(['primary_title' => 'سرعنوان زائد ' . $this->tag]);
        $m = $this->manuscript(['work_id' => $work->id]);
        $person = $this->person('عبارت زائد');
        $work->update(['author_id' => $person->id, 'author_name' => $person->name]);
        $referral = DB::table('referrals')->insertGetId(['source_title' => 'الف', 'target_title' => 'ب', 'target_work_id' => $work->id, 'volume_number' => 1, 'page' => 1]);

        $this->relate($work, 'redundant', null)->assertOk();
        $ws = $this->pendingFor($work);
        $this->relate($person, 'redundant', null)->assertOk();
        $ps = $this->pendingFor($person);

        // Still linked: the reviewer sees what blocks it and approval is refused
        $this->actingAs($this->admin)->get("/admin/suggestions/{$ws->id}")->assertOk()->assertSee('۱ نسخه پیوند دارد', false);
        $this->approve($ws)->assertSessionHasErrors('applied_value');
        $this->actingAs($this->admin)->get("/admin/suggestions/{$ps->id}")->assertOk()->assertSee('۱ اثر');
        $this->approve($ps)->assertSessionHasErrors('applied_value');
        $this->assertNotNull(Work::find($work->id));

        // Once its copy is moved elsewhere, the work goes; its author then has nothing left and goes too
        $m->update(['work_id' => $this->work()->id]);
        $this->approve($ws)->assertRedirect('/admin/suggestions');
        $this->assertNull(Work::find($work->id));
        $this->assertNull(DB::table('referrals')->where('id', $referral)->value('target_work_id'));
        $this->get(route('works.show', ['id' => $work->id]))->assertStatus(410)->assertSee('این اثر حذف شده است')->assertSee($work->primary_title);
        $this->approve($ps)->assertRedirect('/admin/suggestions');
        $this->assertNull(Person::find($person->id));
        $this->get(route('people.show', ['id' => $person->id]))->assertStatus(410)->assertSee('این شخص حذف شده است');

        // The work cannot come back before its author, whose link it restores
        $log = AuditLog::where('auditable_type', Work::class)->where('auditable_id', $work->id)->where('action', 'remove')->sole();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('error');
        $this->rollbackRemoval($person);
        $this->rollbackRemoval($work);
        $this->assertSame($person->id, Work::findOrFail($work->id)->author_id);
        $this->assertSame([$work->id], DB::table('work_people')->where('role', 'author')->where('person_id', $person->id)->pluck('work_id')->all());
        $this->assertSame($work->id, DB::table('referrals')->where('id', $referral)->value('target_work_id'));
        $this->assertSame(1, Person::find($person->id)->works_count);
        $this->assertSame(['pending', 'pending'], [$ws->fresh()->status, $ps->fresh()->status]);
        $this->get(route('works.show', Work::find($work->id)))->assertOk();
        DB::table('referrals')->where('id', $referral)->delete();
    }

    protected function rollbackSplit($record): void
    {
        $log = AuditLog::where('auditable_type', $record::class)->where('auditable_id', $record->id)->where('action', 'split')->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
    }

    public function test_a_conflated_work_is_split_and_the_split_undone()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $author = $this->person('پدیدآور اثر خلط‌شده');
        $work = $this->work(['primary_title' => 'اثر خلط‌شده ' . $this->tag, 'author_id' => $author->id, 'author_name' => $author->name]);
        $subject = \App\Models\Subject::create(['name' => "موضوع تفکیک {$this->tag}", 'slug' => 'test-subj-' . uniqid()]);
        $work->subjects()->attach($subject->id);
        $stay = $this->manuscript(['work_id' => $work->id]);
        $go = $this->manuscript(['work_id' => $work->id, 'shelfmark' => 'دیگر']);
        $work->update(['manuscripts_count' => 2]);

        $this->relate($work, 'conflated', null)->assertStatus(422)->assertJsonValidationErrors('suggested_value');
        $this->relate($work, 'conflated', null, ['suggested_value' => 'نسخۀ «دیگر» رسالۀ دیگری است'])->assertOk();
        $s = $this->pendingFor($work);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('عنوان اثر تازه')->assertSee('نسخه‌هایی که از اثر تازه‌اند');

        $this->approve($s, ['new_title' => 'رسالۀ جدا ' . $this->tag])->assertSessionHasErrors('applied_value');
        $this->approve($s, ['new_title' => 'رسالۀ جدا ' . $this->tag, 'author' => 'same', 'copy_subjects' => '1', 'manuscript_ids' => [$go->id]])->assertRedirect('/admin/suggestions');

        $created = Work::where('primary_title', 'رسالۀ جدا ' . $this->tag)->sole();
        $this->works[] = $created;
        $this->assertSame([$created->id, $work->id], [$go->fresh()->work_id, $stay->fresh()->work_id]);
        $this->assertSame([1, 1], [$work->fresh()->manuscripts_count, $created->manuscripts_count]);
        $this->assertSame([$author->id, $work->volume_number, $work->page_start], [$created->author_id, $created->volume_number, $created->page_start]);
        $this->assertTrue($created->subjects()->whereKey($subject->id)->exists());
        $this->assertSame(2, $author->fresh()->works_count);
        $this->assertSame(['applied' => true, 'created_id' => $created->id], $s->fresh()->resolution);
        $this->get(route('works.show', $created))->assertOk();

        $this->rollbackSplit($work);
        $this->assertNull(Work::find($created->id));
        $this->assertSame([$work->id, 2], [$go->fresh()->work_id, $work->fresh()->manuscripts_count]);
        $this->assertSame(1, $author->fresh()->works_count);
        $this->assertSame(1, $subject->fresh()->works_count);
        $this->assertSame('pending', $s->fresh()->status);
        $subject->delete();
    }

    public function test_a_conflated_person_is_split_and_the_split_undone()
    {
        \Illuminate\Support\Facades\Notification::fake();
        $person = $this->person('شخص خلط‌شده');
        $w1 = $this->work(['author_id' => $person->id, 'author_name' => $person->name]);
        $w2 = $this->work(['author_id' => $person->id, 'author_name' => $person->name]);
        $m1 = $this->manuscript(['scribe_id' => $person->id, 'scribe_name' => $person->name]);
        $m2 = $this->manuscript(['scribe_id' => $person->id, 'scribe_name' => $person->name]);
        $role = DB::table('manuscript_people')->insertGetId(['manuscript_id' => $m1->id, 'person_id' => $person->id, 'role' => 'owner']);
        $person->recountContributions();
        $this->assertSame([2, 2], [$person->fresh()->works_count, $person->fresh()->manuscripts_count]);

        $this->relate($person, 'conflated', null, ['suggested_value' => 'کاتب نسخۀ دوم هم‌نام اوست'])->assertOk();
        $s = $this->pendingFor($person);
        $this->actingAs($this->admin)->get("/admin/suggestions/{$s->id}")->assertOk()->assertSee('آثاری که از شخص تازه‌اند')->assertSee('نقش‌های دیگری که از شخص تازه‌اند');
        $this->approve($s, ['new_name' => 'هم‌نام ' . $this->tag])->assertSessionHasErrors('applied_value');
        $this->approve($s, ['new_name' => 'هم‌نام ' . $this->tag, 'death_year_hijri' => 1100, 'work_ids' => [$w2->id], 'manuscript_ids' => [$m2->id], 'role_ids' => [$role]])->assertRedirect('/admin/suggestions');

        $created = Person::where('name', 'هم‌نام ' . $this->tag)->sole();
        $this->assertSame([$person->id, $created->id], [$w1->fresh()->author_id, $w2->fresh()->author_id]);
        $this->assertSame([$person->id, $created->id], [$m1->fresh()->scribe_id, $m2->fresh()->scribe_id]);
        $this->assertSame([$w2->id], DB::table('work_people')->where('role', 'author')->where('person_id', $created->id)->pluck('work_id')->all());
        $this->assertSame([$m2->id], DB::table('manuscript_people')->where('role', 'scribe')->where('person_id', $created->id)->pluck('manuscript_id')->all());
        $this->assertSame($created->id, DB::table('manuscript_people')->where('id', $role)->value('person_id'));
        $this->assertSame([1, 1, 1100], [$created->works_count, $created->manuscripts_count, $created->death_year_hijri]);
        $this->assertSame([1, 1], [$person->fresh()->works_count, $person->fresh()->manuscripts_count]);
        $this->get(route('people.show', $created))->assertOk();

        $this->rollbackSplit($person);
        $this->assertNull(Person::find($created->id));
        $this->assertSame([$person->id, $person->id], [$w2->fresh()->author_id, $m2->fresh()->scribe_id]);
        $this->assertSame($person->id, DB::table('manuscript_people')->where('id', $role)->value('person_id'));
        $this->assertSame([2, 2], [$person->fresh()->works_count, $person->fresh()->manuscripts_count]);
        $this->assertSame('pending', $s->fresh()->status);
    }
}
