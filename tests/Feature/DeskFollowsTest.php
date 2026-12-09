<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Follow;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SavedSearch;
use App\Models\User;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** The desk's saved searches and followed records, and the morning check that finds what is new (step 14.569). */
class DeskFollowsTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        return User::create(['name' => 'کاربر دنبال', 'email' => 'follow-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']);
    }

    private function work(string $title): Work
    {
        $author = Person::create(['name' => 'مؤلف آزمایشی دنبال', 'normalized_name' => 'مولف ازمایشی دنبال', 'slug' => 'fl-' . uniqid()]);

        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'fl-' . uniqid(), 'author_id' => $author->id]);
    }

    private function manuscript(Work $work, Library $library, int $n): Manuscript
    {
        return Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'shelfmark' => (string) (7000 + $n),
            'volume_number' => 1, 'page_start' => 1, 'sequence_number' => $n]);
    }

    public function test_a_followed_work_person_and_library_hear_of_new_manuscripts_and_others_edits(): void
    {
        $user = $this->user();
        $other = $this->user();
        $work = $this->work('اثر دنبال‌شده');
        $library = Library::create(['name' => 'کتابخانۀ دنبال‌شده', 'city' => 'قم', 'slug' => 'fl-lib-' . uniqid()]);
        $this->manuscript($work, $library, 1);
        $this->actingAs($user);

        foreach ([['work', $work->id], ['person', $work->author_id], ['library', $library->id]] as [$type, $id]) {
            $this->postJson(route('desk.follows.toggle'), ['type' => $type, 'id' => $id])->assertOk()->assertJson(['on' => true]);
        }
        $this->postJson(route('desk.follows.toggle'), ['type' => 'manuscript', 'id' => 1])->assertStatus(422);
        $this->get(route('works.show', $work))->assertSee('دنبال می‌کنید')->assertSee('data-follow-button', false);

        // a day later: two new manuscripts, one edit by another and one by the user
        $this->travel(1)->days();
        $this->manuscript($work, $library, 2);
        $this->manuscript($work, $library, 3);
        \DB::table('manuscript_people')->insert(['manuscript_id' => Manuscript::latest('id')->value('id'), 'person_id' => $work->author_id, 'role' => 'scribe', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
        AuditLog::create(['user_id' => $other->id, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'update', 'new_values' => ['x' => 1], 'created_at' => now()]);
        AuditLog::create(['user_id' => $user->id, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'update', 'new_values' => ['x' => 2], 'created_at' => now()]);
        $this->travel(1)->hours();

        $this->artisan('desk:check-follows', ['--user' => $user->id])->assertSuccessful();
        $follows = Follow::where('user_id', $user->id)->get()->keyBy('followable_type');
        $this->assertSame(['since' => now()->toDateString(), 'manuscripts' => 2, 'edits' => 1], $follows[Work::class]->news);
        $this->assertSame(1, $follows[Person::class]->news['manuscripts']);
        $this->assertSame('۲ نسخۀ تازه', $follows[Library::class]->newsLine());
        $notice = $user->notifications()->sole();
        $this->assertSame('desk.follows', $notice->data['type']);
        $this->assertStringContainsString('اثر دنبال‌شده: ۲ نسخۀ تازه، ۱ ویرایش', $notice->data['body']);

        // a second run finds nothing more and sends nothing
        $this->artisan('desk:check-follows', ['--user' => $user->id])->assertSuccessful();
        $this->assertSame(1, $user->notifications()->count());
        $this->assertSame(2, $follows[Work::class]->fresh()->news['manuscripts']);

        $this->get(route('desk', ['tab' => 'follows']))->assertOk()->assertSee('کتابخانۀ دنبال‌شده')->assertSee('۲ نسخۀ تازه، ۱ ویرایش');
        // opening the record's page is seeing its news
        $this->get(route('works.show', $work))->assertOk();
        $this->assertNull($follows[Work::class]->fresh()->news);
        $this->postJson(route('desk.follows.seen', $follows[Library::class]))->assertOk();
        $this->assertNull($follows[Library::class]->fresh()->news);

        $this->actingAs($other)->deleteJson(route('desk.follows.destroy', $follows[Library::class]))->assertNotFound();
        $this->actingAs($user)->postJson(route('desk.follows.toggle'), ['type' => 'library', 'id' => $library->id])->assertJson(['on' => false]);
        $this->assertSame(2, Follow::where('user_id', $user->id)->count());
    }

    public function test_a_saved_search_keeps_its_new_results(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $params = ['q' => 'شرح لمعه', 'type' => 'manuscripts', 'library_id' => '999999999', 'page' => '3', 'per_page' => '', '_token' => 'x'];

        $id = $this->postJson(route('desk.searches.store'), ['params' => $params])->assertOk()->json('id');
        $search = SavedSearch::findOrFail($id);
        $this->assertSame(['library_id' => '999999999', 'q' => 'شرح لمعه', 'type' => 'manuscripts'], $search->params);
        $this->assertSame('«شرح لمعه» در نسخه‌ها (با ۱ فیلتر)', $search->title);
        $this->assertSame($id, $this->postJson(route('desk.searches.store'), ['params' => $params, 'title' => 'دیگر'])->json('id'));
        $this->assertStringContainsString('/search?library_id=999999999&q=', $search->url());

        $this->patchJson(route('desk.searches.update', $search), ['title' => 'لمعه در کتابخانه'])->assertOk();
        $this->assertSame('لمعه در کتابخانه', $search->fresh()->title);

        $search->addNew([5, 4]);
        $search->addNew([6, 5]);
        $search->save();
        $this->assertSame([6, 5, 4], $search->new_ids);
        $this->assertSame(4, $search->new_count);
        $this->get(route('desk', ['tab' => 'follows']))->assertOk()->assertSee('لمعه در کتابخانه')->assertSee('data-saved-search', false);
        $this->postJson(route('desk.searches.seen', $search))->assertOk();
        $this->assertSame(0, $search->fresh()->new_count);

        $this->actingAs($this->user())->deleteJson(route('desk.searches.destroy', $search))->assertNotFound();
        $this->actingAs($user)->deleteJson(route('desk.searches.destroy', $search))->assertOk();
        $this->assertNull(SavedSearch::find($id));
    }

    public function test_the_morning_check_runs_a_saved_search_again(): void
    {
        $user = $this->user();
        $work = $this->work('اثر جست‌وجوی ذخیره‌شده');
        $library = Library::create(['name' => 'کتابخانۀ جست‌وجو', 'city' => 'قم', 'slug' => 'fl-s-' . uniqid()]);
        $old = $this->manuscript($work, $library, 1);
        // by filters only, so the database answers and not the search engine
        $search = SavedSearch::create(['user_id' => $user->id, 'title' => 'نسخه‌های اثر', 'type' => 'manuscripts',
            'params' => ['type' => 'manuscripts', 'work_id' => (string) $work->id], 'checked_at' => now()]);
        $this->assertSame('نسخه‌ها، اثر جست‌وجوی ذخیره‌شده، کتابخانۀ جست‌وجو (با ۱ فیلتر دیگر)',
            SavedSearch::defaultTitle('manuscripts', ['work_id' => $work->id, 'library_id' => $library->id, 'century' => '11']));
        $this->travel(1)->days();
        $new = $this->manuscript($work, $library, 2);
        $this->travel(1)->hours();

        $this->artisan('desk:check-follows', ['--user' => $user->id])->assertSuccessful();
        $search->refresh();
        $this->assertSame([$new->id], $search->new_ids);
        $this->assertNotContains($old->id, $search->new_ids);
        $this->assertStringContainsString('نسخه‌های اثر: ۱ نتیجۀ تازه', $user->notifications()->sole()->data['body']);

        $this->actingAs($user)->get(route('desk', ['tab' => 'follows']))->assertSee('کتابخانۀ جست‌وجو');
    }

    public function test_a_merged_record_keeps_its_followers(): void
    {
        $user = $this->user();
        $from = $this->work('اثر ادغام‌شونده');
        $into = $this->work('اثر ماندنی');
        Follow::create(['user_id' => $user->id, 'followable_type' => Work::class, 'followable_id' => $from->id]);
        Follow::moveToTarget(Work::class, $from->id, $into->id);
        $this->assertSame($into->id, Follow::where('user_id', $user->id)->sole()->followable_id);
    }
}
