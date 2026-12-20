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

        // read again, the same proposal is not made twice, even written with other digits and spaces (step 14.782)
        $this->answer['proposals'][0]['value'] = ' ابوالقاسم ';
        $this->artisan('notes:triage', ['--write' => true, '--note' => $note->id])->assertSuccessful();
        $this->assertSame(1, FieldSuggestion::where('payload->from_note', $note->id)->count());
        $this->assertSame('unsure', $note->fresh()->triage);
    }

    public function test_a_relation_is_proposed_only_when_its_target_is_one_record(): void
    {
        $author = "مؤلف {$this->tag}";
        $target = Work::create(['primary_title' => "نهایة الارب {$this->tag}", 'clean_title' => "نهایة الارب {$this->tag}", 'author_name' => $author, 'slug' => 'ntr-' . uniqid()]);
        $twin = Manuscript::create(['work_id' => $target->id, 'library' => "کتابخانۀ مجلس {$this->tag}", 'shelfmark' => '12362', 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
        $note = $this->note();
        $context = NoteTriage::context($note);
        $this->assertSame(['move_to_work', 'duplicate'], array_keys($context['candidates'][0]['relations']));
        $this->assertSame("اثر {$this->tag}", $context['candidates'][0]['relations']['move_to_work']['current']);

        $key = 'manuscript:' . $this->copy->id;
        $blank = ['field' => '', 'value' => '', 'target_title' => '', 'target_author' => '', 'target_place' => '', 'target_shelfmark' => '', 'target_ref' => ''];
        $this->answer = ['verdict' => 'suggest', 'summary' => 'نسخه از اثر دیگری است.', 'proposals' => [
            ['record' => $key, 'kind' => 'move_to_work', 'target_title' => "نهایة الارب {$this->tag}", 'target_author' => $author, 'reason' => 'به گفتۀ تعلیق.'] + $blank,
            ['record' => $key, 'kind' => 'duplicate', 'target_place' => "مجلس {$this->tag}", 'target_shelfmark' => '۱۲۳۶۲', 'reason' => 'همان نسخه.'] + $blank,
            // a relation outside the list
            ['record' => $key, 'kind' => 'author_is', 'reason' => ''] + $blank,
        ]];
        $this->artisan('notes:triage', ['--write' => true])->assertSuccessful();
        $made = FieldSuggestion::where('payload->from_note', $note->id)->get()->keyBy('field_name');
        $this->assertSame(['relation', 'pending', $target->id], [$made['move_to_work']->kind, $made['move_to_work']->status, (int) $made['move_to_work']->payload['target_id']]);
        $this->assertSame($twin->id, (int) $made['duplicate']->payload['target_id']);
        $this->assertCount(1, $note->fresh()->triage_result['refused']);
        $this->assertSame($this->copy->work_id, $this->copy->fresh()->work_id);

        // two works answer the title: no suggestion, the reviewer is shown both
        Work::create(['primary_title' => "شرح الوقایه {$this->tag}", 'clean_title' => 'شرح', 'author_name' => 'الف', 'slug' => 'ntr-' . uniqid()]);
        Work::create(['primary_title' => "شرح الوقایه {$this->tag}", 'clean_title' => 'شرح', 'author_name' => 'ب', 'slug' => 'ntr-' . uniqid()]);
        $second = $this->note();
        $this->answer = ['verdict' => 'suggest', 'summary' => 'از شرح الوقایه است.', 'proposals' => [
            ['record' => $key, 'kind' => 'move_to_work', 'target_title' => "شرح الوقایه {$this->tag}", 'reason' => 'به گفتۀ تعلیق.'] + $blank,
        ]];
        $this->artisan('notes:triage', ['--write' => true, '--note' => $second->id])->assertSuccessful();
        $second->refresh();
        $this->assertSame('unsure', $second->triage);
        $this->assertCount(2, $second->triage_result['targets'][0]);
        $this->assertSame(0, FieldSuggestion::where('payload->from_note', $second->id)->count());
        $reviewer = User::create(['name' => 'داور', 'email' => 'ntr-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($reviewer)->get(route('admin.notes.index', ['status' => 'published', 'triage' => 'unsure']))->assertOk()
            ->assertSee('data-triage-targets', false)->assertSee("شرح الوقایه {$this->tag}");
    }

    public function test_beside_the_note_what_came_of_its_suggestion(): void
    {
        $note = $this->note(['title' => "کاتب {$this->tag}"]);
        $this->assertSame([], \App\Suggestions\NoteOutcomes::of([$note->id]));
        $s = FieldSuggestion::create(['suggestable_type' => Manuscript::class, 'suggestable_id' => $this->copy->id, 'kind' => 'field', 'field_name' => 'scribe_name',
            'suggested_value' => 'ابوالقاسم', 'status' => 'pending', 'guest_name' => 'x', 'payload' => ['from_note' => $note->id]]);
        $this->assertSame([$note->id => 'pending'], \App\Suggestions\NoteOutcomes::of([$note->id]));
        \Illuminate\Support\Facades\DB::table('source_pages')->insert(['source_volume_id' => $this->volume->id, 'page' => 41,
            'text' => "کاتب: محمد کتابدار، سنۀ ۱۲۰۵ {$this->tag}"]);
        $page = route('source-pages.show', [$this->volume->source->code, 3, 41]);
        $this->get($page)->assertOk()->assertSee('در دست داوری است');

        // not approved: the note stays, and says so
        $s->update(['status' => 'rejected']);
        $this->get($page)->assertSee("کاتب این نسخه ابوالقاسم است {$this->tag}")->assertSee('پیشنهاد برآمده از این تعلیق را تأیید نکردند');
        $this->get(route('manuscripts.show', $this->copy))->assertSee('data-note-outcome="rejected"', false);
        $this->get(route('contributions.index', ['kind' => 'text']))->assertSee('data-note-outcome="rejected"', false);

        // an adopted one outweighs another that was not
        FieldSuggestion::create(['suggestable_type' => Manuscript::class, 'suggestable_id' => $this->copy->id, 'kind' => 'field', 'field_name' => 'copy_date_raw',
            'suggested_value' => '1206', 'status' => 'approved', 'standing' => 'adopted', 'guest_name' => 'x', 'payload' => ['from_note' => $note->id]]);
        $this->assertSame([$note->id => 'adopted'], \App\Suggestions\NoteOutcomes::of([$note->id]));
        $this->get($page)->assertSee('این تعلیق به اصلاح در فهارس انجامید');
    }

    public function test_a_fankha_page_gives_the_work_by_a_word_of_its_title_and_the_own_work_is_already_so(): void
    {
        $fankha = Source::firstOrCreate(['code' => 'fankha'], ['kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 1, 'title' => 'فنخا', 'unit' => 'صفحه', 'volumes_count' => 45]);
        $works = [];
        foreach (['عبدالرزاق کاشی' => 'القضاء و القدر', 'جرجانی، علی بن محمد' => 'القضاء و القدر', 'پورونی' => 'رسالة فی الجبر'] as $author => $title) {
            $works[$author] = Work::create(['primary_title' => $title, 'clean_title' => $title, 'author_name' => $author, 'slug' => 'ntr-' . uniqid()]);
            SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $works[$author]->id, 'source_id' => $fankha->id, 'volume_number' => 25,
                'page_start' => 339, 'page_end' => 340, 'origin' => SourceEntry::ORIGIN_MATCH, 'confidence' => 90]);
        }
        $note = $this->note();
        $key = 'manuscript:' . $this->copy->id;
        $move = ['record' => $key, 'kind' => 'move_to_work', 'field' => '', 'value' => '', 'target_title' => 'رسالة فی القدر', 'target_author' => 'میرشریف جرجانی',
            'target_place' => '', 'target_shelfmark' => '', 'target_ref' => 'فنخا ج ۲۵ ص ۳۳۹', 'reason' => 'آغاز و انجام همان است.'];
        $this->answer = ['verdict' => 'suggest', 'summary' => 'از رسالۀ جرجانی است.', 'proposals' => [$move]];
        $this->artisan('notes:triage', ['--write' => true])->assertSuccessful();
        $made = FieldSuggestion::where('payload->from_note', $note->id)->sole();
        $this->assertSame($works['جرجانی، علی بن محمد']->id, (int) $made->payload['target_id']);

        // the copy already is of that work: nothing to suggest, and the note needs no reviewer
        $this->copy->update(['work_id' => $works['جرجانی، علی بن محمد']->id]);
        $second = $this->note();
        $this->artisan('notes:triage', ['--write' => true, '--note' => $second->id])->assertSuccessful();
        $this->assertSame('none', $second->fresh()->triage);
        $this->assertSame(0, FieldSuggestion::where('payload->from_note', $second->id)->count());
    }

    public function test_an_empty_value_asks_for_the_field_to_be_emptied(): void
    {
        $this->copy->update(['copy_place' => 'اصفهان']);
        $note = $this->note();
        $field = ['record' => 'manuscript:' . $this->copy->id, 'kind' => 'field', 'value' => '', 'target_title' => '', 'target_author' => '',
            'target_place' => '', 'target_shelfmark' => '', 'target_ref' => '', 'reason' => 'محل کتابت از نسخۀ دیگر است.'];
        $this->answer = ['verdict' => 'suggest', 'summary' => 'محل کتابت نادرست است.', 'proposals' => [$field + ['field' => 'copy_place'], $field + ['field' => 'dimensions']]];
        $this->artisan('notes:triage', ['--write' => true])->assertSuccessful();
        $made = FieldSuggestion::where('payload->from_note', $note->id)->sole();
        // a value the record has, written with other digits, is not a correction
        $this->copy->update(['copy_place' => 'اصفهان، 1205']);
        $again = $this->note();
        $this->answer['proposals'] = [['field' => 'copy_place', 'value' => 'اصفهان ۱۲۰۵'] + $field];
        $this->artisan('notes:triage', ['--write' => true, '--note' => $again->id])->assertSuccessful();
        $this->assertSame('none', $again->fresh()->triage);
        $this->assertSame(['copy_place', '', true], [$made->field_name, (string) $made->suggested_value, (bool) $made->payload['clear']]);
        // dimensions is empty already
        $this->assertStringEndsWith(NoteTriage::ALREADY, $note->fresh()->triage_result['refused'][0]);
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
