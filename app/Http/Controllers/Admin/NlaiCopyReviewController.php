<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Models\Person;
use App\Models\Work;
use App\Suggestions\NlaiCopyDecision;
use App\Support\Fa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The panel's queue «نسخه‌های ترکیه» (step 14.973, backlog item 167): what the import of the Turkish libraries' records
 * of «حافظۀ ملی» left for a reviewer, one question for the records of one title and author. Each shows its copies
 * beside the works of the site it may be of; NlaiCopyDecision carries the decision out.
 */
class NlaiCopyReviewController extends Controller
{
    public function index(Request $request)
    {
        $type = NlaiCopyDecision::TYPE;
        $view = in_array($request->query('view'), ['open', 'deferred', 'done'], true) ? $request->query('view') : 'open';
        $statuses = ['open' => ['open'], 'deferred' => ['deferred'], 'done' => ['fixed', 'kept']][$view];
        // filled in the order of work: those with a proposal first, then the ones of many copies
        $reviews = ManuscriptReview::where('type', $type)->whereIn('status', $statuses)->with('decider:id,name')->orderBy('id')->paginate(10)->withQueryString();
        $counts = ManuscriptReview::where('type', $type)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status');

        $s = $reviews->getCollection()->pluck('suggestion');
        $copies = $s->pluck('copies')->collapse();
        $works = Work::whereIn('id', $s->pluck('candidates')->collapse()->merge($copies->pluck('work_id')->filter())->unique())
            ->get(['id', 'primary_title', 'slug', 'author_name', 'manuscripts_count', 'subject_summary', 'language_summary', 'description', 'incipit_text'])->keyBy('id');
        // the opening is what tells two texts apart: that of a copy where the work has none
        $openings = $works->map(fn ($w) => $w->incipit_text ?: DB::table('manuscripts')->where('work_id', $w->id)->whereNotNull('incipit_text')->where('incipit_text', '!=', '')->value('incipit_text'));
        $libraries = Library::whereIn('slug', $copies->pluck('library')->unique())->get(['id', 'slug', 'name', 'city'])->keyBy('slug');
        $taken = Manuscript::whereIn('library_id', $libraries->pluck('id'))->whereIn('shelfmark', $copies->pluck('shelfmark')->unique())
            ->with('work:id,primary_title')->get(['id', 'library_id', 'shelfmark', 'work_id', 'folios'])->groupBy(fn ($m) => $m->library_id . '|' . $m->shelfmark);
        $people = Person::whereIn('id', $s->pluck('new.person_id')->filter()->push((int) old('author_id')))->get()->keyBy('id');
        $made = Manuscript::whereIn('id', $reviews->getCollection()->flatMap(fn ($r) => array_column($r->decision['copies'] ?? [], 'manuscript_id')))
            ->with('work:id,primary_title')->get(['id', 'work_id'])->keyBy('id');

        return view('admin.nlai-copies.index', compact('reviews', 'counts', 'view', 'works', 'openings', 'libraries', 'taken', 'people', 'made'));
    }

    /** «وارد شود» makes the ticked copies; «وارد نشود» leaves them out. */
    public function decide(Request $request, ManuscriptReview $review, NlaiCopyDecision $decision)
    {
        abort_unless($review->type === NlaiCopyDecision::TYPE && $review->isOpen(), 404);
        $data = $request->validate([
            'do' => 'required|in:make,leave_out',
            'copies' => 'required|array',
            'copies.*' => 'string|max:20',
            'work' => 'nullable|string|max:20',
            'work_id' => 'nullable|integer',
            'work_title' => 'nullable|string|max:255',
            'author_id' => 'nullable|integer',
            'author_name' => 'nullable|string|max:500',
            'author_new' => 'nullable|boolean',
            'confirm_people' => 'nullable|boolean',
            'library_id' => 'nullable|integer',
            'shelfmark' => 'nullable|string|max:100',
            'confirm_duplicate' => 'nullable|boolean',
        ], ['copies.required' => 'دست‌کم یک نسخه را تیک بزنید.']);
        try {
            if ($data['do'] === 'leave_out') {
                $decision->leaveOut($review, $data['copies'], $request->user()->id);

                return back()->with('success', 'ثبت شد: این نسخه‌ها وارد سایت نمی‌شوند.');
            }
            $made = $decision->make($review, $data['copies'], $data, $request->user()->id, $request->ip());
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['decide' => $e->getMessage()])->withFragment('nlai-copy-' . $review->id);
        }

        return back()->with('success', Fa::digits((string) count($made)) . ' نسخه وارد سایت شد: ' . Fa::digits(implode('، ', array_map(fn ($id) => "#{$id}", $made))) . '. از لاگ ممیزی بازگرداندنی است.');
    }

    /** «بعداً» and back; a decided question comes back with what was left out or taken back in the audit log. */
    public function status(Request $request, ManuscriptReview $review, NlaiCopyDecision $decision)
    {
        abort_unless($review->type === NlaiCopyDecision::TYPE, 404);
        $status = $request->validate(['status' => 'required|in:deferred,open'])['status'];
        if (! $review->isOpen()) {
            abort_unless($status === 'open', 404);

            return $decision->reopen($review) ? back()->with('success', 'به صف بازگشت.')
                : back()->withErrors(['decide' => 'همۀ نسخه‌های این پرسش در سایت هستند. برای تصمیم دوباره، نخست ساختن آن‌ها را در لاگ ممیزی بازگردانید.']);
        }
        $review->update(['status' => $status]);

        return back()->with('success', $status === 'deferred' ? 'برای بعد کنار گذاشته شد.' : 'به صف بازگشت.');
    }
}
