<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * Splits a Fankha bibliography entry such as «دنا 2/207؛ الذریعة 90/25 و 107/8» into text and link
 * segments, linking each «page/volume» citation of a source in config('bibliography.sources')
 * to that page of its online edition.
 */
class BibliographyLinks
{
    /** inProse()'s regex of every source's name, per citing source, until a citation form changes. */
    private static array $proseRegex = [];

    /** The source whose text is read and where in it: Fankha's bibliography strings, or a source's page text in inProse(). */
    private static array $citing = ['fankha', 'bibliography'];

    /** The page maps read (mappedPage), by file name. */
    private static array $pageMaps = [];

    /**
     * The entry as escaped HTML with Persian digits and the linked citations as anchors. A citation whose
     * page image is on the site opens the page viewer; the anchor keeps the online edition as its href. A source the
     * site has as text only opens its page's text on the site, in the same tab.
     */
    public static function html(string $entry): HtmlString
    {
        $html = '';
        foreach (self::segments($entry) as $seg) {
            $text = e(Fa::digits($seg['text']));
            if (! isset($seg['url'])) {
                $html .= $text;
                continue;
            }
            $attrs = 'href="' . e($seg['url']) . '"' . ($seg['url'] === '#' || isset($seg['internal']) ? '' : ' target="_blank" rel="noopener"') . ' title="' . e(Fa::digits($seg['title'])) . '"';
            if (isset($seg['viewer'])) {
                $attrs .= ' onclick="event.preventDefault(); window.dispatchEvent(new CustomEvent(\'open-catalog-viewer\', { detail: ' . e(json_encode($seg['viewer'], JSON_UNESCAPED_UNICODE)) . ' }))"';
            }
            $html .= '<a ' . $attrs . ' class="text-cinnabar border-b border-cinnabar/40 hover:border-cinnabar transition">' . $text . '</a>';
        }

        return new HtmlString($html);
    }

    /**
     * The distinct pages the entries cite that the page viewer can show, in order of first mention.
     *
     * @param  iterable<string>  $entries
     * @return list<array{catalog: string, catalogName: string, volume: int, page: int}>
     */
    public static function viewerPages(iterable $entries): array
    {
        $pages = [];
        foreach ($entries as $entry) {
            foreach (self::segments((string) $entry) as $seg) {
                if (isset($seg['viewer'])) {
                    $v = $seg['viewer'];
                    $pages["{$v['catalog']}/{$v['volume']}/{$v['page']}"] ??= $v;
                }
            }
        }

        return array_values($pages);
    }

    /**
     * The source a viewer page is of, for its kind and visibility (step 14.761): a page of a union catalogue, compiled from
     * the printed catalogues (Dena), goes with Fankha after the first-hand sources. Null for a catalog no source's viewer
     * names (a page map's image catalog).
     */
    public static function viewerSource(array $page): ?\App\Models\Source
    {
        $code = collect(self::sources())->search(fn ($src) => ($src['viewer']['catalog'] ?? null) === $page['catalog']);

        return $code === false ? null : \App\Models\Source::byCode((string) $code);
    }

    /**
     * The entries with every citation of one viewer page ($old: catalog, volume, page) changed to another volume
     * and page, written in the form the citation had: «101/25» (page/volume), «25/101», «ج 25، ص 101», «1-93»
     * or «1: 127» (volume first), or a bare page when only the page changes. Null when no citation of that page
     * is found or the new text would not link to the new page, so the reviewer edits the entry by hand.
     *
     * @param  list<string>  $entries
     * @return list<string>|null
     */
    public static function rewriteCitation(array $entries, array $old, int $volume, int $page): ?array
    {
        $changed = false;
        foreach ($entries as $i => $entry) {
            $out = '';
            foreach (self::segments((string) $entry) as $seg) {
                $v = $seg['viewer'] ?? null;
                if ($v && $v['catalog'] === $old['catalog'] && $v['volume'] === $old['volume'] && $v['page'] === $old['page']) {
                    $text = self::renumber($seg['text'], $old['volume'], $old['page'], $volume, $page);
                    if ($text === null) {
                        return null;
                    }
                    $out .= $text;
                    $changed = true;
                } else {
                    $out .= $seg['text'];
                }
            }
            $entries[$i] = $out;
        }
        $target = ['catalog' => $old['catalog'], 'volume' => $volume, 'page' => $page];
        $found = collect(self::viewerPages($entries))->contains(fn ($v) => array_intersect_key($v, $target) == $target);

        return $changed && $found ? $entries : null;
    }

    /** One citation's numbers changed: which number is the volume follows the citation's own form. */
    private static function renumber(string $text, int $oldVolume, int $oldPage, int $volume, int $page): ?string
    {
        preg_match_all('/[0-9۰-۹٠-٩]+/u', $text, $m);
        $numbers = array_map(fn ($n) => self::int($n), $m[0]);
        if (count($numbers) === 1) {
            return $volume === $oldVolume ? preg_replace('/[0-9۰-۹٠-٩]+/u', (string) $page, $text, 1) : null;
        }
        if (count($numbers) !== 2) {
            return null;
        }
        // «ج 25، ص 101», «1-93» and «1: 127» name the volume first; Fankha's «page/volume» the page
        $volumeFirst = match (true) {
            $numbers === [$oldVolume, $oldPage] && $numbers !== [$oldPage, $oldVolume] => true,
            $numbers === [$oldPage, $oldVolume] && $numbers !== [$oldVolume, $oldPage] => false,
            default => (bool) preg_match('/ج|-|:/u', $text),
        };
        $new = $volumeFirst ? [$volume, $page] : [$page, $volume];
        $k = 0;

        return preg_replace_callback('/[0-9۰-۹٠-٩]+/u', function () use ($new, &$k) {
            return (string) $new[$k++];
        }, $text);
    }

    /**
     * The citations of an entry that name a source of config('bibliography.sources'), in order: its key, volume and
     * page (or column).
     *
     * @return list<array{source: string, volume: int, page: int}>
     */
    public static function citations(string $entry): array
    {
        return array_values(array_filter(array_column(self::segments($entry), 'cite')));
    }

    /**
     * Whether the entry is only names of sources and citations linked to them: «الذریعة 326/15 و 297/23» is, «دنا 1102/1
     * (8 نسخه)», a number not linked or a note is not.
     */
    public static function onlyCitations(string $entry): bool
    {
        $segments = self::segments($entry);
        foreach ($segments as $seg) {
            if (isset($seg['cite'])) {
                continue;
            }
            $name = self::normalize(preg_replace(['/[؛;،,:.\/\-–()]+/u', '/(^|\s)(?:و|ج|ص|ستون)(?=\s|$)/u'], ' ', $seg['text']));
            if ($name !== '' && ! collect(self::sources())->contains(fn ($src) => preg_match('/^' . $src['pattern'] . '$/u', $name))) {
                return false;
            }
        }

        return collect($segments)->contains(fn ($seg) => isset($seg['cite']));
    }

    /**
     * What a line of citations says besides them, a note for the places it cites: «فهرستواره منزوی 663/6 با انتساب به
     * قوام الدین یوسف» says «با انتساب به قوام الدین یوسف»; a line of citations only says ''. Null when the line has no
     * citation, or its other words are not such a note: a number (another place, «دنا 1102/1 (8 نسخه)»), or a printing
     * («الذریعة 403/3 (چاپ نجف)»), which may not be the one the citation was read in.
     */
    public static function note(string $entry): ?string
    {
        $segments = self::segments($entry);
        if (! collect($segments)->contains(fn ($seg) => isset($seg['cite']))) {
            return null;
        }
        $clean = fn (string $s) => self::normalize(preg_replace(['/[؛;،,:.\/\-–()«»]+/u', '/(^|\s)(?:و|ج|ص|ستون)(?=\s|$)/u'], ' ', $s));
        $isSource = fn (string $name) => collect(self::sources())->contains(fn ($src) => preg_match('/^' . $src['pattern'] . '$/u', $name));
        $words = [];
        foreach ($segments as $seg) {
            if (isset($seg['cite']) || ($name = $clean($seg['text'])) === '' || $isSource($name)) {
                continue;
            }
            // «… با انتساب به قوام الدین، فهرستواره منزوی»: the note, without the name of the next citation's source
            foreach (preg_split('/[؛;،,]+/u', $seg['text']) as $piece) {
                if (($name = $clean($piece)) !== '' && ! $isSource($name)) {
                    // not trim(), which works on bytes and would cut the Arabic letters «،» shares one with
                    $words[] = preg_replace('/^[\s:.\-–]+|[\s:.\-–]+$/u', '', $piece);
                }
            }
        }
        $note = implode('، ', $words);
        if (preg_match('/[0-9۰-۹٠-٩]|(^|[\s(])(چاپ|چ|ط|طبع|الطبعة|افست)(\s|$|\))/u', $note)) {
            return null;
        }

        return $note;
    }

    /**
     * @return list<array{text: string, url?: string, title?: string, viewer?: array, internal?: bool, cite?: array}>
     */
    public static function segments(string $entry): array
    {
        // a book cited by its centuries (Tabaqat) is read on its own; the rest of the entry as ever, around it
        $segments = [];
        $cursor = 0;
        foreach (self::$citing[1] === 'bibliography' ? self::centurySpans($entry) : [] as [$start, $end, $links]) {
            array_push($segments, ...self::read(substr($entry, $cursor, $start - $cursor)));
            foreach ($links as [$offset, $length, $link]) {
                self::pushText($segments, substr($entry, $start, $offset - $start));
                $segments[] = ['text' => substr($entry, $offset, $length)] + $link;
                $start = $offset + $length;
            }
            self::pushText($segments, substr($entry, $start, $end - $start));
            $cursor = $end;
        }
        if ($cursor === 0) {
            return self::read($entry);
        }
        array_push($segments, ...self::read(substr($entry, $cursor)));

        // the pieces read apart are one text again where no link parts them
        $joined = [];
        foreach ($segments as $seg) {
            $last = count($joined) - 1;
            if ($last >= 0 && count($seg) === 1 && count($joined[$last]) === 1) {
                $joined[$last]['text'] .= $seg['text'];
            } else {
                $joined[] = $seg;
            }
        }

        return $joined;
    }

    /**
     * The citations of a book of lives by centuries whose pages the site's printing keeps (Tabaqat A'lam al-Shi'a, its
     * config entry's «earlier» of places «centuries»; step 14.239): «طبقات اعلام الشیعه، قرن 10، ص 8 و 9» is pages 8
     * and 9 of the tenth century's volume. The century is the part's name («نقباء البشر 245/1») or the number after
     * «قرن»، «سده» or «ق»; without one nothing is linked. In a century of several volumes the part («245/1», «ج 1، ص
     * 36») names the volume when it holds the page, and else the one volume of the century that holds it does; a page
     * two of them hold is left plain. The links carry no «cite»: the entry stays a citation of the old printing in
     * source_entries, which sources:link-earlier-edition ties to the author's life.
     *
     * @return list<array{0: int, 1: int, 2: list<array{0: int, 1: int, 2: array}>}>  start, end and the links (offset, length, link) of each
     */
    private static function centurySpans(string $entry): array
    {
        $d = '[0-9۰-۹٠-٩]';
        $spans = [];
        foreach (self::sources() as $key => $src) {
            $edition = collect($src['earlier'] ?? [])->firstWhere('places', 'centuries');
            if (! $edition || ! preg_match_all('/(?<![\p{L}\p{M}])(?:ال)?(?:' . $edition['pattern'] . ')(?![\p{L}\p{M}])/u', $entry, $names, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $bounds = $src['viewer'] ?? $src['text'] ?? [];
            $holds = fn (int $v, int $p) => $p >= ($bounds['first_pages'][$v] ?? 1) && $p <= ($bounds['last_pages'][$v] ?? 0);
            foreach ($names[0] as $i => [$name, $at]) {
                // up to the next citation: «؛», the next name of the book, or a comma before another book's name
                $from = $at + strlen($name);
                $tail = substr($entry, $from, ($names[0][$i + 1][1] ?? strlen($entry)) - $from);
                $tail = preg_split('/[؛;\n]|[،,]\s*(?!(?:ال)?قرن|سد[هۀ]|صفحه)(?=\p{L}{3})/u', $tail)[0];
                $century = null;
                foreach ($edition['names'] as $part => $of) {
                    if (preg_match('/' . $part . '/u', $name)) {
                        $century = $of;
                        break;
                    }
                }
                // «قرن 12»، «(قرن 12ق)»، «قرن (12)»، «ق.13»: not a page, whatever names the century
                if (preg_match('/(?<![\p{L}\p{M}])(?:(?:ال)?قرن|سد[هۀ]|ق)[\s.(]*(' . $d . '{1,2})(?![\/' . $d . ']|\s*\/)(?:\s*(?:هـ|ه|ق)(?![\p{L}\p{M}]))?/u', $tail, $c, PREG_OFFSET_CAPTURE)) {
                    $century ??= self::int($c[1][0]);
                    $tail = substr_replace($tail, str_repeat(' ', strlen($c[0][0])), $c[0][1], strlen($c[0][0]));
                }
                $volumes = $edition['centuries'][$century] ?? [];
                if (! $volumes || ! preg_match('/(?:ج\s*)?' . $d . '/u', $tail, $first, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                // the numbers, one after another: «ج 1، ص 36», «245/1», «1: 349», «8 و 9 و 245», «739-741»; anything else ends them
                $links = [];
                $pos = $first[0][1];
                $word = '(?:صفحه|صص|ص)\s*\.?\s*';
                $token = '/\G(?:(?<jw>ج\s*(?<jv>' . $d . '+)\s*[،,:]?\s*' . $word . '(?<jp>' . $d . '+))|(?<pw>(?<a>' . $d . '+)(?:\s*(?<sep>[\/:])\s*(?<b>' . $d . '+))?))'
                    . '(?:\s*[-–]\s*' . $d . '+)?(?<gap>\s*(?:[،,]|و(?=\s))?\s*(?:' . $word . ')?)/u';
                while (preg_match($token, $tail, $t, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $pos)) {
                    $whole = $t['jw'][0] ?? $t['pw'][0];
                    // the page and its part: «ج 1، ص 36», Fankha's «page/part» and «part: page», and the other order of
                    // a pair where only that one is a page of the part («1/ 182»)
                    $orders = match (true) {
                        isset($t['jp'][0]) => [[self::int($t['jp'][0]), self::int($t['jv'][0])]],
                        ! isset($t['b'][0]) => [[self::int($t['a'][0]), null]],
                        $t['sep'][0] === ':' => [[self::int($t['b'][0]), self::int($t['a'][0])], [self::int($t['a'][0]), self::int($t['b'][0])]],
                        default => [[self::int($t['a'][0]), self::int($t['b'][0])], [self::int($t['b'][0]), self::int($t['a'][0])]],
                    };
                    $volume = $page = null;
                    foreach ($orders as [$p, $part]) {
                        if ($part !== null && isset($volumes[$part - 1]) && $holds($volumes[$part - 1], $p)) {
                            [$volume, $page] = [$volumes[$part - 1], $p];
                            break;
                        }
                    }
                    // no part, or pages that run on through the parts («ج 2، ص 600»): the one volume that holds the page
                    [$p, $part] = $orders[0];
                    $holding = array_values(array_filter($volumes, fn ($v) => $holds($v, $p)));
                    if (! $volume && ($part === null || isset($volumes[$part - 1])) && count($holding) === 1) {
                        [$volume, $page] = [$holding[0], $p];
                    }
                    if ($volume && ($link = self::pageLink($key, $volume, $page))) {
                        unset($link['cite'], $link['volume']);
                        $links[] = [$from + $pos, strlen($whole), $link];
                    }
                    $pos = $t[0][1] + strlen($t[0][0]);
                }
                if ($links) {
                    $spans[] = [$at, $from + $pos, $links];
                }
            }
        }
        usort($spans, fn ($a, $b) => $a[0] <=> $b[0]);

        return $spans;
    }

    /** The entry, or a stretch of it, read number by number. */
    private static function read(string $entry): array
    {
        $segments = [];
        $source = null; // the source the following citations belong to
        $cursor = 0;
        $volume = null; // the volume of the citation just linked, while a bare «و page» may still continue it

        // «ج 1، ص 185» / «ج 2 ستون 1511» / «ج1، صص 1235» / al-Dhari'a's «ج 2 - ص 415» (step 14.580); «1-93» (volume-column); «page/volume» or «volume: column»; a bare number
        preg_match_all(
            '/ج\s*(?<jv>[0-9۰-۹٠-٩]+)\s*[،,:]?\s*(?:-\s*(?=ص|ستون))?(?:صص|ص|ستون|-)\s*(?:ستون\s*)?(?<jp>[0-9۰-۹٠-٩]+)'
            . '|(?<da>[0-9۰-۹٠-٩]+)\s*-\s*(?<db>[0-9۰-۹٠-٩]+)(?!\s*[\/:0-9۰-۹٠-٩])'
            . '|(?<a>[0-9۰-۹٠-٩]+)(?:\s*(?<sep>[\/:])\s*(?<b>[0-9۰-۹٠-٩]+))?/u',
            $entry, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL
        );

        foreach ($matches as $m) {
            [$whole, $offset] = $m[0];
            $gap = substr($entry, $cursor, $offset - $cursor);
            self::$gap = $gap;
            $named = self::namedRightBefore($gap); // the source whose name the number directly follows
            // or a pair in a parenthesis opened after the name, al-Dhari'a's «سپهسالار (645:2)» (step 14.580); not a bare
            // number, «کشف الظنون (100.1 چاپ مصر)»
            $pairNamed = $named ?? self::namedRightBefore(preg_replace('/[\s:،,]*\(\s*$/u', '', $gap));
            $joined = $source && preg_match('/^\s*و\s*$/u', $gap); // «و» right after a linked citation
            // «الذریعه 18: 311 و 6: 60»، «… 3-432، 10-368»: a pair right after a linked one of a pairs_by_fit source
            $chained = $volume && $source && ! empty(self::sources()[$source]['pairs_by_fit']) && preg_match('/^\s*[و،,]\s*$/u', $gap);
            if (isset($m['jp'][0])) {
                $source = self::sourceAfter($gap, $source);
                $volume = $source ? self::volume($source, self::int($m['jv'][0])) : null;
                $link = $volume ? self::pageLink($source, $volume, self::int($m['jp'][0])) : null;
            } elseif (isset($m['db'][0])) {
                // «کشف الظنون 1-93»: in the two-volume column books (and pairs_after_name ones) a dash after the name
                // joins volume and column
                $key = $pairNamed ?? (($joined || $chained) && $volume ? $source : null);
                if ($key && ! empty(self::sources()[$key]['pairs_by_fit'])) {
                    $link = self::fittingLink($key, self::int($m['da'][0]), self::int($m['db'][0]));
                } else {
                    $volume = $key && self::pairsAfterName($key) ? self::volume($key, self::int($m['da'][0])) : null;
                    $link = $volume ? self::pageLink($key, $volume, self::int($m['db'][0])) : null;
                }
                // «مشار عربی 624-625», «معجم المطبوعات 1536-1537»: a range of columns, which tell their volume; in a page
                // text also a range written short or backwards, «ملاصدرا 871-96», «کشف الحجب 592-591», whose first
                // number was linked before readProse() took the dash (step 14.502)
                if (! $link && $named && (self::int($m['da'][0]) < self::int($m['db'][0]) || self::$citing[1] === 'page_text')
                    && ($volume = self::volumeOfColumn($named, self::int($m['da'][0])))) {
                    $key = $named;
                    $link = self::pageLink($key, $volume, self::int($m['da'][0]));
                }
                $source = $link ? $key : $source;
            } elseif (isset($m['b'][0]) && $m['sep'][0] === ':') {
                // «کشف الظنون 1: 127»: a colon joins volume and column only right after the name of a column book
                // (or of a pairs_after_name one)
                $key = $pairNamed ?? ($chained ? $source : null);
                $link = match (true) {
                    ! $key || ! self::pairsAfterName($key) => null,
                    ! empty(self::sources()[$key]['pairs_by_fit']) => self::fittingLink($key, self::int($m['a'][0]), self::int($m['b'][0])),
                    default => self::link($key, self::int($m['a'][0]), self::int($m['b'][0])),
                };
                $source = $link ? $key : $source;
            } elseif (isset($m['b'][0])) {
                $source = self::sourceAfter($gap, $source);
                // al-Dhari'a's «(سپهسالار 684/2)», «(المجلس 3705/4)»: a shelfmark, where «645:2» is a page (step 14.580)
                $link = $source && empty(self::sources()[$source]['shelfmarks'])
                    ? self::link($source, self::int($m['a'][0]), self::int($m['b'][0])) : null;
            } elseif ($volume && $joined) {
                // «130/24 و 131»: a bare page joined by «و» to the citation before it is in that citation's volume;
                // not «و 117: نشانی 7», nor «1: 94 و 2», where a column book's bare volume number follows
                $page = self::int($whole);
                $link = ! preg_match('/^\s*:/u', substr($entry, $offset + strlen($whole)))
                    && ! (isset(self::sources()[$source]['unit']) && $page <= self::sources()[$source]['volumes'])
                    ? self::pageLink($source, $volume, $page) : null;
            } else {
                // «کشف الظنون 1266»: a column counted across the volumes tells its volume by itself; not «کشف الظنون ج 1»,
                // a volume with no page (step 14.103)
                $volume = $named && ! preg_match('/(?:^|[\s،,(])ج\s*$/u', $gap) ? self::volumeOfColumn($named, self::int($whole)) : null;
                $link = $volume ? self::pageLink($named, $volume, self::int($whole)) : null;
                $source = $link ? $named : $source;
            }
            if (! $link) {
                $volume = null;
                continue;
            }

            self::pushText($segments, $gap);
            $segments[] = ['text' => $whole] + $link;
            $cursor = $offset + strlen($whole);
            $volume = $link['volume'];
        }

        self::pushText($segments, substr($entry, $cursor));

        return array_map(function ($seg) {
            unset($seg['volume']);

            return $seg;
        }, $segments);
    }

    /**
     * The source in effect after the text between two citations: a new source name switches to it,
     * any other name ends the current one, and bare numbers, «و»، «ج»، «ص»، «ش»، «رقم» or notes in parentheses keep it.
     */
    private static function sourceAfter(string $gap, ?string $current): ?string
    {
        $pieces = preg_split('/([0-9۰-۹٠-٩؛;،,:.\/\-–]+)/u', preg_replace('/\([^)]*\)/u', ' ', self::joinedName($gap)), -1, PREG_SPLIT_DELIM_CAPTURE);
        $clean = fn (string $piece) => trim(preg_replace(['/[^\p{L}\p{M}\x{200C}\s]+/u', '/(^|\s)(?:و|ج|ص|ش|رقم)(?=\s|$)/u'], ' ', $piece));
        $name = $before = '';
        for ($i = count($pieces) - 1; $i >= 0; $i -= 2) {
            if (($name = $clean($pieces[$i])) !== '') {
                // the name before it when only a comma parts them: «مشار، فارسی», «سرکیس، معجم»
                if ($i >= 2 && preg_match('/^\s*[،,]\s*$/u', $pieces[$i - 1])) {
                    $before = $clean($pieces[$i - 2]);
                }
                break;
            }
        }
        if ($name === '') {
            return $current;
        }

        foreach (array_unique(array_filter([self::normalize($name), $before === '' ? '' : self::normalize("$before $name"),
            // «ف. مجلس» in a book whose form reads «مجلس» alone
            preg_replace('/^ف (?=\p{L})/u', '', self::normalize($name))])) as $name) {
            foreach (self::sources() as $key => $src) {
                // a bare author's name after a comma says whose book the name before it is: «گنج بخش، منزوی 2257/3»
                if ($before !== '' && isset($src['bare_name']) && $name === $src['bare_name']) {
                    continue;
                }
                if (preg_match('/^' . $src['pattern'] . '$/u', $name)) {
                    // «کحاله (چاپ جدید) 286/1» cites another edition, whose pages do not match
                    return isset($src['other_edition']) && preg_match('/' . $src['other_edition'] . '[\s)]*$/u', self::normalize($gap))
                        ? null : $key;
                }
            }
        }

        return null;
    }

    /** Whether a colon or a dash right after the source's name joins volume and page (column books, and pairs_after_name). */
    private static function pairsAfterName(string $key): bool
    {
        $src = self::sources()[$key];

        return isset($src['unit']) || ! empty($src['pairs_after_name']) || ! empty($src['pairs_by_fit']);
    }

    /**
     * A pair after the name of a source cited in either order («الذریعه 15: 276» volume first, «الذریعه 387: 4» page
     * first; step 14.101): the one order whose volume and page the source has, or none when both orders fit («11: 9»).
     */
    private static function fittingLink(string $key, int $first, int $second): ?array
    {
        $fits = array_filter([[$first, $second], [$second, $first]], fn ($vp) => self::place($key, $vp[0], $vp[1], true) !== null);
        if (count($fits) !== 1 && ! ($first === $second && $fits)) {
            return null;
        }
        [$volume, $page] = reset($fits);

        return self::pageLink($key, $volume, $page);
    }

    /** The words before the number being read, for a volume_map chosen by the name in them (mapOfName). */
    private static string $gap = '';

    /** Of a volume_map keyed by the names the source is cited by, the map of the name written last before the number. */
    private static function mapOfName(array $maps): ?array
    {
        $gap = self::tightKey(self::$gap);
        $best = null;
        $at = -1;
        foreach ($maps as $name => $map) {
            $pos = mb_strrpos($gap, self::tightKey((string) $name));
            if ($pos !== false && $pos > $at) {
                [$best, $at] = [$map, $pos];
            }
        }

        return $best;
    }

    /** Fankha writes «page/volume»; the reverse order is accepted only when it is the one that fits. */
    private static function link(string $key, int $first, int $second): ?array
    {
        // a source whose cited number is not its volume but a part of the site's volumes (volume_map, step 14.567):
        // Monzavi's «طبقات 488/12» is page 488 of the twelfth century, the site's volume 9; of a century in several
        // volumes, the one whose pages hold the page
        if ($map = self::sources()[$key]['volume_map'] ?? null) {
            // a map for each name the source is cited by: Fuqaha's «الكرام البررة 590/2» is the Tabaqat's volume 11 and its
            // «نقباء البشر 1097/3» volume 15 (step 14.618); the name last written before the pair chooses
            if (! is_int(array_key_first($map)) && ! ($map = self::mapOfName($map))) {
                return null;
            }
            [$n, $page] = empty(self::sources()[$key]['volume_first']) ? [$second, $first] : [$first, $second];
            // the bounds of what the site shows of it: images, text, or only the pages its volumes have
            $bounds = self::sources()[$key]['viewer'] ?? self::sources()[$key]['text'] ?? self::sources()[$key]['plain'] ?? [];
            $holding = array_values(array_filter((array) ($map[$n] ?? []), fn ($v) => isset($bounds['last_pages'][$v])
                && $page >= ($bounds['first_pages'][$v] ?? 1) && $page <= $bounds['last_pages'][$v]));

            return count($holding) === 1 ? self::pageLink($key, (int) $holding[0], $page) : null;
        }
        // a source cited «volume/page» (the Masjid-e A'zam catalogue's «مرعشی 16/ 275», step 14.504): that order only
        if (! empty(self::sources()[$key]['volume_first'])) {
            return ($volume = self::volume($key, $first)) ? self::pageLink($key, $volume, $second) : null;
        }
        // the book's own volume numbers first: «هدیة العارفین 2/6» is column 6 of volume 2, not column 2 of «6»
        foreach ([false, true] as $series) {
            if ($volume = self::volume($key, $second, $series)) {
                return self::pageLink($key, $volume, $first);
            }
            if ($volume = self::volume($key, $first, $series)) {
                return self::pageLink($key, $volume, $second);
            }
        }

        return null;
    }

    /**
     * The volume and page two numbers of a citation of the source name, «page:volume» as the source writes them or,
     * when only that fits, «volume:page» (al-Dhari'a's «(7:182)»); null when neither is a page the source has (its
     * viewer's or text's first and last pages, where the config gives them). $ordered: the first is the volume, as in
     * «ج 7 ص 161». Shared by the links in a source's own page texts (step 13.155, App\Support\PageLinks\References).
     *
     * @return ?array{0: int, 1: int}  [volume, page]
     */
    public static function place(string $key, int $first, int $second, bool $ordered = false): ?array
    {
        $src = self::sources()[$key] ?? null;
        if (! $src) {
            return null;
        }
        // a page of the images or of the text: the History of Tazkiras has images of volume 1 and text of both (step 14.780)
        $within = fn (array $bounds, int $v, int $p) => $p >= ($bounds['first_pages'][$v] ?? 1)
            && (! isset($bounds['last_pages']) || $p <= ($bounds['last_pages'][$v] ?? 0));
        $holds = fn (int $v, int $p) => $v >= 1 && $v <= $src['volumes'] && (isset($src['viewer']) || isset($src['text'])
            ? (isset($src['viewer']) && $within($src['viewer'], $v, $p)) || (isset($src['text']) && $within($src['text'], $v, $p))
            : $within([], $v, $p));
        foreach ($ordered ? [[$first, $second]] : [[$second, $first], [$first, $second]] as [$volume, $page]) {
            if ($holds($volume, $page)) {
                return [$volume, $page];
            }
        }

        return null;
    }

    /**
     * The volume a cited volume number stands for: one of the source's own, or one of its series_volumes
     * (the Beirut reprint numbers the Istanbul set on, so Idah's volumes are 3-4 there and Hadiyya's 5-6).
     */
    private static function volume(string $key, int $n, bool $series = true): ?int
    {
        $src = self::sources()[$key];
        if ($n >= 1 && $n <= $src['volumes']) {
            return $n;
        }

        return $series ? $src['series_volumes'][$n] ?? null : null;
    }

    /**
     * The volume holding a column, for a source whose column count runs on across volumes (first_pages); for a text
     * source, the one volume whose pages hold it («فهرستواره منزوی 3259» is in volume 5, «… 125» in any of five).
     */
    private static function volumeOfColumn(string $key, int $column): ?int
    {
        // a book whose bare numbers after its name are shelfmarks, not pages: al-Dhari'a's «(المجلس 1967)» (step 14.580)
        if (! empty(self::sources()[$key]['shelfmarks'])) {
            return null;
        }
        // the volume a name without one stands for: Monzavi's «ف. ملک، فارسی : ۵۸» is volume 2 of the Malek catalogue,
        // «ف. ملک، مجموعه‌ها : ۱۲۷» volume 5 (step 14.982)
        if ($bare = self::sources()[$key]['bare_volumes'] ?? null) {
            return self::mapOfName(array_map(fn ($v) => [$v], $bare))[0] ?? null;
        }
        if ($text = self::sources()[$key]['text'] ?? null) {
            // «مشار 591»: a source whose bare columns Fankha took from another printing
            if (($text['bare'] ?? true) === false) {
                return null;
            }
            $holding = array_keys(array_filter($text['last_pages'], fn ($last, $v) => $column >= ($text['first_pages'][$v] ?? 1) && $column <= $last, ARRAY_FILTER_USE_BOTH));

            return count($holding) === 1 ? $holding[0] : null;
        }
        // a source the site shows nothing of: one volume holds every page, or one volume's pages hold it
        if ($plain = self::sources()[$key]['plain'] ?? null) {
            if (self::sources()[$key]['volumes'] === 1) {
                return $column <= ($plain['last_pages'][1] ?? PHP_INT_MAX) ? 1 : null;
            }
            $holding = array_keys(array_filter($plain['last_pages'], fn ($last, $v) => $column >= ($plain['first_pages'][$v] ?? 1) && $column <= $last, ARRAY_FILTER_USE_BOTH));

            return ! empty($plain['first_pages']) && count($holding) === 1 ? $holding[0] : null;
        }
        $viewer = self::sources()[$key]['viewer'] ?? [];
        // a book of one volume with page images only: «مکتبة العلامة الحلی ص 191» (step 14.519)
        if ($viewer && self::sources()[$key]['volumes'] === 1) {
            return $column >= ($viewer['first_pages'][1] ?? 1) && $column <= ($viewer['last_pages'][1] ?? 0) ? 1 : null;
        }
        // only when every volume's pages are known and one of them holds the page: of the Pakistan union catalogue, with
        // two of its fourteen volumes ranged, «مشترک پاکستان 11-747» is not page 11 of volume 5 (step 14.590)
        if (empty($viewer['first_pages']) || count($viewer['last_pages']) < self::sources()[$key]['volumes']) {
            return null;
        }
        $holding = array_keys(array_filter($viewer['last_pages'], fn ($last, $v) => $column >= ($viewer['first_pages'][$v] ?? 1) && $column <= $last, ARRAY_FILTER_USE_BOTH));

        return count($holding) === 1 ? $holding[0] : null;
    }

    /** The source whose name ends the text before a number, with at most «:»، «،» or «(چاپ استانبول)» between. */
    private static function namedRightBefore(string $gap): ?string
    {
        $gap = preg_replace(['/\(\s*چاپ استانبول\s*\)/u', '/[\s:،,]+$/u'], ['', ''], $gap);
        // a dash between two words parts them as a comma does, «ملك - طهران 1:56» in the Kalam heritage (step 14.625)
        $gap = preg_replace('/(?<=[\p{L}\p{M}])\s+-\s+(?=\p{L})/u', '، ', $gap);
        $gap = self::joinedName($gap);
        // a comma stays, for a name it parts («مشار، فارسی»); sourceAfter reads the last name
        $last = preg_split('/[0-9۰-۹٠-٩؛;:.\/\-–()]+/u', $gap);

        return preg_match('/\p{L}$/u', $gap) ? self::sourceAfter(end($last), null) : null;
    }

    /** «ف. دانشگاه», Monzavi's short for «فهرست دانشگاه» (step 14.982), as the one name it is: «ف دانشگاه». */
    private static function joinedName(string $gap): string
    {
        return preg_replace('/(?<![\p{L}\p{M}])ف\s*[.،,_ـ]+\s*(?=\p{L})/u', 'ف ', $gap);
    }

    private static function pageLink(string $key, int $volume, int $page): ?array
    {
        $src = self::sources()[$key];
        if ($page < 1) {
            return null;
        }
        // the first volumes of the series are another source's (volumes_in, step 14.514): «دانشگاه 1491/5» is the Meshkat
        // catalogue's, shown as the citing source's form of it shows it, else as a page the site may have
        if (($in = $src['volumes_in'] ?? null) && $volume >= 1 && $volume <= $in['to']) {
            $placed = self::volumeIn($in, $volume, $page);

            return match (true) {
                $placed === null => null,
                isset(self::sources()[$in['source']]) => self::pageLink($in['source'], $placed, $page),
                default => ['title' => "{$in['label']}، ج {$placed}، ص {$page}", 'volume' => $placed,
                    'cite' => ['source' => $in['source'], 'volume' => $placed, 'page' => $page]],
            };
        }

        $unit = $src['unit'] ?? 'ص';
        $link = isset($src['url']) && $volume <= ($src['url_volumes'] ?? $src['volumes']) ? [
            'url' => strtr($src['url'], ['{volume}' => $volume, '{page}' => $page]),
            'title' => "{$src['label']}، ج {$volume}، {$unit} {$page} — {$src['site']}",
        ] : null;
        $viewer = $src['viewer'] ?? null;
        // a source whose cited pages are not its images' (Sezgin: the German GAS page, step 14.527): the map places them
        if ($viewer && isset($viewer['map'])) {
            if ($at = self::mappedPage($viewer, $volume, $page)) {
                $link = [
                    'url' => $link['url'] ?? '#',
                    'title' => "دیدن برگۀ {$src['label']}، ج {$volume}، {$unit} {$page}",
                    'viewer' => self::mappedViewer($viewer, $volume, $page, $at),
                ];
            }
            $viewer = null;
        }
        // «نسخه‌های منزوی 3298/2»: a page of another volume of the run is in that one (as textVolume for a text source)
        if ($viewer && isset($viewer['runs']) && ($held = self::textVolume($viewer, $volume, $page))) {
            $volume = $held;
        }
        if ($viewer && $page >= ($viewer['first_pages'][$volume] ?? 1) && $page <= ($viewer['last_pages'][$volume] ?? 0)
            && ! in_array($page, $viewer['missing'][$volume] ?? [], true)) {
            $link = [
                'url' => $link['url'] ?? '#',
                'title' => "دیدن برگۀ {$src['label']}، ج {$volume}، {$unit} {$page}",
                'viewer' => ['catalog' => $viewer['catalog'], 'catalogName' => $viewer['name'], 'volume' => $volume, 'page' => $page],
            ];
        }

        // a source the site has as text only: the citation opens the printed page's text
        if (! $link && isset($src['text']) && ($volume = self::textVolume($src['text'], $volume, $page))) {
            $link = [
                'url' => route('source-pages.show', [$src['text']['catalog'], $volume, $page]),
                'title' => "متن {$src['label']}، ج {$volume}، {$unit} {$page}",
                'internal' => true,
            ];
        }

        // a source the site shows nothing of (step 14.57): the citation is read, within the pages its volume holds, and not linked
        if (! $link && isset($src['plain']) && $page >= ($src['plain']['first_pages'][$volume] ?? 1)
            && (! isset($src['plain']['last_pages'][$volume]) || $page <= $src['plain']['last_pages'][$volume])) {
            $link = ['title' => "{$src['label']}، ج {$volume}، {$unit} {$page}"];
        }

        return $link !== null ? $link + ['volume' => $volume, 'cite' => ['source' => $key, 'volume' => $volume, 'page' => $page]] : null;
    }

    /**
     * The image a cited page opens, for a viewer with a page map (config viewer.map, a JSON file in database/data of
     * volume -> cited page -> [catalog, page]): Sezgin is cited by the German GAS's pages, which the Arabic edition
     * prints in its margin, and its volumes 1 and 2 come in parts paged from 1, each a catalog of its own (sezgin-p2 …).
     * Null for a page the map does not place, or a viewer without a map.
     *
     * @return ?array{0: string, 1: int}
     */
    public static function mappedPage(array $viewer, int $volume, int $page): ?array
    {
        if (! isset($viewer['map'])) {
            return null;
        }
        $map = self::$pageMaps[$viewer['map']] ??= json_decode((string) @file_get_contents(database_path('data/' . $viewer['map'])), true) ?: [];
        $at = $map[$volume][$page] ?? null;

        return $at ? [(string) $at[0], (int) $at[1]] : null;
    }

    /**
     * The viewer detail of a page a page map placed: the image's catalog and page, with the cited page and, where they
     * differ, the printed page of the image in words («جزء ۳، ص ۲۹۱ چاپ عربی»), for the card's heading on the work page.
     */
    public static function mappedViewer(array $viewer, int $volume, int $page, array $at): array
    {
        $part = preg_match('/-p(\d+)$/', $at[0], $m) ? (int) $m[1] : (in_array($volume, $viewer['parted'] ?? [], true) ? 1 : null);
        $printed = $part ? "جزء {$part}، ص {$at[1]} چاپ عربی" : ($at[1] !== $page ? "ص {$at[1]} چاپ عربی" : null);

        return ['catalog' => $at[0], 'catalogName' => $viewer['name'], 'volume' => $volume, 'page' => $at[1], 'cited' => $page]
            + ($printed ? ['printed' => $printed] : []);
    }

    /**
     * The volume of a volumes_in source a cited volume and page are in: the cited one when it holds the page, else the
     * one volume of its run that does («دانشگاه 3-973»: the Meshkat catalogue's volume 3 in five parts, registered as
     * volumes 3-7, numbers its pages on through them, so page 973 is in volume 4). A run is the volumes each of whose
     * first page comes after the last of the one before. Null when no volume holds the page or its pages are unknown.
     */
    private static function volumeIn(array $in, int $volume, int $page): ?int
    {
        $first = $in['bounds']['first_pages'] ?? [];
        $last = $in['bounds']['last_pages'] ?? [];
        $holds = fn (int $v) => isset($last[$v]) && $page >= ($first[$v] ?? 1) && $page <= $last[$v];
        if ($holds($volume)) {
            return $volume;
        }
        $goesOn = fn (int $v) => isset($last[$v - 1]) && ($first[$v] ?? 1) > $last[$v - 1];
        $run = [$volume];
        for ($v = $volume; $v > 1 && $goesOn($v); $v--) {
            $run[] = $v - 1;
        }
        for ($v = $volume + 1; $v <= $in['to'] && $goesOn($v); $v++) {
            $run[] = $v;
        }
        $holding = array_values(array_filter($run, $holds));

        return count($holding) === 1 ? $holding[0] : null;
    }

    /**
     * The volume of a text source that holds the page: the cited one, or another of its run when the cited one does
     * not («فهرستواره منزوی 3257/4» is in volume 5, whose pages go on from volume 4's). Null for a source with no text
     * in config/bibliography.php, or a page none of its volumes holds.
     */
    public static function textVolume(array|string $text, int $volume, int $page): ?int
    {
        if (is_string($text) && ! ($text = self::sources()[$text]['text'] ?? null)) {
            return null;
        }
        $holds = fn (int $v) => $page >= ($text['first_pages'][$v] ?? 1) && $page <= ($text['last_pages'][$v] ?? 0);
        if ($holds($volume)) {
            return $volume;
        }
        foreach ($text['runs'] ?? [] as $run) {
            if (in_array($volume, $run, true)) {
                foreach ($run as $v) {
                    if ($holds($v)) {
                        return $v;
                    }
                }
            }
        }

        return null;
    }

    private static function pushText(array &$segments, string $text): void
    {
        if ($text !== '') {
            $segments[] = ['text' => $text];
        }
    }

    private static function int(string $digits): int
    {
        // Persian digits, and the Arabic ones of an Arabic book's page text (eshia's Ahl al-Bayt, step 14.515)
        return (int) strtr($digits, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    /**
     * The citations inside running text, a page of a catalogue or bibliography («… [الذريعة 69/13]»، «(ذریعه 1004/9)»),
     * as segments() gives them: there a source's name is the whole text before a number, here it is the words right
     * before it, so each name a source's pattern matches, followed by its numbers, is read on its own. Monzavi's
     * «همان‌جا 453/3» (ibid) cites the book of the citation right before it: it is linked when that one was, and a
     * citation of a book the site lacks («مشترک 46/7») in between leaves it plain.
     *
     * @return list<array{text: string, url?: string, title?: string, viewer?: array, internal?: bool, cite?: array}>
     */
    public static function inProse(string $text, ?string $citing = null, string $before = ''): array
    {
        // as the source of the page cites the others, the forms of any source included; $before, the words that come
        // before the text on its line, for a contextual name (step 14.532)
        [$was, $wasBefore] = [self::$citing, self::$before];
        self::$citing = [$citing ?? 'fankha', 'page_text'];
        self::$before = $before;
        try {
            return self::withLead($text) ?? self::readProse($text);
        } finally {
            [self::$citing, self::$before] = [$was, $wasBefore];
        }
    }

    /**
     * The numbers of a piece of a page that a mark parts from the name before them, al-Dhari'a's «(OBالمجلس 530:3)»,
     * «WBفهرست المجلس 601:3», «(OBالمجلس) كما في WBفهرسها 692:3» (step 14.580): read with the words that end the piece
     * before on its line, as if no mark came between; what those words hold is left out, and a citation that would run
     * across them reads nothing more than the piece alone. Null when the piece does not start with a number.
     */
    private static function withLead(string $text): ?array
    {
        if (self::$before === '' || ! preg_match('/^[\s:،,(]*(?:ج\s*)?[0-9۰-۹٠-٩]/u', $text)) {
            return null;
        }
        $line = preg_replace('/^.*\n/su', '', self::$before);
        if (! preg_match('/[\p{L})][\s:،,(]*$/u', $line)) {
            return null;
        }
        $lead = mb_substr($line, -60);
        [$wasBefore, self::$before] = [self::$before, mb_substr(self::$before, 0, -mb_strlen($lead))];
        try {
            $segments = self::readProse($lead . $text);
        } finally {
            self::$before = $wasBefore;
        }
        $skip = mb_strlen($lead);
        $out = [];
        foreach ($segments as $seg) {
            $length = mb_strlen($seg['text']);
            if ($skip >= $length) {
                $skip -= $length;
                continue;
            }
            if ($skip > 0) {
                if (isset($seg['cite'])) {
                    return null;
                }
                $seg['text'] = mb_substr($seg['text'], $skip);
                $skip = 0;
            }
            $out[] = $seg;
        }

        return array_filter($out, fn ($seg) => isset($seg['cite'])) ? array_values($out) : null;
    }

    /** The words before the text inProse() reads, on its line (step 14.532). */
    private static string $before = '';

    private static function readProse(string $text): array
    {
        // «ج 4 ص 424» and «… و ج 4 ص 52» after it (step 14.103), or «791/9», «1:28», «ج 9»; and the volume-and-page
        // citations joined to it by «و» or «،» («الذریعة 105/19 و 183/17 و 967/9»), which segments() reads as the same book's
        $volumePage = 'ج\s*[0-9۰-۹٠-٩]+\s*[،,]?\s*(?:-\s*)?(?:صص|ص|ستون)\s*[0-9۰-۹٠-٩]+';
        $pair = '[0-9۰-۹٠-٩]+\s*[\/:]\s*[0-9۰-۹٠-٩]+';
        // two numbers joined by a dash, «ذریعه 6-240» (the Masjid-e A'zam catalogue's volume and page) or «مشار عربی
        // 624-625», read by segments() as it reads them in a bibliography: a pair of a pairs_by_fit or pairs_after_name
        // source, else a range of columns; not the start of «240/6», nor a pair whose second number goes on («3-850/2»)
        $dash = '[0-9۰-۹٠-٩]+\s*-\s*[0-9۰-۹٠-٩]+(?!\s*[\/:0-9۰-۹٠-٩])';
        // and a bare page after «و» that ends the citation («نسخه‌های منزوی 4090/6 و 4215]»), which segments() puts in the
        // volume before it; not «و 5 نسخه», a count
        $bare = '[0-9۰-۹٠-٩]+(?![0-9۰-۹٠-٩])(?=\s*(?:[؛;\]\)،,.]|$|و\s))';
        $number = '(?:(?:' . $volumePage . '|' . $dash . '|(?:ج\s*)?[0-9۰-۹٠-٩]+(?:\s*[\/:]\s*[0-9۰-۹٠-٩]+)?)(?:\s*[و،,]\s*(?:' . $volumePage . '|' . $dash . '|' . $pair . ')|\s*و\s*' . $bare . ')*)';
        // Monzavi's «ذریعه (3) 791/9»: the part of a volume printed in parts, whose pages run on through them
        $part = '(?:\(\s*[0-9۰-۹٠-٩]{1,2}\s*\)\s*)?';
        $context = self::contextual();
        // Tabaqat's «ذكرناه في (الذريعة) ج 7 ص 284»: the name in parentheses; al-Dhari'a's «فهرس مدرسة سپهسالار (ج 2 - ص
        // 415)», «(المجلس 365:3»: the numbers in them, a pair or a volume and page (step 14.580). A name may follow a «و» written on it,
        // «ومعجم المؤلّفين ٨ / ٢٩٦»، «والوافي بالوفيات» (step 14.524), when nothing is written on the «و»
        $regex = self::$proseRegex[implode('|', self::$citing)] ??= '/(?:(?<![\p{L}\p{M}])|(?<=(?<![\p{L}\p{M}])و))(?<name>' . implode('|', array_map(fn ($s) => '(?:' . $s['pattern'] . ')', self::sources()))
            . ')(?![\p{L}\p{M}])\)?[\s:،,]*(?:\((?=\s*(?:ج\s*)?[0-9۰-۹٠-٩]+\s*(?:[\/:،,-]|ص))\s*)?' . $part . $number
            . '|(?<![\p{L}\p{M}])(?<ibid>همان ?جا)[\s:،,]*' . $part . '(?<at>' . $number . ')'
            // a name the citing source gives a book by the words before it (config page_links.<code>.contextual, step
            // 14.525): Ahl al-Bayt's «في مكتبة … المرعشي … رقم ٤٦٣٨ ، ذكرت في فهرسها ١٢ / ٢٠٦», the library's catalogue
            . ($context ? '|(?<![\p{L}\p{M}])(?<context>' . $context['names'] . ')(?![\p{L}\p{M}])[\s:،,]*(?:\((?=\s*(?:ج\s*)?[0-9۰-۹٠-٩]+\s*(?:[\/:،,-]|ص))\s*)?' . $part . '(?<cat>' . $number . ')' : '')
            . '|(?<other>[0-9۰-۹٠-٩]+\s*\/\s*[0-9۰-۹٠-٩]+)/u';

        // the text as the patterns read it, a character for a character, and where each stands in the text
        $chars = mb_str_split($text);
        $plain = '';
        $at = [];
        foreach ($chars as $i => $c) {
            $c = strtr($c, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', "\u{200C}" => ' ']);
            if ($c === 'ـ' || preg_match('/^[\x{064B}-\x{0652}]$/u', $c)) {
                continue;
            }
            $plain .= $c;
            $at[] = $i;
        }
        $at[] = count($chars);
        $plain = self::evened($plain);
        $original = fn (int $byte, string $match) => [$at[mb_strlen(substr($plain, 0, $byte))], $at[mb_strlen(substr($plain, 0, $byte)) + mb_strlen($match)]];
        $slice = fn (int $from, int $to) => implode('', array_slice($chars, $from, $to - $from));

        $out = [];
        $from = 0;
        // the name of the last book cited, as written, while it is one of the site's
        $last = null;
        preg_match_all($regex, $plain, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($found as $m) {
            [$start, $end] = $original($m[0][1], $m[0][0]);
            if (isset($m['name'][0])) {
                $piece = $slice($start, $end);
                $segments = self::segments(self::evened($piece));
                // the words as they are written, where a sign was read as a space
                $done = 0;
                foreach ($segments as &$seg) {
                    $seg['text'] = mb_substr($piece, $done, $length = mb_strlen($seg['text']));
                    $done += $length;
                }
                unset($seg);
                if (! array_filter($segments, fn ($seg) => isset($seg['cite']))) {
                    $last = null;
                    continue;
                }
                [$nameStart, $nameEnd] = $original($m['name'][1], $m['name'][0]);
                $last = $slice($nameStart, $nameEnd);
            } elseif (isset($m['ibid'][0])) {
                if ($last === null) {
                    continue;
                }
                // ibid: the numbers read as if the last book's name came before them
                [$numberStart] = $original($m['at'][1], $m['at'][0]);
                $cited = array_values(array_filter(self::segments($last . ' ' . $slice($numberStart, $end)), fn ($seg) => isset($seg['cite'])));
                if (! $cited) {
                    continue;
                }
                $segments = [['text' => $slice($start, $numberStart)], ['text' => $slice($numberStart, $end)] + $cited[0]];
            } elseif (isset($m['context'][0])) {
                // the last library the words before it name, within the window, gives the book's name; its numbers are
                // read as if that name came before them, as an ibid's are
                // the words before it on its line, past a link that parts them (step 14.532), spelt as the text is read
                $prior = preg_replace('/[\x{064B}-\x{0652}ـ]/u', '', strtr(self::$before, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه',
                    'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', "\u{200C}" => ' ']));
                $before = mb_substr($prior . substr($plain, 0, $m[0][1]), -($context['window'] ?? 250));
                // within the copy's own clause, «نسخة في …» or «وأخرى …»: an earlier copy's library is another's
                if (isset($context['clause']) && preg_match_all('/' . $context['clause'] . '/u', $before, $c, PREG_OFFSET_CAPTURE)) {
                    $before = substr($before, end($c[0])[1]);
                }
                // Dena's «[ف: ۱ - ۱۱۶]» (step 14.559): the catalogue of the library of its own copy line, «(تهران - ملک ش: …)»
                if (! empty($context['line_libraries'])) {
                    [$numberStart] = $original($m['cat'][1], $m['cat'][0]);
                    $link = self::lineLibraryLink($m['context'][0], $before, substr($plain, 0, $m[0][1]), $slice($numberStart, $end), $context);
                    $last = null;
                    if (! $link) {
                        continue;
                    }
                    $segments = [['text' => $slice($start, $numberStart)], ['text' => $slice($numberStart, $end)] + $link];
                    if ($start > $from) {
                        $out[] = ['text' => $slice($from, $start)];
                    }
                    array_push($out, ...$segments);
                    $from = $end;

                    continue;
                }
                $name = null;
                $best = -1;
                // the libraries the site has a catalogue of come first; any other library («''») named last reads nothing
                foreach ($context['libraries'] as $pattern => $as) {
                    if (preg_match_all('/' . $pattern . '/u', $before, $l, PREG_OFFSET_CAPTURE) && ($pos = end($l[0])[1]) > $best) {
                        [$best, $name] = [$pos, $as];
                    }
                }
                $name = $name === '' ? null : $name;
                [$numberStart] = $original($m['cat'][1], $m['cat'][0]);
                $cited = $name ? array_values(array_filter(self::segments($name . ' ' . $slice($numberStart, $end)), fn ($seg) => isset($seg['cite']))) : [];
                $last = null;
                if (! $cited) {
                    continue;
                }
                $segments = [['text' => $slice($start, $numberStart)], ['text' => $slice($numberStart, $end)] + $cited[0]];
            } else {
                // a citation of a book the site lacks: an ibid after it is that book's
                $last = null;
                continue;
            }
            if ($start > $from) {
                $out[] = ['text' => $slice($from, $start)];
            }
            array_push($out, ...$segments);
            $from = $end;
        }
        if ($from < count($chars)) {
            $out[] = ['text' => implode('', array_slice($chars, $from))];
        }

        return $out;
    }

    /** Dena's «[سنا: ف - ۱ - ۳۹۵]» (vols 4 and 5, step 14.993) as its «[سنا ف: ۱ - ۳۹۵]», a space for a sign: no length changes. */
    private static function evened(string $s): string
    {
        return preg_replace('/(?<=\p{L}):(\s*ف\s*)-(?=\s*[0-9۰-۹]+\s*-\s*[0-9۰-۹])/u', ' $1 ', $s) ?? $s;
    }

    private static function normalize(string $s): string
    {
        $s = strtr($s, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', "\u{200C}" => ' ', 'ـ' => '']);
        $s = preg_replace('/[\x{064B}-\x{0652}]/u', '', $s);

        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    /** The sources and how Fankha cites them: source_citation_forms, with config/bibliography.php's display details (step 14.57). */
    /**
     * The citing source's contextual names (config page_links.<code>.contextual, step 14.525): names, a regex of the
     * words that stand for a book named before them («فهرسها»); libraries, a regex of each way the text names a
     * library => the name its citation forms read that library's catalogue by; window, how far back to look.
     */
    private static function contextual(): ?array
    {
        $config = self::$citing[1] === 'page_text' ? config('page_links.' . self::$citing[0] . '.contextual') : null;

        if (! $config || (empty($config['libraries']) && empty($config['line_libraries']))) {
            return null;
        }
        // the catalogues a copy line names by a name of their own before «ف» («[عکسی ف: ۱ - ۲]», step 14.562): the names
        // of the keys «series@city|library» of line_library, a space allowed between any two letters as the OCR parts them
        if (! empty($config['line_libraries'])) {
            $series = array_unique(array_filter(array_map(fn ($key) => str_contains($key, '@') ? strstr($key, '@', true) : null,
                array_keys(self::lineLibraries()))));
            usort($series, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $spaced = array_map(fn ($name) => implode('\\s*', array_map(fn ($c) => preg_quote($c, '/'), mb_str_split($name))), $series);
            $config['names'] = implode('|', [...$spaced, '(?:' . $config['names'] . ')']);
        }

        return $config;
    }

    /** The line_library keys of the citing source's forms, tight («city|library», «…#volume», «series@…») => source code. */
    private static function lineLibraries(): array
    {
        return self::$lineLibraries[self::$citing[0]] ??= (function () {
            $map = [];
            foreach (self::sources() as $code => $src) {
                foreach ((array) ($src['line_library'] ?? []) as $key) {
                    $map[self::tightKey($key)] = $code;
                }
            }

            return $map;
        })();
    }

    /** @var array<string, array<string, string>> by citing source: «city|library» or «city|library#volume», tight => source code */
    private static array $lineLibraries = [];

    /**
     * The link of a citation of «the library's catalogue» on a union catalogue's copy line (Dena, step 14.559): «۶۵۹۹۷.
     * (تهران - ملک ش: ۲۷۳۹) … / [ف: ۱ - ۱۱۶]» is volume 1, page 116 of the catalogue the citing source's forms give
     * that library by their option line_library («تهران|ملک», or «تهران|سلطنتی#7» for one volume of a series whose
     * volumes are separate books). The name must stand right after «[» (context.after), so that «[اهدائی ف: 250]» is not
     * read; the copy line is the last one before it, with no other copy's number («۶۵۹۹۸.») in between.
     */
    private static function lineLibraryLink(string $name, string $before, string $plainBefore, string $numbers, array $context): ?array
    {
        if (isset($context['after']) && ! preg_match('/(?:' . $context['after'] . ')$/u', $plainBefore)) {
            return null;
        }
        // the copy line, Dena's «(تهران - ملک ش: ۲۷۳۹)», or as the citing source writes it (contextual.line: Fankha's «تهران؛
        // ملک؛ شماره نسخه: ۲۷۳۹», step 14.595); its first group the city, its second the library
        $header = $context['line'] ?? '\(\s*([^()\-\n]{2,30}?)\s*-\s*([^()\n]{2,60}?)\s+ش\s*:';
        if (! preg_match_all('/' . $header . '/u', $before, $lines, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $line = end($lines);
        // another copy's line begun after it, «۶۵۹۹۸. (», whose library it does not name
        if (preg_match('/' . ($context['next'] ?? '[0-9۰-۹]+\s*\.\s*\(') . '/u', substr($before, $line[0][1] + strlen($line[0][0])))) {
            return null;
        }
        [$city, $library] = [$line[1][0], $line[2][0]];
        if (preg_match('/^(.+?)\s+-\s+(.+)$/u', $library, $two)) {
            [$city, $library] = [$two[1], $two[2]];
        }
        $digits = fn (string $d) => (int) strtr($d, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        if (preg_match('/^\s*([0-9۰-۹]{1,3})\s*-\s*([0-9۰-۹]{1,5})\s*$/u', $numbers, $n)) {
            [$volume, $page] = [$digits($n[1]), $digits($n[2])];
        } elseif (preg_match('/^\s*([0-9۰-۹]{1,5})\s*$/u', $numbers, $n)) {
            [$volume, $page] = [null, $digits($n[1])];
        } else {
            return null;
        }
        $map = self::lineLibraries();
        $key = self::tightKey($city . '|' . $library);
        // «[عکسی ف: …]»: the catalogue of that name of the line's library (step 14.562)
        if (($series = self::tightKey($name)) !== 'ف') {
            $key = "{$series}@{$key}";
        }
        $code = ($volume !== null ? $map["{$key}#{$volume}"] ?? null : null) ?? $map[$key] ?? null;
        if (! $code) {
            return null;
        }
        // «[ف: ۲۶۵]», a page of a catalogue of one volume
        if ($volume === null) {
            if ((self::sources()[$code]['volumes'] ?? 0) !== 1) {
                return null;
            }
            $volume = 1;
        }

        return self::pageLink($code, $volume, $page);
    }

    /** A library's key as the reader spells it, without spaces (the OCR parts words: «م جلس»). */
    private static function tightKey(string $key): string
    {
        $key = preg_replace('/[\x{064B}-\x{0652}ـ]/u', '', strtr($key, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']));

        return preg_replace('/[\s\x{200C}]+/u', '', $key);
    }

    private static function sources(): array
    {
        return \App\Sources\CitationForms::sources(...self::$citing);
    }

    /** Drops what was built from the citation forms, after one of them changed. */
    public static function forget(): void
    {
        self::$proseRegex = [];
        self::$lineLibraries = [];
    }
}
