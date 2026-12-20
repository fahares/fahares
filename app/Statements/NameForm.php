<?php

namespace App\Statements;

use App\Helpers\TextNormalizer;

/**
 * A person's name as one source wrote it, set beside the same name as another wrote it (backlog item 206, step
 * 14.792). Two readings:
 *
 *   key()      the spelling folded: letters, marks, spaces, «ابن» and «بن». Two names with one key are the same
 *              name, and their attestations stand behind one statement.
 *   compare()  whether two names may be one person: titles and the Arabic article set aside, «شهیر به» and
 *              «الشهیر ب» read alike, «طباطبائی، مرتضی» turned round, and a short form («احمد مکی») found inside
 *              its long form («احمد بن علی مکی شیرازی»).
 *
 * A misprint («عینانی» for «عیناثی») is not folded by either: one letter also tells «حسن» from «حسین». It stays a
 * disagreement for a reviewer.
 */
final class NameForm
{
    /** Titles a catalogue may put before a name or leave out. */
    private const TITLES = ['شیخ', 'سید', 'میر', 'ملا', 'ملی', 'اقا', 'میرزا', 'حاج', 'حاجی', 'مولانا', 'مولی', 'مرحوم',
        'استاد', 'خواجه', 'درویش', 'کربلایی', 'مشهدی', 'خان', 'بیگ', 'بیک', 'اخوند'];

    /** «known as», in the Persian and the Arabic wording. */
    private const KNOWN_AS = ['شهیر', 'مشهور', 'مشتهر', 'ملقب', 'معروف', 'مدعو'];

    /** Given names that end like a nisba («‍ی») and are not one. */
    private const NOT_NISBA = ['علی', 'مهدی', 'هادی', 'تقی', 'نقی', 'مرتضی', 'موسی', 'عیسی', 'یحیی', 'مصطفی', 'مجتبی',
        'ولی', 'قلی', 'صفی', 'رضی', 'زکی', 'ذکی', 'محیی', 'محی', 'نبی', 'ابی', 'بنی', 'غنی', 'وصی', 'فتحعلی', 'غلامعلی', 'محمدعلی', 'حسینعلی', 'حسنعلی'];

    /** The spelling folded; one key, one name. */
    public static function key(string $name): string
    {
        $name = ' ' . TextNormalizer::normalize($name) . ' ';
        $name = str_replace(' ابن ', ' بن ', $name);

        return str_replace(' ', '', $name);
    }

    public static function compare(string $a, string $b): Comparison
    {
        if (self::key($a) === self::key($b)) {
            return Comparison::Same;
        }
        [$a, $b] = [self::words($a), self::words($b)];
        if ($a === [] || $b === []) {
            return Comparison::Incompatible;
        }
        if (implode('', $a) === implode('', $b)) {
            return Comparison::Compatible;
        }
        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];

        return self::within($short, $long) ? Comparison::Compatible : Comparison::Incompatible;
    }

    /**
     * The name's words with what a catalogue may add or leave out set aside.
     *
     * @return list<string>
     */
    public static function words(string $name): array
    {
        $name = TextNormalizer::normalize($name);
        // «طباطبائی، مرتضی» is «مرتضی طباطبائی»
        if (preg_match('/^([^،,]+)[،,]\s*([^،,]+)$/u', $name, $m)) {
            $name = $m[2] . ' ' . $m[1];
        }
        $name = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $name);
        // «محمدبن ابوالقاسم»
        $name = preg_replace('/(\p{L}{3,})بن(\s)/u', '$1 بن$2', $name . ' ');

        $words = [];
        $tokens = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        for ($i = 0; $i < count($tokens); $i++) {
            $word = $tokens[$i];
            if ($word === 'ابن') {
                $word = 'بن';
            }
            // «الشهیر بالکرکابادی» is «شهیر به کرکابادی»
            $bare = str_starts_with($word, 'ال') && mb_strlen($word) > 4 ? mb_substr($word, 2) : $word;
            if (in_array($bare, self::KNOWN_AS, true)) {
                $next = $tokens[$i + 1] ?? null;
                if ($next !== null && $next !== 'به' && str_starts_with($next, 'ب') && mb_strlen($next) > 3) {
                    $tokens[$i + 1] = mb_substr($next, 1);
                }

                continue;
            }
            if ($word === 'به' && $i > 0 && in_array(self::bare($tokens[$i - 1]), self::KNOWN_AS, true)) {
                continue;
            }
            if (in_array($bare, self::TITLES, true)) {
                continue;
            }
            $words[] = $bare;
        }

        return $words;
    }

    /**
     * Whether the short name is a shorter wording of the long one. Both are read generation by generation (the words
     * between one «بن» and the next), with the nisbas set apart:
     *
     *   - the short name has two words or more: one given name alone («محمد») is a wording of too many names;
     *   - each of its generations is the long one's generation of the same place, or the end of it («حسن» for «محمد
     *     حسن»), so «محمد باقر» is not found in «محمد ابراهیم بن محمد باقر», where it is the father, nor «محمد» in
     *     «محمد رضا»;
     *   - it may stop before the long one's lineage does, but it skips no generation;
     *   - every nisba it has is one of the long one's.
     *
     * @param  list<string>  $short
     * @param  list<string>  $long
     */
    private static function within(array $short, array $long): bool
    {
        if (count($short) < 2) {
            return false;
        }
        [$shortLine, $shortNisbas] = self::lineage($short);
        [$longLine, $longNisbas] = self::lineage($long);

        if (count($shortLine) > count($longLine) || array_diff($shortNisbas, $longNisbas)) {
            return false;
        }
        foreach ($shortLine as $i => $generation) {
            if ($generation === [] || array_slice($longLine[$i], -count($generation)) !== $generation) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $words
     * @return array{0: list<list<string>>, 1: list<string>} the generations without their nisbas, and the nisbas
     */
    private static function lineage(array $words): array
    {
        $line = [[]];
        $nisbas = [];
        foreach ($words as $word) {
            if ($word === 'بن') {
                $line[] = [];
            } elseif (self::isNisba($word)) {
                $nisbas[] = $word;
            } else {
                $line[count($line) - 1][] = $word;
            }
        }

        return [$line, $nisbas];
    }

    private static function isNisba(string $word): bool
    {
        return mb_strlen($word) >= 3 && mb_substr($word, -1) === 'ی' && ! in_array($word, self::NOT_NISBA, true);
    }

    private static function bare(string $word): string
    {
        return str_starts_with($word, 'ال') && mb_strlen($word) > 4 ? mb_substr($word, 2) : $word;
    }
}
