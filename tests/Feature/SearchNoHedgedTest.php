<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Support\SearchFilters;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The search option «آنچه فهرست‌نگار با تردید آورده در نتایج نیاید» (backlog item 18, step 14.773): each filter leaves
 * out what the cataloguer gave with doubt in its own field
 */
class SearchNoHedgedTest extends TestCase
{
    use DatabaseTransactions;

    private Person $person;

    private array $copies = [];

    private array $works = [];

    protected function setUp(): void
    {
        parent::setUp();
        $library = Library::create(['name' => 'کتابخانۀ آزمون تردید', 'city' => 'قم', 'slug' => 'nh-' . uniqid()]);
        $this->person = Person::create(['name' => 'شخص آزمایشی تردید جستجو', 'normalized_name' => 'شخص آزمایشی تردید جستجو', 'slug' => 'nh-' . uniqid()]);
        foreach (['plain' => null, 'hedged' => 'probable'] as $key => $level) {
            $w = Work::create(['primary_title' => "اثر {$key} آزمون تردید", 'clean_title' => "اثر {$key} آزمون تردید", 'slug' => 'nh-' . uniqid(),
                'volume_number' => 1, 'page_start' => 1, 'composition_date_raw' => '1090ق', 'composition_year_hijri' => 1090]);
            DB::table('works')->where('id', $w->id)->update(['composition_date_certainty' => $level]);
            DB::table('work_people')->insert(['work_id' => $w->id, 'person_id' => $this->person->id, 'role' => 'author', 'position' => 0,
                'certainty' => $level ? 'doubtful' : null]);
            $m = Manuscript::create(['work_id' => $w->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'library_id' => $library->id,
                'library' => $library->name, 'city' => 'قم', 'shelfmark' => "تردید {$key} " . $w->id, 'raw_text' => '1. قم', 'copy_date_raw' => '1050ق']);
            DB::table('manuscripts')->where('id', $m->id)->update(['copy_date_from' => 1050, 'copy_date_to' => 1050, 'copy_date_certainty' => $level,
                'copy_place' => 'اصفهان', 'copy_place_certainty' => $level ? 'doubtful' : null]);
            DB::table('manuscript_people')->insert(['manuscript_id' => $m->id, 'person_id' => $this->person->id, 'role' => 'scribe', 'position' => 0,
                'certainty' => $level]);
            $this->works[$key] = $w->id;
            $this->copies[$key] = $m->id;
        }
    }

    private function filters(string $type, array $query): SearchFilters
    {
        return SearchFilters::fromRequest(Request::create('/search', 'GET', $query), $type);
    }

    private function copies(array $query): array
    {
        return $this->filters('manuscripts', $query)->apply(Manuscript::query())->whereIn('manuscripts.id', $this->copies)
            ->orderBy('manuscripts.id')->pluck('manuscripts.id')->all();
    }

    private function works(array $query): array
    {
        return $this->filters('works', $query)->apply(Work::query())->whereIn('works.id', $this->works)->orderBy('works.id')->pluck('works.id')->all();
    }

    public function test_each_filter_leaves_out_its_own_doubt()
    {
        $both = array_values($this->copies);
        $plain = [$this->copies['plain']];
        $this->assertSame($both, $this->copies(['century' => '11']));
        $this->assertSame($plain, $this->copies(['century' => '11', 'no_hedged' => '1']));
        $this->assertSame($plain, $this->copies(['year_from' => '1040', 'year_to' => '1060', 'no_hedged' => '1']));
        $this->assertSame($plain, $this->copies(['scribe_id' => (string) $this->person->id, 'no_hedged' => '1']));
        $this->assertSame($plain, $this->copies(['author_id' => (string) $this->person->id, 'no_hedged' => '1']));
        // alone it narrows nothing
        $this->assertSame($both, $this->copies(['no_hedged' => '1']));

        $this->assertSame(array_values($this->works), $this->works(['author_id' => (string) $this->person->id]));
        $this->assertSame([$this->works['plain']], $this->works(['author_id' => (string) $this->person->id, 'no_hedged' => '1']));
        $this->assertSame([$this->works['plain']], $this->works(['century' => '11', 'no_hedged' => '1']));
    }

    public function test_the_engine_filter_reads_the_fields_of_doubt()
    {
        $id = $this->person->id;
        $this->assertSame("(scribe_ids = {$id} AND NOT hedged_scribe_ids = {$id}) AND (copy_from >= 1001 AND copy_to <= 1100 AND copy_hedged != true)",
            $this->filters('manuscripts', ['scribe_id' => (string) $id, 'century' => '11', 'no_hedged' => '1'])->engine());
        $this->assertSame("(author_ids = {$id} AND NOT hedged_author_ids = {$id}) AND (era_year >= 1001 AND era_year <= 1100 AND era_hedged != true)",
            $this->filters('works', ['author_id' => (string) $id, 'century' => '11', 'no_hedged' => '1'])->engine());
        $this->assertNull($this->filters('manuscripts', ['no_hedged' => '1'])->engine());
        $this->assertContains('آنچه فهرست‌نگار با تردید آورده در نتایج نیاید', array_column($this->filters('works', ['no_hedged' => '1'])->active(), 0));
    }

    public function test_the_search_documents_carry_the_fields_of_doubt()
    {
        $load = fn ($model, int $id) => $model->makeAllSearchableUsing($model->newQuery())->whereKey($id)->first()->toSearchableArray();
        $hedged = $load(new Manuscript, $this->copies['hedged']);
        $this->assertTrue($hedged['copy_hedged']);
        $this->assertTrue($hedged['place_hedged']);
        $this->assertSame([$this->person->id], $hedged['hedged_scribe_ids']);
        $this->assertSame([$this->person->id], $hedged['hedged_author_ids']);
        $plain = $load(new Manuscript, $this->copies['plain']);
        $this->assertFalse($plain['copy_hedged']);
        $this->assertSame([], $plain['hedged_scribe_ids']);

        $work = $load(new Work, $this->works['hedged']);
        $this->assertTrue($work['era_hedged']);
        $this->assertSame([$this->person->id], $work['hedged_author_ids']);
        $this->assertFalse($load(new Work, $this->works['plain'])['era_hedged']);

        $this->artisan('fahares:reindex-hedged', ['--count' => true])->assertSuccessful();
    }
}
