<?php

namespace App\Support\MachineTranslation;

/** What came back for one text of a batch: the Arabic (null when none), why the model stopped, the tokens, or an error of this text */
final class TranslationResult
{
    /**
     * Stop reasons of a request that has no answer through no fault of its text (it expired or was cancelled, or the
     * service itself failed on it): no try is counted, the text is simply pending again
     */
    public const NO_ANSWER = ['expired', 'canceled', 'transient'];

    /**
     * @param  array{input: int, cache_read: int, cache_write: int, output: int}  $usage
     */
    public function __construct(
        public readonly ?string $value,
        public readonly string $stopReason = 'end_turn',
        public readonly array $usage = ['input' => 0, 'cache_read' => 0, 'cache_write' => 0, 'output' => 0],
        public readonly ?string $error = null,
    ) {}

    public function hasNoAnswer(): bool
    {
        return in_array($this->stopReason, self::NO_ANSWER, true);
    }
}
