<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Person;
use App\Models\PersonReview;
use App\Models\User;
use App\Services\PersonMerger;
use Tests\TestCase;

/** The merge's leftovers (backlog item 100): the namesake queue's merge through the comparison, and the values past merges dropped */
class MergeLeftoversTest extends TestCase
{
    private function person(string $name, array $more = []): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'merge-left-' . uniqid(), 'is_scribe' => true] + $more);
    }

    public function test_the_namesake_queue_merges_its_people_one_by_one_through_the_comparison(): void
    {
        $admin = User::create(['name' => 'مدیر ادغام', 'email' => 'merge-left-' . uniqid() . '@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $kept = $this->person('محمد بن علی', ['death_year_hijri' => 1050]);
        $one = $this->person('محمد بن علی', ['death_year_hijri' => 1055]);
        $two = $this->person('محمد بن علی', []);
        $review = PersonReview::create(['type' => 'duplicate', 'key' => 'merge-left-' . uniqid(), 'person_ids' => [$kept->id, $one->id, $two->id],
            'tier' => 'review', 'reason' => 'test', 'status' => 'open']);

        $this->actingAs($admin)->get(route('admin.person-reviews.index'))->assertOk()->assertSee('data-compare-merge', false);
        $query = ['person_review' => $review->id, 'merge_ids' => [$kept->id, $one->id, $two->id], 'target_id' => $kept->id];
        $this->get(route('admin.people.merge', $query))->assertOk()->assertSee('data-review-merge', false)->assertSee('سال وفات');

        // the first: its other death year stays as a reading of the kept person
        $this->post(route('admin.people.merge'), $query + ['source_id' => $one->id, 'compared' => $one->id . '-' . $kept->id, 'fields' => ['death_year_hijri' => 'reading']])
            ->assertRedirect(route('admin.people.merge', $query));
        $this->assertNull(Person::find($one->id));
        $this->assertSame('open', $review->fresh()->status);
        $this->assertTrue(FieldSuggestion::where('suggestable_id', $kept->id)->where('field_name', 'death_year_hijri')->where('standing', 'alternative')->exists());
        $this->assertSame('person review', AuditLog::where('action', 'merge')->where('auditable_id', $kept->id)->latest('id')->first()->new_values['reason']);

        // the last closes the review
        $this->post(route('admin.people.merge'), $query + ['source_id' => $two->id])->assertRedirect(route('admin.person-reviews.index'));
        $this->assertSame('merged', $review->fresh()->status);
        $this->assertSame($kept->id, $review->fresh()->decision['target_id']);
    }

    public function test_the_values_past_merges_dropped_are_listed(): void
    {
        $kept = $this->person('حسن کاشی');
        $gone = $this->person('حسن کاشی', ['death_year_hijri' => 1100]);
        app(PersonMerger::class)->merge($gone, $kept, null, null, fields: ['death_year_hijri' => 'target']);
        $keptToo = $this->person('علی قمی', ['death_year_hijri' => 900]);
        $other = $this->person('علی قمی', ['death_year_hijri' => 905]);
        app(PersonMerger::class)->merge($other, $keptToo);

        $csv = storage_path('app/lost-' . uniqid() . '.csv');
        $this->artisan('merges:lost-values', ['--type' => 'person', '--csv' => $csv])->assertSuccessful();
        $rows = array_map('str_getcsv', file($csv, FILE_IGNORE_NEW_LINES));
        unlink($csv);
        $mine = array_values(array_filter($rows, fn ($r) => in_array($r[3] ?? null, [(string) $kept->id, (string) $keptToo->id], true)));
        // the dropped year of the first is listed; the second's became a reading
        $this->assertCount(1, $mine);
        $this->assertSame(['death_year_hijri', 'empty'], [$mine[0][5], $mine[0][6]]);
    }

    public function test_apply_fills_the_empty_field_records_the_other_value_as_a_reading_and_is_undone_from_the_log(): void
    {
        $kept = $this->person('جعفر یزدی', ['life_dates_raw' => 'سدۀ ۱۱']);
        $gone = $this->person('جعفر یزدی', ['death_year_hijri' => 1120, 'life_dates_raw' => '1050 - 1120 قمری']);
        app(PersonMerger::class)->merge($gone, $kept, null, null, fields: ['death_year_hijri' => 'target', 'life_dates_raw' => 'target']);
        $this->assertNull($kept->fresh()->death_year_hijri);
        $since = now()->subMinute()->format('Y-m-d H:i:s');

        $this->artisan('merges:lost-values', ['--type' => 'person', '--since' => $since, '--apply' => true])->assertSuccessful();
        $this->assertSame(1120, (int) $kept->fresh()->death_year_hijri);
        $this->assertSame('سدۀ ۱۱', $kept->fresh()->life_dates_raw);
        $reading = FieldSuggestion::where('suggestable_type', Person::class)->where('suggestable_id', $kept->id)->where('field_name', 'life_dates_raw')->where('standing', 'alternative')->first();
        $this->assertSame('1050 - 1120 قمری', $reading?->suggested_value);

        // a second run finds nothing left
        $csv = storage_path('app/lost-' . uniqid() . '.csv');
        $this->artisan('merges:lost-values', ['--type' => 'person', '--since' => $since, '--csv' => $csv])->assertSuccessful();
        $this->assertCount(0, array_filter(array_map('str_getcsv', file($csv, FILE_IGNORE_NEW_LINES)), fn ($r) => ($r[3] ?? null) === (string) $kept->id));
        unlink($csv);

        // undone from the audit log: the year empties again and the reading goes
        $log = AuditLog::where('auditable_id', $kept->id)->where('action', 'update')->latest('id')->first();
        $this->assertSame('merges:lost-values', $log->new_values['reason']);
        $admin = User::create(['name' => 'مدیر بازگردانی', 'email' => 'merge-undo-' . uniqid() . '@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertNull($kept->fresh()->death_year_hijri);
        $this->assertNull(FieldSuggestion::find($reading->id));
    }
}
