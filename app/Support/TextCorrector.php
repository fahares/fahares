<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourcePage;
use App\Models\SourceVolume;
use App\Models\TextCorrection;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A correction of a source's text made on the page (step 14.598, backlog items 131 and 62): the reader selects a
 * piece, as for a note (TextAnchor), and writes it as it should read. The piece is found in the stored text by its
 * folded letters, and the change is put in word by word: the words the reader did not touch keep their stored form
 * (line breaks, Latin digits, Noor's marks), the changed words take the digits the stored text writes. A change that
 * would cut through one of Noor's marks is refused. The page's text, the texts of the entries cut from it
 * (`source_items`) and the texts the records took from those (`source_entries`) are all corrected, each where the piece
 * stands in it; the machine links' offsets after the change move with it.
 */
final class TextCorrector
{
    private const MARK = '/[\x{E020}-\x{E022}]/u';

    /**
     * The text with the quote's words written as the replacement: ['text', 'start', 'old', 'new'], or an error
     * key: 'missing' (the piece is not in the text as it was), 'mismatch' (its words differ from the stored ones),
     * 'marks' (the change cuts through a mark), 'unchanged'.
     */
    public static function splice(string $text, string $quote, string $replacement, ?string $prefix = null, ?string $suffix = null): array|string
    {
        $quote = trim(preg_replace('/\s+/u', ' ', $quote));
        $replacement = trim(preg_replace('/\s+/u', ' ', $replacement));
        [$folded, $map] = self::folded($text);
        $want = TextAnchor::fold($quote);
        $at = $want === '' ? null : TextAnchor::locate($want, $folded, $prefix, $suffix);
        if (! $at || mb_substr($folded, $at[0], $at[1] - $at[0]) !== $want) {
            return 'missing';
        }
        $chars = mb_str_split($text);
        $start = $map[$at[0]];
        $end = $map[$at[1] - 1] + 1;

        // the whole words the piece stands in, and what the selection cut off them
        $ws = $start;
        while ($ws > 0 && ! self::space($chars[$ws - 1])) {
            $ws--;
        }
        $we = $end;
        while ($we < count($chars) && ! self::space($chars[$we])) {
            $we++;
        }
        // without Noor's marks: those stay where they stand in the stored words
        $lead = PageMarks::strip(implode('', array_slice($chars, $ws, $start - $ws)));
        $trail = PageMarks::strip(implode('', array_slice($chars, $end, $we - $end)));
        preg_match('/^[^\p{L}\p{N}]*/u', $quote, $ql);
        preg_match('/[^\p{L}\p{N}]*$/u', $quote, $qt);
        if ($ql[0] !== '' && str_ends_with($lead, $ql[0])) {
            $lead = mb_substr($lead, 0, mb_strlen($lead) - mb_strlen($ql[0]));
        }
        if ($qt[0] !== '' && str_starts_with($trail, $qt[0])) {
            $trail = mb_substr($trail, mb_strlen($qt[0]));
        }
        $q = self::words($lead . $quote . $trail);
        $r = self::words($lead . $replacement . $trail);

        // the stored words, with their places
        $raw = implode('', array_slice($chars, $ws, $we - $ws));
        preg_match_all('/[^\s]+/u', $raw, $m, PREG_OFFSET_CAPTURE);
        $words = array_map(fn ($w) => [$w[0], $ws + mb_strlen(substr($raw, 0, $w[1]))], $m[0]);
        if (count($words) !== count($q)) {
            return 'mismatch';
        }
        foreach ($words as $i => [$word]) {
            if (TextAnchor::fold(PageMarks::strip($word)) !== TextAnchor::fold($q[$i])) {
                return 'mismatch';
            }
        }

        // the words changed, between those kept at both ends
        $n = count($q);
        $a = 0;
        while ($a < $n && $a < count($r) && $q[$a] === $r[$a]) {
            $a++;
        }
        $b = 0;
        while ($b < $n - $a && $b < count($r) - $a && $q[$n - 1 - $b] === $r[count($r) - 1 - $b]) {
            $b++;
        }
        $new = self::digits(implode(' ', array_slice($r, $a, count($r) - $b - $a)), $text);
        if ($a + $b === $n && $a + $b === count($r)) {
            return 'unchanged';
        }
        if ($a < $n - $b) {
            $from = $words[$a][1];
            $to = $words[$n - $b - 1][1] + mb_strlen($words[$n - $b - 1][0]);
            if ($new === '') {
                // a word taken out takes a space with it
                if ($from > 0 && self::space($chars[$from - 1])) {
                    $from--;
                } elseif ($to < count($chars) && self::space($chars[$to])) {
                    $to++;
                }
            }
        } elseif ($a < $n) {
            [$from, $to, $new] = [$words[$a][1], $words[$a][1], $new . ' '];
        } else {
            $at = $words[$n - 1][1] + mb_strlen($words[$n - 1][0]);
            [$from, $to, $new] = [$at, $at, ' ' . $new];
        }
        // a mark's head before the changed words and its close after them stay where they are
        $old = implode('', array_slice($chars, $from, $to - $from));
        if ($from < $to && preg_match('/^(?:\x{E020}[^\x{E021}]*\x{E021})+/u', $old, $head)) {
            $from += mb_strlen($head[0]);
        }
        if ($from < $to && preg_match('/\x{E022}+$/u', $old, $close)) {
            $to -= mb_strlen($close[0]);
        }
        $old = implode('', array_slice($chars, $from, max(0, $to - $from)));
        if (preg_match(self::MARK, $old)) {
            return 'marks';
        }

        return ['text' => implode('', array_slice($chars, 0, $from)) . $new . implode('', array_slice($chars, $to)), 'start' => $from, 'old' => $old, 'new' => $new];
    }

    /** What a refused correction tells the reader. */
    public const ERRORS = [
        'missing' => 'این تکه در متن ذخیره‌شدۀ صفحه پیدا نشد؛ شاید متن پس از بارگذاری صفحه عوض شده است.',
        'mismatch' => 'واژه‌های این تکه در متن ذخیره‌شده جور دیگری نوشته شده‌اند؛ تکۀ کوتاه‌تری برگزینید.',
        'marks' => 'این تکه از نشانه‌گذاری متن (نام کتاب، شخص، آیه…) می‌گذرد؛ تنها واژه‌های درون یا بیرون آن را برگزینید.',
        'unchanged' => 'متن اصلاح‌شده با متن کنونی یکی است.',
    ];

    /**
     * The texts a correction of a page or entry reaches: the page's own text, the entries cut from the page and the
     * records' texts taken from those; the first that holds the shown text is the one that must take the change.
     *
     * @return list<array{0: Model, 1: string, 2: bool}> [model, column, whether it is the text the reader saw]
     */
    public static function texts(Model $record, int $page): array
    {
        [$volume, $from, $to] = $record instanceof SourceItem
            ? [$record->sourceVolume, (int) $record->page_start, (int) $record->page_end]
            : [$record, $page, $page];
        if (! $volume instanceof SourceVolume || $from < 1) {
            return [];
        }
        $pages = SourcePage::where('source_volume_id', $volume->id)->whereBetween('page', [$from, max($from, $to)])->get();
        $items = $record instanceof SourceItem ? collect([$record])
            : SourceItem::where('source_volume_id', $volume->id)->where('page_start', '<=', $to)->where('page_end', '>=', $from)->orderBy('position')->get();
        $shown = $record instanceof SourceItem || $pages->isEmpty();
        $texts = [];
        foreach ($pages as $p) {
            $texts[] = [$p, 'text', ! $shown];
        }
        foreach ($items as $item) {
            $texts[] = [$item, 'text', $shown];
        }
        // the records' texts taken from those entries, or taken from the page itself without an entry cut (Fankha's
        // citations of a catalogue, the entries matched by shelfmark)
        $span = [$from, max($from, $to)];
        $entries = SourceEntry::where(fn ($q) => $q->whereIn('source_item_id', $items->pluck('id'))
            ->orWhere(fn ($q) => $q->whereNull('source_item_id')->where('source_id', $volume->source_id)->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('text_volume_number', $volume->volume_number)->whereBetween('text_page', $span))
                ->orWhere(fn ($q) => $q->whereNull('text_page')->where('volume_number', $volume->volume_number)->whereBetween('page_start', $span)))))
            ->limit(500)->get();
        foreach ($entries as $entry) {
            foreach (['entry_text', 'copy_text'] as $column) {
                if (filled($entry->{$column})) {
                    $texts[] = [$entry, $column, false];
                }
            }
        }

        return $texts;
    }

    /** Whether the correction can be made now: null, or the error key of the text the reader saw. */
    public static function check(TextCorrection $c, ?string $replacement = null): ?string
    {
        $errors = [];
        foreach (self::texts($c->linkable, (int) $c->page) as [$model, $column, $shown]) {
            $done = self::splice((string) $model->{$column}, $c->quote, $replacement ?? $c->replacement, $c->prefix, $c->suffix);
            if (is_array($done)) {
                return null;
            }
            if ($shown) {
                $errors[] = $done;
            }
        }

        return $errors[0] ?? 'missing';
    }

    /**
     * Puts the correction into every text that holds the piece, each with an «update» of the audit log, and keeps
     * what was changed where, so it can be taken back. Returns the error key when the text the reader saw has it not.
     */
    public static function apply(TextCorrection $c, User $by): ?string
    {
        return DB::transaction(function () use ($c, $by) {
            $applied = [];
            $error = null;
            foreach (self::texts($c->linkable, (int) $c->page) as [$model, $column, $shown]) {
                $done = self::splice((string) $model->{$column}, $c->quote, $c->replacement, $c->prefix, $c->suffix);
                if (! is_array($done)) {
                    if ($shown) {
                        $error ??= $done;
                    }
                    continue;
                }
                $applied[] = self::write($model, $column, $done['text'], $done['start'], $done['old'], $done['new'], $by, $c);
            }
            if (! $applied) {
                return $error ?? 'missing';
            }
            $c->forceFill(['applied' => $applied])->save();

            return null;
        });
    }

    /** Takes an applied correction back, where its words still stand; returns how many texts went back. */
    public static function revert(TextCorrection $c, User $by): int
    {
        return DB::transaction(function () use ($c, $by) {
            $back = 0;
            foreach ((array) $c->applied as $done) {
                $model = $done['type']::find($done['id']);
                if (! $model) {
                    continue;
                }
                $text = (string) $model->{$done['column']};
                $start = (int) $done['start'];
                if (mb_substr($text, $start, mb_strlen($done['new'])) !== $done['new']) {
                    // moved by a later change: only where the words stand once
                    if ($done['new'] === '' || mb_substr_count($text, $done['new']) !== 1) {
                        continue;
                    }
                    $start = mb_strpos($text, $done['new']);
                }
                $restored = mb_substr($text, 0, $start) . $done['old'] . mb_substr($text, $start + mb_strlen($done['new']));
                self::write($model, $done['column'], $restored, $start, $done['new'], $done['old'], $by, $c);
                $back++;
            }

            return $back;
        });
    }

    /** Saves one text, logs it, marks a page as written by hand, and moves the machine links after the change. */
    private static function write(Model $model, string $column, string $text, int $start, string $old, string $new, User $by, TextCorrection $c): array
    {
        $before = $model->{$column};
        $model->{$column} = $text;
        if ($model instanceof SourcePage) {
            $model->edited_at = now();
        }
        if ($model instanceof SourceEntry) {
            // a text corrected by hand: no automatic reading writes over it
            $model->text_status = SourceEntry::TEXT_EDITED;
        }
        $model->save();
        AuditLog::create([
            'user_id' => $by->id,
            'auditable_type' => $model::class,
            'auditable_id' => $model->getKey(),
            'action' => 'update',
            'old_values' => [$column => $before],
            'new_values' => [$column => $text, 'text_correction_id' => $c->id],
            'ip_address' => request()?->ip(),
        ]);
        $shift = mb_strlen($new) - mb_strlen($old);
        if ($model instanceof SourcePage && $shift !== 0 && SourceMentions::hasSpans()) {
            DB::table('source_page_links')->where('source_page_id', $model->id)->whereNotNull('offset')
                ->where('offset', '>=', $start + mb_strlen($old))->update(['offset' => DB::raw('`offset` + ' . $shift)]);
        }

        return ['type' => $model::class, 'id' => $model->getKey(), 'column' => $column, 'start' => $start, 'old' => $old, 'new' => $new];
    }

    /** The text folded as TextAnchor folds it, Noor's mark heads left out, with the place of each letter in the text. */
    private static function folded(string $text): array
    {
        $folded = '';
        $map = [];
        $head = false;
        foreach (mb_str_split($text) as $i => $c) {
            if ($c === "\u{E020}") {
                $head = true;
            } elseif ($c === "\u{E021}") {
                $head = false;
            } elseif (! $head) {
                foreach (mb_str_split(TextAnchor::fold($c)) as $f) {
                    $folded .= $f;
                    $map[] = $i;
                }
            }
        }

        return [$folded, $map];
    }

    private static function space(string $c): bool
    {
        return preg_match('/\s/u', $c) === 1;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    }

    /** The digits of new words as the stored text writes most of its own: Latin, Persian or Arabic. */
    private static function digits(string $words, string $text): string
    {
        $sets = ['0123456789', '۰۱۲۳۴۵۶۷۸۹', '٠١٢٣٤٥٦٧٨٩'];
        $counts = array_map(fn ($s) => preg_match_all('/[' . $s . ']/u', $text), $sets);
        $to = mb_str_split($sets[array_search(max($counts), $counts, true)]);
        foreach ($sets as $set) {
            $words = strtr($words, array_combine(mb_str_split($set), $to));
        }

        return $words;
    }
}
