<?php

namespace App\Console\Commands;

use App\Statements\Registry;
use Illuminate\Console\Command;

/**
 * Brings the `properties` table in step with the registry in code (backlog item 206, step 14.790). It writes only
 * that table. Run it after a release that adds or changes a property definition.
 *
 * @reviewed-ok writes the `properties` table only, never a record's columns
 */
class SyncPropertiesCommand extends Command
{
    protected $signature = 'statements:sync-properties {--check : Only list what differs, and fail when something does}';

    protected $description = 'Bring the properties table in step with the statement model\'s registry';

    public function handle(): int
    {
        if ($this->option('check')) {
            $drift = Registry::drift();
            foreach ($drift as $line) {
                $this->line($line);
            }
            $this->info($drift === [] ? 'In step.' : count($drift) . ' difference(s).');

            return $drift === [] ? self::SUCCESS : self::FAILURE;
        }

        $report = Registry::sync();
        $this->info('Created: ' . (implode(', ', $report['created']) ?: '-'));
        $this->info('Updated: ' . (implode(', ', $report['updated']) ?: '-'));
        if ($report['orphaned']) {
            $this->warn('Rows with no definition (left alone): ' . implode(', ', $report['orphaned']));
        }

        return self::SUCCESS;
    }
}
