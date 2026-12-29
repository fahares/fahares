<?php

namespace App\Http\Controllers;

use App\Models\Bookmark;
use App\Models\FieldSuggestion;
use App\Models\Follow;
use App\Models\MessageThread;
use App\Models\Note;
use App\Models\NoteLink;
use App\Models\Project;
use App\Models\ReadingItem;
use App\Models\RecentView;
use App\Models\SavedSearch;
use App\Models\SourceVolume;
use App\Support\DeskUsage;
use App\Support\TextSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The user's «میز کار» (step 14.551, backlog item 101): four tabs, their notes (step 14.561, `NotesController`), the
 * records and source pages they bookmarked, with a status, their projects (step 14.564, `ProjectsController`) and the
 * records they opened lately; above them a summary of
 * their suggestions, letters and notifications. The record pages' button (`x-bookmark`) adds and removes a bookmark
 * here without reloading the page.
 */
class DeskController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $tab = $request->query('tab');
        if (! in_array($tab, ['notes', 'bookmarks', 'projects', 'reading', 'follows', 'recent'], true)) {
            $tab = $request->hasAny(['type', 'project', 'status', 'sort']) ? 'bookmarks' : 'notes';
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
            'projectTotal' => Project::where('user_id', $user->id)->count(),
            'readingTotal' => ReadingItem::where('user_id', $user->id)->whereNull('read_at')->count(),
            'followTotal' => SavedSearch::where('user_id', $user->id)->count() + Follow::where('user_id', $user->id)->count(),
            'filters' => ['type' => $request->query('type'), 'project' => $request->query('project'), 'status' => $request->query('status'),
                'q' => $request->query('q'), 'sort' => $request->query('sort') === 'title' ? 'title' : 'new', 'tag' => $request->query('tag')],
            'tagList' => \App\Support\Tags::forUser($user->id),
            'summary' => [
                'pending' => FieldSuggestion::where('user_id', $user->id)->where('status', 'pending')->count(),
                'messages' => MessageThread::where('user_id', $user->id)->unreadByUser()->count(),
                'notifications' => $user->unreadNotifications()->count(),
            ],
        ];

        $shown = match ($tab) {
            'notes' => $this->notesTab($request),
            'bookmarks' => $this->bookmarksTab($request),
            'projects' => $this->projectsTab($request),
            'reading' => $this->readingTab($request),
            'follows' => $this->followsTab($request),
            'recent' => $this->recentTab($request),
        };
        // for the desk's use stats: which tab it was, and whether it had nothing to show (step 14.876)
        $lists = ['notes' => ['notes'], 'bookmarks' => ['bookmarks'], 'projects' => ['projectList'], 'reading' => ['unread', 'read'],
            'follows' => ['searches', 'follows'], 'recent' => ['views']][$tab];
        $request->attributes->set('desk.tab', $tab);
        $request->attributes->set(DeskUsage::EMPTY, collect($lists)->every(fn ($list) => $shown[$list]->isEmpty()));

        return view('my.desk', $view + $shown);
    }

    /** What the page did without asking the server: a drawer or a menu opened, a note left unsaved (step 14.876). */
    public function event(Request $request)
    {
        $data = $request->validate(['event' => ['required', 'string', \Illuminate\Validation\Rule::in(DeskUsage::CLIENT_EVENTS)]]);
        if (\App\Support\Visitors::isPerson($request)) {
            DeskUsage::count($request->user(), [$data['event']]);
        }

        return response()->noContent();
    }

    private function notesTab(Request $request): array
    {
        $query = Note::where('user_id', $request->user()->id);
        if (($q = trim((string) $request->query('q'))) !== '') {
            $query->where(fn ($w) => TextSearch::where($w, ['title', 'body'], $q)
                ->orWhereHas('links', fn ($l) => TextSearch::where($l, 'title', $q)));
        }
        if (($tag = trim((string) $request->query('tag'))) !== '') {
            $query->whereJsonContains('tags', $tag);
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

        return [
            'bookmarks' => $bookmarks,
            'projects' => Project::where('user_id', $user->id)->orderBy('title')->get(['id', 'title']),
            'inProjects' => Project::forItems(Bookmark::class, $bookmarks->pluck('id')),
            'noteCounts' => $noteCounts,
            'statuses' => Bookmark::STATUSES,
        ];
    }

    private function projectsTab(Request $request): array
    {
        $projects = Project::where('user_id', $request->user()->id)->withCount('items')->latest('updated_at')->get();

        return ['projectList' => $projects];
    }

    /** The reading queue: the unread items in order, then the last read ones (step 14.570). */
    private function readingTab(Request $request): array
    {
        $user = $request->user();
        $unread = ReadingItem::where('user_id', $user->id)->whereNull('read_at')->orderBy('position')->orderBy('id')->get();
        $read = ReadingItem::where('user_id', $user->id)->whereNotNull('read_at')->latest('read_at')->limit(50)->get();
        $all = $unread->concat($read);
        $all->load(['readable' => fn (MorphTo $morph) => $morph->morphWith(Bookmark::eagerLoads())]);
        foreach ($all as $item) {
            $item->row = Bookmark::describe($item->readable, $item->page);
        }

        return ['unread' => $unread->filter(fn ($i) => $i->row)->values(), 'read' => $read->filter(fn ($i) => $i->row)->values(),
            'readTotal' => ReadingItem::where('user_id', $user->id)->whereNotNull('read_at')->count()];
    }

    /**
     * The saved searches, each with the first of its new results, and the followed records with their news
     * (step 14.569). The new results of all searches are loaded with one query per kind of record.
     */
    private function followsTab(Request $request): array
    {
        $user = $request->user();
        $searches = SavedSearch::where('user_id', $user->id)->latest('id')->get();
        $wanted = [];
        foreach ($searches as $search) {
            $search->shownIds = array_slice($search->new_ids ?? [], 0, 10);
            $wanted[$search->model()] = array_merge($wanted[$search->model()] ?? [], $search->shownIds);
        }
        $records = [];
        $loads = Bookmark::eagerLoads();
        foreach ($wanted as $class => $ids) {
            $records[$class] = $ids ? $class::with($loads[$class] ?? [])->whereIn('id', array_unique($ids))->get()->keyBy('id') : collect();
        }
        foreach ($searches as $search) {
            $search->newRows = collect($search->shownIds)->map(fn ($id) => Bookmark::describe($records[$search->model()][$id] ?? null))->filter()->values();
        }

        $follows = Follow::where('user_id', $user->id)->latest('id')->get();
        $follows->load(['followable' => fn (MorphTo $morph) => $morph->morphWith(Bookmark::eagerLoads())]);
        foreach ($follows as $follow) {
            $follow->row = Bookmark::describe($follow->followable);
        }

        return ['searches' => $searches, 'follows' => $follows->filter(fn ($f) => $f->row)->sortByDesc(fn ($f) => (bool) $f->news)->values()];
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
        $projects = Project::forItems(Bookmark::class, $bookmarks->pluck('id'));

        return response()->streamDownload(function () use ($bookmarks, $projects) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['نوع', 'عنوان', 'شناسایی', 'نشانی', 'وضعیت', 'پروژه‌ها', 'تاریخ نشان']);
            foreach ($bookmarks as $b) {
                fputcsv($out, [Bookmark::TYPES[$b->type()][1], $b->row['title'] ?? $b->title, $b->row['sub'] ?? '', $b->row['url'] ?? '',
                    Bookmark::STATUSES[$b->status] ?? '', implode('، ', array_column($projects[$b->id] ?? [], 'title')),
                    \App\Support\Jalali::format($b->created_at, 'long')]);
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

    /** The user's bookmarked pages of one volume, page => bookmark id, for the page viewer's button (step 14.849). */
    public function volumePages(Request $request, SourceVolume $volume): JsonResponse
    {
        return response()->json(['pages' => (object) Bookmark::where('user_id', $request->user()->id)->where('bookmarkable_type', SourceVolume::class)
            ->where('bookmarkable_id', $volume->id)->where('page', '>', 0)->pluck('id', 'page')->all()]);
    }

    public function update(Request $request, Bookmark $bookmark): JsonResponse
    {
        abort_unless($bookmark->user_id === $request->user()->id, 404);
        $data = $request->validate([
            'status' => 'nullable|string|in:' . implode(',', array_keys(Bookmark::STATUSES)),
            'tags' => 'nullable', // a typed list or an array (step 14.596)
        ]);
        $bookmark->update(array_merge(
            $request->has('status') || ! $request->has('tags') ? ['status' => $data['status'] ?? null] : [],
            $request->has('tags') ? ['tags' => \App\Support\Tags::clean($request->input('tags'))] : [],
        ));

        return $this->json($bookmark);
    }

    public function destroy(Request $request, Bookmark $bookmark): JsonResponse
    {
        abort_unless($bookmark->user_id === $request->user()->id, 404);
        $bookmark->delete();

        return response()->json(['on' => false]);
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
        if (($project = (string) $request->query('project')) !== '') {
            $inSome = fn ($q) => $q->select('itemable_id')->from('project_items')->where('itemable_type', Bookmark::class)
                ->when($project !== '-', fn ($w) => $w->where('project_id', (int) $project));
            $project === '-' ? $query->whereNotIn('id', $inSome) : $query->whereIn('id', $inSome);
        }
        if (isset(Bookmark::STATUSES[$status = (string) $request->query('status')])) {
            $query->where('status', $status);
        } elseif ($status === '-') {
            $query->whereNull('status');
        }
        if (($q = trim((string) $request->query('q'))) !== '') {
            TextSearch::where($query, 'title', $q);
        }
        if (($tag = trim((string) $request->query('tag'))) !== '') {
            $query->whereJsonContains('tags', $tag);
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

    private function json(Bookmark $bookmark): JsonResponse
    {
        return response()->json([
            'on' => true,
            'id' => $bookmark->id,
            'status' => $bookmark->status,
            'tags' => $bookmark->tags ?? [],
            'update' => route('desk.bookmarks.update', $bookmark),
        ]);
    }
}
