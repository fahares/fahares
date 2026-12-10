<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Observers\ReviewDecisions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The decisions made before the audit log held them (step 14.611): each item of a review queue that a reviewer
 * decided, with its reviewer and time, gets the log row ReviewDecisions now writes (marked `backfilled`). An item
 * that already has a row of that action is left alone, so a second run adds nothing.
 */
class BackfillReviewDecisionsCommand extends Command
{
    protected $signature = 'audit:backfill-review-decisions {--dry-run : Count without writing}';

    protected $description = 'Write the review decisions made before step 14.611 to the audit log';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $total = 0;
        foreach (ReviewDecisions::MODELS as $class => [$statusColumn, $actorColumn, $actions]) {
            if (! $actorColumn) {
                continue; // no reviewer was kept: nothing to tell whose decision it was
            }
            $model = new $class;
            if (! \Illuminate\Support\Facades\Schema::hasTable($model->getTable())) {
                continue; // a queue whose table this database does not have yet
            }
            $atColumn = $actorColumn === 'decided_by' ? 'decided_at' : 'reviewed_at';
            // a reopen leaves no trace on the item; only the decisions it still holds
            $decisions = array_filter($actions, fn ($action) => $action !== 'reopen');

            foreach ($decisions as $status => $action) {
                $query = DB::table($model->getTable())
                    ->where($statusColumn, $status)
                    ->whereNotNull($actorColumn)
                    ->whereNotExists(fn ($q) => $q->from('audit_logs')
                        ->where('audit_logs.auditable_type', $class)
                        ->whereColumn('audit_logs.auditable_id', $model->getTable() . '.' . $model->getKeyName())
                        ->where('audit_logs.action', $action));
                if ($class === FieldSuggestion::class) {
                    // the opinions settled with their item in «تصحیح جمعی» are not a reviewer's own decision
                    $query->where(fn ($q) => $q->whereNull('resolution')->orWhereNull('resolution->collective'));
                }

                $count = 0;
                // by id, not by offset: each chunk written leaves the query, and an offset would skip the next ones
                $key = $model->getTable() . '.' . $model->getKeyName();
                $query->select([$key . ' as id', $actorColumn . ' as actor', $atColumn . ' as at'])
                    ->chunkById(500, function ($rows) use ($class, $statusColumn, $status, $action, $dry, &$count) {
                        $count += $rows->count();
                        if ($dry) {
                            return;
                        }
                        AuditLog::withoutEvents(fn () => AuditLog::insert($rows->map(fn ($r) => [
                            'user_id' => $r->actor,
                            'auditable_type' => $class,
                            'auditable_id' => $r->id,
                            'action' => $action,
                            'old_values' => null,
                            'new_values' => json_encode([$statusColumn => $status, 'backfilled' => true]),
                            'ip_address' => null,
                            'created_at' => $r->at ?? now(),
                        ])->all()));
                    }, $key, 'id');
                if ($count) {
                    $this->line(sprintf('%s %s → %s: %d', class_basename($class), $status, $action, $count));
                }
                $total += $count;
            }
        }
        $this->info(($dry ? 'Would write ' : 'Wrote ') . $total . ' decisions.');

        return self::SUCCESS;
    }
}
