<?php

namespace App\Http\Controllers;

use App\Models\TextLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $user = $request->user();
        if (TextLink::where('user_id', $user->id)->where('status', 'pending')->count() >= TextLink::MAX_PENDING) {
            return response()->json(['message' => __('پیوندهای در انتظار داوری شما بسیار است؛ پس از داوری آن‌ها دوباره بکوشید.')], 429);
        }

        $link = TextLink::firstOrCreate([
            'user_id' => $user->id, 'linkable_type' => $record::class, 'linkable_id' => $record->getKey(), 'page' => $page,
            'quote' => $anchor['quote'], 'target_type' => $class, 'target_id' => $target->getKey(),
        ], ['prefix' => $anchor['prefix'], 'suffix' => $anchor['suffix']]);
        if ($link->wasRecentlyCreated || $link->status === 'rejected') {
            $link->submit($user, mb_substr(trim((string) ($data['credit_name'] ?? '')), 0, 150) ?: null);
        }

        return response()->json(self::row($link->fresh(), true));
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
