<?php

namespace App\Statements\Readers;

use App\Models\Manuscript;
use Illuminate\Support\Facades\DB;

/**
 * What reviewers decided about a copy's scribe before the statement model, read from the audit log (backlog item 206,
 * step 14.804): an approved suggestion, a direct edit in the panel, or a command that carried out the user's own
 * decision (`direct_edit`). A name that only followed its person's new name (`followed_person`) is no decision, and
 * neither is a decision that was rolled back since.
 *
 * After such a decision the record's column is the reviewer's saying, not the source's: the source said what the
 * column held before the first of them.
 */
final class ScribeDecisions
{
    public const COLUMNS = ['scribe_id', 'scribe_name', 'is_bika', 'scribe_certainty', 'scribe_hedge_raw'];

    /**
     * @param  list<int>|null  $ids  manuscripts; null for every copy with a decision
     * @return array<int, array{before: array<string, mixed>, user_id: ?int, suggestion_id: ?int, decided_at: string, why: ?string}>
     */
    public static function of(?array $ids = null): array
    {
        $logs = DB::table('audit_logs')->where('auditable_type', Manuscript::class)->where('action', 'verify')
            ->when($ids !== null, fn ($q) => $q->whereIn('auditable_id', $ids))
            ->where(fn ($q) => $q->whereNotNull('user_id')->orWhere('new_values', 'like', '%"direct_edit":true%'))
            ->where(fn ($q) => $q->where('old_values', 'like', '%"scribe_%')->orWhere('old_values', 'like', '%"is_bika"%'))
            ->orderBy('id')->get(['id', 'auditable_id', 'user_id', 'old_values', 'new_values', 'created_at']);
        // a decision that was rolled back in the panel is no decision (step 14.878): its «rollback_verify» entry names it
        $rolledBack = $logs->isEmpty() ? [] : DB::table('audit_logs')->where('auditable_type', Manuscript::class)->where('action', 'rollback_verify')
            ->whereIn('auditable_id', $logs->pluck('auditable_id')->unique()->all())->pluck('old_values')
            ->map(fn ($old) => (int) ((json_decode((string) $old, true) ?: [])['rolled_back_log_id'] ?? 0))->filter()->flip()->all();

        $decisions = [];
        foreach ($logs as $log) {
            $old = array_intersect_key(json_decode((string) $log->old_values, true) ?: [], array_flip(self::COLUMNS));
            $new = json_decode((string) $log->new_values, true) ?: [];
            if ($old === [] || isset($rolledBack[$log->id])) {
                continue;
            }
            $one = $decisions[$log->auditable_id] ?? ['before' => []];
            // the first decision that touched a column holds what the source's reading was
            $one['before'] += $old;
            $decisions[$log->auditable_id] = ['before' => $one['before'], 'user_id' => $log->user_id,
                'suggestion_id' => isset($new['suggestion_id']) ? (int) $new['suggestion_id'] : null,
                'decided_at' => (string) $log->created_at, 'why' => isset($new['why']) ? (string) $new['why'] : null];
        }

        return $decisions;
    }
}
