<?php

namespace Tests\Feature;

use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\Note;
use App\Models\NoteLink;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\Triage\ClaudeNoteTriager;
use App\Suggestions\Triage\NoteTriage;
use App\Suggestions\Triage\NoteTriager;
use Tests\TestCase;

/** A language model reads readers' published notes and drafts suggestions from them (step 14.760, backlog 205 part C). */
class NoteTriageTest extends TestCase
{
    private string $tag;

    private SourceVolume $volume;

    private Manuscript $copy;

    private Manuscript $other;

    /** What the fake model answers, and what it was asked */
    private array $answer = [];

    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = 'تریاژ' . random_int(10000, 99999);
        $source = Source::create(['code' => 'ntr-' . uniqid(), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => "فهرستوارۀ {$this->tag}", 'short_name' => "فت {$this->tag}", 'language' => 'fa', 'unit' => 'صفحه', 'volumes_count' => 1,
            'metadata' => ['images' => false]]);
        $this->volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3]);
        $work = Work::create(['primary_title' => "اثر {$this->tag}", 'clean_title' => 'اثر', 'slug' => 'ntr-' . uniqid()]);
        foreach (['copy' => "کاتب: محمد کتابدار، سنۀ ۱۲۰۵ {$this->tag}", 'other' => "کاتب: علی، سنۀ ۱۱۰۰ {$this->tag}"] as $name => $text) {
            $this->$name = Manuscript::create(['work_id' => $work->id, 'shelfmark' => (string) random_int(100, 999), 'sequence_number' => 1,
                'volume_number' => 1, 'page_start' => 1, 'scribe_name' => $name === 'copy' ? 'محمد کتابدار' : 'علی']);
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $this->$name->id, 'source_id' => $source->id,
                'source_volume_id' => $this->volume->id, 'volume_number' => 3, 'page_start' => 41, 'origin' => SourceEntry::ORIGIN_MATCH,
                'confidence' => 90, 'copy_text' => $text, 'text_status' => SourceEntry::TEXT_AUTO]);
        }
        $this->app->instance(NoteTriager::class, new class($this) implements NoteTriager
        {
            public function __construct(private NoteTriageTest $test) {}

            public function ask(array $context): array
            {
                return $this->test->fakeAsk($context);
            }
        });
        config(['services.anthropic.key' => 'test-key']);
    }

    public function fakeAsk(array $context): array
    {
        $this->asked[] = $context;

        return ['answer' => $this->answer ?: null, 'stop' => $this->answer ? 'end_turn' : 'refusal', 'usage' => ['input' => 10, 'cache_read' => 0, 'output' => 5]];
    }

    private function note(array $attributes = []): Note
    {
        $user = User::create(['name' => 'خوانندۀ ' . uniqid(), 'email' => 'ntr-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']);
        $note = Note::create($attributes + ['user_id' => $user->id, 'body' => "کاتب این نسخه ابوالقاسم است {$this->tag}",
            'public_status' => 'published', 'published_at' => now(), 'credit_name' => "نامدار {$this->tag}"]);
        NoteLink::create(['note_id' => $note->id, 'user_id' => $user->id, 'linkable_type' => SourceVolume::class, 'linkable_id' => $this->volume->id,
            'page' => 41, 'origin' => 'manual', 'title' => 'x', 'quote' => "محمد کتابدار، سنۀ ۱۲۰۵ {$this->tag}"]);

        return $note->fresh();
    }

    public function test_a_published_note_waits_and_its_context_puts_the_entry_with_the_quote_first(): void
    {
        $note = $this->note();
        $this->assertSame('pending', $note->triage);
        $this->assertNull($this->note(['public_status' => 'pending', 'published_at' => null])->triage);

        $context = NoteTriage::context($note);
        $this->assertSame('manuscript:' . $this->copy->id, $context['candidates'][0]['key']);
        $this->assertTrue($context['candidates'][0]['quote_in_entry']);
        $this->assertFalse($context['candidates'][1]['quote_in_entry']);
        $this->assertSame('محمد کتابدار', $context['candidates'][0]['fields']['scribe_name']['current']);
        $this->assertArrayNotHasKey('fankha_page', $context['candidates'][0]['fields']);
        $this->assertSame("محمد کتابدار، سنۀ ۱۲۰۵ {$this->tag}", $context['note']['quote']);
    }

    public function test_a_sure_proposal_becomes_a_pending_suggestion_by_the_writer_and_a_wrong_one_does_not(): void
    {
        $note = $this->note();
        $this->answer = ['verdict' => 'suggest', 'summary' => 'کاتب نادرست است.', 'proposals' => [
            ['record' => 'manuscript:' . $this->copy->id, 'field' => 'scribe_name', 'value' => 'ابوالقاسم', 'reason' => 'به گفتۀ تعلیق.'],
            // a record not among the candidates, a field outside the list, and the value it already has
            ['record' => 'manuscript:999999999', 'field' => 'scribe_name', 'value' => 'x', 'reason' => ''],
            ['record' => 'manuscript:' . $this->copy->id, 'field' => 'fankha_page', 'value' => 'x', 'reason' => ''],
            ['record' => 'manuscript:' . $this->other->id, 'field' => 'scribe_name', 'value' => 'علی', 'reason' => ''],
        ]];
        $this->artisan('notes:triage', ['--write' => true])->assertSuccessful();

        $note->refresh();
        $this->assertSame('suggested', $note->triage);
        $this->assertCount(3, $note->triage_result['refused']);
        $suggestion = FieldSuggestion::findOrFail($note->triage_result['suggestions'][0]);
        $this->assertSame(Manuscript::class, $suggestion->suggestable_type);
        $this->assertSame($this->copy->id, (int) $suggestion->suggestable_id);
        $this->assertSame(['pending', 'field', 'scribe_name', 'ابوالقاسم', 'محمد کتابدار'],
            [$suggestion->status, $suggestion->kind, $suggestion->field_name, $suggestion->suggested_value, $suggestion->current_value]);
        $this->assertSame([$note->user_id, "نامدار {$this->tag}", $note->id], [$suggestion->user_id, $suggestion->credit_name, $suggestion->payload['from_note']]);
        $this->assertStringContainsString($note->body, $suggestion->rationale_citation);
        $this->assertStringContainsString("فهرستوارۀ {$this->tag}", $suggestion->rationale_citation);
        // nothing applied
        $this->assertSame('محمد کتابدار', $this->copy->fresh()->scribe_name);

        // read again, the same proposal is not made twice
        $this->artisan('notes:triage', ['--write' => true, '--note' => $note->id])->assertSuccessful();
        $this->assertSame(1, FieldSuggestion::where('payload->from_note', $note->id)->count());
        $this->assertSame('unsure', $note->fresh()->triage);
    }

    public function test_none_unsure_and_failed_answers_and_the_dry_run(): void
    {
        $note = $this->note();
        $this->artisan('notes:triage')->assertSuccessful();
        $this->assertSame([], $this->asked);
        $this->assertSame('pending', $note->fresh()->triage);

        $this->answer = [];
        $this->artisan('notes:triage', ['--write' => true])->assertFailed();
        $this->assertSame('failed', $note->fresh()->triage);
        $this->assertSame('stop: refusal', $note->fresh()->triage_result['error']);

        $this->answer = ['verdict' => 'none', 'summary' => 'تنها توضیح است.', 'proposals' => []];
        $this->artisan('notes:triage', ['--write' => true, '--note' => $note->id])->assertSuccessful();
        $this->assertSame('none', $note->fresh()->triage);

        // an edit of the published note puts it back in the queue; its date on the contributions page is kept
        $updated = $note->fresh()->updated_at;
        $this->travel(5)->minutes();
        $this->artisan('notes:triage', ['--write' => true, '--note' => $note->id]);
        $this->assertEquals($updated, $note->fresh()->updated_at);
        $note->fresh()->update(['body' => "کاتب ابوالقاسم است، نه محمد {$this->tag}"]);
        $this->assertSame('pending', $note->fresh()->triage);

        // without a key nothing is asked
        config(['services.anthropic.key' => null]);
        $this->asked = [];
        $this->artisan('notes:triage', ['--write' => true])->assertSuccessful();
        $this->assertSame([], $this->asked);
    }

    public function test_existing_notes_are_queued_once_by_hand(): void
    {
        $note = $this->note();
        Note::whereKey($note->id)->toBase()->update(['triage' => null]);
        $this->artisan('notes:triage', ['--queue-existing' => true])->assertSuccessful();
        $this->assertNull($note->fresh()->triage);
        $this->artisan('notes:triage', ['--queue-existing' => true, '--write' => true])->assertSuccessful();
        $this->assertSame('pending', $note->fresh()->triage);
    }

    public function test_the_panel_shows_the_reading_and_a_reviewer_may_read_again_or_set_aside(): void
    {
        $note = $this->note();
        $this->answer = ['verdict' => 'unsure', 'summary' => "شاید کاتب دیگری باشد {$this->tag}.", 'proposals' => []];
        $this->artisan('notes:triage', ['--write' => true]);
        $admin = User::create(['name' => 'داور', 'email' => 'ntr-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);

        $this->actingAs($admin)->get(route('admin.notes.index', ['status' => 'published', 'triage' => 'unsure']))->assertOk()
            ->assertSee('data-review-note="' . $note->id . '"', false)
            ->assertSee('data-note-triage="unsure"', false)->assertSee("شاید کاتب دیگری باشد {$this->tag}.");
        $this->actingAs($admin)->post(route('admin.notes.triage', $note), ['action' => 'dismiss'])->assertRedirect();
        $this->assertSame('dismissed', $note->fresh()->triage);
        $this->actingAs($admin)->get(route('admin.notes.index', ['status' => 'published', 'triage' => 'unsure']))->assertOk()
            ->assertDontSee('data-review-note="' . $note->id . '"', false);
        $this->actingAs($admin)->post(route('admin.notes.triage', $note), ['action' => 'again']);
        $this->assertSame('pending', $note->fresh()->triage);
    }

    public function test_the_claude_triager_sends_the_schema_and_reads_the_answer(): void
    {
        $captured = new \ArrayObject;
        $transporter = new class($captured) implements \Psr\Http\Client\ClientInterface
        {
            public function __construct(private \ArrayObject $captured) {}

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->captured['body'] = json_decode((string) $request->getBody(), true);

                return new \GuzzleHttp\Psr7\Response(200, ['content-type' => 'application/json'], json_encode([
                    'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => ClaudeNoteTriager::MODEL, 'stop_reason' => 'end_turn',
                    'stop_sequence' => null, 'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
                    'content' => [['type' => 'text', 'text' => json_encode(['verdict' => 'none', 'summary' => 'خیر', 'proposals' => []], JSON_UNESCAPED_UNICODE)]],
                ], JSON_UNESCAPED_UNICODE));
            }
        };
        $reply = (new ClaudeNoteTriager('k', $transporter))->ask(['note' => ['body' => 'x'], 'candidates' => []]);

        $this->assertSame('none', $reply['answer']['verdict']);
        $this->assertSame(['input' => 100, 'cache_read' => 0, 'output' => 20], $reply['usage']);
        $body = $captured['body'];
        $this->assertSame(ClaudeNoteTriager::MODEL, $body['model']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertSame(['verdict', 'summary', 'proposals'], $body['output_config']['format']['schema']['required']);
        $this->assertSame('ephemeral', $body['system'][0]['cache_control']['type']);
        $this->assertArrayNotHasKey('thinking', $body);
    }
}
