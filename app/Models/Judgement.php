<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * What a reviewer decided about a statement (backlog item 206; docs/plans/statement-model.md, section 5.6).
 * Append-only: a new decision is a new row, and taking one back is a row that points at it (`undoes_id`). The
 * judgement keeps the attestations the reviewer saw, and after a rebuild it sits on the statement that holds them;
 * when that is not one statement, or the statement is no longer what was judged, it waits for a reviewer
 * (`needs_review`) and is not applied (question 12 of the plan).
 */
class Judgement extends Model
{
    public const ACCEPT = 'accept';

    public const ALTERNATIVE = 'alternative';

    public const REJECT = 'reject';

    /** Among the accepted ones, show this first. */
    public const PREFER = 'prefer';

    public const REOPEN = 'reopen';

    public const VERDICTS = [self::ACCEPT, self::ALTERNATIVE, self::REJECT, self::PREFER, self::REOPEN];

    /** Why a rebuild could not carry the decision over. */
    public const WHY_SPLIT = 'split';

    public const WHY_CONFLICT = 'conflicting verdicts';

    public const WHY_NEW_SUPPORT = 'new support';

    /** The reading the verdict rested on was replaced by a corrected one (`attestations.replaces_id`): nothing stands behind it. */
    public const WHY_WITHDRAWN = 'support withdrawn';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'needs_review' => 'boolean'];
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(Statement::class);
    }

    public function previousStatement(): BelongsTo
    {
        return $this->belongsTo(Statement::class, 'previous_statement_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function undoes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'undoes_id');
    }

    /** The attestations the reviewer saw when deciding. */
    public function attestations(): BelongsToMany
    {
        return $this->belongsToMany(Attestation::class, 'judgement_attestations');
    }

    /** The suggestions this decision answered. */
    public function suggestions(): BelongsToMany
    {
        return $this->belongsToMany(FieldSuggestion::class, 'judgement_suggestions', 'judgement_id', 'suggestion_id');
    }
}
