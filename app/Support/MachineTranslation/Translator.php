<?php

namespace App\Support\MachineTranslation;

/**
 * The language model mt:translate sends the long texts to (step 14.709), through the Message Batches API: a night's
 * texts go as one batch, and the answers are read when the batch has ended. The only thing the command needs from the
 * outside, so that a test binds a fake and never reaches the network.
 */
interface Translator
{
    public const IN_PROGRESS = 'in_progress';

    public const ENDED = 'ended';

    /** The API no longer knows the batch */
    public const GONE = 'gone';

    /**
     * Sends the texts as one batch.
     *
     * @param  array<string, array<string, mixed>>  $lines  by custom_id (1-64 of [a-zA-Z0-9_-]); a line of
     *                                                      MachineTranslationQueue: {title?, author?, text, ...}
     * @return string the batch id
     *
     * @throws TranslatorUnavailable  when the failure would hit every text (sign-in, connection, limits, outage)
     */
    public function submit(array $lines): string;

    /**
     * @return string IN_PROGRESS, ENDED or GONE
     *
     * @throws TranslatorUnavailable
     */
    public function status(string $batchId): string;

    /**
     * The answers of an ended batch.
     *
     * @return iterable<string, TranslationResult>  by custom_id
     *
     * @throws TranslatorUnavailable
     */
    public function results(string $batchId): iterable;
}
