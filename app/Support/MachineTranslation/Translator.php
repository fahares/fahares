<?php

namespace App\Support\MachineTranslation;

/**
 * Sends one text to a language model (step 14.709). The only thing mt:translate needs from the outside, so that a test
 * binds a fake and never reaches the network.
 */
interface Translator
{
    /**
     * @param  array<string, mixed>  $line  a line of MachineTranslationQueue: {title?, author?, text, ...}
     *
     * @throws TranslatorUnavailable  when the failure would hit every text (sign-in, connection, limits, outage)
     */
    public function translate(array $line): TranslationResult;
}
