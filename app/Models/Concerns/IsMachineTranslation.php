<?php

namespace App\Models\Concerns;

/**
 * What the rows of `machine_translations` and `machine_text_translations` share (steps 14.664 and 14.666): the origin
 * of the text and whether a person has read it.
 */
trait IsMachineTranslation
{
    /** Written by a language model and read by no one */
    public const ORIGIN_MACHINE = 'machine';

    /** Written or corrected by a person: no run of a model replaces it */
    public const ORIGIN_EDITED = 'edited';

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
