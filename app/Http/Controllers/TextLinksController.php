<?php

namespace App\Http\Controllers;

use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\TextLink;
use App\Support\PrintedPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A reader's links from pieces of a source's text to records of the site (step 14.591, backlog item 119), made from
 * the selection's button on a source page or entry. JSON for the page's script.
 */
class TextLinksController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'target.type' => ['required', 'in:' . implode(',', array_keys(TextLink::TARGETS))],
            'target.id' => ['required', 'integer', 'min:1'],
            'target.page' => ['nullable', 'required_if:target.type,page', 'integer', 'min:1', 'max:100000'],
            'credit_name' => ['nullable', 'string', 'max:150'],
        ]);
        $notes = app(NotesController::class);
        [$record, $page] = $notes->record(new Request((array) $request->input('link')));
        $anchor = $notes->anchor($request, $record);
        abort_unless($anchor, 422);
        $class = TextLink::TARGETS[$data['target']['type']];
        $target = $class::find($data['target']['id']);
        if (! $target) {
            return response()->json(['message' => __('این رکورد پیدا نشد.')], 422);
        }
        // a page of a source (step 14.693): the volume its address reaches, and a page the volume has
        $targetPage = null;
        if ($target instanceof SourceVolume) {
            $targetPage = (int) $data['target']['page'];
            if (! $target->source || ! self::reachable($target)) {
                return response()->json(['message' => __('این رکورد پیدا نشد.')], 422);
            }
            if (! PrintedPage::exists($target, $targetPage)) {
                return response()->json(['message' => __('این صفحه در این جلد نیست.')], 422);
            }
        }
        $user = $request->user();
        if (TextLink::where('user_id', $user->id)->where('status', 'pending')->count() >= TextLink::MAX_PENDING) {
            return response()->json(['message' => __('پیوندهای در انتظار داوری شما بسیار است؛ پس از داوری آن‌ها دوباره بکوشید.')], 429);
        }

        $link = TextLink::firstOrCreate([
            'user_id' => $user->id, 'linkable_type' => $record::class, 'linkable_id' => $record->getKey(), 'page' => $page,
            'quote' => $anchor['quote'], 'target_type' => $class, 'target_id' => $target->getKey(),
            'target_page' => $targetPage,
        ], ['prefix' => $anchor['prefix'], 'suffix' => $anchor['suffix']]);
        if ($link->wasRecentlyCreated || $link->status === 'rejected') {
            $link->submit($user, mb_substr(trim((string) ($data['credit_name'] ?? '')), 0, 150) ?: null);
        }

        return response()->json(self::row($link->fresh(), true));
    }

    /**
     * The volumes of a source a link may go to (step 14.693), each with its first and last page: by the source's id, or
     * by its code. Only the volumes whose pages the site shows, one for each volume number, as its address reaches.
     */
    public function volumes(Request $request): JsonResponse
    {
        $source = $request->filled('code') ? Source::where('code', (string) $request->query('code'))->first() : Source::find((int) $request->query('source'));
        abort_unless($source, 404);
        $volumes = SourceVolume::where('source_id', $source->id)->orderBy('volume_number')->orderBy('id')->get()->unique('volume_number')->values();
        $ids = $volumes->pluck('id');
        $paged = DB::table('source_pages')->whereIn('source_volume_id', $ids)->groupBy('source_volume_id')
            ->selectRaw('source_volume_id, min(page) first_page, max(page) last_page')->get()->keyBy('source_volume_id');
        $byItem = DB::table('source_items')->whereIn('source_volume_id', $ids->diff($paged->keys()))->groupBy('source_volume_id')
            ->selectRaw('source_volume_id, min(page_start) first_page, max(page_end) last_page')->get()->keyBy('source_volume_id');
        $rows = $volumes->map(function (SourceVolume $v) use ($paged, $byItem) {
            $range = $paged[$v->id] ?? $byItem[$v->id] ?? null;

            return $range && $range->first_page !== null ? ['id' => $v->id, 'number' => $v->volume_number, 'title' => $v->shown_title,
                'first' => (int) $range->first_page, 'last' => (int) $range->last_page] : null;
        })->filter()->values();

        return response()->json(['source' => ['id' => $source->id, 'code' => $source->code, 'label' => $source->title],
            'unit' => $source->unit === 'ستون' ? __('ستون') : __('ص'), 'volumes' => $rows]);
    }

    /** Whether the volume is the one its source's address /sources/{code}/{volume} reaches. */
    private static function reachable(SourceVolume $volume): bool
    {
        return SourceVolume::where('source_id', $volume->source_id)->where('volume_number', $volume->volume_number)->orderBy('id')->value('id') === $volume->id;
    }

    public function destroy(Request $request, TextLink $link): JsonResponse
    {
        abort_unless($link->user_id === $request->user()->id, 404);
        $link->delete();

        return response()->json(['deleted' => true]);
    }

    /** A link as the page's script reads it. */
    public static function row(TextLink $link, bool $mine): array
    {
        return [
            'id' => 'l' . $link->id, 'link' => $link->id, 'kind' => 'link', 'quote' => $link->quote, 'prefix' => $link->prefix, 'suffix' => $link->suffix,
            'mine' => $mine, 'status' => $link->status, 'name' => $link->publicName(), 'target' => $link->targetRow(),
            'review_note' => $mine ? $link->review_note : null,
        ];
    }
}
