<?php

namespace Tests\Feature;

use App\Models\FieldSuggestion;
use App\Models\Person;
use App\Models\User;
use App\Support\DeskUsage;
use App\Support\PageViews;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** What members do on their desk, and the panel's report of it (step 14.876). */
class DeskUsageTest extends TestCase
{
    use DatabaseTransactions;

    private const BROWSER = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/131.0'];

    private function user(string $role = 'user'): User
    {
        $user = User::create(['name' => 'کاربر میز آمار', 'email' => 'desk-use-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => $role]);
        $user->markEmailAsVerified();

        return $user;
    }

    /** @return array<string, int> event => times */
    private function events(User $user): array
    {
        return DB::table('desk_events_daily')->where('user_id', $user->id)->orderBy('event')->pluck('n', 'event')->map(fn ($n) => (int) $n)->all();
    }

    public function test_the_desks_actions_are_counted_by_kind_without_the_record(): void
    {
        $user = $this->user();
        $person = Person::create(['name' => 'شخص آزمایشی میز آمار', 'normalized_name' => 'شخص ازمایشی میز امار', 'slug' => 'du-' . uniqid()]);
        $this->actingAs($user)->withHeaders(self::BROWSER);

        $mark = $this->postJson(route('desk.bookmarks.store'), ['type' => 'person', 'id' => $person->id])->assertOk()->json('id');
        $this->patchJson(route('desk.bookmarks.update', $mark), ['status' => 'seen'])->assertOk();
        $this->postJson(route('desk.follows.toggle'), ['type' => 'person', 'id' => $person->id])->assertOk();
        $this->postJson(route('desk.follows.toggle'), ['type' => 'person', 'id' => $person->id])->assertOk();
        $this->postJson(route('desk.notes.store'), ['body' => 'یادداشت آزاد'])->assertOk();
        $this->postJson(route('desk.notes.store'), ['body' => 'یادداشت دیگر'])->assertOk();
        $this->postJson(route('desk.notes.store'), ['body' => 'یادداشت پیوندی', 'link' => ['type' => 'person', 'id' => $person->id]])->assertOk();

        $this->assertSame(['bookmark.add' => 1, 'bookmark.edit' => 1, 'follow.add' => 1, 'follow.remove' => 1, 'note.free' => 2, 'note.record' => 1], $this->events($user));
        $this->assertEqualsCanonicalizing(['user_id', 'day', 'event', 'n'], array_keys((array) DB::table('desk_events_daily')->first()));
    }

    public function test_tabs_empty_ones_searches_and_failures_are_told_apart(): void
    {
        $user = $this->user();
        $this->actingAs($user)->withHeaders(self::BROWSER);

        $this->get(route('desk'))->assertOk()->assertSee('data-desk-question', false);
        $this->get(route('desk', ['tab' => 'reading']))->assertOk();
        $this->postJson(route('desk.notes.store'), ['body' => 'متنی دربارۀ لمعه'])->assertOk();
        $this->get(route('desk', ['tab' => 'notes']))->assertOk();
        $this->get(route('desk', ['tab' => 'notes', 'q' => 'چیزی که نیست']))->assertOk();
        $this->postJson(route('desk.notes.store'), ['body' => ''])->assertUnprocessable();
        // a missing item says nothing of the tool
        $this->deleteJson(route('desk.notes.destroy', 999999999))->assertNotFound();

        $this->assertSame(['empty.notes' => 1, 'empty.reading' => 1, 'fail.note' => 1, 'find' => 1, 'find.none' => 1, 'note.free' => 1,
            'tab.notes' => 2, 'tab.reading' => 1], $this->events($user));
    }

    public function test_the_page_sends_only_the_known_events_and_a_bot_none(): void
    {
        $user = $this->user();
        $this->postJson(route('desk.event'), ['event' => 'open.note'])->assertUnauthorized();
        $this->actingAs($user)->withHeaders(self::BROWSER);
        $this->postJson(route('desk.event'), ['event' => 'open.note'])->assertNoContent();
        $this->postJson(route('desk.event'), ['event' => 'open.note'])->assertNoContent();
        $this->postJson(route('desk.event'), ['event' => 'leave.note'])->assertNoContent();
        $this->postJson(route('desk.event'), ['event' => 'note.free'])->assertUnprocessable();
        $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->postJson(route('desk.event'), ['event' => 'open.note'])->assertNoContent();

        $this->assertSame(['leave.note' => 1, 'open.note' => 2], $this->events($user));
    }

    public function test_every_event_of_a_tool_has_a_label(): void
    {
        foreach (DeskUsage::TOOLS as $tool) {
            foreach ($tool['use'] as $event) {
                $this->assertArrayHasKey($event, DeskUsage::EVENTS);
            }
            $this->assertArrayHasKey(substr($tool['tab'], 4), DeskUsage::TABS);
        }
    }

    public function test_the_report_counts_members_leaves_the_staff_out_and_names_nobody(): void
    {
        [$admin, $one, $two] = [$this->user('admin'), $this->user(), $this->user('researcher')];
        DB::table('desk_events_daily')->delete();
        $today = PageViews::today();
        $before = now(PageViews::TIMEZONE)->subDays(3)->toDateString();
        $row = fn (User $u, string $day, string $event, int $n = 1) => DB::table('desk_events_daily')->insert(['user_id' => $u->id, 'day' => $day, 'event' => $event, 'n' => $n]);
        $row($one, $before, 'note.free', 3);
        $row($one, $today, 'note.record');
        $row($one, $today, 'open.note', 4);
        $row($two, $today, 'open.note');
        $row($two, $today, 'leave.note', 2);
        $row($two, $today, 'tab.reading');
        $row($two, $today, 'empty.reading');
        $row($admin, $today, 'note.free', 50);
        $row($one, now(PageViews::TIMEZONE)->subDays(60)->toDateString(), 'note.free', 7);
        $this->actingAs($two)->withHeaders(self::BROWSER)->postJson(route('feedback.store'),
            ['category' => 'idea', 'section' => DeskUsage::FEEDBACK_SECTION, 'message' => 'برچسب رنگی می‌خواهم', 'page_url' => '/fa/my/desk'])->assertOk();
        $this->assertSame(DeskUsage::FEEDBACK_SECTION, FieldSuggestion::where('user_id', $two->id)->sole()->payload['section']);

        $this->actingAs($admin)->get(route('admin.desk-stats.index'))->assertOk()
            ->assertSee('یادداشتی که نوشته شد و ذخیره‌نشده بسته شد')->assertSee('برچسب رنگی می‌خواهم')->assertDontSee($one->email)
            ->assertViewHas('tools', fn ($t) => $t['note']['used'] === ['members' => 1, 'times' => 4] && $t['note']['again'] === 1
                && $t['note']['opened'] === ['members' => 2, 'times' => 5] && $t['reading']['seen']['members'] === 1)
            ->assertViewHas('left', ['members' => 1, 'times' => 2]);
        $this->get(route('admin.desk-stats.index', ['staff' => 1, 'days' => 90]))->assertOk()
            ->assertViewHas('tools', fn ($t) => $t['note']['used'] === ['members' => 2, 'times' => 61]);
        $this->actingAs($one)->get(route('admin.desk-stats.index'))->assertForbidden();
    }

    public function test_old_rows_are_dropped(): void
    {
        $user = $this->user();
        DB::table('desk_events_daily')->insert([
            ['user_id' => $user->id, 'day' => now()->subDays(400)->toDateString(), 'event' => 'note.free', 'n' => 1],
            ['user_id' => $user->id, 'day' => now()->subDays(100)->toDateString(), 'event' => 'note.free', 'n' => 1],
        ]);
        DeskUsage::prune();
        $this->assertSame(1, DB::table('desk_events_daily')->where('user_id', $user->id)->count());
    }
}
