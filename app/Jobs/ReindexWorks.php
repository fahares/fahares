<?php

namespace App\Jobs;

use App\Models\Manuscript;
use App\Models\Work;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Writes the search documents of some works and of their copies again, in the queue: e.g. after a subject they carry
 * is renamed in the edit mode (backlog item 67, step 14.459), which may touch thousands of them.
 */
class ReindexWorks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    /** @param  list<int>  $works */
    public function __construct(public array $works) {}

    public function handle(): void
    {
        foreach (array_chunk($this->works, 500) as $ids) {
            Work::whereIn('id', $ids)->searchable();
            Manuscript::whereIn('work_id', $ids)->searchable();
        }
    }
}
