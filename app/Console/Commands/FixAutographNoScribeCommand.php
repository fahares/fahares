<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Suggestions\ProtectedColumns;
use App\Support\Certainty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies that say both «بی‌کا» and «کاتب = مؤلف» (backlog item 211, step 14.857): Fankha's entry has «بی‌کا» and speaks
 * of the author's hand in its notes, and the importer linked the author as the scribe. Every entry was read and put in
 * a class (docs/plans/statement-model-prototype/autograph-and-no-scribe.tsv: copy, class, phrase, note); this command
 * writes what the class says:
 *
 *   WHOLE           the copy is in the author's hand: the scribe stays, «بی‌کا» goes
 *   WHOLE_HEDGED    «شاید به خط مؤلف»: the scribe stays with the doubt (the copy, its scribe row, the autograph mark),
 *                   «بی‌کا» goes
 *   PART            part of the copy is in the author's hand: the author is one of the scribes, the phrase is the
 *                   note of that row, «بی‌کا» goes (the user's decision, 2 Dey 1405)
 *   NOTES           only notes, corrections or an ijaza in the author's hand: «بی‌کا» stays, the scribe link and the
 *                   autograph mark go; «حاشیۀ مؤلف» and «تصحیح مؤلف» are set where the phrase says so
 *   FROM_AUTOGRAPH  copied from or collated with the author's copy: as NOTES, with those two marks instead
 *   DENIED          the cataloguer denies the author's hand: «بی‌کا» stays, the link and the mark go
 *   NO_SCRIBE       no autograph mark, «بی‌کا» right, the link to the author made up: the link goes
 *   NAMED           the entry names a scribe and «بی‌کا» is left over: «بی‌کا» goes
 *   UNCLEAR         left alone and listed
 *
 * And the copies whose scribe column holds words that are no name, with one scribe row of the same words and no person
 * (docs/plans/statement-model-prototype/scribe-name-not-a-name.tsv; the phrase is the column as it stands, the note
 * what the class needs):
 *
 *   ROW_AUTOGRAPH   «به خط مؤلف», «خود شاعر», «نسخه اصل»: the copy is an autograph (with the doubt of the note), the
 *                   words leave the column, and the scribe is the work's author where it has one
 *   ROW_PART        «بخشی به خط مؤلف»: the author is the scribe, the words are the note of the row
 *   ROW_NAME        «به خط عبدالله بن …»: the column and the row keep the name of the note
 *   ROW_NOT_A_NAME  «تا قرن 11», «به خطهای مختلف»: the words leave the column and the row goes
 *   ROW_PATRON      «برای ملا مهدی صحاف»: the row becomes the patron of the note, the column is emptied
 *   ROW_LEFT        a cataloguer's sentence about the scribe, left as it is
 *
 * A copy is changed only when it still is what the reading saw: «بی‌کا», and (but for NAMED) its scribe the author of
 * its work; for a ROW_ class, the phrase in the column, no scribe link and that one row. A column or a scribe row a reviewer changed is left alone (ProtectedColumns). Without --apply it only
 * reports. Every write is logged (corpus_update) with the old values.
 */
class FixAutographNoScribeCommand extends Command
{
    protected $signature = 'fahares:fix-autograph-no-scribe
        {file* : TSV file(s): copy, class, phrase, note}
        {--apply : Write; without it the command only reports}
        {--show=5 : Examples to list per class}';

    protected $description = 'Settle the copies that say both «بی‌کا» and «کاتب = مؤلف», by the class each entry was read into';

    private const FIX = 'autograph-no-scribe (backlog 211, step 14.857)';

    private const KEEP = ['WHOLE', 'WHOLE_HEDGED', 'PART'];

    private const UNLINK = ['NOTES', 'FROM_AUTOGRAPH', 'DENIED', 'NO_SCRIBE'];

    private const HEDGE = '/شاید|گویا|احتمالا[ًا]?|به احتمال|احتمال می‌رود|ظاهرا[ًا]?|محتملا[ًا]?|مظنونا[ًا]?|مظنون|ممکن است|به ظن|نظر می‌رسد|؟/u';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rows = $this->rows();
        $copies = Manuscript::query()->with('work:id,author_id')->whereIn('id', array_keys($rows))->get()->keyBy('id');
        $guard = ProtectedColumns::for(Manuscript::class, array_keys($rows));
        $counts = [];
        $examples = [];
        $touched = [];
        $people = [];

        foreach ($rows as $id => $row) {
            $class = $row['class'];
            $copy = $copies[$id] ?? null;
            $author = $copy?->work?->author_id;
            if (str_starts_with($class, 'ROW_')) {
                $done = $class === 'ROW_LEFT' ? 'left: a sentence about the scribe' : $this->row($copy, $class, $row, $guard, $apply);
                $key = is_array($done) ? $class : $done;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                $examples[$key][] = "#{$id} «{$row['phrase']}»" . (is_array($done) ? ' → ' . json_encode($done, JSON_UNESCAPED_UNICODE) : " {$class}");
                if (is_array($done) && $apply) {
                    $touched[] = $id;
                    $people[] = (int) $author;
                }

                continue;
            }
            $why = match (true) {
                $class === 'UNCLEAR' => 'unclear',
                ! in_array($class, [...self::KEEP, ...self::UNLINK, 'NAMED'], true) => 'unknown class',
                $copy === null => 'no such copy',
                ! $copy->is_bika => 'not «بی‌کا» now',
                $class !== 'NAMED' && (! $author || (int) $copy->scribe_id !== (int) $author) => 'scribe is not the author now',
                default => null,
            };
            if ($why !== null) {
                $counts["left: {$why}"] = ($counts["left: {$why}"] ?? 0) + 1;
                $examples["left: {$why}"][] = "#{$id} {$class} «{$row['phrase']}»";

                continue;
            }

            $new = $this->columns($class, $row['phrase']);
            $new = array_filter($new, fn ($value, $column) => $copy->getRawOriginal($column) != $value || ($value === null && $copy->getRawOriginal($column) !== null), ARRAY_FILTER_USE_BOTH);
            $payload = $guard->strip($id, $new);
            $rowsLocked = $guard->protectsRows($id, 'people');
            if ($payload !== $new || ($rowsLocked && $class !== 'WHOLE' && $class !== 'NAMED')) {
                $counts['left: a reviewer changed it'] = ($counts['left: a reviewer changed it'] ?? 0) + 1;
                $examples['left: a reviewer changed it'][] = "#{$id} {$class}";

                continue;
            }
            $counts[$class] = ($counts[$class] ?? 0) + 1;
            $examples[$class][] = "#{$id} «{$row['phrase']}» → " . json_encode($new, JSON_UNESCAPED_UNICODE);
            if (! $apply) {
                continue;
            }

            DB::transaction(function () use ($copy, $class, $row, $new, $author) {
                $old = array_intersect_key($copy->getRawOriginal(), $new);
                $scribes = DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('role', ManuscriptPerson::SCRIBE)->where('person_id', $author);
                $log = [];
                if (in_array($class, self::UNLINK, true)) {
                    $log['removed_scribe_rows'] = (clone $scribes)->get()->map(fn ($r) => (array) $r)->all();
                    $scribes->delete();
                } elseif ($class === 'WHOLE_HEDGED') {
                    $scribes->update(['hedge_raw' => $new['scribe_hedge_raw'], 'certainty' => $new['scribe_certainty'], 'updated_at' => now()]);
                } elseif ($class === 'PART') {
                    $scribes->whereNull('note')->update(['note' => $row['phrase'], 'updated_at' => now()]);
                    $log['scribe_row_note'] = $row['phrase'];
                }
                DB::table('manuscripts')->where('id', $copy->id)->update($new + ['updated_at' => now()]);
                AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'corpus_update',
                    'old_values' => $old + $log, 'new_values' => $new + ['class' => $class, 'phrase' => $row['phrase'], 'corpus_fix' => self::FIX]]);
            });
            $touched[] = $id;
            $people[] = (int) $author;
        }
        $people = array_filter($people);

        $this->info($apply ? 'Written.' : 'Dry run: nothing written.');
        ksort($counts);
        foreach ($counts as $kind => $n) {
            $this->line(sprintf('  %-34s %5d', $kind, $n));
            foreach (array_slice($examples[$kind], 0, str_starts_with($kind, 'left') ? 50 : (int) $this->option('show')) as $line) {
                $this->line("      {$line}");
            }
        }

        if ($apply && $touched) {
            Person::recountMany(array_unique($people));
            foreach (array_chunk($touched, 500) as $chunk) {
                Manuscript::whereIn('id', $chunk)->get()->searchable();
            }
            Person::whereIn('id', array_unique($people))->get()->searchable();
            $this->line(count($touched) . ' copies and ' . count(array_unique($people)) . ' people recounted and indexed.');
        }

        return self::SUCCESS;
    }

    /** @return array<int, array{class: string, phrase: string}> by copy */
    private function rows(): array
    {
        $rows = [];
        foreach ((array) $this->argument('file') as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $cells = explode("\t", $line);
                if (ctype_digit($cells[0])) {
                    $rows[(int) $cells[0]] = ['class' => trim($cells[1] ?? ''), 'phrase' => trim($cells[2] ?? ''), 'note' => trim($cells[3] ?? '')];
                }
            }
        }

        return $rows;
    }

    /**
     * A copy whose scribe column holds words that are no name.
     *
     * @return array|string what is written, or why the copy is left
     */
    private function row(?Manuscript $copy, string $class, array $row, ProtectedColumns $guard, bool $apply): array|string
    {
        $rows = $copy ? DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('role', ManuscriptPerson::SCRIBE)->get() : collect();
        $author = $copy?->work?->author_id;
        $x = $row['note'];
        $why = match (true) {
            $copy === null => 'no such copy',
            $copy->scribe_id !== null || $copy->scribe_name !== $row['phrase'] => 'the column changed',
            $rows->count() !== 1 || $rows[0]->person_id !== null || $rows[0]->name !== $row['phrase'] => 'the scribe rows changed',
            $class === 'ROW_PART' && ! $author => 'no author to link',
            in_array($class, ['ROW_NAME', 'ROW_PATRON'], true) && $x === '' => 'no name given',
            ! in_array($class, ['ROW_AUTOGRAPH', 'ROW_PART', 'ROW_NAME', 'ROW_NOT_A_NAME', 'ROW_PATRON'], true) => 'unknown class',
            default => null,
        };
        if ($why !== null) {
            return "left: {$why}";
        }
        $line = $rows[0];
        $hedge = $class === 'ROW_AUTOGRAPH' && $x !== '' ? $x : $line->hedge_raw;
        $level = $hedge !== null ? Certainty::of($hedge) : null;

        [$new, $rowNew] = match ($class) {
            'ROW_AUTOGRAPH' => [
                ['scribe_name' => null, 'is_autograph' => 1, 'autograph_hedge' => $hedge, 'scribe_id' => $author, 'scribe_hedge_raw' => $author ? $hedge : null, 'scribe_certainty' => $author ? $level : null],
                $author ? ['person_id' => $author, 'name' => null, 'hedge_raw' => $hedge, 'certainty' => $level] : null,
            ],
            'ROW_PART' => [
                ['scribe_name' => null, 'scribe_id' => $author, 'scribe_hedge_raw' => $hedge, 'scribe_certainty' => $level],
                ['person_id' => $author, 'name' => null, 'note' => $row['phrase']],
            ],
            'ROW_NAME' => [['scribe_name' => $x, 'scribe_hedge_raw' => $hedge, 'scribe_certainty' => $level], ['name' => $x]],
            'ROW_NOT_A_NAME' => [['scribe_name' => null] + (str_contains($row['phrase'], 'از روی نسخه اصل') ? ['copied_from_author_copy' => 1] : []), null],
            'ROW_PATRON' => [['scribe_name' => null, 'commissioned_by' => $copy->commissioned_by ?: $x], ['role' => 'patron', 'name' => $x]],
        };
        $new = array_filter($new, fn ($value, $column) => $copy->getRawOriginal($column) != $value, ARRAY_FILTER_USE_BOTH);
        if ($guard->strip($copy->id, $new) !== $new || $guard->protectsRows($copy->id, 'people')) {
            return 'left: a reviewer changed it';
        }
        if ($apply) {
            DB::transaction(function () use ($copy, $class, $row, $new, $rowNew, $line) {
                $rowNew === null
                    ? DB::table('manuscript_people')->where('id', $line->id)->delete()
                    : DB::table('manuscript_people')->where('id', $line->id)->update($rowNew + ['updated_at' => now()]);
                DB::table('manuscripts')->where('id', $copy->id)->update($new + ['updated_at' => now()]);
                AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'corpus_update',
                    'old_values' => array_intersect_key($copy->getRawOriginal(), $new) + ['scribe_row' => (array) $line],
                    'new_values' => $new + ['scribe_row' => $rowNew, 'class' => $class, 'phrase' => $row['phrase'], 'corpus_fix' => self::FIX]]);
            });
        }

        return $new + ($rowNew === null ? ['row' => 'removed'] : ['row' => $rowNew]);
    }

    /** The copy's columns as the class says. */
    private function columns(string $class, string $phrase): array
    {
        if ($class === 'WHOLE_HEDGED') {
            $hedge = preg_match(self::HEDGE, $phrase, $m) ? $m[0] : '؟';

            return ['is_bika' => 0, 'autograph_hedge' => $hedge, 'scribe_hedge_raw' => $hedge, 'scribe_certainty' => Certainty::of($hedge)];
        }
        if (in_array($class, ['WHOLE', 'PART', 'NAMED'], true)) {
            return ['is_bika' => 0];
        }
        $new = $class === 'NO_SCRIBE' ? ['scribe_id' => null] : ['scribe_id' => null, 'is_autograph' => 0, 'autograph_hedge' => null];
        if ($class === 'NOTES') {
            $new += array_filter([
                'has_author_marginalia' => preg_match('/حاشیه|حواشی|محش[یّ]|هامش/u', $phrase) ? 1 : null,
                'corrected_by_author' => preg_match('/تصحیح|مصحح|اصلاح/u', $phrase) ? 1 : null,
            ]);
        }
        if ($class === 'FROM_AUTOGRAPH') {
            $new += array_filter([
                'collated_with_author_copy' => preg_match('/مقابله|مقابلة|مقایسه|عرض/u', $phrase) ? 1 : null,
                'copied_from_author_copy' => preg_match('/نقل|از روی|استنساخ|رونویس|اصل/u', $phrase) ? 1 : null,
            ]);
        }

        return $new;
    }
}
