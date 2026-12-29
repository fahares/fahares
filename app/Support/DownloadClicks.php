<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The clicks on the download links of the «دادۀ باز» page (step 14.903). The files are on GitHub, which tells only how
 * many times each was fetched, not by how many people. The browser sends the page's visit tag back with the link's
 * item (page-view.js); one opening of the page counts once for each item. A click is not a finished download, and a
 * file fetched from GitHub itself is not seen here.
 */
final class DownloadClicks
{
    /** The page's route name, as PageViews names it */
    public const PAGE = 'open-data';

    /** The links that are no file of config('open-data.files') */
    public const PAGES = ['github' => 'صفحۀ انتشار در گیت‌هاب', 'zenodo' => 'رکورد Zenodo'];

    private const FILES = ['csv' => 'CSV', 'xlsx' => 'اکسل (XLSX)', 'jsonl' => 'JSON Lines', 'parquet' => 'Parquet', 'sqlite' => 'SQLite'];

    public static function isItem(string $item): bool
    {
        return isset(self::PAGES[$item]) || isset(config('open-data.files')[$item]);
    }

    public static function record(Request $request, string $nonce, string $day, ?string $reader): void
    {
        $item = (string) $request->input('f');
        if (! self::isItem($item)) {
            return;
        }
        $country = GeoCountry::of($request);
        DB::table('download_clicks')->insertOrIgnore([
            'day' => $day,
            'item' => $item,
            'release' => (string) config('open-data.release'),
            'nonce' => substr($nonce, 0, 12),
            'visitor' => PageViews::visitor($request, $day),
            'reader' => $reader,
            'country' => preg_match('/^[A-Z]{2}$/', (string) $country) ? $country : null,
            'created_at' => now(),
        ]);
    }

    /**
     * Of the days of a period: item label => clicks, country code => people who clicked a file, and the clicks on files
     * and their people. A person is a browser's own id, or the visitor of a day for a browser that keeps none.
     *
     * @return array{items: array<string, int>, countries: Collection, files: int, people: int}
     */
    public static function report(VisitPeriod $period): array
    {
        $clicks = fn () => DB::table('download_clicks')->whereBetween('day', [$period->since(), $period->until()]);
        $files = fn () => $clicks()->whereNotIn('item', array_keys(self::PAGES));
        $people = 'COUNT(DISTINCT COALESCE(reader, visitor))';
        $labels = self::FILES + self::PAGES;

        return [
            'items' => $clicks()->selectRaw('item, COUNT(*) AS n')->groupBy('item')->orderByDesc('n')->orderBy('item')->pluck('n', 'item')
                ->mapWithKeys(fn ($n, $item) => [$labels[$item] ?? $item => (int) $n])->all(),
            'countries' => $files()->selectRaw("COALESCE(country, '') AS code, $people AS n")->groupBy('code')->orderByDesc('n')->pluck('n', 'code'),
            'files' => $files()->count(),
            'people' => (int) $files()->selectRaw("$people AS n")->value('n'),
        ];
    }
}
