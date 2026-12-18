<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\PersonReview;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use App\Review\CatalogMatchQueue;
use App\Review\CollectiveReview;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * «تصحیح جمعی» (backlog item 80): researchers answer the panel's review queues; an answer is a pending suggestion that
 * changes nothing until a reviewer decides, and the decision settles every opinion on the item.
 */
class CollectiveReviewTest extends TestCase
{
    protected SourceVolume $edition;

    protected Work $work;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Artisan::call('sources:backfill', ['--only' => ['registry']]);
        $library = Library::create(['name' => 'مسجد اعظم', 'city' => 'قم', 'slug' => 'masjid-azam-' . uniqid()]);
        $this->work = Work::create(['primary_title' => 'آتشکده آذر', 'clean_title' => 'آتشکده آذر', 'slug' => 'work-cr-' . uniqid(), 'volume_number' => 1, 'page_start' => 10]);
        $source = Source::create(['code' => 'cr-edition-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرست نسخه‌های خطی کتابخانه مسجد اعظم قم', 'library_id' => $library->id]);
        $this->edition = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 2, 'facsimile_code' => 'masjid-azam-ostadi', 'edition_label' => '۱۳۸۸']);
    }

    protected function match(string $shelfmark = '4039', int $confidence = 90): SourceEntry
    {
        $ms = Manuscript::create(['work_id' => $this->work->id, 'shelfmark' => $shelfmark, 'volume_number' => 15, 'page_start' => 121, 'raw_text' => "شماره نسخه: {$shelfmark}"]);

        return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $ms->id, 'source_id' => $this->edition->source_id,
            'source_volume_id' => $this->edition->id, 'volume_number' => 2, 'page_start' => 5, 'origin' => SourceEntry::ORIGIN_MATCH, 'confidence' => $confidence]);
    }

    protected function user(string $name, bool $scholar = false): User
    {
        $user = User::create(['name' => $name, 'email' => uniqid('cr-') . '@example.test', 'password' => 'password123', 'role' => 'user', 'is_verified_scholar' => $scholar]);
        // Verified, so the name asked for is published at once (HeldCredit)
        $user->markEmailAsVerified();

        return $user;
    }

    protected function admin(): User
    {
        return User::firstOrCreate(['email' => 'cr-admin@fahares.net'], ['name' => 'داور', 'password' => 'password123', 'role' => 'admin'])->forceFill(['role' => 'admin']);
    }

    protected function answer(User $user, SourceEntry $entry, string $answer, array $extra = [])
    {
        return $this->actingAs($user)->post(route('contribute.answer', ['catalog', $entry->id]), ['answer' => $answer] + $extra);
    }

    public function test_the_page_is_renamed_and_offers_the_section()
    {
        $this->match();
        $this->get(route('contributions.index'))->assertOk()
            ->assertSee('اصلاحات و تعلیقات')->assertDontSee('اصلاحات پژوهشگران')
            ->assertSee('id="review"', false)->assertSee(config('contributions.review_title'))
            ->assertSee(route('contribute.next', 'catalog'));
        $this->get('/fa/contribute')->assertRedirect(route('contributions.index') . '#review');
        $this->assertStringNotContainsString('تصحیح', route('contribute.next', 'catalog'));
    }

    public function test_a_guest_sees_the_card_but_cannot_answer()
    {
        $entry = $this->match();
        $this->get(route('contribute.next', 'catalog'))->assertRedirect(route('contribute.show', ['catalog', $entry->id]));
        $this->get(route('contribute.show', ['catalog', $entry->id]))->assertOk()
            ->assertSee('آیا این نسخه همان است')->assertSee('ورود و پاسخ')
            ->assertDontSee('ai_match')->assertDontSee('shelfmark_title');

        $this->post(route('contribute.answer', ['catalog', $entry->id]), ['answer' => 'yes'])->assertRedirect(route('login'));
        $this->assertSame(0, FieldSuggestion::count());
    }

    public function test_the_card_shows_the_opening_and_closing_words_and_credits_by_default()
    {
        $entry = $this->match();
        $entry->citable->update(['incipit_text' => 'بسم الله آغاز تذکره', 'explicit_text' => 'تمام شد انجام تذکره', 'script_names' => 'نستعلیق']);
        $user = $this->user('پژوهشگر');
        $this->actingAs($user)->get(route('contribute.show', ['catalog', $entry->id]))->assertOk()
            ->assertSee('بسم الله آغاز تذکره')->assertSee('تمام شد انجام تذکره')->assertSee('نستعلیق')
            ->assertSee('name="credit" value="1" checked', false);

        // Unticked once, the box stays unticked for the session's next cards
        $this->answer($user, $entry, 'yes', ['credit' => 0]);
        $this->assertNull(FieldSuggestion::sole()->credit_name);
        $other = $this->match('200');
        $this->actingAs($user)->get(route('contribute.show', ['catalog', $other->id]))->assertDontSee('name="credit" value="1" checked', false);
    }

    public function test_an_answer_is_a_pending_suggestion_that_changes_nothing()
    {
        $entry = $this->match();
        $logs = AuditLog::count();
        $user = $this->user('پژوهشگر');

        $this->answer($user, $entry, 'no', ['note' => 'شماره در برگه نیست', 'credit' => 1])->assertRedirect(route('contribute.next', 'catalog'));

        $s = FieldSuggestion::sole();
        $this->assertSame(['field', 'source_entry_' . $entry->id, 'catalog', $entry->id, 'no', 'نیست', 'ج ۲، ص ۵', 'pending', 'شماره در برگه نیست', 'پژوهشگر'],
            [$s->kind, $s->field_name, $s->review_queue, (int) $s->review_item_id, $s->review_answer, $s->suggested_value, $s->current_value, $s->status, $s->rationale_citation, $s->credit_name]);
        $entry->refresh();
        $this->assertSame([SourceEntry::STATUS_UNVERIFIED, SourceEntry::ORIGIN_MATCH, 5], [$entry->status, $entry->origin, $entry->page_start]);
        $this->assertSame($logs, AuditLog::count(), 'an answer writes no audit log: nothing was changed');

        // One opinion per user and item: a new answer replaces it
        $this->answer($user, $entry, 'page', ['page' => '۴۵']);
        $s = FieldSuggestion::sole();
        $this->assertSame(['page:ج ۲، ص ۴۵', 'ج ۲، ص ۴۵'], [$s->review_answer, $s->suggested_value]);
        $this->assertSame(5, $entry->fresh()->page_start);

        $this->answer($user, $entry, 'page', ['page' => 'ص ۵'])->assertSessionHasErrors('page');
        $this->answer($user, $entry, 'maybe')->assertSessionHasErrors('answer');
    }

    public function test_the_queue_skips_what_the_user_answered_and_what_has_enough_opinions()
    {
        $first = $this->match('100', 90);
        $second = $this->match('200', 80);
        $alice = $this->user('آلیس');
        $this->answer($alice, $first, 'yes');
        $this->get(route('contribute.next', 'catalog'))->assertRedirect(route('contribute.show', ['catalog', $second->id]));

        // A verified scholar (2) and another researcher (1) agree: the item has enough and leaves the public queue
        $bob = $this->user('باب');
        $this->actingAs($bob)->get(route('contribute.next', 'catalog'))->assertRedirect(route('contribute.show', ['catalog', $first->id]));
        $this->answer($this->user('استاد', scholar: true), $first, 'yes');
        $this->assertSame(1, CollectiveReview::waiting(app(CatalogMatchQueue::class))->count());
        $this->actingAs($bob)->get(route('contribute.next', 'catalog'))->assertRedirect(route('contribute.show', ['catalog', $second->id]));

        // A skipped item does not come back in the session
        $this->actingAs($bob)->post(route('contribute.skip', ['catalog', $second->id]))->assertRedirect(route('contribute.next', 'catalog'));
        $this->actingAs($bob)->get(route('contribute.next', 'catalog'))->assertOk()->assertSee('موردی برای شما نمانده');
    }

    public function test_agreeing_opinions_lead_the_desk_and_stand_side_by_side()
    {
        $lone = $this->match('100');
        $agreed = $this->match('200');
        $this->answer($this->user('یک'), $agreed, 'yes');
        $this->answer($this->user('دو', scholar: true), $agreed, 'yes');
        $this->answer($this->user('سه'), $agreed, 'no');
        $this->answer($this->user('چهار'), $lone, 'no');

        $admin = $this->admin();
        $admin->save();
        $ids = $this->actingAs($admin)->get(route('admin.suggestions.index', ['kind' => 'collective']))->assertOk()->viewData('suggestions')->pluck('review_item_id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([$agreed->id, $agreed->id, $agreed->id, $lone->id], $ids, 'weight 3 for «yes» puts that item first');

        $opinion = FieldSuggestion::where('review_item_id', $agreed->id)->where('review_answer', 'no')->sole();
        $this->actingAs($admin)->get(route('admin.suggestions.show', $opinion))->assertOk()
            ->assertSee('نظرهای پژوهشگران دربارۀ همین مورد')->assertSee('همین نسخه است')->assertSee('وزن ۳', false)->assertSee('پژوهشگر تأییدشده');
    }

    public function test_a_reviewer_decision_in_the_queue_settles_the_opinions()
    {
        $entry = $this->match();
        $yes = $this->user('موافق');
        $no = $this->user('مخالف');
        $this->answer($yes, $entry, 'yes', ['credit' => 1]);
        $this->answer($no, $entry, 'no');

        $admin = $this->admin();
        $admin->save();
        $this->actingAs($admin)->post(route('admin.catalog-references.verify', $entry))->assertSessionHas('success');

        $this->assertSame('approved', FieldSuggestion::where('user_id', $yes->id)->sole()->status);
        $this->assertSame('rejected', FieldSuggestion::where('user_id', $no->id)->sole()->status);
        $this->assertSame(SourceEntry::ORIGIN_MATCH, $entry->fresh()->origin);
        $this->get(route('contributions.index'))->assertSee('موافق')->assertSee('همین نسخه است');
        $this->get(route('contribute.show', ['catalog', $entry->id]))->assertSee('داوری این مورد پایان یافته');
    }

    public function test_votes_wait_in_the_queue_not_on_the_desk()
    {
        $voted = $this->match('100', 20);
        $quiet = $this->match('200', 10);
        $this->answer($this->user('یک'), $voted, 'yes');
        $this->answer($this->user('دو'), $voted, 'no');
        $this->answer($this->user('چهار'), $voted, 'yes');
        $this->answer($this->user('سه'), $quiet, 'page', ['page' => '۴۵']);
        $plain = FieldSuggestion::create(['suggestable_type' => Manuscript::class, 'suggestable_id' => $quiet->citable_id, 'kind' => 'general',
            'suggested_value' => 'پیشنهاد معمولی', 'status' => 'pending', 'guest_name' => 'مهمان']);
        $yes = FieldSuggestion::where('review_answer', 'yes')->orderBy('id')->first();
        $page = FieldSuggestion::where('review_answer', 'like', 'page:%')->sole();

        $admin = $this->admin();
        $admin->save();
        // The desk keeps ordinary suggestions and the answers that move a page; the votes are named in one line
        $desk = $this->actingAs($admin)->get(route('admin.suggestions.index'))->assertOk()
            ->assertSee('data-collective-votes', false)->assertSee(route('admin.catalog-references.index', ['opinions' => 'any']), false);
        $this->assertEqualsCanonicalizing([$plain->id, $page->id], $desk->viewData('suggestions')->modelKeys());
        $this->assertSame(['catalog' => 1], $desk->viewData('votes'));
        $this->assertSame(2, FieldSuggestion::inQueue()->count());

        // A vote is said as one and decided in its queue
        $this->actingAs($admin)->get(route('admin.suggestions.show', $yes))->assertOk()
            ->assertSee('تأیید می‌کند که این نسخه همان است')->assertDontSee('پیشنهاد می‌کند')
            ->assertSee('در صف بررسی آن تصمیم بگیرید');
        $this->actingAs($admin)->post(route('admin.suggestions.approve', $yes), ['applied_value' => $yes->suggested_value, 'outcome' => 'adopt'])
            ->assertSessionHasErrors('applied_value');
        $this->assertSame('pending', $yes->fresh()->status);

        // The queue puts the voted match first and shows its votes; the vote's link opens that match alone
        $queue = $this->actingAs($admin)->get(route('admin.catalog-references.index'))->assertOk()
            ->assertSee('data-collective-opinions', false)->assertSee('data-collective-summary', false)->assertSee('بررسی جابه‌جایی');
        $this->assertSame([$voted->id, $quiet->id], $queue->viewData('references')->modelKeys(), 'the heavier votes come first, before a lower confidence');
        $this->assertSame(2, $queue->viewData('voted'));
        $this->assertSame([$voted->id], $this->actingAs($admin)->get(app(CatalogMatchQueue::class)->reviewUrl($voted->id))->viewData('references')->modelKeys());
        $this->assertSame([$voted->id, $quiet->id], $this->actingAs($admin)->get(route('admin.catalog-references.index', ['opinions' => 'any']))->viewData('references')->modelKeys());
    }

    public function test_approving_another_page_on_the_desk_moves_the_match_and_settles_the_rest()
    {
        $entry = $this->match();
        $this->answer($this->user('یک'), $entry, 'page', ['page' => '۴۵']);
        $this->answer($this->user('دو'), $entry, 'yes');
        $page = FieldSuggestion::where('review_answer', 'like', 'page:%')->sole();

        $admin = $this->admin();
        $admin->save();
        $this->actingAs($admin)->post(route('admin.suggestions.approve', $page), ['applied_value' => $page->suggested_value, 'outcome' => 'adopt'])->assertSessionHasNoErrors();

        $this->assertSame(45, $entry->fresh()->page_start);
        $this->assertSame(['approved', 'rejected'], FieldSuggestion::orderBy('id')->pluck('status')->all());
    }

    public function test_matches_the_researchers_agree_on_are_verified_together()
    {
        $agreed = $this->match('100');
        $disputed = $this->match('200');
        $thin = $this->match('300');
        foreach (['یک', 'دو', 'سه'] as $name) {
            $this->answer($this->user($name), $agreed, 'yes');
        }
        $this->answer($this->user('استاد', scholar: true), $disputed, 'yes');
        $this->answer($this->user('چهار'), $disputed, 'yes');
        $this->answer($this->user('پنج'), $disputed, 'no');
        $this->answer($this->user('شش'), $thin, 'yes');

        $admin = $this->admin();
        $admin->save();
        $page = $this->actingAs($admin)->get(route('admin.catalog-references.index', ['opinions' => 'consensus']))->assertOk()->assertSee('تأیید همۀ ۱ نشانی');
        $this->assertSame([$agreed->id], $page->viewData('references')->modelKeys(), 'a vote against or too little weight keeps a match out');
        $this->assertSame(1, $page->viewData('agreed'));

        $this->actingAs($admin)->post(route('admin.catalog-references.bulk-verify'), ['opinions' => 'consensus', 'expected' => 2])->assertSessionHas('error');
        $this->actingAs($admin)->post(route('admin.catalog-references.bulk-verify'), ['opinions' => 'consensus', 'expected' => 1])->assertSessionHas('success');
        $this->assertSame([SourceEntry::STATUS_VERIFIED, SourceEntry::STATUS_UNVERIFIED, SourceEntry::STATUS_UNVERIFIED],
            [$agreed->fresh()->status, $disputed->fresh()->status, $thin->fresh()->status]);
        $this->assertSame(['approved'], FieldSuggestion::where('review_item_id', $agreed->id)->distinct()->pluck('status')->all());
        $this->assertSame(['pending'], FieldSuggestion::where('review_item_id', $disputed->id)->distinct()->pluck('status')->all());

        // Any other filter without the title method is still refused
        $this->actingAs($admin)->post(route('admin.catalog-references.bulk-verify'), ['opinions' => 'any', 'expected' => 2])->assertStatus(422);
    }

    public function test_only_reviewers_decide()
    {
        $entry = $this->match();
        $user = $this->user('پژوهشگر', scholar: true);
        $this->answer($user, $entry, 'yes');
        $opinion = FieldSuggestion::sole();

        $this->actingAs($user)->post(route('admin.catalog-references.verify', $entry))->assertForbidden();
        $this->actingAs($user)->post(route('admin.suggestions.approve', $opinion), ['outcome' => 'adopt'])->assertForbidden();
        $this->assertSame([SourceEntry::STATUS_UNVERIFIED, 'pending'], [$entry->fresh()->status, $opinion->fresh()->status]);
    }

    public function test_answers_are_rate_limited()
    {
        $user = $this->user('شتاب‌زده');
        $entries = collect(range(1, 41))->map(fn ($i) => $this->match((string) (1000 + $i)));
        foreach ($entries->take(40) as $entry) {
            $this->answer($user, $entry, 'yes')->assertRedirect();
        }
        $this->answer($user, $entries->last(), 'yes')->assertStatus(429);
        $this->assertSame(40, FieldSuggestion::count());
    }

    protected function person(string $name, ?int $death = null): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'cr-person-' . uniqid(), 'is_scribe' => true, 'death_year_hijri' => $death]);
    }

    protected function copyBy(Person $scribe, int $year): Manuscript
    {
        return Manuscript::create(['work_id' => $this->work->id, 'volume_number' => 1, 'page_start' => 1, 'scribe_id' => $scribe->id,
            'scribe_name' => $scribe->name, 'copy_date_hijri_year' => $year, 'raw_text' => 'نسخۀ آزمایشی']);
    }

    public function test_namesakes_are_answered_without_merging_and_settled_by_the_panel()
    {
        [$a, $b, $c] = [$this->person('حسن کاشی', 1100), $this->person('حسن کاشی', 1102), $this->person('حسن کاشی', 900)];
        $review = PersonReview::create(['type' => 'duplicate', 'key' => 'cr-' . uniqid(), 'person_ids' => [$a->id, $b->id, $c->id], 'status' => 'open', 'reason' => 'test']);
        $people = Person::count();

        $this->get(route('contribute.show', ['namesake', $review->id]))->assertOk()->assertSee('آیا این‌ها یک نفرند؟')->assertSee('ورود و پاسخ');
        $one = $this->user('یک');
        $this->actingAs($one)->get(route('contribute.show', ['namesake', $review->id]))->assertSee('برخی یک نفرند');
        $this->actingAs($one)->post(route('contribute.answer', ['namesake', $review->id]), ['answer' => 'some', 'people' => [$a->id, $b->id, $c->id]])->assertSessionHasErrors('people');
        $this->actingAs($one)->post(route('contribute.answer', ['namesake', $review->id]), ['answer' => 'some', 'people' => [$b->id, $a->id]])->assertSessionHasNoErrors();
        $this->answerOn('namesake', $review, $this->user('دو', scholar: true), 'distinct');

        $some = FieldSuggestion::where('user_id', $one->id)->sole();
        $this->assertSame(['relation', 'duplicate', 'some:' . $a->id . ',' . $b->id, $a->id], [$some->kind, $some->field_name, $some->review_answer, (int) $some->suggestable_id]);
        $this->assertSame([$a->id, $b->id], $some->payload['merge_ids']);
        $this->assertSame([$people, 'open'], [Person::count(), $review->fresh()->status], 'an answer merges nobody and decides nothing');

        // The desk sends the reviewer to the panel's queue, which shows the answers
        $admin = $this->admin();
        $admin->save();
        $this->actingAs($admin)->post(route('admin.suggestions.approve', $some))->assertSessionHasErrors('applied_value');
        $this->actingAs($admin)->get(route('admin.person-reviews.index'))->assertOk()->assertSee('data-collective-opinions', false)->assertSee('چند نفرند');

        $this->actingAs($admin)->post(route('admin.person-reviews.status', $review), ['status' => 'distinct'])->assertSessionHas('success');
        $this->assertSame(['rejected', 'approved'], FieldSuggestion::orderBy('id')->pluck('status')->all());
        $this->assertSame($people, Person::count());

        // The answer that keeps people apart is the queue's only: the public form refuses it
        $this->actingAs($one)->postJson('/suggestions', ['type' => 'person', 'id' => $a->id, 'kind' => 'relation', 'field_name' => 'namesakes_apart',
            'suggested_value' => 'x', 'rationale_citation' => 'مستند آزمایشی'])->assertStatus(422);
    }

    public function test_a_mixed_record_is_answered_by_marking_copies_and_settled_by_the_panel()
    {
        $p = $this->person('علی کاتب');
        $early = $this->copyBy($p, 1050);
        $this->copyBy($p, 1060);
        $late = $this->copyBy($p, 1250);
        $review = PersonReview::create(['type' => 'mixed', 'key' => 'person:' . $p->id, 'person_ids' => [$p->id], 'status' => 'open', 'reason' => 'test']);

        $this->get(route('contribute.show', ['mixed', $review->id]))->assertOk()->assertSee('آیا همۀ این نسخه‌ها را یک نفر نوشته است؟')
            ->assertSee('name="copies[]" value="' . $late->id . '"', false)->assertDontSee('تفکیک');
        $user = $this->user('یک');
        $this->actingAs($user)->post(route('contribute.answer', ['mixed', $review->id]), ['answer' => 'split'])->assertSessionHasErrors('copies');
        $this->actingAs($user)->post(route('contribute.answer', ['mixed', $review->id]), ['answer' => 'split', 'copies' => [$late->id, 999999], 'name' => 'علی کاتب دوم']);
        $this->answerOn('mixed', $review, $this->user('دو'), 'one');

        $split = FieldSuggestion::where('user_id', $user->id)->sole();
        $this->assertSame(['conflated', 'split', [$late->id], 'علی کاتب دوم'], [$split->field_name, $split->review_answer, $split->payload['manuscript_ids'], $split->payload['name']]);
        $this->assertSame($p->id, (int) $late->fresh()->scribe_id, 'an answer moves no copy');

        $admin = $this->admin();
        $admin->save();
        $this->actingAs($admin)->get(route('admin.person-reviews.index', ['type' => 'mixed']))->assertOk()->assertSee('کاتب دیگر به نظر ۱ پژوهشگر');
        $this->actingAs($admin)->post(route('admin.person-reviews.status', $review), ['status' => 'dismissed'])->assertSessionHas('success');
        $this->assertSame(['rejected', 'approved'], FieldSuggestion::orderBy('id')->pluck('status')->all());
        $this->assertSame(1050, $early->fresh()->copy_date_hijri_year);
    }

    public function test_the_home_page_reports_corrections_and_invites_to_contribute()
    {
        $this->match();
        $this->get(route('home'))->assertOk()->assertSee('data-home-contributions', false)
            ->assertSee(config('contributions.title'))->assertSee('مشارکت کنید')->assertSee(route('contribute.index'));
    }

    protected function answerOn(string $queue, PersonReview $review, User $user, string $answer)
    {
        return $this->actingAs($user)->post(route('contribute.answer', [$queue, $review->id]), ['answer' => $answer])->assertSessionHasNoErrors();
    }
}
