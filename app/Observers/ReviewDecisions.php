<?php

namespace App\Observers;

use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\FieldSuggestion;
use App\Models\Note;
use App\Models\PersonPeriod;
use App\Models\PersonReview;
use App\Models\TextCorrection;
use App\Models\TextLink;
use App\Models\WorkEntryLink;
use Illuminate\Database\Eloquent\Model;

/**
 * A reviewer's decision on an item of a review queue, written to the audit log (step 14.611): the rejections and the
 * decisions of the queues that kept their reviewer only in a column of their own, so «فعالیت کاربران» and the audit
 * log show every decision of every reviewer. Only a signed-in user's change is written: a command's or the system's
 * is not a reviewer's decision.
 *
 * Actions: `approve`, `reject`, `decide` (a decision that is neither, as «چند نفرند»), `reopen` (back to the queue).
 * A suggestion's approval is already in the log as its `verify`, and a catalogue match's decisions as its `review`
 * (SourceEntry::review): those are not written again. A merge or a link a queue's approval made keeps its own row
 * beside the decision.
 */
class ReviewDecisions
{
    /**
     * Per model: its status column, the column of the reviewer (null where it has none), and the action of each status.
     * A status not listed (a wait, the submitter's own change, the system's «دیگر وجود ندارد») is not a decision.
     */
    public const MODELS = [
        // approvals are `verify`; a reopen is logged by its own route
        FieldSuggestion::class => ['status', 'reviewed_by', ['rejected' => 'reject']],
        Claim::class => ['status', 'reviewed_by', [Claim::STATUS_ACCEPTED => 'approve', Claim::STATUS_REJECTED => 'reject', Claim::STATUS_CANDIDATE => 'reopen']],
        TextCorrection::class => ['status', 'reviewed_by', ['applied' => 'approve', 'published' => 'approve', 'rejected' => 'reject', 'reverted' => 'reopen']],
        Note::class => ['public_status', 'reviewed_by', ['published' => 'approve', 'rejected' => 'reject']],
        TextLink::class => ['status', 'reviewed_by', ['published' => 'approve', 'rejected' => 'reject']],
        PersonReview::class => ['status', 'decided_by', [
            'linked' => 'approve', 'not_linked' => 'reject', 'merged' => 'approve', 'split' => 'approve',
            'distinct' => 'decide', 'dismissed' => 'decide', 'kept' => 'decide', 'open' => 'reopen',
        ]],
        WorkEntryLink::class => ['link_status', 'decided_by', [WorkEntryLink::LINKED => 'approve', WorkEntryLink::REJECTED => 'reject', WorkEntryLink::PROPOSED => 'reopen']],
        PersonPeriod::class => ['status', null, [PersonPeriod::APPROVED => 'approve', PersonPeriod::REJECTED => 'reject']],
    ];

    /** The notes a reviewer writes beside a decision, kept with it in the log. */
    private const NOTES = ['public_note', 'admin_notes', 'review_note', 'note'];

    public function updated(Model $model): void
    {
        $userId = auth()->id();
        [$statusColumn, $actorColumn, $actions] = self::MODELS[$model::class] ?? [null, null, []];
        if (! $userId || ! $statusColumn || ! $model->wasChanged($statusColumn)) {
            return;
        }
        $action = $actions[$model->{$statusColumn}] ?? null;
        if (! $action) {
            return;
        }
        // A decision names its reviewer; a reopen clears it. Anything else is not this user's decision.
        if ($actorColumn && $action !== 'reopen' && (int) $model->{$actorColumn} !== (int) $userId) {
            return;
        }
        // The opinions of «تصحیح جمعی» settled with their item: the item's decision is the reviewer's, not each of them
        if ($model instanceof FieldSuggestion && ! empty($model->resolution['collective'])) {
            return;
        }

        AuditLog::create([
            'user_id' => $userId,
            'auditable_type' => $model::class,
            'auditable_id' => $model->getKey(),
            'action' => $action,
            'old_values' => [$statusColumn => $model->getOriginal($statusColumn)],
            'new_values' => [$statusColumn => $model->{$statusColumn}] + self::notes($model),
            'ip_address' => request()?->ip(),
        ]);
    }

    private static function notes(Model $model): array
    {
        $notes = [];
        foreach (self::NOTES as $column) {
            if ($model->wasChanged($column) && filled($model->{$column})) {
                $notes[$column] = $model->{$column};
            }
        }

        return $notes;
    }
}
