<?php

namespace App\Console\Commands;

use App\Models\Entity;
use App\Statements\Refresh;
use Illuminate\Console\Command;

/**
 * Builds the statements of entities again from their attestations and judgements (backlog item 206, step 14.798).
 * Without an option it takes the queue: the entities something was written about since their last rebuild. With
 * --all it takes every entity, for after a change of the rules (a comparison rule, the order of sources). It goes by
 * id in batches and says where it is, so a run that stopped goes on with --from.
 *
 * @reviewed-ok writes the statement model's tables only (statements, judgements' placement, entities' versions), never
 * a record's columns: no property is projected to them yet
 */
class RebuildStatementsCommand extends Command
{
    protected $signature = 'statements:rebuild
        {--all : Every entity, not only the stale ones}
        {--bare-names : Every entity that holds a bare name beside a recognised one: for after a change of how names are recognised}
        {--type= : Only entities of this type (manuscript, work, person, ...)}
        {--from= : Start at this entity id}
        {--to= : Stop after this entity id}
        {--limit= : Rebuild at most this many}
        {--chunk=500 : Entities read at a time}';

    protected $description = 'Rebuild the statements of stale entities, or of all of them';

    /** @return list<int> the entities with a statement by a bare name and one valued with an entity */
    private function withBareNames(): array
    {
        return \Illuminate\Support\Facades\DB::table('statements')->groupBy('subject_entity_id')
            ->havingRaw("SUM(value_key LIKE 'n:%') > 0 AND SUM(value_key LIKE 'e:%') > 0")->pluck('subject_entity_id')->all();
    }

    public function handle(Refresh $refresh): int
    {
        $done = 0;
        $last = max(0, (int) $this->option('from') - 1);
        $limit = $this->option('limit') === null ? PHP_INT_MAX : (int) $this->option('limit');
        $started = microtime(true);

        while ($done < $limit) {
            $query = ($this->option('all') || $this->option('bare-names') ? Entity::query() : Refresh::stale())->where('id', '>', $last)
                ->when($this->option('bare-names'), fn ($q) => $q->whereIn('id', $mixed ??= $this->withBareNames()))
                ->when($this->option('type'), fn ($q, $type) => $q->where('type', $type))
                ->when($this->option('to'), fn ($q, $to) => $q->where('id', '<=', (int) $to));
            $entities = $query->orderBy('id')->limit(min((int) $this->option('chunk'), $limit - $done))->get();
            if ($entities->isEmpty()) {
                break;
            }
            foreach ($entities as $entity) {
                $refresh->entity($entity);
            }
            $done += $entities->count();
            $last = $entities->last()->id;
            $this->line(sprintf('%d rebuilt, up to entity %d (%.1f ms each)', $done, $last, 1000 * (microtime(true) - $started) / $done));
        }

        $this->info("{$done} rebuilt." . ($done ? " To go on from here: --from=" . ($last + 1) : ''));

        return self::SUCCESS;
    }
}
