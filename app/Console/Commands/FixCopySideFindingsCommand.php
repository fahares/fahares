<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\User;
use App\Models\Work;
use App\Statements\Decided;
use App\Suggestions\ProtectedColumns;
use App\Support\CopyDateRange;
use App\Support\CopyExtent;
use App\Support\HijriYear;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * What checking backlog item 52 against the library catalogues' printed pages found besides the scripts (step 14.444),
 * from database/data/step14_444_copy_side_fixes.json:
 *  - «dates»: copy dates the printed page gives otherwise (three copies typed in 1313 and 1314 Shamsi, not «1314ق»;
 *    Marashi 14269/1 copied in 1263, not 1363);
 *  - «scribe_names»: a scribe name that is no name («حروچینی», the catalogue's «حروفچینی» in the script's place);
 *  - «texts»: an incipit or explicit that holds the catalogue's label, or was missed (step 14.914);
 *  - «fills»: what a copy's record says and the import missed («set»: folios, range, lines, dimensions, scribe_name, copy_date_raw,
 *    copy_place), each only while its field is empty and no reviewer decided it (step 14.914);
 *  - «authors»: the author of a copy's work, where the import gave the work another's name («author_slug»: the site's
 *    person of the right one), unless a reviewer decided it (step 14.931);
 *  - «citations»: a Fankha citation whose volume or page is misprinted («[ف: 509-2]» for 2-509), to the page of the
 *    library's own catalogue that describes the copy («source», «from» and «to» as [volume, page]; step 14.990);
 *  - «shelfmarks»: a shelfmark Fankha misprints («5100» for 510), to the number the library's catalogue prints over the
 *    copy's description («to»), unless a reviewer decided it (step 14.995);
 *  - «matches»: copies an import filed under a guessed work, read again and found right: the match of the copy's entry in
 *    «source» is verified, as one batch in the name of the reviewer who decides it (--user; step 14.995);
 *  - «photo_citations»: Fankha citations «[عکسی …: ف: N-P]» of a library's copies that point to its main catalogue.
 *    They go to the same volume of its catalogue of photographic copies, with the cataloguer that volume's other
 *    entries have.
 * A copy is changed only while its field still holds «from», and a citation only while it points to the main
 * catalogue, so a second run changes nothing. Every write is in the audit log.
 */
class FixCopySideFindingsCommand extends Command
{
    protected $signature = 'fahares:fix-copy-side-findings
        {--file=database/data/step14_444_copy_side_fixes.json : The decision file}
        {--apply : Write; without it the command only reports}
        {--user= : The reviewer\'s id, whose decision the verified «matches» are (needed for them with --apply)}';

    protected $description = 'Step 14.444: copy dates, a scribe name and photographic-copy citations the printed catalogues correct';

    private const FIX = 'fix-copy-side-findings (step 14.444)';

    /** The step the audit log names: the file's own, or the first file's. */
    private string $fix = self::FIX;

    private array $counts = ['dates' => 0, 'scribe_names' => 0, 'texts' => 0, 'fills' => 0, 'authors' => 0, 'citations' => 0, 'shelfmarks' => 0, 'matches' => 0, 'already' => 0, 'missing' => 0];

    public function handle(): int
    {
        // a fresh count each run: the container hands out the same command object to each call in one process
        $this->counts = array_map(fn () => 0, $this->counts);
        $apply = (bool) $this->option('apply');
        $data = json_decode((string) file_get_contents(base_path($this->option('file'))), true, flags: JSON_THROW_ON_ERROR);
        $this->fix = isset($data['step']) ? "fix-copy-side-findings (step {$data['step']})" : self::FIX;
        $touched = [];
        $user = $this->option('user') ? User::find($this->option('user')) : null;
        if ($apply && ($data['matches'] ?? []) && ! $user?->can('catalog_refs.review')) {
            $this->error('The file verifies matches: --apply needs --user, a reviewer of the matches.');

            return self::FAILURE;
        }

        foreach ($data['dates'] ?? [] as $row) {
            if (! ($m = $this->copy($row)) || $this->already($m->copy_date_raw, $row)) {
                continue;
            }
            $this->counts['dates']++;
            $range = CopyDateRange::parse($row['copy_date_raw']);
            $new = ['copy_date_raw' => $row['copy_date_raw'], 'copy_date_hijri_year' => HijriYear::parse($row['copy_date_raw']), 'copy_date_from' => $range['from'],
                'copy_date_to' => $range['to'], 'copy_date_kind' => $range['kind'], 'copy_date_certainty' => $range['certainty'], 'copy_date_hedge_raw' => $range['hedge']];
            $this->line("  #{$m->id} date «{$m->copy_date_raw}» → «{$row['copy_date_raw']}» ({$range['from']}–{$range['to']})");
            if ($apply) {
                $this->write($m, $new, $row['page']);
                $touched[] = $m->id;
            }
        }

        foreach ($data['scribe_names'] ?? [] as $row) {
            if (! ($m = $this->copy($row)) || $this->already($m->scribe_name, $row)) {
                continue;
            }
            $this->counts['scribe_names']++;
            $this->line("  #{$m->id} scribe «{$m->scribe_name}» → —");
            if ($apply) {
                DB::table('manuscript_people')->where('manuscript_id', $m->id)->where('role', 'scribe')->whereNull('person_id')->where('name', $row['from'])->delete();
                $this->write($m, ['scribe_name' => null], $row['page']);
                $touched[] = $m->id;
            }
        }

        foreach ($data['texts'] ?? [] as $row) {
            if (! in_array($row['field'], ['incipit_text', 'explicit_text'], true) || ! ($m = $this->copy($row)) || $this->already($m->{$row['field']}, $row)) {
                continue;
            }
            $this->counts['texts']++;
            $this->line("  #{$m->id} {$row['field']} «{$m->{$row['field']}}» → «{$row['to']}»");
            if ($apply) {
                $this->write($m, [$row['field'] => $row['to']], $row['page']);
                $touched[] = $m->id;
            }
        }

        $this->fills($data['fills'] ?? [], $apply, $touched);
        $this->authors($data['authors'] ?? [], $apply, $touched);

        $this->citations($data['citations'] ?? [], $apply, $touched);
        $this->shelfmarks($data['shelfmarks'] ?? [], $apply, $touched);
        $this->matches($data['matches'] ?? [], $apply, $user);

        foreach ($data['photo_citations'] ?? [] as $rule) {
            $this->photoCitations($rule, $apply, $touched);
        }

        if ($touched) {
            foreach (array_chunk(array_values(array_unique($touched)), 500) as $ids) {
                Manuscript::whereIn('id', $ids)->get()->searchable();
            }
        }

        $this->info($apply ? 'Written.' : 'Dry run: nothing written.');
        foreach ($this->counts as $k => $n) {
            $this->line(sprintf('  %-14s %4d', $k, $n));
        }

        return self::SUCCESS;
    }

    /** The empty fields of a copy take what its record says; the model reads the hedges and the city from them. */
    private function fills(array $rows, bool $apply, array &$touched): void
    {
        $guard = $rows ? ProtectedColumns::for(Manuscript::class, reviewedOnly: true) : null;
        $scribes = [];
        foreach ($rows as $row) {
            if (! ($m = $this->copy($row))) {
                continue;
            }
            $new = array_intersect_key($row['set'], array_flip(['folios', 'lines', 'dimensions', 'scribe_name', 'copy_place', 'copy_date_raw']));
            if (isset($row['set']['range']) && $m->folios === null && $m->pages === null) {
                [$new['range_from'], $new['range_to'], $new['range_from_number'], $new['range_to_number']] = CopyExtent::parseRange($row['set']['range']);
            }
            if ($m->pages !== null || $m->range_from !== null) {
                unset($new['folios']);
            }
            $new = $guard->strip($m->id, array_filter($new, fn ($v, $k) => blank($m->{$k}), ARRAY_FILTER_USE_BOTH));
            if (! $new) {
                $this->counts['already']++;
                continue;
            }
            $this->counts['fills']++;
            if ($this->counts['fills'] <= 5) {
                $this->line("  #{$m->id} + " . json_encode($new, JSON_UNESCAPED_UNICODE));
            }
            if ($apply) {
                DB::transaction(function () use ($m, $new, $row) {
                    $old = array_intersect_key($m->getAttributes(), $new);
                    Manuscript::withoutSyncingToSearch(fn () => $m->forceFill($new)->save());
                    AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $m->id, 'action' => 'corpus_update',
                        'old_values' => $old, 'new_values' => $new + ['page' => $row['page'], 'corpus_fix' => $this->fix]]);
                });
                $touched[] = $m->id;
                if (isset($new['scribe_name'])) {
                    $scribes[] = $m->id;
                }
            }
        }
        if ($scribes) {
            // the statement model reads the scribe a copy's columns name (step 14.897)
            Decided::written($scribes);
        }
    }

    /** The author of a copy's work, while the work still has the wrong name and no reviewer decided it. */
    private function authors(array $rows, bool $apply, array &$touched): void
    {
        foreach ($rows as $row) {
            if (! ($m = $this->copy($row)) || ! $m->work || $this->already($m->work->author_name, $row)) {
                continue;
            }
            $person = isset($row['author_slug']) ? Person::where('slug', $row['author_slug'])->first() : null;
            if (isset($row['author_slug']) && ! $person) {
                $this->counts['missing']++;
                $this->warn("  no person: {$row['author_slug']}");
                continue;
            }
            $new = ['author_name' => $person?->name ?? $row['author_name'], 'author_id' => $person?->id];
            if (count(ProtectedColumns::for(Work::class, [$m->work_id], reviewedOnly: true)->strip($m->work_id, $new)) < 2) {
                $this->counts['already']++;
                $this->warn("  a reviewer decided the author of work #{$m->work_id}");
                continue;
            }
            $this->counts['authors']++;
            $this->line("  work #{$m->work_id} «{$m->work->primary_title}» author «{$m->work->author_name}» → «{$new['author_name']}»");
            if ($apply) {
                DB::transaction(function () use ($m, $new, $row) {
                    $old = array_intersect_key($m->work->getAttributes(), $new);
                    $m->work->forceFill($new)->save();
                    AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $m->work_id, 'action' => 'corpus_update',
                        'old_values' => $old, 'new_values' => $new + ['page' => $row['page'], 'corpus_fix' => $this->fix]]);
                });
                $touched[] = $m->id;
            }
        }
    }

    /** A misprinted Fankha citation goes to the volume and page the catalogue has the copy on; its printed wording stays. */
    private function citations(array $rows, bool $apply, array &$touched): void
    {
        foreach ($rows as $row) {
            if (! ($m = $this->copy($row))) {
                continue;
            }
            [$volume, $page] = $row['to'];
            $to = DB::table('source_volumes as v')->join('sources as s', 's.id', '=', 'v.source_id')->where('s.code', $row['source'])
                ->where('v.volume_number', $volume)->first(['v.id', 'v.source_id']);
            if (! $to) {
                $this->counts['missing']++;
                $this->warn("  {$row['source']} has no volume {$volume}");

                continue;
            }
            $entries = DB::table('source_entries')->where('citable_type', (new Manuscript)->getMorphClass())->where('citable_id', $m->id)
                ->where('legacy_type', 'fankha_citation');
            $e = (clone $entries)->where('volume_number', $row['from'][0])->where('page_start', $row['from'][1])->whereNull('reviewed_by')->first();
            if (! $e) {
                $this->counts[(clone $entries)->where('source_volume_id', $to->id)->where('page_start', $page)->exists() ? 'already' : 'missing']++;

                continue;
            }
            $this->counts['citations']++;
            $this->line("  copy #{$m->id} {$e->citation_text} → {$row['source']} {$volume}:{$page}");
            if ($apply) {
                $new = ['source_id' => $to->source_id, 'source_volume_id' => $to->id, 'volume_number' => $volume, 'page_start' => $page, 'page_end' => null,
                    // the cataloguer the volume's other citations have
                    'cataloger_id' => DB::table('source_entries')->where('source_volume_id', $to->id)->whereNotNull('cataloger_id')->groupBy('cataloger_id')->orderByRaw('count(*) desc')->value('cataloger_id')];
                DB::transaction(function () use ($e, $new) {
                    DB::table('source_entries')->where('id', $e->id)->update($new + ['updated_at' => now()]);
                    AuditLog::create(['user_id' => null, 'auditable_type' => SourceEntry::class, 'auditable_id' => $e->id, 'action' => 'corpus_update',
                        'old_values' => array_intersect_key((array) $e, $new), 'new_values' => $new + ['corpus_fix' => $this->fix]]);
                });
                $touched[] = $m->id;
            }
        }
    }

    /** A misprinted shelfmark goes to the printed one; the save moves the copy to the collection its number names. */
    private function shelfmarks(array $rows, bool $apply, array &$touched): void
    {
        foreach ($rows as $row) {
            if ($this->find(['shelfmark' => $row['to']] + $row)) {
                $this->counts['already']++;

                continue;
            }
            if (! ($m = $this->copy($row))) {
                continue;
            }
            if (! ProtectedColumns::for(Manuscript::class, [$m->id], true)->strip($m->id, ['shelfmark' => $row['to']])) {
                $this->counts['already']++;
                $this->warn("  #{$m->id} {$row['shelfmark']}: a reviewer decided it");

                continue;
            }
            $this->counts['shelfmarks']++;
            $this->line("  #{$m->id} shelfmark «{$m->shelfmark}» → «{$row['to']}»");
            if ($apply) {
                DB::transaction(function () use ($m, $row) {
                    Manuscript::withoutSyncingToSearch(fn () => $m->forceFill(['shelfmark' => $row['to']])->save());
                    AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $m->id, 'action' => 'corpus_update',
                        'old_values' => ['shelfmark' => $row['shelfmark']], 'new_values' => ['shelfmark' => $row['to'], 'page' => $row['page'], 'corpus_fix' => $this->fix]]);
                });
                $touched[] = $m->id;
            }
        }
    }

    /** The guessed matches read again, verified together while the copy is still under the work it was judged under. */
    private function matches(array $rows, bool $apply, ?User $user): void
    {
        $ids = [];
        foreach ($rows as $row) {
            if (! ($m = $this->copy($row))) {
                continue;
            }
            $entry = SourceEntry::where('citable_type', $m->getMorphClass())->where('citable_id', $m->id)->where('origin', SourceEntry::ORIGIN_MATCH)
                ->whereHas('source', fn ($q) => $q->where('code', $row['source']))->first();
            if (! $entry) {
                $this->counts['missing']++;
                $this->warn("  #{$m->id} {$row['shelfmark']}: no match in {$row['source']}");
            } elseif ($entry->status !== SourceEntry::STATUS_UNVERIFIED) {
                $this->counts['already']++;
            } else {
                $this->counts['matches']++;
                $ids[] = $entry->id;
            }
        }
        if ($apply && $ids) {
            $batch = SourceEntry::bulkVerify(SourceEntry::whereIn('id', $ids), $user, ['rule' => 'second-reading', 'step' => $this->fix]);
            $this->line("  Verified as batch #{$batch->id}.");
        }
    }

    private function copy(array $row): ?Manuscript
    {
        $m = $this->find($row);
        if (! $m) {
            $this->counts['missing']++;
            $this->warn("  not found: {$row['city']} / {$row['library']} / {$row['shelfmark']} (" . ($row['work'] ?? '—') . ')');
        }

        return $m;
    }

    private function find(array $row): ?Manuscript
    {
        return Manuscript::where('city', $row['city'])->where('library', $row['library'])->where('shelfmark', $row['shelfmark'])
            // a copy of a library whose shelfmarks are its own is named without its work, whose slug may differ here
            ->when(isset($row['work']), fn ($q) => $q->whereHas('work', fn ($w) => $w->where('slug', $row['work'])))->first();
    }

    private function already(?string $value, array $row): bool
    {
        if ($value === $row['from']) {
            return false;
        }
        $this->counts['already']++;

        return true;
    }

    private function write(Manuscript $m, array $new, string $page): void
    {
        DB::transaction(function () use ($m, $new, $page) {
            DB::table('manuscripts')->where('id', $m->id)->update($new + ['updated_at' => now()]);
            AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $m->id, 'action' => 'corpus_update',
                'old_values' => array_intersect_key($m->getAttributes(), $new), 'new_values' => $new + ['page' => $page, 'corpus_fix' => $this->fix]]);
        });
    }

    /** «[عکسی: ف: 5-16]» of a copy of the library, on its main catalogue: to the same volume of the photographic one. */
    private function photoCitations(array $rule, bool $apply, array &$touched): void
    {
        $from = DB::table('sources')->where('code', $rule['from'])->value('id');
        $to = DB::table('sources')->where('code', $rule['to'])->value('id');
        $volumes = DB::table('source_volumes')->where('source_id', $to)->pluck('id', 'volume_number');
        // each volume's cataloguer, as its other Fankha citations have it
        $catalogers = DB::table('source_entries')->where('source_id', $to)->where('legacy_type', 'fankha_citation')->whereNotNull('cataloger_id')
            ->select('source_volume_id', 'cataloger_id', DB::raw('count(*) as n'))->groupBy('source_volume_id', 'cataloger_id')->orderByDesc('n')->get()
            ->unique('source_volume_id')->pluck('cataloger_id', 'source_volume_id');

        $entries = DB::table('source_entries as se')->join('manuscripts as m', 'm.id', '=', 'se.citable_id')
            ->where('se.citable_type', (new Manuscript)->getMorphClass())->where('se.legacy_type', 'fankha_citation')
            ->where('se.source_id', $from)->where('m.library', $rule['library'])
            ->whereRaw("se.citation_text regexp '^\\\\[[[:space:]]*عکسی'")
            ->orderBy('se.id')->get(['se.id', 'se.citable_id', 'se.volume_number', 'se.source_volume_id', 'se.cataloger_id', 'se.citation_text']);
        foreach ($entries as $e) {
            $volume = $volumes[$e->volume_number] ?? null;
            if (! $volume) {
                $this->warn("  entry #{$e->id} {$e->citation_text}: the photographic catalogue has no volume {$e->volume_number}");
                continue;
            }
            $this->counts['citations']++;
            $new = ['source_id' => $to, 'source_volume_id' => $volume, 'cataloger_id' => $catalogers[$volume] ?? null];
            if ($this->counts['citations'] <= 5) {
                $this->line("  copy #{$e->citable_id} {$e->citation_text} → {$rule['to']} vol {$e->volume_number}");
            }
            if ($apply) {
                DB::transaction(function () use ($e, $new, $from) {
                    DB::table('source_entries')->where('id', $e->id)->update($new + ['updated_at' => now()]);
                    AuditLog::create(['user_id' => null, 'auditable_type' => SourceEntry::class, 'auditable_id' => $e->id, 'action' => 'corpus_update',
                        'old_values' => ['source_id' => $from, 'source_volume_id' => $e->source_volume_id, 'cataloger_id' => $e->cataloger_id],
                        'new_values' => $new + ['corpus_fix' => $this->fix]]);
                });
                $touched[] = $e->citable_id;
            }
        }
    }
}
