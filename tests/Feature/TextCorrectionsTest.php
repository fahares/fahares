<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourcePage;
use App\Models\SourceVolume;
use App\Models\TextCorrection;
use App\Models\User;
use App\Models\Work;
use App\Support\TextAnchor;
use App\Support\TextCorrector;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Readers' corrections of a source's text, made on the page (step 14.598, backlog items 131 and 62). */
class TextCorrectionsTest extends TestCase
{
    use DatabaseTransactions;

    private const TEXT = "کشف الغطاء عن مبهمات الشریعة الغراء فی 12 جزءا\nنسخة بخط المؤلفین، کتبها سنة 1220";

    public function test_the_changed_words_go_into_the_stored_text_and_the_rest_keeps_its_form(): void
    {
        // digits as the text writes them, a line break kept
        $done = TextCorrector::splice(self::TEXT, 'الغراء فی ۱۲ جزءا نسخة', 'الغراء فی ۱۳ جزءا نسخة');
        $this->assertSame("کشف الغطاء عن مبهمات الشریعة الغراء فی 13 جزءا\nنسخة بخط المؤلفین، کتبها سنة 1220", $done['text']);
        $this->assertSame(['12', '13'], [$done['old'], $done['new']]);
        // a selection that starts within a word, and punctuation after it
        $this->assertSame("کشف الغطاء عن مبهمات الشریعة الغراء فی 12 جزءا\nنسخة بخط المؤلفان، کتبها سنة 1220",
            TextCorrector::splice(self::TEXT, 'ؤلفین،', 'ؤلفان،')['text']);
        // a word taken out, and one put in
        $this->assertSame('کشف الغطاء مبهمات', TextCorrector::splice('کشف الغطاء عن مبهمات', 'الغطاء عن مبهمات', 'الغطاء مبهمات')['text']);
        $this->assertSame('کشف الغطاء عن مبهمات', TextCorrector::splice('کشف الغطاء مبهمات', 'الغطاء مبهمات', 'الغطاء عن مبهمات')['text']);
        // the place of the piece is chosen by the letters around it
        $this->assertSame('من کتب و من کتاب', TextCorrector::splice('من کتب و من کتب', 'کتب', 'کتاب', TextAnchor::fold('من کتب و من'), '')['text']);

        $this->assertSame('missing', TextCorrector::splice(self::TEXT, 'کتاب الطهارة', 'کتاب الصلاة'));
        $this->assertSame('unchanged', TextCorrector::splice(self::TEXT, 'بخط المؤلفین', 'بخط  المؤلفین'));
        // a word the page does not show (a verse's divider) is not lost
        $this->assertSame('mismatch', TextCorrector::splice('بیت نخست ×× بیت دوم', 'نخست بیت', 'نخستین بیت'));
    }

    public function test_noors_marks_stay_and_a_change_across_one_is_refused(): void
    {
        $text = "قال فی \u{E020}WB\u{E021}کتاب الطهاره\u{E022} کذا";
        $this->assertSame("قال فی \u{E020}WB\u{E021}کتاب الطهارة\u{E022} کذا", TextCorrector::splice($text, 'کتاب الطهاره', 'کتاب الطهارة')['text']);
        $this->assertSame("قال فی \u{E020}WB\u{E021}کتب الطهاره\u{E022} کذا", TextCorrector::splice($text, 'فی کتاب', 'فی کتب')['text']);
        $this->assertSame('marks', TextCorrector::splice($text, 'الطهاره کذا', 'الطهارة کذلک'));
    }

    private function user(string $role = 'researcher'): User
    {
        $user = User::create(['name' => 'اصلاح‌گر', 'email' => 'tc-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => $role]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    /** A page with its text, an entry cut from it, a record's text taken from that, and a machine link after the piece. */
    private function page(): array
    {
        $source = Source::create(['code' => 'tc-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ اصلاح متن', 'unit' => 'صفحه', 'volumes_count' => 1, 'metadata' => ['images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1]);
        $page = SourcePage::create(['source_volume_id' => $volume->id, 'page' => 7, 'text' => self::TEXT]);
        $item = SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 1, 'item_key' => '5',
            'position' => 1, 'kind' => 'entry', 'page_start' => 7, 'page_end' => 7, 'entry_number' => 5, 'title' => 'کشف الغطاء',
            'title_normalized' => 'کشف الغطاء', 'text' => self::TEXT, 'text_status' => 'auto']);
        $work = Work::create(['primary_title' => 'کشف الغطاء', 'clean_title' => 'کشف الغطاء', 'slug' => 'tc-' . uniqid()]);
        $entry = SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
            'volume_number' => 1, 'page_start' => 7, 'source_item_id' => $item->id, 'origin' => SourceEntry::ORIGIN_MATCH, 'confidence' => 90,
            'entry_text' => 'مبهمات الشریعة الغراء فی 12 جزءا', 'text_status' => SourceEntry::TEXT_AUTO]);
        $link = DB::table('source_page_links')->insertGetId(['source_page_id' => $page->id, 'ordinal' => null, 'kind' => 'catalogue', 'text' => 'المؤلفین',
            'offset' => mb_strpos(self::TEXT, 'المؤلفین'), 'span' => 'المؤلفین', 'target_type' => Work::class, 'target_id' => $work->id,
            'method' => 'test', 'created_at' => now(), 'updated_at' => now()]);

        return [route('source-pages.show', [$source->code, 1, 7]), ['type' => 'source-page', 'id' => $volume->id, 'page' => 7], $page, $item, $entry, $link];
    }

    private function send(array $link, string $replacement, string $kind = 'typo', string $quote = 'الغراء فی ۱۲ جزءا'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('text-corrections.store'), [
            'link' => $link, 'anchor' => ['quote' => $quote, 'prefix' => TextAnchor::fold('عن مبهمات الشریعة'), 'suffix' => TextAnchor::fold('نسخة بخط')],
            'replacement' => $replacement, 'kind' => $kind, 'reason' => 'در برگۀ چاپی ۱۳ است', 'credit_name' => 'ع. خواننده',
        ]);
    }

    public function test_an_editor_corrects_the_text_at_once_everywhere_it_stands_and_can_take_it_back(): void
    {
        [$url, $link, $page, $item, $entry, $linkId] = $this->page();
        $editor = $this->user('editor');
        $this->actingAs($editor)->get($url)->assertOk()->assertSee('data-text-fix-button', false);

        $this->send($link, 'الغراء فی ۱۳ جزءا')->assertOk()->assertJson(['status' => 'applied', 'reload' => true]);
        $this->assertStringContainsString('فی 13 جزءا', $page->fresh()->text);
        $this->assertNotNull($page->fresh()->edited_at);
        $this->assertStringContainsString('فی 13 جزءا', $item->fresh()->text);
        $this->assertSame('مبهمات الشریعة الغراء فی 13 جزءا', $entry->fresh()->entry_text);
        $this->assertSame(SourceEntry::TEXT_EDITED, $entry->fresh()->text_status);
        $this->assertSame(3, AuditLog::where('user_id', $editor->id)->where('action', 'update')->count());

        // a longer word before the machine link moves the link with its words
        $this->send($link, 'الغراء فی ۱۳ جزءاً', quote: 'الغراء فی ۱۳ جزءا')->assertOk();
        $row = DB::table('source_page_links')->find($linkId);
        $this->assertSame('المؤلفین', mb_substr($page->fresh()->text, $row->offset, mb_strlen($row->span)));

        // taken back from the panel
        $first = TextCorrection::where('status', 'applied')->oldest('id')->first();
        $last = TextCorrection::where('status', 'applied')->latest('id')->first();
        $this->get(route('admin.text-corrections.index', ['status' => 'applied']))->assertOk()->assertSee('برگرداندن متن به پیش از اصلاح');
        $this->post(route('admin.text-corrections.revert', $last))->assertRedirect();
        $this->post(route('admin.text-corrections.revert', $first))->assertRedirect();
        $this->assertSame(self::TEXT, $page->fresh()->text);
        $this->assertSame(self::TEXT, $item->fresh()->text);
        $this->assertSame('reverted', $first->fresh()->status);
        $row = DB::table('source_page_links')->find($linkId);
        $this->assertSame(mb_strpos(self::TEXT, 'المؤلفین'), (int) $row->offset);
    }

    public function test_a_readers_correction_waits_for_review_and_is_refused_where_the_words_differ(): void
    {
        [$url, $link, $page] = $this->page();
        $reader = $this->user();
        $this->actingAs($reader);
        $this->send($link, 'الغراء فی ۱۳ جزءا')->assertOk()->assertJson(['status' => 'pending', 'reload' => false, 'name' => 'ع. خواننده']);
        $this->assertSame(self::TEXT, $page->fresh()->text);
        $this->send($link, 'کتاب الصلاة', quote: 'کتاب الطهارة')->assertStatus(422)->assertJson(['message' => TextCorrector::ERRORS['missing']]);
        $this->get(route('admin.text-corrections.index'))->assertForbidden();
        // the reader sees their own waiting correction on the page
        $this->get($url)->assertSee('در برگۀ چاپی ۱۳ است');

        $reviewer = $this->user('admin');
        $correction = TextCorrection::sole();
        $this->actingAs($reviewer)->get(route('admin.text-corrections.index'))->assertOk()
            ->assertSee('data-correction-preview', false)->assertSee('<del', false)->assertSee('13');
        // the reviewer may set the words before taking it
        $this->post(route('admin.text-corrections.review', $correction), ['decision' => 'accept', 'kind' => 'typo', 'replacement' => 'الغراء فی ۱۴ جزءا'])->assertRedirect();
        $this->assertStringContainsString('فی 14 جزءا', $page->fresh()->text);
        $this->assertSame('applied', $correction->fresh()->status);
        $this->assertSame(1, $reader->notifications()->count());
    }

    public function test_a_mistake_of_the_print_is_shown_beside_the_text_which_stays_as_printed(): void
    {
        [$url, $link, $page] = $this->page();
        $reader = $this->user();
        $this->actingAs($reader);
        $this->send($link, 'الغراء فی ۲۱ جزءا', 'print')->assertOk()->assertJson(['status' => 'pending']);
        $correction = TextCorrection::sole();
        $this->actingAs($this->user('admin'))->post(route('admin.text-corrections.review', $correction), ['decision' => 'accept'])->assertRedirect();
        $this->assertSame('published', $correction->fresh()->status);
        $this->assertSame(self::TEXT, $page->fresh()->text);

        auth()->logout();
        $this->get($url)->assertOk()->assertSee('الغراء فی ۲۱ جزءا');
        // taken off, it is shown no more
        $this->actingAs($this->user('admin'))->post(route('admin.text-corrections.revert', $correction))->assertRedirect();
        auth()->logout();
        $this->get($url)->assertDontSee('الغراء فی ۲۱ جزءا');
    }

    public function test_a_records_text_taken_from_the_page_without_an_entry_cut_is_corrected_too_and_named_for_a_print_mistake(): void
    {
        [, $link, $page] = $this->page();
        $volume = SourceVolume::find($page->source_volume_id);
        $work = Work::create(['primary_title' => 'شرح بی مدخل', 'clean_title' => 'شرح بی مدخل', 'slug' => 'tc-' . uniqid()]);
        $taken = SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $volume->source_id, 'source_volume_id' => $volume->id,
            'volume_number' => 1, 'page_start' => 7, 'text_volume_number' => 1, 'text_page' => 7, 'origin' => SourceEntry::ORIGIN_MATCH, 'confidence' => 80,
            'entry_text' => 'الشریعة الغراء فی 12 جزءا', 'text_status' => SourceEntry::TEXT_AUTO]);

        $this->actingAs($this->user());
        $this->send($link, 'الغراء فی ۲۱ جزءا', 'print')->assertOk();
        $this->actingAs($this->user('admin'))->get(route('admin.text-corrections.index'))->assertOk()
            ->assertSee('data-correction-records', false)->assertSee('شرح بی مدخل');

        $this->actingAs($this->user('editor'));
        $this->send($link, 'الغراء فی ۱۳ جزءا')->assertOk()->assertJson(['status' => 'applied']);
        $this->assertSame('الشریعة الغراء فی 13 جزءا', $taken->fresh()->entry_text);
    }

    public function test_a_page_corrected_by_hand_is_not_overwritten_by_a_new_import(): void
    {
        [, $link, $page] = $this->page();
        $this->actingAs($this->user('editor'));
        $this->send($link, 'الغراء فی ۱۳ جزءا')->assertOk();
        $volume = SourceVolume::find($page->source_volume_id);
        $volume->update(['facsimile_code' => 'tc-import-' . $volume->id]);
        $file = sys_get_temp_dir() . '/tc-pages-' . uniqid() . '.jsonl';
        file_put_contents($file, json_encode(['page' => 7, 'text' => 'متن تازه']) . "\n" . json_encode(['page' => 8, 'text' => 'صفحۀ دیگر']) . "\n");
        try {
            $this->artisan('sources:import-pages', ['volume' => $volume->facsimile_code, 'pages' => $file])->assertSuccessful();
            $this->assertStringContainsString('فی 13 جزءا', $page->fresh()->text);
            $this->assertSame('صفحۀ دیگر', SourcePage::where('source_volume_id', $volume->id)->where('page', 8)->value('text'));
            $this->artisan('sources:import-pages', ['volume' => $volume->facsimile_code, 'pages' => $file, '--overwrite-edited' => true])->assertSuccessful();
            $this->assertSame('متن تازه', $page->fresh()->text);
        } finally {
            @unlink($file);
        }
    }
}
