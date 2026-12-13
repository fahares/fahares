<?php

namespace App\Models;

use App\Models\Concerns\IsMachineTranslation;
use Illuminate\Database\Eloquent\Model;

/**
 * A record's long text in another language (step 14.664, App\Support\MachineTranslations): written by a language
 * model, or by a person after it. It belongs to one wording of the text, `source_hash`.
 */
class MachineTranslation extends Model
{
    use IsMachineTranslation;

    protected $guarded = ['id'];
}
