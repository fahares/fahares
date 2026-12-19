<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\SearchLog;
use App\Models\User;
use App\Models\Work;
use App\Support\ExportQuota;
use Illuminate\Support\Facades\Cache;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\TestCase;

/** The tables of the insights pages as Excel and CSV files, under the page's filters (backlog item 204) */
class InsightsExportTest extends TestCase
{
    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::create(['name' => 'کتابخانۀ خروجی بینش', 'city' => 'قم', 'slug' => 'insights-export-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر خروجی بینش', 'clean_title' => 'اثر خروجی بینش', 'slug' => 'insights-export-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        // nine copies of the 12th century and three of the 11th, enough for the scope's charts (min_sample)
        foreach (['1110ق', '1120ق', '1130ق', '1140ق', '1150ق', '1150ق', '1160ق', '1170ق', '1190ق', '1050ق', '1060ق', '1070ق'] as $date) {
            $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
            $copy->forceFill(['library_id' => $this->library->id, 'copy_date_raw' => $date])->save();
        }
    }

    private function exportUrl(string $format, array $extra = []): string
    {
        return route('insights.export', $extra + ['library' => $this->library->id, 'table' => 'copies-by-century', 'format' => $format]);
    }

    private function csvRows(string $text): array
    {
        $this->assertStringStartsWith("\u{FEFF}", $text, 'a byte order mark, so Excel reads the Persian text');
        $lines = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", ltrim($text, "\u{FEFF}")), fn ($l) => trim($l) !== '')));

        return [array_shift($lines), $lines];
    }

    public function test_each_table_has_its_excel_and_csv_links_under_the_pages_filters(): void
    {
        $page = $this->insightsPages(['library' => $this->library->id])
            ->assertSee('data-insights-table="copies-by-century"', false)
            ->assertSee('data-insights-export', false)
            ->assertDontSee('function insightsCsv', false)
            ->getContent();
        foreach (['xlsx', 'csv'] as $format) {
            $this->assertStringContainsString(e($this->exportUrl($format)), $page);
        }
    }

    public function test_a_table_is_exported_as_csv_with_the_numbers_of_the_scope(): void
    {
        $response = $this->get($this->exportUrl('csv'))->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('fahares-copies-by-century-library=' . $this->library->id . '.csv', $response->headers->get('Content-Disposition'));

        [$header, $rows] = $this->csvRows($response->streamedContent());
        $this->assertSame(['سدۀ هجری', 'سال معین', 'سال معین، مردد', 'تنها سده یا بخشی از آن', 'تنها سده، مردد', 'جمع'], $header);
        $this->assertSame([['11', '3'], ['12', '9']], array_map(fn ($row) => [$row[0], $row[5]], $rows), 'Latin digits a spreadsheet counts with');
    }

    public function test_a_table_is_exported_as_a_right_to_left_excel_sheet(): void
    {
        $response = $this->get($this->exportUrl('xlsx'))->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));
        $path = tempnam(sys_get_temp_dir(), 'insights-export-') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        try {
            $zip = new \ZipArchive;
            $zip->open($path);
            $this->assertStringContainsString('rightToLeft="true"', $zip->getFromName('xl/worksheets/sheet1.xml'));
            $zip->close();

            $reader = new XlsxReader;
            $reader->open($path);
            $rows = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
                break;
            }
            $reader->close();
        } finally {
            @unlink($path);
        }
        $this->assertSame('سدۀ هجری', $rows[0][0]);
        $this->assertEquals([12, 9], [$rows[2][0], $rows[2][5]], 'numbers kept as numbers');
    }

    public function test_an_export_counts_among_the_exports_and_against_the_days_quota(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0')->get($this->exportUrl('csv'))->assertOk()->streamedContent();

        $log = SearchLog::where('kind', SearchLog::KIND_EXPORT)->where('type', 'insights')->latest('id')->first();
        $this->assertNotNull($log, 'counted in the search stats');
        $this->assertSame('copies-by-century', $log->query);
        $this->assertSame('csv', $log->format);
        $this->assertEquals(['library' => $this->library->id], $log->filters);
        $this->assertSame(2, ExportQuota::used($user, '127.0.0.1'), 'its rows taken from the day\'s quota');

        // the day's rows used up: back to the page with the note
        Cache::put('export-quota:' . now('Asia/Tehran')->format('Y-m-d') . ':u' . $user->id, ExportQuota::MEMBER_DAILY, now()->addDay());
        $this->from(route('insights'))->get($this->exportUrl('xlsx'))->assertRedirect(route('insights'))->assertSessionHas('export_quota');
    }

    public function test_an_unknown_table_is_not_found(): void
    {
        $this->get($this->exportUrl('csv', ['table' => 'no-such-table']))->assertNotFound();
        $this->get($this->exportUrl('csv', ['table' => '../etc']))->assertNotFound();
        $this->get(route('insights.export', ['format' => 'csv']))->assertNotFound();
    }
}
