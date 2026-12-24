<?php

namespace App\Console\Commands;

use App\Models\Entity;
use App\Statements\Projector;
use App\Statements\Refresh;
use App\Statements\Registry;
use Illuminate\Console\Command;

/**
 * The auditing sweep of the statement model (backlog item 206, step 14.798; docs/plans/statement-model.md, section
 * 9): statements are a pure function of attestations and judgements, and columns of statements, so a part of the
 * entities is computed again and compared with what is stored.
 *
 *   - Drift: an entity that was not stale and whose rebuild changed a row. Something wrote around the gateway, or a
 *     rule changed without a full rebuild. The rebuild has put the rows right; the command fails so it is seen.
 *   - Columns: for a property at the stage «live», a column that is not what its statements give. With --shadow,
 *     the same for the properties at the stage «shadow», as a count only: there the columns are still today's.
 *
 * Each run takes the next entities after where the last one of the day's seed points, so the nightly runs go round
 * all of them.
 *
 * @reviewed-ok writes the statement model's tables only, by rebuilding; a record's columns are read and compared
 */
class AuditStatementsCommand extends Command
{
    protected $signature = 'statements:audit
        {--sample=500 : How many entities to compute again}
        {--from= : Start at this entity id (default: a place that moves with the day)}
        {--type= : Only entities of this type}
        {--shadow : Also count the differences of properties at the stage «shadow»}';

    protected $description = 'Compute a part of the entities\' statements again and compare with what is stored';

    public function handle(Refresh $refresh, Projector $projector): int
    {
        $sample = (int) $this->option('sample');
        $max = (int) Entity::query()->max('id');
        $from = $this->option('from') !== null ? (int) $this->option('from')
            : ($max ? 1 + (intdiv(now()->timestamp, 86400) * $sample) % $max : 1);

        $entities = Entity::query()->where('id', '>=', $from)->whereNull('merged_into_id')
            ->when($this->option('type'), fn ($q, $type) => $q->where('type', $type))->orderBy('id')->limit($sample)->get();

        $drifted = 0;
        $columns = [];
        $shadow = [];
        foreach ($entities as $entity) {
            $wasStale = $entity->isStale();
            $lines = $refresh->drift($entity);
            if ($lines !== [] && ! $wasStale) {
                $drifted++;
                $this->warn("{$entity->type} {$entity->record_id} (entity {$entity->id}):");
                foreach ($lines as $line) {
                    $this->line("  {$line}");
                }
            }
            foreach ($projector->differences($entity) as $column => $difference) {
                $stage = Registry::get(explode('.', $column)[0])->stage;
                if ($stage === 'live') {
                    $columns[$column] = ($columns[$column] ?? 0) + 1;
                    $this->warn("{$entity->type} {$entity->record_id}: {$column} is " . json_encode($difference['current'], JSON_UNESCAPED_UNICODE)
                        . ', the statements give ' . json_encode($difference['computed'], JSON_UNESCAPED_UNICODE));
                } elseif ($stage === 'shadow' && $this->option('shadow')) {
                    $shadow[$column] = ($shadow[$column] ?? 0) + 1;
                }
            }
        }

        $this->info(sprintf('%d entities from %d: %d drifted, %d column difference(s).', $entities->count(), $from, $drifted, array_sum($columns)));
        foreach ($shadow as $column => $count) {
            $this->line("shadow {$column}: {$count}");
        }

        return $drifted || $columns ? self::FAILURE : self::SUCCESS;
    }
}
