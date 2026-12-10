<?php

namespace App\Http\Controllers;

use App\Models\Bookmark;
use App\Models\Note;
use App\Models\NoteLink;
use App\Models\RecentView;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The notes of the user's «میز کار» (step 14.561): written on the desk or in the quick note of any page, which
 * links the note to the page's record. Private to the user; every answer here is JSON for the pages' scripts,
 * but the export.
 */
class NotesController extends Controller
{
    /** The user's notes on one record, for the quick note of its page: the latest ten and their number. */
    public function forRecord(Request $request): JsonResponse
    {
        [$record, $page] = $this->record($request);
        $query = Note::where('user_id', $request->user()->id)->whereHas('links', fn ($q) => $q
            ->where('linkable_type', $record::class)->where('linkable_id', $record->getKey())->where('page', $page));
        $notes = (clone $query)->latest('updated_at')->limit(10)->get();
        self::loadLinks($notes);

        return response()->json(['count' => $query->count(), 'notes' => $notes->map->toDesk()->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);
        $note = Note::create(['user_id' => $request->user()->id, 'title' => $data['title'], 'body' => $data['body']]);
        if ($request->filled('link.type')) {
            [$record, $page] = $this->record(new Request($request->input('link')));
            $note->linkTo($record, $page, $this->anchor($request, $record));
        }
        $note->syncTextLinks();
        if ($request->boolean('public') && $note->anchored()) {
            $note->makePublic($request->user(), $this->creditName($request));
        }

        return $this->json($note);
    }

    public function update(Request $request, Note $note): JsonResponse
    {
        $this->own($request, $note);
        $data = $this->validated($request, false);
        $note->fill(array_filter($data, fn ($v, $k) => $request->has($k), ARRAY_FILTER_USE_BOTH));
        if ($request->has('pinned')) {
            $note->pinned = $request->boolean('pinned');
        }
        if ($request->has('tags')) {
            $note->tags = \App\Support\Tags::clean($request->input('tags'));
        }
        $textChanged = $note->isDirty('body');
        $edited = $note->isDirty(['body', 'title']);
        $note->save();
        if ($textChanged) {
            $note->syncTextLinks();
        }
        // a public note edited goes to review again, unless its writer may publish (step 14.582)
        if ($edited && $note->public_status) {
            $note->makePublic($request->user(), $note->credit_name ?? $note->held_credit_name);
        }

        return $this->json($note);
    }

    public function destroy(Request $request, Note $note): JsonResponse
    {
        $this->own($request, $note);
        $note->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Makes a note on a piece of a source's text public, under the name given, or private again (step 14.582,
     * backlog item 118). A note on no piece of text cannot be public.
     */
    public function publicity(Request $request, Note $note): JsonResponse
    {
        $this->own($request, $note);
        $request->validate(['public' => ['required', 'boolean'], 'credit_name' => ['nullable', 'string', 'max:150']]);
        if (! $request->boolean('public')) {
            $note->makePrivate();
        } elseif (! $note->anchored()) {
            return response()->json(['message' => __('تنها یادداشتی که روی تکه‌ای از متن منبع است عمومی می‌شود.')], 422);
        } else {
            $note->makePublic($request->user(), $this->creditName($request));
        }

        return $this->json($note->fresh());
    }

    private function creditName(Request $request): ?string
    {
        return mb_substr(trim((string) $request->input('credit_name')), 0, 150) ?: null;
    }

    /** Links the note to one more record, chosen from the picker. */
    public function link(Request $request, Note $note): JsonResponse
    {
        $this->own($request, $note);
        [$record, $page] = $this->record($request);
        $note->linkTo($record, $page);

        return $this->json($note);
    }

    /**
     * A new place for the piece of text a note is on, chosen by its writer when the old one is no longer found
     * (step 14.589). A public note goes to review again, as after an edit.
     */
    public function reanchor(Request $request, Note $note, NoteLink $link): JsonResponse
    {
        $this->own($request, $note);
        abort_unless($link->note_id === $note->id && $link->quote !== null, 404);
        $anchor = $this->anchor($request, $link->linkable ?? abort(404));
        abort_unless($anchor, 422);
        $link->update($anchor + ['lost' => false]);
        if ($note->public_status) {
            $note->makePublic($request->user(), $note->credit_name ?? $note->held_credit_name);
        }

        return $this->json($note);
    }

    /** Takes a link off; a link of the text comes back as long as its address is in the text. */
    public function unlink(Request $request, Note $note, NoteLink $link): JsonResponse
    {
        $this->own($request, $note);
        abort_unless($link->note_id === $note->id, 404);
        $link->delete();
        if ($note->public_status && ! $note->anchored()) {
            $note->makePrivate();
        }

        return $this->json($note);
    }

    /**
     * What the note's picker offers: the reader's recent views and bookmarks, from their kept titles, with no
     * record loaded. `q` narrows them by title.
     */
    public function picker(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $q = trim((string) $request->query('q'));
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $row = fn (string $type, int $id, int $page, string $title, string $from) => [
            'key' => "$type:$id:$page", 'type' => Bookmark::typeOf(new $type, $page), 'id' => $id, 'page' => $page ?: null,
            'title' => $title, 'label' => Bookmark::TYPES[Bookmark::typeOf(new $type, $page) ?? 'manuscript'][1], 'from' => $from,
        ];
        $recent = RecentView::where('user_id', $userId)->where('title', '!=', '')->when($q !== '', fn ($w) => $w->where('title', 'like', $like))
            ->latest('viewed_at')->limit(15)->get()
            ->map(fn ($v) => $row($v->viewable_type, $v->viewable_id, $v->page, $v->title, __('اخیر')));
        $marked = Bookmark::where('user_id', $userId)->where('title', '!=', '')->when($q !== '', fn ($w) => $w->where('title', 'like', $like))
            ->latest('id')->limit(15)->get()
            ->map(fn ($b) => $row($b->bookmarkable_type, $b->bookmarkable_id, $b->page, $b->title, __('نشان')));

        return response()->json($recent->concat($marked)->unique('key')->values());
    }

    /** All the user's notes as one text file, the newest first, each with the addresses of its records. */
    public function export(Request $request): StreamedResponse
    {
        $notes = Note::where('user_id', $request->user()->id)->latest('updated_at')->limit(5000)->get();
        self::loadLinks($notes);

        return response()->streamDownload(function () use ($notes) {
            foreach ($notes as $note) {
                echo '## ', $note->heading(), "\n", \App\Support\Jalali::format($note->updated_at, 'long'), "\n\n", $note->body, "\n";
                foreach ($note->links as $link) {
                    echo "\n- ", $link->title, isset($link->row['url']) ? ' — ' . $link->row['url'] : '';
                }
                echo "\n\n---\n\n";
            }
        }, 'fahares-notes.txt', ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** Loads the notes' links and their records, one query per kind, and keeps each link's title fresh; and their projects. */
    public static function loadLinks(Collection $notes): void
    {
        $notes->load(['links.linkable' => fn (MorphTo $morph) => $morph->morphWith(Bookmark::eagerLoads())]);
        $projects = \App\Models\Project::forItems(Note::class, $notes->pluck('id'));
        foreach ($notes as $note) {
            $note->projectList = $projects[$note->id] ?? [];
        }
        foreach ($notes->pluck('links')->flatten() as $link) {
            $link->row = Bookmark::describe($link->linkable, $link->page);
            $title = mb_substr($link->row['title'] ?? '', 0, 255);
            if ($link->row && $title !== $link->title) {
                NoteLink::whereKey($link->id)->update(['title' => $title]);
                $link->title = $title;
            }
        }
    }

    /**
     * A piece of a source's text the note is on (step 14.570): its quote and a little of the text around it, for a
     * source page or entry only.
     *
     * @return array{quote: string, prefix: ?string, suffix: ?string}|null
     */
    public function anchor(Request $request, Model $record): ?array
    {
        if (! $request->filled('anchor.quote')) {
            return null;
        }
        abort_unless($record instanceof \App\Models\SourceVolume || $record instanceof \App\Models\SourceItem, 422);
        $data = $request->validate([
            'anchor.quote' => 'required|string|max:' . \App\Support\TextAnchor::QUOTE_MAX,
            'anchor.prefix' => 'nullable|string|max:64',
            'anchor.suffix' => 'nullable|string|max:64',
        ])['anchor'];
        abort_if(\App\Support\TextAnchor::fold($data['quote']) === '', 422);

        return ['quote' => trim($data['quote']), 'prefix' => $data['prefix'] ?? null, 'suffix' => $data['suffix'] ?? null];
    }

    /** @return array{0: Model, 1: int} */
    public function record(Request $request): array
    {
        $data = $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(Bookmark::TYPES)),
            'id' => 'required|integer|min:1',
            'page' => 'nullable|integer|min:1|max:100000',
        ]);
        $page = $data['type'] === 'source-page' ? (int) ($data['page'] ?? 0) : 0;
        abort_if($data['type'] === 'source-page' && ! $page, 422);

        return [Bookmark::classFor($data['type'])::findOrFail($data['id']), $page];
    }

    private function validated(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'title' => 'nullable|string|max:200',
            'body' => ($creating ? 'required' : 'sometimes|required') . '|string|max:' . Note::MAX_BODY,
            'pinned' => 'sometimes|boolean',
        ]);
        $data['title'] = trim((string) ($data['title'] ?? '')) ?: null;
        if (isset($data['body'])) {
            $data['body'] = trim(str_replace("\r\n", "\n", $data['body']));
            abort_if($data['body'] === '', 422);
        }
        unset($data['pinned']);

        return $data;
    }

    private function own(Request $request, Note $note): void
    {
        abort_unless($note->user_id === $request->user()->id, 404);
    }

    private function json(Note $note): JsonResponse
    {
        $note->refresh();
        self::loadLinks(new \Illuminate\Database\Eloquent\Collection([$note]));

        return response()->json($note->toDesk());
    }
}
