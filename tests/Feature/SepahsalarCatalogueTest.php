<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Sources\Extractors\SepahsalarCatalogueExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The catalogue of the Sepahsalar school. */
class SepahsalarCatalogueTest extends TestCase
{
    use RefreshDatabase;

    /** Vols 3 and 4: the shelfmark alone on its line. */
    private const LINED = [
        15 => "(۸۷۶) جامع العلوم (کلیات . فارسی)\nاز امام فخرالدین رازی .\n۹۶۸\nش۴ دفتر (ص۸۸ ) بخشی از کتاب است .\n۷۴۹۷\nنسخ سدۀ یازدهم .\n۲۴۹ گ ۱۲×۲۱/۵ و۱۹س (سپه ۱: ۳۷۹ ).\n(۸۷۷)\nجامع المقاصد\n(فقه . عربی)\nاز محقق کرکی .",
        16 => "۲۲۸ صدر\nنستعلیق .\n۱۰۰ گ ۱۰×۲۰ .\n۲۲۸\nنسخ .\n۹۰ گ ۱۰×۲۰ .\n(۸۷۸) جبر (ریاضی . فارسی)\nرساله‌ایست .\n۹۶۸\nش ۵ دفتر ، ۹۰ - ۹۵ .",
    ];

    /** Vol. 5: the copy's text beside its shelfmark, and works without a number. */
    private const INLINE = [
        250 => "(۱۸۶۰) الشفاء : از ابن سیناست .\nآغاز : بسمله .\n۱۴۳۶ : نسخ سدۀ ۱۱ .\nکاغذ سپاهانی - جلد تیماج ، ۱۰۰ گ ۱۰×۲۰ - ۱۵س ۵×۱۲ .\nشمس المعارف : از بونی است .\n۵۷۵ : ش ۲ دفتر ، ۱پ - ۲۰ر .\n۲۹۱۲ : ش ۳ دفتر ، ۳۰پ - ۴۰ر .\nفتح‌الابواب ، این رسالۀ عرفانی از جمالی است .\nآغاز : بسمله .\n۲۲۹ : ش ۳ دفتر .",
        251 => "رساله‌های بهبهانی : چندین رساله از اوست .\n۱ - الفوائد .\nآغاز : یکم .\n۹۰۷ : ش ۶ دفتر ، ۱ - ۹ .\n۲ - الاجماعیة .\nآغاز : دوم .\n۹۰۷ : ش ۷ دفتر ، ۱۰ - ۱۹ .",
    ];

    private function read(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        return (new SepahsalarCatalogueExtractor)->extract($pages, $shelfmark, $page, $hints);
    }

    public function test_a_copy_takes_the_work_it_stands_under(): void
    {
        $copy = $this->read(self::LINED, '7497', 15);
        $this->assertSame("(۸۷۶) جامع العلوم (کلیات . فارسی)\nاز امام فخرالدین رازی .", $copy['entry_text']);
        $this->assertSame("۷۴۹۷\nنسخ سدۀ یازدهم .\n۲۴۹ گ ۱۲×۲۱/۵ و۱۹س (سپه ۱: ۳۷۹ ).", $copy['copy_text']);
        $this->assertSame(876, $copy['entry_number']);

        // the title of «(۸۷۷)» is on the line below it; «صدر» is another collection of the library
        $sadr = $this->read(self::LINED, '228 صدر', 16);
        $this->assertStringStartsWith("(۸۷۷)\nجامع المقاصد", $sadr['entry_text']);
        $this->assertStringContainsString('نستعلیق', $sadr['copy_text']);
        $this->assertStringContainsString('۹۰ گ', $this->read(self::LINED, '228', 16)['copy_text']);
        $this->assertNull($this->read(self::LINED, '229', 16));
    }

    public function test_a_treatise_is_told_by_its_place_in_the_volume(): void
    {
        $this->assertSame(876, $this->read(self::LINED, '968/4', 15)['entry_number']);
        $this->assertSame(878, $this->read(self::LINED, '968/5', 16)['entry_number']);
        $this->assertNull($this->read(self::LINED, '968/7', 16, ['strict_part' => true]));
    }

    public function test_the_works_of_the_fifth_volume_need_no_number(): void
    {
        $this->assertStringStartsWith('(۱۸۶۰) الشفاء', $this->read(self::INLINE, '1436', 250)['entry_text']);
        $this->assertStringStartsWith('شمس المعارف', $this->read(self::INLINE, '575/2', 250)['entry_text']);
        $this->assertStringStartsWith('شمس المعارف', $this->read(self::INLINE, '2912/3', 250)['entry_text']);
        $this->assertStringStartsWith('فتح‌الابواب', $this->read(self::INLINE, '229/3', 250)['entry_text']);

        // several writings entered together
        $second = $this->read(self::INLINE, '907/7', 251, ['title' => 'الاجماعية']);
        $this->assertStringContainsString('دوم', $second['entry_text']);
        $this->assertStringNotContainsString('یکم', $second['entry_text']);
    }

    public function test_pages_cited_too_low_are_read_at_their_own_place(): void
    {
        $library = Library::create(['name' => 'سپهسالار', 'city' => 'تهران', 'slug' => 'sepahsalar-' . uniqid()]);
        $source = Source::create(['code' => 'catalogue-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست سپهسالار',
            'library_id' => $library->id, 'extractor' => 'sepahsalar']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 5, 'facsimile_code' => 'sepahsalar-test', 'page_first' => 1, 'page_last' => 771]);
        foreach (self::INLINE as $page => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => $page, 'text' => $text]);
        }
        $cite = function (int $page) use ($library, $source, $volume) {
            $work = Work::create(['primary_title' => 'کتابی دیگر', 'clean_title' => 'کتابی دیگر', 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
            $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => '575/2']);

            return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'volume_number' => 5, 'page_start' => $page, 'citation_text' => "[ف: 5-{$page}]", 'origin' => 'fankha_citation', 'text_status' => SourceEntry::TEXT_NONE]);
        };
        $low = $cite(140);
        $outside = $cite(120);

        $this->artisan('sources:take-texts', ['source' => $source->code, '--shift' => '139-190'])->assertFailed();
        $this->artisan('sources:take-texts', ['source' => $source->code, '--by-title' => true])->assertSuccessful();
        $this->assertSame(SourceEntry::TEXT_NONE, $low->fresh()->text_status);

        $this->artisan('sources:take-texts', ['source' => $source->code, '--shift' => '5:139-190:111'])->assertSuccessful();
        $this->assertSame([SourceEntry::TEXT_AUTO, 250, '[ف: 5-140]'], [$low->refresh()->text_status, $low->page_start, $low->citation_text]);
        $this->assertSame(SourceEntry::TEXT_NONE, $outside->fresh()->text_status);
    }
}
