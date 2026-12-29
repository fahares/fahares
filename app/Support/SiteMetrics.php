<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Members and the site's health (step 14.535), beside the visit stats of App\Support\PageViews:
 *
 * - the days a member was active (member_days) and the last of them (users.last_active_at), written once a day;
 * - the day's counts of sign-ins, failed sign-ins, sign-ups and the like (auth_events_daily), without names;
 * - the pages a reader got 404 on and where the link was (not_found_daily);
 * - how long each route took (route_timings_daily).
 *
 * The reports of the overflow watch (App\Support\PageOverflows, step 14.881) go through the same files.
 *
 * The 404s and the timings are noted to a file per minute, as the page views are, and folded in by
 * fahares:flush-site-metrics, so a request never waits on a write.
 */
class SiteMetrics
{
    public const AUTH_EVENTS = [
        'login' => 'ورود',
        'remember' => 'ورود با «مرا به خاطر بسپار»',
        'failed' => 'ورود ناموفق',
        'lockout' => 'قفل پس از تلاش‌های پیاپی',
        'register' => 'ثبت‌نام',
        'verified' => 'تأیید ایمیل',
        'reset' => 'بازنشانی گذرواژه',
        'logout' => 'خروج',
    ];

    /** A request slower than these, in milliseconds, is counted as slow */
    public const SLOW_MS = 1000;

    public const VERY_SLOW_MS = 3000;

    /** How long the 404s and the timings are kept */
    public const KEEP_DAYS = 365;

    /** Paths that only scanners ask for: «/wp-login.php», «/.env», «/phpmyadmin/» */
    private const PROBE_PATHS = '~\.(php\d?|env|aspx?|jsp|cgi|git|sql|bak|old|zip|gz|tar|rar|ini|ya?ml|config|log|sh|DS_Store)(/|$)|(^|/)(wp-|wordpress|xmlrpc|cgi-bin|phpmyadmin|pma|vendor/|\.git|\.aws|\.vscode|actuator|boaform|owa/|autodiscover)|\.\.~i';

    public static function today(): string
    {
        return PageViews::today();
    }

    public static function directory(): string
    {
        return config('visits.metrics_buffer', storage_path('framework/site-metrics'));
    }

    /** A member's day: the first request of the day writes it, the rest only read the loaded user */
    public static function touchMember(User $user): void
    {
        $today = self::today();
        if ($user->last_active_at && $user->last_active_at->copy()->setTimezone(PageViews::TIMEZONE)->toDateString() >= $today) {
            return;
        }
        try {
            $now = now();
            DB::table('users')->where('id', $user->id)->update(['last_active_at' => $now]);
            DB::table('member_days')->insertOrIgnore(['user_id' => $user->id, 'day' => $today]);
            $user->setRawAttributes(['last_active_at' => $now] + $user->getAttributes(), true);
        } catch (\Throwable $e) {
            Log::warning('Member activity failed: ' . $e->getMessage());
        }
    }

    /** One more of an account event today */
    public static function countAuth(string $event): void
    {
        try {
            DB::table('auth_events_daily')->upsert([['day' => self::today(), 'event' => $event, 'n' => 1]], ['day', 'event'], ['n' => DB::raw('n + 1')]);
        } catch (\Throwable $e) {
            Log::warning('Auth event count failed: ' . $e->getMessage());
        }
    }

    public static function isProbePath(string $path): bool
    {
        return (bool) preg_match(self::PROBE_PATHS, $path);
    }

    /** Notes the time a request took and, for a reader's 404, its path and referrer */
    public static function noteRequest(Request $request, Response $response): void
    {
        $lines = [];
        $day = self::today();
        $route = Locales::routeName($request->route());
        // from the start of PHP (public/index.php), or else from when the request came
        $start = defined('LARAVEL_START') ? LARAVEL_START : (float) $request->server('REQUEST_TIME_FLOAT', 0);
        if ($route && $start > 0) {
            $lines[] = ['t', $day, mb_substr($route, 0, 80), max(0, (int) round((microtime(true) - $start) * 1000))];
        }
        $path = '/' . ltrim($request->path(), '/');
        if ($response->getStatusCode() === 404 && $request->isMethod('GET') && Visitors::isPerson($request) && ! self::isProbePath($path)) {
            $referrer = PageViews::referrerOf((string) $request->headers->get('referer', ''), $request->getHost()) ?? '';
            $lines[] = ['n', $day, mb_substr(rawurldecode($path), 0, 200), mb_substr($referrer, 0, 100)];
        }
        self::write($lines);
    }

    /** Appends lines of four values to the minute's file */
    public static function write(array $lines): void
    {
        if (! $lines) {
            return;
        }
        try {
            $dir = self::directory();
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            file_put_contents($dir . '/metrics-' . gmdate('YmdHi') . '.jsonl',
                implode("\n", array_map(fn ($l) => json_encode($l, JSON_UNESCAPED_UNICODE), $lines)) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // the stats must never break a page
        }
    }

    /** Folds the closed files into the daily tables; the files of the last two minutes wait unless $all */
    public static function flush(bool $all = false): int
    {
        $dir = self::directory();
        $open = $all ? [] : ['metrics-' . gmdate('YmdHi') . '.jsonl', 'metrics-' . gmdate('YmdHi', time() - 60) . '.jsonl'];
        $files = [];
        foreach (glob("$dir/metrics-*.jsonl") ?: [] as $file) {
            // Renaming claims the file, so two runs never load it twice
            if (! in_array(basename($file), $open, true) && @rename($file, "$file.loading")) {
                $files[] = "$file.loading";
            }
        }
        foreach (glob("$dir/metrics-*.jsonl.loading") ?: [] as $file) {
            if (! in_array($file, $files, true) && filemtime($file) < time() - 600) {
                $files[] = $file;
            }
        }

        $timings = $missing = $minutes = $overflows = [];
        $count = 0;
        foreach ($files as $file) {
            $minute = preg_match('/metrics-(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)\./', basename($file), $m) ? "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:00" : null;
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $row = json_decode($line, true);
                if (! is_array($row) || count($row) !== 4) {
                    continue;
                }
                $count++;
                if ($row[0] === 't') {
                    [, $day, $route, $ms] = $row;
                    $t = &$timings["$day|$route"];
                    $t ??= ['day' => $day, 'route' => $route, 'requests' => 0, 'total_ms' => 0, 'max_ms' => 0, 'over_1s' => 0, 'over_3s' => 0];
                    $t['requests']++;
                    if ($minute) {
                        $minutes[$minute] ??= ['minute' => $minute, 'requests' => 0, 'very_slow' => 0];
                        $minutes[$minute]['requests']++;
                        $minutes[$minute]['very_slow'] += $ms >= self::VERY_SLOW_MS ? 1 : 0;
                    }
                    $t['total_ms'] += $ms;
                    $t['max_ms'] = max($t['max_ms'], $ms);
                    $t['over_1s'] += $ms >= self::SLOW_MS ? 1 : 0;
                    $t['over_3s'] += $ms >= self::VERY_SLOW_MS ? 1 : 0;
                    unset($t);
                } elseif ($row[0] === 'n') {
                    [, $day, $path, $referrer] = $row;
                    $n = &$missing["$day|$path|$referrer"];
                    $n ??= ['day' => $day, 'path' => $path, 'referrer' => $referrer, 'hits' => 0];
                    $n['hits']++;
                    unset($n);
                } elseif ($row[0] === 'o') {
                    $overflows[] = $row;
                }
            }
        }

        DB::transaction(function () use ($timings, $missing, $minutes, $overflows) {
            PageOverflows::fold($overflows);
            // The requests of each minute, for the surge watch (step 14.815)
            if ($minutes) {
                DB::table('traffic_minutes')->upsert(array_values($minutes), ['minute'],
                    ['requests' => DB::raw('requests + VALUES(requests)'), 'very_slow' => DB::raw('very_slow + VALUES(very_slow)')]);
            }
            foreach (array_chunk(array_values($timings), 200) as $chunk) {
                DB::table('route_timings_daily')->upsert($chunk, ['day', 'route'], [
                    'requests' => DB::raw('requests + VALUES(requests)'),
                    'total_ms' => DB::raw('total_ms + VALUES(total_ms)'),
                    'max_ms' => DB::raw('GREATEST(max_ms, VALUES(max_ms))'),
                    'over_1s' => DB::raw('over_1s + VALUES(over_1s)'),
                    'over_3s' => DB::raw('over_3s + VALUES(over_3s)'),
                ]);
            }
            foreach (array_chunk(array_values($missing), 200) as $chunk) {
                DB::table('not_found_daily')->upsert($chunk, ['day', 'path', 'referrer'], ['hits' => DB::raw('hits + VALUES(hits)')]);
            }
        });
        foreach ($files as $file) {
            @unlink($file);
        }

        return $count;
    }

    /** Drops the 404s and the timings past their keeping */
    public static function prune(): int
    {
        $before = now(PageViews::TIMEZONE)->subDays(self::KEEP_DAYS)->toDateString();

        DB::table('traffic_minutes')->where('minute', '<', now('UTC')->subDays(30))->delete();

        return DB::table('not_found_daily')->where('day', '<', $before)->delete()
            + DB::table('route_timings_daily')->where('day', '<', $before)->delete();
    }
}
