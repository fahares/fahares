<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Person;
use App\Models\PersonReview;
use App\Models\User;
use App\Models\Work;
use App\Models\WorkPerson;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Step 14.492 (backlog item 35): the dedicatees and commissioners left as a name only go to the panel's
 * «تقدیم‌شده بی‌شخص» by reviews:queue-dedications; the reviewer ties, makes or keeps there, undoable in the audit log.
 */
class DedicationNameQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['scout.driver' => 'collection']);
    }

    private function admin(): User
    {
        return User::create(['name' => 'داور', 'email' => uniqid('dq-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
    }

    private function work(string $title, string $dedication): Work
    {
        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 99, 'page_start' => 1, 'dedication' => $dedication]);
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid()]);
    }

    private function nameRow(Work $work, string $name, string $role = 'dedicatee'): WorkPerson
    {
        return WorkPerson::create(['work_id' => $work->id, 'name' => $name, 'role' => $role, 'position' => 0]);
    }

    public function test_names_are_queued_once_and_the_reviewer_ties_makes_keeps_and_undoes()
    {
        $prince = $this->person('شاهزادۀ آزمون میرزا');
        $a = $this->work('رسالۀ یکم آزمون', 'شاهزادۀ آزمون میرزا');
        $b = $this->work('رسالۀ دوم آزمون', 'به درخواست شاهزادۀ  آزمون میرزا');
        $rowA = $this->nameRow($a, 'شاهزادۀ آزمون میرزا');
        $rowB = $this->nameRow($b, 'شاهزادۀ  آزمون میرزا', 'commissioner');
        $lone = $this->work('دیوان آزمون', 'وزیر بی‌همتای آزمون');
        $rowLone = $this->nameRow($lone, 'وزیر بی‌همتای آزمون');
        // a row a reviewer added is not the queue's
        $suggestion = \App\Models\FieldSuggestion::create(['suggestable_type' => Work::class, 'suggestable_id' => $lone->id, 'kind' => 'general', 'suggested_value' => 'نام داور', 'status' => 'approved']);
        $theirs = WorkPerson::create(['work_id' => $lone->id, 'name' => 'نام داور', 'role' => 'dedicatee', 'position' => 1, 'suggestion_id' => $suggestion->id]);

        $this->artisan('reviews:queue-dedications')->assertSuccessful();
        $this->assertSame(0, PersonReview::where('type', 'dedication_name')->count());
        $this->artisan('reviews:queue-dedications', ['--apply' => true])->assertSuccessful();
        $items = PersonReview::where('type', 'dedication_name')->get()->keyBy(fn ($r) => $r->suggestion['name']);
        $this->assertCount(2, $items);
        $item = $items['شاهزادۀ آزمون میرزا'];
        $this->assertSame([$prince->id], $item->person_ids);
        $this->assertSame('namesake', $item->tier);
        $this->assertEqualsCanonicalizing([$rowA->id, $rowB->id], $item->suggestion['row_ids']);
        $this->assertSame([], $items['وزیر بی‌همتای آزمون']->person_ids);
        $this->assertNotContains($theirs->id, $items['وزیر بی‌همتای آزمون']->suggestion['row_ids']);
        // a second run adds nothing
        $this->artisan('reviews:queue-dedications', ['--apply' => true])->assertSuccessful();
        $this->assertSame(2, PersonReview::where('type', 'dedication_name')->count());

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.dedication-names.index'))->assertOk()
            ->assertSee('رسالۀ یکم آزمون')->assertSee('به سفارش یا درخواست')->assertSee('دیوان آزمون');
        $this->actingAs($admin)->get(route('admin.review-queues'))->assertOk()->assertSee('تقدیم‌شده بی‌شخص');

        // one row tied: the item stays open with the other
        $this->actingAs($admin)->post(route('admin.dedication-names.link', $item), ['person_id' => $prince->id, 'row_ids' => [$rowA->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([$prince->id, null], [(int) $rowA->fresh()->person_id, $rowA->fresh()->name]);
        $this->assertNull($rowB->fresh()->person_id);
        $this->assertSame('open', $item->fresh()->status);
        $this->actingAs($admin)->get(route('people.show', $prince))->assertOk()->assertSee('رسالۀ یکم آزمون');

        // undone from the audit log: the name comes back
        $log = AuditLog::where('auditable_type', WorkPerson::class)->where('auditable_id', $rowA->id)->sole();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertSame([null, 'شاهزادۀ آزمون میرزا'], [$rowA->fresh()->person_id, $rowA->fresh()->name]);

        // both tied; a work that names the person in that role already loses the name row instead
        WorkPerson::create(['work_id' => $b->id, 'person_id' => $prince->id, 'role' => 'commissioner', 'position' => 1]);
        $this->actingAs($admin)->post(route('admin.dedication-names.link', $item), ['person_id' => $prince->id, 'row_ids' => [$rowA->id, $rowB->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(WorkPerson::find($rowB->id));
        $this->assertSame(1, WorkPerson::where('work_id', $b->id)->where('role', 'commissioner')->count());
        $this->assertSame('linked', $item->fresh()->status);
        $log = AuditLog::where('auditable_type', Work::class)->where('auditable_id', $b->id)->where('action', 'verify')->sole();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertSame('شاهزادۀ  آزمون میرزا', WorkPerson::find($rowB->id)?->name);

        // a new person made from the name
        $made = $items['وزیر بی‌همتای آزمون'];
        $this->actingAs($admin)->post(route('admin.dedication-names.create', $made), ['name' => 'وزیر بی‌همتای آزمون', 'death_year_hijri' => 1250, 'row_ids' => [$rowLone->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $person = Person::where('name', 'وزیر بی‌همتای آزمون')->sole();
        $this->assertSame([$person->id, 1250], [(int) $rowLone->fresh()->person_id, $person->death_year_hijri]);
        $this->assertSame('linked', $made->fresh()->status);
        $this->assertSame('نام داور', $theirs->fresh()->name);
    }

    public function test_a_name_kept_as_it_is()
    {
        $work = $this->work('جنگ آزمون', 'سیستان');
        $row = $this->nameRow($work, 'سیستان');
        $this->artisan('reviews:queue-dedications', ['--apply' => true])->assertSuccessful();
        $item = PersonReview::where('type', 'dedication_name')->sole();

        $this->actingAs($this->admin())->post(route('admin.dedication-names.status', $item), ['status' => 'kept'])->assertRedirect();
        $this->assertSame(['kept', [$row->id]], [$item->fresh()->status, $item->fresh()->decision['kept_row_ids']]);
        $this->assertSame('سیستان', $row->fresh()->name);
        // a kept name does not come back
        $this->artisan('reviews:queue-dedications', ['--apply' => true])->assertSuccessful();
        $this->assertSame('kept', $item->fresh()->status);
    }
}
