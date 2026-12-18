<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;

/**
 * One search made on the site (backlog item 83, phase 0): anonymous for guests and for users who turned their
 * search history off, otherwise kept with the account.
 */
class SearchLog extends Model
{
    use Prunable;

    public const UPDATED_AT = null;

    public const KIND_SEARCH = 'search';

    /** A download of the results as a file (backlog item 85) */
    public const KIND_EXPORT = 'export';

    /** One of the examples under the home search box, opened as it is (step 14.534) */
    public const KIND_EXAMPLE = 'example';

    /** How a search that found nothing with every word was answered (step 14.534) */
    public const RELAXED = [
        'quotes' => 'بی گیومه',
        'split' => 'واژۀ چسبیده، «و» یا عدد جدا شد',
        'filler' => 'بی «کتاب»، «نسخه»…',
        'partial' => 'با بخشی از واژه‌ها',
        // sent from a tab that had nothing with every word to one that had (step 14.714)
        'tab' => 'در زبانۀ دیگر',
    ];

    /** How long a search is kept */
    public const KEEP_DAYS = 365;

    protected $guarded = [];

    protected $casts = [
        'filters' => 'array',
        'is_member' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /** Whether a request comes from a person, worth counting */
    public static function isCountable(Request $request): bool
    {
        return \App\Support\Visitors::isPerson($request);
    }

    /** A scanner's probe of the page for markup injection, not a search: «'><asdf alt="">», «%3Casdf», «&#x27;» */
    public static function isProbe(string $query): bool
    {
        return (bool) preg_match('/[<>＜＞]|%[0-9a-f]{2}|&#|&[lg]t;|\\\\(x[0-9a-f]{2}|0[0-7]{2})|\balt\s*=/iu', $query);
    }
}
