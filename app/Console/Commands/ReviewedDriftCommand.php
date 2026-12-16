<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Suggestions\ProtectedColumns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The reviewed corrections whose value is no longer in the record (step 14.679). A reviewed correction is a «verify»
 * or «update» log of a copy, work or person written by a reviewer, or carrying an approved suggestion, a direct edit,
 * a review answer or a person's renaming followed to their works; its last value of each column is compared with the
 * column as it is now. A correction later rolled back is left out.
 *
 * A batch command can undo a correction without a word: ProtectedColumns guards only the commands that ask it, and a
 * command that writes with DB::table may leave no log at all (fahares:fill-death-years gave person 6637 back the
 * death year two approved suggestions had taken away). Run this after a batch command; it writes nothing, and exits
 * 1 when a value differs, so the run's operator sees it at once. Restoring a value is a reviewer's decision.
 */
class ReviewedDriftCommand extends Command
{
    protected $signature = 'fahares:reviewed-drift
        {--type=* : manuscript, work or person (default: all three)}';

    protected $description = 'List reviewed corrections whose value the record no longer holds (read-only)';

    /** The record types, by the option's word. */
    private const TYPES = ['manuscript' => Manuscript::class, 'work' => Work::class, 'person' => Person::class];

    /** Columns compared in no case: timestamps, and those the save hooks or the data's own moves rewrite in form. */
    private const SKIP = ['id', 'created_at', 'updated_at', 'metadata', 'shelfmark_key', 'collection_key', 'normalized_name', 'search_text'];

    public function handle(): int
    {
        $types = $this->option('type') ?: array_keys(self::TYPES);
        $rows = [];
        foreach ($types as $word) {
            $class = self::TYPES[$word] ?? null;
            if (! $class) {
                $this->error("Unknown type «{$word}»: manuscript, work or person.");

                return self::INVALID;
            }
            foreach ($this->drift($class) as $row) {
                $rows[] = [$word, ...$row];
            }
        }
        if (! $rows) {
            $this->info('Every reviewed correction still holds.');

            return self::SUCCESS;
        }
        $this->warn(count($rows) . ' reviewed value(s) differ from the record:');
        $this->table(['type', 'id', 'column', 'reviewed', 'now', 'log', 'suggestion'], $rows);

        return self::FAILURE;
    }

    /** @return list<array{0: int, 1: string, 2: string, 3: string, 4: int, 5: ?int}> */
    private function drift(string $class): array
    {
        $table = (new $class)->getTable();
        $columns = array_flip(array_diff(DB::getSchemaBuilder()->getColumnListing($table), self::SKIP));
        $rolledBack = AuditLog::where('auditable_type', $class)->where('action', 'rollback_verify')->pluck('old_values')
            ->map(fn ($old) => $old['rolled_back_log_id'] ?? null)->filter()->flip();

        /** @var array<int, array<string, array{value: mixed, log: int, suggestion: ?int}>> $expected */
        $expected = [];
        AuditLog::where('auditable_type', $class)->whereIn('action', ['verify', 'update'])
            // the reviewed logs only, in the query: the batch commands' logs are many
            ->where(fn ($q) => $q->whereNotNull('user_id')
                ->orWhereRaw("JSON_CONTAINS_PATH(new_values, 'one', '$." . implode("', '$.", ProtectedColumns::REVIEWED_KEYS) . "')"))
            ->select(['id', 'user_id', 'auditable_id', 'new_values'])->orderBy('id')
            ->each(function (AuditLog $log) use (&$expected, $columns, $rolledBack) {
                $new = $log->new_values;
                if (! is_array($new) || isset($rolledBack[$log->id])) {
                    return;
                }
                if ($log->user_id === null && ! array_intersect_key($new, array_flip(ProtectedColumns::REVIEWED_KEYS))) {
                    return;
                }
                foreach (array_intersect_key($new, $columns) as $column => $value) {
                    $expected[$log->auditable_id][$column] = ['value' => $value, 'log' => $log->id, 'suggestion' => $new['suggestion_id'] ?? null];
                }
            });

        $drift = [];
        foreach (array_chunk(array_keys($expected), 1000) as $ids) {
            $wanted = array_keys(array_merge(...array_map(fn ($id) => $expected[$id], $ids)));
            foreach (DB::table($table)->whereIn('id', $ids)->get(['id', ...$wanted]) as $record) {
                foreach ($expected[$record->id] as $column => $was) {
                    if (self::norm($was['value']) != self::norm($record->$column)) {
                        $drift[] = [$record->id, $column, self::show($was['value']), self::show($record->$column), $was['log'], $was['suggestion']];
                    }
                }
            }
        }

        return $drift;
    }

    /** A value as both sides hold it: JSON text as its data, numbers and booleans as one string, text trimmed. */
    private static function norm(mixed $value): mixed
    {
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
            if (str_starts_with($value, '[') || str_starts_with($value, '{')) {
                $data = json_decode($value, true);

                return json_last_error() === JSON_ERROR_NONE ? $data : $value;
            }

            return is_numeric($value) ? (string) (0 + $value) : $value;
        }
        if (is_bool($value) || is_int($value) || is_float($value)) {
            return (string) (0 + $value);
        }

        return $value;
    }

    private static function show(mixed $value): string
    {
        $text = is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value, JSON_UNESCAPED_UNICODE);

        return mb_strimwidth($text, 0, 60, '…');
    }
}
