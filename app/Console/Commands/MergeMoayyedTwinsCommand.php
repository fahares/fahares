<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\AuditLogController;
use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\Work;
use App\Services\PersonMerger;
use App\Suggestions\ContributorRelations;
use App\Suggestions\LibraryMerger;
use App\Suggestions\MergeComparison;
use App\Suggestions\RecordMerger;
use App\Suggestions\ReviewedRecordLocked;
use App\Support\FormerLocation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One copy catalogued twice (step 14.695): once under the Sheikh Ali Heydar Mo'ayyed library in Mashhad, from its
 * catalogue of 1420 AH, and once under Astan Quds Razavi, from the catalogue of the Leader's gift (1389 sh), which
 * part of that library reached after 1420. The pairs were judged on fahares_prod (same work, folios, lines, size,
 * scribe and date, with no contradiction and one candidate each); the verdicts are
 * database/data/moayyed_razavi_twins.json, keyed by library slug, shelfmark and work slug.
 *
 * - library_merge: «شیخ علی حیدر (مکتبة)» is the same library as «شیخ علی حیدر» and is folded into it through
 *   LibraryMerger first, as the panel's library merge, so a copy of it is found under the kept library.
 * - merges: the Razavi record (where the copy is now) is kept. The Sheikh Ali Heydar record goes into it through
 *   RecordMerger, as an admin's merge, and its place stays on the kept record as a former location
 *   (metadata.former_locations, as ManuscriptLocation keeps one): library, shelfmark, leaves and the Mo'ayyed
 *   citation. A field the two give differently stays as the Razavi catalogue has it and the other becomes an
 *   alternative reading (the comparison's defaults, as in the panel). take_date names a pair
 *   whose Mo'ayyed date is taken, with the evidence; the Razavi date is then the reading. When the kept copy already
 *   has a scribe, the scribe row the merge adds is taken away again: it is the same scribe under another person
 *   record, and the name stays as a reading.
 * - relations: two volumes of one set (same_set).
 *
 * The second round (step 14.708, database/data/moayyed_razavi_twins_2.json, with --data) holds the pairs judged one
 * by one from the two catalogues' texts, and two more kinds of change, for the scribes of the merged copies:
 * - people: one scribe under two person records, one from each catalogue; the removed record goes into the kept one
 *   through PersonMerger, as the panel's merge (its name stays as another name of the kept one).
 * - relinks: a copy's scribe moved from a person record that is someone else to the scribe's own record.
 *
 * The third (step 14.713, moayyed_razavi_twins_3.json) holds the pairs left unsettled, for a reviewer: queue makes
 * for each the suggestion «this copy is a duplicate» on the Mo'ayyed record, pointing at the Razavi one, with the
 * judgement's reasons. Approved on the suggestions desk it merges them as this command does, the Mo'ayyed place
 * kept as a former location (payload keep_place).
 *
 * A pair with a column a reviewer decided is left alone (ReviewedLock) and listed. Without --apply it only reports.
 * Safe to run again. --revert undoes a run from its backup.
 */
class MergeMoayyedTwinsCommand extends Command
{
    protected $signature = 'fahares:merge-moayyed-twins
        {--apply : Merge; without it the command only reports}
        {--data= : The data file (default database/data/moayyed_razavi_twins.json)}
        {--backup= : Where to write the backup (default storage/app/private/backups/)}
        {--revert= : Undo the changes of a backup this command wrote}';

    protected $description = 'Merge the Sheikh Ali Heydar copies that the Razavi gift catalogue describes again';

    private const FIX = 'step 14.695 merge-moayyed-twins';

    private const NOTE = 'یک نسخه در دو فهرست: مؤید (1420ق) و اهدایی رهبر به آستان قدس (گام 14.695)';

    private array $data = [];

    private string $fix = self::FIX;

    private string $note = self::NOTE;

    public function handle(): int
    {
        if ($file = $this->option('revert')) {
            return $this->revert($file);
        }
        $this->data = json_decode((string) file_get_contents($this->option('data') ?: database_path('data/moayyed_razavi_twins.json')), true);
        $this->fix = $this->data['fix'] ?? self::FIX;
        $this->note = $this->data['note'] ?? self::NOTE;
        $apply = (bool) $this->option('apply');
        $path = $this->option('backup') ?: storage_path('app/private/backups/merge-moayyed-twins-' . now()->format('Ymd_His') . '.json');
        $backup = ['command' => $this->getName(), 'fix' => $this->fix, 'note' => $this->note, 'library' => null, 'merges' => [], 'relations' => [], 'people' => [], 'relinks' => [], 'queued' => [], 'unmerged' => []];
        $counts = ['library merged' => 0, 'merged' => 0, 'date taken' => 0, 'related' => 0, 'people merged' => 0, 'relinked' => 0, 'queued' => 0, 'unmerged' => 0,
            'done before' => 0, 'locked' => 0, 'not found' => 0];
        $apply && @mkdir(dirname($path), 0775, true);
        // by reference: an arrow function would write the backup as it was when made
        $save = function () use ($apply, $path, &$backup) {
            $apply && file_put_contents($path, json_encode($backup, JSON_UNESCAPED_UNICODE));
        };

        if ($pair = $this->data['library_merge'] ?? null) {
            $from = Library::where('slug', $pair['removed'])->first();
            $to = Library::where('slug', $pair['kept'])->first();
            if (! $from || ! $to) {
                $counts[$to ? 'done before' : 'not found']++;
                $this->line("  library {$pair['removed']} → {$pair['kept']}: " . ($to ? 'done before' : 'not found'));
            } else {
                $this->line("  library #{$from->id} {$from->name} ({$from->manuscripts_count}) → #{$to->id} {$to->name}");
                $counts['library merged']++;
                if ($apply) {
                    DB::transaction(function () use ($from, $to, &$backup) {
                        $result = app(LibraryMerger::class)->merge($from, $to);
                        $log = AuditLog::create(['user_id' => null, 'auditable_type' => Library::class, 'auditable_id' => $to->id, 'action' => 'merge',
                            'old_values' => $result, 'new_values' => ['target_id' => $to->id, 'added_aliases' => $result['added_aliases'], 'corpus_fix' => $this->fix]]);
                        $backup['library'] = ['source_id' => $from->id, 'target_id' => $to->id, 'log_id' => $log->id, 'result' => $result];
                    });
                    $save();
                }
            }
        }

        $this->unmerge($apply, $counts, $backup, $save);

        $merger = app(RecordMerger::class);
        foreach ($this->data['merges'] ?? [] as $pair) {
            $kept = $this->find($pair['kept']);
            $removed = $this->find($pair['removed']);
            $label = "{$pair['removed']['shelfmark']} → {$pair['kept']['shelfmark']} ({$pair['kept']['work']})";
            if (! $kept || ! $removed) {
                $key = $kept && ! $removed && $this->mergedBefore($kept) ? 'done before' : 'not found';
                $counts[$key]++;
                $this->line("  {$key}: {$label}");

                continue;
            }
            $choices = $this->choices($removed, $kept, isset($pair['take_date']));
            $this->line("  merge #{$removed->id} → #{$kept->id} {$label}" . (isset($pair['take_date']) ? ' [date: ' . $removed->copy_date_raw . ']' : ''));
            if (! $apply) {
                $counts['merged']++;
                $counts['date taken'] += isset($pair['take_date']) ? 1 : 0;

                continue;
            }
            try {
                $backup['merges'][] = $this->mergePair($merger, $removed, $kept, $choices, $pair['take_date'] ?? null);
            } catch (ReviewedRecordLocked $e) {
                $counts['locked']++;
                $this->warn("  locked: {$label}: {$e->getMessage()}");

                continue;
            }
            $counts['merged']++;
            $counts['date taken'] += isset($pair['take_date']) ? 1 : 0;
            $save();
        }

        foreach ($this->data['relations'] ?? [] as $rel) {
            $from = $this->find($rel['from']);
            $to = $this->find($rel['to']);
            $label = "{$rel['from']['shelfmark']} {$rel['type']} {$rel['to']['shelfmark']}";
            if (! $from || ! $to) {
                $counts['not found']++;
                $this->line("  not found: {$label}");

                continue;
            }
            $exists = DB::table('manuscript_relations')->where('type', $rel['type'])
                ->where(fn ($q) => $q->where(fn ($w) => $w->where('manuscript_id', $from->id)->where('related_manuscript_id', $to->id))
                    ->orWhere(fn ($w) => $w->where('manuscript_id', $to->id)->where('related_manuscript_id', $from->id)))->exists();
            if ($exists) {
                $counts['done before']++;
                $this->line("  done before: {$label}");

                continue;
            }
            $this->line("  relate #{$from->id} → #{$to->id} {$label}");
            $counts['related']++;
            if ($apply) {
                DB::transaction(function () use ($from, $to, $rel, &$backup) {
                    $id = DB::table('manuscript_relations')->insertGetId(['manuscript_id' => $from->id, 'related_manuscript_id' => $to->id, 'type' => $rel['type'],
                        'note' => isset($rel['note']) ? mb_substr($rel['note'], 0, 500) : null, 'source' => 'fankha', 'created_at' => now(), 'updated_at' => now()]);
                    AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $from->id, 'action' => 'corpus_update',
                        'old_values' => null, 'new_values' => ['manuscript_relation' => $id, $rel['type'] => $to->id, 'corpus_fix' => $this->fix]]);
                    $backup['relations'][] = $id;
                });
                $save();
            }
        }

        $this->mergePeople($apply, $counts, $backup, $save);
        $this->relink($apply, $counts, $backup, $save);
        $this->queue($apply, $counts, $backup, $save);
        $this->suggestFields($apply, $counts, $backup, $save);

        foreach ($counts as $kind => $n) {
            $this->line(sprintf('  %-14s %4d', $kind, $n));
        }
        if ($apply && ($backup['library'] || $backup['merges'] || $backup['relations'] || $backup['people'] || $backup['relinks'] || $backup['queued'] || $backup['unmerged'])) {
            $this->info("Backup: {$path}");
        } else {
            $this->info($apply ? 'Nothing to change.' : 'Dry run: nothing changed.');
        }

        return self::SUCCESS;
    }

    /** One scribe under two person records: the removed one goes into the kept one, as the panel's merge */
    private function mergePeople(bool $apply, array &$counts, array &$backup, callable $save): void
    {
        foreach ($this->data['people'] ?? [] as $pair) {
            $removed = Person::where('slug', $pair['removed'])->first();
            $kept = Person::where('slug', $pair['kept'])->first();
            $label = "{$pair['removed']} → {$pair['kept']}";
            if (! $removed || ! $kept) {
                $key = $kept && ! $removed ? 'done before' : 'not found';
                $counts[$key]++;
                $this->line("  {$key}: person {$label}");

                continue;
            }
            $this->line("  person #{$removed->id} {$removed->name} → #{$kept->id} {$kept->name}");
            if (! $apply) {
                $counts['people merged']++;

                continue;
            }
            try {
                $log = app(PersonMerger::class)->merge($removed, $kept, null, null, ['corpus_fix' => $this->fix], true);
            } catch (ReviewedRecordLocked $e) {
                $counts['locked']++;
                $this->warn("  locked: person {$label}: {$e->getMessage()}");

                continue;
            }
            $counts['people merged']++;
            $backup['people'][] = ['source_id' => $removed->id, 'target_id' => $kept->id, 'log_id' => $log->id];
            $save();
        }
    }

    /** A copy's scribe moved from a person record that is someone else to the scribe's own record */
    private function relink(bool $apply, array &$counts, array &$backup, callable $save): void
    {
        foreach ($this->data['relinks'] ?? [] as $move) {
            $copy = $this->find($move['copy']);
            $from = Person::where('slug', $move['from'])->first();
            $to = Person::where('slug', $move['to'])->first();
            $label = "{$move['copy']['shelfmark']}: {$move['from']} → {$move['to']}";
            if (! $copy || ! $from || ! $to) {
                $counts['not found']++;
                $this->line("  not found: relink {$label}");

                continue;
            }
            if ((int) $copy->scribe_id !== $from->id) {
                $key = (int) $copy->scribe_id === $to->id ? 'done before' : 'not found';
                $counts[$key]++;
                $this->line("  {$key}: relink {$label}");

                continue;
            }
            $this->line("  relink #{$copy->id} {$label}");
            if (! $apply) {
                $counts['relinked']++;

                continue;
            }
            try {
                DB::transaction(function () use ($copy, $from, $to, $move, &$backup) {
                    $change = app(ContributorRelations::class)->set($copy, $to);
                    $log = AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'corpus_update',
                        'old_values' => $change['old'], 'new_values' => $change['new'] + ['corpus_fix' => $this->fix, 'why' => $move['why'] ?? null]]);
                    $backup['relinks'][] = ['copy_id' => $copy->id, 'from_id' => $from->id, 'to_id' => $to->id, 'log_id' => $log->id];
                });
            } catch (ReviewedRecordLocked $e) {
                $counts['locked']++;
                $this->warn("  locked: relink {$label}: {$e->getMessage()}");

                continue;
            }
            $counts['relinked']++;
            $save();
        }
    }

    /** One pair merged, in a transaction; returns its backup entry */
    private function mergePair(RecordMerger $merger, Manuscript $removed, Manuscript $kept, array $choices, ?string $takeDate): array
    {
        return DB::transaction(function () use ($merger, $removed, $kept, $choices, $takeDate) {
            $sourceId = $removed->id;
            $former = FormerLocation::of($removed, $this->note);
            FormerLocation::add($kept, $former);
            $kept->save();

            // the Razavi date, as the reading of the date the Mo'ayyed catalogue gives
            $reading = $takeDate !== null ? $this->keptDateReading($kept, $removed, $takeDate) : null;
            $hadScribe = DB::table('manuscript_people')->where('manuscript_id', $kept->id)->where('role', ManuscriptPerson::SCRIBE)->exists();
            $result = $merger->mergeManuscript($removed, $kept, $choices);

            $droppedScribes = [];
            if ($hadScribe && $result['added_scribe_ids']) {
                $droppedScribes = DB::table('manuscript_people')->whereIn('id', $result['added_scribe_ids'])->get()->map(fn ($r) => (array) $r)->all();
                DB::table('manuscript_people')->whereIn('id', $result['added_scribe_ids'])->delete();
                Person::recountMany(array_filter(array_column($droppedScribes, 'person_id')));
            }
            $log = AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $kept->id, 'action' => 'merge',
                'old_values' => ['source_id' => $sourceId] + $result,
                'new_values' => ['target_id' => $kept->id, 'corpus_fix' => $this->fix, 'former_location' => $former,
                    'date_reading_id' => $reading?->id, 'dropped_scribe_rows' => $droppedScribes]]);

            return ['source_id' => $sourceId, 'target_id' => $kept->id, 'log_id' => $log->id, 'result' => $result,
                'former_location' => $former, 'date_reading_id' => $reading?->id, 'dropped_scribe_rows' => $droppedScribes];
        });
    }

    /**
     * A merge of an earlier run that the second look found wrong (step 14.713): undone as the panel's history undoes
     * it, with what this command added to it (the scribe rows taken away, the date reading, the former location).
     */
    private function unmerge(bool $apply, array &$counts, array &$backup, callable $save): void
    {
        foreach ($this->data['unmerge'] ?? [] as $item) {
            $kept = $this->find($item['kept']);
            $label = "#{$item['removed_id']} out of {$item['kept']['shelfmark']}";
            if (Manuscript::whereKey($item['removed_id'])->exists()) {
                $counts['done before']++;
                $this->line("  done before: unmerge {$label}");

                continue;
            }
            $log = $kept ? AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $kept->id)->where('action', 'merge')
                ->where('old_values->source_id', (int) $item['removed_id'])->where('new_values->corpus_fix', $item['fix'])->latest('id')->first() : null;
            if (! $log || $log->isRolledBack()) {
                $counts['not found']++;
                $this->line("  not found: unmerge {$label}");

                continue;
            }
            $this->line("  unmerge {$label} (log #{$log->id})");
            $counts['unmerged']++;
            if (! $apply) {
                continue;
            }
            DB::transaction(function () use ($log) {
                DB::table('manuscript_people')->insertOrIgnore((array) ($log->new_values['dropped_scribe_rows'] ?? []));
                app(AuditLogController::class)->undo($log, request());
                if ($reading = $log->new_values['date_reading_id'] ?? null) {
                    FieldSuggestion::whereKey($reading)->delete();
                }
            });
            $backup['unmerged'][] = ['source_id' => (int) $item['removed_id'], 'target_id' => $kept->id, 'log_id' => $log->id];
            $save();
        }
    }

    /** A field of a copy put to a reviewer: a pending suggestion with the evidence */
    private function suggestFields(bool $apply, array &$counts, array &$backup, callable $save): void
    {
        foreach ($this->data['fields'] ?? [] as $item) {
            $copy = $this->find($item['copy']);
            $label = "{$item['copy']['shelfmark']} {$item['field']}";
            if (! $copy) {
                $counts['not found']++;
                $this->line("  not found: {$label}");

                continue;
            }
            if (FieldSuggestion::where('suggestable_type', Manuscript::class)->where('suggestable_id', $copy->id)->where('field_name', $item['field'])
                ->where('suggested_value', $item['value'])->exists()) {
                $counts['done before']++;
                $this->line("  done before: {$label}");

                continue;
            }
            $this->line("  suggest #{$copy->id} {$label}: {$copy->{$item['field']}} → {$item['value']}");
            $counts['queued']++;
            if (! $apply) {
                continue;
            }
            $suggestion = FieldSuggestion::create([
                'suggestable_type' => Manuscript::class,
                'suggestable_id' => $copy->id,
                'kind' => 'field',
                'field_name' => $item['field'],
                'current_value' => (string) $copy->{$item['field']},
                'suggested_value' => $item['value'],
                'rationale_citation' => $item['citation'] ?? null,
                'admin_notes' => $item['why'] ?? null,
                'credit_name' => mb_substr($this->data['credit'] ?? 'فهارس', 0, 120),
                'payload' => ['corpus_fix' => $this->fix],
                'status' => 'pending',
            ]);
            $backup['queued'][] = $suggestion->id;
            $save();
        }
    }

    /** An unsettled pair, put to a reviewer as the suggestion that the Mo'ayyed copy is the Razavi one */
    private function queue(bool $apply, array &$counts, array &$backup, callable $save): void
    {
        foreach ($this->data['queue'] ?? [] as $pair) {
            $removed = $this->find($pair['removed']);
            $kept = $this->find($pair['kept']);
            $label = "{$pair['removed']['shelfmark']} ≟ {$pair['kept']['shelfmark']} ({$pair['kept']['work']})";
            if (! $removed || ! $kept) {
                $counts['not found']++;
                $this->line("  not found: {$label}");

                continue;
            }
            $open = FieldSuggestion::where('suggestable_type', Manuscript::class)->where('suggestable_id', $removed->id)
                ->where('kind', 'relation')->where('field_name', 'duplicate')->where('payload->target_id', $kept->id)->exists();
            if ($open) {
                $counts['done before']++;
                $this->line("  done before: {$label}");

                continue;
            }
            $this->line("  queue #{$removed->id} ≟ #{$kept->id} {$label}");
            $counts['queued']++;
            if (! $apply) {
                continue;
            }
            $suggestion = FieldSuggestion::create([
                'suggestable_type' => Manuscript::class,
                'suggestable_id' => $removed->id,
                'kind' => 'relation',
                'field_name' => 'duplicate',
                'current_value' => null,
                'suggested_value' => mb_substr($pair['question'], 0, 2000),
                'rationale_citation' => mb_substr(trim($removed->catalog_citation . ' ' . $kept->catalog_citation), 0, 255) ?: null,
                'credit_name' => mb_substr($this->data['credit'] ?? 'فهارس', 0, 120),
                'payload' => ['target_id' => $kept->id, 'keep_place' => true, 'place_note' => $this->note, 'corpus_fix' => $this->fix],
                'status' => 'pending',
            ]);
            $backup['queued'][] = $suggestion->id;
            $save();
        }
    }

    /** The merge's choices: the comparison's defaults, but with $takeDate the removed copy's date is taken. */
    private function choices(Manuscript $removed, Manuscript $kept, bool $takeDate): array
    {
        $choices = [];
        foreach (MergeComparison::rows($removed, $kept) as $row) {
            if ($takeDate && $row['key'] === 'copy_date_raw' && isset($row['options'][MergeComparison::TAKE])) {
                $choices[$row['key']] = MergeComparison::TAKE;
            }
        }

        return $choices;
    }

    /** The kept copy's own date, as an approved alternative reading citing its catalogue, before the other is taken */
    private function keptDateReading(Manuscript $kept, Manuscript $removed, string $evidence): ?FieldSuggestion
    {
        $value = trim((string) $kept->copy_date_raw);
        if ($value === '' || $value === trim((string) $removed->copy_date_raw)) {
            return null;
        }
        $citation = trim((string) $kept->catalog_citation, '[] ');

        return FieldSuggestion::create([
            'suggestable_type' => Manuscript::class,
            'suggestable_id' => $kept->id,
            'kind' => 'field',
            'field_name' => 'copy_date_raw',
            'current_value' => (string) $removed->copy_date_raw,
            'suggested_value' => $value,
            'rationale_citation' => $citation ?: null,
            'credit_name' => mb_substr($citation ? 'فهرست ' . $citation : 'فهرست اهدایی رهبر', 0, 120),
            'status' => 'approved',
            'standing' => 'alternative',
            'public_note' => mb_substr('قول فهرست اهدایی رهبر. تاریخ فهرست مؤید برگزیده شد: ' . $evidence . '.', 0, 2000),
            'resolution' => ['applied' => false, 'origin' => 'merge', 'merged_id' => $removed->id],
            'reviewed_at' => now(),
        ]);
    }

    /** The one copy of a library with this shelfmark and work, or null; a copy of the merged library is under the kept one */
    private function find(array $key): ?Manuscript
    {
        $library = Library::where('slug', $key['library'])->first();
        if (! $library && $key['library'] === ($this->data['library_merge']['removed'] ?? null)) {
            $library = Library::where('slug', $this->data['library_merge']['kept'])->first();
        }
        $workId = Work::where('slug', $key['work'])->value('id');
        if (! $library || ! $workId) {
            return null;
        }
        $copies = Manuscript::where('library_id', $library->id)->where('work_id', $workId)->where('shelfmark', $key['shelfmark'])->get();

        return $copies->count() === 1 ? $copies->first() : null;
    }

    private function mergedBefore(Manuscript $kept): bool
    {
        return AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $kept->id)->where('action', 'merge')
            ->where('new_values->corpus_fix', $this->fix)->exists();
    }

    /** Undoes a run, last first */
    private function revert(string $file): int
    {
        $backup = is_file($file) ? json_decode(file_get_contents($file), true) : null;
        if (($backup['command'] ?? null) !== $this->getName()) {
            $this->error("{$file}: not a backup of {$this->getName()}.");

            return self::FAILURE;
        }
        // the suggestions still waiting go; one a reviewer has decided stays, with what it did
        $queued = FieldSuggestion::whereIn('id', $backup['queued'] ?? [])->where('status', 'pending')->delete();
        $relinked = 0;
        foreach (array_reverse($backup['relinks'] ?? []) as $move) {
            $copy = Manuscript::find($move['copy_id']);
            $from = Person::find($move['from_id']);
            if (! $copy || ! $from || (int) $copy->scribe_id !== (int) $move['to_id']) {
                $this->warn("relink of #{$move['copy_id']}: changed since, left alone.");

                continue;
            }
            DB::transaction(function () use ($copy, $from, $move, $backup) {
                app(ContributorRelations::class)->set($copy, $from);
                AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'corpus_update',
                    'old_values' => ['scribe_id' => $move['to_id']], 'new_values' => ['scribe_id' => $from->id, 'rolled_back_log_id' => $move['log_id'],
                        'corpus_fix' => ($backup['fix'] ?? self::FIX) . ' --revert']]);
            });
            $relinked++;
        }
        $people = 0;
        foreach (array_reverse($backup['people'] ?? []) as $merge) {
            $log = AuditLog::find($merge['log_id']);
            if (! $log || Person::whereKey($merge['source_id'])->exists()) {
                $this->warn("person {$merge['source_id']} → {$merge['target_id']}: already split.");

                continue;
            }
            DB::transaction(fn () => app(AuditLogController::class)->undo($log, request()));
            $people++;
        }

        DB::table('manuscript_relations')->whereIn('id', $backup['relations'] ?? [])->delete();

        $merger = app(RecordMerger::class);
        $done = 0;
        foreach (array_reverse($backup['merges'] ?? []) as $merge) {
            $target = Manuscript::find($merge['target_id']);
            if (! $target || Manuscript::whereKey($merge['source_id'])->exists()) {
                $this->warn("{$merge['source_id']} → {$merge['target_id']}: already split, or the kept copy is gone.");

                continue;
            }
            DB::transaction(function () use ($merger, $target, $merge) {
                // the scribe rows taken away come back first, so the undo removes them with the others it added
                DB::table('manuscript_people')->insertOrIgnore($merge['dropped_scribe_rows'] ?? []);
                $merger->undoManuscriptMerge($target, $merge['result']);
                $target->refresh();
                if ($merge['date_reading_id'] ?? null) {
                    FieldSuggestion::whereKey($merge['date_reading_id'])->delete();
                }
                FormerLocation::remove($target, $merge['former_location']);
                $target->save();
                AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $target->id, 'action' => 'rollback_merge',
                    'old_values' => ['rolled_back_log_id' => $merge['log_id'] ?? null, 'target_id' => $target->id],
                    'new_values' => ['restored_manuscript_id' => $merge['source_id'], 'corpus_fix' => ($backup['fix'] ?? self::FIX) . ' --revert']]);
            });
            $done++;
        }

        $library = 0;
        if ($lib = $backup['library'] ?? null) {
            $target = Library::find($lib['target_id']);
            if ($target && ! Library::find($lib['source_id'])) {
                DB::transaction(function () use ($target, $lib) {
                    app(LibraryMerger::class)->undoMerge($target, $lib['result']);
                    AuditLog::create(['user_id' => null, 'auditable_type' => Library::class, 'auditable_id' => $target->id, 'action' => 'rollback_merge',
                        'old_values' => ['rolled_back_log_id' => $lib['log_id'] ?? null], 'new_values' => ['restored_library_id' => $lib['source_id'], 'corpus_fix' => ($backup['fix'] ?? self::FIX) . ' --revert']]);
                });
                $library = 1;
            } else {
                $this->warn("library #{$lib['source_id']}: already back, or the kept library is gone.");
            }
        }
        // a merge the run undid is made again, last
        $remerged = 0;
        $this->fix = ($backup['fix'] ?? self::FIX) . ' --revert';
        foreach ($backup['unmerged'] ?? [] as $item) {
            $removed = Manuscript::find($item['source_id']);
            $kept = Manuscript::find($item['target_id']);
            if (! $removed || ! $kept) {
                $this->warn("unmerge of #{$item['source_id']}: merged again or gone, left alone.");

                continue;
            }
            $this->note = $backup['note'] ?? self::NOTE;
            $this->mergePair(app(RecordMerger::class), $removed, $kept, [], null);
            $remerged++;
        }
        $remerged && $this->info("Merged again {$remerged}.");
        $this->info(sprintf('Reverted %d merges, %d relations, %d library merge, %d person merges, %d relinks and %d queued.', $done, count($backup['relations'] ?? []), $library, $people, $relinked, $queued));

        return self::SUCCESS;
    }
}
