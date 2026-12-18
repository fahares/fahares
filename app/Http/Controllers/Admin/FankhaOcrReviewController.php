<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Suggestions\SuggestionApplier;
use App\Suggestions\SuggestionRegistry;
use App\Support\DerivedData;
use App\Support\Fa;
use App\Support\FankhaOcrFix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The panel's «خطاهای OCR فنخا» (step 14.487, backlog item 124): what the check of Fankha's text against its PDF left
 * for a person with the page image (FankhaOcrFix). Three kinds, a tab each:
 *
 * - word: the text's word, the printed one, and every place on the site that has it. «خوانش چاپ» or a typed reading
 *   is written in those places; «متن درست است» keeps the text.
 * - name: a misread word in a work's author or a copy's scribe; written in the record's name, and in the person's
 *   name when asked.
 * - shelfmark: the printed shelfmark another copy of the library holds; written only once no other copy holds it.
 *
 * Each writing is in the audit log and can be rolled back there; the item keeps the decision for the corpus
 * (reviews:queue-fankha-ocr --export).
 */
class FankhaOcrReviewController extends Controller
{
    public const KINDS = ['word' => 'واژه‌ها', 'name' => 'نام‌ها', 'shelfmark' => 'شمارۀ نسخه'];

    public function index(Request $request)
    {
        $kind = array_key_exists($request->query('kind'), self::KINDS) ? $request->query('kind') : 'word';
        $type = 'fankha_' . $kind;
        $view = in_array($request->query('view'), ['open', 'deferred', 'done'], true) ? $request->query('view') : 'open';
        $statuses = ['open' => ['open'], 'deferred' => ['deferred'], 'done' => ['fixed', 'kept', 'gone']][$view];
        $list = in_array($request->query('list'), ['unsure', 'heading'], true) ? $request->query('list') : null;
        $reviews = ManuscriptReview::where('type', $type)->whereIn('status', $statuses)
            ->when($kind === 'word' && $list, fn ($q) => $q->where('suggestion->list', $list))
            ->with(['manuscript.libraryRecord', 'manuscript.work:id,primary_title,slug', 'manuscript.fankhaEntry.source', 'decider:id,name'])
            ->orderBy('id')->paginate($kind === 'word' ? 15 : 20)->withQueryString();
        $counts = ManuscriptReview::where('type', $type)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status');
        $kindCounts = ManuscriptReview::whereIn('type', array_map(fn ($k) => 'fankha_' . $k, array_keys(self::KINDS)))
            ->whereIn('status', ['open', 'deferred'])->selectRaw('type, COUNT(*) n')->groupBy('type')->pluck('n', 'type');
        $places = [];
        $extra = [];
        foreach ($reviews as $r) {
            if ($kind === 'word') {
                $places[$r->id] = $r->isOpen() ? FankhaOcrFix::places($r) : [];
            } elseif ($kind === 'name') {
                $class = ($r->suggestion['record'] ?? '') === 'copy' ? Manuscript::class : \App\Models\Work::class;
                $extra[$r->id] = ['record' => $class::with('fankhaEntry')->find($r->suggestion['site_id']), 'person' => \App\Models\Person::find($r->suggestion['person_id'] ?? 0, ['id', 'name'])];
            } else {
                $other = Manuscript::with(['libraryRecord', 'work:id,primary_title,slug', 'fankhaEntry.source'])->find($r->suggestion['other_id'] ?? 0);
                $extra[$r->id] = ['other' => $other, 'holder' => $r->manuscript ? FankhaOcrFix::shelfmarkHolder($r->manuscript, (string) $r->suggestion['printed']) : null];
            }
        }

        return view('admin.fankha-ocr.index', compact('reviews', 'counts', 'kindCounts', 'kind', 'view', 'list', 'places', 'extra'));
    }

    /** A reading other than the current one: «print» takes the printed word, «typed» the reviewer's. */
    public function fix(Request $request, ManuscriptReview $review, SuggestionApplier $applier)
    {
        abort_unless(str_starts_with($review->type, 'fankha_') && $review->isOpen(), 404);
        $data = $request->validate(['reading' => 'required|in:print,typed', 'typed' => 'nullable|string|max:300', 'person' => 'nullable|boolean']);
        $s = $review->suggestion;
        $printed = match ($review->type) {
            'fankha_word' => $s['print'],
            'fankha_name' => $s['new'],
            default => $s['printed'],
        };
        $reading = $data['reading'] === 'print' ? (string) $printed : trim(preg_replace('/\s+/u', ' ', (string) ($data['typed'] ?? '')));
        if ($reading === '') {
            return back()->withErrors(['fix' => 'خوانش درست را بنویسید.'])->withFragment('ocr-review-' . $review->id);
        }
        $user = auth()->id();
        try {
            $result = DB::transaction(function () use ($review, $reading, $data, $user, $request, $applier) {
                $result = match ($review->type) {
                    'fankha_word' => FankhaOcrFix::writeWord($review, $reading, $user, $request->ip()),
                    'fankha_name' => FankhaOcrFix::writeName($review, $reading, (bool) ($data['person'] ?? false), $user, $request->ip()),
                    default => $this->writeShelfmark($review, $reading, $applier, $request),
                };
                $review->update(['status' => 'fixed', 'decided_by' => $user, 'decided_at' => now(), 'decision' => [
                    'reading' => $reading, 'as' => $data['reading'], 'person' => (bool) ($data['person'] ?? false),
                    'written' => $result['written'], 'left' => $result['left'] ?? [],
                ]]);

                return $result;
            });
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['fix' => $e->getMessage()])->withFragment('ocr-review-' . $review->id);
        }
        // the dates, extents and excerpts read from these texts, and the search documents
        ($result['copies'] ?? []) && DerivedData::syncCopies($result['copies']);
        ($result['works'] ?? []) && DerivedData::syncWorks($result['works']);

        $n = count($result['written']);

        return back()->with('success', $n
            ? '«' . $reading . '» در ' . Fa::digits((string) $n) . ' فیلد نوشته شد؛ از لاگ ممیزی بازگرداندنی است.'
            : 'خوانش «' . $reading . '» ثبت شد؛ در سایت جایی برای نوشتن نبود.');
    }

    /** «درست است»: the current text stays. «بعداً»: set aside, still open. */
    public function status(Request $request, ManuscriptReview $review)
    {
        abort_unless(str_starts_with($review->type, 'fankha_') && $review->isOpen(), 404);
        $status = $request->validate(['status' => 'required|in:kept,deferred,open'])['status'];
        $review->update($status === 'kept'
            ? ['status' => 'kept', 'decided_by' => auth()->id(), 'decided_at' => now(), 'decision' => ['reading' => $review->suggestion['text'] ?? $review->suggestion['old'] ?? $review->suggestion['shelfmark'] ?? null, 'as' => 'text']]
            : ['status' => $status]);

        return back()->with('success', $status === 'kept' ? 'ثبت شد: متن کنونی درست است.' : ($status === 'deferred' ? 'برای بعد کنار گذاشته شد.' : 'به صف بازگشت.'));
    }

    /** The shelfmark, as an approved field suggestion writes it (its sort and volume keys follow). */
    private function writeShelfmark(ManuscriptReview $review, string $reading, SuggestionApplier $applier, Request $request): array
    {
        $copy = $review->manuscript;
        if (! $copy) {
            throw new InvalidArgumentException('این نسخه دیگر وجود ندارد.');
        }
        $reading = FankhaOcrFix::storedShelfmark($copy, $reading);
        if ($copy->shelfmark === $reading) {
            throw new InvalidArgumentException('شمارۀ نسخه همین است.');
        }
        if ($holder = FankhaOcrFix::shelfmarkHolder($copy, $reading)) {
            throw new InvalidArgumentException('شمارۀ «' . $reading . '» از آنِ نسخۀ #' . Fa::digits((string) $holder->id) . ' از همین کتابخانه است؛ نخست شمارۀ آن را درست کنید یا دو نسخه را ادغام کنید.');
        }
        $result = $applier->apply($copy, SuggestionRegistry::field(Manuscript::class, 'shelfmark'), ['applied_value' => $reading]);
        AuditLog::create(['user_id' => auth()->id(), 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'verify',
            'old_values' => $result['old'], 'new_values' => $result['new'] + ['review' => 'fankha_shelfmark:' . $review->id], 'ip_address' => $request->ip()]);

        return ['written' => [['model' => 'Manuscript', 'id' => $copy->id, 'column' => 'shelfmark']], 'copies' => [$copy->id]];
    }
}
