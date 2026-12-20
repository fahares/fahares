<?php

namespace App\Statements;

/**
 * What two values of one property are to each other (docs/plans/statement-model.md, section 5.1). Only `Same` puts
 * two attestations behind one statement. `Compatible` values stay two statements that may be one fact (a short form
 * of a name and its long form): they are not a disagreement, and a reviewer or a later link may join them.
 */
enum Comparison: string
{
    case Same = 'same';

    case Compatible = 'compatible';

    case Incompatible = 'incompatible';
}
