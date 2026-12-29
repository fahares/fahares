<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * The overflow watch (step 14.881): a page that scrolls sideways on a phone or a tablet reports the element that sticks
 * out (resources/js/overflow-watch.js). One row of page_overflows is one problem: an element of one route, with how
 * often it was seen and the last page it was seen on. The reports go through the buffer of SiteMetrics.
 *
 * Nothing says who saw it. A page of the reader's own (the desk, an address with a token) keeps neither its address nor
 * its text, and a panel page keeps no text.
 */
class PageOverflows
{
    /** Anyone can post a report, so the table takes no new problem past this many */
    public const MAX_ROWS = 2000;

    /** A problem not seen for this long is dropped */
    public const KEEP_DAYS = 180;

    /** The line for the buffer, or null for a report that names no page of the site */
    public static function line(Request $request): ?array
    {
        $path = '/' . ltrim(self::text($request, 'p', 500), '/');
        $width = (int) $request->input('w');
        $over = (int) $request->input('b');
        if (! Visitors::isPerson($request) || $width < 200 || $width >= 1024 || $over < 1) {
            return null;
        }
        try {
            $route = Route::getRoutes()->match(Request::create($path));
        } catch (\Throwable) {
            return null;
        }
        $name = Locales::routeName($route);
        if (! $name) {
            return null;
        }
        $panel = str_starts_with($name, 'admin.');
        $private = ! $panel && (in_array('auth', $route->gatherMiddleware(), true) || in_array('token', $route->parameterNames(), true));

        return ['o', now()->getTimestamp(), mb_substr($name, 0, 80), [
            'element' => self::text($request, 'e', 200),
            'container' => self::text($request, 'o', 200),
            'sample' => $panel || $private ? '' : self::text($request, 't', 120),
            'path' => $private ? '' : mb_substr(rawurldecode($path), 0, 300),
            'width' => $width,
            'over' => min($over, 60000),
        ]];
    }

    private static function text(Request $request, string $key, int $length): string
    {
        $value = $request->input($key);

        return is_string($value) ? mb_substr(mb_scrub($value), 0, $length) : '';
    }

    /** Folds the lines of the buffer into the table; a problem marked as mended that is seen again is open again */
    public static function fold(array $lines): void
    {
        $rows = [];
        foreach ($lines as [, $at, $route, $data]) {
            $key = sha1("$route|{$data['element']}");
            $seen = gmdate('Y-m-d H:i:s', (int) $at);
            $row = $rows[$key] ?? ['problem' => $key, 'route' => $route, 'hits' => 0, 'over' => 0, 'first_at' => $seen, 'last_at' => $seen];
            $rows[$key] = [
                'hits' => $row['hits'] + 1,
                'over' => max($row['over'], $data['over']),
                'first_at' => min($row['first_at'], $seen),
                'last_at' => max($row['last_at'], $seen),
            ] + $data + $row;
        }
        if (! $rows) {
            return;
        }
        $known = DB::table('page_overflows')->whereIn('problem', array_keys($rows))->get()->keyBy('problem');
        $room = self::MAX_ROWS - DB::table('page_overflows')->count();
        foreach ($rows as $key => $row) {
            if ($old = $known[$key] ?? null) {
                $reopened = $old->mended_at && $row['last_at'] > $old->mended_at;
                DB::table('page_overflows')->where('id', $old->id)->update([
                    'hits' => $old->hits + $row['hits'],
                    'over' => max($old->over, $row['over']),
                    'last_at' => max($old->last_at, $row['last_at']),
                    'mended_at' => $reopened ? null : $old->mended_at,
                    // a member's page brings no text; the one a guest's page brought stays
                    'sample' => $row['sample'] ?: $old->sample,
                ] + array_diff_key($row, ['first_at' => 1]));
            } elseif ($room-- > 0) {
                DB::table('page_overflows')->insert($row);
            }
        }
    }

    public static function prune(): int
    {
        return DB::table('page_overflows')->where('last_at', '<', now('UTC')->subDays(self::KEEP_DAYS))->delete();
    }
}
