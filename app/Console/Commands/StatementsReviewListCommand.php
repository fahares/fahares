<?php

namespace App\Console\Commands;

use App\Statements\Checks\Checks;
use Illuminate\Console\Command;

/**
 * The records of a property that a reviewer should look at (backlog item 206, step 14.821): what its checks point at
 * (App\Statements\Checks). Reads only: nothing is decided or changed here.
 */
class StatementsReviewListCommand extends Command
{
    protected $signature = 'statements:review-list
        {property=scribe : The property (its key in the registry)}
        {--check= : Only this check}
        {--export= : Write the list to this file (check, record, why; tab-separated)}';

    protected $description = 'List the records whose statements of a property need a reviewer\'s eye';

    public function handle(): int
    {
        $checks = Checks::of($this->argument('property'));
        if ($only = $this->option('check')) {
            $checks = array_values(array_filter($checks, fn ($check) => $check->key() === $only));
        }
        if ($checks === []) {
            $this->error('No such check for this property.');

            return self::FAILURE;
        }

        $file = $this->option('export') ? fopen($this->option('export'), 'w') : null;
        if ($file) {
            fwrite($file, "check\trecord\twhy\n");
        }
        foreach ($checks as $check) {
            $count = 0;
            foreach ($check->find() as $found) {
                $count++;
                if ($file) {
                    fwrite($file, "{$check->key()}\t{$found['record']}\t" . str_replace(["\t", "\n"], ' ', $found['why']) . "\n");
                } elseif ($count <= 20) {
                    $this->line("  {$found['record']}: {$found['why']}");
                }
            }
            $this->info("{$check->key()}: {$count}");
        }
        if ($file) {
            fclose($file);
        }

        return self::SUCCESS;
    }
}
