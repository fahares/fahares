<?php

namespace App\Console\Commands;

use App\Models\Source;
use App\Sources\FormFit;
use Illuminate\Console\Command;

/**
 * Which order of volume and page a citing source writes a catalogue's citations in (step 14.509): the counts of
 * citations whose page holds a copy of the citing entry's work under each order, before a citation form is made for the
 * pair (docs/plans/page-text-linking-all-sources.md, stage 2). Reads only.
 */
class FitCitationFormCommand extends Command
{
    protected $signature = 'sources:fit-citation-form
        {citing : Code of the source whose texts cite}
        {cited : Code of the source cited}
        {--name=* : A name the citing source writes the cited one with, as printed}';

    protected $description = 'Count which order of volume and page lands a citing source\'s citations of a catalogue on a copy of the same work';

    public function handle(FormFit $fit): int
    {
        $citing = Source::where('code', $this->argument('citing'))->first();
        $cited = Source::where('code', $this->argument('cited'))->first();
        if (! $citing || ! $cited || ! $this->option('name')) {
            $this->error('Give a known citing source, a known cited source and at least one --name');

            return self::FAILURE;
        }
        $r = $fit->measure($citing, $cited, $this->option('name'));
        $this->line(sprintf('%s → %s: %d citations; volume first %d, page first %d, both %d, neither %d',
            $citing->code, $cited->code, $r['citations'], $r['volume_first'], $r['page_first'], $r['both'], $r['neither']));
        foreach ($r['examples'] as $key => $examples) {
            $this->line("    {$key}: " . implode(' | ', $examples));
        }

        return self::SUCCESS;
    }
}
