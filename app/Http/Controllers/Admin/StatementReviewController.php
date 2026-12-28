<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attestation;
use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Property;
use App\Models\Statement;
use App\Statements\Gateway;
use App\Statements\Refresh;
use App\Statements\Refused;
use App\Statements\ReviewList;
use App\Statements\ValueKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The panel's «بازبینی کاتبان» (backlog item 206, step 14.853): the copies whose statements of the scribe need a
 * reviewer (App\Statements\ReviewList), each with every saying of its sources, and the reviewer's decision on one of
 * them. A decision is a judgement written through the Gateway. While the scribe is at the stage «shadow» it changes
 * the statements only: the record's columns, and so the site, stay as they are until the cutover.
 */
class StatementReviewController extends Controller
{
    private const PROPERTY = 'scribe';

    private const VERDICTS = [Judgement::ACCEPT, Judgement::ALTERNATIVE, Judgement::REJECT];

    public function index(Request $request)
    {
        $closed = $request->query('view') === 'closed';
        $base = fn () => DB::table(ReviewList::TABLE)->where('property', self::PROPERTY)->whereNull('gone_at')
            ->when($closed, fn ($q) => $q->whereNotNull('closed_at'), fn ($q) => $q->whereNull('closed_at'));
        $counts = $base()->selectRaw('reason, COUNT(*) n')->groupBy('reason')->pluck('n', 'reason');
        $reason = array_key_exists($request->query('reason'), ReviewList::REASONS) ? $request->query('reason')
            : (collect(array_keys(ReviewList::REASONS))->first(fn ($key) => $counts->get($key)) ?? array_key_first(ReviewList::REASONS));

        $items = $base()->where('reason', $reason)->when($request->integer('copy'), fn ($q, $copy) => $q->whereIn('entity_id',
            Entity::query()->where('type', Entity::MANUSCRIPT)->where('record_id', $copy)->select('id')))
            ->orderBy($closed ? 'closed_at' : 'entity_id', $closed ? 'desc' : 'asc')->paginate(20)->withQueryString();

        return view('admin.statement-review.index', [
            'items' => $items, 'cards' => $this->cards($items->getCollection()->pluck('entity_id')->all()), 'counts' => $counts,
            'reason' => $reason, 'closed' => $closed,
            'totals' => DB::table(ReviewList::TABLE)->where('property', self::PROPERTY)->whereNull('gone_at')
                ->selectRaw('closed_at IS NOT NULL closed, COUNT(*) n')->groupBy(DB::raw('closed_at IS NOT NULL'))->pluck('n', 'closed'),
            'closers' => \App\Models\User::query()->whereIn('id', $items->getCollection()->pluck('closed_by')->filter()->unique())->pluck('name', 'id'),
            'lastSweep' => ($last = DB::table(ReviewList::TABLE)->max('last_seen_at')) ? \Illuminate\Support\Carbon::parse($last) : null,
            'stage' => \App\Statements\Registry::get(self::PROPERTY)->stage,
        ]);
    }

    public function judge(Request $request, int $item, Gateway $gateway, Refresh $refresh, ReviewList $list)
    {
        $row = DB::table(ReviewList::TABLE)->where('id', $item)->first() ?? abort(404);
        $validated = $request->validate(['statement' => 'required|integer', 'verdict' => 'required|in:' . implode(',', self::VERDICTS),
            'reason' => 'nullable|string|max:500']);
        $statement = Statement::query()->where('subject_entity_id', $row->entity_id)->where('property_id', Property::byKey(self::PROPERTY)->id)
            ->findOrFail($validated['statement']);

        try {
            DB::transaction(function () use ($gateway, $refresh, $list, $statement, $validated, $row) {
                $gateway->judge($statement, $validated['verdict'], auth()->id(), array_filter(['reason' => $validated['reason'] ?? null]) + ['via' => 'panel']);
                $refresh->entity(Entity::query()->findOrFail($row->entity_id));
                $list->close($row->id, auth()->id(), 'داوری شد');
            });
        } catch (Refused $e) {
            return back()->with('error', 'ثبت نشد: ' . $e->getMessage());
        }

        return back()->with('success', 'داوری ثبت شد و مورد بسته شد. تا چرخش، ستون‌های رکورد و صفحۀ نسخه تغییری نمی‌کنند.');
    }

    public function close(Request $request, int $item, ReviewList $list)
    {
        DB::table(ReviewList::TABLE)->where('id', $item)->exists() || abort(404);
        $validated = $request->validate(['note' => 'nullable|string|max:500']);
        $list->close($item, auth()->id(), $validated['note'] ?? null);

        return back()->with('success', 'مورد بسته شد و در اجراهای بعدی هم بسته می‌ماند.');
    }

    public function reopen(int $item, ReviewList $list)
    {
        DB::table(ReviewList::TABLE)->where('id', $item)->exists() || abort(404);
        $list->reopen($item);

        return back()->with('success', 'مورد به فهرست بازگشت.');
    }

    /**
     * What the page shows of each copy: the record, and every statement of its scribe with the sayings behind it.
     *
     * @param  list<int>  $entityIds
     * @return array<int, array<string, mixed>> by entity id
     */
    private function cards(array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }
        $property = Property::byKey(self::PROPERTY)->id;
        $entities = Entity::query()->whereIn('id', $entityIds)->pluck('record_id', 'id');
        $copies = DB::table('manuscripts')->whereIn('id', $entities->values())
            ->get(['id', 'work_id', 'city', 'library', 'shelfmark', 'copy_date_raw', 'scribe_name', 'scribe_id', 'is_bika', 'has_other_scribes'])->keyBy('id');
        $scribes = DB::table('people')->whereIn('id', $copies->pluck('scribe_id')->filter())->pluck('name', 'id');
        $works = DB::table('works')->whereIn('id', $copies->pluck('work_id')->filter())->get(['id', 'primary_title', 'author_name'])->keyBy('id');

        $statements = Statement::query()->whereIn('subject_entity_id', $entityIds)->where('property_id', $property)
            ->orderByRaw('basis IS NULL')->orderBy('position')->orderBy('id')->get();
        $people = DB::table('entities')->join('people', 'people.id', '=', 'entities.record_id')->where('entities.type', Entity::PERSON)
            ->whereIn('entities.id', $statements->pluck('value_entity_id')->filter()->unique())->get(['entities.id', 'people.id as person', 'people.name'])->keyBy('id');
        $said = DB::table('attestations as a')->leftJoin('source_entries as e', 'e.id', '=', 'a.source_entry_id')
            ->leftJoin('sources as s', 's.id', '=', 'e.source_id')->whereIn('a.statement_id', $statements->pluck('id'))->whereNull('a.retracted_at')
            ->orderBy('a.id')->get(['a.statement_id', 'a.kind', 'a.method', 'a.reader', 'a.value_text', 'a.raw_text', 'a.hedge_raw', 'a.stance',
                's.short_name', 's.title', 'e.id as entry'])->groupBy('statement_id');
        $waiting = Judgement::query()->whereIn('statement_id', $statements->pluck('id'))->where('needs_review', true)->pluck('review_why', 'statement_id');

        $cards = [];
        foreach ($entityIds as $entityId) {
            $copy = $copies[$entities[$entityId] ?? 0] ?? null;
            $cards[$entityId] = [
                'copy' => $copy,
                // what the record holds today: its wording, or the name of the person it is linked to
                'now' => $copy ? ($copy->scribe_name ?: ($scribes[$copy->scribe_id] ?? null)) : null,
                'work' => $copy ? ($works[$copy->work_id] ?? null) : null,
                'statements' => $statements->where('subject_entity_id', $entityId)->map(fn (Statement $s) => [
                    'id' => $s->id, 'status' => $s->status, 'in_effect' => $s->basis !== null, 'waiting' => $waiting[$s->id] ?? null,
                    'value' => match (true) {
                        $s->value_key === ValueKey::ABSENT => 'بی‌کا (نام کاتب ندارد)',
                        $s->value_key === ValueKey::OTHERS => 'و دیگران (نام‌نبرده)',
                        default => $s->value_text ?? '—',
                    },
                    'person' => $people[$s->value_entity_id] ?? null,
                    'said' => ($said[$s->id] ?? collect())->all(),
                ])->values()->all(),
            ];
        }

        return $cards;
    }
}
