<?php

namespace App\Models;

use App\Models\Concerns\IsMachineTranslation;
use Illuminate\Database\Eloquent\Model;

/**
 * A text in another language, kept by the text itself (`source_hash`) and not by a record (step 14.666,
 * App\Support\MachineTranslations::texts()): the notes of a copy, which the same words repeat on many copies.
 */
class MachineTextTranslation extends Model
{
    use IsMachineTranslation;

    protected $guarded = ['id'];
}
