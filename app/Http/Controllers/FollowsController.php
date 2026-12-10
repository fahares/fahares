<?php

namespace App\Http\Controllers;

use App\Models\Follow;
use App\Models\SavedSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The desk's saved searches and followed records (step 14.569): saved from the search page, followed from a record's
 * page, and seen, renamed, silenced or dropped on the desk. `desk:check-follows` finds what is new. Private to the
 * user: another's answers 404.
 */
class FollowsController extends Controller
{
    /** Saves the search the page shows: its tab and parameters, with a title of the user's or one made from it. */
    public function storeSearch(Request $request): JsonResponse
    {
        $data = $request->validate(['params' => 'required|array', 'title' => 'nullable|string|max:160']);
        $params = collect($data['params'])->except(SavedSearch::DROPPED)
            ->filter(fn ($v) => $v !== null && $v !== '' && $v !== [])->all();
        $type = in_array($params['type'] ?? null, SearchController::TYPES, true) ? $params['type'] : 'works';
        $params['type'] = $type;
        abort_if(strlen(json_encode($params)) > 4000, 422);
        ksort($params);
        $user = $request->user();
        // the same search saved twice is the one search
        if ($same = SavedSearch::where('user_id', $user->id)->get()->first(fn ($s) => $s->params == $params)) {
            return response()->json(['id' => $same->id, 'title' => $same->title, 'desk' => route('desk', ['tab' => 'follows'])]);
        }
        abort_if(SavedSearch::where('user_id', $user->id)->count() >= SavedSearch::LIMIT, 422, __('بیش از :count جست‌وجو نمی‌شود نگه داشت.', ['count' => SavedSearch::LIMIT]));

        $search = SavedSearch::create([
            'user_id' => $user->id, 'type' => $type, 'params' => $params, 'checked_at' => now(),
            'title' => trim((string) ($data['title'] ?? '')) ?: SavedSearch::defaultTitle($type, $params),
        ]);

        return response()->json(['id' => $search->id, 'title' => $search->title, 'desk' => route('desk', ['tab' => 'follows'])]);
    }

    public function updateSearch(Request $request, SavedSearch $search): JsonResponse
    {
        abort_unless($search->user_id === $request->user()->id, 404);
        $data = $request->validate(['title' => 'sometimes|required|string|max:160', 'notify' => 'sometimes|boolean']);
        if (isset($data['title'])) {
            $search->title = trim($data['title']);
        }
        if (array_key_exists('notify', $data)) {
            $search->notify = (bool) $data['notify'];
            // alerts switched back on count from now, not from the last run before they were off
            $search->checked_at = $search->notify ? now() : $search->checked_at;
        }
        $search->save();

        return response()->json(['id' => $search->id, 'title' => $search->title, 'notify' => $search->notify]);
    }

    public function seenSearch(Request $request, SavedSearch $search): JsonResponse
    {
        abort_unless($search->user_id === $request->user()->id, 404);
        $search->seen();

        return response()->json(['seen' => true]);
    }

    public function destroySearch(Request $request, SavedSearch $search): JsonResponse
    {
        abort_unless($search->user_id === $request->user()->id, 404);
        $search->delete();

        return response()->json(['deleted' => true]);
    }

    /** Follows a work, person or library, or stops following it. */
    public function toggle(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => 'required|in:' . implode(',', array_keys(Follow::TYPES)), 'id' => 'required|integer|min:1']);
        $class = Follow::TYPES[$data['type']][0];
        $record = $class::findOrFail($data['id']);
        $user = $request->user();
        $follow = Follow::where('user_id', $user->id)->where('followable_type', $class)->where('followable_id', $record->getKey())->first();
        if ($follow) {
            $follow->delete();

            return response()->json(['on' => false]);
        }
        abort_if(Follow::where('user_id', $user->id)->count() >= Follow::LIMIT, 422);
        Follow::create(['user_id' => $user->id, 'followable_type' => $class, 'followable_id' => $record->getKey(), 'checked_at' => now()]);

        return response()->json(['on' => true]);
    }

    public function seenFollow(Request $request, Follow $follow): JsonResponse
    {
        abort_unless($follow->user_id === $request->user()->id, 404);
        $follow->update(['news' => null]);

        return response()->json(['seen' => true]);
    }

    public function destroyFollow(Request $request, Follow $follow): JsonResponse
    {
        abort_unless($follow->user_id === $request->user()->id, 404);
        $follow->delete();

        return response()->json(['on' => false]);
    }
}
