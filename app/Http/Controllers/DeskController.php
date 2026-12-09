<?php

namespace App\Http\Controllers;

use App\Models\Bookmark;
use App\Models\FieldSuggestion;
use App\Models\MessageThread;
use App\Models\Note;
use App\Models\NoteLink;
use App\Models\RecentView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The user's «میز کار» (step 14.551, backlog item 101): three tabs, their notes (step 14.561, `NotesController`), the
 * records and source pages they bookmarked, with a folder, and the ones they opened lately; above them a summary of
 * their suggestions, letters and notifications. The record pages' button (`x-bookmark`) adds and removes a bookmark
 * here without reloading the page.
 */
class DeskController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $tab = $request->query('tab');
        if (! in_array($tab, ['notes', 'bookmarks', 'recent'], true)) {
            $tab = $request->hasAny(['type', 'folder', 'sort']) ? 'bookmarks' : 'notes';
        }

        $counts = Bookmark::where('user_id', $user->id)
            ->select('bookmarkable_type', DB::raw('page > 0 as paged'), DB::raw('count(*) as n'))
            ->groupBy('bookmarkable_type', DB::raw('page > 0'))->get()
            ->mapWithKeys(fn ($row) => [Bookmark::typeOf(new $row->bookmarkable_type, $row->paged ? 1 : 0) => (int) $row->n]);

        $view = [
            'tab' => $tab,
            'counts' => $counts,
            'total' => $counts->sum(),
            'noteTotal' => Note::where('user_id', $user->id)->count(),
            'recentTotal' => RecentView::where('user_id', $user->id)->count(),
            'filters' => ['type' => $request->query('type'), 'folder' => $request->query('folder'), 'q' => $request->query('q'), 'sort' => $request->query('sort') === 'title' ? 'title' : 'new'],
            'summary' => [
                'pending' => FieldSuggestion::where('user_id', $user->id)->where('status', 'pending')->count(),
                'messages' => MessageThread::where('user_id', $user->id)->unreadByUser()->count(),
                'notifications' => $user->unreadNotifications()->count(),
            ],
        ];

        return view('my.desk', $view + match ($tab) {
            'notes' => $this->notesTab($request),
            'bookmarks' => $this->bookmarksTab($request),
            'recent' => $this->recentTab($request),
        });
    }

    private function notesTab(Request $request): array
    {
        $query = Note::where('user_id', $request->user()->id);
        if (($q = trim((string) $request->query('q'))) !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $query->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('body', 'like', $like)
                ->orWhereHas('links', fn ($l) => $l->where('title', 'like', $like)));
        }
        $notes = $query->orderByDesc('pinned')->latest('updated_at')->latest('id')->paginate(30)->withQueryString();
        NotesController::loadLinks($notes->getCollection());

        return ['notes' => $notes];
    }

    private function bookmarksTab(Request $request): array
    {
        $user = $request->user();
        $query = $this->filtered($request);
        $bookmarks = ($request->query('sort') === 'title' ? $query->orderBy('title') : $query->latest('id'))->paginate(50)->withQueryString();
        $this->loadRecords($bookmarks->getCollection());

        // how many of the user's notes each bookmarked record has, in one query
        $noteCounts = $bookmarks->isEmpty() ? collect() : NoteLink::where('user_id', $user->id)
            ->whereIn('linkable_id', $bookmarks->pluck('bookmarkable_id')->unique())
            ->select('linkable_type', 'linkable_id', 'page', DB::raw('count(*) as n'))
            ->groupBy('linkable_type', 'linkable_id', 'page')->get()
            ->mapWithKeys(fn ($r) => [$r->linkable_type . ':' . $r->linkable_id . ':' . $r->page => (int) $r->n]);

        return ['bookmarks' => $bookmarks, 'folders' => $this->folderNames($user->id), 'noteCounts' => $noteCounts];
    }

    private function recentTab(Request $request): array
    {
        $views = RecentView::where('user_id', $request->user()->id)->latest('viewed_at')->latest('id')->limit(100)->get();
        $views->load(['viewable' => fn (MorphTo $morph) => $morph->morphWith(Bookmark::eagerLoads())]);
        foreach ($views as $view) {
            $view->row = Bookmark::describe($view->viewable, $view->page);
        }

        return ['views' => $views->filter(fn ($v) => $v->row)->values()];
    }

    /** Forgets the user's recent views. */
    public function clearRecent(Request $request)
    {
        RecentView::where('user_id', $request->user()->id)->delete();

        return redirect()->route('desk', ['tab' => 'recent']);
    }

    /** The desk's list as a CSV, with the filters the page has. */
    public function export(Request $request): StreamedResponse
    {
        $bookmarks = $this->filtered($request)->latest('id')->limit(5000)->get();
        $this->loadRecords($bookmarks);

        return response()->streamDownload(function () use ($bookmarks) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['نوع', 'عنوان', 'شناسایی', 'نشانی', 'پوشه', 'تاریخ نشان']);
            foreach ($bookmarks as $b) {
                fputcsv($out, [Bookmark::TYPES[$b->type()][1], $b->row['title'] ?? $b->title, $b->row['sub'] ?? '', $b->row['url'] ?? '',
                    $b->folder, \App\Support\Jalali::format($b->created_at, 'long')]);
            }
            fclose($out);
        }, 'fahares-desk.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(Bookmark::TYPES)),
            'id' => 'required|integer|min:1',
            'page' => 'nullable|integer|min:1|max:100000',
        ]);
        $page = $data['type'] === 'source-page' ? (int) ($data['page'] ?? 0) : 0;
        abort_if($data['type'] === 'source-page' && ! $page, 422);
        $class = Bookmark::classFor($data['type']);
        $record = $class::findOrFail($data['id']);

        $bookmark = Bookmark::firstOrCreate(
            ['user_id' => $request->user()->id, 'bookmarkable_type' => $class, 'bookmarkable_id' => $record->getKey(), 'page' => $page],
            ['title' => mb_substr(Bookmark::describe($record, $page)['title'] ?? '', 0, 255)],
        );

        return $this->json($bookmark);
    }

    public function update(Request $request, Bookmark $bookmark): JsonResponse
    {
        abort_unless($bookmark->user_id === $request->user()->id, 404);
        $data = $request->validate(['folder' => 'nullable|string|max:80']);
        $bookmark->update([
            'folder' => trim(preg_replace('/\s+/u', ' ', (string) ($data['folder'] ?? ''))) ?: null,
        ]);

        return $this->json($bookmark);
    }

    public function destroy(Request $request, Bookmark $bookmark): JsonResponse
    {
        abort_unless($bookmark->user_id === $request->user()->id, 404);
        $bookmark->delete();

        return response()->json(['on' => false]);
    }

    /** The user's folder names, for the button's folder field. */
    public function folders(Request $request): JsonResponse
    {
        return response()->json($this->folderNames($request->user()->id));
    }

    /**
     * A guest's click on the button: once signed in they come back to the record, whose button then adds the
     * bookmark (`#bookmark`). A GET changes nothing here.
     */
    public function add(Request $request)
    {
        $class = Bookmark::classFor((string) $request->query('type'));
        abort_unless($class, 404);
        $page = (int) $request->query('page');
        $row = Bookmark::describe($class::with(Bookmark::eagerLoads()[$class] ?? [])->findOrFail((int) $request->query('id')), $page);
        abort_unless($row, 404);

        return redirect($row['url'] . '#bookmark');
    }

    private function filtered(Request $request): Builder
    {
        $query = Bookmark::where('user_id', $request->user()->id);
        if (isset(Bookmark::TYPES[$type = (string) $request->query('type')])) {
            $query->ofType($type);
        }
        if (($folder = (string) $request->query('folder')) !== '') {
            $folder === '-' ? $query->whereNull('folder') : $query->where('folder', $folder);
        }
        if (($q = trim((string) $request->query('q'))) !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $query->where('title', 'like', $like);
        }

        return $query;
    }

    /** Loads the records of a page of bookmarks, one query per kind, and keeps each one's title for searching. */
    private function loadRecords($bookmarks): void
    {
        $bookmarks->load(['bookmarkable' => fn (MorphTo $morph) => $morph->morphWith(Bookmark::eagerLoads())]);
        foreach ($bookmarks as $bookmark) {
            $bookmark->row = Bookmark::describe($bookmark->bookmarkable, $bookmark->page);
            $title = mb_substr($bookmark->row['title'] ?? '', 0, 255);
            if ($bookmark->row && $title !== $bookmark->title) {
                Bookmark::whereKey($bookmark->id)->update(['title' => $title]);
            }
        }
    }

    private function folderNames(int $userId): array
    {
        return Bookmark::where('user_id', $userId)->whereNotNull('folder')->distinct()->orderBy('folder')->pluck('folder')->all();
    }

    private function json(Bookmark $bookmark): JsonResponse
    {
        return response()->json([
            'on' => true,
            'id' => $bookmark->id,
            'folder' => $bookmark->folder,
            'update' => route('desk.bookmarks.update', $bookmark),
        ]);
    }
}
