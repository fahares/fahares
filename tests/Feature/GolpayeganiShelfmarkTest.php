<?php

namespace Tests\Feature;

use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Work;
use App\Support\ShownShelfmark;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Backlog item 197: Golpayegani's double number «6824/4-35/4» (the copy «6824/4» and a second number «35/4») is shown
 * right to left, its first number on the right, on every page; the stored shelfmark is never changed.
 */
class GolpayeganiShelfmarkTest extends TestCase
{
    use DatabaseTransactions;

    private const PAIR = "\u{2067}\u{2066}۶۸۲۴/۴\u{2069}-\u{2066}۳۵/۴\u{2069}\u{2069}";

    private function copy(string $libraryName, string $shelfmark, string $city = 'قم'): Manuscript
    {
        $work = Work::create(['primary_title' => 'اثر آزمایشی دوشماره', 'clean_title' => 'اثر آزمایشی دوشماره',
            'slug' => 'pair-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $library = Library::create(['name' => $libraryName, 'city' => $city, 'slug' => 'lib-' . uniqid()]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id, 'library' => $library->name, 'city' => $city, 'shelfmark' => $shelfmark,
            'raw_text' => '1. ' . $city . '؛ ' . $libraryName . '؛ ' . $shelfmark]);
    }

    public function test_only_a_library_that_writes_pairs_has_its_shelfmark_laid_out_right_to_left(): void
    {
        $this->assertTrue(ShownShelfmark::pairs('گلپایگانی', 'قم'));
        $this->assertTrue(ShownShelfmark::pairs('گلپايگانی', 'قم'));
        $this->assertTrue(ShownShelfmark::pairs('گلپایگانی', null));
        $this->assertFalse(ShownShelfmark::pairs('مسجد جامع گلپایگان', 'گلپایگان'));
        $this->assertFalse(ShownShelfmark::pairs('گلپایگانی', 'گلپایگان'));
        $this->assertFalse(ShownShelfmark::pairs(null, 'قم'));

        $this->assertSame(self::PAIR, ShownShelfmark::of('6824/4-35/4', 'گلپایگانی', 'قم'));
        // a range of another library keeps its order
        $this->assertSame('۱۰۴۲-۱۰۴۵', ShownShelfmark::of('1042-1045', 'شاهچراغ', 'شیراز'));
    }

    public function test_the_record_page_shows_the_pair_and_the_stored_shelfmark_stays(): void
    {
        $copy = $this->copy('گلپایگانی', '6824/4-35/4');

        $page = $this->get(route('manuscripts.show', $copy))->assertOk()->getContent();
        $this->assertStringContainsString('<span dir="ltr">' . self::PAIR . '</span>', $page);
        $this->assertStringNotContainsString('<span dir="ltr">۶۸۲۴/۴-۳۵/۴</span>', $page);
        // the page title too
        $this->assertMatchesRegularExpression('~<title>[^<]*\x{2067}\x{2066}6824/4\x{2069}-\x{2066}35/4\x{2069}\x{2069}~u', $page);

        $this->assertSame('6824/4-35/4', $copy->fresh()->shelfmark);
        $this->assertSame(self::PAIR, $copy->fresh()->shownShelfmark());
    }

    public function test_the_arabic_page_shows_the_pair_in_its_digits(): void
    {
        config(['app.url' => 'http://localhost', 'locales.supported.ar.status' => 'public']);
        $copy = $this->copy('گلپایگانی', '6824/4-35/4');

        $this->get(route('ar.manuscripts.show', $copy))->assertOk()
            ->assertSee("\u{2067}\u{2066}٦٨٢٤/٤\u{2069}-\u{2066}٣٥/٤\u{2069}\u{2069}", false);
    }

    public function test_the_library_list_shows_the_pair(): void
    {
        $copy = $this->copy('گلپایگانی', '6824/4-35/4');

        $this->get(route('libraries.show', $copy->libraryRecord))->assertOk()->assertSee(self::PAIR, false);
    }

    public function test_another_library_is_shown_as_before(): void
    {
        $copy = $this->copy('کتابخانۀ آزمایشی', '6824/4-35/4');

        $page = $this->get(route('manuscripts.show', $copy))->assertOk()->getContent();
        $this->assertStringContainsString('<span dir="ltr">۶۸۲۴/۴-۳۵/۴</span>', $page);
        $this->assertStringNotContainsString("\u{2067}", $page);
    }

    public function test_a_suggested_shelfmark_is_shown_as_the_copy_shows_its_own(): void
    {
        $copy = $this->copy('گلپایگانی', '6824/4-35/4');
        $s = new FieldSuggestion(['field_name' => 'shelfmark', 'current_value' => '6824/4-35/4', 'suggested_value' => '35/4-6824/4']);
        $s->kind = 'field';
        $s->suggestable()->associate($copy);

        $this->assertSame("\u{2067}\u{2066}35/4\u{2069}-\u{2066}6824/4\u{2069}\u{2069}", $s->shownValue($s->suggested_value));
        $s->field_name = 'scribe_name';
        $this->assertSame('35/4-6824/4', $s->shownValue('35/4-6824/4'));
    }
}
