<?php

namespace App\Statements;

use App\Models\Entity;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The log of where records' columns and their statements differ while a property is at the stage «shadow» (backlog
 * item 206, step 14.845). The columns are still written by today's code and the statements follow them a night
 * behind; the shadow period ends when no difference appears that was not read before it began (`baseline`).
 */
final class ShadowLog
{
    public const TABLE = 'statement_shadow_differences';

    public function __construct(private readonly Projector $projector = new Projector())
    {
    }

    /**
     * Compares these entities and brings their rows in step: a difference not seen before is new, one seen again is
     * kept, and one that is gone is closed. A closed one that comes back is new again.
     *
     * @param  iterable<Entity>  $entities
     * @return array{compared: int, new: list<int>, open: int, resolved: int} `new` holds entity ids
     */
    public function compare(iterable $entities): array
    {
        $tally = ['compared' => 0, 'new' => [], 'open' => 0, 'resolved' => 0];
        $now = now();
        foreach ($entities as $entity) {
            $tally['compared']++;
            $found = [];
            foreach ($this->projector->differences($entity) as $column => $difference) {
                [$property, $name] = explode('.', $column, 2);
                $found[$property][$name] = $difference;
            }
            $rows = DB::table(self::TABLE)->where('entity_id', $entity->id)->get()->keyBy('property');
            foreach ($found as $property => $columns) {
                $row = $rows->get($property);
                $json = json_encode($columns, JSON_UNESCAPED_UNICODE);
                if ($row && $row->resolved_at === null) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['columns' => $json, 'last_seen_at' => $now]);
                    $tally['open']++;
                } elseif ($row) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['columns' => $json, 'baseline' => false, 'first_seen_at' => $now,
                        'last_seen_at' => $now, 'resolved_at' => null]);
                    $tally['new'][] = $entity->id;
                } else {
                    DB::table(self::TABLE)->insert(['entity_id' => $entity->id, 'property' => $property, 'columns' => $json,
                        'first_seen_at' => $now, 'last_seen_at' => $now]);
                    $tally['new'][] = $entity->id;
                }
            }
            foreach ($rows as $property => $row) {
                if (! isset($found[$property]) && $row->resolved_at === null) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['resolved_at' => $now]);
                    $tally['resolved']++;
                }
            }
        }

        return $tally;
    }

    /**
     * Closes the differences of copies that were removed since: there are no columns to differ from (step 14.854).
     *
     * @return int how many
     */
    public function closeRemoved(): int
    {
        return self::open()->whereIn('entity_id', Entity::query()->where('type', Entity::MANUSCRIPT)
            ->whereNotIn('record_id', DB::table('manuscripts')->select('id'))->select('id'))->update(['resolved_at' => now()]);
    }

    /** Every difference that stands now is one read before the shadow period: the period is counted from here. */
    public function baseline(): int
    {
        return self::open()->where('baseline', false)->update(['baseline' => true]);
    }

    /** Whether the shadow period has begun: a baseline was taken. Before it the scheduler runs nothing. */
    public static function begun(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('baseline', true)->exists();
    }

    /** The differences that stand now. */
    public static function open(): Builder
    {
        return DB::table(self::TABLE)->whereNull('resolved_at');
    }

    /**
     * The differences that appeared after the baseline and still stand: what the shadow period must not have. A copy a
     * reviewer decided on the statements' own page is not among them (step 14.853): until the cutover that decision is
     * in the statements only, so the columns differ by it.
     */
    public static function unexplained(): Builder
    {
        return self::open()->where('baseline', false)->whereNotIn('entity_id', self::decidedOnPage());
    }

    /** The differences since the baseline on copies a reviewer decided on the statements' page. */
    public static function byReviewer(): Builder
    {
        return self::open()->where('baseline', false)->whereIn('entity_id', self::decidedOnPage());
    }

    private static function decidedOnPage(): Builder
    {
        return DB::table('judgements')->join('statements', 'statements.id', '=', 'judgements.statement_id')
            ->where('judgements.via', 'panel')->select('statements.subject_entity_id');
    }
}
