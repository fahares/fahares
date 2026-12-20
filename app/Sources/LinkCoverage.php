<?php

namespace App\Sources;

use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Support\BibliographyLinks;
use App\Support\PageMarks;
use App\Support\PrintedPage;
use Illuminate\Support\Facades\DB;

/**
 * How much of a source's page texts is linked (step 14.508, stage 0 of docs/plans/page-text-linking-all-sources.md):
 * - its citations of other sources, read as its page text reads them (BibliographyLinks::inProse with the source as the
 *   citing one), by where each goes: a page text on the site, the page viewer, an online edition, or nowhere yet (plain,
 *   and of those how many name a page the cited source has entries on, where the copy of the citing entry's work can be
 *   linked);
 * - the names before a «volume-page» pair that no form reads, the list of forms to add;
 * - on a sample of pages, the lines of its own entries the page marks (heading, copy line, author line), against the
 *   entries that start there, and for a source kept by entry (al-Dhari'a) its entries tied to a record;
 * - the names its pages link through source_page_links (persons, libraries, copies, its own entries).
 * It reads, and writes nothing to the database.
 */
class LinkCoverage
{
    /** A name of one to three words right before a «volume-page» pair, «ج N ص M» or «N/M», as the page text has it. */
    private const PAIR = '/(?<name>(?:[\p{L}\p{M}\x{200C}]+[ \t]+){0,3}[\p{L}\p{M}\x{200C}]{2,})[ \t]*[:،,(]?[ \t]*(?:ج[ \t]*)?(?<a>[0-9۰-۹٠-٩]{1,4})[ \t]*(?:[-\/:]|[،,]?[ \t]*ص)[ \t]*(?<b>[0-9۰-۹٠-٩]{1,4})(?![0-9۰-۹٠-٩])/u';

    /** Words that are not a source's name, dropped from the front of a name read before a pair. */
    private const NOT_NAMES = ['و', 'در', 'به', 'از', 'ج', 'ص', 'صص', 'ش', 'ر', 'ک', 'رک', 'نیز', 'همان', 'برگ', 'سطر', 'شماره', 'سال', 'قمری', 'شمسی', 'ق', 'ه', 'م', 'في', 'فی', 'من', 'ذکره', 'راجع', 'انظر', 'تاریخ', 'سنه', 'سنة', 'اندازه'];

    /**
     * @return array{summary: array<string, int|string>, names: array<string, array{total: int, read: int, example: string}>}
     */
    public function measure(Source $source, int $sample = 100, ?int $maxPages = null): array
    {
        $volumes = SourceVolume::where('source_id', $source->id)->pluck('volume_number', 'id');
        $query = DB::table('source_pages')->whereIn('source_volume_id', $volumes->keys())->whereNotNull('text');
        $pageCount = (clone $query)->count();
        $ids = (clone $query)->pluck('id');
        if ($maxPages && $ids->count() > $maxPages) {
            $ids = $ids->shuffle(1405)->take($maxPages)->sort()->values();
        }

        $kinds = ['text' => 0, 'viewer' => 0, 'url' => 0, 'plain' => 0, 'plain_with_entries' => 0];
        $names = [];
        $plainPages = [];
        foreach ($ids->chunk(500) as $chunk) {
            foreach (DB::table('source_pages')->whereIn('id', $chunk)->get(['id', 'text']) as $row) {
                $text = PageMarks::strip((string) $row->text);
                if (! preg_match('/[0-9۰-۹٠-٩]/u', $text)) {
                    continue;
                }
                $read = [];
                $at = 0;
                foreach (BibliographyLinks::inProse($text, $source->code) as $seg) {
                    $length = mb_strlen($seg['text']);
                    if ($cite = $seg['cite'] ?? null) {
                        $read[] = [$at, $at + $length];
                        $kind = match (true) {
                            isset($seg['internal']) => 'text',
                            isset($seg['viewer']) => 'viewer',
                            isset($seg['url']) => 'url',
                            default => 'plain',
                        };
                        $kinds[$kind]++;
                        if ($kind === 'plain') {
                            $plainPages["{$cite['source']}|{$cite['volume']}|{$cite['page']}"] = ($plainPages["{$cite['source']}|{$cite['volume']}|{$cite['page']}"] ?? 0) + 1;
                        }
                    }
                    $at += $length;
                }
                $this->names($text, $read, $names);
            }
        }
        $kinds['plain_with_entries'] = $this->withEntries($plainPages);
        uasort($names, fn ($a, $b) => $b['total'] <=> $a['total']);

        return [
            'summary' => ['code' => $source->code, 'title' => $source->title, 'pages' => $pageCount, 'pages_read' => $ids->count()]
                + ['cites' => $kinds['text'] + $kinds['viewer'] + $kinds['url'] + $kinds['plain']] + $kinds
                + ['unread_pairs' => array_sum(array_map(fn ($n) => $n['total'] - $n['read'], $names))]
                + $this->entryLines($source, $volumes, $sample)
                + ['stored_links' => DB::table('source_page_links as l')->join('source_pages as p', 'p.id', '=', 'l.source_page_id')
                    ->whereIn('p.source_volume_id', $volumes->keys())->whereNull('l.rejected_at')
                    // the author-line index (step 14.698) holds marks the page makes itself, counted in marked_person, and the citation
                    // index (step 14.741) the citations counted above
                    ->whereNotIn('l.kind', [PrintedPage::AUTHOR_LINE, PrintedPage::SCRIBE_LINE, PrintedPage::CITATION])->count()],
            'names' => $names,
        ];
    }

    /** Every name before a pair on the page, with whether the pair is inside a citation read ($read: character spans). */
    private function names(string $text, array $read, array &$names): void
    {
        preg_match_all(self::PAIR, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($found as $m) {
            // a tatweel standing for a dash («ـ ملی تهران») is not a word
            $words = array_values(array_filter(preg_split('/\s+/u', trim($m['name'][0])), fn ($w) => trim($w, 'ـ') !== ''));
            while ($words && in_array($words[0], self::NOT_NAMES, true)) {
                array_shift($words);
            }
            if (! $words || in_array(end($words), self::NOT_NAMES, true)) {
                continue;
            }
            $name = strtr(implode(' ', $words), ['ي' => 'ی', 'ك' => 'ک', "\u{200C}" => ' ']);
            $start = mb_strlen(substr($text, 0, $m['a'][1]));
            $isRead = collect($read)->contains(fn ($span) => $start >= $span[0] && $start < $span[1]);
            $names[$name] ??= ['total' => 0, 'read' => 0, 'example' => trim($m[0][0])];
            $names[$name]['total']++;
            $names[$name]['read'] += $isRead ? 1 : 0;
        }
    }

    /** How many plain citations name a page the cited source has entries on (the copy of the citing work may be there). */
    private function withEntries(array $plainPages): int
    {
        $ids = Source::whereIn('code', collect(array_keys($plainPages))->map(fn ($k) => explode('|', $k)[0])->unique())->pluck('id', 'code');
        $count = 0;
        foreach (collect($plainPages)->groupBy(fn ($n, $k) => explode('|', $k)[0] . '|' . explode('|', $k)[1], true) as $key => $pages) {
            [$code, $volume] = explode('|', $key);
            if (! isset($ids[$code])) {
                continue;
            }
            // the pages an entry runs over, as PrintedPage::copies() finds them
            $held = [];
            foreach (DB::table('source_entries')->where('source_id', $ids[$code])->where('volume_number', $volume)->where('role', SourceEntry::ROLE_ENTRY)
                ->whereNotNull('page_start')->distinct()->get(['page_start', 'page_end']) as $e) {
                for ($page = (int) $e->page_start; $page <= min((int) ($e->page_end ?? $e->page_start), $e->page_start + 30); $page++) {
                    $held[$page] = true;
                }
            }
            foreach ($pages as $k => $n) {
                $count += isset($held[(int) explode('|', $k)[2]]) ? $n : 0;
            }
        }

        return $count;
    }

    /**
     * On a sample of pages: the entries starting there, and of their lines how many the page marks. A source kept by
     * entry has no marks: its entries tied to a record are counted instead.
     *
     * @return array<string, int>
     */
    private function entryLines(Source $source, $volumes, int $sample): array
    {
        $out = ['sample_pages' => 0, 'entries' => 0, 'marked_work' => 0, 'marked_copy' => 0, 'marked_person' => 0, 'items' => 0, 'items_linked' => 0];
        if ($sample <= 0) {
            return $out;
        }
        $pages = DB::table('source_pages')->whereIn('source_volume_id', $volumes->keys())->whereNotNull('text')->inRandomOrder(1405)
            ->limit($sample)->get(['source_volume_id', 'page']);
        $models = SourceVolume::whereIn('id', $pages->pluck('source_volume_id')->unique())->get()->keyBy('id');
        foreach ($pages as $p) {
            $printed = PrintedPage::find($source, $models[$p->source_volume_id], (int) $p->page);
            if (! $printed) {
                continue;
            }
            $out['sample_pages']++;
            foreach ($printed->blocks as $block) {
                foreach ($block['marks'] ?? [] as $mark) {
                    $key = ['work' => 'marked_work', 'manuscript' => 'marked_copy', 'person' => 'marked_person'][$mark['kind']] ?? null;
                    if ($key) {
                        $out[$key]++;
                    }
                }
            }
            $out['entries'] += SourceEntry::where('source_id', $source->id)->where('source_volume_id', $p->source_volume_id)->where('page_start', $p->page)
                ->where('role', SourceEntry::ROLE_ENTRY)->where('status', '!=', SourceEntry::STATUS_REJECTED)->count();
            $out['items'] += $printed->items->where('page_start', $p->page)->count();
            $out['items_linked'] += $printed->items->where('page_start', $p->page)->filter(fn ($item) => SourceEntry::where('source_item_id', $item->id)
                ->where('status', '!=', SourceEntry::STATUS_REJECTED)->exists())->count();
        }

        return $out;
    }
}
