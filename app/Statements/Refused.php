<?php

namespace App\Statements;

use DomainException;

/** The gateway refused a write that the registry does not allow (step 14.794). Nothing was written. */
class Refused extends DomainException
{
}
