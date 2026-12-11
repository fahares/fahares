<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A record's long text in another language (step 14.664, App\Support\MachineTranslations): written by a language
 * model, or by a person after it. It belongs to one wording of the text, `source_hash`.
 */
class MachineTranslation extends Model
{
    /** Written by a language model and read by no one */
    public const ORIGIN_MACHINE = 'machine';

    /** Written or corrected by a person: no run of a model replaces it */
    public const ORIGIN_EDITED = 'edited';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    /** Whether a person has written or read it */
    public function isReviewed(): bool
    {
        return $this->origin === self::ORIGIN_EDITED || $this->reviewed_at !== null;
    }
}
