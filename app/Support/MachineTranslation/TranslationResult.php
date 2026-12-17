<?php

namespace App\Support\MachineTranslation;

/** What came back for one text: the Arabic (null when none), why the model stopped, the tokens, or an error of this text */
final class TranslationResult
{
    /**
     * @param  array{input: int, cache_read: int, cache_write: int, output: int}  $usage
     */
    public function __construct(
        public readonly ?string $value,
        public readonly string $stopReason = 'end_turn',
        public readonly array $usage = ['input' => 0, 'cache_read' => 0, 'cache_write' => 0, 'output' => 0],
        public readonly ?string $error = null,
    ) {}
}
