<?php

namespace App\Http\Controllers;

use App\Models\Bookmark;
use App\Models\Note;
use App\Models\Project;
use App\Models\ProjectItem;
use App\Support\DeskCitation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The projects of the user's «میز کار» (step 14.564): made, renamed and deleted, their bookmarks and notes added,
 * taken off and put in order without reloading, and their records' bibliography as text, BibTeX or RIS. Private to the
 * user: another's project answers 404.
 */
class ProjectsController extends Controller
{
    /** A project's page: its items in the user's order. */
    public function show(Request $request, Project $project)
    {
        $this->own($request, $project);

        return view('my.project', [
            'project' => $project,
            'rows' => self::rows($project),
            'statuses' => array_map(fn ($label) => __($label), Bookmark::STATUSES),
            'sharing' => self::sharing($project),
        ]);
    }

    /** The user's projects, and whether a bookmark or note is in each, for the pickers of the record and desk pages. */
    public function choices(Request $request): JsonResponse
    {
        $in = [];
        if ($request->filled('type')) {
            $item = $this->item($request);
            $in = ProjectItem::where('itemable_type', $item::class)->where('itemable_id', $item->getKey())->pluck('project_id')->flip()->all();
        }

        return response()->json(Project::where('user_id', $request->user()->id)->orderBy('title')->get(['id', 'title'])
            ->map(fn ($p) => ['id' => $p->id, 'title' => $p->title, 'in' => isset($in[$p->id])]));
    }

    /** Makes a project, or finds the user's project of that title, and puts the item given in it. */
    public function store(Request $request)
    {
        $data = $request->validate(['title' => 'required|string|max:120', 'description' => 'nullable|string|max:5000']);
        $title = trim(preg_replace('/\s+/u', ' ', $data['title']));
        abort_if($title === '', 422);
        $project = Project::firstOrCreate(['user_id' => $request->user()->id, 'title' => $title],
            ['description' => trim((string) ($data['description'] ?? '')) ?: null]);
        if ($request->filled('type')) {
            $project->add($this->item($request));
        }

        return $request->wantsJson()
            ? response()->json(['id' => $project->id, 'title' => $project->title, 'url' => route('desk.projects.show', $project)])
            : redirect()->route('desk.projects.show', $project);
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        $this->own($request, $project);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:120',
                Rule::unique('projects', 'title')->where('user_id', $project->user_id)->ignore($project->id)],
            'description' => 'sometimes|nullable|string|max:5000',
        ], ['title.unique' => __('پروژه‌ای با این عنوان دارید.')]);
        if (array_key_exists('title', $data)) {
            $project->title = trim(preg_replace('/\s+/u', ' ', $data['title']));
        }
        if (array_key_exists('description', $data)) {
            $project->description = trim((string) $data['description']) ?: null;
        }
        $project->save();

        return response()->json(['id' => $project->id, 'title' => $project->title, 'description' => $project->description]);
    }

    /** Deletes the project; its bookmarks and notes stay on the desk. */
    public function destroy(Request $request, Project $project)
    {
        $this->own($request, $project);
        $project->delete();

        return redirect()->route('desk', ['tab' => 'projects']);
    }

    public function addItem(Request $request, Project $project): JsonResponse
    {
        $this->own($request, $project);
        $project->add($this->item($request));

        return response()->json(['id' => $project->id, 'title' => $project->title, 'in' => true]);
    }

    public function removeItem(Request $request, Project $project): JsonResponse
    {
        $this->own($request, $project);
        $item = $this->item($request);
        ProjectItem::where('project_id', $project->id)->where('itemable_type', $item::class)->where('itemable_id', $item->getKey())->delete();

        return response()->json(['id' => $project->id, 'title' => $project->title, 'in' => false]);
    }

    /** Puts the project's items in the order given, by their `project_items` ids. */
    public function order(Request $request, Project $project): JsonResponse
    {
        $this->own($request, $project);
        $ids = $request->validate(['items' => 'required|array|max:2000', 'items.*' => 'integer'])['items'];
        $mine = ProjectItem::where('project_id', $project->id)->pluck('id')->flip();
        foreach (array_values(array_filter($ids, fn ($id) => isset($mine[$id]))) as $i => $id) {
            ProjectItem::whereKey($id)->update(['position' => $i + 1]);
        }
        $project->touch();

        return response()->json(['ordered' => true]);
    }

    /** The records of the project, from its bookmarks and its notes' links, once each, as text, BibTeX or RIS. */
    public function bibliography(Request $request, Project $project, string $format)
    {
        $this->own($request, $project);

        return self::bibliographyFile($project, $format);
    }

    /** The bibliography file of a project, its own or shared (step 14.575): notes' links only where its notes are shown. */
    public static function bibliographyFile(Project $project, string $format, bool $shared = false)
    {
        $citations = collect(self::records($project, $shared && ! $project->share_notes))->map(fn ($r) => DeskCitation::for($r[0], $r[1]))->filter()->values();
        $name = 'fahares-project-' . $project->id;

        return match ($format) {
            'bib' => self::download($citations->map->bibtex()->implode("\n"), $name . '.bib', 'application/x-bibtex'),
            'ris' => self::download($citations->map->ris()->implode(''), $name . '.ris', 'application/x-research-info-systems'),
            'json' => self::download(json_encode($citations->map->csl()->values(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n", $name . '.json', 'application/vnd.citationstyles.csl+json'),
            default => self::download($project->title . "\n\n" . $citations->map->text()->implode("\n") . "\n", $name . '.txt', 'text/plain'),
        };
    }

    /**
     * The project's items for its page, each a bookmark with its record or a note with its links, in order.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(Project $project, bool $shared = false): array
    {
        $items = $project->items()->get();
        $items->load(['itemable' => fn (MorphTo $morph) => $morph->morphWith([
            Bookmark::class => ['bookmarkable' => fn (MorphTo $m) => $m->morphWith(Bookmark::eagerLoads())],
        ])]);
        $notes = new Collection($items->pluck('itemable')->filter(fn ($i) => $i instanceof Note)->values()->all());
        NotesController::loadLinks($notes);

        // a shared project shows its notes only when its owner lets it, and without their other projects
        $keep = fn ($i) => $i->itemable && ! ($shared && $i->itemable instanceof Note && ! $project->share_notes);

        return $items->filter($keep)->map(function (ProjectItem $item) use ($shared) {
            $thing = $item->itemable;
            // a saved search: its results are the site's, so a shared project shows it too (step 14.596)
            if ($thing instanceof \App\Models\SavedSearch) {
                return ['pid' => $item->id, 'kind' => 'search', 'id' => $thing->id, 'type' => __('جست‌وجو در :type', ['type' => __($thing->typeLabel())]),
                    'title' => $thing->title, 'sub' => null, 'url' => $thing->url(), 'status' => null];
            }
            if ($thing instanceof Note) {
                $note = $thing->toDesk();
                if ($shared) {
                    $note = array_intersect_key($note, array_flip(['id', 'title', 'html', 'heading', 'links']));
                    $note['links'] = array_map(fn ($l) => array_intersect_key($l, array_flip(['id', 'title', 'url', 'type', 'quote'])), $note['links']);
                }

                return ['pid' => $item->id, 'kind' => 'note', 'id' => $thing->id, 'note' => $note];
            }
            $row = Bookmark::describe($thing->bookmarkable, $thing->page);

            return ['pid' => $item->id, 'kind' => 'bookmark', 'id' => $thing->id, 'type' => __(Bookmark::TYPES[$thing->type()][1]),
                'title' => $row['title'] ?? ($thing->title ?: __('رکورد')), 'sub' => $row['sub'] ?? null, 'url' => $row['url'] ?? null,
                'status' => $shared ? null : $thing->status];
        })->values()->all();
    }

    /** @return list<array{0: Model, 1: int}> the records of the project's bookmarks and notes' links, in its order */
    private static function records(Project $project, bool $bookmarksOnly = false): array
    {
        $items = $project->items()->get();
        $items->load(['itemable' => fn (MorphTo $morph) => $morph->morphWith([
            Bookmark::class => ['bookmarkable' => fn (MorphTo $m) => $m->morphWith(Bookmark::eagerLoads())],
            Note::class => ['links.linkable' => fn (MorphTo $m) => $m->morphWith(Bookmark::eagerLoads())],
        ])]);
        $records = [];
        foreach ($items as $item) {
            $pairs = match (true) {
                $item->itemable instanceof Bookmark => [[$item->itemable->bookmarkable, $item->itemable->page]],
                $item->itemable instanceof Note && ! $bookmarksOnly => $item->itemable->links->map(fn ($l) => [$l->linkable, $l->page])->all(),
                default => [],
            };
            foreach ($pairs as [$record, $page]) {
                if ($record) {
                    $records[$record::class . ':' . $record->getKey() . ':' . $page] ??= [$record, $page];
                }
            }
        }

        return array_values($records);
    }

    /**
     * Shares the project or stops sharing it (step 14.575): `link` makes or drops its read-only link, `public` publishes
     * it at /lists under `public_name`, and `notes` lets its notes be shown. A new link is a new token, so an old
     * link stops working.
     */
    public function share(Request $request, Project $project): JsonResponse
    {
        $this->own($request, $project);
        $data = $request->validate(['link' => 'sometimes|boolean', 'public' => 'sometimes|boolean', 'notes' => 'sometimes|boolean',
            'public_name' => 'nullable|string|max:150']);
        // A public list is shown at once, with no review: only an account whose email is confirmed may make one (step 14.861)
        if (($data['public'] ?? false) && ! $request->user()->hasVerifiedEmail()) {
            return response()->json(['message' => __('برای انتشار فهرست، نخست ایمیل خود را تأیید کنید.')], 403);
        }
        if (array_key_exists('link', $data)) {
            $project->share_token = $data['link'] ? ($project->share_token ?? \Illuminate\Support\Str::random(32)) : null;
        }
        if (array_key_exists('public_name', $data)) {
            $project->public_name = trim((string) $data['public_name']) ?: null;
        }
        if (array_key_exists('public', $data)) {
            $project->published_at = $data['public'] ? ($project->published_at ?? now()) : null;
            $project->public_name ??= $request->user()->name;
        }
        if (array_key_exists('notes', $data)) {
            $project->share_notes = (bool) $data['notes'];
        }
        $project->save();

        return response()->json(self::sharing($project));
    }

    /** @return array<string, mixed> the project's sharing, for its page */
    public static function sharing(Project $project): array
    {
        return ['link' => $project->shareUrl(), 'public' => $project->publicUrl(), 'public_name' => $project->public_name,
            'notes' => $project->share_notes];
    }

    /** The user's bookmark, note or saved search (step 14.596) named by `type` (bookmark, note, search) and `id`. */
    private function item(Request $request): Model
    {
        $data = $request->validate(['type' => 'required|in:bookmark,note,search', 'id' => 'required|integer']);
        $class = ['note' => Note::class, 'search' => \App\Models\SavedSearch::class][$data['type']] ?? Bookmark::class;

        return $class::where('user_id', $request->user()->id)->findOrFail($data['id']);
    }

    private function own(Request $request, Project $project): void
    {
        abort_unless($project->user_id === $request->user()->id, 404);
    }

    private static function download(string $body, string $name, string $type)
    {
        return response($body, 200, [
            'Content-Type' => $type . '; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }
}
