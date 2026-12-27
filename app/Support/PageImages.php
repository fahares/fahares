<?php

namespace App\Support;

use App\Models\SourceVolume;
use Illuminate\Support\Facades\Cache;

/**
 * The scanned pages a volume has (backlog item 94), read from its image files, storage/app/public/catalogs/{code}/vNN:
 * a volume may start past page 1 (Kashf al-Zunun vol. 2 starts at 945), and its images may skip pages.
 */
class PageImages
{
    /** @return ?array{first: int, last: int, segments?: list<array{int, int}>}  null for a volume without images */
    public static function range(string $code, int $volume): ?array
    {
        // «v2»: the shape with segments, so a day-old cached range without them is not served
        return Cache::remember("page-images:v2:{$code}:{$volume}", now()->addDay(), function () use ($code, $volume) {
            $dir = storage_path('app/public/catalogs/' . $code . '/v' . str_pad($volume, 2, '0', STR_PAD_LEFT));
            $pages = collect(glob($dir . '/p*.webp') ?: [])->map(fn ($f) => (int) substr(basename($f), 1, -5))->filter()
                ->unique()->sort()->values();
            if ($pages->isEmpty()) {
                return null;
            }

            $range = ['first' => $pages->first(), 'last' => $pages->last()];
            $segments = self::segments($pages->all());
            if (count($segments) > 1) {
                $range['segments'] = $segments;
            }

            return $range;
        });
    }

    /**
     * The runs of consecutive pages: [2, 3, 4, 9, 10] → [[2, 4], [9, 10]].
     *
     * @param  list<int>  $pages  sorted, without repeats
     * @return list<array{int, int}>
     */
    public static function segments(array $pages): array
    {
        $segments = [];
        foreach ($pages as $page) {
            $end = count($segments) - 1;
            if ($end >= 0 && $segments[$end][1] === $page - 1) {
                $segments[$end][1] = $page;
            } else {
                $segments[] = [$page, $page];
            }
        }

        return $segments;
    }

    /** The runs of pages the site has images of for a volume of a source; empty when it has none. */
    public static function runs(SourceVolume $volume): array
    {
        if (! $volume->facsimile_code || $volume->volume_number === null || ! $volume->source?->hasPageImages()) {
            return [];
        }
        $range = self::range($volume->facsimile_code, (int) $volume->volume_number);

        return $range ? $range['segments'] ?? [[$range['first'], $range['last']]] : [];
    }

    public static function has(SourceVolume $volume, int $page): bool
    {
        foreach (self::runs($volume) as [$first, $last]) {
            if ($page >= $first && $page <= $last) {
                return true;
            }
        }

        return false;
    }

    /** The volume's nearest page with an image after ($step 1) or before (-1) a page, or null. */
    public static function step(SourceVolume $volume, int $page, int $step): ?int
    {
        $runs = self::runs($volume);
        foreach ($step > 0 ? $runs : array_reverse($runs) as [$first, $last]) {
            if ($step > 0 ? $last > $page : $first < $page) {
                return $step > 0 ? max($page + 1, $first) : min($page - 1, $last);
            }
        }

        return null;
    }
}
