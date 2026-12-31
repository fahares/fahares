<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * Catalogues of one library whose every entry is one copy headed by its shelfmark on a line of its own, «۶۵۴۷» or
 * «(۸۸۴۹)», «۱۰۱۱۹ مجموعه» (the Majlis catalogue, vols 20, 29 and 32 as their Zarnegar text layer gives them, backlog
 * item 147). A composite volume lists its treatises «۱. القصیدة الدالیة (شعر ـ عربی)» and closes, as every entry does,
 * with the copy's own description: «خط: …», «کاغذ: …», then the binding, the size and leaves, and «(ثبت ۶۱۹۶۴)».
 *
 * The heading is the entry text, with the one treatise a shelfmark «6548/3» names; the description is the copy text.
 * A copy stands on every page from its heading's to the next heading's, since Fankha cites the page of a treatise.
 *
 * Vol 2/40 (the Karimzadeh gift, step 14.755) heads each treatise of a composite volume on its own, «۱۴ / ۴۲۶» as its
 * text layer gives «۴۲۶/۱۴», with its own description «نسخه شناسی: نوع خط: …» and register number; its «۸۱. التجوید»
 * is the book's running number, not the treatise's.
 *
 * Vols 36–38 (OCR, step 14.839) set the heading in brackets, «﴿ ۱۲۵۲۶ ﴾» or «« ۱۳۷۶۱ »», number the treatises «۲ ـ …»
 * and give the description no label; vol 36 leaps over the shelfmarks other volumes hold.
 */
class ShelfmarkHeadedCatalogueExtractor implements EntryTextExtractor
{
    /** A shelfmark heading: the number alone, in brackets or not, with «مجموعه» after it at times. */
    private const HEADING = '/^[(«﴿]?\s*(\d{2,6})\s*[)»﴾]?\s*(?:مجموعه\s*:?)?\s*$/u';

    /** A heading of a work in several volumes, «۲۲۶ و ۲۲۷ و ۲۲۸» (vol 2). */
    private const SEVERAL = '/^(\d{2,6})(?:\s*و\s*\d{2,6})+$/u';

    /** The first nine shelfmarks (vol 2), read only before a volume whose headings begin at ten. */
    private const SINGLE = '/^[1-9]$/';

    /** A treatise's own heading, its volume's shelfmark and its number in either order: «۱۴ / ۴۲۶», «۴۲۶/۱۴». */
    private const PART_HEADING = '/^\(?\s*(\d{1,6})\s*\/\s*(\d{1,6})\s*\)?\s*$/u';

    /** A treatise of a composite volume, «۳. الایساغوجی …», «۱. [ادعیه] «۱ پ ـ ۱۸ پ» …». */
    private const ITEM = '/^\s*(\d{1,3})\s*\.\s*\S/u';

    /** The same in vols 36–38, «۲ ـ البلد الامین …»: read so where an entry has more of these than of «۱.». */
    private const DASHED_ITEM = '/^\s*(\d{1,3})\s*[ـ—–-]\s*(?![\d\s])/u';

    /** Where the copy's description begins: its script, paper, (vol 29) the hand of its first part, or (vol 2/40) «نسخه شناسی:». */
    private const COPY = '/^\s*(?:(?:خط|نوع\s*خط|خط\s*مجموعه|خطوط|کاغذ|نسخه\s*‌?\s*شناسی)\s*:|نوع\s*خط\s*(?:شکسته|نسخ|نستعلیق|تعلیق|ثلث|تحریری)|رسال[ۀه]\s*اول\s*(?:و\s*\p{L}+\s*)?خط\s*:|بخش\s*(?:اول|نخست|یکم)\s)/u';

    /** The description of vol 2, «تاریخ کتابت : ۱۲۰۱ ، خط شکسته …», and of vols 36–38, with no label: «نستعلیق؛ بی‌کا، بی‌تا؛ …», then «۲۳۴ برگ؛ ۱۱×۲۱ سانتی متر؛ …». */
    private const UNLABELLED_COPY = '/^\s*(?:تاریخ\s*کتابت\s*:|خط\s+(?:نسخ|نستعلیق|شکسته|ثلث|تعلیق)(?!\p{L})[^«:]{0,80}،\s*(?:هر\s*)?صفحه|(?:شکست[هۀ]|نستعلیق|نسخ|ثلث|تعلیق|سیاق|تحریری|خطوط)(?![\p{L}])[^:«]{0,70}؛|\d+\s*(?:برگ|صفحه)\s*[؛،].*سانتی)/u';

    /** How far the next heading's number may run ahead of the last one: a stray number line is not a heading. */
    private const STEP = 60;

    /** How far it may where the next two headings go on from it. */
    private const LEAP = 600;

    /** @var array<string, array> the reading of each volume's pages */
    private static array $read = [];

    /** @var array<string, bool> whether a volume gives its shelfmarks in another format (vols 8–10, 15–17, 19, 22, 23) */
    private static array $marked = [];

    /** @var array<string, string> its print, of those EarlyMajlisCatalogueExtractor reads (vols 3–7, 18, 21, 39, 51), or '' */
    private static array $early = [];

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        if (! $pages || ! preg_match('/(\d+)(?:\s*\/\s*(\d+))?/', Format::digits($shelfmark), $m)) {
            return null;
        }
        $key = md5(implode(',', array_keys($pages)) . '|' . array_sum(array_map('strlen', $pages)));
        // vols 17 and 19 give the register number as vol. 21 does, but head the entry with the shelfmark
        $early = self::$early[$key] ??= EarlyMajlisCatalogueExtractor::format($pages) ?? '';
        // vols 24 and 27 (step 14.959); vol. 3 has «۱۰۶۲», «این نسخه …» too, and is told by its leaves
        if ($early === '' && in_array(VariedCatalogueExtractor::format($pages), ['below', 'leading'], true)) {
            return app(VariedCatalogueExtractor::class)->extract($pages, $shelfmark, $page, $hints);
        }
        if ($early !== '' && ($early !== 'registered' || ! (self::$marked[$key] ??= (bool) MarkedShelfmarkCatalogueExtractor::format($pages)))) {
            return app(EarlyMajlisCatalogueExtractor::class)->extract($pages, $shelfmark, $page, $hints);
        }
        if (self::$marked[$key] ??= (bool) MarkedShelfmarkCatalogueExtractor::format($pages)) {
            return app(MarkedShelfmarkCatalogueExtractor::class)->extract($pages, $shelfmark, $page, $hints);
        }
        $read = self::$read[$key] ??= self::read($pages);
        $part = isset($m[2]) ? (int) $m[2] : null;
        $entry = null;
        $own = collect($read['entries'][(int) $m[1]] ?? []);
        if ($own->whereNotNull('part')->isNotEmpty()) {
            // treatises headed on their own: the one the shelfmark names, on the cited page or by itself
            $own = $own->where('part', $part);
            if ($own->count() === 1) {
                $entry = $own->first();
            }
        }
        foreach ($entry ? [] : $own as $e) {
            if ($e['page_start'] <= $page && $e['page_last'] >= $page) {
                $entry = $e;

                break;
            }
        }
        if (! $entry) {
            return null;
        }
        $lines = $read['lines'];
        $copy = $entry['copy'] ?? $entry['end'];
        $body = range($entry['line'], $copy - 1);
        $at = $entry['line'];
        if ($entry['part'] !== null) {
            // the treatise's own entry and description are all there is
        } elseif ($part !== null && ($item = $entry['items'][$part] ?? null)) {
            $first = $entry['items'] ? min(array_column($entry['items'], 'from')) : $copy;
            $body = [...range($entry['line'], $first - 1), ...range($item['from'], min($item['to'], $copy) - 1)];
            $at = $item['from'];
        } elseif (! empty($hints['strict_part']) && $part !== null && $entry['items']) {
            return null;
        } elseif ($part !== null && count($entry['items']) > 9) {
            // a treatise the print does not number apart: the volume's own heading, not a list of fifty others
            $body = range($entry['line'], min(array_column($entry['items'], 'from')) - 1);
        }
        $last = $lines[$entry['end'] - 1]['page'];

        return [
            'entry_text' => self::join($lines, $body),
            'copy_text' => $copy < $entry['end'] ? self::join($lines, range($copy, $entry['closed'] - 1)) : null,
            'page_start' => $entry['page_start'],
            'page_end' => $last > $entry['page_start'] ? $last : null,
            'shelfmark_page' => $lines[$at]['page'],
            'entry_number' => null,
        ];
    }

    /**
     * The volume's lines and its entries by shelfmark: each with its first line, the line after its last, its
     * treatises (number => from, to), the line its copy description begins at, and its pages.
     *
     * @return array{lines: list<array{page: int, text: string}>, entries: array<int, list<array>>}
     */
    public static function read(array $pages): array
    {
        $lines = [];
        foreach ($pages as $page => $text) {
            foreach (preg_split('/\R/u', (string) $text) as $line) {
                if (trim($line) !== '') {
                    $lines[] = ['page' => (int) $page, 'text' => trim($line)];
                }
            }
        }
        $heads = [];
        $last = null;
        $numbers = [];
        foreach ($lines as $i => $line) {
            if (preg_match(self::HEADING, Format::digits($line['text']), $h)) {
                $numbers[$i] = (int) $h[1];
            }
        }
        // a heading misprinted between its neighbours is the number they leave out: «۹۴۲۶», «۹۴۲۴», «۹۴۲۸» (vol 30)
        $keys = array_keys($numbers);
        foreach ($keys as $k => $i) {
            $before = $numbers[$keys[$k - 1] ?? -1] ?? null;
            if ($before !== null && $numbers[$i] !== $before + 1 && strlen((string) $numbers[$i]) === strlen((string) $before) && ($numbers[$keys[$k + 1] ?? -1] ?? null) === $before + 2) {
                $numbers[$i] = $before + 1;
            }
        }
        $run = array_values($numbers);
        $place = array_flip(array_keys($numbers));
        foreach ($lines as $i => $line) {
            $digits = Format::digits($line['text']);
            if (preg_match(self::HEADING, $digits, $h)) {
                $n = $numbers[$i];
                // a leap to a later part of the library (vol 36: 12659, then 13051) is one where the headings go on from it
                $leap = $last !== null && $n > $last && $n - $last <= self::LEAP && (preg_match('/^[«﴿]/u', $digits)
                    || (($run[$place[$i] + 1] ?? 0) > $n && $run[$place[$i] + 1] <= $n + 10 && ($run[$place[$i] + 2] ?? 0) > $n && $run[$place[$i] + 2] <= $n + 20));
                if ($last === null || $leap || ($n > $last && $n - $last <= self::STEP)) {
                    $heads[] = [$i, $n, null];
                    $last = $n;
                }
            } elseif (preg_match(self::SEVERAL, $digits, $h) && $last !== null && $h[1] > $last && $h[1] <= $last + self::STEP) {
                preg_match_all('/\d+/', $digits, $all);
                $heads[] = [$i, (int) $h[1], null, array_map('intval', array_slice($all[0], 1))];
                $last = (int) end($all[0]);
            } elseif (($run[0] ?? 0) === 10 && preg_match(self::SINGLE, $digits) && (int) $digits > (int) $last) {
                $heads[] = [$i, (int) $digits, null];
                $last = (int) $digits;
            } elseif (preg_match(self::PART_HEADING, $digits, $h)) {
                // the larger number is the volume's shelfmark; its treatises follow one another under the same number
                [$n, $part] = (int) $h[1] >= (int) $h[2] ? [(int) $h[1], (int) $h[2]] : [(int) $h[2], (int) $h[1]];
                if ($n >= 10 && ($last === null || ($n >= $last && $n - $last <= self::STEP))) {
                    $heads[] = [$i, $n, $part];
                    $last = $n;
                }
            }
        }
        $entries = [];
        foreach ($heads as $k => $head) {
            [$from, $n, $part] = $head;
            $end = $heads[$k + 1][0] ?? count($lines);
            // the indexes after the volume's last copy are not its own: it closes with its register number
            for ($i = $from + 1; ! isset($heads[$k + 1]) && $i < $end; $i++) {
                if (preg_match('/[(\[]\s*(?:شمار[هۀ]\s*)?ثبت\s*:?\s*\d|\(\s*شماره\s*\d+\s*\)$/u', Format::digits($lines[$i]['text']))) {
                    $end = $i + 1;
                }
            }
            // pages the scan lacks: what comes after them is of a copy whose heading is lost
            for ($i = $from + 1; $i < $end; $i++) {
                if ($lines[$i]['page'] > $lines[$i - 1]['page'] + 1) {
                    $end = $i;
                }
            }
            $items = [];
            $copy = null;
            $open = null;
            $lists = array_map(fn ($line) => Format::digits($line['text']), array_slice($lines, $from + 1, $end - $from - 1));
            $dashed = count(preg_grep(self::DASHED_ITEM, $lists)) > count(preg_grep(self::ITEM, $lists));
            for ($i = $from + 1; $i < $end; $i++) {
                $digits = Format::digits($lines[$i]['text']);
                // a treatise headed on its own has the book's running number, not treatises of its own
                if ($part === null && preg_match($dashed ? self::DASHED_ITEM : self::ITEM, $digits, $it) && ! isset($items[(int) $it[1]])
                    && (! $dashed || ((int) $it[1] > (int) $open && (int) $it[1] <= (int) $open + 2))) {
                    if ($open !== null) {
                        $items[$open]['to'] = $i;
                    }
                    $open = (int) $it[1];
                    $items[$open] = ['from' => $i, 'to' => $end];
                    $copy = null;
                } elseif ($copy === null && (preg_match(self::COPY, $digits) || preg_match(self::UNLABELLED_COPY, $digits))) {
                    $copy = $i;
                }
            }
            // the description that closes the volume ends its last treatise
            if ($open !== null && $copy !== null && $copy > $items[$open]['from']) {
                $items[$open]['to'] = $copy;
            }
            // the register number closes the copy, «(ثبت ۶۱۹۶۴)», «[شماره ثبت: ۸۳۷۴۰]»: a stray line after it is not its own
            $closed = $end;
            for ($i = $end - 1; $copy !== null && $i > $copy; $i--) {
                if (preg_match('/ثبت/u', $lines[$i]['text'])) {
                    $closed = $i + 1;

                    break;
                }
            }
            $entries[$n][] = [
                'line' => $from, 'end' => $end, 'closed' => $closed, 'items' => $items, 'copy' => $copy, 'part' => $part,
                'page_start' => $lines[$from]['page'],
                // the next heading's page too: a copy whose description runs to the top of it
                'page_last' => $lines[$end - 1]['page'],
            ];
            foreach ($head[3] ?? [] as $other) {
                $entries[$other][] = end($entries[$n]);
            }
        }

        return ['lines' => $lines, 'entries' => $entries];
    }

    /** The lines, a paragraph each. */
    private static function join(array $lines, array $ids): ?string
    {
        $text = implode("\n", array_map(fn ($i) => $lines[$i]['text'], $ids));

        return $text === '' ? null : $text;
    }
}
