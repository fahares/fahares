<?php

namespace App\Suggestions;

use App\Models\FieldSuggestion;

/**
 * What came of the suggestions made from a reader's note (step 14.763, backlog item 205 part C), said beside the
 * note. A note is the reader's own opinion and stays whatever the reviewers decide; the line only says whether
 * Fahares took it into its data. Several suggestions from one note: the furthest-reaching outcome is said.
 */
final class NoteOutcomes
{
    // @i18n
    public const LABELS = [
        'adopted' => 'این تعلیق به اصلاح در فهارس انجامید.',
        'noted' => 'این تعلیق به‌عنوان نکتۀ پژوهشی در فهارس ثبت شد.',
        'alternative' => 'داوران فهارس این را به‌عنوان قول دیگر ثبت کردند.',
        'pending' => 'پیشنهاد اصلاحی برآمده از این تعلیق در دست داوری است.',
        'rejected' => 'داوران فهارس پیشنهاد برآمده از این تعلیق را تأیید نکردند.',
    ];

    private const ORDER = ['adopted', 'noted', 'alternative', 'pending', 'rejected'];

    /**
     * @param  iterable<int>  $noteIds
     * @return array<int, string> note id => a key of LABELS, for the notes that have a suggestion
     */
    public static function of(iterable $noteIds): array
    {
        $ids = array_values(array_unique(array_map('intval', is_array($noteIds) ? $noteIds : iterator_to_array($noteIds))));
        if (! $ids) {
            return [];
        }
        $out = [];
        foreach (FieldSuggestion::whereIn('payload->from_note', $ids)->get(['id', 'kind', 'status', 'standing', 'payload']) as $s) {
            $key = self::key($s);
            $note = (int) ($s->payload['from_note'] ?? 0);
            if ($key && (! isset($out[$note]) || array_search($key, self::ORDER, true) < array_search($out[$note], self::ORDER, true))) {
                $out[$note] = $key;
            }
        }

        return $out;
    }

    public static function label(?string $key): ?string
    {
        return $key ? __(self::LABELS[$key]) : null;
    }

    private static function key(FieldSuggestion $s): ?string
    {
        return match ($s->status) {
            'pending' => 'pending',
            'rejected' => 'rejected',
            'approved' => match (true) {
                $s->standing === 'alternative' => 'alternative',
                $s->kind === 'note' => 'noted',
                default => 'adopted',
            },
            // converted into another suggestion, or taken back by its writer: that one, if any, carries the note's id
            default => null,
        };
    }
}
