<?php

namespace App\Statements;

use App\Models\AuditLog;
use App\Models\Entity;
use App\Models\Manuscript;
use App\Models\Property;
use App\Statements\Readers\ReviewedFill;
use App\Statements\Readers\ScribeDecisions;

/**
 * A reviewer's decision about a copy's scribe reaches the statements in the same request (backlog item 206, step 7 of
 * docs/plans/statement-model-phase2.md, step 14.873). Today's writers (an approved suggestion, a direct edit, setting
 * or adding a scribe) write the record's columns and a «verify» entry of the audit log; that entry is what the
 * statement model reads a decision from (`ScribeDecisions`). So the moment such an entry is written the copy's decisions
 * are read (`ReviewedFill::decisions`) and the copy is refreshed, instead of waiting for the nightly sweep. The entry of
 * a rollback (`rollback_verify`) does the same: the decision it names is no decision any more (step 14.878).
 *
 * While the scribe is at the stage «shadow» this only keeps the statements current: the columns are the writer's, and
 * a failure here is reported and never fails the reviewer's request. At the stage «live» the refresh lays the
 * statements out in the columns (`Projector::write`), so the page shows what the statements say at once; there a
 * failure is the request's failure, and its transaction rolls back.
 */
final class Decided
{
    private static bool $busy = false;

    /** Called for every audit log entry that is written (AppServiceProvider). */
    public static function logged(AuditLog $log): void
    {
        if ($log->auditable_type !== Manuscript::class || ! in_array($log->action, ['verify', 'rollback_verify'], true) || ! $log->auditable_id) {
            return;
        }
        $new = (array) $log->new_values;
        if ($log->user_id === null && empty($new['direct_edit'])) {
            return;
        }
        // a decision holds the columns it changed in its old values; its rollback holds them in the new ones
        if (! array_intersect_key((array) ($log->action === 'verify' ? $log->old_values : $log->new_values), array_flip(ScribeDecisions::COLUMNS))) {
            return;
        }
        self::copy((int) $log->auditable_id);
    }

    /**
     * Other code wrote these copies' scribe columns just now (a split of a person and its undo, step 14.890): the columns
     * are read as the record's saying and the copies are refreshed in the same request.
     *
     * @param  iterable<int>  $ids
     * @param  ?int  $fromPerson  the person these copies were split from, and
     * @param  ?int  $toPerson  the one they went to
     */
    public static function written(iterable $ids, ?int $fromPerson = null, ?int $toPerson = null): void
    {
        if (self::$busy || Registry::stage('scribe') === PropertyDefinition::STAGE_LEGACY || ! Property::query()->where('key', 'scribe')->exists()) {
            return;
        }
        $live = Registry::live('scribe');
        self::$busy = true;
        try {
            $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()->values()->all();
            // a split: what was said of these copies with the old person as the value names the new one
            $from = $fromPerson ? Entity::query()->where('type', Entity::PERSON)->where('record_id', $fromPerson)->first() : null;
            if ($from && $toPerson && ($to = \App\Models\Person::query()->find($toPerson))) {
                (new Gateway())->valueSplit($from, Entity::for($to), $ids);
            }
            (new \App\Statements\Readers\RecordFill())->scribes($ids);
            foreach (Manuscript::query()->whereIn('id', $ids)->get() as $copy) {
                (new Refresh())->entity(Entity::for($copy));
            }
        } catch (\Throwable $e) {
            if ($live) {
                throw $e;
            }
            report($e);
        } finally {
            self::$busy = false;
        }
    }

    /** A suggestion about a copy's scribe was decided, or its standing changed (AppServiceProvider): the copy is read now. */
    public static function suggestion(\App\Models\FieldSuggestion $suggestion): void
    {
        if ($suggestion->suggestable_type === Manuscript::class && $suggestion->field_name === 'scribe_name' && $suggestion->suggestable_id
            && ($suggestion->wasChanged('standing') || $suggestion->wasChanged('status'))) {
            self::copy((int) $suggestion->suggestable_id);
        }
    }

    /** The copy's decisions about its scribe are read into the statements now, and the copy is refreshed. */
    public static function copy(int $id): void
    {
        // the refresh of a live property writes an audit entry of its own: it is no decision
        if (self::$busy || Registry::stage('scribe') === PropertyDefinition::STAGE_LEGACY) {
            return;
        }
        $live = Registry::live('scribe');
        self::$busy = true;
        try {
            if (! Property::query()->where('key', 'scribe')->exists() || ! ($copy = Manuscript::query()->find($id))) {
                return;
            }
            $tally = (new ReviewedFill())->decisions(ids: [$id]);
            // and the suggestions kept as «قول دیگر» beside the record's value (step 14.906)
            $tally['refused'] += (new ReviewedFill())->readings(ids: [$id])['refused'];
            if ($live && $tally['refused'] !== []) {
                throw new Refused(implode('; ', $tally['refused']));
            }
            (new Refresh())->entity(Entity::for($copy));
        } catch (\Throwable $e) {
            if ($live) {
                throw $e;
            }
            report($e);
        } finally {
            self::$busy = false;
        }
    }
}
