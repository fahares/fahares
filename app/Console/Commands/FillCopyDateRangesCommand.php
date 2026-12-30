<?php

namespace App\Console\Commands;

use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Support\CopyDateRange;
use App\Support\HijriYear;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills a copy's date range, certainty and hedge word (copy_date_from, copy_date_to, copy_date_certainty,
 * copy_date_hedge_raw) from its copy_date_raw, for the copies saved before these columns existed (backlog item 96);
 * with --works, the same for a work's date of composition (composition_date_*). Saving a copy or a work keeps them
 * in step from then on (Manuscript::booted, Work::booted). The columns are derived, so a run only
 * rewrites what differs and can be repeated; the date text itself is not touched. Without --apply it only counts.
 *
 * Where the range changes and the sortable year (copy_date_hijri_year, composition_year_hijri) is a number the date
 * text no longer gives as a year («996 یزدجرد … 1036ق» sorted under 996), the year is read again too (step 14.186).
 * A year that the text still gives, or that goes with an unchanged range, is left as it is.
 *
 * The kind of the range (copy_date_kind, composition_date_kind; DateSpan, step 14.188) is filled with the rest, and
 * counted per kind.
 *
 * --christian-centuries takes only the copies dated by a century of the Christian calendar («سدۀ 17م», step 14.916),
 * and leaves every other difference alone. --index sends the search documents of the copies it wrote (copy_from,
 * copy_to and copy_century are the date filter's fields) in batches with a rest between them, and brings their scribes'
 * years in step; a run cut off in the middle is finished with --christian-centuries --index and no --apply, which
 * writes no date and sends the documents of all of them.
 */
class FillCopyDateRangesCommand extends Command
{
    protected $signature = 'fahares:fill-copy-date-ranges
        {--works : The dates of composition of works instead of the dates of copies}
        {--apply : Write the columns; without it the command only counts}
        {--christian-centuries : Only the copies dated by a century of the Christian calendar («سدۀ 17م»)}
        {--index : Reindex the copies written; with --christian-centuries and no --apply, all such copies}
        {--chunk=200 : With --index, records per batch}
        {--sleep=1 : With --index, seconds to rest after each batch}
        {--max-queued=1 : With --index, wait while Meilisearch has more tasks than this waiting or in work}
        {--show=20 : How many dates with no range to list}';

    protected $description = 'Fill copy_date_from/to, certainty, hedge word and range kind from copy_date_raw';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $christian = (bool) $this->option('christian-centuries');
        if ($this->option('works') && ($christian || $this->option('index'))) {
            $this->error('--christian-centuries and --index are for copies, not for --works.');

            return self::INVALID;
        }
        if ($this->option('index') && ! $apply && ! $christian) {
            $this->error('--index needs --apply or --christian-centuries.');

            return self::INVALID;
        }
        $toIndex = [];
        $counts = ['dated' => 0, 'ranged' => 0, 'one_year' => 0, 'span' => 0, 'open' => 0, 'hedged' => 0, 'changed' => 0, 'sort_year' => 0];
        $unranged = [];

        // A copy's date, or with --works a work's date of composition: the table, its date text and how its columns are made
        [$table, $prefix, $columns] = $this->option('works')
            ? ['works', 'composition_date', fn ($raw, $death, $floor, $shared, $years) => Work::compositionDateColumns($raw)]
            : ['manuscripts', 'copy_date', fn ($raw, $death, $floor, $shared, $years) => Manuscript::copyDateColumns($raw, $death, $floor, $shared, $years)];
        $raw = $table === 'works' ? 'composition_date_raw' : 'copy_date_raw';
        DB::table($table)->whereNotNull($raw)->where($raw, '<>', '')
            ->when($christian, fn ($q) => $q->where(fn ($q) => $q->where($raw, 'like', '%سد%م%')->orWhere($raw, 'like', '%قرن%م%')))
            ->select(['id', $table === 'works' ? 'id as work_id' : 'work_id', "{$raw} as raw", ($table === 'works' ? 'composition_year_hijri' : 'copy_date_hijri_year') . ' as sort_year', "{$prefix}_from as from", "{$prefix}_to as to", "{$prefix}_certainty as certainty", "{$prefix}_hedge_raw as hedge", "{$prefix}_kind as kind",
                ...($table === 'works' ? [] : ['library_id', 'collection_key', 'copy_date_raw'])])
            ->orderBy('id')->chunkById(2000, function ($rows) use ($apply, $christian, $table, $prefix, $columns, &$counts, &$unranged, &$toIndex) {
                if ($christian) {
                    $rows = $rows->filter(fn ($row) => CopyDateRange::namesChristianCentury($row->raw))->values();
                    if ($rows->isEmpty()) {
                        return;
                    }
                }
                $updates = [];
                // «نزدیک عصر مؤلف»: a copy date that names the author's time is ranged from the author's death
                $deaths = $table === 'works' ? [] : Manuscript::authorDeaths($rows->pluck('work_id'));
                // «سال 125؟» far before its work is read again from the work's floor (item 128)
                $floors = $table === 'works' ? [] : Manuscript::copyFloors($rows->pluck('work_id'));
                // a duration that two treatises of one volume share has no kind (step 14.188)
                $shared = $table === 'works' ? [] : Manuscript::sharedVolumeDates($rows);
                // a level a reviewer approved stays (backlog item 18, step 14.773)
                $guard = \App\Suggestions\ProtectedColumns::for($table === 'works' ? Work::class : Manuscript::class, $rows->pluck('id')->all());
                foreach ($rows as $row) {
                    $counts['dated']++;
                    $cols = $columns($row->raw, $deaths[$row->work_id] ?? null, $floors[$row->work_id] ?? null,
                        $table !== 'works' && isset($shared[Manuscript::volumeDateKey($row->library_id === null ? null : (int) $row->library_id, $row->collection_key, $row->raw)]),
                        $table === 'works' ? null : Manuscript::volumeYears($row->library_id === null ? null : (int) $row->library_id, $row->collection_key, (int) $row->id));
                    $cols = \App\Support\DerivedData::keepReviewedLevel($cols, (object) ['id' => $row->id, "{$prefix}_certainty" => $row->certainty], $prefix, $guard);
                    $counts['kind_' . ($cols["{$prefix}_kind"] ?? 'none')] = ($counts['kind_' . ($cols["{$prefix}_kind"] ?? 'none')] ?? 0) + 1;
                    if ($cols["{$prefix}_from"] === null && $cols["{$prefix}_to"] === null) {
                        $pattern = preg_replace('/[0-9۰-۹]+/u', 'N', mb_substr($row->raw, 0, 40));
                        $unranged[$pattern] = ($unranged[$pattern] ?? 0) + 1;
                    } else {
                        $counts['ranged']++;
                        $from = $cols["{$prefix}_from"];
                        $to = $cols["{$prefix}_to"];
                        $counts[$from === null || $to === null ? 'open' : ($from === $to ? 'one_year' : 'span')]++;
                    }
                    if ($cols["{$prefix}_hedge_raw"]) {
                        $counts['hedged']++;
                    }
                    $current = ["{$prefix}_from" => $row->from === null ? null : (int) $row->from,
                        "{$prefix}_to" => $row->to === null ? null : (int) $row->to,
                        "{$prefix}_certainty" => $row->certainty, "{$prefix}_hedge_raw" => $row->hedge, "{$prefix}_kind" => $row->kind];
                    if ($christian && ! $apply && $this->option('index')) {
                        $toIndex[] = (int) $row->id;
                    }
                    if ($current !== $cols) {
                        $counts['changed']++;
                        $toIndex[] = (int) $row->id;
                        $updates[$row->id] = $cols + ($table === 'works' ? [] : Manuscript::rereadSortYear($cols));
                        $moved = $current["{$prefix}_from"] !== $cols["{$prefix}_from"] || $current["{$prefix}_to"] !== $cols["{$prefix}_to"];
                        if ($moved && $row->sort_year !== null && ! in_array((int) $row->sort_year, HijriYear::all($row->raw), true)
                            && ($cols["{$prefix}_from"] !== null || $cols["{$prefix}_to"] !== null || HijriYear::parse($row->raw) === null)) {
                            $counts['sort_year']++;
                            $updates[$row->id] += [$table === 'works' ? 'composition_year_hijri' : 'copy_date_hijri_year' => HijriYear::parse($row->raw)];
                        }
                    }
                }
                if ($apply && $updates) {
                    DB::transaction(function () use ($updates, $table) {
                        // the records that get the same values in one statement: two thousand copies of a few centuries are a few updates
                        $same = [];
                        foreach ($updates as $id => $cols) {
                            $same[serialize($cols)][] = $id;
                        }
                        foreach ($same as $cols => $ids) {
                            DB::table($table)->whereIn('id', $ids)->update(unserialize($cols, ['allowed_classes' => false]));
                        }
                    });
                }
            });

        $this->info($apply ? 'Written.' : 'Dry run: nothing written.');
        foreach ($counts as $kind => $n) {
            $this->line(sprintf('  %-12s %8d', $kind, $n));
        }
        arsort($unranged);
        $this->line('-- dates with no range (pattern, copies)');
        foreach (array_slice($unranged, 0, (int) $this->option('show'), true) as $pattern => $n) {
            $this->line(sprintf('  %6d  %s', $n, $pattern));
        }

        if ($this->option('index')) {
            $this->reindex(array_values(array_unique($toIndex)));
        }

        return self::SUCCESS;
    }

    /**
     * Sends the search documents of the copies at a pace the engine keeps up with, and brings the scribes tied to them
     * in step (Person::refreshScribesOf: the years and centuries they copied in), as saving a copy does.
     */
    private function reindex(array $ids): void
    {
        $done = 0;
        foreach (array_chunk($ids, max(1, (int) $this->option('chunk'))) as $chunk) {
            $this->waitForEngine();
            // The same loading as scout:import
            (new Manuscript)->makeAllSearchableUsing(Manuscript::query())->whereIn('manuscripts.id', $chunk)->get()->searchable();
            Person::refreshScribesOf($chunk);
            $done += count($chunk);
            $this->line("  reindexed {$done} of " . count($ids) . ' copies');
            sleep(max(0, (int) $this->option('sleep')));
        }
    }

    /** Holds the next batch back while Meilisearch still has earlier ones to work through */
    private function waitForEngine(): void
    {
        if (config('scout.driver') !== 'meilisearch') {
            return;
        }
        $limit = max(0, (int) $this->option('max-queued'));
        $client = app(\Meilisearch\Client::class);
        while ($client->getTasks((new \Meilisearch\Contracts\TasksQuery)->setStatuses(['enqueued', 'processing'])->setLimit(1))->getTotal() > $limit) {
            sleep(5);
        }
    }
}
