<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\NoteLink;
use App\Models\ReadingItem;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use App\Support\TextAnchor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The desk's research tools: notes on pieces of source text, the reading queue and the comparison of copies (step 14.570). */
class DeskToolsTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        return User::create(['name' => 'کاربر ابزار', 'email' => 'tools-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']);
    }

    private function volume(array $pages): array
    {
        $source = Source::create(['code' => 'tl-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ آزمایشی ابزار', 'unit' => 'صفحه', 'volumes_count' => 5, 'metadata' => ['images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 5]);
        foreach ($pages as $page => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => $page, 'text' => $text]);
        }

        return [$source, $volume];
    }

    public function test_text_is_folded_alike_however_it_is_written(): void
    {
        $this->assertSame(TextAnchor::fold('رسالة في الكلام، ص 12'), TextAnchor::fold('رسالۀ فی‌ الکــلام ص ۱۲'));
        $this->assertSame('ابتداه12', TextAnchor::fold('اَبتدأهُ: ١٢'));
        $this->assertTrue(TextAnchor::found('شرح   اللمعة', 'کتاب شرح اللمعۀ دمشقیه'));
        $this->assertFalse(TextAnchor::found('...', 'هر متنی'));
    }

    public function test_a_note_on_a_piece_of_a_source_page_keeps_its_quote(): void
    {
        [$source, $volume] = $this->volume([3366 => 'شرح اللمعة الدمشقیة للشهید الثانی، نسخة کتبت سنة 1080']);
        $user = $this->user();
        $this->actingAs($user);

        $note = $this->postJson(route('desk.notes.store'), [
            'body' => 'تاریخ کتابت را با نسخۀ مجلس بسنجم',
            'link' => ['type' => 'source-page', 'id' => $volume->id, 'page' => 3366],
            'anchor' => ['quote' => 'کتبت سنة ۱۰۸۰', 'prefix' => 'للشهیدالثانینسخه', 'suffix' => ''],
        ])->assertOk()->json();
        $link = NoteLink::where('note_id', $note['id'])->sole();
        $this->assertSame(['کتبت سنة ۱۰۸۰', 'للشهیدالثانینسخه', false], [$link->quote, $link->prefix, $link->lost]);
        $this->assertSame('کتبت سنة ۱۰۸۰', $note['links'][0]['quote']);

        // the page carries its marks for the script, and the desk shows the quote
        $this->get(route('source-pages.show', [$source->code, 5, 3366]))->assertOk()->assertSee('data-text-notes', false)
            ->assertSee('textNotes(', false)->assertSee('تاریخ کتابت را با نسخۀ مجلس بسنجم');
        $this->get(route('desk', ['tab' => 'notes']))->assertOk()->assertSee('data-note-quote', false);

        // an anchor is for a source's text only, and needs letters
        $work = Work::create(['primary_title' => 'اثر ابزار', 'clean_title' => 'اثر ابزار', 'slug' => 'tl-' . uniqid()]);
        $this->postJson(route('desk.notes.store'), ['body' => 'x', 'link' => ['type' => 'work', 'id' => $work->id], 'anchor' => ['quote' => 'اثر']])->assertStatus(422);
        $this->postJson(route('desk.notes.store'), ['body' => 'x', 'link' => ['type' => 'source-page', 'id' => $volume->id, 'page' => 3366], 'anchor' => ['quote' => '…']])->assertStatus(422);

        // a text imported again without the quote loses it; restored, finds it again
        DB::table('source_pages')->where('source_volume_id', $volume->id)->update(['text' => 'متن دیگری']);
        $this->artisan('desk:check-anchors')->assertSuccessful();
        $this->assertTrue($link->fresh()->lost);
        DB::table('source_pages')->where('source_volume_id', $volume->id)->update(['text' => 'نسخه کتبت سنه ۱۰۸۰ هجری']);
        $this->artisan('desk:check-anchors')->assertSuccessful();
        $this->assertFalse($link->fresh()->lost);
    }

    public function test_the_reading_queue_is_read_in_order(): void
    {
        [$source, $volume] = $this->volume([10 => 'یک', 11 => 'دو', 12 => 'سه', 14 => 'چهار']);
        $user = $this->user();
        $this->actingAs($user);

        $this->postJson(route('desk.reading.toggle'), ['type' => 'source-page', 'id' => $volume->id, 'page' => 10])->assertOk()->assertJson(['queued' => true, 'unread' => 1]);
        $this->postJson(route('desk.reading.following'), ['id' => $volume->id, 'page' => 10, 'count' => 10])->assertOk()->assertJson(['added' => 3, 'unread' => 4]);
        $items = ReadingItem::where('user_id', $user->id)->orderBy('position')->get();
        $this->assertSame([10, 11, 12, 14], $items->pluck('page')->all());
        $this->assertStringContainsString('ج ۵، ص ۱۱', $items[1]->title);

        $this->get(route('source-pages.show', [$source->code, 5, 10]))->assertOk()->assertSee('خواندم، بعدی', false);
        $this->postJson(route('desk.reading.order'), ['items' => [$items[0]->id, $items[3]->id, $items[1]->id, $items[2]->id, 999999]])->assertOk()->assertJson(['ordered' => 4]);
        $this->postJson(route('desk.reading.read', $items[0]))->assertOk()
            ->assertJson(['next' => route('source-pages.show', [$source->code, 5, 14]), 'unread' => 3]);

        $this->get(route('desk', ['tab' => 'reading']))->assertOk()->assertSee('آغاز خواندن')->assertSee('خوانده‌ها');
        $this->postJson(route('desk.reading.unread', $items[0]))->assertOk()->assertJson(['unread' => 4]);
        $this->postJson(route('desk.reading.toggle'), ['type' => 'source-page', 'id' => $volume->id, 'page' => 11])->assertJson(['queued' => false, 'unread' => 3]);

        $this->actingAs($this->user())->postJson(route('desk.reading.read', $items[0]))->assertNotFound();
        $this->actingAs($user)->postJson(route('desk.reading.read', $items[0]))->assertOk();
        $this->delete(route('desk.reading.clear'))->assertRedirect();
        $this->assertSame(2, ReadingItem::where('user_id', $user->id)->count());
    }

    public function test_copies_are_compared_side_by_side(): void
    {
        $work = Work::create(['primary_title' => 'اثر مقایسه', 'clean_title' => 'اثر مقایسه', 'slug' => 'tl-' . uniqid()]);
        $library = Library::create(['name' => 'کتابخانۀ مقایسه', 'city' => 'قم', 'slug' => 'tl-lib-' . uniqid()]);
        $make = fn ($n, $values) => Manuscript::create($values + ['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => (string) (8000 + $n),
            'volume_number' => 1, 'page_start' => 1, 'sequence_number' => $n]);
        $a = $make(1, ['copy_date_raw' => '1080', 'incipit_text' => 'الحمد لله رب العالمین و الصلاة', 'script_names' => 'نسخ']);
        $b = $make(2, ['copy_date_raw' => '1102', 'incipit_text' => 'الحمد لله الذی خلق و الصلاة', 'script_names' => 'نسخ']);
        $c = $make(3, []);

        $page = $this->get(route('compare', ['ms' => "{$a->id},{$b->id},0,{$a->id}"]))->assertOk()
            ->assertSee('کتابخانۀ مقایسه، ش ۸۰۰۱')->assertSee('ش ۸۰۰۲')->assertSee('۱۰۸۰')->assertSee('۱۱۰۲')
            ->assertSee('data-differs', false)->assertSee('آغاز')->assertSee('noindex', false);
        // the base of the word comparison can be any column (step 14.596)
        $page->assertSee('data-compare-base', false)->assertSee('پایۀ سنجش');
        // the work's other copy can be added, and a copy removed, by a button of a form, not by a link that a crawler
        // would follow from every set of copies to every other (step 14.788)
        $page->assertSee('name="ms" value="' . "{$a->id},{$b->id},{$c->id}" . '"', false)->assertSee('name="ms" value="' . $b->id . '"', false)
            ->assertDontSee('href="' . route('compare', ['ms' => "{$a->id},{$b->id},{$c->id}"]), false)
            ->assertDontSee('href="' . route('compare', ['ms' => $b->id]) . '"', false)
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        $this->get(route('compare'))->assertOk()->assertSee('نسخه‌ای برای مقایسه برگزیده نشده است');

        $this->assertTrue(str_contains($page->getContent(), 'مقایسۀ نسخه‌های یک اثر'));
        // the copy's page gives the button to a guest as well as to a member (step 14.670)
        $this->get(route('manuscripts.show', $a))->assertOk()->assertSee('data-compare-button', false)->assertSee(route('compare', ['ms' => $a->id]), false)
            ->assertSee('rel="nofollow" data-compare-button', false);
        $this->actingAs($this->user())->get(route('manuscripts.show', $a))->assertOk()->assertSee(route('compare', ['ms' => $a->id]), false);
    }
}
