<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Support\DerivedData;
use App\Support\Fa;
use App\Support\PrintedShelfmarkFix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The panel's «شمارۀ نسخه از روی فهرست چاپی» (backlog item 64, step 14.554): copies whose Fankha shelfmark the
 * printed catalogue on the cited page gives another way, each with the printed entries that may be it. The
 * reviewer takes the printed number (or types one), keeps Fankha's, or sets the copy aside; PrintedShelfmarkFix
 * writes it. Tabs by level: «مطمئن» first.
 */
class PrintedShelfmarkReviewController extends Controller
{
    public function index(Request $request)
    {
        $type = PrintedShelfmarkFix::TYPE;
        $view = in_array($request->query('view'), ['open', 'deferred', 'done'], true) ? $request->query('view') : 'open';
        $statuses = ['open' => ['open'], 'deferred' => ['deferred'], 'done' => ['fixed', 'kept', 'gone']][$view];
        $level = array_key_exists((string) $request->query('level'), PrintedShelfmarkFix::LEVELS) ? $request->query('level') : null;
        $reviews = ManuscriptReview::where('type', $type)->whereIn('status', $statuses)
            ->when($level, fn ($q) => $q->where('suggestion->level', $level))
            ->with(['manuscript.libraryRecord', 'manuscript.work:id,primary_title,slug,author_name', 'decider:id,name'])
            ->orderByRaw("FIELD(JSON_UNQUOTE(JSON_EXTRACT(suggestion, '$.level')), 'high', 'low', 'ambiguous', 'taken', 'twin')")->orderBy('id')
            ->paginate(20)->withQueryString();
        $counts = ManuscriptReview::where('type', $type)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status');
        $levelCounts = ManuscriptReview::where('type', $type)->whereIn('status', $statuses)
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(suggestion, '$.level')) lv, COUNT(*) n")->groupBy('lv')->pluck('n', 'lv');
        // who holds each printed number now
        $holders = [];
        foreach ($reviews as $r) {
            foreach ((array) ($r->suggestion['options'] ?? []) as $i => $o) {
                $holders[$r->id][$i] = $r->manuscript && $r->isOpen() ? PrintedShelfmarkFix::holder($r->manuscript, (string) $o['shelfmark']) : null;
            }
        }

        return view('admin.printed-shelfmarks.index', compact('reviews', 'counts', 'levelCounts', 'view', 'level', 'holders'));
    }

    /** The printed number of one of the entries («option»), or a typed one. */
    public function fix(Request $request, ManuscriptReview $review)
    {
        abort_unless($review->type === PrintedShelfmarkFix::TYPE && $review->isOpen(), 404);
        $data = $request->validate(['option' => 'nullable|integer|min:0', 'typed' => 'nullable|string|max:100']);
        $options = (array) ($review->suggestion['options'] ?? []);
        $option = isset($data['option']) ? ($options[(int) $data['option']] ?? null) : null;
        $reading = $option ? (string) $option['shelfmark'] : trim(preg_replace('/\s+/u', ' ', (string) ($data['typed'] ?? '')));
        if ($reading === '') {
            return back()->withErrors(['fix' => 'شمارۀ درست را بنویسید.'])->withFragment('shelfmark-review-' . $review->id);
        }
        try {
            $result = DB::transaction(function () use ($review, $reading, $option, $request) {
                $result = PrintedShelfmarkFix::write($review, $reading, $option, auth()->id(), $request->ip());
                $review->update(['status' => 'fixed', 'decided_by' => auth()->id(), 'decided_at' => now(), 'decision' => [
                    'reading' => $reading, 'as' => $option ? 'print' : 'typed', 'written' => $result['written'],
                ]]);

                return $result;
            });
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['fix' => $e->getMessage()])->withFragment('shelfmark-review-' . $review->id);
        }
        DerivedData::syncCopies($result['copies']);

        return back()->with('success', 'شمارۀ «' . $reading . '» نوشته شد' . ($result['retexts'] ? ' و متن ' . Fa::digits((string) $result['retexts']) . ' مدخل فهرست دوباره برداشته شد' : '')
            . '؛ شمارۀ پیشین به‌صورت شمارۀ دیگرِ نسخه ماند. از لاگ ممیزی بازگرداندنی است.');
    }

    /** «شمارۀ فنخا درست است»: the copy keeps its number. «بعداً»: set aside, still open. */
    public function status(Request $request, ManuscriptReview $review)
    {
        abort_unless($review->type === PrintedShelfmarkFix::TYPE && $review->isOpen(), 404);
        $status = $request->validate(['status' => 'required|in:kept,deferred,open'])['status'];
        $review->update($status === 'kept'
            ? ['status' => 'kept', 'decided_by' => auth()->id(), 'decided_at' => now(), 'decision' => ['reading' => $review->manuscript?->shelfmark ?? $review->suggestion['shelfmark'] ?? null, 'as' => 'fankha']]
            : ['status' => $status]);

        return back()->with('success', $status === 'kept' ? 'ثبت شد: شمارۀ کنونی درست است.' : ($status === 'deferred' ? 'برای بعد کنار گذاشته شد.' : 'به صف بازگشت.'));
    }
}
