<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Models\Person;
use App\Models\PersonReview;
use App\Models\Script;
use App\Models\User;
use App\Models\Work;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.477: the works whose author is a name only (backlog item 179) and the early «شکسته» copies (item 54) go to
 * the panel's queues by reviews:queue-leftovers; the reviewer ties, makes, mends or keeps there.
 */
class LeftoverReviewQueuesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['scout.driver' => 'collection']);
    }

    private function admin(): User
    {
        return User::create(['name' => 'داور', 'email' => uniqid('lq-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
    }

    private function work(string $title, string $author): Work
    {
        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 99, 'page_start' => 1, 'author_name' => $author]);
    }

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid()]);
    }

    public function test_names_go_to_author_link_or_author_name_and_the_reviewer_ties_or_makes_a_person()
    {
        $one = $this->person('بزرگمهرزاده');
        $linked = $this->work('پندنامۀ آزمون', 'بزرگمهرزاده');
        $this->person('حسن‌زادۀ آزمون');
        $this->person('حسن‌زادۀ آزمون');
        $twoA = $this->work('رسالۀ یکم آزمون', 'حسن‌زادۀ آزمون');
        $twoB = $this->work('رسالۀ دوم آزمون', 'حسن‌زادۀ آزمون');
        $lone = $this->work('دیوان آزمون', 'ناشناختۀ بی‌همتا، قلندر');

        // a dry run writes nothing
        $this->artisan('reviews:queue-leftovers', ['--only' => 'authors'])->assertSuccessful();
        $this->assertSame(0, PersonReview::whereIn('type', ['author_link', 'author_name'])->count());

        $this->artisan('reviews:queue-leftovers', ['--only' => 'authors', '--apply' => true])->assertSuccessful();
        $link = PersonReview::where('type', 'author_link')->where('key', 'author_link:work:' . $linked->id)->sole();
        $this->assertSame([$one->id], $link->person_ids);
        $names = PersonReview::where('type', 'author_name')->get()->keyBy(fn ($r) => $r->suggestion['name']);
        $this->assertCount(2, $names['حسن‌زادۀ آزمون']->person_ids);
        $this->assertEqualsCanonicalizing([$twoA->id, $twoB->id], $names['حسن‌زادۀ آزمون']->suggestion['work_ids']);
        $this->assertSame([$lone->id], $names['ناشناختۀ بی‌همتا، قلندر']->suggestion['work_ids']);
        // a second run adds nothing
        $this->artisan('reviews:queue-leftovers', ['--only' => 'authors', '--apply' => true])->assertSuccessful();
        $this->assertSame(1, PersonReview::where('type', 'author_link')->where('key', 'author_link:work:' . $linked->id)->count());

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.author-names.index'))->assertOk()->assertSee('رسالۀ یکم آزمون')->assertSee('دیوان آزمون');
        $this->actingAs($admin)->get(route('admin.review-queues'))->assertOk()->assertSee('پدیدآور بی‌شخص')->assertSee('شکسته پیش از قرن ۱۱');

        // one work of the namesakes tied to one of them: the item stays open with the other
        $review = $names['حسن‌زادۀ آزمون'];
        $target = $review->person_ids[0];
        $this->actingAs($admin)->post(route('admin.author-names.link', $review), ['person_id' => $target, 'work_ids' => [$twoA->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($target, (int) $twoA->fresh()->author_id);
        $this->assertNull($twoB->fresh()->author_id);
        $this->assertSame('open', $review->fresh()->status);
        $this->assertTrue(AuditLog::where('auditable_type', Work::class)->where('auditable_id', $twoA->id)->where('action', 'verify')->exists());
        $this->actingAs($admin)->post(route('admin.author-names.status', $review), ['status' => 'kept'])->assertRedirect();
        $this->assertSame(['kept', [$twoB->id]], [$review->fresh()->status, $review->fresh()->decision['kept_work_ids']]);

        // a new person made from the name
        $made = $names['ناشناختۀ بی‌همتا، قلندر'];
        $this->actingAs($admin)->post(route('admin.author-names.create', $made), ['name' => 'ناشناختۀ بی‌همتا، قلندر', 'death_year_hijri' => 950, 'work_ids' => [$lone->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $person = Person::where('name', 'ناشناختۀ بی‌همتا، قلندر')->sole();
        $this->assertSame([$person->id, 950], [(int) $lone->fresh()->author_id, $person->death_year_hijri]);
        $this->assertSame('linked', $made->fresh()->status);
    }

    public function test_an_early_shekasteh_copy_is_queued_and_its_script_mended_and_undone_from_the_audit_log()
    {
        $work = $this->work('جنگ آزمون', 'کسی');
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'shelfmark' => '12',
            'script_names' => 'نسخ شکسته', 'copy_date_raw' => '710ق']);
        $shekasteh = Script::firstOrCreate(['name' => 'شکسته نستعلیق'], ['slug' => 'shekasteh-' . uniqid()]);
        $naskh = Script::firstOrCreate(['name' => 'نسخ'], ['slug' => 'naskh-' . uniqid()]);
        DB::table('manuscript_script')->insert([['manuscript_id' => $copy->id, 'script_id' => $naskh->id, 'is_primary' => true], ['manuscript_id' => $copy->id, 'script_id' => $shekasteh->id, 'is_primary' => false]]);
        $late = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 2, 'volume_number' => 1, 'page_start' => 1, 'shelfmark' => '13',
            'script_names' => 'شکسته نستعلیق', 'copy_date_raw' => '1250ق']);
        $list = tempnam(sys_get_temp_dir(), 'lq');
        file_put_contents($list, "| [{$copy->id}](https://fahares.net/manuscripts/{$copy->id}) |\n| [{$late->id}](https://fahares.net/manuscripts/{$late->id}) |\n");

        $this->artisan('reviews:queue-leftovers', ['--only' => 'shekasteh', '--list' => $list, '--apply' => true])->assertSuccessful();
        $review = ManuscriptReview::where('type', 'early_shekasteh')->sole();
        $this->assertSame([$copy->id, 'نسخ شکسته', 710], [$review->manuscript_id, $review->suggestion['script_names'], $review->suggestion['year']]);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.copy-reviews.index'))->assertOk()->assertSee('نسخ شکسته')->assertSee('نسخ و شکسته تعلیق');
        $this->actingAs($admin)->post(route('admin.copy-reviews.fix', $review), ['script_names' => 'نسخ و تعلیق', 'copy_date_raw' => '710ق'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('نسخ و تعلیق', $copy->fresh()->script_names);
        $names = fn () => DB::table('manuscript_script')->join('scripts', 'scripts.id', '=', 'script_id')->where('manuscript_id', $copy->id)->orderByDesc('is_primary')->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['نسخ', 'تعلیق'], $names());
        $this->assertSame('fixed', $review->fresh()->status);

        // the audit log puts the wording and the links back
        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $copy->id)->where('action', 'verify')->sole();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertSame('نسخ شکسته', $copy->fresh()->script_names);
        $this->assertEqualsCanonicalizing(['نسخ', 'شکسته نستعلیق'], $names());

        // a copy kept as it is
        $review->refresh()->update(['status' => 'open']);
        $this->actingAs($admin)->post(route('admin.copy-reviews.status', $review), ['status' => 'kept'])->assertRedirect();
        $this->assertSame('kept', $review->fresh()->status);
    }
}
