<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use App\Models\Note;
use App\Models\Person;
use App\Models\Project;
use App\Models\ProjectItem;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The desk's projects: their items, order and bibliography (step 14.564). */
class DeskProjectsTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        return User::create(['name' => 'کاربر پروژه', 'email' => 'project-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']);
    }

    private function work(string $title): Work
    {
        $author = Person::create(['name' => 'مؤلف آزمایشی پروژه', 'normalized_name' => 'مولف ازمایشی پروژه', 'slug' => 'pj-' . uniqid()]);

        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'pj-' . uniqid(), 'author_id' => $author->id]);
    }

    public function test_a_project_gathers_bookmarks_and_notes_in_the_users_order(): void
    {
        $user = $this->user();
        $work = $this->work('اثر نخست پروژه');
        $this->actingAs($user);
        $bookmark = $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->json('id');
        $note = $this->postJson(route('desk.notes.store'), ['body' => 'یادداشت پروژه'])->json('id');

        $this->post(route('desk.projects.store'), ['title' => 'شرح لمعه', 'description' => 'نسخه‌های کهن'])->assertRedirect();
        $project = Project::where('user_id', $user->id)->sole();
        $this->postJson(route('desk.projects.store'), ['title' => 'شرح لمعه', 'type' => 'note', 'id' => $note])->assertOk()->assertJson(['id' => $project->id]);
        $this->postJson(route('desk.projects.add', $project), ['type' => 'bookmark', 'id' => $bookmark])->assertOk()->assertJson(['in' => true]);
        $this->postJson(route('desk.projects.add', $project), ['type' => 'bookmark', 'id' => $bookmark])->assertOk();
        $this->assertSame(2, $project->items()->count());

        $this->getJson(route('desk.projects.choices', ['type' => 'bookmark', 'id' => $bookmark]))->assertOk()
            ->assertExactJson([['id' => $project->id, 'title' => 'شرح لمعه', 'in' => true]]);

        [$first, $second] = $project->items()->pluck('id')->all();
        $this->postJson(route('desk.projects.order', $project), ['items' => [$second, $first, 999999]])->assertOk();
        $this->assertSame([$second, $first], $project->items()->pluck('id')->all());

        $this->get(route('desk.projects.show', $project))->assertOk()->assertSee('شرح لمعه')->assertSee('نسخه‌های کهن')
            ->assertSee('اثر نخست پروژه')->assertSee('یادداشت پروژه');
        $this->get(route('desk', ['tab' => 'projects']))->assertOk()->assertSee('شرح لمعه')->assertSee('۲ مورد');
        $this->get(route('desk', ['tab' => 'notes']))->assertSee('شرح لمعه');

        $this->patchJson(route('desk.projects.update', $project), ['title' => 'شرح لمعۀ دمشقیه'])->assertOk();
        Project::create(['user_id' => $user->id, 'title' => 'دیگر']);
        $this->patchJson(route('desk.projects.update', $project), ['title' => 'دیگر'])->assertStatus(422);

        $this->deleteJson(route('desk.projects.remove', $project), ['type' => 'note', 'id' => $note])->assertOk()->assertJson(['in' => false]);
        $this->assertSame(1, $project->items()->count());

        // a bookmark taken off leaves the project; the project deleted leaves the bookmarks
        $this->deleteJson(route('desk.bookmarks.destroy', $bookmark))->assertOk();
        $this->assertSame(0, $project->items()->count());
        $again = $this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->json('id');
        $project->add(Bookmark::find($again));
        $this->delete(route('desk.projects.destroy', $project))->assertRedirect(route('desk', ['tab' => 'projects']));
        $this->assertTrue(Bookmark::whereKey($again)->exists());
        $this->assertSame(0, ProjectItem::where('itemable_id', $again)->where('itemable_type', Bookmark::class)->count());
    }

    public function test_a_projects_bibliography(): void
    {
        $user = $this->user();
        $work = $this->work('اثر کتاب‌شناسی');
        $person = Person::create(['name' => 'شخص کتاب‌شناسی', 'normalized_name' => 'شخص کتابشناسی', 'slug' => 'pj-' . uniqid()]);
        $source = Source::create(['code' => 'pj-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ آزمایشی پروژه', 'unit' => 'صفحه', 'volumes_count' => 5, 'metadata' => ['images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 5]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 3366, 'text' => 'متن']);

        $this->actingAs($user);
        $project = Project::create(['user_id' => $user->id, 'title' => 'کتاب‌شناسی']);
        $project->add(Bookmark::find($this->postJson(route('desk.bookmarks.store'), ['type' => 'work', 'id' => $work->id])->json('id')));
        $project->add(Bookmark::find($this->postJson(route('desk.bookmarks.store'), ['type' => 'source-page', 'id' => $volume->id, 'page' => 3366])->json('id')));
        // a note's records count too, once each
        $project->add(Note::find($this->postJson(route('desk.notes.store'), ['body' => 'ببین ' . route('people.show', $person) . ' و ' . route('works.show', $work)])->json('id')));

        $text = $this->get(route('desk.projects.bibliography', [$project, 'txt']))->assertOk()->getContent();
        $this->assertStringContainsString('مؤلف آزمایشی پروژه، اثر کتاب‌شناسی، شناسنامۀ اثر، فهارس، ' . route('works.show', $work->id), $text);
        $this->assertStringContainsString('فهرستوارۀ آزمایشی پروژه', $text);
        $this->assertStringContainsString('شخص کتاب‌شناسی', $text);
        $this->assertSame(1, substr_count($text, 'اثر کتاب‌شناسی'));

        $bib = $this->get(route('desk.projects.bibliography', [$project, 'bib']))->assertOk()->getContent();
        $this->assertStringContainsString('@misc{fahares-work-' . $work->id, $bib);
        $this->assertStringContainsString('@book{', $bib);
        $ris = $this->get(route('desk.projects.bibliography', [$project, 'ris']))->assertOk()->getContent();
        $this->assertSame(3, substr_count($ris, 'ER  - '));
        $this->assertStringContainsString('TY  - BOOK', $ris);
    }

    public function test_projects_are_private(): void
    {
        $owner = $this->user();
        $project = Project::create(['user_id' => $owner->id, 'title' => 'پروژۀ خصوصی']);
        $work = $this->work('اثر خصوصی پروژه');
        $bookmark = Bookmark::create(['user_id' => $owner->id, 'bookmarkable_type' => Work::class, 'bookmarkable_id' => $work->id]);

        $other = $this->user();
        $this->actingAs($other)->get(route('desk.projects.show', $project))->assertNotFound();
        $this->patchJson(route('desk.projects.update', $project), ['title' => 'x'])->assertNotFound();
        $this->get(route('desk.projects.bibliography', [$project, 'txt']))->assertNotFound();
        $this->delete(route('desk.projects.destroy', $project))->assertNotFound();
        // nor can another's bookmark go in one's own project
        $mine = Project::create(['user_id' => $other->id, 'title' => 'از آنِ من']);
        $this->postJson(route('desk.projects.add', $mine), ['type' => 'bookmark', 'id' => $bookmark->id])->assertNotFound();
        $this->getJson(route('desk.projects.choices'))->assertExactJson([['id' => $mine->id, 'title' => 'از آنِ من', 'in' => false]]);
        $this->get(route('desk', ['tab' => 'projects']))->assertDontSee('پروژۀ خصوصی');
    }

    public function test_the_record_page_offers_status_and_projects(): void
    {
        $user = $this->user();
        $work = $this->work('اثر وضعیت');
        Bookmark::create(['user_id' => $user->id, 'bookmarkable_type' => Work::class, 'bookmarkable_id' => $work->id, 'status' => 'image-have']);

        $this->actingAs($user)->get(route('works.show', $work))->assertOk()->assertSee('data-bookmark-details', false)
            ->assertSee("status: 'image-have'", false)->assertSee('data-project-picker', false);
    }
}
