<?php

namespace App\Support;

use App\Models\Library;

/**
 * The libraries whose shelfmarks carry the mark of a number series that Fankha does not print, so that one number
 * names more than one book there:
 *
 * - the National Library in Tehran, «ف» and «ع» (MelliSeries, step 14.720): «2897-ع», «2897/1-ف»;
 * - the library of the Faculty of Theology of Tehran University, whose books stand in rows («ردیف») ب، ج and د, and
 *   some in none (step 14.754). Its catalogue (Hojjati, 1345) prints the row after the number: «ش ۲۱۰ج», «ش ۴مج ۱۵۵د»;
 *   the shelfmark keeps it the same way, «210ج», «155/4د».
 *
 * A tool that compares a printed number with a shelfmark reads the shelfmark through bare(), finds a printed number
 * among forms(), and writes one through carry(). The marks are read only for these libraries: elsewhere «-ف» is a film
 * (Tehran University's central library) and a closing letter may be part of the number.
 */
class SeriesMarks
{
    /** The library of the Faculty of Theology of Tehran University. */
    public const ROWS_LIBRARY_SLUG = 'thran-alhyat-40';

    /** Its rows. */
    public const ROWS = ['ب', 'ج', 'د'];

    /** Which kind of series marks a library's shelfmarks carry: 'melli', 'rows' or null (one query). */
    public static function kind(?int $libraryId): ?string
    {
        if ($libraryId === null) {
            return null;
        }

        return match (Library::whereKey($libraryId)->value('slug')) {
            MelliSeries::LIBRARY_SLUG => 'melli',
            self::ROWS_LIBRARY_SLUG => 'rows',
            default => null,
        };
    }

    /** The row letter of a shelfmark of the Faculty of Theology («210ج» → «ج»), or null. */
    public static function row(?string $shelfmark): ?string
    {
        return preg_match('/\d\s*[-ـ]?\s*([بجد])$/u', trim((string) $shelfmark), $m) ? $m[1] : null;
    }

    /** The shelfmark without its series mark, as Fankha prints it. */
    public static function bare(?string $kind, string $shelfmark): string
    {
        return match ($kind) {
            'melli' => MelliSeries::bare($shelfmark),
            'rows' => self::row($shelfmark) === null ? $shelfmark : rtrim(preg_replace('/\s*[-ـ]?\s*[بجد]$/u', '', trim($shelfmark))),
            default => $shelfmark,
        };
    }

    /** The forms a printed number may be stored in: bare, and with each mark. */
    public static function forms(?string $kind, string $printed): array
    {
        $bare = self::bare($kind, trim($printed));

        return match ($kind) {
            'melli' => MelliSeries::forms($printed),
            'rows' => array_merge([$bare], array_map(fn ($r) => $bare . $r, self::ROWS)),
            default => [trim($printed)],
        };
    }

    /** A printed number given the mark of a copy's present shelfmark: «210» → «210ج» beside «2100ج». */
    public static function carry(?string $kind, ?string $present, string $printed): string
    {
        if ($kind === 'melli') {
            return MelliSeries::carry($present, $printed);
        }
        $row = $kind === 'rows' ? self::row($present) : null;

        return $row !== null && self::row($printed) === null && preg_match('/^[\d\/\s۰-۹٠-٩]+$/u', $printed) ? trim($printed) . $row : $printed;
    }
}
