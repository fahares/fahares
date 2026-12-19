<?php

namespace App\Console\Commands;

use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Support\Certainty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reindexes the manuscripts and works whose search document has a field of doubt set (backlog item 18, step 14.773):
 * copy_hedged, place_hedged, hedged_scribe_ids and hedged_author_ids of a copy, era_hedged and hedged_author_ids of a
 * work. Every other document needs nothing: the option «no_hedged» asks for «!= true» and «NOT … =», which a document
 * without the field passes. Run once after scout:sync-index-settings made the fields filterable; from then on a save
 * reindexes the record as before. Paced like fahares:reindex-work-estimates, and safe to run again.
 */
class ReindexHedgedCommand extends Command
{
    protected $signature = 'fahares:reindex-hedged
        {--works : Only the works}
        {--manuscripts : Only the manuscripts}
        {--count : Count the records and send nothing}
        {--chunk=200 : Records per batch}
        {--sleep=1 : Seconds to rest after each batch}
        {--max-queued=1 : Wait while Meilisearch has more tasks than this waiting or in work}';

    protected $description = 'Reindex the manuscripts and works whose search document carries a field of doubt';

    public function handle(): int
    {
        $levels = [Certainty::PROBABLE, Certainty::DOUBTFUL];
        $hedgedAuthors = DB::table('work_people')->where('role', WorkPerson::AUTHOR)->whereIn('certainty', $levels)->select('work_id');
        $sets = [];
        if (! $this->option('works')) {
            $sets['manuscripts'] = [new Manuscript, DB::table('manuscripts')->where(fn ($q) => $q->whereIn('copy_date_certainty', $levels)
                ->orWhereIn('copy_place_certainty', $levels)->orWhereIn('scribe_certainty', $levels)
                ->orWhereIn('id', DB::table('manuscript_people')->where('role', ManuscriptPerson::SCRIBE)->whereIn('certainty', $levels)->select('manuscript_id'))
                ->orWhereIn('work_id', $hedgedAuthors))->pluck('id')];
        }
        if (! $this->option('manuscripts')) {
            // a part may read its date or author from its whole: its own document is built from that, so the parts of
            // a hedged whole go too
            $ids = DB::table('works')->where(fn ($q) => $q->whereIn('composition_date_certainty', $levels)
                ->orWhereIn('author_id', DB::table('people')->whereIn('death_certainty', $levels)->select('id'))
                ->orWhereIn('id', $hedgedAuthors))->pluck('id');
            $sets['works'] = [new Work, $ids->merge(DB::table('work_relations')->where('type', \App\Support\WorkParts::TYPE)->whereIn('related_work_id', $ids)->pluck('work_id'))];
        }

        foreach ($sets as $noun => [$model, $ids]) {
            $ids = $ids->map(fn ($id) => (int) $id)->unique()->sort()->values();
            $this->line("{$noun}: {$ids->count()}");
            if ($this->option('count')) {
                continue;
            }
            $done = 0;
            foreach ($ids->chunk(max(1, (int) $this->option('chunk'))) as $chunk) {
                $this->waitForEngine();
                // The same loading as scout:import
                $model->makeAllSearchableUsing($model->newQuery())->whereIn($model->getTable() . '.id', $chunk->all())->get()->searchable();
                $done += $chunk->count();
                $this->line("  reindexed {$done} of {$ids->count()} {$noun} (up to #{$chunk->last()})");
                sleep(max(0, (int) $this->option('sleep')));
            }
        }

        return self::SUCCESS;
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
