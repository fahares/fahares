<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\SuggestionController as AdminSuggestionController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\NotesController;
use App\Models\FieldSuggestion;
use App\Models\Note;
use App\Suggestions\NoteTypes;
use App\Suggestions\SuggestionRegistry;
use App\Notifications\Notice;
use Illuminate\Http\Request;

/**
 * The review of readers' public notes on the sources' text (step 14.582, backlog item 118): a note written without
 * `notes.publish` waits here until it is published or rejected; a published one can be taken off. Its writer is told.
 * One with `suggestions.review` may make a note a suggestion on a record, in its writer's name (step 14.589).
 */
class NoteReviewController extends Controller
{
    public function index(Request $request)
    {
        $status = in_array($request->query('status'), ['published', 'rejected'], true) ? $request->query('status') : 'pending';
        // published notes the language model could not settle (step 14.760)
        $unsure = $status === 'published' && $request->query('triage') === 'unsure';
        $notes = Note::where('public_status', $status)->with(['user:id,name,email', 'reviewer:id,name'])
            ->when($unsure, fn ($q) => $q->whereIn('triage', ['unsure', 'failed']))
            ->orderBy($status === 'pending' ? 'updated_at' : 'reviewed_at', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(30)->withQueryString();
        NotesController::loadLinks($notes->getCollection());
        $made = FieldSuggestion::whereIn('payload->from_note', $notes->pluck('id'))->get(['id', 'kind', 'field_name', 'status', 'payload'])
            ->groupBy(fn ($s) => $s->payload['from_note'] ?? 0);
        $counts = Note::whereNotNull('public_status')->selectRaw('public_status, count(*) n')->groupBy('public_status')->pluck('n', 'public_status');

        $unsureCount = Note::where('public_status', 'published')->whereIn('triage', ['unsure', 'failed'])->count();

        return view('admin.notes.index', ['notes' => $notes, 'status' => $status, 'counts' => $counts, 'made' => $made,
            'unsure' => $unsure, 'unsureCount' => $unsureCount]);
    }

    /**
     * Makes the note a research note («مشاهده و نکتۀ پژوهشی») suggested on a manuscript, work, person or source, by
     * its writer and under the name it is public under; the source's page is its evidence. The suggestion keeps the
     * note's id in `payload.from_note`, and is reviewed as any other.
     */
    public function suggest(Request $request, Note $note)
    {
        abort_unless($request->user()->can('suggestions.review') && $note->public_status && $note->user, 403);
        $data = $request->validate(['type' => ['required', 'in:manuscript,work,person,source'], 'ref' => ['required', 'string', 'max:500']]);
        $class = SuggestionRegistry::modelClass($data['type']);
        $record = ($id = AdminSuggestionController::recordId($data['type'], $data['ref'])) ? $class::find($id) : null;
        if (! $record) {
            return back()->withErrors(['ref' => 'رکوردی با این پیوند یا شناسه پیدا نشد.'])->withInput();
        }
        NotesController::loadLinks(new \Illuminate\Database\Eloquent\Collection([$note]));
        $link = $note->links->firstWhere(fn ($l) => $l->quote);
        $where = $link ? trim($link->title . (! empty($link->row['sub']) ? '، ' . $link->row['sub'] : '')) : null;
        $values = NoteTypes::clean('observation', array_filter([
            'text' => trim(($note->title ? $note->title . "\n\n" : '') . $note->body . ($link ? "\n\nدربارۀ این تکه از {$where}: «{$link->quote}»" : '')),
        ]));
        $suggestion = FieldSuggestion::create([
            'suggestable_type' => $record::class, 'suggestable_id' => $record->getKey(),
            'user_id' => $note->user_id, 'guest_name' => $note->user->name, 'guest_email' => $note->user->email, 'status' => 'pending',
            'kind' => 'note', 'field_name' => 'observation', 'current_value' => null,
            'suggested_value' => NoteTypes::summary('observation', $values),
            'rationale_citation' => $link ? trim($where . (isset($link->row['url']) ? ' — ' . $link->row['url'] : '')) : null,
            'payload' => $values + ['from_note' => $note->id],
            'credit_name' => $note->credit_name, 'held_credit_name' => $note->held_credit_name,
        ]);

        return redirect()->route('admin.suggestions.show', $suggestion)->with('success', 'پیشنهاد از روی یادداشت ساخته شد و در صف پیشنهادهاست.');
    }

    /**
     * The language model's reading of a published note (step 14.760): read it again at the next hourly run, or set
     * it aside (`dismissed`) once a reviewer has seen to it.
     */
    public function triage(Request $request, Note $note)
    {
        $data = $request->validate(['action' => ['required', 'in:again,dismiss']]);
        abort_unless($note->public_status === 'published', 404);
        $note->timestamps = false;
        $note->forceFill($data['action'] === 'again' ? ['triage' => 'pending', 'triaged_at' => null] : ['triage' => 'dismissed'])->saveQuietly();

        return back()->with('success', $data['action'] === 'again' ? 'یادداشت در اجرای ساعت بعد دوباره خوانده می‌شود.' : 'یادداشت از فهرست بررسی کنار گذاشته شد.');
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
            $note->user->notify($note->user->inLanguage(function () use ($note, $data, $publish) {
                $lines = [$note->heading()];
                if ($data['review_note'] ?? null) {
                    $lines[] = __('یادداشت داور: :note', ['note' => $data['review_note']]);
                }

                return new Notice('notes.reviewed', $publish ? __('یادداشت عمومی شما منتشر شد') : __('یادداشت عمومی شما منتشر نشد'),
                    $lines, route('desk', ['tab' => 'notes']), __('دیدن در میز کار'));
            }));
        }

        return back()->with('success', $publish ? 'یادداشت منتشر شد.' : 'یادداشت از نمایش عمومی برداشته شد.');
    }
}
