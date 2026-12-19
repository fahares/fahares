<?php

namespace App\Suggestions\Triage;

use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use Psr\Http\Client\ClientInterface;

/**
 * notes:triage's model (step 14.760): one Messages request a note, a few a day, so no batch. The system prompt
 * (resources/notes/triage-prompt.txt) has a cache breakpoint; the answer is held to SCHEMA by structured output.
 * No `thinking`, `temperature` or `budget_tokens`: this model rejects them; `effort` sets how much it thinks.
 */
final class ClaudeNoteTriager implements NoteTriager
{
    public const MODEL = 'claude-opus-5-5';

    public const MAX_TOKENS = 16000;

    public const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'verdict' => ['type' => 'string', 'enum' => ['none', 'suggest', 'unsure']],
            'summary' => ['type' => 'string'],
            'proposals' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'record' => ['type' => 'string'],
                    // a field's new value, or a relation (step 14.764) with what the note says of its target
                    'kind' => ['type' => 'string', 'enum' => ['field', 'move_to_work', 'duplicate']],
                    'field' => ['type' => 'string'],
                    'value' => ['type' => 'string'],
                    'target_title' => ['type' => 'string'],
                    'target_author' => ['type' => 'string'],
                    'target_place' => ['type' => 'string'],
                    'target_shelfmark' => ['type' => 'string'],
                    'target_ref' => ['type' => 'string'],
                    'reason' => ['type' => 'string'],
                ],
                'required' => ['record', 'kind', 'field', 'value', 'target_title', 'target_author', 'target_place', 'target_shelfmark', 'target_ref', 'reason'],
                'additionalProperties' => false,
            ]],
        ],
        'required' => ['verdict', 'summary', 'proposals'],
        'additionalProperties' => false,
    ];

    private ?Client $client = null;

    /** @param  ClientInterface|null  $transporter  a PSR-18 client in place of the SDK's own (tests) */
    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly ?ClientInterface $transporter = null,
    ) {}

    public function ask(array $context): array
    {
        $message = $this->client()->messages->create(
            maxTokens: self::MAX_TOKENS,
            messages: [['role' => 'user', 'content' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]],
            model: self::MODEL,
            outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => self::SCHEMA]],
            system: [['type' => 'text', 'text' => self::prompt(), 'cacheControl' => ['type' => 'ephemeral']]],
        );
        $usage = [
            'input' => (int) $message->usage->inputTokens,
            'cache_read' => (int) ($message->usage->cacheReadInputTokens ?? 0),
            'output' => (int) $message->usage->outputTokens,
        ];
        // the stop reason is read before the content: a refusal or a cut-off answer is no answer
        $stop = (string) ($message->stopReason ?? 'none');
        if ($stop !== 'end_turn') {
            return ['answer' => null, 'stop' => $stop, 'usage' => $usage];
        }
        $text = '';
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $text .= $block->text;
            }
        }
        $answer = json_decode($text, true);

        return ['answer' => is_array($answer) ? $answer : null, 'stop' => $stop, 'usage' => $usage];
    }

    public static function prompt(): string
    {
        return file_get_contents(resource_path('notes/triage-prompt.txt'));
    }

    private function client(): Client
    {
        return $this->client ??= new Client(
            apiKey: $this->apiKey,
            // the SDK refuses a timeout together with a transporter of one's own
            requestOptions: $this->transporter ? ['maxRetries' => 2, 'transporter' => $this->transporter] : ['timeout' => 600.0, 'maxRetries' => 2],
        );
    }
}
