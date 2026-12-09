<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\NotesController;
use App\Models\Note;
use App\Notifications\Notice;
use Illuminate\Http\Request;

/**
 * The review of readers' public notes on the sources' text (step 14.582, backlog item 118): a note written without
 * `notes.publish` waits here until it is published or rejected; a published one can be taken off. Its writer is told.
 */
class NoteReviewController extends Controller
{
    public function index(Request $request)
    {
        $status = in_array($request->query('status'), ['published', 'rejected'], true) ? $request->query('status') : 'pending';
        $notes = Note::where('public_status', $status)->with(['user:id,name,email', 'reviewer:id,name'])
            ->orderBy($status === 'pending' ? 'updated_at' : 'reviewed_at', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(30)->withQueryString();
        NotesController::loadLinks($notes->getCollection());
        $counts = Note::whereNotNull('public_status')->selectRaw('public_status, count(*) n')->groupBy('public_status')->pluck('n', 'public_status');

        return view('admin.notes.index', ['notes' => $notes, 'status' => $status, 'counts' => $counts]);
    }

    public function review(Request $request, Note $note)
    {
        $data = $request->validate(['decision' => ['required', 'in:publish,reject'], 'review_note' => ['nullable', 'string', 'max:500']]);
        abort_unless($note->public_status, 404);
        $publish = $data['decision'] === 'publish';
        $note->update([
            'public_status' => $publish ? 'published' : 'rejected', 'published_at' => $publish ? ($note->published_at ?? now()) : null,
            'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null,
        ]);
        if ($note->user && $note->user_id !== $request->user()->id) {
            $lines = [$note->heading()];
            if ($data['review_note'] ?? null) {
                $lines[] = 'یادداشت داور: ' . $data['review_note'];
            }
            $note->user->notify(new Notice('notes.reviewed', $publish ? 'یادداشت عمومی شما منتشر شد' : 'یادداشت عمومی شما منتشر نشد',
                $lines, route('desk', ['tab' => 'notes']), 'دیدن در میز کار'));
        }

        return back()->with('success', $publish ? 'یادداشت منتشر شد.' : 'یادداشت از نمایش عمومی برداشته شد.');
    }
}
