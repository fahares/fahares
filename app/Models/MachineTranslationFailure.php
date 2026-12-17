<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A text mt:translate could not translate (step 14.709): how many times, and why last. A text that failed MAX_TRIES
 * times is held: the nightly run leaves it alone until its wording changes (a new `source_hash`).
 */
class MachineTranslationFailure extends Model
{
    public const MAX_TRIES = 2;

    protected $guarded = ['id'];
}
