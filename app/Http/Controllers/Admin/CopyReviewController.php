<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Suggestions\SuggestionApplier;
use App\Suggestions\SuggestionRegistry;
use App\Support\CopyScripts;
use App\Support\HijriYear;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The panel's «شکسته پیش از قرن ۱۱» (step 14.477, backlog item 54): copies whose catalogue writes «شکسته» and
 * which are dated before 1001 AH, when شکسته نستعلیق was not yet written. Each shows its Fankha page and the catalogue
 * line beside the copy's script and date. «اصلاح» writes the script (and its links) or the date, as an approved field
 * suggestion would, in the audit log («verify», undoable there); «درست است» keeps the copy as it is; «بعداً» sets it
 * aside. Filled by reviews:queue-leftovers.
 */
class CopyReviewController extends Controller
{
    /** What a bare «شکسته» may stand for before the eleventh century, offered to fill the script field */
    public const SCRIPT_CHOICES = ['شکسته تعلیق', 'تعلیق', 'نستعلیق', 'نسخ'];

    public function index(Request $request)
    {
        $view = in_array($request->query('view'), ['open', 'deferred', 'done'], true) ? $request->query('view') : 'open';
        $statuses = ['open' => ['open'], 'deferred' => ['deferred'], 'done' => ['fixed', 'kept', 'gone']][$view];
        $reviews = ManuscriptReview::where('type', 'early_shekasteh')->whereIn('status', $statuses)
            ->with(['manuscript.fankhaEntry.source', 'manuscript.work:id,primary_title,slug', 'manuscript.libraryRecord', 'decider:id,name'])
            ->orderByRaw("JSON_EXTRACT(suggestion, '$.year')")->orderBy('id')
            ->paginate(20)->withQueryString();
        $counts = ManuscriptReview::where('type', 'early_shekasteh')->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status');
        $choices = $reviews->getCollection()->mapWithKeys(fn ($r) => [$r->id => self::choices((string) ($r->manuscript?->script_names ?? ''))]);
        $scripts = $reviews->getCollection()->mapWithKeys(fn ($r) => [$r->id => $r->manuscript
            ? DB::table('manuscript_script')->join('scripts', 'scripts.id', '=', 'manuscript_script.script_id')
                ->where('manuscript_id', $r->manuscript->id)->orderByDesc('is_primary')->pluck('scripts.name')->all() : []]);

        return view('admin.copy-reviews.index', compact('reviews', 'counts', 'view', 'choices', 'scripts'));
    }

    /** The script and the date as the reviewer wrote them: only what differs from the copy is written. */
    public function fix(Request $request, ManuscriptReview $review, SuggestionApplier $applier)
    {
        abort_unless($review->type === 'early_shekasteh' && $review->isOpen(), 404);
        $data = $request->validate([
            'script_names' => 'nullable|string|max:300',
            'copy_date_raw' => 'nullable|string|max:300',
            'hijri_year' => 'nullable|string|max:10',
        ]);
        $manuscript = $review->manuscript;
        if (! $manuscript) {
            $review->update(['status' => 'gone', 'decided_by' => auth()->id(), 'decided_at' => now()]);

            return back()->withErrors(['fix' => 'این نسخه دیگر وجود ندارد.']);
        }
        $script = self::text($data['script_names'] ?? null);
        $date = self::text($data['copy_date_raw'] ?? null);
        $scriptChanged = $script !== null && $script !== self::text($manuscript->script_names);
        $dateChanged = $date !== null && $date !== self::text($manuscript->copy_date_raw);
        $year = self::text($data['hijri_year'] ?? null);
        $year = $year === null ? ($date === null ? null : HijriYear::parse($date)) : (int) strtr($year, ['۰' => 0, '۱' => 1, '۲' => 2, '۳' => 3, '۴' => 4, '۵' => 5, '۶' => 6, '۷' => 7, '۸' => 8, '۹' => 9]);
        $yearChanged = $date !== null && $year !== null && $year !== $manuscript->copy_date_hijri_year;
        if (! $scriptChanged && ! $dateChanged && ! $yearChanged) {
            return back()->withErrors(['fix' => 'خط و تاریخ همان است که بود. اگر درست است، «درست است» را بزنید.']);
        }
        if ($scriptChanged && ! CopyScripts::namesOf($script)) {
            return back()->withErrors(['fix' => "«{$script}» نام هیچ خطی نیست."]);
        }

        try {
            DB::transaction(function () use ($manuscript, $script, $date, $year, $scriptChanged, $dateChanged, $yearChanged, $applier, $review, $request) {
                $old = [];
                $new = [];
                if ($scriptChanged) {
                    $result = $applier->apply($manuscript, SuggestionRegistry::field(Manuscript::class, 'script_names'), ['applied_value' => $script]);
                    $links = CopyScripts::sync($manuscript, $script);
                    $old += $result['old'] + ['script_links' => $links['old']];
                    $new += $result['new'] + ['script_links' => $links['new']];
                }
                if ($dateChanged || $yearChanged) {
                    $result = $applier->apply($manuscript->refresh(), SuggestionRegistry::field(Manuscript::class, 'copy_date_raw'), ['applied_value' => $date, 'hijri_year' => $year]);
                    $old += $result['old'];
                    $new += $result['new'];
                }
                AuditLog::create(['user_id' => auth()->id(), 'auditable_type' => Manuscript::class, 'auditable_id' => $manuscript->id,
                    'action' => 'verify', 'old_values' => $old, 'new_values' => $new + ['review' => 'early_shekasteh:' . $review->id], 'ip_address' => $request->ip()]);
                $review->update(['status' => 'fixed', 'decided_by' => auth()->id(), 'decided_at' => now(), 'decision' => array_filter([
                    'script_names' => $scriptChanged ? [$review->suggestion['script_names'] ?? null, $script] : null,
                    'copy_date_raw' => $dateChanged || $yearChanged ? [$review->suggestion['copy_date_raw'] ?? null, $date, $year] : null,
                ])]);
            });
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['fix' => $e->getMessage()]);
        }
        $manuscript->refresh()->searchable();

        return back()->with('success', 'نسخۀ #' . \App\Support\Fa::digits((string) $manuscript->id) . ' اصلاح شد؛ از لاگ ممیزی بازگرداندنی است.');
    }

    /** «درست است»: the copy stays as it is. «بعداً»: set aside, still open. */
    public function status(Request $request, ManuscriptReview $review)
    {
        abort_unless($review->type === 'early_shekasteh' && $review->isOpen(), 404);
        $status = $request->validate(['status' => 'required|in:kept,deferred,open'])['status'];
        $review->update($status === 'kept'
            ? ['status' => 'kept', 'decided_by' => auth()->id(), 'decided_at' => now()]
            : ['status' => $status]);
        if ($status === 'kept') {
            AuditLog::create(['user_id' => auth()->id(), 'auditable_type' => Manuscript::class, 'auditable_id' => (int) $review->manuscript_id,
                'action' => 'review', 'old_values' => null, 'new_values' => ['review' => 'early_shekasteh:' . $review->id, 'status' => 'kept'], 'ip_address' => $request->ip()]);
        }

        return back()->with('success', $status === 'kept' ? 'ثبت شد: خط و تاریخ این نسخه درست است.' : ($status === 'deferred' ? 'برای بعد کنار گذاشته شد.' : 'به صف بازگشت.'));
    }

    /**
     * The wording with its «شکسته» read as each of SCRIPT_CHOICES: «نسخ شکسته» → «نسخ و شکسته تعلیق», … The
     * catalogue's «نستعلیق شکسته» and «شکسته نستعلیق» are one phrase.
     *
     * @return list<string>
     */
    public static function choices(string $wording): array
    {
        $out = [];
        foreach (self::SCRIPT_CHOICES as $choice) {
            $text = preg_replace('/(?:نستعلیق\s+شکسته|شکسته\s+نستعلیق|شکسته)/u', $choice, $wording, 1);
            // «نسخ شکسته» names two hands: the second is joined with «و»
            $text = preg_replace('/^(نسخ|نستعلیق|ثلث|تعلیق)\s+(' . preg_quote($choice, '/') . ')$/u', '$1 و $2', (string) $text);
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
            // a hand named twice («نسخ و نسخ») is no reading
            $hands = preg_split('/\s*(?:،|\sو\s)\s*/u', $text);
            if ($text !== '' && $text !== trim($wording) && ! in_array($text, $out, true) && count($hands) === count(array_unique($hands))) {
                $out[] = $text;
            }
        }

        return $out;
    }

    private static function text(?string $value): ?string
    {
        $value = $value === null ? null : trim(preg_replace('/\s+/u', ' ', $value));

        return $value === '' ? null : $value;
    }
}
