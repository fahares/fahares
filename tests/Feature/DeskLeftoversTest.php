<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use App\Models\Note;
use App\Models\Person;
use App\Models\Project;
use App\Models\SavedSearch;
use App\Models\User;
use App\Models\Work;
use App\Support\Tags;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The leftovers of the desk (step 14.596, backlog item 189): tags, CSL-JSON, a saved search in a project, lists in the footer and the sitemap. */
class DeskLeftoversTest extends TestCase
{
    use DatabaseTransactions;

    private function user(string $name = 'کاربر برچسب'): User
    {
        return tap(User::create(['name' => $name, 'email' => 'left-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']), fn (User $u) => $u->markEmailAsVerified());
    }

    private function work(string $title = 'اثر برچسب‌خورده'): Work
    {
        $author = Person::create(['name' => 'مؤلف برچسب', 'normalized_name' => 'مولف برچسب', 'slug' => 'lf-' . uniqid()]);

        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'lf-' . uniqid(), 'author_id' => $author->id]);
    }

    public function test_tags_are_cleaned(): void
    {
        $this->assertSame(['تصحیح', 'منطق', 'سفر قم'], Tags::clean(' #تصحیح، منطق ,منطق; سفر   قم ،'));
        $this->assertNull(Tags::clean(' ، '));
        $this->assertCount(Tags::MAX, Tags::clean(range(1, 20)));
        $this->assertSame(Tags::LENGTH, mb_strlen(Tags::clean([str_repeat('الف', 40)])[0]));
    }

    public function test_bookmarks_and_notes_carry_tags_and_the_desk_filters_by_them(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $tagged = $this->work();
        $other = $this->work('اثر بی برچسب');
        $id = $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $tagged->id])->json('id');
        $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $other->id])->assertOk();
        $this->patchJson(route('desk.bookmarks.update', $id), ['status' => 'image-have'])->assertOk();

        // tags alone leave the status as it was
        $this->patchJson(route('desk.bookmarks.update', $id), ['tags' => 'تصحیح، #منطق'])->assertOk()
            ->assertJson(['tags' => ['تصحیح', 'منطق'], 'status' => 'image-have']);
        $this->assertSame(['تصحیح', 'منطق'], Bookmark::find($id)->tags);

        $note = $this->postJson(route('desk.notes.store'), ['body' => 'یادداشت برچسب‌دار'])->json('id');
        $this->postJson(route('desk.notes.store'), ['body' => 'یادداشت بی برچسب'])->assertOk();
        $this->patchJson(url('/my/desk/notes/' . $note), ['tags' => ['منطق']])->assertOk()->assertJson(['tags' => ['منطق']]);

        $this->assertSame(['منطق' => 2, 'تصحیح' => 1], Tags::forUser($user->id));
        $this->get(route('desk', ['tab' => 'bookmarks', 'tag' => 'تصحیح']))->assertOk()
            ->assertSee('data-desk-tags', false)->assertSee('اثر برچسب‌خورده')->assertDontSee('اثر بی برچسب');
        $this->get(route('desk', ['tab' => 'notes', 'tag' => 'منطق']))->assertOk()
            ->assertSee('یادداشت برچسب‌دار')->assertDontSee('یادداشت بی برچسب');

        // emptied, the tags are gone
        $this->patchJson(url('/my/desk/notes/' . $note), ['tags' => ''])->assertOk()->assertJson(['tags' => []]);
        $this->assertNull(Note::find($note)->tags);
        // another's bookmark stays closed
        $this->actingAs($this->user('دیگری'))->patchJson(route('desk.bookmarks.update', $id), ['tags' => 'x'])->assertNotFound();
    }

    public function test_a_project_bibliography_comes_as_csl_json(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $work = $this->work('شرح الشمسیة');
        $id = $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->json('id');
        $this->post(route('desk.projects.store'), ['title' => 'پروژۀ CSL', 'type' => 'bookmark', 'id' => $id])->assertRedirect();
        $project = Project::where('user_id', $user->id)->sole();

        $response = $this->get(route('desk.projects.bibliography', [$project, 'json']))->assertOk();
        $this->assertStringStartsWith('application/vnd.citationstyles.csl+json', $response->headers->get('Content-Type'));
        $items = json_decode($response->getContent(), true);
        $this->assertSame('fahares-work-' . $work->id, $items[0]['id']);
        $this->assertSame('شرح الشمسیة', $items[0]['title']);
        $this->assertSame([['literal' => 'مؤلف برچسب']], $items[0]['author']);
        $this->assertSame(route('works.show', $work->id), $items[0]['URL']);
        $this->get(route('desk.projects.show', $project))->assertSee('CSL-JSON');
    }

    public function test_a_saved_search_stands_in_a_project(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $search = SavedSearch::create(['user_id' => $user->id, 'title' => 'نسخه‌های شرح شمسیه', 'type' => 'manuscripts',
            'params' => ['type' => 'manuscripts', 'q' => 'شمسیه'], 'checked_at' => now()]);
        $this->post(route('desk.projects.store'), ['title' => 'پروژۀ جست‌وجو'])->assertRedirect();
        $project = Project::where('user_id', $user->id)->sole();

        $this->postJson(route('desk.projects.add', $project), ['type' => 'search', 'id' => $search->id])->assertOk()->assertJson(['in' => true]);
        $this->getJson(route('desk.projects.choices', ['type' => 'search', 'id' => $search->id]))->assertJsonFragment(['in' => true]);
        $this->get(route('desk.projects.show', $project))->assertOk()->assertSee('نسخه‌های شرح شمسیه')->assertSee('جست‌وجو در');
        $this->get(route('desk', ['tab' => 'follows']))->assertSee('data-search-to-project', false);

        // shown on the public list too, and gone with the search
        $this->patchJson(route('desk.projects.share', $project), ['public' => true])->assertOk();
        $this->get(route('lists.show', $project))->assertSee('نسخه‌های شرح شمسیه');
        $search->delete();
        $this->assertSame(0, $project->items()->count());

        // another's search cannot be put in
        $theirs = SavedSearch::create(['user_id' => $this->user('دیگری')->id, 'title' => 'از دیگری', 'type' => 'works', 'params' => ['type' => 'works']]);
        $this->postJson(route('desk.projects.add', $project), ['type' => 'search', 'id' => $theirs->id])->assertNotFound();
    }

    public function test_the_lists_are_in_the_footer_and_the_sitemap(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $this->post(route('desk.projects.store'), ['title' => 'فهرست منتشرشده'])->assertRedirect();
        $public = Project::where('user_id', $user->id)->sole();
        $this->patchJson(route('desk.projects.share', $public), ['public' => true])->assertOk();
        $this->post(route('desk.projects.store'), ['title' => 'فهرست پنهان'])->assertRedirect();
        $hidden = Project::where('user_id', $user->id)->where('title', 'فهرست پنهان')->sole();
        auth()->logout();

        $this->get(route('about'))->assertSee(route('lists.index'), false);
        Cache::flush();
        $xml = $this->get(route('sitemap.chunk', ['type' => 'static', 'page' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('<loc>' . route('lists.index') . '</loc>', $xml);
        $this->assertStringContainsString('<loc>' . route('lists.show', $public->id) . '</loc>', $xml);
        $this->assertStringNotContainsString('<loc>' . route('lists.show', $hidden->id) . '</loc>', $xml);
    }
}
