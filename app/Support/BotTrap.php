<?php

namespace App\Support;

use App\Http\Middleware\CloudflareClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A trap for crawlers that ignore robots.txt (step 14.789). Every public page holds a link no reader sees
 * (layouts/app, `data-bot-trap`) to /stacks/{n}, which robots.txt forbids and which says nofollow. Search engines
 * never open it; a client that does is a crawler that reads no rules. On 20 Dec 2026 one such address (a cloud host,
 * calling itself Chrome) sent half of all the site's requests, followed even the forbidden /my/ links, and with
 * a second crawler (the comparison pages, step 14.788) kept the site down every few minutes.
 *
 * A hit is counted per day and address in bot_trap_daily (shown in the panel's member stats), and the address is
 * refused (429) on every page for BAN_HOURS by BlockTrappedClients. The ban is a file per address under
 * storage/framework/bot-trap, so the check on each request is one stat of a local file, with no database. Two kinds of
 * address are counted but never banned, since readers share them with others: Cloudflare's (its VPN, WARP, is used
 * by many readers in Iran, WARP_RANGES) and Iran's own; and the search engines are never banned.
 */
final class BotTrap
{
    public const BAN_HOURS = 24;

    /** How long the daily rows are kept */
    public const KEEP_DAYS = 90;

    /** Cloudflare WARP's egress addresses, which many readers share (outside CloudflareClientIp::RANGES) */
    private const WARP_RANGES = ['104.28.0.0/16', '2a09:bac0::/29'];

    /**
     * Search engines are counted but not banned (step 14.793): a crawler may keep an older robots.txt for a day, and
     * the search engines must not lose the site for one. The same names as docker/nginx.conf's $search_engine.
     */
    public const SEARCH_ENGINES = '/googlebot|bingbot|yandexbot|duckduckbot|google-inspectiontool/i';

    /** Countries whose addresses are counted but not banned */
    private const NEVER_BANNED_COUNTRIES = ['IR'];

    /** The trap's address for a page: a number taken from the page's path, so the link looks like any other */
    public static function shelf(Request $request): int
    {
        return 100 + crc32($request->path()) % 9000;
    }

    /** Note a hit of the trap; returns whether the address is now banned */
    public static function caught(Request $request): bool
    {
        $ip = (string) $request->ip();
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $country = GeoCountry::of($request);
        $banned = self::bannable($ip, $country, (string) $request->userAgent());
        if ($banned) {
            $file = self::file($ip);
            File::ensureDirectoryExists(dirname($file));
            touch($file);
        }

        $now = now();
        $day = PageViews::today();
        $agent = mb_substr((string) $request->userAgent(), 0, 255);
        $updated = DB::table('bot_trap_daily')->where('day', $day)->where('ip', $ip)
            ->update(['hits' => DB::raw('hits + 1'), 'last_at' => $now, 'banned' => $banned, 'user_agent' => $agent]);
        if (! $updated) {
            DB::table('bot_trap_daily')->insertOrIgnore(['day' => $day, 'ip' => $ip, 'country' => $country,
                'user_agent' => $agent, 'hits' => 1, 'banned' => $banned, 'first_at' => $now, 'last_at' => $now]);
        }

        return $banned;
    }

    public static function bannable(string $ip, ?string $country, string $agent = ''): bool
    {
        return ! preg_match(self::SEARCH_ENGINES, $agent)
            && ! IpUtils::checkIp($ip, [...CloudflareClientIp::RANGES, ...self::WARP_RANGES])
            && ! in_array($country, self::NEVER_BANNED_COUNTRIES, true);
    }

    /** Whether an address is banned now */
    public static function banned(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }
        $mtime = @filemtime(self::file($ip));

        return $mtime !== false && $mtime > time() - self::BAN_HOURS * 3600;
    }

    public static function file(string $ip): string
    {
        return storage_path('framework/bot-trap/' . sha1($ip));
    }

    /** Drop the rows past their keeping and the bans past their time */
    public static function prune(): int
    {
        $before = now(PageViews::TIMEZONE)->subDays(self::KEEP_DAYS)->toDateString();
        $rows = DB::table('bot_trap_daily')->where('day', '<', $before)->delete();
        foreach (glob(storage_path('framework/bot-trap/*')) ?: [] as $file) {
            if (@filemtime($file) < time() - self::BAN_HOURS * 3600) {
                @unlink($file);
            }
        }

        return $rows;
    }
}
