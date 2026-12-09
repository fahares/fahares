<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CatalogVolume;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.554 (backlog item 64): a Fankha shelfmark the printed catalogue gives another way is queued by
 * reviews:queue-printed-shelfmarks; the reviewer takes the printed number, which becomes the copy's shelfmark, keeps
 * Fankha's as another number, and moves the copy's entry in the catalogue to the printed one; all of it rolls back.
 */
class PrintedShelfmarkReviewTest extends TestCase
{
    private Library $library;

    private SourceVolume $volume;

    private Manuscript $copy;

    private SourceEntry $entry;

    private string $list;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['scout.driver' => 'collection']);
        $this->library = Library::create(['name' => 'مسجد اعظم', 'city' => 'قم', 'slug' => 'masjid-azam-' . uniqid()]);
        $cited = CatalogVolume::create(['title' => 'فهرست مسجد اعظم - جلد چهارم', 'volume_number' => 4, 'library_id' => $this->library->id]);
        $edition = CatalogVolume::create(['title' => 'فهرست نسخه‌های خطی کتابخانه مسجد اعظم قم - جلد چهارم', 'volume_number' => 4, 'library_id' => $this->library->id,
            'edition_of_id' => $cited->id, 'facsimile_code' => 'masjid-azam-ostadi', 'edition_label' => 'به کوشش استادی']);
        $this->volume = SourceVolume::findOrFail($edition->id);
        $pages = [
            593 => "( 3002 )\n\n1 ـ رساله اول «1 ـ 10» (کلام ـ عربی)\nاز: ؟\n",
            597 => "رساله نهم بدون تاریخ. تحریر سده 13\n97 برگ، 10 × 18\n\n( 3007 )\n\n1 ـ اصول دین استرابادی «3 ـ 24» (کلام ـ فارسی)\nاز: استر آبادی\n",
        ];
        foreach ($pages as $page => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $this->volume->id, 'page' => $page, 'text' => $text]);
        }
        $this->volume->source->update(['extractor' => 'numbered_catalogue']);

        $work = Work::create(['primary_title' => 'اصول دین استرابادی', 'clean_title' => 'اصول دین استرابادی', 'slug' => 'w-psm-' . uniqid(), 'volume_number' => 1, 'page_start' => 801]);
        // Fankha's «3008/1» is printed «3007/1»; the matching took the treatise under 3002 for it
        $this->copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $this->library->id, 'shelfmark' => '3008/1', 'volume_number' => 1, 'page_start' => 801, 'sequence_number' => 1]);
        $this->entry = SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $this->copy->id, 'source_id' => $this->volume->source_id,
            'source_volume_id' => $this->volume->id, 'volume_number' => 4, 'page_start' => 593, 'origin' => SourceEntry::ORIGIN_MATCH,
            'match_method' => 'shelfmark_only', 'confidence' => 25, 'entry_text' => 'رساله اول', 'copy_text' => '( 3002 )',
            'text_volume_number' => 4, 'text_page' => 593, 'text_status' => SourceEntry::TEXT_AUTO]);

        $this->list = tempnam(sys_get_temp_dir(), 'psm') . '.json';
        file_put_contents($this->list, json_encode(['step' => '14.546', 'items' => [[
            'manuscript_id' => $this->copy->id, 'shelfmark' => '3008/1', 'title' => 'اصول دین استرابادی', 'author' => null,
            'source' => $this->volume->source->code, 'group' => 'match: shelfmark_only', 'level' => 'high', 'cited' => ['volume' => 4, 'page' => 593],
            'options' => [['shelfmark' => '3007/1', 'volume' => 4, 'page' => 597, 'shelf_page' => 597, 'title_score' => 1, 'author_score' => 0,
                'held_by' => [], 'same_work' => [], 'heading' => '1 ـ اصول دین استرابادی «3 ـ 24» (کلام ـ فارسی)', 'copy_text' => '( 3007 )']],
        ]]], JSON_UNESCAPED_UNICODE));
    }

    protected function tearDown(): void
    {
        @unlink($this->list);
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::create(['name' => 'داور', 'email' => uniqid('psm-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
    }

    private function queue(): ManuscriptReview
    {
        $this->artisan('reviews:queue-printed-shelfmarks', ['--file' => $this->list])->expectsOutputToContain('queued: high: 1')->assertSuccessful();
        $this->assertSame(0, ManuscriptReview::where('type', 'printed_shelfmark')->count());
        $this->artisan('reviews:queue-printed-shelfmarks', ['--file' => $this->list, '--apply' => true])->assertSuccessful();
        $this->artisan('reviews:queue-printed-shelfmarks', ['--file' => $this->list, '--apply' => true])->expectsOutputToContain('already queued: 1')->assertSuccessful();

        return ManuscriptReview::where('type', 'printed_shelfmark')->sole();
    }

    public function test_the_printed_number_is_written_kept_as_another_number_and_rolls_back(): void
    {
        $review = $this->queue();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.printed-shelfmarks.index'))->assertOk()->assertSee('3007/1')->assertSee('اصول دین استرابادی');

        $this->actingAs($admin)->post(route('admin.printed-shelfmarks.fix', $review), ['option' => 0])->assertSessionHasNoErrors();

        $copy = $this->copy->fresh();
        $this->assertSame('3007/1', $copy->shelfmark);
        $this->assertSame([['shelfmark' => '3008/1', 'in' => 'fankha', 'review' => $review->id]], $copy->metadata['other_shelfmarks']);
        $entry = $this->entry->fresh();
        $this->assertSame(597, (int) $entry->page_start);
        $this->assertStringContainsString('اصول دین', (string) $entry->entry_text);
        $this->assertSame(SourceEntry::STATUS_VERIFIED, $entry->status);
        $this->assertSame('fixed', $review->fresh()->status);
        $this->get(route('manuscripts.permalink', $copy->id))->assertRedirect();
        $this->followingRedirects()->get(route('manuscripts.permalink', $copy->id))->assertSee('شمارۀ دیگر')->assertSee('(در فنخا)');

        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $copy->id)->where('action', 'verify')->latest('id')->firstOrFail();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertSessionHas('success');
        $copy = $this->copy->fresh();
        $this->assertSame('3008/1', $copy->shelfmark);
        $this->assertArrayNotHasKey('other_shelfmarks', (array) $copy->metadata);
        $this->assertSame(593, (int) $this->entry->fresh()->page_start);
        $this->assertSame('shelfmark_only', $this->entry->fresh()->match_method);
    }

    public function test_a_number_another_copy_holds_is_refused_and_fankhas_can_be_kept(): void
    {
        $review = $this->queue();
        $admin = $this->admin();
        Manuscript::create(['work_id' => $this->copy->work_id, 'library_id' => $this->library->id, 'shelfmark' => '3007/1', 'volume_number' => 1, 'page_start' => 802, 'sequence_number' => 2]);

        $this->actingAs($admin)->post(route('admin.printed-shelfmarks.fix', $review), ['option' => 0])->assertSessionHasErrors('fix');
        $this->assertSame('3008/1', $this->copy->fresh()->shelfmark);
        $this->assertTrue($review->fresh()->isOpen());

        $this->actingAs($admin)->post(route('admin.printed-shelfmarks.status', $review), ['status' => 'kept'])->assertSessionHas('success');
        $this->assertSame('kept', $review->fresh()->status);
        $this->assertSame('3008/1', $this->copy->fresh()->shelfmark);
    }

    public function test_a_copy_whose_shelfmark_changed_since_the_list_is_not_queued(): void
    {
        $this->copy->update(['shelfmark' => '3009/1']);
        $this->artisan('reviews:queue-printed-shelfmarks', ['--file' => $this->list, '--apply' => true])->expectsOutputToContain('shelfmark changed since the list: 1')->assertSuccessful();
        $this->assertSame(0, ManuscriptReview::where('type', 'printed_shelfmark')->count());
    }
}
