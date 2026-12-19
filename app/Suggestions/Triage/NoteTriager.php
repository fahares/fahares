<?php

namespace App\Suggestions\Triage;

/**
 * The language model notes:triage asks about one reader's note (step 14.760): it gets the note and the records whose
 * entries stand on that text, and answers whether the note shows a mistake in one of their fields. Tests bind a fake.
 */
interface NoteTriager
{
    /**
     * @param  array  $context  NoteTriage::context(): the note and its candidate records
     * @return array{answer: ?array, stop: string, usage: array<string, int>}  answer: the JSON of TriageSchema, null on a failure
     */
    public function ask(array $context): array;
}
