<?php

namespace App\Console\Commands;

use App\Models\Entity;
use App\Models\Manuscript;
use App\Statements\OtherSayings;
use App\Statements\Projector;
use App\Statements\Refresh;
use App\Statements\Registry;
use App\Statements\ReviewList;
use App\Statements\ShadowLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The cutover of a property (backlog item 206, step 14.930; docs/plans/statement-model-phase2.md, «دستور کار چرخش»):
 * once the property is live, the records whose columns differ from the statements are laid out from the statements,
 * and the search documents of the copies with another saying are written again. Only those records: a record with no
 * difference already holds what the model gives. Which records differ is not taken from the shadow log as it stands
 * (step 14.975): the copies whose stored choice among their sayings is stale are built again first, and then every
 * copy is compared, since the nightly compare reads only what changed and a stale choice hides a difference.
 *
 * Without --apply nothing is written: it says what stands in the way and how many records would change. It refuses
 * while the property is in shadow, since the switch is the user's (STATEMENTS_LIVE) and comes after a backup.
 *
 * What a reviewer decided is not touched: the columns are written from the statements, where a decision stands above
 * every source (App\Statements\Effective).
 */
class StatementsCutoverCommand extends Command
{
    protected $signature = 'statements:cutover {property=scribe}
        {--apply : Write the columns and the search documents; without it only the counts are shown}
        {--limit= : Lay out at most this many records (a trial run)}';

    protected $description = 'Cutover: lay the columns of a live property out from its statements, where they differ';

    public function handle(Refresh $refresh, Projector $projector): int
    {
        $property = (string) $this->argument('property');
        if (! Registry::has($property)) {
            $this->error("No property «{$property}».");

            return self::FAILURE;
        }
        $differing = ShadowLog::open()->where('property', $property)->distinct()->orderBy('entity_id')->pluck('entity_id');
        $waiting = DB::table(ReviewList::TABLE)->where('property', $property)->whereNull('gone_at')->whereNull('closed_at')
            ->selectRaw('reason, count(*) as n')->groupBy('reason')->pluck('n', 'reason');
        $live = Registry::live($property);

        $this->line("property: {$property}, stage: " . ($live ? 'live' : 'shadow'));
        $this->line('records whose columns differ from the statements: ' . $differing->count()
            . ' (' . ShadowLog::unexplained()->where('property', $property)->distinct()->count('entity_id') . ' since the baseline and unexplained)');
        if ($property === 'scribe') {
            [$kept, $gone] = $this->losing();
            $this->line('copies that lose a person from their scribes: ' . (count($kept) + count($gone)) . ' (' . count($kept) . ' keep him as another saying)'
                . ($gone === [] ? '' : '; gone altogether: ' . implode(', ', $gone)));
        }
        $this->line('open items of the review list: ' . $waiting->sum() . ($waiting->isEmpty() ? '' : ' (' . $waiting->map(fn ($n, $reason) => "{$reason} {$n}")->implode(', ') . ')'));
        if (! $live) {
            $this->warn("«{$property}» is in shadow: nothing to lay out. The cutover begins with a backup and STATEMENTS_LIVE.");

            return $this->option('apply') ? self::FAILURE : self::SUCCESS;
        }
        $others = $property === 'scribe' ? OtherSayings::copies() : [];
        $this->line('copies with another saying that names a person (search documents to write): ' . count($others));
        if (! $this->option('apply')) {
            $this->info('Nothing written. With --apply the records above are laid out and those search documents written.');

            return self::SUCCESS;
        }

        if ($this->option('limit') === null) {
            $differing = $this->compareAll($property, $refresh);
        }
        $limit = $this->option('limit') === null ? PHP_INT_MAX : (int) $this->option('limit');
        $done = $changed = 0;
        $started = microtime(true);
        foreach ($differing->take($limit)->chunk(200) as $ids) {
            foreach (Entity::query()->whereIn('id', $ids)->orderBy('id')->get() as $entity) {
                $before = $projector->held($entity);
                $refresh->entity($entity);
                $changed += (int) ($projector->held($entity->fresh()) !== $before);
                $done++;
            }
            $this->line(sprintf('%d laid out, %d changed (%.0f ms each)', $done, $changed, 1000 * (microtime(true) - $started) / max(1, $done)));
        }
        foreach (array_chunk($others, 200) as $ids) {
            Manuscript::query()->whereIn('id', $ids)->get()->searchable();
        }
        $this->info("{$done} records laid out, {$changed} changed; " . count($others) . ' search documents written. Next: statements:nightly, which must find no difference left.');

        return self::SUCCESS;
    }

    /**
     * The copies whose open difference takes a person out of their scribes' rows (step 14.991): a link to a person is
     * what a reader loses without seeing it, so the cutover names them before anything is written.
     *
     * @return array{0: list<int>, 1: list<int>} copy ids: those where every such person stays as another saying, and the rest
     */
    private function losing(): array
    {
        $kept = [];
        $gone = [];
        $scribe = \App\Models\Property::byKey('scribe')->id;
        foreach (ShadowLog::open()->where('property', 'scribe')->orderBy('entity_id')->get(['entity_id', 'columns']) as $row) {
            $rows = json_decode((string) $row->columns, true)['manuscript_people'] ?? null;
            if ($rows === null) {
                continue;
            }
            $lost = array_diff(array_filter(array_column($rows['current'] ?? [], 'person_id')), array_filter(array_column($rows['computed'] ?? [], 'person_id')));
            if ($lost === []) {
                continue;
            }
            $copy = (int) DB::table('entities')->where('id', $row->entity_id)->value('record_id');
            $said = DB::table('statements as s')->join('entities as named', 'named.id', '=', 's.value_entity_id')
                ->where('s.subject_entity_id', $row->entity_id)->where('s.property_id', $scribe)->whereNull('s.basis')
                ->where('s.status', \App\Models\Statement::STATUS_ALTERNATIVE)->where('named.type', \App\Models\Entity::PERSON)
                ->whereIn('named.record_id', $lost)->distinct()->count('named.record_id');
            if ($said === count($lost)) {
                $kept[] = $copy;
            } else {
                $gone[] = $copy;
            }
        }

        return [$kept, $gone];
    }

    /**
     * Every copy compared anew, after the ones with a stale choice were built again: the records that differ now.
     *
     * @return \Illuminate\Support\Collection<int, int> entity ids
     */
    private function compareAll(string $property, Refresh $refresh): \Illuminate\Support\Collection
    {
        $stale = (new \App\Statements\Gateway())->staleChoices();
        foreach (array_chunk($stale, 200) as $ids) {
            Entity::query()->whereIn('id', $ids)->get()->each(fn (Entity $entity) => $refresh->entity($entity));
        }
        $this->line(count($stale) . ' copies with a stale choice among their sayings built again.');
        $log = new ShadowLog();
        $compared = $new = 0;
        Entity::query()->where('type', Entity::MANUSCRIPT)->whereNull('merged_into_id')
            ->whereIn('record_id', DB::table('manuscripts')->select('id'))->orderBy('id')
            ->chunkById(1000, function ($chunk) use ($log, &$compared, &$new) {
                $one = $log->compare($chunk);
                $compared += $one['compared'];
                $new += count($one['new']);
            });
        $this->line("{$compared} copies compared: {$new} differ that were not in the shadow log.");

        return ShadowLog::open()->where('property', $property)->distinct()->orderBy('entity_id')->pluck('entity_id');
    }
}
