<?php

namespace Tests\Feature;

use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\Statement;
use App\Models\User;
use App\Models\Work;
use App\Statements\Gateway;
use App\Statements\Rebuild;
use App\Statements\Registry;
use App\Statements\ReviewList;
use App\Statements\ShadowLog;
use App\Statements\Value;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.853 (backlog item 206): the panel's «بازبینی کاتبان» lists the copies whose statements of the scribe need
 * a reviewer, a decision there is a judgement in the statements and leaves the record's columns as they are, and a
 * closed item stays closed when the sweep finds it again.
 */
class StatementReviewPageTest extends TestCase
{
    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Registry::sync();
        $this->gateway = new Gateway();
    }

    private function reviewer(): User
    {
        return User::firstOrCreate(['email' => 'sr-admin@fahares.net'], ['name' => 'داور', 'password' => 'password123', 'role' => 'admin'])->forceFill(['role' => 'admin']);
    }

    private function copy(array $columns = []): Manuscript
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'sr-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر بازبینی ' . uniqid(), 'clean_title' => 'اثر بازبینی', 'slug' => 'sr-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id] + $columns);
    }

    private function entry(Manuscript $copy): SourceEntry
    {
        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'origin' => SourceEntry::ORIGIN_MANUAL,
            'role' => SourceEntry::ROLE_ENTRY]);
    }

    /** A copy one source of which names a person as the scribe, and another a name that is not his. */
    private function disputed(): array
    {
        $copy = $this->copy(['scribe_name' => 'حسن بن محمد کاظم']);
        $person = Entity::for(Person::create(['name' => 'حسن بن محمد کاظم', 'normalized_name' => 'حسن بن محمد کاظم', 'slug' => 'sr-' . uniqid()]));
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'record', Value::name('حسن بن محمد کاظم', $person->id), entry: $this->entry($copy));
        $other = $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'rule', Value::name('حسین بن محمد کاظم'), entry: $this->entry($copy));
        (new Rebuild())->of(Entity::for($copy));

        return [$copy, $other->fresh()];
    }

    public function test_the_sweep_lists_what_the_checks_find_and_the_page_shows_every_saying(): void
    {
        [$copy] = $this->disputed();

        $tally = (new ReviewList())->sweep();
        $this->assertSame(1, $tally['new']);
        $item = DB::table(ReviewList::TABLE)->sole();
        $this->assertSame(['bare_name_beside_person', Entity::for($copy)->id], [$item->reason, $item->entity_id]);
        $this->assertStringContainsString('حسین بن محمد کاظم', $item->why);
        // a second sweep finds the same and adds nothing
        $this->assertSame(['found' => 1, 'new' => 0, 'gone' => 0], (new ReviewList())->sweep());

        $this->actingAs($this->reviewer())->get(route('admin.statement-review.index'))->assertOk()
            ->assertSee('نامی کنار شخص')->assertSee('حسین بن محمد کاظم')->assertSee('خوانده از فهرست')->assertSee('فقط در مدل گزاره‌ها');
        $this->actingAs(User::factory()->create())->get(route('admin.statement-review.index'))->assertForbidden();
    }

    public function test_a_copy_whose_others_flag_differs_is_listed_and_stays_listed(): void
    {
        $copy = $this->copy(['scribe_name' => 'زید بن علی', 'has_other_scribes' => true]);
        $this->gateway->attest('scribe', Attestation::KIND_SOURCE, 'record', Value::name('زید بن علی'), entry: $this->entry($copy), more: ['raw_text' => 'زید بن علی']);
        (new Rebuild())->of(Entity::for($copy));
        (new ShadowLog())->compare([Entity::for($copy)]);

        $this->assertSame(1, (new ReviewList())->sweep()['new']);
        $this->assertSame(['found' => 1, 'new' => 0, 'gone' => 0], (new ReviewList())->sweep());
        $this->assertSame(ReviewList::OTHERS_FLAG, DB::table(ReviewList::TABLE)->sole()->reason);
    }

    public function test_a_decision_on_the_page_is_a_judgement_and_leaves_the_columns_and_the_shadow_count(): void
    {
        [$copy, $other] = $this->disputed();
        (new ReviewList())->sweep();
        $item = DB::table(ReviewList::TABLE)->sole();

        $this->actingAs($this->reviewer())->post(route('admin.statement-review.judge', $item->id),
            ['statement' => $other->statement_id, 'verdict' => Judgement::ACCEPT, 'reason' => 'فهرست کتابخانه درست است'])->assertSessionHas('success');

        $judgement = Judgement::query()->sole();
        $this->assertSame(['panel', Judgement::ACCEPT, 'فهرست کتابخانه درست است'], [$judgement->via, $judgement->verdict, $judgement->reason]);
        $this->assertSame(Statement::STATUS_ACCEPTED, Statement::query()->find($other->statement_id)->status);
        $this->assertSame('حسن بن محمد کاظم', $copy->fresh()->scribe_name);
        $this->assertNotNull(DB::table(ReviewList::TABLE)->where('id', $item->id)->value('closed_at'));

        // the columns now differ from the statements by that decision: it is not counted against the shadow period
        (new ShadowLog())->compare([Entity::for($copy)]);
        $this->assertSame([0, 1], [ShadowLog::unexplained()->count(), ShadowLog::byReviewer()->count()]);

        // a statement of another copy is refused
        [, $elsewhere] = $this->disputed();
        $this->actingAs($this->reviewer())->post(route('admin.statement-review.judge', $item->id),
            ['statement' => $elsewhere->statement_id, 'verdict' => Judgement::REJECT])->assertNotFound();
    }

    public function test_an_item_closed_without_a_decision_stays_closed_and_one_no_longer_found_goes(): void
    {
        [$copy, $other] = $this->disputed();
        (new ReviewList())->sweep();
        $item = DB::table(ReviewList::TABLE)->sole();

        $this->actingAs($this->reviewer())->post(route('admin.statement-review.close', $item->id), ['note' => 'دو کاتب‌اند'])->assertSessionHas('success');
        (new ReviewList())->sweep();
        $row = DB::table(ReviewList::TABLE)->sole();
        $this->assertSame(['دو کاتب‌اند', null], [$row->close_note, $row->gone_at]);
        $this->assertSame(0, ReviewList::open()->count());
        $this->actingAs($this->reviewer())->get(route('admin.statement-review.index', ['view' => 'closed']))->assertOk()->assertSee('دو کاتب‌اند');

        $this->actingAs($this->reviewer())->post(route('admin.statement-review.reopen', $item->id))->assertSessionHas('success');
        $this->assertSame(1, ReviewList::open()->count());

        // the catalogue's reading is taken back: nothing is left to decide
        $this->gateway->retract($other);
        (new Rebuild())->of(Entity::for($copy));
        $this->assertSame(1, (new ReviewList())->sweep()['gone']);
        $this->assertSame(0, ReviewList::open()->count());
    }
}
