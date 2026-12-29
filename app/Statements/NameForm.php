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
     * Whether two wordings of the scribe (owner, patron) of one and the same copy name one person: the question is not
     * whether two names in the whole database are one man, but whether two catalogues that describe one copy wrote its
     * one scribe differently (the user's decision, 3 Dey 1405). So beside what compare() takes for one name, a wording
     * is the other with something after it: «علی رضا قمی بدرخواست ملا محمد صادق», «سلیمان بن شیخ جان طالقانی درکربلا»,
     * «محمدرحیم، ساکن طهران». The shorter one has two words or more.
     *
     * A word that differs («حسن» and «حسین», «محمد» and «محمود») is not folded: one of the two sources is wrong, and a
     * reviewer says which.
     */
    public static function sameBearer(string $a, string $b): bool
    {
        if (self::compare($a, $b) !== Comparison::Incompatible) {
            return true;
        }
        foreach ([self::words($a), self::words($a, false)] as $wordsA) {
            foreach ([self::words($b), self::words($b, false)] as $wordsB) {
                [$short, $long] = mb_strlen(implode('', $wordsA)) <= mb_strlen(implode('', $wordsB)) ? [$wordsA, $wordsB] : [$wordsB, $wordsA];
                if (self::begins($short, $long)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether two wordings that are not one name by sameBearer() are a few letters apart («عینانی» and «عیناثی»,
     * «ایلدر» and «ایلدار», and also «حسن» and «حسین»): one source misread or miswrote, or they are two men. They are
     * never folded; this only says the difference is small enough to wait for a reviewer (step 14.911).
     */
    public static function near(string $a, string $b): bool
    {
        [$a, $b] = [self::key($a), self::key($b)];
        if (mb_strlen($a) < 8 || mb_strlen($b) < 8 || $a === $b) {
            return false;
        }
        similar_text($a, $b, $percent);

        return $percent >= 90;
    }

    /**
     * Whether the long wording begins with the short one, whole words of it, however the words are spaced.
     *
     * @param  list<string>  $short
     * @param  list<string>  $long
     */
    private static function begins(array $short, array $long): bool
    {
        // one given name alone («ابراهیم», «جلال الدین» as one word) is the beginning of too many names
        $words = count($short);
        $short = self::skeleton(implode('', $short));
        if (mb_strlen($short) < 7) {
            return false;
        }
        $head = '';
        foreach ($long as $i => $word) {
            $head .= self::skeleton($word);
            if ($head === $short) {
                return max($words, $i + 1) >= 2;
            }
            if (mb_strlen($head) > mb_strlen($short)) {
                return false;
            }
        }

        return false;
    }

    /**
     * The letters of a name with what two catalogues write differently taken out, wherever the words are cut: the
     * article («فخرالدین حسینی», «فخر الدین الحسینی»), the marks over the letters, the «ا» of «اسمعیل».
     */
    private static function skeleton(string $letters): string
    {
        return str_replace(['اسماعیل', 'ال'], ['اسمعیل', ''], preg_replace('/\p{Mn}+/u', '', $letters));
    }

    /**
     * The name's words with what a catalogue may add or leave out set aside.
     *
     * @return list<string>
     */
    public static function words(string $name, bool $turn = true): array
    {
        $name = TextNormalizer::normalize($name);
        // «طباطبائی، مرتضی» is «مرتضی طباطبائی»
        if ($turn && preg_match('/^([^،,]+)[،,]\s*([^،,]+)$/u', $name, $m)) {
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
