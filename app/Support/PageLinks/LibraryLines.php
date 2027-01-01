<?php

namespace App\Support\PageLinks;

/**
 * The copy lines of a bibliography of manuscripts that lists each work's copies by city and library (step 14.721), the
 * Hadith manuscripts' catalogue: «4/12671. قم، مرعشی: 6665، از آخر افتادگی دارد، … [فهرست مرعشی: 231/17].», its
 * number in the entry (none for an only copy, «8193. مشهد، …», step 14.972) and in the book («112/20571 - قم، …» from volume 8 on), the city, the library as the book names it, the copy's number as the site
 * writes it, and at the line's end the library's catalogue with its page and volume. Read as UnionLines reads Dena's
 * lines, for UnionLineResolver; the library is the site's, by config('page_links.<code>.holdings.libraries').
 */
class LibraryLines
{
    /**
     * @param  array<string, string|array{0: string, 1: string}>  $libraries  the book's name of a library => the site's
     *                                                                       name in the line's city, or [city, name]
     * @return list<array{offset: int, span: string, city: string, library: ?string, printed: string, shelfmark: string, site_order: true, series: null, volume: ?int, page: ?int}>
     */
    public static function in(string $text, array $libraries): array
    {
        $pattern = '/(?<=^|\n)[^\S\n]*(?:[0-9]+[^\S\n]*\/[^\S\n]*)?[0-9]+[^\S\n]*[.\-][^\S\n]*'
            . '(?<c>(?<city>[^،\n:]{2,30}?)[^\S\n]*،[^\S\n]*(?<lib>[^،\n:]{2,60}?)[^\S\n]*:[^\S\n]*(?<shelf>[^،\n\[]{1,30}?))[^\S\n]*(?=[،\[\n]|$)/u';
        preg_match_all($pattern, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m as $i => $x) {
            [$city, $name] = [trim($x['city'][0]), trim($x['lib'][0])];
            $site = $libraries[$name] ?? null;
            [$city, $library] = is_array($site) ? $site : [$city, $site];
            // the line, to the next copy's: its catalogue is the last «[… name: page/volume]»
            $next = $m[$i + 1][0][1] ?? strlen($text);
            $body = substr($text, $x['c'][1], min($next, $x['c'][1] + 1500) - $x['c'][1]);
            [$volume, $page] = [null, null];
            if (preg_match_all('/\[[^\[\]\n]*?:[^\S\n]*([0-9]{1,5})[^\S\n]*\/[^\S\n]*([0-9]{1,3})[^\S\n]*\]/u', $body, $b, PREG_SET_ORDER)) {
                $last = end($b);
                [$volume, $page] = [(int) $last[2], (int) $last[1]];
            }
            $out[] = ['offset' => mb_strlen(substr($text, 0, $x['c'][1])), 'span' => $x['c'][0], 'city' => $city, 'library' => $library,
                'printed' => $name, 'shelfmark' => trim(Holdings::ascii($x['shelf'][0])), 'site_order' => true,
                'series' => null, 'volume' => $volume, 'page' => $page];
        }

        return $out;
    }
}
