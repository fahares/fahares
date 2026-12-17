<?php

namespace Tests\Feature;

use App\Models\MachineTranslation;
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
 * Step 14.709: the nightly `mt:translate`, with a translator that never leaves the process.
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

    public function test_a_pending_text_is_translated_and_stored_like_an_import(): void
    {
        $one = $this->work('رساله‌ای است در آداب کتابت.');
        $twin = $this->work('رساله‌ای است در آداب کتابت.');
        $this->translator->answers['رساله‌ای است در آداب کتابت.'] = 'رسالة في آداب الكتابة.';

        $this->run709()->assertSuccessful();

        $this->assertSame(1, count($this->translator->sent), 'a wording shared by two works is sent once');
        $this->assertSame(['اثر آزمون ترجمه', 'محمد بن علی'], [$this->translator->sent[0]['title'], $this->translator->sent[0]['author']]);
        $this->assertSame(2, MachineTranslation::count());
        $row = MachineTranslation::where('translatable_id', $twin->id)->first();
        $this->assertSame(['رسالة في آداب الكتابة.', 'ar', 'machine', ClaudeTranslator::MODEL, 'fa-ar-2', MachineTranslations::hash($one->description)],
            [$row->value, $row->locale, $row->origin, $row->model, $row->prompt_version, $row->source_hash]);
        $this->assertNull($row->reviewed_at);
        $this->assertSame(1, MachineTranslation::where('translatable_id', $one->id)->count());

        // it is no longer pending
        $this->run709()->assertSuccessful();
        $this->assertCount(1, $this->translator->sent);
    }

    public function test_a_row_a_person_wrote_is_never_replaced(): void
    {
        $work = $this->work('منظومه‌ای است در نحو.');
        $edited = MachineTranslation::create(['translatable_type' => Work::class, 'translatable_id' => $work->id, 'field' => 'description', 'locale' => 'ar',
            'value' => 'منظومة في النحو', 'source_hash' => sha1('متن پیشین'), 'origin' => MachineTranslation::ORIGIN_EDITED]);

        $this->run709()->assertSuccessful();

        $this->assertSame([], $this->translator->sent, 'what mt:export does not export is not sent');
        $this->assertSame('منظومة في النحو', $edited->fresh()->value);
        $this->assertSame(1, MachineTranslation::count());
    }

    public function test_a_faulty_answer_is_not_stored_and_counts_a_try(): void
    {
        $work = $this->work('رساله‌ای است در آداب کتابت.');
        $this->translator->answers['رساله‌ای است در آداب کتابت.'] = 'Hello world';

        $this->run709()->assertSuccessful();
        $this->assertSame(0, MachineTranslation::count());
        $failure = MachineTranslationFailure::first();
        $this->assertSame([MachineTranslations::hash($work->description), 'ar', 1, 'latin added'], [$failure->source_hash, $failure->locale, $failure->tries, $failure->reason]);

        // a refusal, a cut-off answer and an error of this text count too
        foreach ([new TranslationResult(null, 'refusal'), new TranslationResult('رسالة.', 'max_tokens'), new TranslationResult(null, 'error', error: 'API 400: x')] as $n => $result) {
            MachineTranslationFailure::query()->delete();
            $this->translator->answers['رساله‌ای است در آداب کتابت.'] = $result;
            $this->run709()->assertSuccessful();
            $this->assertSame(1, MachineTranslationFailure::first()->tries, "case {$n}");
            $this->assertSame(0, MachineTranslation::count());
        }

        // a second failure raises it; a good answer later clears it
        $this->run709()->assertSuccessful();
        $this->assertSame(2, MachineTranslationFailure::first()->tries);
        MachineTranslationFailure::first()->update(['tries' => 1]);
        $this->translator->answers['رساله‌ای است در آداب کتابت.'] = 'رسالة في آداب الكتابة.';
        $this->run709()->assertSuccessful();
        $this->assertSame(1, MachineTranslation::count());
        $this->assertSame(0, MachineTranslationFailure::count());
    }

    public function test_a_text_held_after_two_tries_is_not_sent(): void
    {
        $held = $this->work('رساله‌ای است در آداب کتابت.');
        $free = $this->work('شرحی است بر کافیه.');
        MachineTranslationFailure::create(['source_hash' => MachineTranslations::hash($held->description), 'locale' => 'ar', 'tries' => 2, 'reason' => 'x']);

        $this->run709()->expectsOutputToContain('held')->assertSuccessful();

        $this->assertSame(['شرحی است بر کافیه.'], array_column($this->translator->sent, 'text'));
        $this->assertSame(1, MachineTranslation::where('translatable_id', $free->id)->count());
        $this->assertSame(0, MachineTranslation::where('translatable_id', $held->id)->count());

        // its wording changed: it is a new text and goes again
        $held->update(['description' => 'رساله‌ای است دیگر.']);
        $this->run709()->assertSuccessful();
        $this->assertContains('رساله‌ای است دیگر.', array_column($this->translator->sent, 'text'));
    }

    public function test_the_cap_sends_only_the_limit_and_tells_the_admins_once(): void
    {
        Notification::fake();
        $admin = User::create(['name' => 'مدیر', 'email' => 'admin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        foreach (['الف', 'ب', 'ج'] as $letter) {
            $this->work("رساله‌ای است {$letter}.");
        }

        $this->run709(['--write' => true, '--limit' => 2])->assertSuccessful();

        $this->assertCount(2, $this->translator->sent);
        $this->assertSame(2, MachineTranslation::count());
        Notification::assertSentToTimes($admin, Notice::class, 1);
        Notification::assertSentTo($admin, Notice::class, fn (Notice $n) => $n->type() === 'system.mt_backlog' && str_contains($n->lines[0], '1'));

        // the rest goes the next night, and nothing is over the cap then
        Notification::fake();
        $this->run709(['--write' => true, '--limit' => 2])->assertSuccessful();
        $this->assertSame(3, MachineTranslation::count());
        Notification::assertNothingSent();
    }

    public function test_a_dry_run_sends_nothing(): void
    {
        Notification::fake();
        $this->work('رساله‌ای است در آداب کتابت.');

        $this->run709(['--limit' => 0])->expectsOutputToContain('dry run')->assertSuccessful();
        $this->run709([])->expectsOutputToContain('dry run')->assertSuccessful();

        $this->assertSame([], $this->translator->sent);
        $this->assertSame(0, MachineTranslation::count());
        Notification::assertNothingSent();
    }

    public function test_without_a_key_it_does_nothing(): void
    {
        config(['services.anthropic.key' => null]);
        $this->work('رساله‌ای است در آداب کتابت.');

        $this->run709()->expectsOutputToContain('no ANTHROPIC_API_KEY')->assertSuccessful();

        $this->assertSame([], $this->translator->sent);
        $this->assertSame(0, MachineTranslation::count());
    }

    public function test_a_general_error_stops_the_run_and_holds_no_text_back(): void
    {
        $this->work('رساله‌ای است در آداب کتابت.');
        $this->work('شرحی است بر کافیه.');
        $this->translator->unavailable = true;

        $this->run709()->assertFailed();

        $this->assertCount(1, $this->translator->sent, 'it stops at the first');
        $this->assertSame(0, MachineTranslationFailure::count());
        $this->assertSame(0, MachineTranslation::count());
    }

    public function test_it_selects_what_the_export_exports(): void
    {
        $this->work('رساله‌ای است در آداب کتابت.');
        $this->work('شرحی است بر کافیه.');
        $this->artisan('mt:export', ['--file' => $this->file])->assertSuccessful();
        $exported = array_column(array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", file_get_contents(base_path($this->file))))), 'text');

        $this->run709()->assertSuccessful();

        $this->assertEqualsCanonicalizing($exported, array_column($this->translator->sent, 'text'));
    }

    public function test_the_request_has_the_scripts_parameters(): void
    {
        $captured = [];
        $transporter = new class($captured) implements \Psr\Http\Client\ClientInterface
        {
            public function __construct(public array &$captured) {}

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->captured[] = ['uri' => (string) $request->getUri(), 'body' => json_decode((string) $request->getBody(), true), 'auth' => $request->getHeaderLine('authorization')];

                return new \GuzzleHttp\Psr7\Response(200, ['content-type' => 'application/json'], json_encode([
                    'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
                    'content' => [['type' => 'text', 'text' => json_encode(['works' => [['id' => '1', 'ar' => 'رسالة.']]], JSON_UNESCAPED_UNICODE)]],
                    'usage' => ['input_tokens' => 10, 'cache_read_input_tokens' => 4, 'cache_creation_input_tokens' => 2, 'output_tokens' => 7],
                ]));
            }
        };

        $result = (new ClaudeTranslator('k', $transporter))->translate(['title' => 'عنوان', 'text' => 'متن']);

        $this->assertSame(['رسالة.', 'end_turn', ['input' => 10, 'cache_read' => 4, 'cache_write' => 2, 'output' => 7]], [$result->value, $result->stopReason, $result->usage]);
        $request = $captured[0];
        $body = $request['body'];
        $this->assertStringEndsWith('/v1/messages', $request['uri']);
        $this->assertSame('Bearer k', $request['auth']);
        $this->assertSame(['claude-opus-5-5', 32000], [$body['model'], $body['max_tokens']]);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertSame(file_get_contents(resource_path('mt/prompt-fa-ar.txt')), $body['system'][0]['text']);
        $this->assertSame('low', $body['output_config']['effort']);
        $this->assertSame(['type' => 'json_schema', 'schema' => ClaudeTranslator::SCHEMA], $body['output_config']['format']);
        $this->assertSame('[{"id":"1","title":"عنوان","text":"متن"}]', $body['messages'][0]['content']);
        foreach (['thinking', 'temperature', 'top_p'] as $key) {
            $this->assertArrayNotHasKey($key, $body);
        }
    }
}

/** The translator of the tests: answers by text, remembers what it was sent */
class FakeTranslator implements Translator
{
    /** @var array<int, array<string, mixed>> */
    public array $sent = [];

    /** @var array<string, string|TranslationResult> */
    public array $answers = [];

    public bool $unavailable = false;

    public function translate(array $line): TranslationResult
    {
        $this->sent[] = $line;
        if ($this->unavailable) {
            throw new TranslatorUnavailable('AuthenticationException: invalid x-api-key');
        }
        $answer = $this->answers[$line['text']] ?? null;
        if ($answer instanceof TranslationResult) {
            return $answer;
        }
        // an Arabic that passes the checks: no digits, no Latin, no Persian function words
        return new TranslationResult($answer ?? 'ترجمة آلية.', 'end_turn', ['input' => 100, 'cache_read' => 50, 'cache_write' => 0, 'output' => 80]);
    }
}
