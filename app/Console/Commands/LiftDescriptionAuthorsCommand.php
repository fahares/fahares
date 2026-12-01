<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Person;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Suggestions\ContributorRelations;
use App\Suggestions\ProtectedColumns;
use App\Support\PersonNameMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Author lines left at the head of a work's description (backlog item 10, step 14.489). Fankha prints each author on a
 * line of its own with a transliteration line under it; parser v1 read the line it did not take as the author into the
 * description, so the work page showed «ادگار تانت» and «edgār tānt» as the start of its text. The decision file
 * (database/data/description_authors_step14_489.json, written by the corpus script
 * fankha_description_author_lines_export.py) gives each work by slug, the description as the site has it and without
 * those lines, and what the lines are:
 *
 * - trim: the work's own author, already in author_name (or the rest of its dates, which a line break split off);
 * - author: the work has no author: the name becomes author_name, tied to the person PersonNameMatcher is sure of
 *   with the century of the line's dates (ContributorRelations::set, as an approved suggestion does), else a row of
 *   the name alone, with the certainty of a «؟»;
 * - second_author: a second author line («مکاتبات الکاتبی و الطوسی»: کاتبی, then طوسی): an author row after the
 *   work's others, of the person the matcher is sure of, else of the name. A work with no author row first gets one of
 *   its author_name, so the page lists both.
 *
 * A work is written only while its description is still the file's, and not where a reviewed correction protects the
 * description or the author. A second run finds it done. Every write is in the audit log (corpus_update).
 */
class LiftDescriptionAuthorsCommand extends Command
{
    protected $signature = 'works:lift-description-authors
        {--file=database/data/description_authors_step14_489.json : The decision file}
        {--apply : Write; without it the command only reports}';

    protected $description = 'Backlog item 10: author lines left at the head of a work\'s description';

    private const FIX = 'description_authors_step14_489.json (step 14.489, backlog item 10)';

    public function handle(PersonNameMatcher $matcher, ContributorRelations $relations): int
    {
        $apply = (bool) $this->option('apply');
        $file = (string) $this->option('file');
        $plan = json_decode((string) file_get_contents(str_starts_with($file, '/') ? $file : base_path($file)), true, flags: JSON_THROW_ON_ERROR);
        $guard = ProtectedColumns::for(Work::class);
        $counts = [];
        $count = function (string $what, ?string $line = null) use (&$counts) {
            $counts[$what] = ($counts[$what] ?? 0) + 1;
            $line && $this->line("  {$what}: {$line}");
        };

        foreach ($plan['works'] as $item) {
            $work = Work::where('slug', $item['work_slug'])->first();
            if (! $work) {
                $count('work not found', $item['work_slug']);
                continue;
            }
            if ($work->description === $item['description']['to']) {
                $count('already');
                continue;
            }
            if ($work->description !== $item['description']['from']) {
                $count('description changed since the export', "#{$work->id}");
                continue;
            }
            $columns = ['description' => true] + ($item['action'] === 'author' ? ['author_name' => true] : []);
            if (array_diff_key($columns, $guard->strip($work->id, $columns))) {
                $count('protected by a reviewed correction', "#{$work->id}");
                continue;
            }
            $person = null;
            $named = $item['person'] ?? null;
            if ($named && ! $named['hedge']) {
                $person = $matcher->match(PersonNameMatcher::clean($named['name']), $named['century'])[0];
            }
            if ($item['action'] === 'author' && ($work->author_id || filled($work->author_name) || $work->authorEntries()->exists())) {
                $count('author: the work has an author now', "#{$work->id}");
                continue;
            }
            $count($item['action'] . ($named ? ($person ? ' (person)' : ' (name)') : ''),
                "#{$work->id} «{$work->primary_title}»" . ($named ? " ← «{$named['name']}»" . ($person ? " #{$person->id}" : '') : ''));
            if (! $apply) {
                continue;
            }
            DB::transaction(fn () => $this->write($work, $item, $person, $relations));
        }

        $this->info($apply ? 'Written.' : 'Dry run: nothing written.');
        $this->table(['outcome', 'works'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());

        return self::SUCCESS;
    }

    private function write(Work $work, array $item, ?Person $person, ContributorRelations $relations): void
    {
        $named = $item['person'] ?? null;
        $old = ['description' => $work->description];
        $new = ['description' => $item['description']['to']];
        DB::table('works')->where('id', $work->id)->update($new + ['updated_at' => now()]);
        $work->refresh();

        if ($item['action'] === 'author') {
            if ($person) {
                // as an approved «پدیدآور این اثر شخص دیگری است»: author_id, author_name and the author row
                $result = $relations->set($work, $person);
                $old += $result['old'];
                $new += $result['new'];
            } else {
                DB::table('works')->where('id', $work->id)->update(['author_name' => $named['name'], 'updated_at' => now()]);
                $id = $this->row($work, null, $named, 0);
                $old += ['author_name' => null];
                $new += ['author_name' => $named['name'], 'added_contributor' => ['table' => 'work_people', 'id' => $id]];
            }
        } elseif ($item['action'] === 'second_author') {
            $rows = DB::table('work_people')->where('work_id', $work->id)->where('role', WorkPerson::AUTHOR);
            $known = (clone $rows)->where(fn ($q) => $q->where('name', $named['name'])->when($person, fn ($q) => $q->orWhere('person_id', $person->id)))->exists();
            if (! $known) {
                // the page lists the authors from their rows: the work's own author first, if it has no row yet
                if (! (clone $rows)->exists() && filled($work->author_name)) {
                    $first = $this->row($work, $work->author_id ? Person::find($work->author_id) : null, ['name' => $work->author_name, 'hedge' => null], 0);
                    $new['added_contributor_first'] = ['table' => 'work_people', 'id' => $first];
                }
                $id = $this->row($work, $person, $named, (int) (clone $rows)->max('position') + 1);
                $old += ['contributors' => []];
                $new += ['added_contributor' => ['table' => 'work_people', 'id' => $id, 'person_id' => $person?->id, 'name' => $named['name']]];
                $person?->recountContributions();
                $person?->searchable();
            }
        }

        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'corpus_update',
            'old_values' => $old, 'new_values' => $new + ['corpus_fix' => self::FIX, 'category' => $item['action'], 'v2' => $item['v2'] ?? null]]);
        $work->unsetRelation('workPeople');
        $work->refresh()->searchable();
    }

    /** An author row of the person, or of the name alone with the certainty of its «؟». */
    private function row(Work $work, ?Person $person, array $named, int $position): int
    {
        $hedge = $person ? null : ($named['hedge'] ?? null);

        return DB::table('work_people')->insertGetId(['work_id' => $work->id, 'person_id' => $person?->id,
            'name' => $person ? null : mb_substr($named['name'], 0, 600), 'role' => WorkPerson::AUTHOR, 'position' => $position,
            'certainty' => PersonNameMatcher::certainty($hedge), 'hedge_raw' => $hedge, 'created_at' => now(), 'updated_at' => now()]);
    }
}
