<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Http\Request;

/**
 * Desk projects as others see them (step 14.575): the public lists at /lists, each under the name its owner chose,
 * and a project opened by its read-only link at /shared/{token}. Read only; the bookmarks' statuses are never shown,
 * the notes only where the owner lets them.
 */
class ListsController extends Controller
{
    public function index()
    {
        $lists = Project::whereNotNull('published_at')
            ->withCount(['items', 'items as bookmarks_count' => fn ($q) => $q->where('itemable_type', '!=', \App\Models\Note::class)])
            ->latest('published_at')->paginate(30);

        return view('lists.index', ['lists' => $lists]);
    }

    public function show(Project $project)
    {
        abort_unless($project->isPublic(), 404);

        return $this->page($project, false);
    }

    public function shared(string $token)
    {
        return $this->page($this->byToken($token), true);
    }

    public function bibliography(Project $project, string $format)
    {
        abort_unless($project->isPublic(), 404);

        return ProjectsController::bibliographyFile($project, $format, true);
    }

    public function sharedBibliography(string $token, string $format)
    {
        return ProjectsController::bibliographyFile($this->byToken($token), $format, true);
    }

    private function byToken(string $token): Project
    {
        abort_if(strlen($token) < 20, 404);

        return Project::where('share_token', $token)->firstOrFail();
    }

    private function page(Project $project, bool $byLink)
    {
        return view('lists.show', [
            'project' => $project,
            'rows' => ProjectsController::rows($project, true),
            'byLink' => $byLink,
            'mine' => auth()->id() === $project->user_id,
            'bibliography' => fn ($format) => $byLink ? route('shared.bibliography', [$project->share_token, $format]) : route('lists.bibliography', [$project, $format]),
        ]);
    }
}
