<?php

namespace Tests\Feature;

use App\Models\Cataloger;
use App\Models\Library;
use App\Support\TextSearch;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The searches of the site's small lists by part of a text (step 14.688): what is typed and the column are brought to
 * the same forms, so «علي» with the Arabic yeh finds «علی».
 */
class TextSearchTest extends TestCase
{
    public function test_the_column_is_brought_to_the_forms_of_what_is_typed(): void
    {
        foreach (['علي بن أبي طالب', 'كتابخانۀ  مدرسة', 'رحمٰن‌الرحيم', 'سنة ۱۳۴۵ و ١٢٣', "\u{200F}مُحَمَّد\u{00A0}ـــباقر", 'إحياء آثار مؤلفين', 'Latin Text'] as $text) {
            $column = trim(DB::selectOne('select ' . TextSearch::sql('?') . ' as v', [$text])->v);
            $this->assertSame(TextSearch::needle($text), $column, $text);
        }
    }

    public function test_an_empty_text_adds_nothing(): void
    {
        $query = TextSearch::where(Cataloger::query(), 'name', '  ');

        $this->assertStringNotContainsString('like', $query->toSql());
    }

    public function test_the_catalogers_are_found_however_the_name_was_typed(): void
    {
        Cataloger::create(['name' => 'علی صدرایی خویی', 'slug' => 'ts-' . uniqid()]);
        Cataloger::create(['name' => 'مُحمّد تقي دانش‌پژوه', 'slug' => 'ts-' . uniqid()]);

        $this->get('/fa/catalogers?q=' . urlencode('علي صدرائي'))->assertOk()->assertSee('علی صدرایی خویی');
        $this->get('/fa/catalogers?q=' . urlencode('محمد تقی دانش پژوه'))->assertOk()->assertSee('دانش‌پژوه');
        $this->get('/fa/catalogers?q=' . urlencode('علی'))->assertOk()->assertDontSee('دانش‌پژوه');
    }

    public function test_the_libraries_are_found_however_the_name_was_typed(): void
    {
        Library::create(['name' => 'کتابخانۀ آیت‌الله مرعشی', 'city' => 'قم', 'slug' => 'ts-' . uniqid()]);

        $this->get('/fa/libraries?q=' . urlencode('آيت الله مرعشي'))->assertOk()->assertSee('آیت‌الله مرعشی');
    }
}
