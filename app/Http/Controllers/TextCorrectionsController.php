<?php

namespace App\Http\Controllers;

use App\Models\TextCorrection;
use App\Support\TextCorrector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A reader's correction of a piece of a source's text (step 14.598, backlog items 131 and 62), from the selection's
 * button on a source page or entry. JSON for the page's script.
 */
class TextCorrectionsController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'replacement' => ['required', 'string', 'max:' . \App\Support\TextAnchor::QUOTE_MAX],
            'kind' => ['required', 'in:' . implode(',', array_keys(TextCorrection::KINDS))],
            'reason' => ['nullable', 'string', 'max:2000'],
            'credit_name' => ['nullable', 'string', 'max:150'],
        ]);
        $notes = app(NotesController::class);
        [$record, $page] = $notes->record(new Request((array) $request->input('link')));
        $anchor = $notes->anchor($request, $record);
        abort_unless($anchor, 422);
        $user = $request->user();
        if (! $user->can(TextCorrection::PERMISSION) && TextCorrection::where('user_id', $user->id)->where('status', 'pending')->count() >= TextCorrection::MAX_PENDING) {
            return response()->json(['message' => __('پیشنهادهای در انتظار داوری شما بسیار است؛ پس از داوری آن‌ها دوباره بکوشید.')], 429);
        }

        $correction = new TextCorrection([
            'user_id' => $user->id, 'linkable_type' => $record::class, 'linkable_id' => $record->getKey(), 'page' => $page,
            'quote' => $anchor['quote'], 'prefix' => $anchor['prefix'], 'suffix' => $anchor['suffix'],
            'replacement' => trim(preg_replace('/\s+/u', ' ', $data['replacement'])), 'kind' => $data['kind'],
            'reason' => trim((string) ($data['reason'] ?? '')) ?: null, 'status' => 'pending',
        ]);
        $correction->setRelation('linkable', $record);
        // a typo must be one the text can take; a print mistake only has to differ
        if ($correction->kind === 'typo' && ($error = TextCorrector::check($correction))) {
            return response()->json(['message' => TextCorrector::ERRORS[$error]], 422);
        }
        if (\App\Support\TextAnchor::fold($correction->replacement) === \App\Support\TextAnchor::fold($correction->quote) && $correction->kind === 'print') {
            return response()->json(['message' => TextCorrector::ERRORS['unchanged']], 422);
        }
        $correction->save();
        if ($error = $correction->submit($user, mb_substr(trim((string) ($data['credit_name'] ?? '')), 0, 150) ?: null)) {
            $correction->delete();

            return response()->json(['message' => TextCorrector::ERRORS[$error]], 422);
        }

        return response()->json($correction->fresh()->row(true) + ['reload' => $correction->status === 'applied']);
    }

    /** The maker takes back a correction still waiting. */
    public function destroy(Request $request, TextCorrection $correction): JsonResponse
    {
        abort_unless($correction->user_id === $request->user()->id && $correction->status === 'pending', 404);
        $correction->delete();

        return response()->json(['deleted' => true]);
    }
}
