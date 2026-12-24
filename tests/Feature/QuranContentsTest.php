<?php

namespace Tests\Feature;

use App\Models\Manuscript;
use App\Models\Work;
use App\Support\Quran;
use App\Support\QuranContents;
use Tests\TestCase;

/** The verses a copy of the Qur'an holds, on its page (step 14.811). */
class QuranContentsTest extends TestCase
{
    private function of(array $quran, array $record = []): ?array
    {
        return QuranContents::of(new Manuscript(['metadata' => ['islamicworks' => $record + ['quran' => $quran]]]));
    }

    public function test_the_ranges_are_named_by_their_suras_and_the_verses_counted_once()
    {
        $this->assertSame([114, 6236], [count(Quran::AYAHS), array_sum(Quran::AYAHS)]);
        $quran = $this->of(['ranges' => ['2:280-2:286', '21:19-21:36', '39:6', '112:1-112:4', '2:265-3:4', '7:300', 'x'], 'precision' => 'exact',
            'source' => 'Corpus Coranicum, Manuscripta Coranica (Berlin-Brandenburg Academy of Sciences), folio-by-folio contents']);
        $this->assertSame(['بقره ۲۶۵ تا آل عمران ۴', 'بقره ۲۸۰ تا ۲۸۶', 'انبیاء ۱۹ تا ۳۶', 'زمر ۶', 'اخلاص'], $quran['ranges']);
        $this->assertSame([22 + 4 + 18 + 1 + 4, false, false, null, 'Corpus Coranicum'], [$quran['verses'], $quran['at_least'], $quran['dispersed'], $quran['note'], $quran['source']]);

        // suras only: no number of verses is told, nor of a text known by its two ends
        $suras = $this->of(['ranges' => ['13-17', '18'], 'precision' => 'suras', 'source' => 'the sources cited on this entry']);
        $this->assertSame([['رعد تا اسراء', 'کهف'], null, 'Early Islamic Works'], [$suras['ranges'], $suras['verses'], $suras['source']]);
        $this->assertStringContainsString('تنها سوره‌ها', $suras['note']);
        $this->assertNull($this->of(['ranges' => ['2:144-59:18'], 'precision' => 'bounds'])['verses']);

        $this->assertTrue($this->of(['ranges' => ['1:1-114:6'], 'precision' => 'exact'])['whole']);
        $this->assertNull($this->of(['ranges' => [], 'precision' => 'exact']));
        $this->assertNull(QuranContents::of(new Manuscript));
    }

    public function test_every_range_and_note_of_the_data_is_read()
    {
        $data = json_decode(file_get_contents(database_path('data/catalogue_copies/islamicworks-quran.json')), true);
        $notes = (new \ReflectionClass(QuranContents::class))->getConstant('NOTES');
        foreach ($data['libraries'] as $library) {
            foreach ($library['copies'] as $copy) {
                $quran = $copy['islamicworks']['quran'] ?? [];
                $this->assertCount(count($quran['ranges'] ?? []), $this->of($quran)['ranges'] ?? [], $copy['islamicworks']['record']);
                $this->assertTrue(! isset($quran['note']) || isset($notes[$quran['note']]), $quran['note'] ?? '');
            }
        }
    }

    public function test_the_page_shows_the_verses_in_its_language()
    {
        $work = Work::create(['primary_title' => 'قرآن آزمون', 'clean_title' => 'قرآن آزمون', 'slug' => 'quran-contents-' . uniqid()]);
        $copy = fn (array $record) => Manuscript::create(['work_id' => $work->id, 'shelfmark' => 'QC ' . uniqid(), 'city' => 'پاریس', 'library' => 'کتابخانۀ آزمون', 'metadata' => ['islamicworks' => $record]]);
        $leaf = $copy(['record' => 'codex', 'pieces' => 2, 'quran' => ['ranges' => array_map(fn ($n) => "2:{$n}", range(1, 28, 2)), 'precision' => 'partial']]);
        $page = $this->followingRedirects()->get(route('manuscripts.show', $leaf->id))->assertOk()
            ->assertSee('آیه‌های نسخه')->assertSee('دست‌کم ۱۴ آیه از ۶٬۲۳۶ آیۀ قرآن')->assertSee('۲ بازۀ دیگر')->assertSee('نه تنها پارۀ این کتابخانه');
        $this->assertStringContainsString('بقره ۲۷', $page->getContent());
        $whole = $copy(['record' => 'whole', 'quran' => ['ranges' => ['1:1-114:6'], 'precision' => 'exact']]);
        $this->followingRedirects()->get(route('manuscripts.show', $whole->id))->assertOk()->assertSee('همۀ قرآن')->assertDontSee('نه تنها پارۀ این کتابخانه');
        $none = $copy(['record' => 'none']);
        $this->followingRedirects()->get(route('manuscripts.show', $none->id))->assertOk()->assertDontSee('data-quran-contents', false);

        app()->setLocale('ar');
        $this->assertSame(['البقرة ١', 'من البقرة ٢٦٥ إلى آل عمران ٤'], $this->of(['ranges' => ['2:1', '2:265-3:4'], 'precision' => 'exact'])['ranges']);
        app()->setLocale('fa');
    }
}
