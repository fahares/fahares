<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Sources\Extractors\Extractors;
use App\Sources\Extractors\MarashiCatalogueExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The Marashi catalogue from volume 28 on: each copy an entry, closed by its shelfmark. */
class MarashiCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = [
        99 => "۱۲۹ رساله اثبات الواجب کلام، عربی.\nاز: نصیرالدین طوسی.\nآغاز: «الحمد للّه».",
        100 => "انجام: «و حسن توفیقه».\nگزارش نسخه: نوع خط: نستعلیق □ تعداد برگ: ۲ «از ۴۳ تا ۴۴».\n⇐ الذریعة، ج ۲، ص ۲۲۶.\n«شمارۀ ۱۱۰۷۰/۴ مجموعه»\n"
            . "۱۳۰ رساله تهلیلیّه عرفان، فارسی.\nاز: جلال‌الدین دوانی.\nگزارش متن: در چند فصل است:\n۲۴. فصل، در محاسن.\nاز آن جمله است.\n"
            . "گزارش نسخه: نوع خط: نسخ.\n« شمارۀ ۱۱۰۷۰/۵ مجموعه »\n---\n۱. پانوشت.",
        101 => "۱۳۱. ذخیرۀ خوارزمشاهی طبّ، فارسی\nاز: جرجانی.\nگزارش نسخه: *نوع خط: نسخ.\n⇦ الذّریعة: ۴۰۷/۱. «شمارۀ ۱۱۰۷۱»\n***\n"
            . "۱۳۲. رضوان الآملین\nاز: سیّد محمّد.\nبنگرید به نسخه شمارۀ «۱۷۲۳» در همین فهرست.\nگزارش نسخه: *نوع خط: نسخ.\nشمارۀ: «۱۱۱۰۷۲»[؟]",
        102 => "۱۳۳. ارشاد المضلّین\nاز: محمدمحسن.\nگزارش نسخه: نوع خط: نسخ.\n«نسخۀ ۱۱۰۷۳»\n۱۳۴. جامع الخطب\nاز: همو.\nگزارش نسخه: نوع خط: نسخ.\nشمارۀ نسخه: «۱۱۰۷۴/۱»",
    ];

    private function read(string $shelfmark, int $page, string $title = '', array $hints = []): ?array
    {
        return app(MarashiCatalogueExtractor::class)->extract(self::PAGES, $shelfmark, $page, ['title' => $title] + $hints);
    }

    public function test_the_source_has_its_reader(): void
    {
        $this->assertInstanceOf(MarashiCatalogueExtractor::class, Extractors::for('marashi'));
    }

    public function test_the_shelfmark_closes_the_entry_above_it(): void
    {
        $found = $this->read('11070/4', 99, 'اثبات الواجب');
        $this->assertStringStartsWith('۱۲۹ رساله اثبات الواجب', $found['entry_text']);
        $this->assertStringEndsWith('توفیقه».', $found['entry_text']);
        $this->assertStringStartsWith('گزارش نسخه', $found['copy_text']);
        $this->assertStringEndsWith('«شمارۀ ۱۱۰۷۰/۴ مجموعه»', $found['copy_text']);
        $this->assertSame([99, 100, 100, 129], [$found['page_start'], $found['page_end'], $found['shelfmark_page'], $found['entry_number']]);
        $this->assertEquals($found, $this->read('11070/4', 100, 'اثبات الواجب'));
        $this->assertNull($this->read('11070/4', 101, 'اثبات الواجب'));
    }

    public function test_a_numbered_line_of_the_text_is_no_title(): void
    {
        $found = $this->read('11070/5', 100, 'تهلیلیه');
        $this->assertStringStartsWith('۱۳۰ رساله تهلیلیّه', $found['entry_text']);
        $this->assertSame(130, $found['entry_number']);
        $this->assertStringNotContainsString('پانوشت', $found['copy_text']);
    }

    public function test_the_shelfmark_at_the_end_of_the_references_and_one_with_a_digit_too_many(): void
    {
        $this->assertSame(131, $this->read('11071', 101)['entry_number']);
        $this->assertSame(132, $this->read('11072', 101)['entry_number']);
        $this->assertNull($this->read('1723', 101));
        $this->assertSame(133, $this->read('11073', 102)['entry_number']);
        $this->assertSame(134, $this->read('11074/1', 102)['entry_number']);
    }

    public function test_a_treatise_the_print_does_not_count_needs_its_title(): void
    {
        $this->assertSame(131, $this->read('11071/2', 101, 'ذخیره خوارزمشاهی')['entry_number']);
        $this->assertNull($this->read('11071/2', 101, 'مفتاح العلوم'));
        $this->assertNull($this->read('11071/2', 101, 'ذخیره خوارزمشاهی', ['strict_part' => true]));
        $this->assertNull($this->read('11070/9', 100, 'تهلیلیه'));
    }

    public function test_a_wrong_page_or_volume_is_found_by_the_number_and_the_title(): void
    {
        $library = Library::create(['name' => 'مرعشی', 'city' => 'قم', 'slug' => 'marashi-' . uniqid()]);
        $source = Source::create(['code' => 'catalogue-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مرعشی',
            'library_id' => $library->id, 'extractor' => 'marashi']);
        [$own, $other] = array_map(fn ($n) => SourceVolume::create(['source_id' => $source->id, 'volume_number' => $n, 'facsimile_code' => 'marashi-' . uniqid(),
            'page_first' => 1, 'page_last' => 500]), [28, 31]);
        foreach (self::PAGES as $page => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $own->id, 'page' => $page, 'text' => $text]);
        }
        DB::table('source_pages')->insert(['source_volume_id' => $other->id, 'page' => 37, 'text' => "۲۶ مشکلات العلوم\nاز: نراقی.\nگزارش نسخه: نوع خط: نسخ.\n«شمارۀ ۱۲۲۲۴/۲ مجموعه»"]);
        $cite = function (string $shelfmark, string $title) use ($library, $source, $own) {
            $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
            $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => $shelfmark]);

            return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id, 'source_volume_id' => $own->id,
                'volume_number' => 28, 'page_start' => 10, 'citation_text' => '[ف: 28-10]', 'origin' => 'fankha_citation', 'text_status' => SourceEntry::TEXT_NONE]);
        };
        [$page, $volume, $title] = [$cite('11070/4', 'اثبات الواجب'), $cite('12224/2', 'مشکلات العلوم'), $cite('11071', 'مفتاح العلوم')];

        $this->artisan('sources:take-texts', ['source' => $source->code])->assertSuccessful();
        $this->assertSame(SourceEntry::TEXT_NONE, $page->fresh()->text_status);

        $this->artisan('sources:take-texts', ['source' => $source->code, '--by-title' => true])->assertSuccessful();
        $this->assertSame([SourceEntry::TEXT_AUTO, 28, 99], [$page->refresh()->text_status, $page->volume_number, $page->page_start]);
        $this->assertSame([SourceEntry::TEXT_AUTO, 31, 37], [$volume->refresh()->text_status, $volume->volume_number, $volume->page_start]);
        $this->assertSame(SourceEntry::TEXT_NONE, $title->fresh()->text_status);

        // the shelfmark was the next treatise's; its text, on another page, comes with the entry named
        $page->citable->update(['shelfmark' => '11071']);
        $this->artisan('sources:retext', ['--changed' => true, '--source' => $source->code])->assertSuccessful();
        $this->assertSame(129, $page->refresh()->entry_number);
        $this->artisan('sources:retext', ['--changed' => true, '--source' => $source->code, '--entry' => [$page->id]])->assertSuccessful();
        $this->assertSame([131, 101], [$page->refresh()->entry_number, $page->page_start]);
    }
}
