<?php

namespace App\Support\PageLinks;

/**
 * The lines of a union catalogue's page text in Fankha's own style (Dena, step 14.548): an entry's heading, «• آبان یشت
 * / داستان / فارسی [1]», and under it a numbered line for each copy, «۶۵۹۹۷. (تهران - ملک ش: ۲۷۳۹) جلد نخستین … / ۲۰۰
 * برگ / [ف: ۱ - ۱۱۶]»: the city and library, the copy's number after «ش:» (written right to left, «۳ / ۵۱۰۹» for the
 * site's 5109/3) and, at the line's end, the catalogue it is described in, «ف» the library's own, «سنا ف» the Senate's,
 * «نشریه: ۷ - ۷۰۸» another, with its volume and page; «سنا: ف - ۱ - ۳۹۵» is the Senate's too (step 14.965).
 */
class UnionLines
{
    /**
     * The headings and copies of the text, in order. Offsets are in characters of the text as given; a copy's span is
     * its «(city - library ش: number)», a heading's its title (at «at»), and the author is the one printed under it.
     *
     * @return list<array{type: string, offset: int, title?: string, span?: string, at?: int, author?: ?string, city?: string, library?: string, shelfmark?: string, series?: ?string, volume?: ?int, page?: ?int}>
     */
    public static function in(string $text): array
    {
        $pattern = '/(?<h>•[ \t]*(?<title>[^\/\[•:]{2,250}?)\s*(?:\/|\[\s*[0-9۰-۹]+\s*\]|(?=\n[^\n\/\[،]{2,40}،[^\n\/\[]{2,60}\([^\n]{0,8}[0-9۰-۹])))'
            . '|(?<c>\((?<city>[^()\-\n]{2,30}?)[ \t\n]*-[ \t\n]*(?<lib>[^()\n]{2,60}?(?:\([^()\n]{2,20}\)[^()\n]{0,20}?)?)[ \t\n]+ش[ \t]*:[ \t\n]*(?<shelf>[^)\n]{0,30}?)\))/u';
        preg_match_all($pattern, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $out = [];
        foreach ($m as $i => $x) {
            $offset = mb_strlen(substr($text, 0, $x[0][1]));
            if ($x['h'][0] !== null) {
                // the heading may run on a line or two («… = حاشیة\nقوانین / اصول فقه»), or have no subject («• رسائل [4]»)
                $title = trim($x['title'][0]);
                $rest = substr($text, $x[0][1] + strlen($x[0][0]), ($m[$i + 1][0][1] ?? strlen($text)) - $x[0][1] - strlen($x[0][0]));
                $out[] = ['type' => 'heading', 'offset' => $offset, 'title' => preg_replace('/\s+/u', ' ', $title), 'span' => $title,
                    'at' => mb_strlen(substr($text, 0, $x['title'][1])), 'author' => self::author($x[0][0], $rest)];

                continue;
            }
            [$city, $library] = [trim($x['city'][0]), trim($x['lib'][0])];
            // «(ایران - مشهد - رضوی ش: …)»: the country before the city
            if (preg_match('/^(.+?)\s+-\s+(.+)$/u', $library, $two)) {
                [$city, $library] = [trim($two[1]), trim($two[2])];
            }
            // the line, to the next heading or copy: its catalogue is the last bracket of «name: volume - page»
            $next = $m[$i + 1][0][1] ?? strlen($text);
            $body = Holdings::ascii(substr($text, $x[0][1] + strlen($x[0][0]), $next - $x[0][1] - strlen($x[0][0])));
            [$series, $volume, $page] = [null, null, null];
            if (preg_match_all('/\[[ \t\n\/]*(?<series>[^\[\]:\d\n]{1,30}?)[ \t\n]*:[ \t\n]*(?:ف[ \t\n]*-[ \t\n]*)?(?:(?<volume>\d{1,3})[ \t\n]*-[ \t\n]*)?(?<page>\d{1,5})[ \t\n]*\]/u', $body, $c, PREG_SET_ORDER)) {
                $last = end($c);
                [$series, $volume, $page] = [trim(preg_replace('/\s+/u', ' ', $last['series'])), $last['volume'] === '' ? null : (int) $last['volume'], (int) $last['page']];
            }
            $out[] = ['type' => 'copy', 'offset' => $offset, 'span' => $x[0][0], 'city' => $city, 'library' => $library,
                'shelfmark' => trim(Holdings::ascii($x['shelf'][0])), 'series' => $series, 'volume' => $volume, 'page' => $page];
        }

        return $out;
    }

    /** «یزدی حائری، محمد باقر بن مرتضی (۱۲۳۹ - ۱۲۹۸ ق)»: the name on the line under a heading, before its years */
    private static function author(string $heading, string $rest): ?string
    {
        if (! preg_match('/\]\s*$/u', $heading)) {
            // past «/ کلام / فارسی [1]»; a heading may have neither
            $rest = preg_replace('/^[^\[\]]{0,120}\[\s*[0-9۰-۹]+\s*\]/u', '', $rest);
        }

        return preg_match('/^\s*\n\s*([\p{Arabic}\x{200C}\s]{2,40}،[^()\[\]0-9۰-۹\/:]{2,80}?)\s*(?:\(|\n\s*[0-9۰-۹]{1,6}\.|$)/u', $rest, $m) && ! str_starts_with($m[1], 'وابسته')
            ? preg_replace('/\s+/u', ' ', $m[1]) : null;
    }

    /**
     * The number as the site writes it: «2 / 5861 - 201 / 29» is «5861/2-29/201», each part's numbers around «/» the
     * other way round; «12128» stays. Volume 5, read by OCR, has them unspaced and as printed («40/3», «5191-26/71»;
     * step 14.965), and there they stay.
     */
    public static function shelfmark(string $printed): string
    {
        if (preg_match('/\d\/\d/', $printed)) {
            return preg_replace('/\s+/u', '', trim($printed, " \t\n/"));
        }
        $parts = preg_split('/\s+-\s+/u', trim($printed, " \t\n/"));

        return preg_replace('/\s+/u', '', implode('-', array_map(fn ($p) => implode('/', array_reverse(preg_split('/\s*\/\s*/u', trim($p, " \t\n/")))), $parts)));
    }

    /** The largest number of a shelfmark, the one a copy is filed by («5861/2-29/201» → 5861), or null. */
    public static function main(string $shelfmark): ?int
    {
        return preg_match_all('/\d+/', Holdings::ascii($shelfmark), $m) ? max(array_map('intval', $m[0])) : null;
    }
}
