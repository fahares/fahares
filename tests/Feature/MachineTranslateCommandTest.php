<?php

namespace Tests\Feature;

use App\Models\MachineTranslation;
use App\Models\MachineTranslationBatch;
use App\Models\MachineTranslationFailure;
use App\Models\User;
use App\Models\Work;
use App\Notifications\Notice;
use App\Support\MachineTranslation\ClaudeTranslator;
use App\Support\MachineTranslation\TranslationResult;
use App\Support\MachineTranslation\Translator;
use App\Support\MachineTranslation\TranslatorUnavailable;
use App\Support\MachineTranslations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Step 14.709: the nightly `mt:translate`, which sends the texts as a Message Batch and reads the answers when it has
 * ended, with a translator that never leaves the process.
 */
class MachineTranslateCommandTest extends TestCase
{
    use RefreshDatabase;

    private FakeTranslator $translator;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        config(['locales.supported.ar.status' => 'public', 'services.anthropic.key' => 'test-key', 'services.anthropic.mt_limit' => 200]);
        $this->translator = new FakeTranslator;
        $this->app->instance(Translator::class, $this->translator);
        $this->file = 'storage/framework/testing/mtr-' . uniqid() . '.jsonl';
        @mkdir(dirname(base_path($this->file)), 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink(base_path($this->file));
        parent::tearDown();
    }

    private function work(string $description): Work
    {
        return Work::create(['primary_title' => 'اثر آزمون ترجمه', 'clean_title' => 'اثر آزمون ترجمه', 'slug' => 'mtr-' . uniqid(), 'volume_number' => 1,
            'page_start' => 1, 'author_name' => 'محمد بن علی', 'description' => $description]);
    }

    private function run709(array $options = ['--write' => true]): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('mt:translate', $options);
    }

    /** One night: submit; then the batch ends and the answers are read */
    private function submitAndEnd(array $options = ['--write' => true]): MachineTranslationBatch
    {
        $this->run709($options)->assertSuccessful();
        $batch = MachineTranslationBatch::where('status', 'open')->firstOrFail();
        $this->translator->statuses[$batch->batch_id] = Translator::ENDED;

        return $batch;
    }

    public function test_a_run_submits_the_pending_texts_as_one_batch_and_stores_nothing_yet(): void
    {
        $one = $this->work('رساله‌ای است در آداب کتابت.');
        $twin = $this->work('رساله‌ای است در آداب کتابت.');
        $this->work('شرحی است بر کافیه.');

        $this->run709()->assertSuccessful();

        $this->assertCount(1, $this->translator->batches);
        $this->assertCount(2, $this->translator->batches['batch_1'], 'a wording shared by two works is one request');
        $this->assertSame(0, MachineTranslation::count());
        $batch = MachineTranslationBatch::first();
        $hash = MachineTranslations::hash($one->description);
        $this->assertSame(['batch_1', 'ar', 'open', 2], [$batch->batch_id, $batch->locale, $batch->status, $batch->requests]);
        $this->assertSame(['type' => 'work', 'field' => 'description', 'hash' => $hash, 'ids' => [$one->id, $twin->id]], $batch->lines[$hash]);
        $this->assertArrayNotHasKey('text', $batch->lines[$hash]);
        $this->assertSame(['اثر آزمون ترجمه', 'محمد بن علی'], [$this->translator->batches['batch_1'][$hash]['title'], $this->translator->batches['batch_1'][$hash]['author']]);

        // while it runs, nothing is sent again and nothing is stored
        $this->run709()->assertSuccessful();
        $this->assertCount(1, $this->translator->batches);
        $this->assertSame(0, MachineTranslation::count());
        $this->assertSame(1, MachineTranslationBatch::count());
    }

    public function test_the_answers_of_an_ended_batch_are_stored_like_an_import(): void
    {
        $one = $this->work('رساله‌ای است در آداب کتابت.');
        $twin = $this->work('رساله‌ای است در آداب کتابت.');
        $this->translator->answers['رساله‌ای است در آداب کتابت.'] = 'رسالة في آداب الكتابة.';
        $batch = $this->submitAndEnd();

        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();

        $this->assertSame(2, MachineTranslation::count());
        $row = MachineTranslation::where('translatable_id', $twin->id)->first();
        $this->assertSame(['رسالة في آداب الكتابة.', 'ar', 'machine', ClaudeTranslator::MODEL, 'fa-ar-3', MachineTranslations::hash($one->description)],
            [$row->value, $row->locale, $row->origin, $row->model, $row->prompt_version, $row->source_hash]);
        $this->assertNull($row->reviewed_at);
        $batch = $batch->fresh();
        $this->assertSame(['collected', 2, 0, 0, 0, 100, 50, 0, 80], [$batch->status, $batch->stored, $batch->faulty, $batch->stale, $batch->unanswered,
            $batch->input_tokens, $batch->cache_read_tokens, $batch->cache_write_tokens, $batch->output_tokens]);
        $this->assertNotNull($batch->collected_at);

        // nothing is pending now: the next night submits nothing
        $this->run709()->assertSuccessful();
        $this->assertCount(1, $this->translator->batches);
    }

    public function test_a_collect_only_run_never_submits(): void
    {
        $this->work('رساله‌ای است در آداب کتابت.');
        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();
        $this->assertSame([], $this->translator->batches);
        $this->assertSame(0, MachineTranslationBatch::count());
    }

    public function test_a_row_a_person_wrote_is_never_replaced(): void
    {
        $work = $this->work('منظومه‌ای است در نحو.');
        $edited = MachineTranslation::create(['translatable_type' => Work::class, 'translatable_id' => $work->id, 'field' => 'description', 'locale' => 'ar',
            'value' => 'منظومة في النحو', 'source_hash' => sha1('متن پیشین'), 'origin' => MachineTranslation::ORIGIN_EDITED]);

        $this->run709()->assertSuccessful();
        $this->assertSame([], $this->translator->batches, 'what mt:export does not export is not sent');

        // and one that became edited after the batch was sent is kept too
        $other = $this->work('شرحی است بر کافیه.');
        $this->submitAndEnd();
        MachineTranslation::create(['translatable_type' => Work::class, 'translatable_id' => $other->id, 'field' => 'description', 'locale' => 'ar',
            'value' => 'شرح بيد إنسان', 'source_hash' => MachineTranslations::hash($other->description), 'origin' => MachineTranslation::ORIGIN_EDITED]);
        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();

        $this->assertSame('منظومة في النحو', $edited->fresh()->value);
        $this->assertSame('شرح بيد إنسان', MachineTranslation::where('translatable_id', $other->id)->first()->value);
        $this->assertSame(2, MachineTranslation::count());
    }

    public function test_a_faulty_answer_is_not_stored_and_counts_a_try(): void
    {
        $work = $this->work('رساله‌ای است در آداب کتابت.');
        $text = 'رساله‌ای است در آداب کتابت.';

        $this->translator->answers[$text] = 'Hello world';
        $batch = $this->submitAndEnd();
        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();
        $this->assertSame(0, MachineTranslation::count());
        $failure = MachineTranslationFailure::first();
        $this->assertSame([MachineTranslations::hash($work->description), 'ar', 1, 'latin added'], [$failure->source_hash, $failure->locale, $failure->tries, $failure->reason]);
        $this->assertSame(1, $batch->fresh()->faulty);

        // a refusal, a cut-off answer and an error of this text count too
        foreach ([new TranslationResult(null, 'refusal'), new TranslationResult('رسالة.', 'max_tokens'), new TranslationResult(null, 'error', error: 'errored: invalid_request_error: x')] as $n => $result) {
            MachineTranslationFailure::query()->delete();
            $this->translator->answers[$text] = $result;
            $this->submitAndEnd();
            $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();
            $this->assertSame(1, MachineTranslationFailure::first()->tries, "case {$n}");
            $this->assertSame(0, MachineTranslation::count());
        }

        // a second failure raises it; a good answer later clears it
        $this->translator->answers[$text] = 'Hello world';
        $this->submitAndEnd();
        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();
        $this->assertSame(2, MachineTranslationFailure::first()->tries);
        MachineTranslationFailure::first()->update(['tries' => 1]);
        $this->translator->answers[$text] = 'رسالة في آداب الكتابة.';
        $this->submitAndEnd();
        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();
        $this->assertSame(1, MachineTranslation::count());
        $this->assertSame(0, MachineTranslationFailure::count());
    }

    public function test_a_request_with_no_answer_counts_no_try(): void
    {
        $this->work('رساله‌ای است در آداب کتابت.');
        $text = 'رساله‌ای است در آداب کتابت.';
        foreach ([new TranslationResult(null, 'expired'), new TranslationResult(null, 'canceled'), new TranslationResult(null, 'transient', error: 'errored: overloaded_error: x'), 'missing'] as $result) {
            $this->translator->answers[$text] = $result;
            $batch = $this->submitAndEnd();
            $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();
            $this->assertSame(1, $batch->fresh()->unanswered);
        }
        $this->assertSame(0, MachineTranslationFailure::count());
        $this->assertSame(0, MachineTranslation::count());
        // it is pending again
        $this->run709()->assertSuccessful();
        $this->assertSame(1, MachineTranslationBatch::where('status', 'open')->count());
    }

    public function test_a_text_edited_meanwhile_is_skipped_without_a_try(): void
    {
        $work = $this->work('رساله‌ای است در آداب کتابت.');
        $this->translator->answers['رساله‌ای است در آداب کتابت.'] = 'Hello world';
        $batch = $this->submitAndEnd();
        $work->update(['description' => 'رساله‌ای است دیگر.']);

        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();

        $this->assertSame(0, MachineTranslation::count());
        $this->assertSame(0, MachineTranslationFailure::count(), 'not even a faulty answer counts for a text that has changed');
        $batch = $batch->fresh();
        $this->assertSame(['collected', 1, 0], [$batch->status, $batch->stale, $batch->faulty]);
    }

    public function test_a_batch_the_api_no_longer_knows_is_lost_and_its_texts_are_pending_again(): void
    {
        $this->work('رساله‌ای است در آداب کتابت.');
        $this->run709()->assertSuccessful();
        $first = MachineTranslationBatch::first();
        $this->translator->statuses[$first->batch_id] = Translator::GONE;

        $this->run709()->assertSuccessful();

        $this->assertSame('lost', $first->fresh()->status);
        $this->assertSame(0, MachineTranslationFailure::count());
        $this->assertSame(2, MachineTranslationBatch::count(), 'a new batch took its texts in the same run');
        $this->assertSame('open', MachineTranslationBatch::orderByDesc('id')->first()->status);
    }

    public function test_a_text_held_after_two_tries_is_not_sent(): void
    {
        $held = $this->work('رساله‌ای است در آداب کتابت.');
        $free = $this->work('شرحی است بر کافیه.');
        MachineTranslationFailure::create(['source_hash' => MachineTranslations::hash($held->description), 'locale' => 'ar', 'tries' => 2, 'reason' => 'x']);

        $this->run709()->assertSuccessful();

        $this->assertSame(['شرحی است بر کافیه.'], array_column($this->translator->batches['batch_1'], 'text'));

        // its wording changed: it is a new text and goes again
        $this->translator->statuses['batch_1'] = Translator::ENDED;
        $held->update(['description' => 'رساله‌ای است دیگر.']);
        $this->run709()->assertSuccessful();
        $this->assertSame(['رساله‌ای است دیگر.'], array_column($this->translator->batches['batch_2'], 'text'));
        $this->assertSame(1, MachineTranslation::where('translatable_id', $free->id)->count());
    }

    public function test_the_cap_sends_only_the_limit_and_tells_the_admins_once(): void
    {
        Notification::fake();
        $admin = User::create(['name' => 'مدیر', 'email' => 'admin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        foreach (['الف', 'ب', 'ج'] as $letter) {
            $this->work("رساله‌ای است {$letter}.");
        }

        $this->run709(['--write' => true, '--limit' => 2])->assertSuccessful();

        $this->assertCount(2, $this->translator->batches['batch_1']);
        Notification::assertSentToTimes($admin, Notice::class, 1);
        Notification::assertSentTo($admin, Notice::class, fn (Notice $n) => $n->type() === 'system.mt_backlog' && str_contains($n->lines[0], '1'));

        // a run while the batch is open submits nothing and tells nothing
        $this->run709(['--write' => true, '--limit' => 2])->assertSuccessful();
        Notification::assertSentToTimes($admin, Notice::class, 1);

        // the batch ends: its two are stored and the last one goes, with nothing over the cap
        Notification::fake();
        $this->translator->statuses['batch_1'] = Translator::ENDED;
        $this->run709(['--write' => true, '--limit' => 2])->assertSuccessful();
        $this->assertSame(2, MachineTranslation::count());
        $this->assertCount(1, $this->translator->batches['batch_2']);
        Notification::assertNothingSent();
    }

    public function test_a_dry_run_asks_nothing_and_needs_no_key(): void
    {
        config(['services.anthropic.key' => null]);
        Notification::fake();
        $this->work('رساله‌ای است در آداب کتابت.');
        $this->work('شرحی است بر کافیه.');
        MachineTranslationBatch::create(['batch_id' => 'batch_x', 'locale' => 'ar', 'status' => 'open', 'requests' => 1, 'lines' => [], 'submitted_at' => now()->subHours(3)]);

        $this->run709([])->expectsOutputToContain('open batch batch_x')->expectsOutputToContain('dry run')->assertSuccessful();
        MachineTranslationBatch::query()->delete();
        $this->run709(['--limit' => 1])->expectsOutputToContain('dry run')->assertSuccessful();

        $this->assertSame(0, $this->translator->calls);
        $this->assertSame(0, MachineTranslation::count());
        Notification::assertNothingSent();
    }

    public function test_without_a_key_it_does_nothing(): void
    {
        config(['services.anthropic.key' => null]);
        $this->work('رساله‌ای است در آداب کتابت.');

        $this->run709()->expectsOutputToContain('no ANTHROPIC_API_KEY')->assertSuccessful();

        $this->assertSame(0, $this->translator->calls);
        $this->assertSame(0, MachineTranslationBatch::count());
    }

    public function test_a_general_error_stops_the_run_and_holds_no_text_back(): void
    {
        $this->work('رساله‌ای است در آداب کتابت.');

        // in submitting
        $this->translator->unavailable = true;
        $this->run709()->assertFailed();
        $this->assertSame(0, MachineTranslationBatch::count());

        // in collecting: the row stays open and no try is counted
        $this->translator->unavailable = false;
        $batch = $this->submitAndEnd();
        $this->translator->unavailable = true;
        $this->run709()->assertFailed();
        $this->run709(['--write' => true, '--collect-only' => true])->assertFailed();
        $this->assertSame('open', $batch->fresh()->status);
        $this->assertSame(0, MachineTranslationFailure::count());
        $this->assertSame(0, MachineTranslation::count());
    }

    private function note(string $text, string $type = 'seal', ?string $lang = null): \App\Models\ManuscriptNote
    {
        $work = $this->work('');
        $copy = \App\Models\Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'shelfmark' => 'n-' . uniqid()]);

        return \App\Models\ManuscriptNote::create(['manuscript_id' => $copy->id, 'position' => 1, 'type' => $type, 'text' => $text, 'typed_by' => 'sonnet', 'lang' => $lang]);
    }

    /** Step 14.757: the typed notes of the copies wait for a translation too, after the works' texts */
    public function test_the_typed_notes_go_with_their_kind_and_are_stored_by_their_text(): void
    {
        $this->work('رساله‌ای است در آداب کتابت.');
        $one = $this->note('وقف‌نامه کتاب به تاریخ 1251 با مهر «عبده حسن الحسینی» (بیضی)', 'endowment');
        $this->note('وقف‌نامه کتاب به تاریخ 1251 با مهر «عبده حسن الحسینی» (بیضی)', 'endowment');
        $this->note('Bound in leather.', 'codicology', 'en');
        $this->translator->answers[$one->text] = 'وقفية الكتاب بتاريخ 1251 مع ختم «عبده حسن الحسینی» (بيضوي)';
        $batch = $this->submitAndEnd();

        $sent = array_values($this->translator->batches['batch_1']);
        $this->assertSame(['work', 'manuscript_note'], array_column($sent, 'type'), 'the works first, a wording of two notes once, no English note');
        $this->assertSame(['text', 'endowment', 2], [$sent[1]['field'], $sent[1]['kind'], count($sent[1]['ids'])]);
        $this->assertStringContainsString('"kind":"endowment"', ClaudeTranslator::userMessage($sent[1]));

        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();

        $row = \App\Models\MachineTextTranslation::where('source_hash', MachineTranslations::hash($one->text))->firstOrFail();
        $this->assertSame(['وقفية الكتاب بتاريخ 1251 مع ختم «عبده حسن الحسینی» (بيضوي)', 'ar', 'machine', 'fa-ar-3'], [$row->value, $row->locale, $row->origin, $row->prompt_version]);
        $this->assertSame(2, $batch->fresh()->stored, 'the work and the wording of the two notes');

        // nothing is pending now
        $this->run709()->assertSuccessful();
        $this->assertCount(1, $this->translator->batches);
    }

    public function test_a_note_whose_persian_is_edited_waits_for_a_translation_again(): void
    {
        $note = $this->note('مقابله شده با اصل مصنف', 'collation');
        \App\Models\MachineTextTranslation::create(['source_hash' => MachineTranslations::hash($note->text), 'locale' => 'ar', 'value' => 'قوبلت على أصل المصنف', 'origin' => 'edited']);
        $this->run709()->assertSuccessful();
        $this->assertSame([], $this->translator->batches);

        $note->update(['text' => 'مقابله شده با اصل مصنف در 1073']);
        $this->translator->answers[$note->text] = 'قوبلت على أصل المصنف في 1073';
        $this->submitAndEnd();
        $this->assertSame([$note->text], array_column($this->translator->batches['batch_1'], 'text'));
        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();

        $this->assertSame('قوبلت على أصل المصنف في 1073', \App\Models\MachineTextTranslation::where('source_hash', MachineTranslations::hash($note->text))->value('value'));
        $this->assertSame('edited', \App\Models\MachineTextTranslation::where('value', 'قوبلت على أصل المصنف')->value('origin'), 'the old wording keeps its row');
    }

    public function test_a_note_edited_while_its_batch_ran_is_stale(): void
    {
        $note = $this->note('مقابله شده با اصل مصنف', 'collation');
        $this->translator->answers[$note->text] = 'قوبلت على أصل المصنف';
        $batch = $this->submitAndEnd();
        $note->update(['text' => 'مقابله نشده']);

        $this->run709(['--write' => true, '--collect-only' => true])->assertSuccessful();

        $this->assertSame(0, \App\Models\MachineTextTranslation::count());
        $this->assertSame(1, $batch->fresh()->stale);
    }

    public function test_the_notes_stay_out_when_the_setting_is_off_and_the_export_writes_them(): void
    {
        $note = $this->note('با مهر او در آغاز کتاب');
        $this->artisan('mt:export', ['type' => 'manuscript_note', 'field' => 'text', '--file' => $this->file])->assertSuccessful();
        $line = json_decode(trim(file_get_contents(base_path($this->file))), true);
        $this->assertSame(['manuscript_note', 'text', 'ar', MachineTranslations::hash($note->text), [$note->id], 'seal', $note->text],
            [$line['type'], $line['field'], $line['locale'], $line['hash'], $line['ids'], $line['kind'], $line['text']]);

        config(['services.anthropic.mt_notes' => false]);
        $this->run709()->assertSuccessful();
        $this->assertSame([], $this->translator->batches);
    }

    public function test_the_check_of_a_note_knows_a_quotation_without_marks(): void
    {
        $check = fn (string $fa, string $ar, bool $note = true) => \App\Support\MachineTranslation\TranslationCheck::faults($fa, $ar, 'end_turn', $note);
        $colophon = 'برگ 125ر: تمام شد کتاب که از تصنیف شیخ است و این نسخه را در آن روز برای او نوشته شده';
        $kept = 'الورقة 125و: تمام شد کتاب که از تصنیف شیخ است و این نسخه را در آن روز برای او نوشته شده';
        $this->assertSame([], $check($colophon, $kept), 'what follows the colon was kept letter for letter');
        $this->assertNotSame([], $check($colophon, $kept, false), 'a description is held to the old rule');
        $this->assertSame([], $check('این کتاب را که از آن او است برای وی نوشته شده', 'این کتاب را که از آن او است برای وی نوشته شده'), 'a note that is only a quotation comes back as it is');
        $this->assertNotSame([], $check('نسخه‌ای است که از روی آن برای این کتابخانه نوشته شده: خوب', 'نسخه‌ای است که از روی آن برای این کتابخانه نوشته شده: جيد'), 'the cataloguer\'s words left in Persian');
        $this->assertNotSame([], $check('با مهر «عبده محمد حسین الرضوی» (بیضی)', 'مع ختم «عبد محمد حسين رضوي» (بيضوي)'), 'a short legend changed');
        $this->assertSame([], $check('با مهر «عبده محمد حسین الرضوی» (بیضی)', 'مع ختم «عبده محمد حسین الرضوی» (بيضوي)'));
    }

    public function test_it_selects_what_the_export_exports(): void
    {
        $this->work('رساله‌ای است در آداب کتابت.');
        $this->work('شرحی است بر کافیه.');
        $this->artisan('mt:export', ['--file' => $this->file])->assertSuccessful();
        $exported = array_column(array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", file_get_contents(base_path($this->file))))), 'text');

        $this->run709()->assertSuccessful();

        $this->assertEqualsCanonicalizing($exported, array_column($this->translator->batches['batch_1'], 'text'));
    }

    public function test_the_batch_requests_have_the_scripts_parameters(): void
    {
        $captured = [];
        $transporter = new class($captured) implements \Psr\Http\Client\ClientInterface
        {
            public function __construct(public array &$captured) {}

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->captured[] = ['method' => $request->getMethod(), 'uri' => (string) $request->getUri(), 'body' => json_decode((string) $request->getBody(), true), 'auth' => $request->getHeaderLine('authorization')];
                $batch = fn (string $status) => ['id' => 'msgbatch_1', 'type' => 'message_batch', 'processing_status' => $status, 'archived_at' => null,
                    'cancel_initiated_at' => null, 'created_at' => '2026-12-18T00:00:00Z', 'ended_at' => null, 'expires_at' => '2026-12-19T00:00:00Z',
                    'request_counts' => ['canceled' => 0, 'errored' => 0, 'expired' => 0, 'processing' => 1, 'succeeded' => 0], 'results_url' => null];
                $message = fn (string $stop) => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => $stop, 'stop_sequence' => null,
                    'content' => [['type' => 'text', 'text' => json_encode(['works' => [['id' => '1', 'ar' => 'رسالة.']]], JSON_UNESCAPED_UNICODE)]],
                    'usage' => ['input_tokens' => 10, 'cache_read_input_tokens' => 4, 'cache_creation_input_tokens' => 2, 'output_tokens' => 7]];
                $json = fn ($data) => new \GuzzleHttp\Psr7\Response(200, ['content-type' => 'application/json'], json_encode($data, JSON_UNESCAPED_UNICODE));
                $path = $request->getUri()->getPath();
                if ($request->getMethod() === 'POST') {
                    return $json($batch('in_progress'));
                }
                if (str_ends_with($path, '/results')) {
                    $lines = [
                        ['custom_id' => 'a', 'result' => ['type' => 'succeeded', 'message' => $message('end_turn')]],
                        ['custom_id' => 'b', 'result' => ['type' => 'succeeded', 'message' => $message('refusal')]],
                        ['custom_id' => 'c', 'result' => ['type' => 'errored', 'error' => ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'bad']]]],
                        ['custom_id' => 'd', 'result' => ['type' => 'errored', 'error' => ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'busy']]]],
                        ['custom_id' => 'e', 'result' => ['type' => 'expired']],
                        ['custom_id' => 'f', 'result' => ['type' => 'canceled']],
                    ];

                    return new \GuzzleHttp\Psr7\Response(200, ['content-type' => 'application/x-jsonl'], implode("\n", array_map(fn ($l) => json_encode($l, JSON_UNESCAPED_UNICODE), $lines)) . "\n");
                }
                if (str_contains($path, 'gone')) {
                    return new \GuzzleHttp\Psr7\Response(404, ['content-type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'x']]));
                }

                return $json($batch('ended'));
            }
        };
        $translator = new ClaudeTranslator('k', $transporter);

        $id = $translator->submit([str_repeat('a', 40) => ['title' => 'عنوان', 'text' => 'متن']]);
        $this->assertSame('msgbatch_1', $id);
        $request = $captured[0];
        $this->assertStringEndsWith('/v1/messages/batches', $request['uri']);
        $this->assertSame('Bearer k', $request['auth']);
        $this->assertCount(1, $request['body']['requests']);
        $this->assertSame(str_repeat('a', 40), $request['body']['requests'][0]['custom_id']);
        $body = $request['body']['requests'][0]['params'];
        $this->assertSame(['claude-opus-5-5', 32000], [$body['model'], $body['max_tokens']]);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertSame(file_get_contents(resource_path('mt/prompt-fa-ar.txt')), $body['system'][0]['text']);
        $this->assertSame('low', $body['output_config']['effort']);
        $this->assertSame(['type' => 'json_schema', 'schema' => ClaudeTranslator::SCHEMA], $body['output_config']['format']);
        $this->assertSame('[{"id":"1","title":"عنوان","text":"متن"}]', $body['messages'][0]['content']);
        foreach (['thinking', 'temperature', 'top_p'] as $key) {
            $this->assertArrayNotHasKey($key, $body);
        }

        $this->assertSame(Translator::ENDED, $translator->status('msgbatch_1'));
        $this->assertSame(Translator::GONE, $translator->status('gone'));

        $results = $translator->results('msgbatch_1');
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f'], array_keys($results));
        $this->assertSame(['رسالة.', 'end_turn', ['input' => 10, 'cache_read' => 4, 'cache_write' => 2, 'output' => 7]], [$results['a']->value, $results['a']->stopReason, $results['a']->usage]);
        $this->assertSame([null, 'refusal'], [$results['b']->value, $results['b']->stopReason]);
        $this->assertSame(['error', 'errored: invalid_request_error: bad'], [$results['c']->stopReason, $results['c']->error]);
        $this->assertSame(['transient', true, true, true], [$results['d']->stopReason, $results['d']->hasNoAnswer(), $results['e']->hasNoAnswer(), $results['f']->hasNoAnswer()]);
        $this->assertFalse($results['c']->hasNoAnswer());
    }
}

/** The translator of the tests: keeps the batches it was sent, and answers by text when asked for the results */
class FakeTranslator implements Translator
{
    /** @var array<string, array<string, array<string, mixed>>> batch id => custom_id => line */
    public array $batches = [];

    /** @var array<string, string> batch id => status (a batch not here is in progress) */
    public array $statuses = [];

    /** @var array<string, string|TranslationResult> */
    public array $answers = [];

    public bool $unavailable = false;

    public int $calls = 0;

    public function submit(array $lines): string
    {
        $this->calls++;
        $this->guard();
        $id = 'batch_' . (count($this->batches) + 1);
        $this->batches[$id] = $lines;

        return $id;
    }

    public function status(string $batchId): string
    {
        $this->calls++;
        $this->guard();

        return $this->statuses[$batchId] ?? self::IN_PROGRESS;
    }

    public function results(string $batchId): iterable
    {
        $this->calls++;
        $this->guard();
        foreach ($this->batches[$batchId] as $customId => $line) {
            $answer = $this->answers[$line['text']] ?? null;
            if ($answer === 'missing') {
                continue;
            }
            // an Arabic that passes the checks: no digits, no Latin, no Persian function words
            yield $customId => $answer instanceof TranslationResult ? $answer
                : new TranslationResult($answer ?? 'ترجمة آلية.', 'end_turn', ['input' => 100, 'cache_read' => 50, 'cache_write' => 0, 'output' => 80]);
        }
    }

    private function guard(): void
    {
        if ($this->unavailable) {
            throw new TranslatorUnavailable('AuthenticationException: invalid x-api-key');
        }
    }
}
