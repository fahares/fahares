<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One table of an insights page as an Excel or CSV file (backlog item 204): the figures a chart is drawn from, under
 * the page's own filters, built on the server from the same data as the page (InsightsTables), so the file has the
 * numbers as numbers and the names as the page shows them. Written by SearchExport::writeRows.
 */
class InsightsExport
{
    /**
     * The tables of a page, by their file key: those of the charts, and on the page that is not narrowed to a scope
     * the first-hand coverage of the libraries, which is not part of the cached data
     *
     * @return array<string, array>
     */
    public static function tables(InsightsScope $scope): array
    {
        $data = Insights::localized(Insights::get($scope));
        $all = [];
        foreach (InsightsTables::for(Insights::spoken($data)) as $list) {
            foreach ($list as $table) {
                $all[$table['file']] = $table;
            }
        }
        if ($scope->isEmpty() && ($coverage = FirsthandCoverage::summary())) {
            foreach (InsightsTables::firsthand($coverage) as $table) {
                $all[$table['file']] = $table;
            }
        }

        return $all;
    }

    /** The rows of a table as the file has them: a 'name' cell in the page's language, empty cells as null */
    public static function rows(array $table, int $limit): array
    {
        $shown = InsightsTables::shownNames([$table]);
        $names = array_keys(array_filter($table['columns'], fn ($column) => $column[1] === 'name'));

        return array_map(function (array $row) use ($shown, $names) {
            foreach ($names as $i) {
                if (is_string($row[$i] ?? null)) {
                    $row[$i] = $shown[$row[$i]] ?? $row[$i];
                }
            }

            return array_map(fn ($value) => $value === '' ? null : $value, array_values($row));
        }, array_slice($table['rows'], 0, $limit));
    }

    /** The name of the file: «fahares-copies-by-century-library=12», the scope in it as on the page before step 14.752 */
    public static function fileName(string $file, InsightsScope $scope): string
    {
        $suffix = $scope->isEmpty() ? '' : '-' . trim(preg_replace('/[^\p{L}\p{N}=._-]+/u', '-', urldecode(http_build_query($scope->query()))), '-');

        return 'fahares-' . $file . $suffix;
    }

    public static function download(array $table, array $rows, string $format, string $filename): StreamedResponse
    {
        $headers = array_map(fn ($column) => $column[0], $table['columns']);
        $rightToLeft = (Locales::get()['dir'] ?? 'rtl') === 'rtl';

        return response()->streamDownload(fn () => SearchExport::writeRows($headers, $rows, $format, 'php://output', $rightToLeft),
            "{$filename}." . ($format === 'csv' ? 'csv' : 'xlsx'), ['Content-Type' => SearchExport::contentType($format)]);
    }
}
