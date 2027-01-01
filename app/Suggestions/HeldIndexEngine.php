<?php

namespace App\Suggestions;

use App\Models\Work;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\NullEngine;

/**
 * The search index while a review run is inside its transaction (step 14.887): what the run would index or drop is
 * only noted here. ReviewDesk sends it on after a commit and forgets it after a rehearsal or a refusal, so the index
 * never holds what the database rolled back.
 *
 * A command that writes many records runs inside during() for the speed (step 14.964): an import sent each copy to the
 * index about four times, one document at a time, and the engine was busy for the 98 minutes of a run of 12,000 copies.
 */
class HeldIndexEngine extends NullEngine
{
    /** Records sent in one request; a work's document reads all its copies */
    private const BATCH = 250;

    private const WORKS = 50;

    /** @var array<class-string<Model>, array<int, true>> the ids of the records touched, by class */
    private array $touched = [];

    /**
     * Runs $work with the search index held back: each record it touched goes there once at the end, as the database then
     * has it, also when the run stops on an error. A run that is killed sends nothing.
     *
     * @param  callable(int): void|null  $report  given the number of records, before they are sent
     */
    public static function during(callable $work, ?callable $report = null): mixed
    {
        $held = new self;
        $driver = config('scout.driver');
        // the manager keeps the engine it made: forget it, or a second run of this process would write to the first run's
        app(EngineManager::class)->forgetEngines();
        app(EngineManager::class)->extend('held', fn () => $held);
        config(['scout.driver' => 'held']);
        try {
            return $work();
        } finally {
            config(['scout.driver' => $driver]);
            app(EngineManager::class)->forgetEngines();
            $report && $report($held->count());
            $held->release();
        }
    }

    public function update($models)
    {
        $this->note($models);
    }

    public function delete($models)
    {
        $this->note($models);
    }

    private function note(iterable $models): void
    {
        foreach ($models as $model) {
            $this->touched[$model::class][$model->getKey()] = true;
        }
    }

    public function count(): int
    {
        return array_sum(array_map('count', $this->touched));
    }

    /** After the commit: each record as the database now has it goes to the real index, a removed one leaves it */
    public function release(): void
    {
        foreach ($this->touched as $class => $ids) {
            foreach (array_chunk(array_keys($ids), $class === Work::class ? self::WORKS : self::BATCH) as $chunk) {
                $model = new $class;
                // with the relations of a full import of the index, read for the batch and not for each record
                // (the method is Scout's own, protected, where the model has none)
                $found = (fn ($query) => $this->makeAllSearchableUsing($query))->call($model, $model->newQueryWithoutScopes())->whereKey($chunk)->get();
                [$shown, $hidden] = $found->partition(fn (Model $record) => $record->shouldBeSearchable());
                foreach (array_diff($chunk, $found->modelKeys()) as $id) {
                    $hidden->push((new $class)->forceFill([$model->getKeyName() => $id]));
                }
                $shown->isNotEmpty() && $shown->searchable();
                $hidden->isNotEmpty() && $hidden->unsearchable();
            }
        }
        $this->touched = [];
    }
}
