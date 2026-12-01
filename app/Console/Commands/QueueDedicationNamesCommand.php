<?php

namespace App\Console\Commands;

use App\Models\Person;
use App\Models\PersonReview;
use App\Support\PersonNameMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sends the dedicatees and commissioners that are a name only to the panel's «تقدیم‌شده بی‌شخص» (step 14.492,
 * backlog item 35). fahares:backfill-work-dedications (step 13.71) links a name only to a known ruler or when the
 * field's own death year agrees with the record; every other name was kept as text. Here each name (by its
 * comparable form) is one item (PersonReview dedication_name) with its work_people rows and the people it may be:
 * those of exactly that name, or else the people whose other names are this name (PersonNameMatcher, up to five).
 * Nothing is linked here: a namesake with no date is as often a scribe or an owner (step 13.71).
 *
 * Rows a reviewer added or changed (suggestion_id) are left out. An item already queued keeps its status; an open
 * one takes the name's new rows. Without --apply nothing is written. Safe to run again.
 */
class QueueDedicationNamesCommand extends Command
{
    protected $signature = 'reviews:queue-dedications
        {--apply : Write; without it the command only reports}
        {--show=15 : How many names to list per kind}';

    protected $description = 'Queue the dedicatees and commissioners that are a name only for review in the panel (step 14.492)';

    public const STEP = 'step 14.492';

    public const ROLES = ['dedicatee', 'commissioner'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $show = (int) $this->option('show');
        $counts = [];
        $examples = [];
        $add = function (string $what, int $n = 1) use (&$counts) {
            $counts[$what] = ($counts[$what] ?? 0) + $n;
        };

        $rows = DB::table('work_people')->whereIn('role', self::ROLES)->whereNull('person_id')->whereNull('suggestion_id')
            ->whereNotNull('name')->where('name', '!=', '')->orderBy('id')->get(['id', 'work_id', 'name']);
        $groups = $rows->groupBy(fn ($r) => self::key($r->name));
        $this->line(sprintf('%d name-only rows under %d names', $rows->count(), $groups->count()));
        $matcher = new PersonNameMatcher;

        $run = function () use ($groups, $matcher, $apply, $show, $add, &$examples) {
            foreach ($groups as $key => $group) {
                if ($key === '') {
                    continue;
                }
                $spellings = $group->groupBy(fn ($r) => $r->name)->sortByDesc(fn ($g) => $g->count());
                $name = (string) $spellings->keys()->first();
                $candidates = self::candidates($spellings->keys()->all(), $matcher);
                $kind = $candidates['kind'];
                $label = $kind ?? 'none';
                $add("names: {$label}");
                $add("rows: {$label}", $group->count());
                if (count($examples[$label] ?? []) < $show) {
                    $examples[$label][] = $name . ' (' . $group->count() . ')' . ($candidates['ids'] ? ' → #' . implode(', #', $candidates['ids']) : '');
                }

                $itemKey = QueueLeftoversCommand::nameKey($key);
                $suggestion = ['name' => $name, 'spellings' => $spellings->keys()->all(), 'row_ids' => $group->pluck('id')->all(),
                    'candidates' => $kind, 'source' => self::STEP];
                $existing = PersonReview::where('type', 'dedication_name')->where('key', $itemKey)->first();
                if ($existing) {
                    $add('already queued');
                    if ($apply && $existing->isOpen()) {
                        $suggestion['row_ids'] = array_values(array_unique([...(array) ($existing->suggestion['row_ids'] ?? []), ...$suggestion['row_ids']]));
                        $suggestion['spellings'] = array_values(array_unique([...(array) ($existing->suggestion['spellings'] ?? []), ...$suggestion['spellings']]));
                        $existing->update(['suggestion' => $suggestion, 'person_ids' => $candidates['ids']]);
                    }

                    continue;
                }
                $add('items new');
                if ($apply) {
                    PersonReview::create(['type' => 'dedication_name', 'key' => $itemKey, 'person_ids' => $candidates['ids'], 'status' => 'open',
                        'tier' => $kind,
                        'reason' => match ($kind) {
                            'namesake' => 'یک شخص با همین نام در سایت هست، ولی تاریخی آن را تأیید نمی‌کند',
                            'namesakes' => 'چند شخص با همین نام در سایت هست',
                            'near' => 'شخصی با همین نام نیست؛ نام‌های نزدیک',
                            default => 'شخصی با این نام در سایت نیست',
                        } . ' (' . self::STEP . ')',
                        'suggestion' => $suggestion]);
                }
            }
        };
        $apply ? DB::transaction($run) : $run();

        ksort($counts);
        foreach ($counts as $what => $n) {
            $this->line(sprintf('  %-24s %6d', $what, $n));
        }
        foreach ($examples as $kind => $labels) {
            $this->line("-- {$kind}");
            foreach ($labels as $label) {
                $this->line("   {$label}");
            }
        }
        $this->info($apply ? 'Done.' : 'Dry run: nothing written.');

        return self::SUCCESS;
    }

    /** A name's comparable form: «ناصر الدین شاه» and «ناصرالدین شاه» are one item. */
    public static function key(string $name): string
    {
        return LinkNamedAuthorsCommand::key(PersonNameMatcher::clean($name));
    }

    /**
     * The people a name may be: those of exactly one of its spellings (the most works first, up to ten), or else the
     * near names, as RecordCreator::personDuplicates finds them (up to five).
     *
     * @param  string[]  $spellings
     * @return array{kind: ?string, ids: int[]}
     */
    public static function candidates(array $spellings, PersonNameMatcher $matcher): array
    {
        $people = Person::whereIn('name', $spellings)->orderByDesc('works_count')->orderByDesc('manuscripts_count')->limit(10)->pluck('id')->all();
        if ($people) {
            return ['kind' => count($people) === 1 ? 'namesake' : 'namesakes', 'ids' => array_map('intval', $people)];
        }
        $near = [];
        foreach ($spellings as $spelling) {
            $near = [...$near, ...$matcher->ids(PersonNameMatcher::clean($spelling))];
        }
        $near = array_values(array_unique($near));
        $ids = $near ? Person::whereIn('id', $near)->orderByDesc('works_count')->orderByDesc('manuscripts_count')->limit(5)->pluck('id')->all() : [];

        return ['kind' => $ids ? 'near' : null, 'ids' => array_map('intval', $ids)];
    }
}
