<?php

namespace Tests\Feature;

use App\Support\MelliSeries;
use App\Support\SeriesMarks;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The rows of the Faculty of Theology's library (step 14.754) are number series beside the National Library's: «210ج»
 * and «210د» are two books, and Fankha prints both «210».
 */
class SeriesMarksTest extends TestCase
{
    private ?int $made = null;

    protected function tearDown(): void
    {
        if ($this->made !== null) {
            DB::table('libraries')->where('id', $this->made)->delete();
        }
        parent::tearDown();
    }

    public function test_a_row_letter_is_not_part_of_the_printed_number(): void
    {
        $this->assertSame('ج', SeriesMarks::row('210ج'));
        $this->assertSame('د', SeriesMarks::row('155/4د'));
        $this->assertNull(SeriesMarks::row('210'));
        $this->assertSame('210', SeriesMarks::bare('rows', '210ج'));
        $this->assertSame('155/4', SeriesMarks::bare('rows', '155/4 د'));
        $this->assertSame('2897/1', SeriesMarks::bare('melli', '2897/1-ف'));
        // elsewhere a closing letter is the library's own
        $this->assertSame('1125الف', SeriesMarks::bare(null, '1125الف'));
        $this->assertSame('3810ج', SeriesMarks::bare(null, '3810ج'));
    }

    public function test_a_printed_number_is_found_and_written_with_the_copys_row(): void
    {
        $this->assertSame(['210', '210ب', '210ج', '210د'], SeriesMarks::forms('rows', '210'));
        $this->assertSame(['210'], SeriesMarks::forms(null, '210'));
        $this->assertSame('210ج', SeriesMarks::carry('rows', '2100ج', '210'));
        $this->assertSame('210', SeriesMarks::carry('rows', '2100', '210'));
        $this->assertSame('210ب', SeriesMarks::carry('rows', '2100ج', '210ب'));
        $this->assertSame('2897-ع', SeriesMarks::carry('melli', '2879-ع', '2897'));
        $this->assertSame('210', SeriesMarks::carry(null, '2100ج', '210'));
    }

    public function test_the_kind_follows_the_library(): void
    {
        $id = DB::table('libraries')->where('slug', SeriesMarks::ROWS_LIBRARY_SLUG)->value('id')
            ?? ($this->made = DB::table('libraries')->insertGetId(['city' => 'تهران', 'name' => 'الهیات', 'slug' => SeriesMarks::ROWS_LIBRARY_SLUG]));
        $this->assertSame('rows', SeriesMarks::kind($id));
        $other = DB::table('libraries')->where('slug', '!=', SeriesMarks::ROWS_LIBRARY_SLUG)->where('slug', '!=', MelliSeries::LIBRARY_SLUG)->value('id');
        $this->assertNull(SeriesMarks::kind($other));
        $this->assertNull(SeriesMarks::kind(null));
    }
}
