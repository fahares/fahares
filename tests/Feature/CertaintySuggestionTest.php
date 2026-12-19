<?php

namespace Tests\Feature;

use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\ProtectedColumns;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The level of doubt as a suggestion (backlog item 18, step 14.773): the date, the scribe and the place of a copy and
 * the date of a work; once approved, it is protected from the batch commands and shown on the page
 */
class CertaintySuggestionTest extends TestCase
{
    use DatabaseTransactions;

    private User $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->member = User::create(['name' => 'پژوهشگر تردید', 'email' => 'cs-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        $this->member->markEmailAsVerified();
        $this->admin = User::create(['name' => 'داور تردید', 'email' => 'cs-admin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->admin->markEmailAsVerified();
    }

    private function work(array $attributes = []): Work
    {
        return Work::create($attributes + ['primary_title' => 'اثر تردید ' . uniqid(), 'clean_title' => 'اثر تردید', 'slug' => 'cs-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
    }

    private function suggest(Model $record, string $field, ?string $value)
    {
        return $this->actingAs($this->member)->postJson('/suggestions', ['type' => SuggestionRegistry::typeKey($record::class), 'id' => $record->id,
            'kind' => 'field', 'field_name' => $field, 'suggested_value' => $value, 'rationale_citation' => 'مأخذ آزمون']);
    }

    private function approve(Model $record, array $extra = []): void
    {
        $s = FieldSuggestion::where('suggestable_type', $record::class)->where('suggestable_id', $record->id)->where('status', 'pending')->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post(route('admin.suggestions.approve', $s), $extra + ['applied_value' => $s->suggested_value, 'revision_category' => 'scholarly_correction'])
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $s->fresh()->status);
    }

    public function test_the_level_of_a_copys_date_scribe_and_place_is_a_suggestion(): void
    {
        $scribe = Person::create(['name' => 'کاتب آزمون تردید', 'normalized_name' => 'کاتب آزمون تردید', 'slug' => 'cs-p-' . uniqid()]);
        $copy = Manuscript::create(['work_id' => $this->work()->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'shelfmark' => '77',
            'copy_date_raw' => '1050ق', 'copy_place' => 'اصفهان', 'scribe_name' => $scribe->name, 'scribe_id' => $scribe->id]);
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'person_id' => $scribe->id, 'role' => 'scribe', 'position' => 0]);
        $this->assertNull($copy->fresh()->copy_date_certainty);

        // a value not in the list is refused
        $this->suggest($copy, 'copy_date_certainty', 'شاید')->assertStatus(422);

        $this->suggest($copy, 'copy_date_certainty', 'مشکوک')->assertOk();
        $this->approve($copy);
        $this->assertSame('doubtful', $copy->fresh()->copy_date_certainty);
        // no hedge word in the text says it, so the Persian page marks it
        $this->get(route('manuscripts.show', $copy))->assertSee('data-certainty="doubtful"', false);

        // the batch command that reads the dates again leaves the reviewer's level alone
        $this->assertSame([], ProtectedColumns::for(Manuscript::class, [$copy->id])->strip($copy->id, ['copy_date_certainty' => null]));
        $this->artisan('fahares:fill-copy-date-ranges', ['--apply' => true, '--show' => 0])->assertSuccessful();
        $this->assertSame('doubtful', $copy->fresh()->copy_date_certainty);

        $this->suggest($copy, 'scribe_certainty', 'محتمل')->assertOk();
        $this->approve($copy);
        $this->assertSame('probable', $copy->fresh()->scribe_certainty);
        // ...which is the level of the scribe's row too, as his page shows it
        $this->assertSame('probable', DB::table('manuscript_people')->where('manuscript_id', $copy->id)->value('certainty'));

        $this->suggest($copy, 'copy_place_certainty', 'مشکوک')->assertOk();
        $this->approve($copy);
        $this->assertSame(['doubtful', 'اصفهان'], [$copy->fresh()->copy_place_certainty, $copy->fresh()->copy_place]);

        // «without doubt» is the reviewer's «certain», which shows no mark
        $this->suggest($copy, 'copy_place_certainty', 'بی‌تردید')->assertOk();
        $this->approve($copy, ['previous_standing' => 'superseded', 'public_note' => 'در مأخذ بی‌تردید آمده است.']);
        $this->assertSame('certain', $copy->fresh()->copy_place_certainty);
        $this->assertSame('بی‌تردید', SuggestionRegistry::currentValue($copy->fresh(), ['name' => 'copy_place_certainty'] + SuggestionRegistry::recordFields($copy->fresh())['copy_place_certainty']));
    }

    public function test_a_level_given_with_the_date_stands_over_the_one_its_text_says(): void
    {
        $work = $this->work(['composition_date_raw' => '1090ق']);
        $this->suggest($work, 'composition_date_certainty', 'محتمل')->assertOk();
        $this->approve($work);
        $this->assertSame('probable', $work->fresh()->composition_date_certainty);

        // a new date reads its level from its text again, unless one is given in the same save
        $work->fresh()->forceFill(['composition_date_raw' => '1091ق'])->save();
        $this->assertNull($work->fresh()->composition_date_certainty);
        $work->fresh()->forceFill(['composition_date_raw' => '1092ق', 'composition_date_certainty' => 'doubtful'])->save();
        $this->assertSame('doubtful', $work->fresh()->composition_date_certainty);
    }
}
