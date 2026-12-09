<?php

namespace Tests\Feature;

use App\Models\EntityRedirect;
use App\Models\Note;
use App\Models\NoteLink;
use App\Models\Person;
use App\Models\RecentView;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The desk's notes, quick note and recent views (step 14.561). */
class DeskNotesTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        return User::create(['name' => 'کاربر یادداشت', 'email' => 'notes-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']);
    }

    private function work(string $title = 'اثر آزمایشی یادداشت'): Work
    {
        $author = Person::create(['name' => 'مؤلف آزمایشی یادداشت', 'normalized_name' => 'مولف ازمایشی یادداشت', 'slug' => 'nt-' . uniqid()]);

        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'nt-' . uniqid(), 'author_id' => $author->id]);
    }

    public function test_a_note_links_to_the_records_whose_addresses_it_holds(): void
    {
        $user = $this->user();
        $work = $this->work();
        $url = route('works.show', $work);

        $note = $this->actingAs($user)->postJson(route('desk.notes.store'), ['body' => "نسخه‌های این را ببینم: $url.\n<script>x</script> و https://example.org/a"])
            ->assertOk()->assertJsonPath('links.0.title', 'اثر آزمایشی یادداشت')->assertJsonPath('links.0.origin', 'text')->json();

        // the address shows as the record's title; other text is escaped; another site's address stays an address
        $this->assertStringContainsString('class="desk-chip" data-note-record>اثر آزمایشی یادداشت</a>.', $note['html']);
        $this->assertStringContainsString('&lt;script&gt;', $note['html']);
        $this->assertStringContainsString('href="https://example.org/a"', $note['html']);
        $this->assertSame('نسخه‌های این را ببینم: اثر آزمایشی یادداشت.', $note['heading']);

        $this->get(route('desk'))->assertOk()->assertSee('اثر آزمایشی یادداشت')->assertSee('data-desk-compose', false);
        $this->get(route('desk', ['q' => 'آزمایشی یادداشت']))->assertSee('نسخه‌های این را ببینم');
        $this->get(route('desk', ['q' => 'ناموجود']))->assertDontSee('نسخه‌های این را ببینم');

        // the address taken out of the text takes its link with it
        $this->patchJson(route('desk.notes.update', $note['id']), ['body' => 'دیگر پیوندی نیست'])->assertOk()->assertJsonCount(0, 'links');
        $this->assertSame(0, NoteLink::where('note_id', $note['id'])->count());

        $text = $this->get(route('desk.notes.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('دیگر پیوندی نیست', $text);
    }

    public function test_the_quick_note_of_a_record_page(): void
    {
        $user = $this->user();
        $work = $this->work();

        $this->actingAs($user)->get(route('works.show', $work))->assertOk()
            ->assertSee('data-desk-context', false)->assertSee('data-quick-note', false)->assertSee('data-note-button', false);
        $this->assertTrue(RecentView::where('user_id', $user->id)->where('viewable_id', $work->id)->where('title', 'اثر آزمایشی یادداشت')->exists());

        $this->postJson(route('desk.notes.store'), ['body' => 'یادداشت سریع روی اثر', 'link' => ['type' => 'work', 'id' => $work->id]])
            ->assertOk()->assertJsonPath('links.0.origin', 'manual');
        $this->postJson(route('desk.notes.store'), ['body' => 'یادداشتی آزاد'])->assertOk()->assertJsonCount(0, 'links');
        $this->postJson(route('desk.notes.store'), ['body' => '   '])->assertStatus(422);

        $this->getJson(route('desk.notes.for', ['type' => 'work', 'id' => $work->id]))->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('notes.0.heading', 'یادداشت سریع روی اثر');
        $this->get(route('works.show', $work))->assertSee('notes: 1', false);
    }

    public function test_a_note_is_pinned_linked_by_hand_and_unlinked(): void
    {
        $user = $this->user();
        $work = $this->work();
        $other = $this->work('اثر دوم یادداشت');
        $this->actingAs($user)->get(route('works.show', $other))->assertOk();

        $first = $this->postJson(route('desk.notes.store'), ['body' => 'نخست'])->json('id');
        $id = $this->postJson(route('desk.notes.store'), ['body' => 'دوم', 'link' => ['type' => 'work', 'id' => $work->id]])->json('id');
        $this->patchJson(route('desk.notes.update', $first), ['pinned' => true])->assertOk()->assertJson(['pinned' => true, 'body' => 'نخست']);
        $this->assertSame([$first, $id], Note::where('user_id', $user->id)->orderByDesc('pinned')->latest('updated_at')->pluck('id')->all());

        // the picker offers the recent views and links one
        $this->getJson(route('desk.notes.picker', ['q' => 'دوم']))->assertOk()->assertJsonPath('0.title', 'اثر دوم یادداشت')->assertJsonPath('0.type', 'work');
        $note = $this->postJson(route('desk.notes.link', $id), ['type' => 'work', 'id' => $other->id])->assertOk()->assertJsonCount(2, 'links')->json();
        $this->deleteJson(route('desk.notes.unlink', [$id, $note['links'][0]['id']]))->assertOk()->assertJsonCount(1, 'links')
            ->assertJsonPath('links.0.title', 'اثر دوم یادداشت');

        $this->deleteJson(route('desk.notes.destroy', $id))->assertOk();
        $this->assertSame(0, NoteLink::where('note_id', $id)->count());
    }

    public function test_notes_and_recent_views_are_private(): void
    {
        $work = $this->work();
        $owner = $this->user();
        $id = $this->actingAs($owner)->postJson(route('desk.notes.store'), ['body' => 'رازِ من', 'link' => ['type' => 'work', 'id' => $work->id]])->json('id');
        $this->get(route('works.show', $work))->assertOk();

        $other = $this->user();
        $this->actingAs($other)->patchJson(route('desk.notes.update', $id), ['body' => 'x'])->assertNotFound();
        $this->deleteJson(route('desk.notes.destroy', $id))->assertNotFound();
        $this->postJson(route('desk.notes.link', $id), ['type' => 'work', 'id' => $work->id])->assertNotFound();
        $this->getJson(route('desk.notes.for', ['type' => 'work', 'id' => $work->id]))->assertJsonPath('count', 0);
        $this->get(route('desk'))->assertDontSee('رازِ من');
        $this->get(route('desk', ['tab' => 'recent']))->assertDontSee('اثر آزمایشی یادداشت');
        $this->getJson(route('desk.notes.picker'))->assertExactJson([]);
        $this->assertSame('رازِ من', Note::find($id)->body);
    }

    public function test_a_source_page_address_links_its_page(): void
    {
        $source = Source::create(['code' => 'nt-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ آزمایشی یادداشت', 'unit' => 'صفحه', 'volumes_count' => 5, 'metadata' => ['images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 5]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 3366, 'text' => 'متن صفحۀ آزمایشی']);
        $user = $this->user();

        $this->actingAs($user)->get(route('source-pages.show', [$source->code, 5, 3366]))->assertOk()->assertSee('data-desk-context', false);
        $this->get(route('desk', ['tab' => 'recent']))->assertOk()->assertSee('فهرستوارۀ آزمایشی یادداشت')->assertSee('ج ۵، ص ۳۳۶۶')->assertSee('امروز');

        $note = $this->postJson(route('desk.notes.store'), ['body' => 'ببین ' . route('source-pages.show', [$source->code, 5, 3366])])->assertOk()->json();
        $link = NoteLink::findOrFail($note['links'][0]['id']);
        $this->assertSame([SourceVolume::class, $volume->id, 3366], [$link->linkable_type, $link->linkable_id, $link->page]);

        $this->delete(route('desk.recent.clear'))->assertRedirect(route('desk', ['tab' => 'recent']));
        $this->assertSame(0, RecentView::where('user_id', $user->id)->count());
    }

    public function test_a_merged_records_links_and_views_go_to_the_record_it_went_into(): void
    {
        [$a, $b] = [$this->work('اثر ادغام‌شده'), $this->work('اثر مقصد')];
        $user = $this->user();
        $this->actingAs($user)->get(route('works.show', $a))->assertOk();
        $this->get(route('works.show', $b))->assertOk();
        $one = $this->postJson(route('desk.notes.store'), ['body' => 'یک', 'link' => ['type' => 'work', 'id' => $a->id]])->json('id');
        $both = $this->postJson(route('desk.notes.store'), ['body' => 'دو', 'link' => ['type' => 'work', 'id' => $a->id]])->json('id');
        $this->postJson(route('desk.notes.link', $both), ['type' => 'work', 'id' => $b->id])->assertOk();

        EntityRedirect::recordRedirect('works', $a->id, $b->id);

        $this->assertSame([$b->id], NoteLink::where('note_id', $one)->pluck('linkable_id')->all());
        $this->assertSame([$b->id], NoteLink::where('note_id', $both)->pluck('linkable_id')->all());
        $this->assertSame([$b->id], RecentView::where('user_id', $user->id)->pluck('viewable_id')->all());
    }

    public function test_recent_views_keep_the_last_ones(): void
    {
        $user = $this->user();
        $work = $this->work();
        foreach (range(1, RecentView::KEEP + 5) as $i) {
            RecentView::create(['user_id' => $user->id, 'viewable_type' => Work::class, 'viewable_id' => 1000000 + $i, 'title' => "t$i", 'viewed_at' => now()->subMinutes(1000 - $i)]);
        }
        RecentView::record($user, $work, 0, 'تازه');
        RecentView::prune($user->id);

        $this->assertSame(RecentView::KEEP, RecentView::where('user_id', $user->id)->count());
        $this->assertTrue(RecentView::where('user_id', $user->id)->where('viewable_id', $work->id)->exists());
        $this->assertFalse(RecentView::where('user_id', $user->id)->where('viewable_id', 1000001)->exists());
    }
}
