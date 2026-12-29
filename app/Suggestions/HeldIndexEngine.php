<?php

namespace App\Suggestions;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Engines\NullEngine;

/**
 * The search index while a review run is inside its transaction (step 14.887): what the run would index or drop is
 * only noted here. ReviewDesk sends it on after a commit and forgets it after a rehearsal or a refusal, so the index
 * never holds what the database rolled back.
 */
class HeldIndexEngine extends NullEngine
{
    /** @var array<string, Model> the records touched, by class and key; the last touch stands */
    private array $touched = [];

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
            $this->touched[$model::class . '#' . $model->getKey()] = $model;
        }
    }

    public function count(): int
    {
        return count($this->touched);
    }

    /** After the commit: each record as the database now has it goes to the real index, a removed one leaves it */
    public function release(): void
    {
        foreach ($this->touched as $model) {
            $fresh = $model->newQueryWithoutScopes()->find($model->getKey());
            if ($fresh && $fresh->shouldBeSearchable()) {
                $fresh->searchable();
            } else {
                $model->unsearchable();
            }
        }
        $this->touched = [];
    }
}
