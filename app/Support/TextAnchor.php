<?php

namespace App\Support;

use App\Models\SourceItem;
use App\Models\SourcePage;
use App\Models\SourceVolume;
use Illuminate\Database\Eloquent\Model;

/**
 * A piece of a source's text, held by its words rather than by its place (step 14.570, backlog item 118): the quote,
 * with up to 32 letters before and after it. Text is compared in a folded form that keeps only letters and digits:
 * «ي/ى» as «ی», «ك» as «ک», «أ إ آ ٱ» as «ا», «ة ۀ» as «ه», Persian and Arabic digits as Latin, and marks,
 * tatweel, spaces, ZWNJ and punctuation dropped. So a page shown with Persian digits and links still finds a quote
 * taken from it, and a re-imported text keeps it while its words stay. The page's script
 * (`resources/js/text-anchor.js`) folds the same way; keep the two alike.
 */
class TextAnchor
{
    public const QUOTE_MAX = 1000;

    public const CONTEXT = 32;

    private const MAP = [
        'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ۀ' => 'ه',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    public static function fold(?string $text): string
    {
        $text = strtr(mb_strtolower((string) $text), self::MAP);

        return (string) preg_replace('/[^\p{L}\p{N}]|\x{0640}|\p{Lm}/u', '', $text);
    }

    /** The least likeness (bigram Dice) of a stretch of text to a changed quote, and the least quote it is tried for. */
    public const LIKENESS = 0.75;

    public const FUZZY_MIN = 12;

    /** Whether the quote is in the text, as it was or a little changed (step 14.589). */
    public static function found(string $quote, ?string $text, ?string $prefix = null, ?string $suffix = null): bool
    {
        return self::locate($quote, $text, $prefix, $suffix) !== null;
    }

    /**
     * Where the quote is in the folded text, as [start, end) in folded letters; null when it is not. Three tries,
     * as the page's script makes them (step 14.589, backlog item 118):
     *  1. the quote itself, at the place whose letters before and after match the prefix and suffix best;
     *  2. what lies between the prefix and the suffix, when both are found and the stretch is about the quote's length;
     *  3. the stretch of the quote's length most like it, by bigram Dice, if at least LIKENESS.
     */
    public static function locate(string $quote, ?string $text, ?string $prefix = null, ?string $suffix = null): ?array
    {
        $q = mb_str_split(self::fold($quote));
        $t = mb_str_split(self::fold($text));
        $n = count($q);
        if ($n === 0 || ! $t) {
            return null;
        }
        $pre = mb_str_split((string) $prefix);
        $suf = mb_str_split((string) $suffix);
        $qs = implode('', $q);
        $ts = implode('', $t);

        // 1. the quote as it was
        $best = null;
        $score = -1;
        for ($i = mb_strpos($ts, $qs); $i !== false; $i = mb_strpos($ts, $qs, $i + 1)) {
            $s = self::common(array_slice($t, max(0, $i - self::CONTEXT), min($i, self::CONTEXT)), $pre, true)
                + self::common(array_slice($t, $i + $n, self::CONTEXT), $suf, false);
            if ($s > $score) {
                [$score, $best] = [$s, $i];
            }
        }
        if ($best !== null) {
            return [$best, $best + $n];
        }

        // 2. between the prefix and the suffix
        if (count($pre) >= 8 && count($suf) >= 8) {
            $ps = implode('', $pre);
            $ss = implode('', $suf);
            for ($i = mb_strpos($ts, $ps); $i !== false; $i = mb_strpos($ts, $ps, $i + 1)) {
                $from = $i + count($pre);
                $j = mb_strpos($ts, $ss, $from);
                if ($j !== false && $j - $from >= $n / 2 && $j - $from <= $n * 1.5) {
                    return [$from, $j];
                }
            }
        }

        // 3. the likest stretch
        if ($n < self::FUZZY_MIN || count($t) < $n / 2) {
            return null;
        }
        $want = self::bigrams($q);
        $like = fn (int $at) => self::dice($want, self::bigrams(array_slice($t, $at, $n)));
        $step = max(1, intdiv($n, 10));
        $last = max(0, count($t) - $n);
        [$bestAt, $bestLike] = [0, -1.0];
        for ($at = 0; $at <= $last; $at += $step) {
            if (($l = $like($at)) > $bestLike) {
                [$bestAt, $bestLike] = [$at, $l];
            }
        }
        for ($at = max(0, $bestAt - $step); $at <= min($last, $bestAt + $step); $at++) {
            if (($l = $like($at)) > $bestLike) {
                [$bestAt, $bestLike] = [$at, $l];
            }
        }

        return $bestLike >= self::LIKENESS ? [$bestAt, min(count($t), $bestAt + $n)] : null;
    }

    private static function common(array $a, array $b, bool $fromEnd): int
    {
        $k = 0;
        $la = count($a);
        $lb = count($b);
        while ($k < $la && $k < $lb && ($fromEnd ? $a[$la - 1 - $k] === $b[$lb - 1 - $k] : $a[$k] === $b[$k])) {
            $k++;
        }

        return $k;
    }

    /** @return array<string, int> */
    private static function bigrams(array $chars): array
    {
        $out = [];
        for ($i = 0, $m = count($chars) - 1; $i < $m; $i++) {
            $g = $chars[$i] . $chars[$i + 1];
            $out[$g] = ($out[$g] ?? 0) + 1;
        }

        return $out;
    }

    private static function dice(array $a, array $b): float
    {
        $total = array_sum($a) + array_sum($b);
        if ($total === 0) {
            return 0.0;
        }
        $both = 0;
        foreach ($a as $g => $c) {
            $both += min($c, $b[$g] ?? 0);
        }

        return 2 * $both / $total;
    }

    /** The text a note on a source page or entry is anchored in; null when the site has none to check against. */
    public static function textOf(?Model $record, int $page = 0): ?string
    {
        return match (true) {
            $record instanceof SourceVolume && $page > 0 => SourcePage::where('source_volume_id', $record->id)->where('page', $page)->value('text')
                // a page without its own text shows its entries' texts
                ?? (SourceItem::where('source_volume_id', $record->id)->where('page_start', '<=', $page)->where('page_end', '>=', $page)->pluck('text')->implode("\n") ?: null),
            $record instanceof SourceItem => $record->text,
            default => null,
        };
    }
}
