<?php

namespace App\Http\Controllers;

use App\Models\Bookmark;
use App\Models\ReadingItem;
use App\Models\SourceVolume;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The desk's reading queue of source pages and entries (step 14.570): queued from the page itself, read in order
 * with «خواندم»، ordered and cleared on the desk. Private to the user.
 */
class ReadingController extends Controller
{
    /** Queues the page or entry, or takes it out of the queue. */
    public function toggle(Request $request): JsonResponse
    {
        [$record, $page] = $this->record($request);
        $user = $request->user();
        $item = ReadingItem::where('user_id', $user->id)->where('readable_type', $record::class)->where('readable_id', $record->getKey())->where('page', $page)->first();
        if ($item && ! $item->read_at) {
            $item->delete();

            return response()->json(['queued' => false, 'unread' => $this->unread($request)]);
        }
        abort_if(! $item && ReadingItem::where('user_id', $user->id)->count() >= ReadingItem::LIMIT, 422);
        $item = ReadingItem::enqueue($user, $record, $page);

        return response()->json(['queued' => true, 'id' => $item->id, 'unread' => $this->unread($request)]);
    }

    /** Queues the next pages of the volume after this one. */
    public function following(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => 'required|integer|min:1', 'page' => 'required|integer|min:1', 'count' => 'nullable|integer|min:1|max:50']);
        $volume = SourceVolume::findOrFail($data['id']);
        $user = $request->user();
        $pages = ReadingItem::followingPages($volume, (int) $data['page'], (int) ($data['count'] ?? 10));
        $room = ReadingItem::LIMIT - ReadingItem::where('user_id', $user->id)->count();
        foreach (array_slice($pages, 0, max(0, $room)) as $page) {
            ReadingItem::enqueue($user, $volume, $page);
        }

        return response()->json(['added' => min(count($pages), max(0, $room)), 'unread' => $this->unread($request)]);
    }

    /** Marks the item read; the address of the next unread one, if any. */
    public function read(Request $request, ReadingItem $item): JsonResponse
    {
        $this->own($request, $item);
        $item->update(['read_at' => now()]);
        $next = ReadingItem::nextFor($request->user(), $item);
        $next?->loadMissing('readable');

        return response()->json(['next' => $next?->url(), 'unread' => $this->unread($request)]);
    }

    /** Moves a read item back into the queue, at its old place. */
    public function unreadItem(Request $request, ReadingItem $item): JsonResponse
    {
        $this->own($request, $item);
        $item->update(['read_at' => null]);

        return response()->json(['unread' => $this->unread($request)]);
    }

    public function destroy(Request $request, ReadingItem $item): JsonResponse
    {
        $this->own($request, $item);
        $item->delete();

        return response()->json(['deleted' => true]);
    }

    /** The new order of the unread items: their ids; another's are left out. */
    public function order(Request $request): JsonResponse
    {
        $ids = array_map('intval', (array) $request->validate(['items' => 'required|array|max:1000', 'items.*' => 'integer'])['items']);
        $own = ReadingItem::where('user_id', $request->user()->id)->whereIn('id', $ids)->pluck('id')->flip();
        $position = 0;
        foreach ($ids as $id) {
            if (isset($own[$id])) {
                ReadingItem::whereKey($id)->update(['position' => ++$position]);
            }
        }

        return response()->json(['ordered' => $position]);
    }

    /** Forgets the read items. */
    public function clearRead(Request $request)
    {
        ReadingItem::where('user_id', $request->user()->id)->whereNotNull('read_at')->delete();

        return redirect()->route('desk', ['tab' => 'reading']);
    }

    private function unread(Request $request): int
    {
        return ReadingItem::where('user_id', $request->user()->id)->whereNull('read_at')->count();
    }

    private function own(Request $request, ReadingItem $item): void
    {
        abort_unless($item->user_id === $request->user()->id, 404);
    }

    /** @return array{0: \Illuminate\Database\Eloquent\Model, 1: int} */
    private function record(Request $request): array
    {
        $data = $request->validate([
            'type' => 'required|in:' . implode(',', ReadingItem::TYPES),
            'id' => 'required|integer|min:1',
            'page' => 'nullable|integer|min:1|max:100000',
        ]);
        $page = $data['type'] === 'source-page' ? (int) ($data['page'] ?? 0) : 0;
        abort_if($data['type'] === 'source-page' && ! $page, 422);

        return [Bookmark::classFor($data['type'])::findOrFail($data['id']), $page];
    }
}
