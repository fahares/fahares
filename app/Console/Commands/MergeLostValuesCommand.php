<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Suggestions\MergeComparison;
use App\Support\TextAnchor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The values past merges left behind (backlog item 100): each merge log keeps a snapshot of the removed record, so
 * the comparison a merge now shows (MergeComparison::rows) is drawn again between that snapshot and the kept record
 * as it stands. What the kept record still lacks, or gives otherwise without the removed record's value standing as
 * an alternative reading, is listed for review.
 *
 * With --apply, today's merge defaults are applied to them: an empty field of the kept record is filled from the
 * removed one, and a value given otherwise becomes an alternative reading (قول دیگر) of the kept record, citing the
 * removed one (a note is kept both ways, one after the other). A value whose field takes no reading stays as it is.
 * Each kept record changed gets an audit log entry (reason merges:lost-values) that names the merge log.
 *
 * With --queue, a person merge whose two records give dates no one person can have (death years more than 15 years
 * apart, or a century the other's death year is not in) goes to the panel's «رکوردهای قاطی‌شده» queue, where the merge
 * is rolled back if they are two people (PersonReviewController::unmerge).
 */
class MergeLostValuesCommand extends Command
{
    protected $signature = 'merges:lost-values
        {--type= : person, manuscript, library or work (default: all)}
        {--since= : only merges logged from this date (Y-m-d)}
        {--csv= : write the list to this file instead of the screen}
        {--limit=0 : stop after this many merges}
        {--apply : fill the empty fields and record the differing values as alternative readings}
        {--queue : queue the person merges whose dates cannot be one person\'s, to be rolled back from the panel}';

    protected $description = 'Lists the field values past merges dropped, for review (backlog item 100)';

    private const TYPES = ['person' => Person::class, 'manuscript' => Manuscript::class, 'library' => Library::class, 'work' => Work::class];

    public function handle(): int
    {
        $types = $this->option('type') ? [self::TYPES[$this->option('type')] ?? null] : array_values(self::TYPES);
        if (in_array(null, $types, true)) {
            $this->error('type must be one of: ' . implode(', ', array_keys(self::TYPES)));

            return self::INVALID;
        }

        $query = AuditLog::where('action', 'merge')->whereIn('auditable_type', $types)->orderBy('id');
        if ($since = $this->option('since')) {
            $query->where('created_at', '>=', $since);
        }
        $limit = (int) $this->option('limit');
        $lines = [];
        $counts = ['merges' => 0, 'gone' => 0, 'kept' => 0, 'empty' => 0, 'conflict' => 0, 'filled' => 0, 'readings' => 0, 'left' => 0];
        $apply = (bool) $this->option('apply');
        $suspects = [];

        foreach ($query->lazyById(200) as $log) {
            if ($limit && $counts['merges'] >= $limit) {
                break;
            }
            $counts['merges']++;
            $snapshot = $log->old_values['source_snapshot'] ?? null;
            $target = $log->auditable_type::find($log->auditable_id);
            if (! is_array($snapshot) || ! $target) {
                $counts['gone']++;

                continue;
            }
            $source = new ($log->auditable_type);
            $source->setRawAttributes($snapshot);
            $choices = [];

            foreach (MergeComparison::rows($source, $target) as $row) {
                $choices[$row['key']] = MergeComparison::KEEP;
                // names, flags and lists are carried by the merge itself or combined; a note kept both ways
                // and a person's transliteration goes with the removed name, which became another name, as a library's
                // full name became one of its other names (LibraryMerger)
                if (in_array($row['kind'], ['name', 'flag', 'list', 'map'], true) || ($source instanceof Person && $row['key'] === 'transliteration')
                    || ($source instanceof Library && $row['key'] === 'full_name')) {
                    continue;
                }
                // the middle of a century an import once set as a death year is none (Person::isNoDeathYear, step 14.213)
                // and so is the Gregorian year made from it
                if ($source instanceof Person && in_array($row['key'], ['death_year_hijri', 'death_year_gregorian'], true) && $source->death_year_hijri
                    && (Person::isNoDeathYear($source->life_dates_raw, (int) $source->death_year_hijri) || Person::isNoDeathYear($target->life_dates_raw, (int) $source->death_year_hijri))) {
                    continue;
                }
                $empty = ($row['default'] ?? null) === MergeComparison::TAKE;
                if (! $empty && $source instanceof Person && ($why = self::apart($row['key'], $this->shown($row['target']), $this->shown($row['source'])))) {
                    $suspects[$log->id] = ['log' => $log, 'kept' => $target->getKey(), 'removed' => $source->getKey(), 'why' => array_merge($suspects[$log->id]['why'] ?? [], [$why])];
                }
                // two spellings of one value, apart only in spacing or digits, are no other reading
                if (! $empty && $this->bare($this->shown($row['source'])) === $this->bare($this->shown($row['target']))) {
                    continue;
                }
                if (! $empty && $this->standsAsReading($target, $row)) {
                    $counts['kept']++;

                    continue;
                }
                $counts[$empty ? 'empty' : 'conflict']++;
                // what --apply does with it: the default of a merge today, unless that default drops it
                $done = in_array($row['default'], [MergeComparison::TAKE, MergeComparison::READING, MergeComparison::BOTH], true) ? $row['default'] : null;
                if ($done) {
                    $choices[$row['key']] = $done;
                }
                $counts[$done === null ? 'left' : ($done === MergeComparison::READING ? 'readings' : 'filled')]++;
                $lines[] = [
                    $log->id, $log->created_at?->format('Y-m-d'), class_basename($target), $target->getKey(), $snapshot['id'] ?? '',
                    $row['key'], $empty ? 'empty' : 'conflict', $this->shown($row['target']), $this->shown($row['source']),
                    ['target' => 'none', MergeComparison::TAKE => 'fill', MergeComparison::READING => 'reading', MergeComparison::BOTH => 'join'][$done ?? 'target'],
                ];
            }
            if ($apply && array_diff($choices, [MergeComparison::KEEP])) {
                $this->restore($log, $source, $target, $choices);
            }
        }

        if ($this->option('queue')) {
            $queued = 0;
            foreach ($suspects as $logId => $s) {
                $key = \App\Services\PersonReviewQueue::JUDGED . 'merge:' . $logId;
                if (! \App\Models\PersonReview::where('key', $key)->exists()) {
                    \App\Models\PersonReview::create(['type' => 'mixed', 'key' => $key, 'person_ids' => [(int) $s['kept']], 'status' => 'open',
                        'reason' => 'merge #' . $logId, 'suggestion' => ['source' => 'merges:lost-values', 'merge_log_id' => $logId,
                            'removed_id' => $s['removed'], 'comment' => 'دو رکورد ادغام‌شده با هم نمی‌خوانند: ' . implode('؛ ', array_unique($s['why']))]]);
                    $queued++;
                }
            }
            $this->line(sprintf('%d merges whose dates cannot be one person\'s; %d queued.', count($suspects), $queued));
        }

        $header = ['log', 'date', 'type', 'kept_id', 'removed_id', 'field', 'kind', 'kept_value', 'removed_value', $apply ? 'done' : 'would'];
        if ($path = $this->option('csv')) {
            $out = fopen($path, 'w');
            fputcsv($out, $header);
            foreach ($lines as $line) {
                fputcsv($out, $line);
            }
            fclose($out);
            $this->line("Wrote {$path}");
        } else {
            $this->table($header, array_map(fn ($l) => array_map(fn ($v) => mb_strimwidth((string) $v, 0, 60, '…'), $l), $lines));
        }
        $this->line(sprintf('%d merges read (%d whose kept or removed record is gone); %d values kept as readings; dropped: %d where the kept record is empty, %d that differ.',
            $counts['merges'], $counts['gone'], $counts['kept'], $counts['empty'], $counts['conflict']));
        $this->line(sprintf('%s: %d filled or joined, %d as alternative readings, %d left (the field takes no reading).',
            $apply ? 'Applied' : 'With --apply', $counts['filled'], $counts['readings'], $counts['left']));

        return self::SUCCESS;
    }

    /** Writes the choices onto the kept record, with its audit log entry */
    private function restore(AuditLog $log, $source, $target, array $choices): void
    {
        DB::transaction(function () use ($log, $source, $target, $choices) {
            $result = MergeComparison::apply($source, $target, $choices);
            if ($result['after']) {
                $target->save();
            }
            AuditLog::create([
                'user_id' => null,
                'auditable_type' => $target::class,
                'auditable_id' => $target->getKey(),
                'action' => 'update',
                'old_values' => $result['before'],
                'new_values' => $result['after'] + ['reason' => 'merges:lost-values', 'merge_log_id' => $log->id,
                    'removed_id' => $source->getKey(), 'reading_ids' => $result['reading_ids']],
            ]);
        });
    }

    /** Whether the removed record's value already stands as an alternative reading of the kept one */
    private function standsAsReading($target, array $row): bool
    {
        $want = TextAnchor::fold($this->shown($row['source']));

        return FieldSuggestion::where('suggestable_type', $target::class)->where('suggestable_id', $target->getKey())
            ->where('field_name', $row['key'])->where('status', 'approved')->pluck('suggested_value')
            ->contains(fn ($value) => TextAnchor::fold((string) $value) === $want);
    }

    /** Why two values of a person's dates cannot be one person's, or null */
    public static function apart(string $field, string $kept, string $removed): ?string
    {
        $digits = fn (string $v) => strtr($v, array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), range(0, 9)));
        [$a, $b] = [$digits($kept), $digits($removed)];
        if (in_array($field, ['death_year_hijri', 'death_year_gregorian'], true) && is_numeric($a) && is_numeric($b) && abs((int) $a - (int) $b) > 15) {
            return 'وفات ' . \App\Support\Fa::digits($a) . ' در برابر ' . \App\Support\Fa::digits($b) . ($field === 'death_year_gregorian' ? ' م' : '');
        }
        if ($field === 'century_hijri' && is_numeric($a) && is_numeric($b) && $a !== $b) {
            return 'سدۀ ' . \App\Support\Fa::digits($a) . ' در برابر ' . \App\Support\Fa::digits($b);
        }
        if ($field !== 'life_dates_raw' || ! str_contains($a, 'ق') || ! str_contains($b, 'ق')) {
            return null;
        }
        $parse = function (string $v) {
            $century = preg_match('/(?:ق|قرن)\s*(\d{1,2})(?!\d)/u', $v, $m) ? (int) $m[1] : null;
            $rest = $century ? preg_replace('/(?:ق|قرن)\s*\d{1,2}(?!\d)/u', '', $v) : $v;
            preg_match_all('/\d{2,4}/', $rest, $years);

            return ['century' => $century, 'death' => $years[0] ? (int) end($years[0]) : null];
        };
        [$p, $q] = [$parse($a), $parse($b)];
        $apart = ($p['death'] && $q['death'] && abs($p['death'] - $q['death']) > 15)
            || ($p['century'] && $q['death'] && (int) ceil($q['death'] / 100) !== $p['century'])
            || ($q['century'] && $p['death'] && (int) ceil($p['death'] / 100) !== $q['century']);

        return $apart ? '«' . $kept . '» در برابر «' . $removed . '»' : null;
    }

    private function bare(string $value): string
    {
        return preg_replace('/[\s\x{200C}\-–—]+/u', '', \App\Support\Fa::digits(TextAnchor::fold($value)));
    }

    private function shown(mixed $value): string
    {
        return is_array($value) ? implode(' | ', array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v, $value)) : (string) $value;
    }
}
