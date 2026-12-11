<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TextCorrection;
use App\Notifications\Notice;
use App\Support\TextCorrector;
use Illuminate\Http\Request;

/**
 * The review of readers' corrections of the sources' text (step 14.598, backlog items 131 and 62): the reviewer sees
 * the change in its place, may set its kind and words, and writes it in (a typo), shows it beside the text (a print
 * mistake) or rejects it. A correction made can be taken back from here; its maker is told of the review.
 */
class TextCorrectionReviewController extends Controller
{
    public function index(Request $request)
    {
        $status = array_key_exists($request->query('status'), TextCorrection::STATUSES) ? $request->query('status') : 'pending';
        $corrections = TextCorrection::where('status', $status)->with(['user:id,name,email', 'reviewer:id,name', 'linkable'])
            ->orderBy($status === 'pending' ? 'created_at' : 'reviewed_at', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(30)->withQueryString();
        $counts = TextCorrection::selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');

        return view('admin.text-corrections.index', ['corrections' => $corrections, 'status' => $status, 'counts' => $counts,
            'preview' => fn (TextCorrection $c) => self::preview($c), 'records' => fn (TextCorrection $c) => self::records($c)]);
    }

    public function review(Request $request, TextCorrection $correction)
    {
        abort_unless(in_array($correction->status, ['pending', 'published', 'rejected'], true), 404);
        $data = $request->validate([
            'decision' => ['required', 'in:accept,reject'],
            'kind' => ['nullable', 'in:' . implode(',', array_keys(TextCorrection::KINDS))],
            'replacement' => ['nullable', 'string', 'max:' . \App\Support\TextAnchor::QUOTE_MAX],
            'review_note' => ['nullable', 'string', 'max:500'],
        ]);
        $correction->fill(array_filter([
            'kind' => $data['kind'] ?? null,
            'replacement' => isset($data['replacement']) ? trim(preg_replace('/\s+/u', ' ', $data['replacement'])) : null,
        ]));
        $accept = $data['decision'] === 'accept';
        if ($accept) {
            $correction->save();
            if ($error = $correction->accept($request->user())) {
                return back()->with('error', TextCorrector::ERRORS[$error]);
            }
            $correction->update(['review_note' => $data['review_note'] ?? null]);
        } else {
            $correction->update(['status' => 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null]);
        }
        $this->tell($correction, $request, fn () => $accept
            ? ($correction->kind === 'typo' ? __('پیشنهاد شما برای اصلاح متن منبع در متن اعمال شد') : __('پیشنهاد شما برای اصلاح متن منبع کنار متن آمد'))
            : __('پیشنهاد شما برای اصلاح متن منبع پذیرفته نشد'));

        return back()->with('success', match (true) {
            ! $accept => 'پیشنهاد رد شد.',
            $correction->kind === 'typo' => 'متن اصلاح شد.',
            default => 'یادداشت «کذا» کنار متن آمد.',
        });
    }

    /** Takes back a typo written in, or takes a print mistake off the page. */
    public function revert(Request $request, TextCorrection $correction)
    {
        abort_unless(in_array($correction->status, ['applied', 'published'], true), 404);
        $back = $correction->status === 'applied' ? TextCorrector::revert($correction, $request->user()) : null;
        $correction->update(['status' => 'reverted', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);

        return back()->with('success', $back === null ? 'یادداشت «کذا» از کنار متن برداشته شد.'
            : \App\Support\Num::digits("متن به پیش از اصلاح برگشت ({$back} از " . count((array) $correction->applied) . ' متن).'));
    }

    /** The change in the text the reader saw, with some words around it: [before, old, new, after], or the error key. */
    public static function preview(TextCorrection $c): array|string|null
    {
        if (! $c->linkable) {
            return 'missing';
        }
        if ($c->status === 'applied') {
            $done = collect((array) $c->applied)->first();

            return $done ? ['', $done['old'], $done['new'], ''] : null;
        }
        $error = 'missing';
        foreach (TextCorrector::texts($c->linkable, (int) $c->page) as [$model, $column, $shown]) {
            $text = (string) $model->{$column};
            $done = TextCorrector::splice($text, $c->quote, $c->replacement, $c->prefix, $c->suffix);
            if (is_array($done)) {
                $strip = fn ($t) => \App\Support\PageMarks::strip($t);

                return [$strip(mb_substr($text, max(0, $done['start'] - 80), min(80, $done['start']))), $done['old'], $done['new'],
                    $strip(mb_substr($text, $done['start'] + mb_strlen($done['old']), 80))];
            }
            if ($shown) {
                $error = $done;
            }
        }

        return $error;
    }

    /**
     * The records whose source text holds the piece: where a mistake of the print also stands in a record's field
     * (a year, a number), the reviewer corrects that field on the record's page.
     *
     * @return list<array{label: string, url: ?string, type: string}>
     */
    public static function records(TextCorrection $c): array
    {
        if (! $c->linkable) {
            return [];
        }
        $want = \App\Support\TextAnchor::fold($c->quote);
        $rows = [];
        foreach (TextCorrector::texts($c->linkable, (int) $c->page) as [$model, $column]) {
            if ($model instanceof \App\Models\SourceEntry && $model->citable && ! isset($rows[$model->citable_type . $model->citable_id])
                && str_contains(\App\Support\TextAnchor::fold($model->{$column}), $want)) {
                $row = \App\Suggestions\SuggestionRegistry::describe($model->citable);
                $rows[$model->citable_type . $model->citable_id] = ['label' => $row['label'], 'url' => $row['url'] ?? null,
                    'type' => \App\Suggestions\SuggestionRegistry::typeLabel($model->citable_type)];
            }
        }

        return array_values(array_slice($rows, 0, 20));
    }

    /** @param  \Closure(): string  $heading  built in the member's language */
    private function tell(TextCorrection $c, Request $request, \Closure $heading): void
    {
        if (! $c->user || $c->user_id === $request->user()->id) {
            return;
        }
        $c->user->notify($c->user->inLanguage(function () use ($c, $heading) {
            $lines = [mb_strimwidth('«' . $c->quote . '» ← «' . $c->replacement . '»', 0, 160, '…')];
            if ($c->review_note) {
                $lines[] = __('یادداشت داور: :note', ['note' => $c->review_note]);
            }

            return new Notice('corrections.reviewed', $heading(), $lines, $c->place()[0] ?? route('home'), __('دیدن صفحه'));
        }));
    }
}
