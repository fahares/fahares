<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use App\Models\EntityRedirect;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Bookmarks and the user's «میز کار» (step 14.551, backlog item 101). */
class BookmarksTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        return User::create(['name' => 'کاربر میز کار', 'email' => 'desk-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']);
    }

    private function work(string $title = 'اثر آزمایشی نشان'): Work
    {
        $author = Person::create(['name' => 'مؤلف آزمایشی نشان', 'normalized_name' => 'مولف ازمایشی نشان', 'slug' => 'bm-' . uniqid()]);

        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'bm-' . uniqid(), 'author_id' => $author->id]);
    }

    public function test_a_guest_is_sent_to_sign_in_and_comes_back_to_add_it(): void
    {
        $work = $this->work();
        $this->get(route('works.show', $work))->assertOk()->assertSee('برای نشان‌گذاری وارد شوید', false);

        $add = route('desk.add', ['type' => 'work', 'id' => $work->id]);
        $this->get($add)->assertRedirect(route('login'));
        $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->assertUnauthorized();

        $this->actingAs($this->user())->get($add)->assertRedirect(route('works.show', $work) . '#bookmark');
    }

    public function test_a_user_bookmarks_a_work_files_it_and_finds_it_on_the_desk(): void
    {
        $user = $this->user();
        $work = $this->work();
        $this->actingAs($user)->get(route('works.show', $work))->assertOk()->assertSee('data-bookmark', false)->assertDontSee('نشان‌شده</span>', false);

        $res = $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->assertOk()->assertJson(['on' => true]);
        $id = $res->json('id');
        // a second click of a stale page does not add it twice
        $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->assertOk()->assertJson(['id' => $id]);
        $this->assertSame(1, Bookmark::where('user_id', $user->id)->count());
        $this->assertSame('اثر آزمایشی نشان', Bookmark::find($id)->title);

        $this->get(route('works.show', $work))->assertSee('نشان‌شده</span>', false);

        $this->patchJson(route('desk.bookmarks.update', $id), ['status' => 'nope'])->assertStatus(422);
        $this->patchJson(route('desk.bookmarks.update', $id), ['status' => 'to-see'])->assertOk()->assertJson(['status' => 'to-see']);
        $project = $this->postJson(route('desk.projects.store'), ['title' => '  رساله   دکتری ', 'type' => 'bookmark', 'id' => $id])
            ->assertOk()->assertJson(['title' => 'رساله دکتری'])->json('id');

        $this->get(route('desk', ['tab' => 'bookmarks']))->assertOk()->assertSee('اثر آزمایشی نشان')->assertSee('مؤلف آزمایشی نشان');
        $this->get(route('desk', ['tab' => 'bookmarks', 'q' => 'آزمایشی']))->assertSee('اثر آزمایشی نشان');
        $this->get(route('desk', ['tab' => 'bookmarks', 'q' => 'ناموجود']))->assertDontSee('اثر آزمایشی نشان');
        $this->get(route('desk', ['type' => 'person']))->assertDontSee('اثر آزمایشی نشان');
        $this->get(route('desk', ['project' => $project]))->assertSee('اثر آزمایشی نشان');
        $this->get(route('desk', ['project' => '-']))->assertDontSee('اثر آزمایشی نشان');
        $this->get(route('desk', ['status' => 'to-see']))->assertSee('اثر آزمایشی نشان');
        $this->get(route('desk', ['status' => 'seen']))->assertDontSee('اثر آزمایشی نشان');

        $csv = $this->get(route('desk.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('اثر آزمایشی نشان', $csv);
        $this->assertStringContainsString('رساله دکتری', $csv);
        $this->assertStringContainsString('باید دید', $csv);

        $this->deleteJson(route('desk.bookmarks.destroy', $id))->assertOk()->assertJson(['on' => false]);
        $this->assertSame(0, Bookmark::where('user_id', $user->id)->count());
    }

    public function test_bookmarks_are_private(): void
    {
        $work = $this->work();
        $owner = $this->user();
        $id = $this->actingAs($owner)->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->json('id');

        $other = $this->user();
        $this->actingAs($other)->patchJson(route('desk.bookmarks.update', $id), ['status' => 'seen'])->assertNotFound();
        $this->deleteJson(route('desk.bookmarks.destroy', $id))->assertNotFound();
        $this->get(route('desk', ['tab' => 'bookmarks']))->assertOk()->assertDontSee('اثر آزمایشی نشان');
        $this->assertTrue(Bookmark::whereKey($id)->exists());
    }

    public function test_a_source_page_is_bookmarked_with_its_page(): void
    {
        $source = Source::create(['code' => 'bm-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ آزمایشی نشان', 'unit' => 'صفحه', 'volumes_count' => 5, 'metadata' => ['images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 5]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 3366, 'text' => 'متن صفحۀ آزمایشی']);
        $user = $this->user();

        $this->actingAs($user)->get(route('source-pages.show', [$source->code, 5, 3366]))->assertOk()->assertSee('data-bookmark', false);
        $this->postJson(route('desk.bookmarks.store'), ['type' => 'source-page', 'id' => $volume->id])->assertStatus(422);
        $this->postJson(route('desk.bookmarks.store'), ['type' => 'source-page', 'id' => $volume->id, 'page' => 3366])->assertOk();

        $this->get(route('desk', ['type' => 'source-page']))->assertOk()->assertSee('فهرستوارۀ آزمایشی نشان')->assertSee('ج ۵، ص ۳۳۶۶')
            ->assertSee(route('source-pages.show', [$source->code, 5, 3366]), false);
        $this->get(route('source-pages.show', [$source->code, 5, 3366]))->assertSee('نشان‌شده</span>', false);
    }

    public function test_a_merged_records_bookmarks_go_to_the_record_it_went_into(): void
    {
        [$a, $b] = [$this->work('اثر ادغام‌شده'), $this->work('اثر مقصد')];
        $one = $this->user();
        $two = $this->user();
        Bookmark::create(['user_id' => $one->id, 'bookmarkable_type' => Work::class, 'bookmarkable_id' => $a->id]);
        $merged = Bookmark::create(['user_id' => $two->id, 'bookmarkable_type' => Work::class, 'bookmarkable_id' => $a->id, 'status' => 'seen']);
        $project = \App\Models\Project::create(['user_id' => $two->id, 'title' => 'پروژه']);
        $project->add($merged);
        Bookmark::create(['user_id' => $two->id, 'bookmarkable_type' => Work::class, 'bookmarkable_id' => $b->id]);

        EntityRedirect::recordRedirect('works', $a->id, $b->id);

        $this->assertSame([$b->id], Bookmark::where('user_id', $one->id)->pluck('bookmarkable_id')->all());
        $kept = Bookmark::where('user_id', $two->id)->sole();
        $this->assertSame($b->id, $kept->bookmarkable_id);
        $this->assertSame('seen', $kept->status);
        $this->assertSame([$kept->id], $project->items()->pluck('itemable_id')->all());
    }

    public function test_a_gone_record_stays_on_the_desk_by_its_title(): void
    {
        $user = $this->user();
        $work = $this->work('اثر حذف‌شده');
        $this->actingAs($user)->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->assertOk();
        DB::table('works')->where('id', $work->id)->delete();

        $this->get(route('desk', ['tab' => 'bookmarks']))->assertOk()->assertSee('اثر حذف‌شده')->assertSee('این رکورد دیگر در فهارس نیست');
    }

    public function test_the_menu_has_the_desk(): void
    {
        $this->actingAs($this->user())->get(route('desk', ['tab' => 'bookmarks']))->assertOk()->assertSee('هنوز نشانی نگذاشته‌اید')
            ->assertSee('href="' . route('desk') . '"', false);
    }
}
