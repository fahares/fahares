<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EntityRedirect;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use Tests\TestCase;

/** people:fix-early (step 14.834): a death year, a work under a later namesake, and one author kept twice. */
class FixEarlyPeopleCommandTest extends TestCase
{
    private function person(string $name, ?string $life = null, array $more = []): Person
    {
        return Person::create($more + ['name' => $name, 'normalized_name' => $name, 'slug' => 'fep-' . uniqid(), 'life_dates_raw' => $life, 'is_author' => true])->refresh();
    }

    private function work(string $title, Person $author): Work
    {
        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'fep-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
            'author_id' => $author->id, 'author_name' => $author->name]);
    }

    public function test_it_corrects_moves_and_merges_once_and_leaves_what_a_reviewer_decided(): void
    {
        $wrongYear = $this->person('حمیدی آزمون', '- 319 قمری', ['death_year_gregorian' => 931]);
        $reviewed = $this->person('راوی آزمون', '- 319 قمری');
        AuditLog::create(['user_id' => null, 'auditable_type' => Person::class, 'auditable_id' => $reviewed->id, 'action' => 'verify',
            'old_values' => ['life_dates_raw' => '- 318 قمری'], 'new_values' => ['life_dates_raw' => '- 319 قمری', 'direct_edit' => true]]);
        $namesake = $this->person('محمد بن حبیب آزمون', '- 245 قمری');
        $author = $this->person('ابن حبیب آزمون', '- 245 قمری');
        $diwan = $this->work('دیوان آزمون', $namesake);
        $copy = Manuscript::create(['work_id' => $diwan->id, 'library' => 'کتابخانۀ آزمون', 'city' => 'تهران', 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'scribe_id' => $namesake->id, 'scribe_name' => $namesake->name, 'copy_date_raw' => '1104ق']);
        $twin = $this->person('شیبانی آزمون', '- 241 قمری');
        $kept = $this->person('ابن حنبل آزمون', '164-241 قمری');
        $zuhd = $this->work('الزهد آزمون', $twin);
        $this->assertSame(319, $wrongYear->death_year_hijri);

        $file = storage_path('framework/testing/fep-' . uniqid() . '.json');
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, json_encode(['step' => '0', 'life_dates' => [
            ['person' => $wrongYear->slug, 'from' => '- 319 قمری', 'to' => '- 219 قمری', 'gregorian' => 834, 'why' => 'آزمون'],
            ['person' => $reviewed->slug, 'from' => '- 319 قمری', 'to' => '- 219 قمری', 'why' => 'آزمون'],
        ], 'authors' => [
            ['work' => $diwan->id, 'title' => $diwan->primary_title, 'from' => $namesake->slug, 'to' => $author->slug, 'clear_life' => '- 245 قمری', 'why' => 'آزمون'],
        ], 'merges' => [
            ['removed' => $twin->slug, 'kept' => $kept->slug, 'why' => 'آزمون'],
        ]]));

        $this->artisan('people:fix-early', ['file' => $file, '--dry-run' => true])->expectsOutputToContain('4 written, 0 done before, 0 left (dry run).')->assertSuccessful();
        $this->assertSame(319, $wrongYear->refresh()->death_year_hijri);

        $this->artisan('people:fix-early', ['file' => $file])->expectsOutputToContain('3 written, 0 done before, 1 left.')->assertSuccessful();
        $wrongYear->refresh();
        $this->assertSame([219, 3, 834, 219, 219], [$wrongYear->death_year_hijri, $wrongYear->century_hijri, $wrongYear->death_year_gregorian, $wrongYear->death_from, $wrongYear->death_to]);
        $this->assertSame(319, $reviewed->refresh()->death_year_hijri);

        // the author's work is his; the scribe keeps his own copy, without the author's dates
        $this->assertSame($author->id, (int) $diwan->refresh()->author_id);
        $namesake->refresh();
        $this->assertSame($namesake->id, (int) $copy->refresh()->scribe_id);
        $this->assertNull($namesake->life_dates_raw);
        $this->assertNull($namesake->death_year_hijri);
        $this->assertNull($namesake->century_hijri);
        $this->assertNull($namesake->death_from);
        $this->assertFalse((bool) $namesake->is_author);
        $this->assertTrue((bool) $namesake->is_scribe);

        $this->assertNull(Person::find($twin->id));
        $this->assertSame($kept->id, (int) $zuhd->refresh()->author_id);
        $this->assertContains('شیبانی آزمون', $kept->refresh()->aliases);
        $this->assertSame($kept->id, (int) EntityRedirect::resolveTargetId('people', $twin->id));

        $this->artisan('people:fix-early', ['file' => $file])->expectsOutputToContain('0 written, 3 done before, 1 left.')->assertSuccessful();
        @unlink($file);
    }

    public function test_the_sites_file_is_whole(): void
    {
        $data = json_decode(file_get_contents(database_path('data/early_people_fixes.json')), true);
        $this->assertSame([1, 1, 1], [count($data['life_dates']), count($data['authors']), count($data['merges'])]);
    }
}
