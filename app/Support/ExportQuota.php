<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * The rows of exported lists one account, or one address for a guest, may take in a day (backlog item 202, the
 * user's decision of 26 Azar 1405): a guard for the server, not for the data, which is all published as open data
 * (item 203). The day is Tehran's; the count is kept in the cache for two days.
 */
class ExportQuota
{
    public const MEMBER_DAILY = 100000;

    public const GUEST_DAILY = 10000;

    public static function limit(?User $user): int
    {
        return $user ? self::MEMBER_DAILY : self::GUEST_DAILY;
    }

    private static function key(?User $user, ?string $ip): string
    {
        return 'export-quota:' . now('Asia/Tehran')->format('Y-m-d') . ':' . ($user ? 'u' . $user->id : 'ip' . sha1((string) $ip));
    }

    public static function used(?User $user, ?string $ip): int
    {
        return (int) Cache::get(self::key($user, $ip), 0);
    }

    public static function remaining(?User $user, ?string $ip): int
    {
        return max(0, self::limit($user) - self::used($user, $ip));
    }

    /** Back to the page, which says the day's rows are used up and points to the open data (layouts/app) */
    public static function refuse(?User $user): \Illuminate\Http\RedirectResponse
    {
        return back()->with('export_quota', self::limit($user));
    }

    /** Counts rows taken; a file is cut to remaining() before it is built, so this never goes past the limit */
    public static function take(?User $user, ?string $ip, int $rows): void
    {
        if ($rows <= 0) {
            return;
        }
        $key = self::key($user, $ip);
        Cache::add($key, 0, now()->addDays(2));
        Cache::increment($key, $rows);
    }
}
