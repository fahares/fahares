<?php

namespace Tests\Feature;

use App\Console\Commands\LinkCoverageCommand;
use Tests\TestCase;

/**
 * Step 14.743: the monthly watch. A counter of what is linked that fell by more than 2% (and by 5 at least) since the
 * last run is a drop; a small move of a sampled source, a rise, or a source new to the run is not.
 */
class LinkCoverageWatchTest extends TestCase
{
    public function test_a_fall_of_a_watched_counter_is_a_drop()
    {
        $old = [
            'monzavi' => ['code' => 'monzavi', 'cites' => '9000', 'text' => '4000', 'stored_links' => '100', 'unread_pairs' => '50'],
            'fankha' => ['code' => 'fankha', 'cites' => '1000', 'text' => '10', 'stored_links' => '0'],
        ];
        $rows = [
            ['code' => 'monzavi', 'cites' => 8700, 'text' => 3990, 'stored_links' => 103, 'unread_pairs' => 10],
            ['code' => 'fankha', 'cites' => 1000, 'text' => 6, 'stored_links' => 0],
            ['code' => 'rayhana', 'cites' => 5, 'text' => 0, 'stored_links' => 922],
        ];

        // monzavi's citations fell 3.3%; its text links 0.25% (no drop); fankha's text by 4, under 5; unread pairs are not watched
        $this->assertSame([['monzavi', 'cites', 9000, 8700]], LinkCoverageCommand::drops($old, $rows));
    }
}
