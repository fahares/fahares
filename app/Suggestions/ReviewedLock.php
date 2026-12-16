<?php

namespace App\Suggestions;

use Illuminate\Database\Eloquent\Model;

/**
 * The lock on reviewed corrections in the shared write paths (step 14.679). A column an approved suggestion or a
 * reviewer's direct edit changed (ProtectedColumns) is not changed again by a batch run: moving a copy to another
 * work, folding a record into another, or setting a work's author or a copy's scribe refuses with this exception,
 * and the command's transaction rolls back. On 30 Oct 2026 a corpus fix moved copy 241167 back to the work an
 * approved suggestion had taken it from, because the lock lived only in the commands that asked for it.
 *
 * A reviewer is never refused: a signed-in user (the panel) passes, and so does a command that carries out the
 * user's own decision about those very records, inside asReviewer().
 */
class ReviewedLock
{
    private static int $reviewer = 0;

    /** Runs $work as a reviewer's decision: the lock lets it through. */
    public static function asReviewer(callable $work): mixed
    {
        self::$reviewer++;
        try {
            return $work();
        } finally {
            self::$reviewer--;
        }
    }

    public static function open(): bool
    {
        return self::$reviewer > 0 || auth()->check();
    }

    /**
     * Refuses when a reviewed correction set one of $columns of the record; ['*'] for any of them, or a reviewed
     * change of its child rows (a record about to be removed).
     *
     * @throws ReviewedRecordLocked
     */
    public static function check(Model $record, array $columns, string $what): void
    {
        if (self::open() || ! $record->exists || $columns === []) {
            return;
        }
        $guard = ProtectedColumns::for($record::class, [$record->getKey()], true);
        $locked = $columns === ['*']
            ? $guard->columnsOf((int) $record->getKey())
            : array_values(array_diff($columns, array_keys($guard->strip((int) $record->getKey(), array_fill_keys($columns, null)))));
        if ($locked) {
            throw new ReviewedRecordLocked($record, $locked, $what);
        }
    }
}
