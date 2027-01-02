<?php

namespace App\Support;

use App\Models\SourceItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where the site's sources name a record (step 13.136): the marks of their page texts linked to it (source_page_links,
 * steps 13.129 and 13.133), the reverse of the link on the page: for a person's page where he is named (step 13.136),
 * for an entry's page the entries that refer to it (13.140), for a copy's page where it is cited (13.155). Each
 * with the page, the entry whose text holds the mark and the words after or before it, and the words around the mark.
 */
class SourceMentions
{
    /**
     * The mentions of a person or an entry, by source, in the order of the volumes and pages.
     *
     * @return Collection<string, Collection<int, array{place: string, url: string, entry: ?SourceItem, before: string, name: string, after: string}>>
     */
    public static function of(Model $record, int $limit = 200, int $offset = 0, ?int $sourceId = null): Collection
    {
        // the links of the page first, by their order alone; the pages' texts only for those (a library has 1,439)
        $ids = self::links($record, $sourceId)
            ->join('source_pages as p', 'p.id', '=', 'l.source_page_id')
            ->join('source_volumes as v', 'v.id', '=', 'p.source_volume_id')
            ->join('sources as s', 's.id', '=', 'v.source_id')
            ->orderBy('s.rank')->orderBy('v.volume_number')->orderBy('p.page')->orderBy('l.ordinal')->orderBy('l.id')
            ->offset($offset)->limit($limit)->pluck('l.id');
        if ($ids->isEmpty()) {
            return collect();
        }
        $rows = DB::table('source_page_links as l')
            ->join('source_pages as p', 'p.id', '=', 'l.source_page_id')
            ->join('source_volumes as v', 'v.id', '=', 'p.source_volume_id')
            ->join('sources as s', 's.id', '=', 'v.source_id')
            ->whereIn('l.id', $ids)
            ->orderBy('s.rank')->orderBy('v.volume_number')->orderBy('p.page')->orderBy('l.ordinal')->orderBy('l.id')
            ->get(['l.ordinal', ...(self::hasSpans() ? ['l.offset', 'l.span'] : []), 'p.page', 'p.text', 'v.id as volume_id', 'v.volume_number', 's.id as source_id', 's.code', 's.title', 's.short_name', 's.unit', 's.language']);

        // the entries the pages are part of, their texts without the marks
        $entries = SourceItem::with('source')->whereIn('source_volume_id', $rows->pluck('volume_id')->unique())
            ->whereIn('kind', [SourceItem::KIND_ENTRY, SourceItem::KIND_SUB_ENTRY, SourceItem::KIND_ADDENDUM])
            ->where(function ($q) use ($rows) {
                foreach ($rows as $row) {
                    $q->orWhere(fn ($q) => $q->where('source_volume_id', $row->volume_id)->where('page_start', '<=', $row->page)->where('page_end', '>=', $row->page));
                }
            })->get(['id', 'source_id', 'source_volume_id', 'volume_number', 'item_key', 'title', 'page_start', 'page_end', 'text']);
        $bare = fn (string $s) => preg_replace('/[\s\p{M}]+/u', '', $s);

        return $rows->map(function ($row) use ($entries, $bare) {
            // a mark, or words of no mark (a reference to the source itself, step 13.155) where they start
            $mark = $row->ordinal !== null ? collect(PageMarks::marksOf($row->text))->firstWhere('ordinal', $row->ordinal) : [
                'text' => $row->span,
                'before' => mb_substr(PageMarks::strip(mb_substr($row->text, max(0, $row->offset - 200), min(200, $row->offset))), -120),
                'after' => mb_substr(PageMarks::strip(mb_substr($row->text, $row->offset + mb_strlen((string) $row->span), 200)), 0, 80),
            ];
            $on = $entries->filter(fn ($e) => $e->source_volume_id === $row->volume_id && $e->page_start <= $row->page && $e->page_end >= $row->page);
            // of the page's entries, the one that holds the mark with the words after it («… الطوسي المتوفى سنة 672»), or
            // before it, for a short entry that ends with the mark («( ديوان حسيني سادات ) مر بعنوان أمير حسيني في (ص 100).»)
            $holding = $on;
            foreach ([($mark['text'] ?? '') . mb_substr($mark['after'] ?? '', 0, 30), mb_substr($mark['before'] ?? '', -20) . ($mark['text'] ?? '')] as $needle) {
                if ($holding->count() !== 1) {
                    $holding = $on->filter(fn ($e) => str_contains($bare((string) $e->text), $bare($needle)));
                }
            }

            return [
                'source' => $row->short_name ?: $row->title,
                'code' => $row->code,
                'language' => $row->language ?: config('locales.default'),
                'place' => Num::digits(__('ج') . ' ' . $row->volume_number . '، ' . ($row->unit === 'ستون' ? __('ستون') : __('ص')) . ' ' . $row->page),
                'url' => route('source-pages.show', [$row->code, $row->volume_number, $row->page]) . ($row->ordinal !== null ? '#m' . $row->ordinal : '#r' . $row->offset),
                'entry' => $holding->count() === 1 ? $holding->first() : null,
                'before' => self::words($mark['before'] ?? '', -60),
                // a copy's link names the library and its shelfmark after it («المجلس: 1012»)
                ...($row->ordinal !== null && ($row->span ?? null) !== null && preg_match('/^[\s:،\-]*' . preg_quote($row->span, '/') . '/u', $mark['after'] ?? '', $m)
                    ? ['name' => ($mark['text'] ?? '') . ' ' . $row->span, 'after' => self::words(mb_substr($mark['after'], mb_strlen($m[0])), 60)]
                    : ['name' => $mark['text'] ?? '', 'after' => self::words($mark['after'] ?? '', 60)]),
            ];
        })->groupBy('source');
    }

    /**
     * One page of a record's mentions, for a record named in many places (a library or a subject in al-Dhari'a's
     * text: Razavi 1,439, backlog item 113): the mentions as of() gives them, and the paginator of the links, under
     * its own query name so that the page's other lists keep theirs, its links leading back to the section.
     *
     * @return array{0: Collection, 1: LengthAwarePaginator}
     */
    public static function paginate(Model $record, int $perPage = 20, string $pageName = 'mentions', string $fragment = 'mentions', ?int $sourceId = null): array
    {
        $total = self::links($record, $sourceId)->count();
        $page = min(max(1, (int) request()->query($pageName, 1)), max(1, (int) ceil($total / $perPage)));
        $mentions = $total ? self::of($record, $perPage, ($page - 1) * $perPage, $sourceId) : collect();
        $paginator = (new LengthAwarePaginator([], $total, $perPage, $page, ['path' => request()->url(), 'pageName' => $pageName]))
            ->appends(request()->except($pageName))->fragment($fragment);

        return [$mentions, $paginator];
    }

    /**
     * A person's mentions by source (step 14.698, the user's decision of 12 Azar 1405): one named in hundreds of places
     * (al-Majlisi, his works' author lines in Fankha and the catalogues) gets, for each source, the number of its
     * mentions and the first few, and a link to them all ($all: the source's code => that list's address).
     *
     * @return array{0: Collection, 1: array<string, array{total: int, url: string}>}
     */
    public static function bySource(Model $record, int $per = 5, ?callable $all = null): array
    {
        $counts = self::links($record)->join('source_pages as p', 'p.id', '=', 'l.source_page_id')
            ->join('source_volumes as v', 'v.id', '=', 'p.source_volume_id')->join('sources as s', 's.id', '=', 'v.source_id')
            ->groupBy('s.id', 's.code', 's.title', 's.short_name', 's.rank')->orderBy('s.rank')->orderBy('s.id')
            ->get(['s.id', 's.code', 's.title', 's.short_name', DB::raw('count(*) as n')]);
        $mentions = collect();
        $more = [];
        foreach ($counts as $c) {
            $label = $c->short_name ?: $c->title;
            $mentions[$label] = self::of($record, $per, 0, (int) $c->id)->flatten(1);
            if ($c->n > $per && $all) {
                $more[$label] = ['total' => (int) $c->n, 'url' => $all($c->code)];
            }
        }

        return [$mentions, $more];
    }

    /**
     * Where a printed page is cited (step 14.994): all its mentions in pages of 20; of a page cited in more places by
     * several sources (Zirikli 3/301: 1,688 of its 1,692 are al-Azhar's), the first few of each source with a link to that
     * source's list, which the address asks for by ?cited_from=<code>.
     *
     * @return array{0: Collection, 1: ?LengthAwarePaginator, 2: array<string, array{total: int, url: string}>, 3: ?int}
     */
    public static function ofPage(Model $page, int $per = 20): array
    {
        $from = request()->query('cited_from');
        $source = is_string($from) && $from !== '' ? DB::table('sources')->where('code', $from)->value('id') : null;
        if (! $source && self::links($page)->count() > $per) {
            [$mentions, $more] = self::bySource($page, 5, fn ($code) => request()->url() . '?' . http_build_query(['cited_from' => $code]) . '#cited');
            if ($mentions->count() > 1) {
                return [$mentions, null, $more, self::links($page)->count()];
            }
        }
        [$mentions, $paginator] = self::paginate($page, $per, 'cited', 'cited', $source ? (int) $source : null);

        return [$mentions, $paginator, [], null];
    }

    /** The record's links that stand, of one source when given */
    private static function links(Model $record, ?int $sourceId = null): \Illuminate\Database\Query\Builder
    {
        return DB::table('source_page_links as l')
            ->where('l.target_type', $record::class)->where('l.target_id', $record->getKey())->whereNull('l.rejected_at')
            ->when($sourceId, fn ($q) => $q->whereIn('l.source_page_id', DB::table('source_pages as sp')->join('source_volumes as sv', 'sv.id', '=', 'sp.source_volume_id')
                ->where('sv.source_id', $sourceId)->select('sp.id')));
    }

    /**
     * Whether source_page_links has the words of no mark (step 13.155): the code runs before its migration on a deploy,
     * so it asks once a process.
     */
    public static function hasSpans(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('source_page_links', 'span');
    }

    /** About $length letters of the text from its end (negative) or start, cut at a word and on one line. */
    private static function words(string $text, int $length): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= abs($length)) {
            return $text;
        }

        return $length < 0
            ? preg_replace('/^\S*\s/u', '', mb_substr($text, $length))
            : preg_replace('/\s\S*$/u', '', mb_substr($text, 0, $length));
    }
}
