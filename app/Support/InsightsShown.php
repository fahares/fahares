<?php

namespace App\Support;

use App\Models\Work;

/**
 * The names and titles of the insights pages as a page of another language shows them (step 14.872). The figures are
 * cached with the Persian name of a person, a library or a city and the stored title of a work; the lists beside the
 * charts print them through name() and title(). prime() reads a page's data once and asks the database once for all
 * of it. On a Persian page nothing is asked and every value comes back as it is.
 */
class InsightsShown
{
    /** @var array<string, string> */
    private static array $names = [];

    /** @var array<int, string> */
    private static array $titles = [];

    public static function prime(array $data): void
    {
        self::$names = self::$titles = [];
        if (app()->getLocale() === config('locales.default')) {
            return;
        }
        $names = $works = [];
        array_walk_recursive($data, function ($value, $key) use (&$names) {
            if (in_array($key, ['name', 'author', 'city'], true) && is_string($value) && $value !== '') {
                $names[$value] = true;
            }
        });
        self::works($data, $works);
        self::$names = InsightsTables::shown(array_keys($names));
        foreach (array_chunk(array_keys($works), 500) as $ids) {
            foreach (Work::whereIn('id', $ids)->get() as $work) {
                self::$titles[$work->id] = (string) $work->shown_title;
            }
        }
    }

    /** A person's, library's or city's name in the page's language */
    public static function name(?string $name): string
    {
        // a feature of a copy is a label of the interface (SearchFilters::FLAGS), the rest are names
        return self::$names[$name] ?? (in_array($name, SearchFilters::FLAGS, true) ? __($name) : (string) $name);
    }

    /** The title of a row of a work in the page's letters */
    public static function title(array $row): string
    {
        return self::$titles[self::workId($row)] ?? (string) ($row['title'] ?? '');
    }

    /**
     * The ids of the rows that may be works: a row with a title and a page («key», the id and then the slug). A
     * source's row has a code as its key, and title() is for the lists of works only.
     */
    private static function works(array $data, array &$ids): void
    {
        if (isset($data['title'], $data['key']) && ($id = self::workId($data))) {
            $ids[$id] = true;
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                self::works($value, $ids);
            }
        }
    }

    private static function workId(array $row): int
    {
        return preg_match('/^\d+/', (string) ($row['key'] ?? ''), $m) ? (int) $m[0] : 0;
    }
}
