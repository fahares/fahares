<?php

namespace Tests\Feature;

use App\Http\Controllers\SourceController;
use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\User;
use App\Models\Work;
use App\Support\ExportQuota;
use App\Support\SearchExport;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Exports of the site's lists and the daily quota (backlog item 202) */
class ListExportTest extends TestCase
{
    /** A catalogue of two libraries with no volumes, like vHMML: three copies, one entry rejected */
    private function catalogue(): array
    {
        $source = Source::create(['code' => 'vhmml-like-' . uniqid(), 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 50, 'title' => 'فهرست برخط آزمون', 'short_name' => 'برخط']);
        $work = Work::create(['primary_title' => 'اثر فهرست برخط', 'clean_title' => 'اثر فهرست برخط', 'slug' => 'online-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $libraries = [Library::create(['name' => 'کتابخانۀ یکم', 'city' => 'بغداد', 'slug' => 'lib-a-' . uniqid()]),
            Library::create(['name' => 'کتابخانۀ دوم', 'city' => 'موصل', 'slug' => 'lib-b-' . uniqid()])];
        $entries = [];
        foreach ([[0, 'P-101', SourceEntry::STATUS_VERIFIED], [0, 'P-102', SourceEntry::STATUS_UNVERIFIED], [1, 'P-201', SourceEntry::STATUS_VERIFIED], [1, 'P-202', SourceEntry::STATUS_REJECTED]] as $i => [$lib, $number, $status]) {
            $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $libraries[$lib]->id, 'shelfmark' => $number, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'raw_text' => 'نسخه']);
            $entries[$number] = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id, 'page_start' => $i + 1,
                'entry_number' => 100 + $i, 'url' => "https://example.org/record/{$number}", 'role' => SourceEntry::ROLE_ENTRY, 'origin' => 'catalogue', 'status' => $status]);
        }

        return [$source, $libraries, $entries];
    }

    private function csvRows(string $text): array
    {
        $lines = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", ltrim($text, "\u{FEFF}")), fn ($l) => $l !== '')));

        return [array_shift($lines), $lines];
    }

    public function test_a_sources_list_is_exported_as_the_page_narrows_it_with_its_place_in_the_source(): void
    {
        [$source, $libraries] = $this->catalogue();

        $page = $this->get(route('sources.show', $source->code))->assertOk()->assertSee('data-export-menu', false);
        $this->assertStringContainsString(e(route('page-list.export', ['list' => 'source', 'source' => $source->code, 'type' => 'manuscripts', 'format' => 'xlsx'])), $page->getContent());

        [$header, $rows] = $this->csvRows($this->get(route('page-list.export', ['list' => 'source', 'source' => $source->code, 'format' => 'csv']))->assertOk()->streamedContent());
        $this->assertSame(['منبع', 'جلد', 'صفحه در منبع', 'شماره در منبع'], array_slice($header, 0, 4));
        $this->assertContains('نشانی در منبع برخط', $header);
        $this->assertContains('صفحه‌های نسخه', $header, 'the copy\'s page count kept apart from the entry\'s page');
        $shelfmark = array_search('شمارۀ نسخه', $header, true);
        $this->assertSame(['P-101', 'P-102', 'P-201'], array_column($rows, $shelfmark), 'in the book\'s order, without the rejected entry');
        $this->assertSame(['100', '101', '102'], array_column($rows, 3));
        $this->assertSame('https://example.org/record/P-101', $rows[0][array_search('نشانی در منبع برخط', $header, true)]);
        $this->assertCount(SourceController::linkedQuery($source, 'manuscripts', null, null, '')->count(), $rows, 'the rows the page counts');

        // narrowed to one library, as the page's ?library= narrows it
        [, $rows] = $this->csvRows($this->get(route('page-list.export', ['list' => 'source', 'source' => $source->code, 'library' => $libraries[1]->id, 'format' => 'csv']))->streamedContent());
        $this->assertSame(['P-201'], array_column($rows, $shelfmark));

        $this->get(route('page-list.export', ['list' => 'source', 'source' => 'no-such-source']))->assertNotFound();
        $this->get(route('page-list.export', ['list' => 'nothing']))->assertNotFound();
    }

    public function test_a_catalogers_copies_are_exported_in_the_pages_order(): void
    {
        $cataloger = Cataloger::create(['name' => 'فهرست‌نگار خروجی', 'slug' => 'cat-export-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر فهرست‌نگار', 'clean_title' => 'اثر فهرست‌نگار', 'slug' => 'cat-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $library = Library::create(['name' => 'کتابخانۀ فهرست‌نگار', 'city' => 'قم', 'slug' => 'cat-lib-' . uniqid()]);
        foreach (['C-1', 'C-2'] as $number) {
            Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => $number, 'cataloger_id' => $cataloger->id,
                'volume_number' => 1, 'page_start' => 1, 'metadata' => ['catalog_citation' => "فهرست، ج ۱، ص {$number}"]]);
        }
        Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => 'C-other', 'volume_number' => 1, 'page_start' => 1]);

        $this->get(route('catalogers.show', $cataloger))->assertOk()
            ->assertSee(e(route('page-list.export', ['list' => 'cataloger', 'cataloger' => $cataloger->id, 'format' => 'csv'])), false);

        [$header, $rows] = $this->csvRows($this->get(route('page-list.export', ['list' => 'cataloger', 'cataloger' => $cataloger->id, 'format' => 'csv']))->assertOk()->streamedContent());
        $shelfmarks = array_column($rows, array_search('شمارۀ نسخه', $header, true));
        sort($shelfmarks);
        $this->assertSame(['C-1', 'C-2'], $shelfmarks);
        $this->assertCount($cataloger->catalogedCitations()->count(), $rows);
    }

    public function test_a_day_of_exports_is_cut_to_the_quota_and_then_refused_with_the_way_to_the_open_data(): void
    {
        [$source] = $this->catalogue();
        $params = ['list' => 'source', 'source' => $source->code, 'format' => 'csv'];
        ExportQuota::take(null, '127.0.0.1', ExportQuota::GUEST_DAILY - 2);

        [, $rows] = $this->csvRows($this->get(route('page-list.export', $params))->assertOk()->streamedContent());
        $this->assertCount(2, $rows, 'cut to the two rows the day leaves');
        $this->assertSame(ExportQuota::GUEST_DAILY, ExportQuota::used(null, '127.0.0.1'));

        $this->from(route('sources.show', $source->code))->get(route('page-list.export', $params))
            ->assertRedirect(route('sources.show', $source->code))->assertSessionHas('export_quota', ExportQuota::GUEST_DAILY);
        $this->from(route('search'))->get(route('search.export', ['type' => 'manuscripts', 'format' => 'csv']))->assertSessionHas('export_quota');
        $this->withSession(['export_quota' => ExportQuota::GUEST_DAILY])->get(route('sources.show', $source->code))
            ->assertSee('data-export-quota', false)->assertSee(route('open-data'), false);

        // a signed-in user has a quota of their own
        $user = User::create(['name' => 'پژوهشگر سهمیه', 'email' => 'quota-' . uniqid() . '@fahares.net', 'password' => 'password123', 'role' => 'user']);
        $this->actingAs($user)->get(route('page-list.export', $params))->assertOk();
        $this->assertSame(3, ExportQuota::used($user, '127.0.0.1'));
    }

    public function test_a_page_list_is_built_in_the_queue_within_the_quota(): void
    {
        Storage::fake('public');
        Notification::fake();
        [$source] = $this->catalogue();
        $user = User::create(['name' => 'پژوهشگر صف فهرست', 'email' => 'list-queue-' . uniqid() . '@fahares.net', 'password' => 'password123', 'role' => 'user']);
        ExportQuota::take($user, '127.0.0.1', ExportQuota::MEMBER_DAILY - 2);

        $this->actingAs($user)->from(route('sources.show', $source->code))
            ->post(route('page-list.export.queue', ['list' => 'source', 'source' => $source->code]), ['format' => 'csv', 'total' => 3])
            ->assertRedirect()->assertSessionHas('success');

        $files = Storage::disk('public')->files(SearchExport::DIRECTORY);
        $this->assertCount(1, $files);
        $this->assertCount(2, $this->csvRows(Storage::disk('public')->get($files[0]))[1], 'the two rows the quota left when it was asked for');
        Notification::assertSentTo($user, \App\Notifications\Notice::class, fn ($notice) => $notice->noticeType === 'search.export_ready');

        $this->post(route('page-list.export.queue', ['list' => 'source', 'source' => $source->code]), ['format' => 'csv', 'total' => 3])
            ->assertSessionHas('export_quota');
        $this->assertCount(1, Storage::disk('public')->files(SearchExport::DIRECTORY), 'nothing more is queued');
    }

    public function test_the_record_pages_offer_their_lists_as_files(): void
    {
        $library = Library::create(['name' => 'کتابخانۀ دکمه', 'city' => 'قم', 'slug' => 'button-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر دکمه', 'clean_title' => 'اثر دکمه', 'slug' => 'button-work-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        foreach (['B-1', 'B-2'] as $number) {
            Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => $number, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'raw_text' => 'نسخه']);
        }
        $library->update(['manuscripts_count' => 2]);
        $work->update(['manuscripts_count' => 2]);

        $this->get(route('libraries.show', $library))->assertOk()
            ->assertSee(e(route('search.export', ['type' => 'manuscripts', 'library_id' => $library->id, 'format' => 'xlsx'])), false);
        $this->get(route('works.show', $work))->assertOk()
            ->assertSee(e(route('search.export', ['type' => 'manuscripts', 'work_id' => $work->id, 'format' => 'xlsx'])), false);
    }
}
