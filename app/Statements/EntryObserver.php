<?php

namespace App\Statements;

use App\Models\SourceEntry;

/**
 * Tells the statement model of a change to a source's entry that changes what its attestations are about or how
 * they rank (step 14.799): the record it is tied to, the tie's status and origin, its source. These are written by
 * today's code, outside the gateway.
 */
class EntryObserver
{
    /** The columns the statement model reads of an entry. */
    private const READ = ['citable_type', 'citable_id', 'status', 'origin', 'source_id'];

    public function updated(SourceEntry $entry): void
    {
        if (! $entry->wasChanged(self::READ)) {
            return;
        }
        app(Gateway::class)->entryChanged($entry, [
            [$entry->getOriginal('citable_type'), $entry->getOriginal('citable_id')],
            [$entry->citable_type, $entry->citable_id],
        ]);
    }

    public function deleting(SourceEntry $entry): void
    {
        app(Gateway::class)->entryDeleting($entry);
    }
}
