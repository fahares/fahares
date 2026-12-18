<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A Message Batch of mt:translate (step 14.709): `open` until its answers are read, then `collected`, or `lost` when
 * the API no longer knows it (its texts are pending again).
 */
class MachineTranslationBatch extends Model
{
    public const OPEN = 'open';

    public const COLLECTED = 'collected';

    public const LOST = 'lost';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'submitted_at' => 'datetime', 'collected_at' => 'datetime'];
    }
}
