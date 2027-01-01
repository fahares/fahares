<?php

namespace App\Console\Commands;

use App\Models\Entity;
use App\Statements\Readers\CatalogueFill;
use App\Statements\ShadowLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The nightly sweep of the shadow period (backlog item 206, step 14.845; docs/plans/statement-model-phase2.md, step 5).
 * While «scribe» is at the stage «shadow» the records' columns are still written by today's code, with or without a
 * model event. Each night this brings the attestations in step with the columns (the readers of phase 2, which write
 * nothing where nothing changed), builds the statements of what changed, and compares the records that changed and
 * the ones that differed before with their columns. A difference that is new is listed; --report lists the ones that
 * appeared since the baseline and still stand.
 *
 * @reviewed-ok writes the statement model's tables only (through the readers, the rebuild and the shadow log), never a
 * record's columns
 */
class StatementsNightlyCommand extends Command
{
    protected $signature = 'statements:nightly
        {--all : Compare every copy, not only the ones that changed or differed before}
        {--no-fill : Do not read the columns and the catalogues again: rebuild and compare only}
        {--baseline : After comparing, mark every difference that stands as read: the shadow period is counted from here}
        {--report : Write nothing: list the differences that appeared since the baseline and still stand}';

    protected $description = 'Shadow period: bring the attestations in step with the columns, rebuild, and log the differences';

    public function handle(ShadowLog $log): int
    {
        if ($this->option('report')) {
            return $this->report();
        }
        $started = now();
        $this->callSilently('statements:sync-properties');

        if (! $this->option('no-fill')) {
            $this->step('statements:fill', ['property' => 'scribe']);
            $this->step('statements:fill', ['property' => 'scribe', '--reviewed' => true]);
            // the catalogues whose own lines were read before are read again: an entry tied to a copy since then speaks too
            $read = DB::table('attestations as a')->join('source_entries as e', 'e.id', '=', 'a.source_entry_id')
                ->join('sources as s', 's.id', '=', 'e.source_id')->where('a.method', CatalogueFill::METHOD)->whereNotNull('a.reader')
                ->distinct()->get(['s.code', 'a.reader']);
            foreach ($read as $catalogue) {
                $this->step('statements:fill', ['property' => 'scribe', '--catalogue' => $catalogue->code, '--reader' => $catalogue->reader]);
            }
        }
        // a record removed by code that did not tell the model: its entity is built again, to say nothing
        if ($removed = (new \App\Statements\Gateway())->removedRecords()) {
            $this->line("{$removed} entity(ies) of a removed record marked to be built again.");
        }
        // a copy whose stored choice among its sayings is not what the rules give now: its sources' order moved without
        // a word to the model (step 14.975)
        if ($stale = count((new \App\Statements\Gateway())->staleChoices())) {
            $this->line("{$stale} copy(ies) with a stale choice among their sayings marked to be built again.");
        }
        $this->step('statements:rebuild');
        // building a copy again marks the people it names: they are taken up in a second pass, so none waits a night
        if (\App\Statements\Refresh::stale()->exists()) {
            $this->step('statements:rebuild');
        }

        $entities = Entity::query()->where('type', Entity::MANUSCRIPT)->whereNull('merged_into_id')
            // a removed copy has no columns to compare
            ->whereIn('record_id', DB::table('manuscripts')->select('id'));
        if (! $this->option('all')) {
            // what was rebuilt or attested since the last night, and what differed before
            $entities->where(fn ($q) => $q->where('updated_at', '>=', $started->copy()->subHours(25))
                ->orWhereIn('id', ShadowLog::open()->select('entity_id')));
        }
        $tally = ['compared' => 0, 'new' => [], 'open' => 0, 'resolved' => 0];
        $entities->orderBy('id')->chunkById(1000, function ($chunk) use ($log, &$tally) {
            $one = $log->compare($chunk);
            $tally = ['compared' => $tally['compared'] + $one['compared'], 'new' => array_merge($tally['new'], $one['new']),
                'open' => $tally['open'] + $one['open'], 'resolved' => $tally['resolved'] + $one['resolved']];
        });
        $tally['resolved'] += $log->closeRemoved();
        $list = (new \App\Statements\ReviewList())->sweep('scribe');
        $this->line("review list: {$list['found']} found, {$list['new']} new, {$list['gone']} gone");
        if ($this->option('baseline')) {
            $this->info($log->baseline() . ' difference(s) marked as read: the baseline.');
        }

        $this->info(sprintf('%d copies compared: %d new difference(s), %d seen before, %d gone. Standing now: %d, of them %d since the baseline.',
            $tally['compared'], count($tally['new']), $tally['open'], $tally['resolved'], ShadowLog::open()->count(), ShadowLog::unexplained()->count()));
        if ($decided = ShadowLog::byReviewer()->count()) {
            $this->line("{$decided} more differ by a reviewer's decision on the statements' page.");
        }
        if ($tally['new'] !== [] && ! $this->option('baseline')) {
            $copies = Entity::query()->whereIn('id', array_slice($tally['new'], 0, 50))->pluck('record_id')->implode(', ');
            $this->warn('new: copies ' . $copies . (count($tally['new']) > 50 ? ', …' : ''));
        }

        return self::SUCCESS;
    }

    private function step(string $command, array $arguments = []): void
    {
        $this->callSilently($command, $arguments) === self::SUCCESS
            ? $this->line("{$command} " . json_encode($arguments, JSON_UNESCAPED_UNICODE) . ': done')
            : $this->warn("{$command} " . json_encode($arguments, JSON_UNESCAPED_UNICODE) . ' did not end well: run it by hand to see why.');
    }

    private function report(): int
    {
        $rows = ShadowLog::unexplained()->join('entities', 'entities.id', '=', ShadowLog::TABLE . '.entity_id')
            ->orderBy('first_seen_at')->get(['entities.record_id', 'property', 'columns', 'first_seen_at']);
        foreach ($rows as $row) {
            $this->line("copy {$row->record_id}, {$row->property}, since {$row->first_seen_at}: " . mb_substr($row->columns, 0, 300));
        }
        $this->info(sprintf('%d difference(s) since the baseline, %d standing in all (%d read before).', $rows->count(), ShadowLog::open()->count(),
            ShadowLog::open()->where('baseline', true)->count()));

        return self::SUCCESS;
    }
}
