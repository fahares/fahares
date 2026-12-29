<?php

namespace App\Console\Commands;

use App\Support\SiteMetrics;
use Illuminate\Console\Command;

/** Folds the noted 404s and route timings into their daily tables (step 14.535); run every minute */
class FlushSiteMetricsCommand extends Command
{
    protected $signature = 'fahares:flush-site-metrics {--all : Also the files of the last two minutes, which may still be written to} {--prune : Also drop the rows past their keeping}';

    protected $description = 'Fold the noted 404s and route timings into their daily tables';

    public function handle(): int
    {
        $n = SiteMetrics::flush((bool) $this->option('all'));
        if ($n || $this->getOutput()->isVerbose()) {
            $this->info("{$n} noted requests folded.");
        }
        if ($this->option('prune')) {
            $this->info(SiteMetrics::prune() . ' old rows dropped.');
            $this->info(\App\Support\PageOverflows::prune() . ' old page overflows dropped.');
            $this->info(\App\Support\DeskUsage::prune() . ' old desk use rows dropped.');
            $this->info(\App\Support\BotTrap::prune() . ' past bot trap bans dropped.');
        }

        return self::SUCCESS;
    }
}
