<?php

namespace App\Statements\Checks;

/**
 * One sign that a property's value on a record may be wrong, or that its sources disagree in a way no rule settles
 * (backlog item 206, step 14.821; docs/plans/statement-model-phase2.md, «بی‌کا در برابر کاتب»). A check only points:
 * it changes nothing, and what it finds is a reviewer's to decide (accept, keep as another saying, reject).
 *
 * The date of the copy against the scribe's lifetime is one such sign; others are added as classes of their own and
 * listed in Checks::FOR (the user, 4 Dey 1405: «چه بسا از موارد اطلاعاتی دیگری نیز بتوان استفاده کرد»).
 */
interface Check
{
    /** A short key, the name of the check in the list and in --check. */
    public function key(): string;

    /**
     * @return iterable<array{record: int, why: string, fa?: string}> the records it points at, with what it saw (and the
     *     same for the panel's page, in Persian), in id order
     */
    public function find(): iterable;
}
