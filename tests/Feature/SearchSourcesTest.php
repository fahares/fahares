<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Support\SearchExport;
use Tests\TestCase;

/** The tab «در منابع»: the printed entries of al-Dhari'a and other sources (backlog item 83, phase 7) */
class SearchSourcesTest extends TestCase
{
    private Source $source;

    private SourceVolume $volume;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null']);
        $this->source = Source::create(['code' => 'dharia-s-' . uniqid(), 'kind' => Source::KIND_BIBLIOGRAPHY, 'title' => 'الذریعة الی تصانیف الشیعة', 'short_name' => 'الذریعة']);
        $this->volume = SourceVolume::create(['source_id' => $this->source->id, 'volume_number' => 3]);
    }

    private function item(string $key, string $title, int $page, string $kind = SourceItem::KIND_ENTRY): SourceItem
    {
        return SourceItem::create(['source_id' => $this->source->id, 'source_volume_id' => $this->volume->id, 'volume_number' => 3, 'item_key' => $key,
            'position' => (int) $key, 'entry_number' => (int) $key, 'kind' => $kind, 'page_start' => $page, 'page_end' => $page, 'title' => $title, 'title_normalized' => $title,
            'text' => "( {$key} : {$title} ) للشيخ الطوسي في أصول الفقه."]);
    }

    public function test_entries_are_indexed_without_prefaces_and_browsed_with_their_works(): void
    {
        $entry = $this->item('1442', 'التحفة', 402);
        $preface = $this->item('0', 'مقدمة الناشر', 1, 'preface');
        $work = Work::create(['primary_title' => 'التحفه فی الاصول', 'clean_title' => 'التحفه فی الاصول', 'slug' => 's-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $this->source->id, 'source_item_id' => $entry->id,
            'role' => SourceEntry::ROLE_CITATION, 'origin' => SourceEntry::ORIGIN_BIBLIOGRAPHY, 'status' => SourceEntry::STATUS_VERIFIED]);

        $this->assertTrue($entry->shouldBeSearchable());
        $this->assertFalse($preface->shouldBeSearchable());
        $this->assertSame('تحفه التحفه التحفت', $entry->toSearchableArray()['title']);

        $this->get(route('search', ['type' => 'sources', 'source_id' => $this->source->id, 'volume' => 3]))->assertOk()
            ->assertSee('التحفة')->assertSee('ج ۳، ص ۴۰۲، ش ۱۴۴۲')->assertSee('در فهارس:')->assertSee('التحفه فی الاصول')
            ->assertSee(e($entry->url()), false)->assertDontSee('مقدمة الناشر')->assertSee('در الذریعة')->assertSee('جلد ۳');
    }

    public function test_a_source_page_is_answered_with_its_entries_and_exported(): void
    {
        $this->item('1441', 'التحفة', 401);
        $this->item('1442', 'التحفة الرضویة', 402);
        $this->item('1450', 'تحفة الأبرار', 405);

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/131.0'])->get(route('search', ['q' => 'ذریعه ج ۳ ص ۴۰۲']))->assertOk()
            ->assertSee('الذریعة، ج ۳، ص ۴۰۲')->assertSee('التحفة الرضویة')->assertDontSee('تحفة الأبرار')
            // the heading links the printed page, and the search is not logged as one that found nothing (step 14.533)
            ->assertSee('href="' . route('source-pages.show', [$this->source->code, 3, 402]) . '"', false);
        $this->assertSame(1, \App\Models\SearchLog::sole()->results_count);
        // a page with no entry links nothing
        $this->get(route('search', ['q' => 'ذریعه ج ۳ ص ۹۹۹']))->assertOk()->assertDontSee(route('source-pages.show', [$this->source->code, 3, 999]));

        $csv = $this->get(route('search.export', ['type' => 'sources', 'source_id' => $this->source->id, 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}شناسه,منبع,جلد,صفحه", $csv);
        $this->assertStringContainsString('تحفة الأبرار', $csv);
    }

    public function test_an_entry_longer_than_an_excel_cell_is_cut_in_the_xlsx_export(): void
    {
        $item = $this->item('1460', 'الطویل', 410);
        $item->update(['text' => str_repeat('ب', SearchExport::XLSX_CELL_LIMIT + 500)]);

        $xlsx = $this->get(route('search.export', ['type' => 'sources', 'source_id' => $this->source->id]))->assertOk()->streamedContent();
        $this->assertStringStartsWith('PK', $xlsx);

        $file = tempnam(sys_get_temp_dir(), 'export-test');
        file_put_contents($file, $xlsx);
        $reader = new \OpenSpout\Reader\XLSX\Reader;
        $reader->open($file);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($file);

        $text = $rows[1][array_search('متن', $rows[0], true)];
        $this->assertSame(SearchExport::XLSX_CELL_LIMIT, mb_strlen($text), 'cut to the cell limit');
        $this->assertStringEndsWith('ب…', $text);

        $csv = $this->get(route('search.export', ['type' => 'sources', 'source_id' => $this->source->id, 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString(str_repeat('ب', SearchExport::XLSX_CELL_LIMIT + 500), $csv, 'a CSV keeps the whole text');
    }
}
