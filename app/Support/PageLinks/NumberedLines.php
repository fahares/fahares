<?php

namespace App\Support\PageLinks;

/**
 * The copy lines of Monzavi's «فهرست نسخه‌های خطی فارسی» (step 14.962): «21296ـ تهران ، ملی ۲۹۰/۸ ف : نستعلیق … [ف. ملی۱:
 * ۲۸۴] .», the book's own number in Latin digits, the city (left out for the large libraries) and the library, the
 * copy's number as the site writes it (scripts/sources/monzavi_nuskhe.py puts the two parts of it in the order of the
 * print), the letter or name of its collection, and at the line's end the library's own catalogue with its volume and
 * page. Read as UnionLines reads Dena's lines, for UnionLineResolver; the library is the site's, by
 * config('page_links.<code>.holdings.libraries').
 */
class NumberedLines
{
    private const DIGIT = '0-9۰-۹٠-٩';

    /**
     * @param  array<string, array{0: string, 1: string, 2?: string}>  $libraries  the book's «city، library», as keyed()
     *     gives it => the site's city and name, and how its number is read: «general» where the book
     *     prints a number of a section with the general one after it in parentheses, «رضوی ۳۴۸ ادبیات (۴۵۸۹)»; «dash» where
     *     the site parts the letter of the collection from the number, «104-د»
     * @return list<array{offset: int, span: string, city: ?string, library: ?string, printed: string, shelfmark: string, site_order: true, series: null, volume: ?int, page: ?int}>
     */
    public static function in(string $text, array $libraries): array
    {
        $d = self::DIGIT;
        $pattern = "/(?<=^|\\n)[^\\S\\n]*[0-9]{1,5}[^\\S\\n]*(?:\\[؟\\][^\\S\\n]*)?[ـ–—-]+[^\\S\\n]*(?<c>(?<lib>\\p{L}[^:؛\\[{$d}\\n]{1,60}?)[^\\S\\n]*"
            . "(?<shelf>[{$d}]+(?:[^\\S\\n]*\\/[^\\S\\n]*[{$d}]+)?)(?:[^\\S\\n]*(?<set>ف|ج|ب|د|حکمت|جوادی)(?![\\p{L}\\p{M}]))?(?<rest>[^:؛\\[\\n]{0,40}))/u";
        preg_match_all($pattern, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m as $x) {
            $printed = preg_replace(['/\s+/u', '/[\s،.]+$/u'], [' ', ''], $x['lib'][0]);
            [$city, $library, $kind] = ($libraries[self::key($printed)] ?? []) + [null, null, null];
            $shelf = preg_replace('/\s+/u', '', Holdings::ascii($x['shelf'][0]));
            $span = trim(substr($x['c'][0], 0, strlen($x['c'][0]) - strlen($x['rest'][0])));
            $set = trim((string) ($x['set'][0] ?? ''));
            if ($kind === 'general') {
                $number = preg_match("/\\([^\\S\\n]*([{$d}]{1,6})[^\\S\\n]*(?:ف[^\\S\\n]*)?\\)/u", $x['rest'][0], $g) ? Holdings::ascii($g[1]) : null;
                $shelf = $number === null ? '' : $number . (str_contains($shelf, '/') ? strstr($shelf, '/') : '');
            } elseif ($set !== '') {
                $shelf .= ($kind === 'dash' ? '-' : '') . $set;
            }
            // the paragraph: its catalogue is the last «[ف. name volume: page]», not the journal's «[نسخه‌ها ۵: ۳۰۸]»
            $end = strpos($text, "\n", $x['c'][1]);
            $body = substr($text, $x['c'][1], min(3000, ($end === false ? strlen($text) : $end) - $x['c'][1]));
            [$volume, $page] = [null, null];
            if (preg_match_all("/\\[[^\\S\\n]*ف[^\\S\\n]*[.،ـ]?[^\\S\\n]*[^\\[\\]:{$d}\\n]{2,30}?(?:(?<v>[{$d}]{1,2})[^\\S\\n]*)?:[^\\S\\n]*(?<p>[{$d}]{1,4})(?![{$d}])/u", $body, $b, PREG_SET_ORDER)) {
                $last = end($b);
                [$volume, $page] = [$last['v'] === '' ? null : (int) Holdings::ascii($last['v']), (int) Holdings::ascii($last['p'])];
            }
            $out[] = ['offset' => mb_strlen(substr($text, 0, $x['c'][1])), 'span' => $span, 'city' => $city, 'library' => $library,
                'printed' => $printed, 'shelfmark' => $shelf, 'site_order' => true, 'series' => null, 'volume' => $volume, 'page' => $page];
        }

        return $out;
    }

    /** The name as the lines vary in writing it: one ک and ی, no spaces, «ش» or «ش ف» before the number dropped. */
    public static function key(string $printed): string
    {
        $name = preg_replace('/[\s،]+ش(?:[\s\x{200C}]*ف)?$/u', '', trim($printed));

        return preg_replace('/[\s\x{200C}ـ.]+/u', '', strtr($name, ['ك' => 'ک', 'ي' => 'ی', 'ى' => 'ی', 'ۀ' => 'ه']));
    }

    /** config's libraries by key(), once for all the pages. */
    public static function keyed(array $libraries): array
    {
        return array_combine(array_map(self::key(...), array_keys($libraries)), $libraries);
    }
}
