<?php

namespace App\Support\MachineTranslation;

/**
 * Why a translation is not taken (step 14.709): a faithful port of faults() in scripts/dev/mt-translate, which has the
 * same checks. A translation is taken only if its text came back and is not empty; the answer ended normally; every
 * quotation of 25 letters or more in «» is in it letter for letter (ي and ك allowed, for titles); it holds no number
 * of three digits or more that the text does not, and none of the text's is missing; it has no Arabic-Indic digit or
 * Latin word the text has not; no run of Persian words stands outside its quotations; and its length is within reason.
 */
final class TranslationCheck
{
    private const QUOTE = '/«([^«»]{25,})»/u';

    // the class holds a ZWNJ (U+200C) as the script's does
    private const PERSIAN_WORDS = '/(?<![\w‌])(است|که|را|می‌\S+|این|آن|از|برای|شده|کرده|نیز|یا)(?![\w‌])/u';

    public static function norm(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace(['ي', 'ك', 'ى', 'ة'], ['ی', 'ک', 'ی', 'ه'], $text)));
    }

    public static function outsideQuotes(string $text): string
    {
        return preg_replace('/«[^«»]*»|"[^"]*"/u', ' ', $text);
    }

    /** @return list<string> empty when the translation passes */
    public static function faults(string $fa, mixed $ar, string $stop = 'end_turn'): array
    {
        if (! is_string($ar) || trim($ar) === '') {
            return ['missing'];
        }
        $found = [];
        if ($stop !== 'end_turn') {
            $found[] = "stop:{$stop}";
        }
        preg_match_all(self::QUOTE, $fa, $quotes);
        foreach ($quotes[1] as $quote) {
            if (! str_contains(self::norm($ar), self::norm($quote))) {
                $found[] = 'quote changed: ' . mb_substr($quote, 0, 40);
            }
        }
        $longFa = self::longNumbers($fa);
        $longAr = self::longNumbers($ar);
        if ($longFa !== $longAr) {
            $found[] = sprintf('numbers: -%s +%s', implode(',', array_slice(self::surplus($longFa, $longAr), 0, 5)),
                implode(',', array_slice(self::surplus($longAr, $longFa), 0, 5)));
        }
        if (array_diff(self::all('/\d+/u', $ar), self::all('/\d+/u', $fa)) !== []) {
            $found[] = 'number added';
        }
        if (preg_match('/[٠-٩]/u', $ar) && ! preg_match('/[٠-٩]/u', $fa)) {
            $found[] = 'arabic-indic digits';
        }
        if (array_diff(self::all('/[A-Za-z]{3,}/u', $ar), self::all('/[A-Za-z]{3,}/u', $fa)) !== []) {
            $found[] = 'latin added';
        }
        $left = preg_match_all(self::PERSIAN_WORDS, self::outsideQuotes($ar));
        if ($left >= 3 && $left > preg_match_all(self::PERSIAN_WORDS, self::outsideQuotes($fa)) / 4) {
            $found[] = "persian outside quotes: {$left} words";
        }
        $ratio = mb_strlen($ar) / max(mb_strlen($fa), 1);
        if (mb_strlen($fa) >= 60 && ! ($ratio >= 0.5 && $ratio <= 2)) {
            $found[] = sprintf('length ratio %.2f', $ratio);
        }

        return $found;
    }

    /** @return list<string> */
    private static function all(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $m);

        return array_map('strval', array_values(array_unique($m[0])));
    }

    /** The numbers of three digits or more with how many times each stands (a Counter) */
    private static function longNumbers(string $text): array
    {
        preg_match_all('/\d+/u', $text, $m);
        $counts = [];
        foreach ($m[0] as $number) {
            if (mb_strlen($number) >= 3) {
                $counts[$number] = ($counts[$number] ?? 0) + 1;
            }
        }
        ksort($counts, SORT_STRING);

        return $counts;
    }

    /** @return list<string> the numbers of $a that $b has fewer times (Counter subtraction), sorted */
    private static function surplus(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $number => $n) {
            for ($i = 0; $i < $n - ($b[$number] ?? 0); $i++) {
                $out[] = (string) $number;
            }
        }
        sort($out, SORT_STRING);

        return $out;
    }
}
