<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceVolume;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Pages of records with thousands of rows under them do not grow in queries with those rows (step 14.920) */
class HeavyPagesTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_source_page_reads_its_volumes_together()
    {
        $source = Source::create(['code' => 'heavy-' . uniqid(), 'title' => 'فهرست آزمایشی پرجلد', 'kind' => Source::KIND_LIBRARY_CATALOGUE]);
        $volume = fn (int $n) => SourceVolume::create(['source_id' => $source->id, 'volume_number' => $n, 'title' => "جلد آزمایشی {$n}", 'publication_year' => 1400 + $n]);
        $queries = function () use ($source) {
            $this->get(route('sources.show', $source->code))->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('sources.show', $source->code))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $volume(1);
        $volume(2);
        $two = $queries();
        foreach (range(3, 12) as $n) {
            $volume($n);
        }
        $this->assertLessThanOrEqual($two + 2, $queries());

        // the values read together are the ones read one by one
        $fields = array_filter(SuggestionRegistry::recordFields($source), fn ($field) => isset($field['child']));
        $this->assertCount(24, $fields);
        $rows = SuggestionRegistry::childRows($fields);
        foreach ($fields as $name => $field) {
            $field = ['name' => $name] + $field;
            $this->assertSame(SuggestionRegistry::currentValue($source, $field), SuggestionRegistry::currentValue($source, $field, $rows));
        }
    }
}
