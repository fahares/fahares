<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourcePage;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use App\Support\FankhaOcrFix;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.487 (backlog item 124): the Fankha OCR leftovers go to the panel's queue by reviews:queue-fankha-ocr; the
 * reviewer writes the printed or a typed reading where the site has the word, or keeps the text.
 */
class FankhaOcrReviewTest extends TestCase
{
    private Source $source;
    private SourceVolume $volume;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['scout.driver' => 'collection']);
        // as the works and copies made below make it: the catalog's source, with its id
        $catalog = DB::table('catalogs')->where('code', 'fankha')->value('id');
        $id = $catalog ? \App\Sources\SourceEntrySync::ensureCatalogSource((int) $catalog) : null;
        $this->source = $id ? Source::findOrFail($id) : Source::firstOrCreate(['code' => 'fankha'], ['kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'فهرستگان نسخه‌های خطی ایران (فنخا)']);
        $this->volume = SourceVolume::firstOrCreate(['source_id' => $this->source->id, 'volume_number' => 33], ['facsimile_code' => 'fankha']);
    }

    private function admin(): User
    {
        return User::create(['name' => 'داور', 'email' => uniqid('fo-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
    }

    private function entry($record, array $text, int $page = 410): SourceEntry
    {
        // a work or copy made with a Fankha place has its entry already: it takes the text
        $made = SourceEntry::where('legacy_type', $record instanceof Work ? 'work' : 'manuscript')->where('legacy_id', $record->id)->first();
        if ($made) {
            $made->forceFill($text + ['page_start' => $page, 'page_end' => $page, 'volume_number' => 33, 'source_volume_id' => $this->volume->id])->save();

            return $made->fresh();
        }

        return SourceEntry::create($text + ['citable_type' => $record::class, 'citable_id' => $record->id, 'source_id' => $this->source->id,
            'source_volume_id' => $this->volume->id, 'volume_number' => 33, 'page_start' => $page, 'page_end' => $page, 'text_page' => $page,
            'role' => SourceEntry::ROLE_ENTRY, 'origin' => 'fankha', 'status' => SourceEntry::STATUS_VERIFIED,
            'legacy_type' => $record instanceof Work ? 'work' : 'manuscript', 'legacy_id' => $record->id]);
    }

    private function list(array $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fo');
        file_put_contents($path, json_encode($data + ['step' => '14.487', 'words' => [], 'headings' => [], 'names' => [], 'shelfmarks' => []], JSON_UNESCAPED_UNICODE));

        return $path;
    }

    public function test_an_unsure_word_is_queued_and_its_printed_reading_written_where_the_site_has_it_and_undone()
    {
        $work = Work::create(['primary_title' => 'رسالۀ آزمون', 'clean_title' => 'رسالۀ آزمون', 'slug' => 'w-' . uniqid(), 'volume_number' => 33, 'page_start' => 410,
            'description' => 'در بیان رخنه های دین است و رخنه دیگر.']);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 33, 'page_start' => 410, 'shelfmark' => '55',
            'incipit_text' => 'سخن در رخنه های دین']);
        $this->entry($work, ['entry_text' => "● رسالۀ آزمون / کلام / فارسی\nدر بیان رخنه های دین است و رخنه دیگر."]);
        $edited = $this->entry($copy, ['copy_text' => "1. قم؛ مرعشی؛ شماره نسخه: 55\nآغاز: سخن در رخنه های دین", 'text_status' => SourceEntry::TEXT_EDITED]);
        $page = SourcePage::create(['source_volume_id' => $this->volume->id, 'page' => 410, 'text' => "● رسالۀ آزمون / کلام / فارسی\nدر بیان رخنه های دین است و رخنه دیگر."]);
        $list = $this->list(['words' => [['id' => '33-0410-1', 'vol' => 33, 'page' => 410, 'text' => 'رخنه', 'print' => 'رخته', 'print_raw' => 'رخته',
            'left' => 'در بیان ', 'right' => ' های دین', 'why' => 'judge']]]);

        $this->artisan('reviews:queue-fankha-ocr', ['--file' => $list])->assertSuccessful();
        $this->assertSame(0, ManuscriptReview::count());
        $this->artisan('reviews:queue-fankha-ocr', ['--file' => $list, '--apply' => true])->assertSuccessful();
        $this->artisan('reviews:queue-fankha-ocr', ['--file' => $list, '--apply' => true])->assertSuccessful();
        $review = ManuscriptReview::where('type', 'fankha_word')->sole();

        // the page, the work's entry and description, and the copy's incipit; the hand-edited entry is shown and left;
        // «رخنه دیگر» has other text on both sides and is no place of this word
        $places = collect(FankhaOcrFix::places($review))->map(fn ($p) => class_basename($p['model']) . '.' . $p['column'] . (isset($p['why']) ? '!' : ''))->all();
        $this->assertEqualsCanonicalizing(['SourcePage.text', 'SourceEntry.entry_text', 'SourceEntry.copy_text!', 'Work.description', 'Manuscript.incipit_text'], $places);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.fankha-ocr.index'))->assertOk()->assertSee('رخته')->assertSee('storage/catalogs/fankha/v33/p0410.webp');
        $this->actingAs($admin)->get(route('admin.review-queues'))->assertOk()->assertSee('واژه‌های نامطمئن فنخا');
        $this->actingAs($admin)->post(route('admin.fankha-ocr.fix', $review), ['reading' => 'print'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('در بیان رخته های دین است و رخنه دیگر.', $work->fresh()->description);
        $this->assertSame('سخن در رخته های دین', $copy->fresh()->incipit_text);
        $this->assertStringContainsString('در بیان رخته های دین است و رخنه دیگر.', $page->fresh()->text);
        $this->assertStringContainsString('رخنه های دین', $edited->fresh()->copy_text);
        $review->refresh();
        $this->assertSame(['fixed', 'رخته', 4], [$review->status, $review->decision['reading'], count($review->decision['written'])]);

        // the audit log puts the page back
        $log = AuditLog::where('auditable_type', SourcePage::class)->where('auditable_id', $page->id)->sole();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertStringContainsString('در بیان رخنه های دین', $page->fresh()->text);

        // the decision goes to the corpus
        $out = tempnam(sys_get_temp_dir(), 'fo');
        $this->artisan('reviews:queue-fankha-ocr', ['--export' => $out])->assertSuccessful();
        $this->assertStringContainsString("fankha_word\tword:33-0410-1\tfixed\t33\t410\tرخنه\tرخته", file_get_contents($out));
    }

    public function test_a_word_kept_and_a_typed_reading()
    {
        SourcePage::create(['source_volume_id' => $this->volume->id, 'page' => 411, 'text' => 'شرح قاصا بر متن']);
        $list = $this->list(['words' => [
            ['id' => 'a', 'vol' => 33, 'page' => 411, 'text' => 'قاصا', 'print' => 'قاسا', 'print_raw' => 'قاسا', 'left' => 'شرح ', 'right' => ' بر', 'why' => 'judge'],
            ['id' => 'b', 'vol' => 33, 'page' => 411, 'text' => 'متن', 'print' => 'مثن', 'print_raw' => 'مثن', 'left' => 'بر ', 'right' => '', 'why' => 'judge'],
        ]]);
        $this->artisan('reviews:queue-fankha-ocr', ['--file' => $list, '--apply' => true])->assertSuccessful();
        [$a, $b] = ManuscriptReview::where('type', 'fankha_word')->orderBy('id')->get()->all();
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.fankha-ocr.fix', $a), ['reading' => 'typed', 'typed' => 'قاضی'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.fankha-ocr.status', $b), ['status' => 'kept'])->assertRedirect();
        $this->assertSame('شرح قاضی بر متن', DB::table('source_pages')->where('page', 411)->value('text'));
        $this->assertSame(['fixed', 'kept'], [$a->fresh()->status, $b->fresh()->status]);
    }

    public function test_a_name_is_written_in_the_record_and_on_request_in_the_person()
    {
        $person = Person::create(['name' => 'گراشی، رستم بن فتحعلی خان', 'normalized_name' => 'گراشی، رستم بن فتحعلی خان', 'slug' => 'p-' . uniqid()]);
        $work = Work::create(['primary_title' => 'دیوان', 'clean_title' => 'دیوان', 'slug' => 'w-' . uniqid(), 'volume_number' => 33, 'page_start' => 412,
            'author_id' => $person->id, 'author_name' => 'گراشی، رستم بن فتحعلی خان']);
        $list = $this->list(['names' => [['verdict' => 'UNSURE', 'record' => 'work', 'site_id' => $work->id, 'site_value' => $work->author_name, 'old' => 'گراشی', 'new' => 'جراشی',
            'person_id' => $person->id, 'person_name' => $person->name, 'note' => '']]]);
        $this->artisan('reviews:queue-fankha-ocr', ['--file' => $list, '--apply' => true])->assertSuccessful();
        $review = ManuscriptReview::where('type', 'fankha_name')->sole();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.fankha-ocr.index', ['kind' => 'name']))->assertOk()->assertSee('جراشی');
        $this->actingAs($admin)->post(route('admin.fankha-ocr.fix', $review), ['reading' => 'print', 'person' => 1])->assertSessionHasNoErrors();
        $this->assertSame('جراشی، رستم بن فتحعلی خان', $person->fresh()->name);
        $this->assertContains('گراشی، رستم بن فتحعلی خان', (array) $person->fresh()->wrong_names);
        $this->assertSame('جراشی، رستم بن فتحعلی خان', $work->fresh()->author_name);
    }

    public function test_a_taken_shelfmark_is_refused_until_the_other_copy_lets_it_go()
    {
        $library = Library::create(['name' => 'ملی آزمایشی', 'city' => 'تهران', 'slug' => 'melli-' . uniqid()]);
        $work = Work::create(['primary_title' => 'گلشن', 'clean_title' => 'گلشن', 'slug' => 'w-' . uniqid(), 'volume_number' => 33, 'page_start' => 413]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 33, 'page_start' => 413, 'library_id' => $library->id, 'shelfmark' => '15527']);
        $other = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 2, 'volume_number' => 33, 'page_start' => 413, 'library_id' => $library->id, 'shelfmark' => '15577']);
        $list = $this->list(['shelfmarks' => [['site_id' => $copy->id, 'city' => 'تهران', 'library' => 'ملی', 'shelfmark_on_site' => '15527', 'printed_shelfmark' => '15577',
            'title' => 'گلشن', 'other_site_id' => $other->id, 'other_title' => 'گلشن']]]);
        $this->artisan('reviews:queue-fankha-ocr', ['--file' => $list, '--apply' => true])->assertSuccessful();
        $review = ManuscriptReview::where('type', 'fankha_shelfmark')->sole();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.fankha-ocr.index', ['kind' => 'shelfmark']))->assertOk()->assertSee('15577');
        $this->actingAs($admin)->post(route('admin.fankha-ocr.fix', $review), ['reading' => 'print'])->assertSessionHasErrors('fix');
        $this->assertSame('15527', $copy->fresh()->shelfmark);

        $other->update(['shelfmark' => '15578']);
        $this->actingAs($admin)->post(route('admin.fankha-ocr.fix', $review), ['reading' => 'print'])->assertSessionHasNoErrors();
        $this->assertSame(['15577', 'fixed'], [$copy->fresh()->shelfmark, $review->fresh()->status]);
        $this->assertTrue(AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $copy->id)->where('action', 'verify')->exists());
    }
}
