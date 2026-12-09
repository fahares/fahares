<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * The verses Fankha quotes in a record's fields (a work's description, the incipits and explicits of a work or a copy),
 * set as the page texts set a poem (backlog item 120): PrintedPage::poem(), two hemistichs a row, centred. Built when
 * shown; the data keeps Fankha's marks.
 *
 * Fankha parts the hemistichs of a verse with «××» (on the production copy, 9 Dec 2026: about 41,000 in the copies'
 * incipits and explicits, 5,000 in the works' fields), now and then with spaces inside («× ×») or none around it,
 * the verses of a stanza with «×××», and the lines of the print, verse or prose, with « / ». A lone «×» parts
 * hemistichs too (some 200 times), but only between two words: «2×3» and «21×30 سم» are sizes.
 *
 * A line that is partly prose keeps its prose apart: a poem starts after the last stop, colon, ellipsis or opening
 * guillemet before its first «××» (or after the « / » before it), and ends at the first stop, closing guillemet or
 * bracket after its last hemistich (or at the « / » after it). Prose between two hemistichs («…جهانگیر» (32پ) و جای
 * دیگر می‌نویسد: «آحاد به…») parts two poems. A guillemet that a hemistich opens and closes («مقبل») is the poet's
 * name, not the quote's edge. Verses on consecutive lines of the print make one poem. Prose that runs on after a
 * hemistich with no stop («…در زبان آفرین امروز بامداد…») cannot be told from it and stays in it.
 */
class Verses
{
    /** Two or more «×», spaces allowed between them; or a lone «×» between two letters of Arabic script */
    private const MARK = '/\s*×(?:\s*×)+\s*|(?<=\p{Arabic})(?<![۰-۹٠-٩])\s*×\s*(?=\p{Arabic})(?![۰-۹٠-٩])/u';

    /** A line of the print: « / », or «/» with a space on one side, not inside a number («16/5») */
    private const LINE = '/(?<![\d۰-۹])(?:\s+\/\s*|\s*\/\s+)(?![\d۰-۹])/u';

    /** Where prose ends before a hemistich: a stop, colon or semicolon, an ellipsis, a closing bracket, a «« */
    private const BEFORE = '/(?:\.{2,}|…|[.:;؛؟!)\]]|«)\s*/u';

    /** Where prose starts after a hemistich: a stop, colon or semicolon, an ellipsis, a bracket, a »» */
    private const AFTER = '/\s*(?:\.{2,}|…|[.:;؛؟!»(\[])/u';

    /** Stops that end a hemistich rather than start the prose after it */
    private const STOPS = '/^(?:\.{2,}|…|[.؛؟!])+/u';

    /** Whether the text holds a verse at all: the cheap test before the parse */
    public static function has(?string $text): bool
    {
        return $text !== null && str_contains($text, '×') && preg_match(self::MARK, $text) === 1;
    }

    /**
     * The text as HTML: escaped, its verses as poems and the rest as it was (line breaks kept for whitespace-pre-line).
     * A text without verses comes back only escaped.
     */
    public static function html(?string $text): HtmlString
    {
        $text = (string) $text;
        if (! self::has($text)) {
            return new HtmlString(e($text));
        }

        // a poem is a block of its own: no line break before or after it, as on the pages (PrintedPage::lines())
        $html = '';
        $poemEnds = false;
        foreach (explode("\n", $text) as $i => $line) {
            $pieces = self::pieces($line);
            if ($i > 0 && ! $poemEnds && ! is_array($pieces[0] ?? null)) {
                $html .= "\n";
            }
            $html .= self::line($pieces);
            $poemEnds = is_array(end($pieces));
        }

        return new HtmlString($html);
    }

    /**
     * The pieces of one line: prose (strings) and poems (lists of verses, each a list of hemistichs), in order.
     *
     * @return array<int, string|array<int, array<int, string>>>
     */
    public static function pieces(string $line): array
    {
        if (! self::has($line)) {
            return [$line];
        }

        // the line's lines of print, each prose or poems, and the marks between them
        $chunks = preg_split(self::LINE, $line);
        preg_match_all(self::LINE, $line, $slashes);
        $seq = [];
        foreach ($chunks as $i => $chunk) {
            array_push($seq, ...self::chunk($chunk));
            if (isset($slashes[0][$i])) {
                $seq[] = ['br', $slashes[0][$i]];
            }
        }

        // a line mark next to a poem goes, the poem's own break takes its place; poems that meet make one
        $kept = [];
        foreach ($seq as $i => $item) {
            if ($item[0] === 'br' && (($seq[$i - 1][0] ?? null) === 'poem' || ($seq[$i + 1][0] ?? null) === 'poem')) {
                continue;
            }
            if ($item[0] === 'prose' && trim($item[1]) === '') {
                continue;
            }
            $last = array_key_last($kept);
            if ($last !== null && $item[0] === 'poem' && $kept[$last][0] === 'poem') {
                array_push($kept[$last][1], ...$item[1]);
            } elseif ($last !== null && $item[0] !== 'poem' && $kept[$last][0] !== 'poem') {
                $kept[$last] = ['prose', $kept[$last][1] . $item[1]];
            } else {
                $kept[] = $item[0] === 'br' ? ['prose', $item[1]] : $item;
            }
        }

        // guillemets that open and close a poem alone go with it; stops after it end its last hemistich
        foreach ($kept as $i => $item) {
            if ($item[0] !== 'poem') {
                continue;
            }
            $prev = $kept[$i - 1][1] ?? null;
            $next = $kept[$i + 1][1] ?? null;
            if (is_string($prev) && is_string($next) && str_ends_with(rtrim($prev), '«') && str_starts_with(ltrim($next), '»')) {
                $kept[$i - 1][1] = mb_substr(rtrim($prev), 0, -1);
                $kept[$i + 1][1] = $next = mb_substr(ltrim($next), 1);
            }
            if (is_string($next) && preg_match(self::STOPS, ltrim($next), $stop)) {
                $rest = mb_substr(ltrim($next), mb_strlen($stop[0]));
                $v = array_key_last($kept[$i][1]);
                $h = $kept[$i][1][$v][1] !== '' ? 1 : 0;
                $kept[$i][1][$v][$h] .= $stop[0];
                $kept[$i + 1][1] = $rest;
            }
        }

        return array_values(array_map(
            fn ($item) => $item[1],
            array_filter($kept, fn ($item) => $item[0] === 'poem' || trim($item[1]) !== '')
        ));
    }

    /** One line's pieces as HTML */
    private static function line(array $pieces): string
    {
        $html = '';
        foreach ($pieces as $piece) {
            $html .= is_string($piece)
                ? e($piece)
                : PrintedPage::poem(array_map(fn ($v) => array_map('e', $v), $piece));
        }

        return $html;
    }

    /**
     * One line of the print as [kind, value] items: ['prose', text] and ['poem', verses].
     *
     * @return array<int, array{0: string, 1: string|array<int, array<int, string>>}>
     */
    private static function chunk(string $chunk): array
    {
        $halves = preg_split(self::MARK, $chunk);
        if (count($halves) < 2) {
            return [['prose', $chunk]];
        }
        preg_match_all(self::MARK, $chunk, $m);
        $marks = $m[0];

        // prose inside a hemistich between two others: two poems, and the prose between them
        for ($i = 1; $i < count($halves) - 1; $i++) {
            [$end, $start] = [self::after($halves[$i]), self::before($halves[$i])];
            if ($end !== null && $start !== null && $start > $end && preg_match('/\p{L}/u', substr($halves[$i], $end, $start - $end))) {
                $left = self::join(array_slice($halves, 0, $i), $marks) . $marks[$i - 1] . substr($halves[$i], 0, $end);
                $right = substr($halves[$i], $start) . $marks[$i] . self::join(array_slice($halves, $i + 1), array_slice($marks, $i + 1));

                return [...self::chunk($left), ['prose', substr($halves[$i], $end, $start - $end)], ...self::chunk($right)];
            }
        }

        $items = [];
        $last = array_key_last($halves);
        if (($cut = self::before($halves[0])) !== null) {
            $items[] = ['prose', substr($halves[0], 0, $cut)];
            $halves[0] = substr($halves[0], $cut);
        }
        $tail = null;
        if (($cut = self::after($halves[$last])) !== null) {
            $tail = ['prose', substr($halves[$last], $cut)];
            $halves[$last] = substr($halves[$last], 0, $cut);
        }

        // «×××» ends a verse; «××» parts its hemistichs, two a verse
        $verses = [];
        $verse = [];
        foreach ($halves as $i => $h) {
            $verse[] = trim($h);
            $mark = $marks[$i] ?? null;
            if ($mark === null || substr_count($mark, '×') >= 3 || count($verse) === 2) {
                $verses[] = count($verse) === 1 ? [$verse[0], ''] : $verse;
                $verse = [];
            }
        }
        $items[] = ['poem', $verses];
        if ($tail) {
            $items[] = $tail;
        }

        return $items;
    }

    /**
     * Where the hemistich starts in a piece that may open with prose: after its last stop, unless nothing but spaces
     * follows it; an opening guillemet the piece closes again quotes inside the hemistich and is passed over.
     */
    private static function before(string $piece): ?int
    {
        if (! preg_match_all(self::BEFORE, $piece, $stops, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach (array_reverse($stops[0]) as [$stop, $at]) {
            $cut = $at + strlen($stop);
            $rest = substr($piece, $cut);
            if (trim($rest) === '') {
                continue;
            }
            if (str_starts_with($stop, '«') && str_contains($rest, '»')) {
                continue;
            }

            return $cut;
        }

        return null;
    }

    /**
     * Where the prose starts in a piece that may end with it: at its first stop with words before it; a stop that
     * ends the hemistich («گریست. اللهم…») stays with it, a closing guillemet the piece opened is passed over.
     */
    private static function after(string $piece): ?int
    {
        if (! preg_match_all(self::AFTER, $piece, $stops, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($stops[0] as [$stop, $at]) {
            $head = substr($piece, 0, $at);
            if (trim($head) === '' || (str_ends_with($stop, '»') && str_contains($head, '«'))) {
                continue;
            }
            $cut = $at;
            if (preg_match(self::STOPS, ltrim($stop), $keep)) {
                $cut = $at + strlen($stop);
            }
            if (trim(preg_replace('/[\s.…؛،]+/u', '', substr($piece, $cut))) === '') {
                return null;
            }

            return $cut;
        }

        return null;
    }

    /** Hemistichs joined again by their marks */
    private static function join(array $halves, array $marks): string
    {
        $s = '';
        foreach ($halves as $i => $h) {
            $s .= $h . ($i < count($halves) - 1 ? $marks[$i] : '');
        }

        return $s;
    }
}
