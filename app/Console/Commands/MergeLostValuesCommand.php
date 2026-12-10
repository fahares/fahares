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

/**
 * The values past merges left behind (backlog item 100): each merge log keeps a snapshot of the removed record, so
 * the comparison a merge now shows (MergeComparison::rows) is drawn again between that snapshot and the kept record
 * as it stands. What the kept record still lacks, or gives otherwise without the removed record's value standing as
 * an alternative reading, is listed for review. Reads only.
 */
class MergeLostValuesCommand extends Command
{
    protected $signature = 'merges:lost-values
        {--type= : person, manuscript, library or work (default: all)}
        {--since= : only merges logged from this date (Y-m-d)}
        {--csv= : write the list to this file instead of the screen}
        {--limit=0 : stop after this many merges}';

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
        $counts = ['merges' => 0, 'gone' => 0, 'kept' => 0, 'empty' => 0, 'conflict' => 0];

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

            foreach (MergeComparison::rows($source, $target) as $row) {
                // names, flags and lists are carried by the merge itself or combined; a note kept both ways
                // and a person's transliteration goes with the removed name, which became another name
                if (in_array($row['kind'], ['name', 'flag', 'list', 'map'], true) || ($source instanceof Person && $row['key'] === 'transliteration')) {
                    continue;
                }
                $empty = ($row['default'] ?? null) === MergeComparison::TAKE;
                if (! $empty && $this->standsAsReading($target, $row)) {
                    $counts['kept']++;

                    continue;
                }
                $counts[$empty ? 'empty' : 'conflict']++;
                $lines[] = [
                    $log->id, $log->created_at?->format('Y-m-d'), class_basename($target), $target->getKey(), $snapshot['id'] ?? '',
                    $row['key'], $empty ? 'empty' : 'conflict', $this->shown($row['target']), $this->shown($row['source']),
                ];
            }
        }

        $header = ['log', 'date', 'type', 'kept_id', 'removed_id', 'field', 'kind', 'kept_value', 'removed_value'];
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

        return self::SUCCESS;
    }

    /** Whether the removed record's value already stands as an alternative reading of the kept one */
    private function standsAsReading($target, array $row): bool
    {
        $want = TextAnchor::fold($this->shown($row['source']));

        return FieldSuggestion::where('suggestable_type', $target::class)->where('suggestable_id', $target->getKey())
            ->where('field_name', $row['key'])->where('status', 'approved')->pluck('suggested_value')
            ->contains(fn ($value) => TextAnchor::fold((string) $value) === $want);
    }

    private function shown(mixed $value): string
    {
        return is_array($value) ? implode(' | ', array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v, $value)) : (string) $value;
    }
}
