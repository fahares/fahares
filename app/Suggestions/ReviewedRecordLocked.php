<?php

namespace App\Suggestions;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/** A batch run tried to change what a reviewer decided (ReviewedLock). */
class ReviewedRecordLocked extends RuntimeException
{
    public function __construct(public readonly Model $record, public readonly array $columns, string $what)
    {
        parent::__construct(sprintf('%s #%d: %s would change reviewed corrections (%s); a reviewer decides this.',
            class_basename($record), $record->getKey(), $what, implode(', ', $columns)));
    }
}
