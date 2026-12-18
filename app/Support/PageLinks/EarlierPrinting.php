<?php

namespace App\Support\PageLinks;

use App\Models\Source;
use App\Models\SourceItem;
use App\Sources\Bibliography\ItemMatcher;
use Illuminate\Support\Facades\DB;

/**
 * A source's citations of another one in a printing the site does not have, placed in the printing it has (step 14.523,
 * stage 2 of docs/plans/page-text-linking-all-sources.md): Kahhala's «أعيان الشيعة 5: 47» is part 5 page 47 of the
 * 56-part first printing of al-A'yan, and the site has the ten volumes of Dar al-Ta'aruf. Where each part begins in the
 * ten volumes is config('bibliography.sources.ayan.earlier.parts.parts') (item 116); the page within the part cannot be
 * placed, so the life of the citing entry's subject is looked for in the whole part: the entry there whose heading
 * names most parts of the subject's name (ItemMatcher::authorHits), two or more and more than any other.
 *
 * The forms come from config('page_links.<source>.earlier'): source (the cited one's code), printing (the key under its
 * earlier printings), and forms, regexes with the named groups part and page.
 */
class EarlierPrinting
{
    /** @var array<int, list<object>> volume => its entries, by first page */
    private array $items = [];

    /** @var array<int, array{0: int, 1: int, 2: int, 3: int}> part => [volume, first page, volume, last page] */
    private array $ranges = [];

    /** @var list<array{0: int, 1: int, 2: int}> a printing placed by anchors: [its page, volume, page], in order */
    private array $anchors = [];

    /** @var array<int, int> the last page of each volume */
    private array $last = [];

    private int $window = 100;

    public function __construct(public readonly array $config)
    {
        $source = Source::where('code', $config['source'])->firstOrFail();
        $printing = config("bibliography.sources.{$config['source']}.earlier.{$config['printing']}", []);
        $parts = $printing['parts'] ?? [];
        $last = config("bibliography.sources.{$config['source']}.text.last_pages", []);
        $this->last = $last;
        // Rawdat's one-volume lithograph (step 14.724): pages read in both printings, between which a page is placed
        if (($printing['places'] ?? null) === 'anchors') {
            $this->anchors = $printing['anchors'];
            usort($this->anchors, fn ($a, $b) => $a[0] <=> $b[0]);
            $this->window = (int) ($printing['window'] ?? 100);
        }
        ksort($parts);
        $keys = array_keys($parts);
        foreach ($keys as $n => $part) {
            [$volume, $page] = $parts[$part];
            $next = $parts[$keys[$n + 1] ?? -1] ?? null;
            // a part runs to the next one's first page, or to its volume's end when the next begins another volume
            $this->ranges[$part] = $next && $next[0] === $volume ? [$volume, $page, $volume, $next[1]] : [$volume, $page, $volume, $last[$volume] ?? $page + 400];
        }
        foreach (DB::table('source_items')->where('source_id', $source->id)->whereIn('kind', [SourceItem::KIND_ENTRY, SourceItem::KIND_SUB_ENTRY])
            ->get(['id', 'volume_number', 'page_start', 'title']) as $item) {
            $this->items[$item->volume_number][] = $item;
        }
    }

    /**
     * The citations on the page: where they stand and their words, the part and page.
     *
     * @return list<array{offset: int, span: string, part: int, page: int}>
     */
    public function in(PageText $page): array
    {
        [$plain, $at] = $page->plain();
        $found = [];
        foreach ($this->config['forms'] as $form) {
            preg_match_all('/' . $form . '/u', $plain, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $m) {
                $start = mb_strlen(substr($plain, 0, $m[0][1]));
                // a range of pages, «7- 9», runs forward; «4-168» is something else
                $range = isset($m['to']) && $m['to'][1] >= 0;
                if ($range && (int) $m['to'][0] < (int) $m['page'][0]) {
                    continue;
                }
                // the span is the numbers, as a reference's is: «5: 47»; a printing by anchors has a page alone
                $part = isset($m['part']) && $m['part'][1] >= 0;
                $from = mb_strlen(substr($plain, 0, ($part ? $m['part'] : $m['page'])[1]));
                $end = $range ? $m['to'] : $m['page'];
                $to = mb_strlen(substr($plain, 0, $end[1])) + mb_strlen($end[0]);
                $span = mb_substr($page->page->text, $at[$from], $at[$to - 1] + 1 - $at[$from]);
                if (preg_match('/[\x{E020}-\x{E022}]/u', $span)) {
                    continue;
                }
                $found[$start] ??= ['offset' => $at[$from], 'span' => $span, 'part' => $part ? (int) $m['part'][0] : 0, 'page' => (int) $m['page'][0]];
            }
        }
        ksort($found);

        return array_values($found);
    }

    /**
     * The entry of the cited source the citation is to: the life in its part that names the citing entry's subject.
     *
     * @return array{0: ?int, 1: string}  the entry's id, or null, and how
     */
    public function resolve(array $cite, ?SourceItem $holder): array
    {
        if (! $holder) {
            return [null, 'no-holder'];
        }
        if ($this->anchors) {
            if (! ($segments = $this->around($cite['page']))) {
                return [null, 'no-place'];
            }
        } elseif ($range = $this->ranges[$cite['part']] ?? null) {
            $segments = [[$range[0], $range[1], $range[3]]];
        } else {
            return [null, 'no-part'];
        }
        $name = self::subject($holder);
        // every word of the citing entry's heading that tells its subject apart («التستري» of «جعفر التستري») is in the
        // life's heading: the parts of the opening name alone («بن»، «محمد»، a father's name) chose another's life
        $words = array_values(array_filter(preg_split('/\s+/u', ItemMatcher::norm((string) $holder->title)),
            fn ($w) => mb_strlen($w) > 2 && ItemMatcher::authorHits($w, $w) === 1));
        if (! $words) {
            return [null, 'no-name'];
        }
        // and the subject's own name and father's, «حيدر بن سليمان» of the opening: a nisba alone («الأمين»، «الطباطبائي»)
        // is shared by a family
        [$given, $father] = self::givenAndFather($name, (string) $holder->title);
        $scored = [];
        foreach ($segments as [$volume, $first, $last]) {
            foreach ($this->items[$volume] ?? [] as $item) {
                $heading = ' ' . ItemMatcher::norm((string) $item->title) . ' ';
                if ($item->page_start >= $first && $item->page_start <= $last && ($hits = ItemMatcher::authorHits($name, (string) $item->title)) >= 2
                    && collect($words)->every(fn ($w) => ItemMatcher::authorHits($w, (string) $item->title) === 1)
                    && self::has($heading, $given) && ($father === null || self::has($heading, $father))) {
                    $scored[$item->id] = $hits;
                }
            }
        }
        arsort($scored);
        $best = array_slice($scored, 0, 2, true);
        if (! $best) {
            return [null, 'no-name'];
        }
        if (count($best) === 2 && array_values($best)[0] === array_values($best)[1]) {
            return [null, 'two-names'];
        }

        return [array_key_first($best), 'name'];
    }

    /**
     * Where a page of a printing placed by anchors stands in the site's printing: between the anchors around it, by
     * the share of the way, give or take the window, in one volume; across the volumes between them when the two anchors
     * are in different ones. Pages past the last anchor by more than the window are not placed.
     *
     * @return list<array{0: int, 1: int, 2: int}>  [volume, first page, last page]
     */
    private function around(int $page): array
    {
        $before = $after = null;
        foreach ($this->anchors as $a) {
            if ($a[0] <= $page) {
                $before = $a;
            } elseif ($after === null) {
                $after = $a;
            }
        }
        if (! $before) {
            return [];
        }
        if (! $after) {
            return $page - $before[0] <= $this->window ? [[$before[1], max(1, $before[2] - $this->window), $before[2] + 2 * $this->window]] : [];
        }
        [$p0, $v0, $q0] = $before;
        [$p1, $v1, $q1] = $after;
        if ($v0 === $v1) {
            $at = (int) round($q0 + ($page - $p0) * ($q1 - $q0) / max(1, $p1 - $p0));

            return [[$v0, max(1, $at - $this->window), $at + $this->window]];
        }
        $segments = [[$v0, max(1, $q0 - $this->window), $this->last[$v0] ?? $q0 + 500]];
        for ($v = $v0 + 1; $v < $v1; $v++) {
            $segments[] = [$v, 1, $this->last[$v] ?? 500];
        }
        $segments[] = [$v1, 1, $q1 + $this->window];

        return $segments;
    }

    /**
     * The subject's given name and father's from the opening name («حيدر بن سليمان بن داود …» after the heading), or the
     * heading's first word and no father when the opening has no «بن». A compound «عبد الله» is one name.
     *
     * @return array{0: string, 1: ?string}
     */
    private static function givenAndFather(string $name, string $title): array
    {
        $opening = ItemMatcher::norm(mb_substr($name, mb_strlen($title)));
        $glue = fn (string $s) => preg_replace('/(?<!\S)(عبد|ابو|ابی)\s+(\S)/u', '$1$2', $s);
        if (preg_match('/^\s*(\S+)\s+(?:بن|ابن)\s+(\S+)/u', $glue($opening), $m)) {
            return [$m[1], $m[2]];
        }

        return [preg_split('/\s+/u', $glue(ItemMatcher::norm($title)))[0] ?? '', null];
    }

    /** Whether the normalised heading holds the name as a word, a compound one written apart or together. */
    private static function has(string $heading, string $word): bool
    {
        return $word !== '' && (str_contains($heading, ' ' . $word . ' ')
            || str_contains(' ' . preg_replace('/(?<!\S)(عبد|ابو|ابی)\s+(\S)/u', '$1$2', trim($heading)) . ' ', ' ' . $word . ' '));
    }

    /**
     * The subject's name: the entry's heading and, from its text, the name after the dates that opens it («حيدر الحلّي
     * ⏎ 1246- 1304 ه 1831- 1886 م حيدر بن سليمان بن داود … الحلي ( 1 ). اديب»), up to its first full stop or note.
     */
    public static function subject(SourceItem $holder): string
    {
        $text = (string) $holder->text;
        $text = mb_substr($text, mb_strlen((string) $holder->title) + 1, 300);
        // the dates end with the Common Era year, «… 1886 م», «كان حيا 1267 ه 1851 م»
        if (preg_match('/^.{0,60}?\d\s*م(?=\s)/su', $text, $m)) {
            $text = mb_substr($text, mb_strlen($m[0]));
        }
        $opening = preg_split('/[.(]/u', $text, 2)[0];

        return trim($holder->title . ' ' . trim(mb_substr(trim($opening), 0, 120)));
    }
}
