<?php

namespace App\Support\MachineTranslation;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\ContentTooLargeException;
use Anthropic\Core\Exceptions\UnprocessableEntityException;
use Anthropic\Messages\Message;
use Anthropic\Messages\TextBlock;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * mt:translate's translator: one text in one request to the Messages API, with the same parameters as params() in
 * scripts/dev/mt-translate (MT_GROUP_ITEMS=1): model, max_tokens, the system prompt (resources/mt/prompt-fa-ar.txt)
 * with a cache breakpoint, `effort: low` and a JSON schema for the answer. No `thinking`, `temperature`, `top_p` or
 * `budget_tokens`: this model rejects them.
 */
final class ClaudeTranslator implements Translator
{
    public const MODEL = 'claude-opus-5-5';

    /** Written with every translation, as PROMPT in scripts/dev/mt-translate */
    public const PROMPT = 'fa-ar-2';

    public const MAX_TOKENS = 32000;

    public const SCHEMA = [
        'type' => 'object',
        'properties' => ['works' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'string'], 'ar' => ['type' => 'string']],
            'required' => ['id', 'ar'],
            'additionalProperties' => false,
        ]]],
        'required' => ['works'],
        'additionalProperties' => false,
    ];

    private ?Client $client = null;

    /** @param  ClientInterface|null  $transporter  a PSR-18 client in place of the SDK's own (tests) */
    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly ?ClientInterface $transporter = null,
    ) {}

    public function translate(array $line): TranslationResult
    {
        try {
            $message = $this->client()->messages->create(
                maxTokens: self::MAX_TOKENS,
                messages: [['role' => 'user', 'content' => self::userMessage($line)]],
                model: self::MODEL,
                outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => self::SCHEMA]],
                system: [['type' => 'text', 'text' => self::prompt(), 'cacheControl' => ['type' => 'ephemeral']]],
            );
        } catch (BadRequestException|UnprocessableEntityException|ContentTooLargeException $e) {
            // the request itself was refused: another text may well pass
            return new TranslationResult(null, 'error', error: 'API ' . $e->status . ': ' . mb_substr($e->getMessage(), 0, 150));
        } catch (APIException $e) {
            // sign-in, permission, billing, limits, outage, connection: every text would meet the same
            throw new TranslatorUnavailable(class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200), 0, $e);
        } catch (Throwable $e) {
            throw new TranslatorUnavailable(class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200), 0, $e);
        }

        return self::result($message);
    }

    /** The user message of one text: the JSON list the script builds, with one work whose id is "1" */
    public static function userMessage(array $line): string
    {
        $work = ['id' => '1'];
        foreach (['title', 'author'] as $key) {
            if (! empty($line[$key])) {
                $work[$key] = $line[$key];
            }
        }
        $work['text'] = $line['text'];

        return json_encode([$work], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function prompt(): string
    {
        return file_get_contents(resource_path('mt/prompt-fa-ar.txt'));
    }

    /** The stop reason is read before the content: a refusal or a cut-off answer is a failure of this text */
    private static function result(Message $message): TranslationResult
    {
        $usage = [
            'input' => (int) $message->usage->inputTokens,
            'cache_read' => (int) ($message->usage->cacheReadInputTokens ?? 0),
            'cache_write' => (int) ($message->usage->cacheCreationInputTokens ?? 0),
            'output' => (int) $message->usage->outputTokens,
        ];
        $stop = (string) ($message->stopReason ?? 'none');
        if ($stop !== 'end_turn') {
            return new TranslationResult(null, $stop, $usage);
        }
        $text = '';
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock) {
                $text .= $block->text;
            }
        }
        $value = null;
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            foreach ((array) ($decoded['works'] ?? []) as $work) {
                if (is_array($work) && ($work['id'] ?? null) === '1' && is_string($work['ar'] ?? null)) {
                    $value = $work['ar'];
                }
            }
        }

        return new TranslationResult($value, $stop, $usage);
    }

    private function client(): Client
    {
        return $this->client ??= new Client(
            apiKey: $this->apiKey,
            // the SDK refuses a timeout together with a transporter of one's own (set it there)
            requestOptions: $this->transporter ? ['maxRetries' => 2, 'transporter' => $this->transporter] : ['timeout' => 600.0, 'maxRetries' => 2],
        );
    }
}
