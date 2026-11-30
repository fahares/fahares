<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One copy in a review queue of the panel (step 14.477): type early_shekasteh is a copy in «شکسته» dated before
 * 1001 AH (backlog item 54, CopyReviewController). suggestion holds what the queue saw, decision what was done.
 */
class ManuscriptReview extends Model
{
    public const TYPES = ['early_shekasteh' => 'شکسته پیش از قرن ۱۱'];

    public const STATUSES = [
        'open' => 'در انتظار',
        'deferred' => 'بعداً',
        'fixed' => 'اصلاح شد',
        'kept' => 'درست است',
        'gone' => 'دیگر وجود ندارد',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'suggestion' => 'array',
            'decision' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    public function manuscript(): BelongsTo
    {
        return $this->belongsTo(Manuscript::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['open', 'deferred'], true);
    }
}
