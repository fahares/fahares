<?php

namespace App\Suggestions;

use App\Models\FieldSuggestion;
use App\Models\Note;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\TextMark;
use App\Support\TextAnchor;
use Illuminate\Support\Facades\DB;

/**
 * Fahares' marks on the sources' text from the corrections of a record (step 14.762, backlog item 205 part D). A
 * suggestion adopted as a field's chosen value (`standing` adopted, applied) for one of FIELDS marks every entry of
 * that record in the sources, each decided on its own text:
 *  - the text says the old value: «اصلاح فهارس», on that piece;
 *  - it says the new one: no mark (the mistake was in entering the data);
 *  - it says neither: «افزودۀ فهارس», on the entry's head.
 * A copy's field marks only the copy's entries, a work's the work's, a person's the person's. The record's later
 * adopted correction of the field takes the marks' place; a rollback or a demotion removes them (sync() of the
 * suggestion). A correction that came from a reader's note leaves the text that note stands on unmarked.
 */
final class TextMarks
{
    /** The fields a source tells of: dates, scribe, author; not measures, folios, shelfmarks or transliterations */
    public const FIELDS = [
        'manuscript' => ['scribe_name', 'copy_date_raw'],
        'work' => ['author_name', 'composition_date_raw'],
        'person' => ['birth_year_hijri', 'death_year_hijri', 'life_dates_raw'],
    ];

    private const DATES = ['copy_date_raw', 'composition_date_raw', 'birth_year_hijri', 'death_year_hijri', 'life_dates_raw'];

    private const HEAD = 40;

    private const CONTEXT = 32;

    /** Makes or removes the suggestion's marks to match what it now is. Returns the number of marks it has. */
    public static function sync(?FieldSuggestion $suggestion): int
    {
        if (! $suggestion) {
            return 0;
        }

        return DB::transaction(function () use ($suggestion) {
            TextMark::where('field_suggestion_id', $suggestion->id)->delete();
            if (! self::marks($suggestion)) {
                return 0;
            }
            // the field's earlier corrections leave the text to this one
            TextMark::whereIn('field_suggestion_id', FieldSuggestion::where('suggestable_type', $suggestion->suggestable_type)
                ->where('suggestable_id', $suggestion->suggestable_id)->where('field_name', $suggestion->field_name)
                ->whereKeyNot($suggestion->id)->select('id'))->delete();

            $old = trim((string) $suggestion->current_value);
            $new = trim((string) ($suggestion->applied_value ?? $suggestion->suggested_value));
            $skip = self::noteQuote($suggestion);
            $made = 0;
            $entries = SourceEntry::where('citable_type', $suggestion->suggestable_type)->where('citable_id', $suggestion->suggestable_id)
                ->where('status', '!=', SourceEntry::STATUS_REJECTED)->orderBy('id')->get();
            foreach ($entries as $entry) {
                $text = self::textOf($entry);
                if (trim($text) === '' || ($skip !== '' && str_contains(TextAnchor::fold($text), $skip))) {
                    continue;
                }
                $mark = self::decide($suggestion->field_name, $old, $new, $text);
                if (! $mark || ! ($place = self::place($entry, $mark['quote']))) {
                    continue;
                }
                TextMark::create($place + $mark + [
                    'field_suggestion_id' => $suggestion->id, 'source_entry_id' => $entry->id, 'field_name' => $suggestion->field_name,
                    'old_value' => $old !== '' ? $old : null, 'new_value' => $new,
                ]);
                $made++;
            }

            return $made;
        });
    }

    /** Whether the suggestion is one that marks the sources. */
    public static function marks(FieldSuggestion $suggestion): bool
    {
        $type = SuggestionRegistry::typeKey((string) $suggestion->suggestable_type);

        return $suggestion->status === 'approved' && $suggestion->kind === 'field' && $suggestion->standing === 'adopted'
            && ! empty($suggestion->resolution['applied']) && empty($suggestion->resolution['cleared'])
            && in_array($suggestion->field_name, self::FIELDS[$type] ?? [], true)
            && trim((string) ($suggestion->applied_value ?? $suggestion->suggested_value)) !== '';
    }

    /**
     * The three cases for one entry's text: [kind, quote, prefix, suffix], or null when the text says the new value.
     *
     * @return array{kind: string, quote: string, prefix: ?string, suffix: ?string}|null
     */
    public static function decide(string $field, string $old, string $new, string $text): ?array
    {
        $atNew = self::find($field, $new, $old, $text);
        $atOld = $old !== '' ? self::find($field, $old, $new, $text) : null;
        // the new value inside the old one found («جهرمی» in «جهرمی کاشانی») is the old one
        if ($atNew && ! ($atOld && $atOld[0] <= $atNew[0] && $atOld[1] >= $atNew[1] && $atOld[1] - $atOld[0] > $atNew[1] - $atNew[0])) {
            return null;
        }
        if ($span = $atOld) {
            $folded = self::folded($text);
            [$start, $end] = $span;

            return ['kind' => TextMark::CORRECTED, 'quote' => mb_substr($text, $start, $end - $start),
                'prefix' => self::around($folded, $start, true), 'suffix' => self::around($folded, $end, false)];
        }
        $head = trim(mb_substr(preg_replace('/\s+/u', ' ', $text), 0, self::HEAD));
        // to a word's end
        $head = preg_replace('/\s+\S*$/u', '', $head) ?: $head;

        return ['kind' => TextMark::ADDED, 'quote' => $head, 'prefix' => null, 'suffix' => null];
    }

    /**
     * Where the value is in the text, as [start, end) in its letters; null when it is not. A date is found by its
     * years that the other value has not (a day or month changed alone: the value whole); a name by its letters.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function find(string $field, string $value, string $other, string $text): ?array
    {
        if (in_array($field, self::DATES, true)) {
            $years = array_diff(self::years($value), self::years($other));
            $digits = self::digits($text);
            foreach ($years as $year) {
                if (preg_match('/(?<!\d)' . $year . '(?!\d)/u', $digits, $m, PREG_OFFSET_CAPTURE)) {
                    $start = mb_strlen(substr($digits, 0, $m[0][1]));

                    return [$start, $start + mb_strlen($year)];
                }
            }
            if ($years) {
                return null;
            }
        }
        foreach (self::forms($value) as $q) {
            if ($span = self::letters($q, $text)) {
                return $span;
            }
        }

        return null;
    }

    /**
     * A name's folded forms to look for: whole, then its parts as a list writes it («بغدادی، محمد»: «بغدادی»), the
     * longest first, of at least five letters.
     *
     * @return list<string>
     */
    private static function forms(string $value): array
    {
        $parts = array_filter(array_map(fn ($p) => TextAnchor::fold($p), preg_split('/[،,]/u', $value)), fn ($p) => mb_strlen($p) >= 5);
        usort($parts, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return array_values(array_unique(array_filter([TextAnchor::fold($value), ...$parts])));
    }

    /** @return array{0: int, 1: int}|null where the folded letters are in the text */
    private static function letters(string $q, string $text): ?array
    {
        $map = [];
        $folded = '';
        foreach (mb_str_split($text) as $i => $char) {
            foreach (mb_str_split(TextAnchor::fold($char)) as $f) {
                $folded .= $f;
                $map[] = $i;
            }
        }
        $at = mb_strpos($folded, $q);

        return $at === false ? null : [$map[$at], $map[$at + mb_strlen($q) - 1] + 1];
    }

    /** @return list<string> the years (three or four digits) a value names */
    private static function years(string $value): array
    {
        preg_match_all('/(?<!\d)\d{3,4}(?!\d)/u', self::digits($value), $m);

        return array_values(array_unique($m[0]));
    }

    /** The text with every digit Latin, letter for letter */
    private static function digits(string $text): string
    {
        return strtr($text, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    /** @return list<array{0: string, 1: int}> each letter of the text folded, with its place in the text */
    private static function folded(string $text): array
    {
        $out = [];
        foreach (mb_str_split($text) as $i => $char) {
            foreach (mb_str_split(TextAnchor::fold($char)) as $f) {
                $out[] = [$f, $i];
            }
        }

        return $out;
    }

    /** The folded letters before or after a place, as the page's script keeps a note's prefix and suffix */
    private static function around(array $folded, int $at, bool $before): ?string
    {
        $letters = array_column(array_filter($folded, fn ($f) => $before ? $f[1] < $at : $f[1] >= $at), 0);
        $letters = $before ? array_slice($letters, -self::CONTEXT) : array_slice($letters, 0, self::CONTEXT);

        return $letters ? implode('', $letters) : null;
    }

    /** The text of the entry the record's page shows: a copy's own lines, or the entry's */
    public static function textOf(SourceEntry $entry): string
    {
        return (string) ($entry->citable_type === \App\Models\Manuscript::class
            ? ($entry->copy_text ?: $entry->entry_text) : ($entry->entry_text ?: $entry->copy_text));
    }

    /**
     * Where the mark is shown: the entry's own item, or the page of its volume whose text has the piece (the first
     * page when none has).
     *
     * @return array{linkable_type: string, linkable_id: int, page: int}|null
     */
    private static function place(SourceEntry $entry, string $quote): ?array
    {
        if ($entry->source_item_id) {
            return ['linkable_type' => SourceItem::class, 'linkable_id' => (int) $entry->source_item_id, 'page' => 0];
        }
        if (! $entry->source_volume_id || ! $entry->page_start) {
            return null;
        }
        $volume = SourceVolume::find($entry->source_volume_id);
        $last = min(max((int) $entry->page_start, (int) $entry->page_end), (int) $entry->page_start + 30);
        $q = TextAnchor::fold($quote);
        $page = (int) $entry->page_start;
        foreach ($volume ? range((int) $entry->page_start, $last) : [] as $p) {
            if ($q !== '' && str_contains(TextAnchor::fold(TextAnchor::textOf($volume, $p)), $q)) {
                $page = $p;
                break;
            }
        }

        return ['linkable_type' => SourceVolume::class, 'linkable_id' => (int) $entry->source_volume_id, 'page' => $page];
    }

    /** The folded piece of text the note a correction came from stands on ('' for none) */
    private static function noteQuote(FieldSuggestion $suggestion): string
    {
        $noteId = $suggestion->payload['from_note'] ?? null;

        return $noteId ? TextAnchor::fold(Note::find($noteId)?->links()->whereNotNull('quote')->value('quote')) : '';
    }
}
