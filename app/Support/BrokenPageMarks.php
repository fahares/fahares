<?php

namespace App\Support;

/**
 * Noor's marks written without their signs (step 14.835). scripts/sources/noor_reference_books.py had empty strings for
 * U+E020, U+E021 and U+E022, so the page texts of its books hold the bare kind glued to the words: «ayah 49:10إِنَّمَا
 * اَلْمُؤْمِنُونَ إِخْوَةٌ و», «شيعةlatin Chieista», «hadithعن الصادق». The signs are put back where the text itself tells
 * where the passage ends: Noor writes a verse with its vowels, unlike what is around it, and a Latin passage ends where
 * the Arabic letters go on. Nothing tells the end of a hadith: its bare word is taken out.
 */
class BrokenPageMarks
{
    /** A short vowel, tanwin, sukun or small alif; a shadda alone is also written in plain prose («عزّ و جلّ») */
    private const VOWEL = '/[\x{064B}-\x{0650}\x{0652}\x{0653}\x{0670}]/u';

    private const PAIRS = ['(' => ')', '«' => '»', '[' => ']', '"' => '"'];

    /** @return array{0: string, 1: array<string, int>} the text, and how many of each kind were set or taken out */
    public static function restore(string $text): array
    {
        $done = ['ayah' => 0, 'ayah_out' => 0, 'latin' => 0, 'latin_out' => 0, 'hadith_out' => 0];
        // a mark with its signs, and the text it holds, is left
        $bare = fn (string $kind) => '(?<![\x{E020}])' . $kind;

        // the word alone on its line goes with the line; glued before a verse's mark it goes too
        $text = preg_replace('/(?<![\x{E020}\p{Latin}])hadith(?:\n|(?= *(?:ayah \d+:\d|[^\p{Latin}\s]))\x20*|$)/u', '', $text, -1, $done['hadith_out']);

        $text = preg_replace_callback('/' . $bare('(ayah \d+:\d+(?:-\d+)?)') . '((?:(?!ayah \d+:\d|[\x{E020}\n]).)*)/u', function ($m) use (&$done) {
            $length = self::verse($m[2]);
            $done[$length ? 'ayah' : 'ayah_out']++;

            return $length ? "\u{E020}{$m[1]}\u{E021}" . substr($m[2], 0, $length) . "\u{E022}" . substr($m[2], $length) : ltrim($m[2]);
        }, $text);

        // a passage runs to the next Arabic letter, line or mark, and ends with its last letter, number or stop
        $text = preg_replace_callback('/(?<![\x{E020}\p{Latin}])latin(?=[ .])((?:(?!(?<!\p{Latin})latin )[^\p{Arabic}\x{E020}\n])*)/u', function ($m) use (&$done) {
            $length = self::latin($m[1]);
            $done[$length ? 'latin' : 'latin_out']++;

            return $length ? "\u{E020}latin\u{E021}" . substr($m[1], 0, $length) . "\u{E022}" . substr($m[1], $length) : $m[1];
        }, $text);

        return [$text, $done];
    }

    /** The bytes of the verse at the start of the text: its vowelled words, with the brackets and stops between them. */
    private static function verse(string $text): int
    {
        // a verse opening with a bracket ends where it closes
        $close = self::PAIRS[mb_substr(ltrim($text), 0, 1)] ?? null;
        $end = 0;
        preg_match_all('/\S+/u', $text, $words, PREG_OFFSET_CAPTURE);
        foreach ($words[0] as [$word, $at]) {
            // «مناقشاً»: a tanwin alone is written in plain prose too, and ends no verse
            if (preg_match(self::VOWEL, preg_replace('/\x{064B}/u', '', $word))) {
                $end = $at + strlen($word);
                if ($close !== null && $at > 0 && str_contains($word, $close)) {
                    break;
                }
            } elseif (preg_match('/\d/', $word) || (preg_match('/\p{Arabic}/u', $word) && ! preg_match(self::VOWEL, $word))) {
                break;
            }
        }
        if (! $end) {
            return 0;
        }
        // stops after the verse, and a bracket it does not open, are the sentence's
        $verse = substr($text, 0, $end);
        while (preg_match('/([.،؛:,!؟"»)\]])$/u', $verse, $last)) {
            $open = array_search($last[1], self::PAIRS, true);
            if ($open !== false && ($open === '"' ? substr_count($verse, '"') % 2 === 0 : substr_count($verse, $open) >= substr_count($verse, $last[1]))) {
                break;
            }
            $verse = substr($verse, 0, -strlen($last[1]));
        }

        return strlen($verse);
    }

    private static function latin(string $text): int
    {
        // a footnote's number after the passage, or a number of the sentence, is not part of it
        $text = preg_replace('/(?:\s*\(\s*\d+\s*\)|\s+[-–+=:]?\s*\d+)*[\s([«،؛]*$/u', '', $text);
        if (! preg_match('/^.*[\p{Latin}\d][.!?\'")\]]*/us', $text, $m)) {
            return 0;
        }
        $passage = $m[0];
        while (preg_match('/([)\]"])$/', $passage, $last) && ($last[1] === '"' ? substr_count($passage, '"') % 2 : substr_count($passage, $last[1]) > substr_count($passage, $last[1] === ')' ? '(' : '['))) {
            $passage = rtrim(substr($passage, 0, -1));
        }

        return preg_match('/\p{Latin}/u', $passage) ? strlen($passage) : 0;
    }
}
