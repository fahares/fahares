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
            'rows' => $this->rows($project),
            'statuses' => Bookmark::STATUSES,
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
        ], ['title.unique' => 'پروژه‌ای با این عنوان دارید.']);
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
        $citations = collect($this->records($project))->map(fn ($r) => DeskCitation::for($r[0], $r[1]))->filter()->values();
        $name = 'fahares-project-' . $project->id;

        return match ($format) {
            'bib' => $this->download($citations->map->bibtex()->implode("\n"), $name . '.bib', 'application/x-bibtex'),
            'ris' => $this->download($citations->map->ris()->implode(''), $name . '.ris', 'application/x-research-info-systems'),
            default => $this->download($project->title . "\n\n" . $citations->map->text()->implode("\n") . "\n", $name . '.txt', 'text/plain'),
        };
    }

    /**
     * The project's items for its page, each a bookmark with its record or a note with its links, in order.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Project $project): array
    {
        $items = $project->items()->get();
        $items->load(['itemable' => fn (MorphTo $morph) => $morph->morphWith([
            Bookmark::class => ['bookmarkable' => fn (MorphTo $m) => $m->morphWith(Bookmark::eagerLoads())],
        ])]);
        $notes = new Collection($items->pluck('itemable')->filter(fn ($i) => $i instanceof Note)->values()->all());
        NotesController::loadLinks($notes);

        return $items->filter(fn ($i) => $i->itemable)->map(function (ProjectItem $item) {
            $thing = $item->itemable;
            if ($thing instanceof Note) {
                return ['pid' => $item->id, 'kind' => 'note', 'id' => $thing->id, 'note' => $thing->toDesk()];
            }
            $row = Bookmark::describe($thing->bookmarkable, $thing->page);

            return ['pid' => $item->id, 'kind' => 'bookmark', 'id' => $thing->id, 'type' => Bookmark::TYPES[$thing->type()][1],
                'title' => $row['title'] ?? ($thing->title ?: 'رکورد'), 'sub' => $row['sub'] ?? null, 'url' => $row['url'] ?? null,
                'status' => $thing->status];
        })->values()->all();
    }

    /** @return list<array{0: Model, 1: int}> the records of the project's bookmarks and notes' links, in its order */
    private function records(Project $project): array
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
                $item->itemable instanceof Note => $item->itemable->links->map(fn ($l) => [$l->linkable, $l->page])->all(),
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

    /** The user's bookmark or note named by `type` (bookmark, note) and `id`. */
    private function item(Request $request): Model
    {
        $data = $request->validate(['type' => 'required|in:bookmark,note', 'id' => 'required|integer']);
        $class = $data['type'] === 'note' ? Note::class : Bookmark::class;

        return $class::where('user_id', $request->user()->id)->findOrFail($data['id']);
    }

    private function own(Request $request, Project $project): void
    {
        abort_unless($project->user_id === $request->user()->id, 404);
    }

    private function download(string $body, string $name, string $type)
    {
        return response($body, 200, [
            'Content-Type' => $type . '; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }
}
