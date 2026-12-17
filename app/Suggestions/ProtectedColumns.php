<?php

namespace App\Suggestions;

use App\Models\AuditLog;
use Illuminate\Console\Command;

/**
 * Columns changed by reviewed corrections (approved suggestions and reviewers' direct edits),
 * which the corpus sync commands must not overwrite. Corrections live only in this database
 * until they are exported to the corpus, so a sync from the corpus JSON would undo them.
 *
 * The source is the audit log: every applied correction writes a "verify" log with the columns
 * it changed. A correction that was later rolled back stays protected; the sync reports it,
 * which errs on the side of keeping data.
 */
class ProtectedColumns
{
    /** Keys a verify log carries beside the changed columns. */
    private const META_KEYS = ['suggestion_id', 'direct_edit', 'demoted', 'edited_reading', 'promoted', 'updated_at', 'added_contributor', 'removed_name_row', 'added_person_role', 'removed_person_role', 'added_record_relation', 'removed_record_relations', 'removed_relations', 'work_excerpt', 'source_child', 'person_period', 'person_period_change', 'added_text_relation', 'removed_text_relation', 'text_relations', 'corpus_fix', 'followed_person', 'panel', 'collection', 'first_hand', 'term_links', 'excerpts'];

    /**
     * Keys of a verify log that changed a record's child rows rather than a column, by the rows they protect.
     * A sync that writes those rows (e.g. fahares:backfill-work-people) leaves the record's rows alone.
     */
    private const ROW_KEYS = [
        'added_person_role' => 'people',
        'removed_person_role' => 'people',
        'added_contributor' => 'contributors',
        'removed_name_row' => 'contributors',
        'added_record_relation' => 'relations',
    ];

    /** @var array<int, array<string, true>> record id => protected columns */
    private array $columns = [];

    /** @var array<int, array<string, true>> record id => protected kinds of child rows (see ROW_KEYS) */
    private array $rows = [];

    /** @var array<int, string[]> record id => columns a sync left alone */
    private array $skipped = [];

    /** Keys that mark a log with no user as a reviewer's decision all the same (ReviewedLock, fahares:reviewed-drift). */
    public const REVIEWED_KEYS = ['suggestion_id', 'direct_edit', 'review', 'followed_person'];

    /**
     * With $ids, only those records' corrections are read (a page of the panel needs a few, not the whole log). With
     * $reviewedOnly, a log a batch command wrote of its own accord (no user and none of REVIEWED_KEYS) protects nothing.
     */
    public static function for(string $modelClass, ?array $ids = null, bool $reviewedOnly = false): self
    {
        $guard = new self;
        // ...and a copy made in the panel (ManuscriptCreator, backlog item 149): what its maker gave it is no
        // catalogue's text, so its «create» entry protects the columns it lists as a correction would
        AuditLog::where('auditable_type', $modelClass)->whereIn('action', ['verify', 'create'])
            ->when($ids !== null, fn ($q) => $q->whereIn('auditable_id', $ids ?: [0]))
            ->select(['auditable_id', 'action', 'new_values', 'user_id'])
            ->orderBy('id')
            ->each(function (AuditLog $log) use ($guard, $reviewedOnly) {
                if ($log->action === 'create' && empty($log->new_values['panel'])) {
                    return;
                }
                if ($reviewedOnly && $log->user_id === null && ! array_intersect_key((array) $log->new_values, array_flip(self::REVIEWED_KEYS))) {
                    return;
                }
                foreach (array_keys($log->new_values ?? []) as $column) {
                    if (isset(self::ROW_KEYS[$column])) {
                        $guard->rows[$log->auditable_id][self::ROW_KEYS[$column]] = true;
                    }
                    if (! in_array($column, self::META_KEYS, true)) {
                        $guard->columns[$log->auditable_id][$column] = true;
                    }
                }
            });

        return $guard;
    }

    /** The update without the protected columns of that record; the dropped ones are remembered for the report. */
    public function strip(int $id, array $payload): array
    {
        $protected = array_intersect_key($payload, $this->columns[$id] ?? []);
        if ($protected) {
            $this->skipped[$id] = array_merge($this->skipped[$id] ?? [], array_keys($protected));
        }

        return array_diff_key($payload, $protected);
    }

    /** Whether reviewers changed this kind of the record's child rows ('people', 'contributors', 'relations'); the skip is remembered for the report. */
    public function protectsRows(int $id, string $kind): bool
    {
        if (empty($this->rows[$id][$kind])) {
            return false;
        }
        $this->skipped[$id] = array_merge($this->skipped[$id] ?? [], ["@{$kind}"]);

        return true;
    }

    /** Every column and kind of child rows ('@people', …) reviewers changed on the record (ReviewedLock). */
    public function columnsOf(int $id): array
    {
        return [...array_keys($this->columns[$id] ?? []), ...array_map(fn ($kind) => "@{$kind}", array_keys($this->rows[$id] ?? []))];
    }

    public function isEmpty(): bool
    {
        return $this->columns === [] && $this->rows === [];
    }

    /** @return array<int, string[]> */
    public function skipped(): array
    {
        return array_map(fn ($cols) => array_values(array_unique($cols)), $this->skipped);
    }

    /** Lines for a command's output: one per record whose corrected columns were kept. */
    public function report(string $label): array
    {
        $lines = [];
        foreach ($this->skipped() as $id => $columns) {
            $lines[] = "{$label} #{$id}: " . implode(', ', $columns);
        }

        return $lines;
    }

    /** Tells the operator which corrected columns the sync kept, so they can be checked against the corpus. */
    public function printTo(Command $command, string $label): void
    {
        $lines = $this->report($label);
        if (! $lines) {
            return;
        }
        $command->warn(count($lines) . " record(s) have reviewed corrections; these columns were kept instead of being overwritten from the corpus:");
        foreach (array_slice($lines, 0, 50) as $line) {
            $command->line('  ' . $line);
        }
        if (count($lines) > 50) {
            $command->line('  … and ' . (count($lines) - 50) . ' more');
        }
    }
}
