<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Suggestions\ProtectedColumns;
use App\Support\Certainty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills the certainty of copies' scribes and places of copying (backlog item 18, docs/plans/certainty-policy.md, step
 * 14.766), for what was saved before the columns existed; the model hooks of Manuscript and ManuscriptPerson do it for
 * what is saved since:
 *   - a scribe name that opens with a hedge word («محتملاً محمد بن شیخ علی») loses the word, which goes to
 *     scribe_hedge_raw with its level; the copy's scribe row (manuscript_people, role scribe) of the same person or
 *     name gets them too, and its name the same cut;
 *   - a scribe or patron row whose name opens with a hedge word is cut the same way, and one whose note is only a
 *     hedge word («گویا») takes it as its hedge and loses the note;
 *   - a place of copying keeps its text and gets copy_place_hedge_raw and copy_place_certainty («ترکیه (؟)»).
 * A copy whose scribe name a reviewer corrected keeps it (ProtectedColumns), and so do the scribe rows of a copy whose
 * people a reviewer changed; a place's text is not changed, so a corrected place gets its certainty from that text. Each write of a scribe name is logged (corpus_update).
 */
class SplitScribeHedgesCommand extends Command
{
    protected $signature = 'fahares:split-scribe-hedges
        {--apply : Write; without it the command only counts}
        {--show=10 : How many examples to list per kind}';

    protected $description = "Move the hedge words of copies' scribes and places of copying to their certainty columns";

    private const FIX = 'split-scribe-hedges (step 14.766)';

    private const NAME_LIKE = '^(به احتمال|منسوب به|محتملا|احتمالا|ظاهرا|گویا|شاید)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $show = (int) $this->option('show');
        $counts = ['scribe_name' => 0, 'scribe_row_matched' => 0, 'row_name' => 0, 'row_note' => 0, 'place' => 0, 'protected' => 0];
        $examples = [];
        $touched = [];

        // 1. The copy's scribe name, and its scribe row
        $copies = DB::table('manuscripts')->where('scribe_name', 'regexp', self::NAME_LIKE)->whereNull('scribe_hedge_raw')
            ->get(['id', 'scribe_name', 'scribe_id']);
        $guard = ProtectedColumns::for(Manuscript::class, $copies->pluck('id')->all());
        foreach ($copies as $copy) {
            [$name, $hedge] = Certainty::splitName($copy->scribe_name);
            if ($hedge === null) {
                continue;
            }
            $payload = $guard->strip((int) $copy->id, ['scribe_name' => $name]);
            if ($payload === []) {
                $counts['protected']++;
                continue;
            }
            $counts['scribe_name']++;
            $examples['scribe_name'][] = "#{$copy->id} «{$copy->scribe_name}» → «{$name}» ({$hedge})";
            $rows = $guard->protectsRows((int) $copy->id, 'people') ? collect()
                : DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('role', 'scribe')->whereNull('hedge_raw')
                    ->where(fn ($q) => $q->where('name', $copy->scribe_name)->when($copy->scribe_id, fn ($q) => $q->orWhere('person_id', $copy->scribe_id)))
                    ->get(['id', 'name', 'person_id']);
            $counts['scribe_row_matched'] += $rows->count();
            if (! $apply) {
                continue;
            }
            DB::transaction(function () use ($copy, $name, $hedge, $rows) {
                DB::table('manuscripts')->where('id', $copy->id)->update(['scribe_name' => $name, 'scribe_hedge_raw' => $hedge, 'scribe_certainty' => Certainty::of($hedge), 'updated_at' => now()]);
                foreach ($rows as $row) {
                    DB::table('manuscript_people')->where('id', $row->id)->update(['hedge_raw' => $hedge, 'certainty' => Certainty::of($hedge),
                        'name' => $row->name === $copy->scribe_name ? $name : $row->name, 'updated_at' => now()]);
                }
                AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'corpus_update',
                    'old_values' => ['scribe_name' => $copy->scribe_name], 'new_values' => ['scribe_name' => $name, 'scribe_hedge_raw' => $hedge, 'corpus_fix' => self::FIX]]);
            });
            $touched[] = (int) $copy->id;
        }

        // 2. Scribe and patron rows: a hedge word that opens the name, or that is the whole note
        $rows = DB::table('manuscript_people')->whereIn('role', ['scribe', 'patron'])->whereNull('hedge_raw')
            ->where(fn ($q) => $q->where('name', 'regexp', self::NAME_LIKE)->orWhere('note', 'regexp', '^[(]?(به احتمال|منسوب به|محتملا|احتمالا|ظاهرا|گویا|شاید|؟)'))
            ->get(['id', 'manuscript_id', 'person_id', 'name', 'note']);
        $rowGuard = ProtectedColumns::for(Manuscript::class, $rows->pluck('manuscript_id')->unique()->values()->all());
        foreach ($rows as $row) {
            [$name, $hedge] = Certainty::splitName($row->name);
            $note = Certainty::onlyHedge($row->note);
            if (($hedge === null && $note === null) || $rowGuard->protectsRows((int) $row->manuscript_id, 'people')) {
                continue;
            }
            $counts[$hedge !== null ? 'row_name' : 'row_note']++;
            $examples[$hedge !== null ? 'row_name' : 'row_note'][] = "#{$row->manuscript_id} row {$row->id} «{$row->name}» / «{$row->note}» → " . ($hedge ?? $note);
            if ($apply) {
                DB::table('manuscript_people')->where('id', $row->id)->update(['name' => $name, 'hedge_raw' => $hedge ?? $note, 'certainty' => Certainty::of($hedge ?? $note),
                    'note' => $hedge === null ? null : $row->note, 'updated_at' => now()]);
                $touched[] = (int) $row->manuscript_id;
            }
        }

        // 3. The place of copying keeps its text; its hedge and certainty go beside it
        $places = DB::table('manuscripts')->whereNull('copy_place_certainty')->whereNotNull('copy_place')
            ->where(fn ($q) => $q->where('copy_place', 'like', '%؟%')->orWhere('copy_place', 'regexp', '^(به احتمال|منسوب به|محتملا|احتمالا|ظاهرا|گویا|شاید)|\\((به احتمال|محتملا|احتمالا|ظاهرا|گویا|شاید)[^)]*\\)$'))
            ->get(['id', 'copy_place']);
        $byPlace = [];
        foreach ($places as $copy) {
            $hedge = Certainty::placeHedge($copy->copy_place);
            if ($hedge === null) {
                continue;
            }
            $counts['place']++;
            $byPlace[$hedge][] = (int) $copy->id;
            if (count($examples['place'] ?? []) < $show) {
                $examples['place'][] = "#{$copy->id} «{$copy->copy_place}» → {$hedge}";
            }
        }
        if ($apply) {
            foreach ($byPlace as $hedge => $ids) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    DB::table('manuscripts')->whereIn('id', $chunk)->update(['copy_place_hedge_raw' => $hedge, 'copy_place_certainty' => Certainty::of($hedge)]);
                }
            }
        }

        $this->info($apply ? 'Written.' : 'Dry run: nothing written.');
        foreach ($counts as $kind => $n) {
            $this->line(sprintf('  %-20s %6d', $kind, $n));
        }
        foreach ($examples as $kind => $list) {
            $this->line("-- {$kind}");
            foreach (array_slice($list, 0, $show) as $line) {
                $this->line("   {$line}");
            }
        }
        $guard->printTo($this, 'scribe names a reviewer corrected');

        if ($apply && $touched) {
            // the search index holds the scribe's name
            foreach (array_chunk(array_values(array_unique($touched)), 500) as $chunk) {
                Manuscript::whereIn('id', $chunk)->get()->searchable();
            }
        }

        return self::SUCCESS;
    }
}
