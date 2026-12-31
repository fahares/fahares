<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;
use App\Sources\Extractors\MarkedShelfmarkCatalogueExtractor as Marked;

/**
 * The catalogue of the books Mishkat gave to the University of Tehran, vol. 3 (backlog item 147): the works in the order
 * of their titles, each with a running number, «[۲۵] الحدود (رسالة فی ...) [عربی]», and under it its copies, each with a
 * running number of its own on a line, «[۲۷]», then its shelfmark, «۳۹۸ این نسخه شماره ۱ دفتری است که …» or «۱۰۴۷» alone.
 *
 * The entry text is the work, the copy text the copy's description. A work in parts, «۴ - از قاضی کمال الدین …», has the
 * copies of each part under it: a copy takes the title and its own part. The page's footnotes stay out of both.
 */
class NumberedWorkCatalogueExtractor implements EntryTextExtractor
{
    /** «[۲۷]»: the running number of a copy; «[۵۲۹-۵۳۰]» of two. */
    private const RUNNING = '/^[\[(]\s*\d{1,4}\s*(?:[-ـ–—]\s*\d{1,4}\s*)?[\])]?$/u';

    /** «[۲۵] الحدود …», «[۴۷۰-۴۸۸] رساله‌های نخشبی», «[۱۹۴۷] تمهیدات» (vol. 7), but not «[۲۴۴] این نسخه …», «(۱۵۱) - کاغذ فرنگی». */
    private const TITLE = '/^(?:\[\s*\d{1,4}\s*(?:[-ـ–—]\s*\d{1,4}\s*)?[\])]|\(\s*\d{1,4}\s*(?:[-ـ–—]\s*\d{1,4}\s*)?\](?=.)|\(\s*\d{1,4}\s*(?:[-ـ–—]\s*\d{1,4}\s*)?\)(?=.*[(\[](?:فارسی|عربی)))\s*(?!این|[-ـ–—])[^\d\s]/u';

    /** «۳۹۸ این نسخه شماره ۱ دفتری است که …», «۲۴۰ نسخ …», «[۲۴۴] این نسخه …». */
    private const COPY = '/^\[?\s*(\d{1,4})\s*\]?\s*(?:این|نسخ|دفتر|رساله|مجموعه|همین|در این)/u';

    private const ORDINALS = ['یکم' => 1, 'نخست' => 1, 'اول' => 1, 'دوم' => 2, 'سوم' => 3, 'چهارم' => 4, 'پنجم' => 5, 'ششم' => 6, 'هفتم' => 7,
        'هشتم' => 8, 'نهم' => 9, 'دهم' => 10, 'یازدهم' => 11, 'دوازدهم' => 12, 'سیزدهم' => 13, 'چهاردهم' => 14, 'پانزدهم' => 15,
        'شانزدهم' => 16, 'هفدهم' => 17, 'هیجدهم' => 18, 'هجدهم' => 18, 'نوزدهم' => 19, 'بیستم' => 20];

    /** @var array<string, array> */
    private static array $read = [];

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if (! $pages || ! preg_match('/(\d+)(?:\s*\/\s*(\d+))?/', Format::digits($shelfmark), $m)) {
            return null;
        }
        [$number, $part] = [(int) $m[1], isset($m[2]) ? (int) $m[2] : null];
        // «11/1035/1» is a piece of treatise 11 of 1035
        if (preg_match('/^\s*(\d{1,2})\s*\/\s*(\d{3,4})\s*\/\s*\d+/', Format::digits($shelfmark), $m)) {
            [$number, $part] = [(int) $m[2], (int) $m[1]];
        }
        $key = md5(implode(',', array_keys($pages)) . '|' . array_sum(array_map('strlen', $pages)));
        ['lines' => $lines, 'copies' => $copies] = self::$read[$key] ??= self::read($pages);
        $here = array_values(array_filter($copies[$number] ?? [], fn ($c) => $c['page_start'] <= $page && $c['page_last'] >= $page));
        if (! $here) {
            return null;
        }
        $words = array_filter(array_map([self::class, 'letters'], preg_split('/[^\p{L}]+/u', (string) value($hints['title'] ?? null))), fn ($w) => mb_strlen($w) > 2);
        $score = fn (array $c) => ($part === null || ! $c['parts'] ? 0 : (in_array($part, $c['parts'], true) ? 10 : -5))
            + count(array_filter($words, fn ($w) => str_contains($c['title'], $w)));
        // read again, the copy is on the page it was found on
        $close = $hints['shelfmark_page'] ?? $page;
        usort($here, fn ($a, $b) => $score($b) <=> $score($a) ?: abs($a['at'] - $close) <=> abs($b['at'] - $close));
        $copy = $here[0];
        // looked for away from its page: the treatise's number or the title must agree
        if (! empty($hints['strict_part']) && $score($copy) <= 0) {
            return null;
        }
        // no «شمارۀ ۳ دفتر» under it: the account is of the whole volume
        if ($part !== null && ! $copy['parts']) {
            $copy['work'] = self::treatise($lines, $copy['work'], $part);
        }
        $last = $lines[end($copy['copy'])]['page'];

        return [
            'entry_text' => Marked::join($lines, $copy['work'] ?: $copy['copy']),
            'copy_text' => $copy['work'] ? Marked::join($lines, $copy['copy']) : null,
            'page_start' => $page - $copy['page_start'] > 1 ? $page : $copy['page_start'],
            'page_end' => $last > ($page - $copy['page_start'] > 1 ? $page : $copy['page_start']) ? $last : null,
            'shelfmark_page' => $copy['at'],
            'entry_number' => null,
        ];
    }

    /** The treatise of a number out of the long account of a whole volume, «[۱۹۵۵-۱۹۷۲] رساله‌های …» with its «۱ ـ …», «۲ ـ …» (vols 4, 7). */
    private static function treatise(array $lines, array $work, int $part): array
    {
        if (array_sum(array_map(fn ($i) => mb_strlen($lines[$i]['text']), $work)) < 6000) {
            return $work;
        }
        $items = [];
        foreach ($work as $k => $i) {
            // the treatises go on by ones; a list inside one of them begins again
            if ($k && preg_match('/^(\d{1,2})\s*[-ـ–—:]+\s*\D/u', $lines[$i]['digits'], $m) && (int) $m[1] === count($items) + 1) {
                $items[] = $k;
            }
        }
        if (count($items) < 3 || ! isset($items[$part - 1])) {
            return $work;
        }

        return [$work[0], ...array_slice($work, $items[$part - 1], isset($items[$part]) ? $items[$part] - $items[$part - 1] : null)];
    }

    /**
     * The volume's lines, and its copies by shelfmark.
     *
     * @return array{lines: list<array>, copies: array<int, list<array>>}
     */
    public static function read(array $pages): array
    {
        $lines = [];
        foreach ($pages as $page => $text) {
            foreach (preg_split('/\R/u', (string) $text) as $line) {
                if (($line = trim($line)) === '---') {
                    break;
                }
                if ($line !== '') {
                    $lines[] = ['page' => (int) $page, 'text' => $line, 'digits' => trim(preg_replace(['/\s*\[؟\]/u', '/[\x{200c}\x{200d}]+/u'], ['', ' '], Format::digits($line)))];
                }
            }
        }
        // each mark: the line, its kind, the copy's shelfmark, the line its words begin at
        $marks = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $text = $lines[$i]['digits'];
            if (preg_match(self::RUNNING, $text)) {
                $next = $lines[$i + 1]['digits'] ?? '';
                if (preg_match(self::COPY, $next, $m) || preg_match('/^(\d{1,4})(?!\d|\s*[-ـ–—.])/u', $next, $m)) {
                    $marks[] = [$i, (int) $m[1], $i + 1];
                    $i++;
                }
            } elseif (preg_match(self::TITLE, $text)) {
                $marks[] = [$i, null, $i];
            } elseif (preg_match(self::COPY, $text, $m) && preg_match('/^\[?\s*\d+\s*\]?\s*(?:این\s*)?(?:نسخ[هۀ]|دفتر)/u', $text)) {
                $marks[] = [$i, (int) $m[1], $i];
            }
        }
        $copies = [];
        $title = null;
        $work = [];
        foreach ($marks as $k => [$i, $number, $from]) {
            // the last copy of a volume ends before its index, whose lines may look like another
            for ($next = $marks[$k + 1][0] ?? $count; $number !== null && $lines[$next - 1]['page'] > $lines[$i]['page'] + 4; $next--);
            if ($number === null) {
                [$title, $work] = [$i, range($i, $next - 1)];

                continue;
            }
            // the next part of the work, under the copies of the last
            for ($end = $from + 1; $end < $next && ! ($title !== null && preg_match('/^\d{1,2}\s*[-ـ–—]\s*\D/u', $lines[$end]['digits'])
                && array_filter(range($end, min($next - 1, $end + 12)), fn ($j) => preg_match('/^[اآ]غاز/u', $lines[$j]['digits']))); $end++);
            $head = implode(' ', array_column(array_slice($lines, $from, min(3, $end - $from)), 'digits'));
            // «این دو نسخه شماره‌های ۱۷ و ۱۹ دفتر است», «شماره‌های ۳ تا ۲۰»
            $parts = [];
            if (preg_match('/شمار[هۀ]\s*های\s*(\d{1,3})\s*(و|تا)\s*(\d{1,3})/u', $head, $m)) {
                $parts = $m[2] === 'و' ? [(int) $m[1], (int) $m[3]] : range((int) $m[1], (int) $m[3]);
            } elseif (preg_match('/شمار[هۀ]\s*(\d{1,3}|\p{L}+)\s*(?:این\s*)?دفتر/u', $head, $m)) {
                $parts = array_values(array_filter([ctype_digit($m[1]) ? (int) $m[1] : (self::ORDINALS[$m[1]] ?? null)]));
            }
            $first = $work[0] ?? $i;
            $copies[$number][] = [
                'copy' => range($from, $end - 1), 'work' => $work, 'parts' => $parts, 'at' => $lines[$from]['page'],
                'title' => self::letters(implode(' ', array_map(fn ($j) => $lines[$j]['text'], array_slice($work, 0, 3)))),
                'page_start' => $lines[$first]['page'], 'page_last' => $lines[$end - 1]['page'],
            ];
            if ($end < $next) {
                $work = [$title, ...range($end, $next - 1)];
            }
        }

        return ['lines' => $lines, 'copies' => $copies];
    }

    private static function letters(string $text): string
    {
        return preg_replace(['/[\s\x{200c}ـ]+/u', '/^ال/u'], '', strtr($text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']));
    }
}
