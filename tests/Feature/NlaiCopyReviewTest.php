<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\User;
use App\Models\Work;
use Tests\TestCase;

/**
 * Step 14.973 (backlog item 167): the Turkish records of «حافظۀ ملی» the import left out are questions of the panel; the
 * reviewer's decision makes their copies as the import would, and the audit log takes them back.
 */
class NlaiCopyReviewTest extends TestCase
{
    private Library $library;

    private Work $work;

    private Source $source;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $u = uniqid();
        $this->library = Library::create(['name' => 'کتابخانۀ آزمون', 'city' => 'استانبول', 'slug' => "tr-test-{$u}"]);
        $this->work = Work::create(['primary_title' => 'گلشن اسرار', 'clean_title' => 'گلشن اسرار', 'slug' => "w-nlai-{$u}", 'incipit_text' => 'بنام کردگار حکمت‌آموز']);
        $this->source = Source::firstOrCreate(['code' => 'nlai-hafeze'], ['title' => 'حافظۀ ملی', 'short_name' => 'حافظۀ ملی', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 50, 'volumes_count' => 0]);
        $this->file = tempnam(sys_get_temp_dir(), 'nlai');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function copy(string $record, string $shelfmark, array $more = []): array
    {
        return $more + ['record' => $record, 'library' => $this->library->slug, 'shelfmark' => $shelfmark, 'fields' => ['folios' => 48, 'copy_date_raw' => '1323ق', 'incipit_text' => 'بنام آن خداوند جهان است', 'copy_place' => 'قونیه'],
            'source_kind' => 'online', 'source_url' => "http://opac.nlai.ir/opac-prod/bibliographic/{$record}", 'source_text' => 'حافظۀ ملی، کتابخانۀ ملی ایران',
            'nlai' => ['record' => $record, 'heading' => 'گلشن اسرار'], 'notes' => [['type' => 'codicology', 'text' => 'اندازۀ نوشته: 6×15 سم']]];
    }

    /** Queues one question and gives it. */
    private function queue(array $copies, array $more = []): ManuscriptReview
    {
        $key = 'nlai:' . uniqid();
        file_put_contents($this->file, json_encode(['step' => '14.973', 'libraries' => [$this->library->slug => $this->library->only(['slug', 'name', 'city'])],
            'questions' => [$more + ['key' => $key, 'kind' => 'work', 'title' => 'گلشن اسرار', 'author' => 'بلخی، عبدالقادر', 'why' => ['شاید همان باشد'],
                'candidates' => [$this->work->id, 999999999], 'new' => ['subject' => 'شعر', 'language' => 'فارسی'], 'copies' => $copies]]], JSON_UNESCAPED_UNICODE));
        $this->artisan('reviews:queue-nlai-copies', ['--file' => $this->file])->assertSuccessful();
        $this->assertSame(0, ManuscriptReview::where('key', $key)->count());
        $this->artisan('reviews:queue-nlai-copies', ['--file' => $this->file, '--apply' => true])->assertSuccessful();
        $this->artisan('reviews:queue-nlai-copies', ['--file' => $this->file, '--apply' => true])->assertSuccessful();

        return ManuscriptReview::where('key', $key)->sole();
    }

    private function user(string $role = 'admin'): User
    {
        return User::create(['name' => 'داور', 'email' => uniqid('nlai-') . '@example.test', 'password' => 'password123', 'role' => $role]);
    }

    public function test_the_ticked_copies_go_under_a_new_work_and_the_rest_stay_in_the_question()
    {
        $review = $this->queue([$this->copy('900001', 'Osman Ergin 636'), $this->copy('900002', '131'), $this->copy('900003', '132/1')]);
        $this->assertSame([$this->work->id], $review->suggestion['candidates']);
        $admin = $this->user();
        $this->actingAs($admin)->get(route('admin.review-queues'))->assertOk()->assertSee('نسخه‌های ترکیه');
        $this->actingAs($admin)->get(route('admin.nlai-copies.index'))->assertOk()->assertSee('Osman Ergin 636')->assertSee('بنام کردگار حکمت‌آموز')->assertSee('شاید همان باشد');

        $post = ['do' => 'make', 'copies' => ['900001', '900002'], 'work' => 'new', 'work_title' => 'گلشن اسرار بلخی', 'author_name' => 'بلخی بی‌همتا، عبدالقادر', 'author_new' => 1];
        $this->actingAs($admin)->post(route('admin.nlai-copies.decide', $review), $post)->assertSessionHasNoErrors()->assertRedirect();

        $work = Work::where('primary_title', 'گلشن اسرار بلخی')->sole();
        $copies = Manuscript::where('work_id', $work->id)->orderBy('id')->get();
        $this->assertSame(['Osman Ergin 636', '131'], $copies->pluck('shelfmark')->all());
        $this->assertSame([2, 2, 'شعر', 'فارسی', 'بلخی بی‌همتا، عبدالقادر'], [$work->manuscripts_count, $this->library->fresh()->manuscripts_count, $work->subject_summary, $work->language_summary, $work->author->name]);
        $copy = $copies[0];
        $this->assertSame([48, '1323ق', 'قونیه', '900001', 'online'], [$copy->folios, $copy->copy_date_raw, $copy->copy_place, $copy->metadata['nlai']['record'], $copy->metadata['provenance']['kind']]);
        $this->assertSame([['codicology', 'catalogue', 'fa']], $copy->notes->map(fn ($n) => [$n->type, $n->typed_by, $n->lang])->all());
        $entry = SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->sole();
        $this->assertSame([$this->source->id, SourceEntry::ORIGIN_CATALOGUE, SourceEntry::STATUS_VERIFIED], [(int) $entry->source_id, $entry->origin, $entry->status]);

        // the third is still asked about; left out, the question is decided
        $review->refresh();
        $this->assertSame(['open', 2], [$review->status, count($review->decision['copies'])]);
        $this->actingAs($admin)->post(route('admin.nlai-copies.decide', $review), ['do' => 'make', 'copies' => ['900001'], 'work' => 'new', 'work_title' => 'دیگر'])->assertSessionHasErrors('decide');
        $this->actingAs($admin)->post(route('admin.nlai-copies.decide', $review), ['do' => 'leave_out', 'copies' => ['900003']])->assertSessionHasNoErrors();
        $this->assertSame('fixed', $review->fresh()->status);
        $this->actingAs($admin)->get(route('admin.nlai-copies.index', ['view' => 'done']))->assertOk()->assertSee('وارد نشد');

        // a copy taken back in the audit log comes back to the queue with the one left out; the made one does not
        $log = AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $copies[1]->id)->where('action', 'create')->sole();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertNull(Manuscript::find($copies[1]->id));
        $this->actingAs($admin)->post(route('admin.nlai-copies.status', $review), ['status' => 'open'])->assertSessionHasNoErrors();
        $this->assertSame(['open', [900001]], [$review->fresh()->status, array_keys($review->fresh()->decision['copies'])]);
    }

    public function test_a_copy_goes_under_a_work_of_the_site_but_not_twice_under_one_shelfmark()
    {
        $twin = Manuscript::create(['work_id' => $this->work->id, 'library_id' => $this->library->id, 'library' => $this->library->name, 'shelfmark' => '38']);
        $review = $this->queue([$this->copy('900011', '38')]);
        $admin = $this->user();
        $this->actingAs($admin)->get(route('admin.nlai-copies.index'))->assertSee('این شماره در سایت هست');
        $url = route('admin.nlai-copies.decide', $review);
        $post = ['do' => 'make', 'copies' => ['900011'], 'review' => $review->id];
        $this->actingAs($admin)->post($url, $post)->assertSessionHasErrors('decide');
        $this->actingAs($admin)->post($url, $post + ['work' => (string) $this->work->id])->assertSessionHasErrors('decide');
        $this->assertSame([$twin->id], Manuscript::where('library_id', $this->library->id)->pluck('id')->all());
        // the page after a refusal offers to say it is another copy
        $this->actingAs($admin)->get(route('admin.nlai-copies.index'))->assertOk()->assertSee('confirm_duplicate');
        $this->actingAs($admin)->post($url, $post + ['work' => (string) $this->work->id, 'confirm_duplicate' => 1])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->work->fresh()->manuscripts_count);

        // the record is on the site now: a new queue leaves it out
        file_put_contents($this->file, str_replace($review->key, 'nlai:other-' . uniqid(), file_get_contents($this->file)));
        $this->artisan('reviews:queue-nlai-copies', ['--file' => $this->file])->expectsOutputToContain('records on the site: 1')->assertSuccessful();
    }

    public function test_a_namesake_stops_a_new_person_until_told_apart()
    {
        $name = 'هم‌نام آزمون ' . uniqid();
        Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid()]);
        $review = $this->queue([$this->copy('900021', '7')]);
        $post = ['do' => 'make', 'copies' => ['900021'], 'work' => 'new', 'work_title' => 'اثر هم‌نام', 'author_name' => $name, 'author_new' => 1];
        $this->actingAs($this->user())->post(route('admin.nlai-copies.decide', $review), $post)->assertSessionHasErrors('decide');
        $this->assertSame(0, Work::where('primary_title', 'اثر هم‌نام')->count());
        $this->post(route('admin.nlai-copies.decide', $review), $post + ['confirm_people' => 1])->assertSessionHasNoErrors();
        $this->assertSame(2, Person::where('name', $name)->count());
    }

    public function test_the_library_or_the_shelfmark_is_the_reviewers_and_the_work_the_records()
    {
        $konya = Library::create(['name' => 'یوسف آغا', 'city' => 'قونیه', 'slug' => 'tr-konya-' . uniqid()]);
        $admin = $this->user();
        $library = $this->queue([$this->copy('900031', '93', ['work_id' => $this->work->id]), $this->copy('900032', '121', ['work_id' => $this->work->id])], ['kind' => 'library', 'candidates' => []]);
        $shelf = $this->queue([$this->copy('900033', '3670', ['work_id' => $this->work->id])], ['kind' => 'shelfmark', 'candidates' => []]);
        $this->actingAs($admin)->get(route('admin.nlai-copies.index'))->assertOk()->assertSee('کدام کتابخانه؟')->assertSee('کدام شماره؟');
        $this->actingAs($admin)->post(route('admin.nlai-copies.decide', $library), ['do' => 'make', 'copies' => ['900031', '900032']])->assertSessionHasErrors('decide');
        $this->actingAs($admin)->post(route('admin.nlai-copies.decide', $library), ['do' => 'make', 'copies' => ['900031', '900032'], 'library_id' => $konya->id])->assertSessionHasNoErrors();
        $this->assertSame(['93', '121'], Manuscript::where('library_id', $konya->id)->orderBy('id')->pluck('shelfmark')->all());
        $this->actingAs($admin)->post(route('admin.nlai-copies.decide', $shelf), ['do' => 'make', 'copies' => ['900033'], 'shelfmark' => '3671'])->assertSessionHasNoErrors();
        $this->assertSame('3671', Manuscript::where('library_id', $this->library->id)->sole()->shelfmark);
        $this->assertSame(['fixed', 'fixed', 3], [$library->fresh()->status, $shelf->fresh()->status, $this->work->fresh()->manuscripts_count]);
    }

    public function test_a_question_is_set_aside_and_only_who_may_make_copies_sees_it()
    {
        $review = $this->queue([$this->copy('900041', '9')]);
        $this->actingAs($this->user())->post(route('admin.nlai-copies.status', $review), ['status' => 'deferred'])->assertRedirect();
        $this->assertSame('deferred', $review->fresh()->status);
        $this->actingAs($this->user('user'))->get(route('admin.nlai-copies.index'))->assertForbidden();
        $this->actingAs($this->user('user'))->post(route('admin.nlai-copies.decide', $review), ['do' => 'leave_out', 'copies' => ['900041']])->assertForbidden();
        $this->assertSame('deferred', $review->fresh()->status);
    }
}
