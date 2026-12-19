<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Review\CollectiveReview;
use App\Suggestions\Contributions;
use App\Suggestions\SuggestionRegistry;
use App\Suggestions\TextContributions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * «اصلاحات و تعلیقات», config('contributions.title') (backlog items 63 and 80): the approved corrections of the whole site, newest first, and
 * the page of each researcher who let their name be shown. What is public is decided by Contributions.
 */
class ContributionsController extends Controller
{
    /** Translated where shown (contributions/index.blade.php) @i18n */
    public const PERIODS = ['30' => '۳۰ روز اخیر', '365' => 'یک سال اخیر'];

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $all = Contributions::publicQuery();
        $notes = TextContributions::notes();
        $corrections = TextContributions::corrections();
        $text = (clone $notes)->count() + (clone $corrections)->count();
        $stats = [
            // the readers' notes and corrections of the sources' text count beside the suggestions (step 14.753)
            'total' => (clone $all)->count() + $text,
            'contributors' => DB::query()->fromSub((clone $all)->whereNotNull('user_id')->select('user_id')->toBase()
                ->union((clone $notes)->select('user_id')->toBase())->union((clone $corrections)->select('user_id')->toBase()), 'u')->count(),
            'records' => (clone $all)->distinct()->count(DB::raw("CONCAT(suggestable_type, ':', suggestable_id)")),
            'recent' => (clone $all)->where('reviewed_at', '>=', now()->subDays(30))->count()
                + (clone $notes)->whereRaw(TextContributions::dateColumn('note') . ' >= ?', [now()->subDays(30)])->count()
                + (clone $corrections)->whereRaw(TextContributions::dateColumn('correction') . ' >= ?', [now()->subDays(30)])->count(),
        ];

        return view('contributions.index', [
            'items' => $this->feed($this->parts($filters, $filters['researcher'])),
            'stats' => $stats,
            'review' => $this->review($request),
            'researchers' => $this->researchers(),
            'filters' => $filters,
            'researcher' => null,
        ]);
    }

    public function show(Request $request, User $user)
    {
        $credited = Contributions::creditedTo($user);
        $notes = TextContributions::credited(TextContributions::notes(), $user->id);
        $corrections = TextContributions::credited(TextContributions::corrections(), $user->id);
        $counts = ['suggestions' => (clone $credited)->count(), 'notes' => (clone $notes)->count(), 'corrections' => (clone $corrections)->count()];
        abort_unless(array_sum($counts) > 0, 404);

        $filters = $this->filters($request);
        $firsts = array_filter([
            (clone $credited)->min('reviewed_at'),
            (clone $notes)->selectRaw('MIN(' . TextContributions::dateColumn('note') . ') AS d')->value('d'),
            (clone $corrections)->selectRaw('MIN(' . TextContributions::dateColumn('correction') . ') AS d')->value('d'),
        ]);

        return view('contributions.index', [
            'items' => $this->feed($this->parts($filters, $user->id)),
            'stats' => null,
            'review' => null,
            'researchers' => collect(),
            'filters' => $filters,
            'researcher' => [
                'user' => $user,
                'name' => $this->creditNames([$user->id])[$user->id] ?? '',
                'count' => $counts['suggestions'],
                'notes' => $counts['notes'],
                'corrections' => $counts['corrections'],
                'records' => (clone $credited)->distinct()->count(DB::raw("CONCAT(suggestable_type, ':', suggestable_id)")),
                'first' => $firsts ? min($firsts) : null,
            ],
        ]);
    }

    /** «تصحیح جمعی» (backlog item 80): each queue with what is left, and the signed-in researcher's share. */
    private function review(Request $request): array
    {
        $counts = Cache::remember('collective-review.counts', 300, fn () => CollectiveReview::counts());

        return [
            'queues' => CollectiveReview::queues()->map(fn ($queue, $key) => ['queue' => $queue] + ($counts[$key] ?? ['open' => 0, 'waiting' => 0]))->all(),
            'mine' => $request->user() ? CollectiveReview::contributionsOf($request->user()) : null,
        ];
    }

    private function filters(Request $request): array
    {
        $kind = $request->query('kind');

        return [
            'researcher' => $request->integer('researcher') ?: null,
            'type' => array_key_exists($request->query('type'), SuggestionRegistry::TYPES) ? $request->query('type') : null,
            'kind' => array_key_exists($kind, Contributions::KINDS) || $kind === TextContributions::KIND ? $kind : null,
            'period' => array_key_exists($request->query('period'), self::PERIODS) ? $request->query('period') : null,
        ];
    }

    /**
     * What the filters list, each as one query of its own: the approved suggestions, and the readers' notes and corrections
     * of the sources' text (step 14.753), which stand on a source and are of the kind «تعلیق و اصلاح متن منابع».
     * With a researcher, only what is credited to them by name.
     *
     * @return array<string, Builder>
     */
    private function parts(array $filters, ?int $researcher): array
    {
        $parts = [];
        if ($filters['kind'] !== TextContributions::KIND) {
            $parts['s'] = $this->filtered(Contributions::publicQuery(), $filters)
                ->when($researcher, fn ($q) => $q->where('user_id', $researcher)->whereNotNull('credit_name')->where('credit_name', '!=', ''));
        }
        if (in_array($filters['kind'], [null, TextContributions::KIND], true) && in_array($filters['type'], [null, 'source'], true)) {
            foreach (['note' => TextContributions::notes(), 'correction' => TextContributions::corrections()] as $entry => $query) {
                $parts[$entry] = $query
                    ->when($researcher, fn ($q) => TextContributions::credited($q, $researcher))
                    ->when($filters['period'], fn ($q, $days) => $q->whereRaw(TextContributions::dateColumn($entry) . ' >= ?', [now()->subDays((int) $days)]));
            }
        }

        return $parts;
    }

    private function filtered(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['type'], fn ($q, $type) => $q->where('suggestable_type', SuggestionRegistry::TYPES[$type]))
            ->when($filters['kind'], fn ($q, $kind) => $kind === 'note'
                ? $q->whereIn('kind', ['note', 'general'])
                : $q->where('kind', $kind))
            ->when($filters['period'], fn ($q, $days) => $q->where('reviewed_at', '>=', now()->subDays((int) $days)));
    }

    /**
     * One page of the parts, newest first: their ids and dates in one UNION, then each read from its own table. A
     * suggestion reads as Contributions sums it up, a note or a correction as TextContributions does.
     */
    private function feed(array $parts)
    {
        if (! $parts) {
            return new \Illuminate\Pagination\LengthAwarePaginator([], 0, 30, 1, ['path' => request()->url()]);
        }
        $selects = [];
        foreach ($parts as $entry => $query) {
            [$table, $date] = match ($entry) {
                's' => ['field_suggestions', 'field_suggestions.reviewed_at'],
                'note' => ['notes', TextContributions::dateColumn('note')],
                'correction' => ['text_corrections', TextContributions::dateColumn('correction')],
            };
            $selects[] = $query->toBase()->reorder()->select(DB::raw("'{$entry}' AS t"), "{$table}.id", DB::raw("{$date} AS at"));
        }
        $union = array_shift($selects);
        foreach ($selects as $select) {
            $union->unionAll($select);
        }
        $page = DB::query()->fromSub($union, 'u')->orderByDesc('at')->orderByDesc('id')->orderBy('t')->paginate(30)->withQueryString();

        $rows = collect($page->items());
        $ids = fn (string $t) => $rows->where('t', $t)->pluck('id')->all();
        $order = $rows->where('t', 's')->pluck('id')->flip();
        $suggestions = \App\Models\FieldSuggestion::with(['user', 'suggestable'])->whereIn('id', $ids('s'))->get()
            ->sortBy(fn ($s) => $order[$s->id])->values();
        $items = [
            's' => Contributions::summarize($suggestions)->keyBy(fn ($i) => $i['suggestion']->id)->all(),
            'note' => TextContributions::noteItems(\App\Models\Note::whereIn('id', $ids('note'))->get()),
            'correction' => TextContributions::correctionItems(\App\Models\TextCorrection::whereIn('id', $ids('correction'))->get()),
        ];
        // a field edit summed up with the one it was converted from leaves no line of its own
        $page->setCollection($rows->map(fn ($r) => $items[$r->t][$r->id] ?? null)->filter()->values());

        return $page;
    }

    /** Researchers shown by name, most contributions first: the thanks strip and the filter. */
    private function researchers()
    {
        $credited = fn (Builder $q) => $q->whereNotNull('user_id')->whereNotNull('credit_name')->where('credit_name', '!=', '');
        $counts = [];
        foreach ([
            [$credited(Contributions::publicQuery()), 'reviewed_at'],
            [$credited(TextContributions::notes()), TextContributions::dateColumn('note')],
            [$credited(TextContributions::corrections()), TextContributions::dateColumn('correction')],
        ] as [$query, $date]) {
            foreach ($query->selectRaw("user_id, COUNT(*) AS total, MAX({$date}) AS last_at")->groupBy('user_id')->toBase()->get() as $r) {
                $counts[$r->user_id] = [
                    'total' => ($counts[$r->user_id]['total'] ?? 0) + (int) $r->total,
                    'last_at' => max($counts[$r->user_id]['last_at'] ?? '', (string) $r->last_at),
                ];
            }
        }
        $users = User::whereIn('id', array_keys($counts))->get()->keyBy('id');
        $names = $this->creditNames(array_keys($counts));

        return collect($counts)->filter(fn ($c, $id) => $users->has($id))
            ->sortBy([['total', 'desc'], ['last_at', 'desc']])
            ->map(fn ($c, $id) => ['user' => $users[$id], 'name' => $names[$id] ?? '', 'count' => $c['total']])
            ->values();
    }

    /**
     * The name each researcher chose most recently, on a suggestion, a note or a correction.
     *
     * @param  list<int>  $userIds
     * @return array<int, string>
     */
    private function creditNames(array $userIds): array
    {
        $latest = [];
        foreach ([
            [Contributions::publicQuery(), 'reviewed_at'],
            [TextContributions::notes(), TextContributions::dateColumn('note')],
            [TextContributions::corrections(), TextContributions::dateColumn('correction')],
        ] as [$query, $date]) {
            $rows = $query->whereIn('user_id', $userIds)->whereNotNull('credit_name')->where('credit_name', '!=', '')
                ->selectRaw("user_id, credit_name, {$date} AS at")->toBase()->get();
            foreach ($rows as $r) {
                if (! isset($latest[$r->user_id]) || (string) $r->at >= $latest[$r->user_id][1]) {
                    $latest[$r->user_id] = [$r->credit_name, (string) $r->at];
                }
            }
        }

        return array_map(fn ($l) => $l[0], $latest);
    }
}
