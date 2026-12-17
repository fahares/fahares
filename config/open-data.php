<?php

/*
 * The latest open-data release (backlog item 203, steps 14.692 and 14.700), shown on the «دادۀ باز» page. Change it
 * with each release: the numbers are from that release's manifest.json, the sizes are of its files on GitHub.
 */
return [
    'release' => '2026-12',
    'released_at' => '2026-12-17',
    'repository' => 'https://github.com/fahares/fahares-data',
    'releases' => 'https://github.com/fahares/fahares-data/releases',
    // the DOI of every release (Zenodo's «concept» DOI, which leads to the latest) and of this one
    'doi' => '10.5281/zenodo.25334433',
    'release_doi' => '10.5281/zenodo.25334434',
    'counts' => [
        'tables' => 34,
        'rows' => 3729720,
        'manuscripts' => 382825,
        'works' => 94754,
        'people' => 66794,
    ],
    // the release's files: format => [file, bytes]
    'files' => [
        'csv' => ['fahares-data-2026-12-csv.zip', 113677430],
        'xlsx' => ['fahares-data-2026-12-xlsx.zip', 257314687],
        'jsonl' => ['fahares-data-2026-12-jsonl.zip', 136765251],
        'parquet' => ['fahares-data-2026-12-parquet.zip', 114610898],
        'sqlite' => ['fahares-data-2026-12.sqlite.gz', 174056540],
    ],
];
