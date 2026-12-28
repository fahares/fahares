<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Project;
use App\Models\User;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** A desk project shared by a read-only link or published as a public list (step 14.575). */
class DeskSharingTest extends TestCase
{
    use DatabaseTransactions;

    private function user(string $name = 'کاربر اشتراک'): User
    {
        return tap(User::create(['name' => $name, 'email' => 'share-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']), fn (User $u) => $u->markEmailAsVerified());
    }

    /** A project with a bookmarked work (status «تصویر دارم») and a note. */
    private function project(User $user): Project
    {
        $author = Person::create(['name' => 'مؤلف آزمایشی اشتراک', 'normalized_name' => 'مولف ازمایشی اشتراک', 'slug' => 'sh-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر فهرست عمومی', 'clean_title' => 'اثر فهرست عمومی', 'slug' => 'sh-' . uniqid(), 'author_id' => $author->id]);
        $this->actingAs($user);
        $bookmark = $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->json('id');
        $this->patchJson(url('/my/desk/bookmarks/' . $bookmark), ['status' => 'image-have'])->assertOk();
        $note = $this->postJson(route('desk.notes.store'), ['body' => 'یادداشت پنهان پروژه'])->json('id');
        $this->post(route('desk.projects.store'), ['title' => 'نسخه‌های شرح لمعه', 'description' => 'برای تصحیح'])->assertRedirect();
        $project = Project::where('user_id', $user->id)->sole();
        $this->postJson(route('desk.projects.add', $project), ['type' => 'bookmark', 'id' => $bookmark])->assertOk();
        $this->postJson(route('desk.projects.add', $project), ['type' => 'note', 'id' => $note])->assertOk();

        return $project;
    }

    public function test_a_read_only_link_shows_the_project_without_its_notes_and_statuses(): void
    {
        $owner = $this->user();
        $project = $this->project($owner);
        $this->get(route('desk.projects.show', $project))->assertOk()->assertSee('data-project-sharing', false);

        $link = $this->patchJson(route('desk.projects.share', $project), ['link' => true])->assertOk()->json('link');
        $this->assertNotNull($link);
        $this->assertNull($project->fresh()->published_at);

        auth()->logout();
        $this->get($link)->assertOk()->assertSee('نسخه‌های شرح لمعه')->assertSee('اثر فهرست عمومی')->assertSee('noindex', false)
            ->assertDontSee('یادداشت پنهان پروژه')->assertDontSee('تصویر دارم');
        $this->get(route('shared.bibliography', [$project->fresh()->share_token, 'txt']))->assertOk()->assertSee('اثر فهرست عمومی');
        // not public, and another's project stays closed to the share action
        $this->get(route('lists.show', $project))->assertNotFound();
        $this->actingAs($this->user('دیگری'))->patchJson(route('desk.projects.share', $project), ['public' => true])->assertNotFound();

        // the owner lets the notes be shown; a new link replaces the old
        $this->actingAs($owner)->patchJson(route('desk.projects.share', $project), ['notes' => true])->assertOk();
        $this->get($link)->assertSee('یادداشت پنهان پروژه');
        $this->patchJson(route('desk.projects.share', $project), ['link' => false])->assertOk()->assertJson(['link' => null]);
        $this->patchJson(route('desk.projects.share', $project), ['link' => true])->assertOk();
        $this->get($link)->assertNotFound();
        $this->get(route('shared.show', 'short'))->assertNotFound();
    }

    public function test_a_published_project_is_a_public_list_under_its_chosen_name(): void
    {
        $owner = $this->user('محمد پژوهشگر');
        $project = $this->project($owner);
        $this->patchJson(route('desk.projects.share', $project), ['public' => true, 'public_name' => 'م. پژوهشگر'])->assertOk()
            ->assertJson(['public' => route('lists.show', $project), 'public_name' => 'م. پژوهشگر']);
        $this->get(route('desk', ['tab' => 'projects']))->assertSee('منتشرشده');

        auth()->logout();
        $this->get(route('lists.index'))->assertOk()->assertSee('نسخه‌های شرح لمعه')->assertSee('م. پژوهشگر')->assertSee('۱ مورد');
        $this->get(route('lists.show', $project))->assertOk()->assertSee('گردآوردۀ')->assertSee('م. پژوهشگر')
            ->assertDontSee('محمد پژوهشگر')->assertDontSee('یادداشت پنهان پروژه')->assertDontSee('noindex', false);
        $this->get(route('lists.bibliography', [$project, 'bib']))->assertOk()->assertSee('@misc', false);

        $this->actingAs($owner)->patchJson(route('desk.projects.share', $project), ['public' => false])->assertOk();
        auth()->logout();
        $this->get(route('lists.show', $project))->assertNotFound();
        $this->get(route('lists.index'))->assertDontSee('نسخه‌های شرح لمعه');
    }
}
