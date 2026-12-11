<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bookmark;
use App\Models\TextLink;
use App\Notifications\Notice;
use Illuminate\Http\Request;

/**
 * The review of readers' links from pieces of the sources' text to records (step 14.591, backlog item 119): a link
 * made without `notes.publish` waits here until it is published or rejected; its maker is told.
 */
class TextLinkReviewController extends Controller
{
    public function index(Request $request)
    {
        $status = in_array($request->query('status'), ['published', 'rejected'], true) ? $request->query('status') : 'pending';
        $links = TextLink::where('status', $status)->with(['user:id,name,email', 'reviewer:id,name', 'target', 'linkable'])
            ->orderBy($status === 'pending' ? 'created_at' : 'reviewed_at', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(30)->withQueryString();
        $counts = TextLink::selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');

        return view('admin.text-links.index', [
            'links' => $links, 'status' => $status, 'counts' => $counts,
            'place' => fn (TextLink $l) => $l->linkable ? Bookmark::describe($l->linkable, $l->page) : null,
        ]);
    }

    public function review(Request $request, TextLink $link)
    {
        $data = $request->validate(['decision' => ['required', 'in:publish,reject'], 'review_note' => ['nullable', 'string', 'max:500']]);
        $publish = $data['decision'] === 'publish';
        $link->update([
            'status' => $publish ? 'published' : 'rejected',
            'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null,
        ]);
        if ($link->user && $link->user_id !== $request->user()->id) {
            $link->user->notify($link->user->inLanguage(function () use ($link, $data, $publish) {
                $place = $link->linkable ? Bookmark::describe($link->linkable, $link->page) : null;
                $lines = [mb_strimwidth('«' . $link->quote . '»', 0, 120, '…') . ' ← ' . ($link->targetRow()['label'] ?? '')];
                if ($data['review_note'] ?? null) {
                    $lines[] = __('یادداشت داور: :note', ['note' => $data['review_note']]);
                }

                return new Notice('notes.reviewed', $publish ? __('پیوند شما از متن منبع منتشر شد') : __('پیوند شما از متن منبع منتشر نشد'),
                    $lines, $place['url'] ?? route('home'), __('دیدن صفحه'));
            }));
        }

        return back()->with('success', $publish ? 'پیوند منتشر شد.' : 'پیوند از نمایش برداشته شد.');
    }
}
