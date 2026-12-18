<?php

namespace App\Support;

/**
 * The two number series of the National Library in Tehran (step 14.416). Its older manuscripts are numbered twice
 * over, the Persian ones («ف») and the Arabic ones («ع») each from 1, and Fankha prints the number without the
 * letter: «2897» is an Arabic book of 137 leaves and «2897/1» to «2897/4» are the treatises of a Persian volume. What
 * tells them apart is the volume of the library's catalogue the entry cites («[ف: 13-418]»): volumes 1 to 6 describe
 * the Persian series (numbers 1 to 3083) and volumes 7 to 19 the Arabic one (1 to 4700). The language of the work
 * does not: the Arabic volumes hold Persian treatises and the Persian ones Arabic. Later numbers (volume 22, and the
 * copies cited from the library's database, «[رایانه]») are one series.
 *
 * A copy of the Arabic series takes the mark «ع» in its volume key («2897-ع», as «791-سنا» for the Senate), so the
 * two books of one number are two volumes. Since step 14.720 the mark is in the shelfmark itself, of both series
 * («2897-ع», «2897/1-ف»), as the library's catalogue prints it: fahares:melli-series-marks writes it where the volume
 * cited and the number agree (series()), and Manuscript::collectionKey reads it as any collection's mark. Fankha
 * prints the number bare, so a tool that compares a printed number with the shelfmark reads it through bare() or
 * forms(). Until a copy has the mark, the volume its text cites still gives the Arabic key.
 */
class MelliSeries
{
    /** The mark of the Arabic series in a volume key and beside a shown shelfmark. */
    public const ARABIC = 'ع';

    /** The mark of the Persian series. */
    public const PERSIAN = 'ف';

    /** The library. Its marks are read only for it: in Tehran University's central library «-ف» is a film («3810-ف»). */
    public const LIBRARY_SLUG = 'thran-mly-11';

    /** Whether a library id is the National Library in Tehran's (one query: callers ask once, not per copy). */
    public static function isLibrary(?int $libraryId): bool
    {
        return $libraryId !== null && \App\Models\Library::whereKey($libraryId)->where('slug', self::LIBRARY_SLUG)->exists();
    }

    /** The numbers each catalogue volume describes (catalog_volumes.manuscripts_range); volume 22 and later are one series. */
    public const RANGES = [1 => [1, 500], 2 => [501, 1000], 3 => [1001, 1500], 4 => [1501, 2000], 5 => [2001, 2500], 6 => [2501, 3083],
        7 => [1, 500], 8 => [501, 1000], 9 => [1001, 1500], 10 => [1501, 1975], 11 => [1976, 2300], 12 => [2301, 2600],
        13 => [2601, 2900], 14 => [2901, 3200], 15 => [3201, 3500], 16 => [3501, 3800], 17 => [3801, 4100], 18 => [4101, 4400], 19 => [4401, 4700]];

    /**
     * The series a copy's shelfmark should carry, «ف» or «ع», or null: the shelfmark is a bare number or a number with a
     * part («2897», «2897/1»), the text cites a volume of the catalogue, and the number is one that volume describes.
     */
    public static function series(?string $rawText, ?string $shelfmark): ?string
    {
        $volume = self::catalogueVolume($rawText);
        if ($volume === null || ! isset(self::RANGES[$volume]) || ! preg_match('~^(\d+)(?:\s*/\s*\d+)?$~', trim(strtr((string) $shelfmark, self::DIGITS)), $m)) {
            return null;
        }
        [$from, $to] = self::RANGES[$volume];

        return (int) $m[1] >= $from && (int) $m[1] <= $to ? ($volume >= self::ARABIC_VOLUMES[0] ? self::ARABIC : self::PERSIAN) : null;
    }

    /** The series mark a shelfmark carries at its end («2897/1-ف», «2897 ع»), or null. */
    public static function mark(?string $shelfmark): ?string
    {
        return preg_match('/\d\s*[-ـ]?\s*([فع])$/u', trim((string) $shelfmark), $m) ? $m[1] : null;
    }

    /** The shelfmark without its series mark, as Fankha prints it: «2897/1» for «2897/1-ف». */
    public static function bare(string $shelfmark): string
    {
        return self::mark($shelfmark) === null ? $shelfmark : rtrim(preg_replace('/\s*[-ـ]?\s*[فع]$/u', '', trim($shelfmark)));
    }

    /** A printed number given the series mark of a copy's present shelfmark: «2897/2» → «2897/2-ف» beside «2897/1-ف». */
    public static function carry(?string $present, string $printed): string
    {
        $mark = self::mark($present);

        return $mark !== null && self::mark($printed) === null && preg_match('/^[\d\/\s]+$/u', strtr($printed, self::DIGITS)) ? trim($printed) . '-' . $mark : $printed;
    }

    /** The stored forms a printed number may have: bare, or with either series mark. */
    public static function forms(string $printed): array
    {
        $bare = self::bare(trim($printed));

        return [$bare, $bare . '-' . self::PERSIAN, $bare . '-' . self::ARABIC];
    }

    /** The catalogue volumes that describe the Arabic series. */
    private const ARABIC_VOLUMES = [7, 19];

    /** No catalogue volume has a higher number: a higher first number is the page, printed before the volume («[ف: 596-6]»). */
    private const LAST_VOLUME = 30;

    private const DIGITS = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

    /** Whether a copy's Fankha text is of the National Library in Tehran and cites a catalogue volume of its Arabic series. */
    public static function arabic(?string $rawText): bool
    {
        $volume = self::catalogueVolume($rawText);

        return $volume !== null && $volume >= self::ARABIC_VOLUMES[0] && $volume <= self::ARABIC_VOLUMES[1];
    }

    /**
     * The volume of the National Library's catalogue a copy's text cites («[ف: 13-418]», «[ملی ایران: ف: 13 - 418]»),
     * null for a copy of another library or one that cites the library's database or a journal («[رایانه]», «[نشریه: …]»).
     */
    public static function catalogueVolume(?string $rawText): ?int
    {
        // «259. تهران؛ ملی؛ شماره نسخه: 2897»: the city and library open the first line
        if ($rawText === null || ! preg_match('/^[\s\d.\-]*تهران\s*؛\s*مل[یيى](?:\s+ایران)?\s*؛/u', $rawText)) {
            return null;
        }
        $text = strtr(preg_replace('/<!--.*?-->/su', ' ', $rawText), self::DIGITS);
        if (! preg_match('/\[\s*(?:ملی(?:\s+ایران)?\s*:?\s*)?ف\s*:\s*(\d+)\s*[-–—]?\s*(\d+)\s*\]\s*$/u', $text, $m)) {
            return null;
        }
        [$first, $second] = [(int) $m[1], (int) $m[2]];
        if ($first <= self::LAST_VOLUME) {
            return $first;
        }

        return $second <= self::LAST_VOLUME ? $second : null;
    }
}
