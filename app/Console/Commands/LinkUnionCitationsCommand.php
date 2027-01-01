<?php

namespace App\Console\Commands;

use App\Http\Controllers\SourceController;
use App\Models\Cataloger;
use App\Models\CatalogVolumePart;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Sources\FirstHandCatalogers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Puts the copies of a union catalogue at the page of the library catalogue it cites for each («[ف: 1-92]»), as Fankha's
 * copies stand at theirs (step 14.936, backlog item 217). The first is «معجم المخطوطات العراقية»; its citations are read
 * outside the app (../fahares-sources/iraq/first-hand/build_links.py) into a gzipped TSV:
 *   key, source, volume, page, raw: the copy's running number in the union catalogue (metadata.union.key), the code of
 *   the catalogue cited, its volume and page, and the citation as printed.
 *
 * Only the citation is written, as an entry of origin union_citation without a text; the copy itself is not changed. A
 * copy that has an entry at that place, whoever made it and even a rejected one, takes none, so it is safe to run again.
 * A copy merged into another is found by its entry in the union catalogue, which went with it.
 *
 * A file may instead hold places found by comparing the copy with a catalogue the union catalogue does not cite (step
 * 14.956: the copies of Amir al-Mu'minin's library in «تراثنا»). Its rows have more columns:
 *   method, confidence, number, copy_page, entry_text, copy_text: how the place was found, the printed entry's number,
 *   the page of the copy's own lines, and the printed text of the entry and of the copy («\n» for a new line).
 * Such an entry is a machine match (origin match), marked as one on the site and open to review, never a citation.
 *
 * --undo removes the entries of the file that nobody has reviewed or added a text to.
 */
class LinkUnionCitationsCommand extends Command
{
    protected $signature = 'catalogs:link-union-citations
        {--data= : The gzipped TSV of the citations}
        {--union=mujam-iraq : The code of the union catalogue}
        {--dry-run : Report what would be written, without saving}
        {--undo : Remove the entries this file made}';

    protected $description = 'Link the copies of a union catalogue to the pages of the library catalogues it cites, or that describe them';

    public function handle(): int
    {
        $union = Source::where('code', $this->option('union'))->first();
        $rows = $union ? $this->rows((string) $this->option('data')) : null;
        if (! $rows) {
            $this->error($union ? 'The data file is not there or has no rows.' : "The source {$this->option('union')} is not on the site.");

            return self::FAILURE;
        }
        $volumes = $this->volumes(array_unique(array_column($rows, 'source')));
        $missing = collect($rows)->map(fn ($r) => "{$r['source']}/{$r['volume']}")->unique()->reject(fn ($v) => isset($volumes[$v]));
        if ($missing->isNotEmpty()) {
            $this->error('Volumes that are not on the site: ' . $missing->implode(', '));

            return self::FAILURE;
        }

        $copies = $this->copies($union, array_column($rows, 'key'));
        $places = [];
        $counts = ['written' => 0, 'there already' => 0, 'copy not found' => 0];
        $by = [];
        foreach ($rows as $r) {
            if (! isset($copies[$r['key']])) {
                $counts['copy not found']++;
                $this->option('verbose') && $this->line("no copy {$r['key']}");

                continue;
            }
            $volume = $volumes["{$r['source']}/{$r['volume']}"];
            $places[$copies[$r['key']] . "|{$volume->id}|{$r['page']}"] = [$copies[$r['key']], $volume, $r];
        }

        return $this->option('undo') ? $this->undo($places) : $this->write($places, $counts, $by);
    }

    /** @param  array<string, array{0: int, 1: object, 2: array}>  $places */
    private function write(array $places, array $counts, array $by): int
    {
        $held = $this->held($places);
        $now = now();
        $new = [];
        foreach ($places as $at => [$copy, $volume, $r]) {
            if (isset($held[$at])) {
                $counts['there already']++;

                continue;
            }
            $counts['written']++;
            $by["{$r['source']}/{$r['volume']}"] = ($by["{$r['source']}/{$r['volume']}"] ?? 0) + 1;
            $new[] = [
                'citable_type' => Manuscript::class, 'citable_id' => $copy, 'source_id' => $volume->source_id, 'source_volume_id' => $volume->id,
                'volume_number' => (int) $r['volume'], 'page_start' => (int) $r['page'], 'role' => SourceEntry::ROLE_ENTRY,
                'citation_text' => $r['raw'] ?: null, 'status' => SourceEntry::STATUS_UNVERIFIED, 'created_at' => $now, 'updated_at' => $now,
            ] + (self::matched($r) ? $this->match($r) : ['text_status' => SourceEntry::TEXT_NONE, 'origin' => SourceEntry::ORIGIN_UNION_CITATION]);
        }
        ksort($by);
        foreach ($by as $volume => $n) {
            $this->line("  {$volume}: {$n}");
        }
        if (! $this->option('dry-run')) {
            foreach (array_chunk($new, 500) as $chunk) {
                DB::table('source_entries')->insert($chunk);
            }
            $this->catalogers($places);
            $this->forget($places);
        }
        $this->info(collect($counts)->map(fn ($n, $what) => "{$n} {$what}")->implode(', ') . ($this->option('dry-run') ? ' (dry run).' : '.'));

        return self::SUCCESS;
    }

    /** A row whose place was found by comparison, not cited by the union catalogue. */
    private static function matched(array $r): bool
    {
        return ($r['method'] ?? '') !== '';
    }

    private function match(array $r): array
    {
        $text = fn (string $column) => trim(str_replace('\n', "\n", $r[$column] ?? '')) ?: null;

        return [
            'origin' => SourceEntry::ORIGIN_MATCH, 'match_method' => $r['method'], 'confidence' => (int) $r['confidence'],
            'entry_number' => (int) $r['number'] ?: null, 'shelfmark_page' => (int) $r['copy_page'] ?: null,
            'entry_text' => $text('entry_text'), 'copy_text' => $text('copy_text'),
            'text_volume_number' => (int) $r['volume'], 'text_page' => (int) $r['page'], 'text_status' => SourceEntry::TEXT_AUTO,
        ];
    }

    private function undo(array $places): int
    {
        $ids = [];
        foreach ($this->held($places) as $at => $entry) {
            $r = $places[$at][2];
            $own = self::matched($r)
                ? $entry->origin === SourceEntry::ORIGIN_MATCH && $entry->match_method === $r['method'] && $entry->status === SourceEntry::STATUS_UNVERIFIED
                    && $entry->text_status === SourceEntry::TEXT_AUTO
                : $entry->origin === SourceEntry::ORIGIN_UNION_CITATION && $entry->text_status === SourceEntry::TEXT_NONE;
            if ($own && $entry->reviewed_by === null) {
                $ids[] = $entry->id;
            }
        }
        if (! $this->option('dry-run')) {
            foreach (array_chunk($ids, 1000) as $chunk) {
                DB::table('source_entries')->whereIn('id', $chunk)->delete();
            }
            $this->catalogers($places);
            $this->forget($places);
        }
        $this->info(count($ids) . ' removed' . ($this->option('dry-run') ? ' (dry run).' : '.'));

        return self::SUCCESS;
    }

    /** The entries the copies have at these places: «copy|volume|page» => entry. */
    private function held(array $places): array
    {
        $held = [];
        foreach (array_chunk(array_values(array_unique(array_column($places, 0))), 1000) as $chunk) {
            $entries = DB::table('source_entries')->where('citable_type', Manuscript::class)->whereIn('citable_id', $chunk)
                ->whereNotNull('source_volume_id')->get(['id', 'citable_id', 'source_volume_id', 'page_start', 'origin', 'match_method', 'status', 'reviewed_by', 'text_status']);
            foreach ($entries as $e) {
                $at = "{$e->citable_id}|{$e->source_volume_id}|{$e->page_start}";
                isset($places[$at]) && $held[$at] = $e;
            }
        }

        return $held;
    }

    /** @return list<array<string, string>>|null */
    private function rows(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }
        $lines = explode("\n", trim(gzdecode(file_get_contents($path)) ?: ''));
        $head = explode("\t", array_shift($lines));

        return array_map(fn ($line) => array_combine($head, explode("\t", $line)), array_filter($lines));
    }

    /** @return array<string, object> «code/number» => the volume */
    private function volumes(array $codes): array
    {
        return DB::table('source_volumes as v')->join('sources as s', 's.id', '=', 'v.source_id')->whereIn('s.code', $codes)
            ->get(['v.id', 'v.source_id', 'v.volume_number', 's.code'])->keyBy(fn ($v) => "{$v->code}/{$v->volume_number}")->all();
    }

    /** @return array<string, int> the running number of a copy => its id */
    private function copies(Source $union, array $keys): array
    {
        $wanted = array_flip($keys);
        $found = [];
        $byNumber = [];
        // volume by volume, on the index of the source's places: one ordered read of all its entries is slow
        foreach (DB::table('source_entries')->where('source_id', $union->id)->distinct()->pluck('volume_number') as $volume) {
            $rows = DB::table('source_entries as e')->join('manuscripts as m', 'm.id', '=', 'e.citable_id')->where('e.source_id', $union->id)
                ->where('e.volume_number', $volume)->where('e.citable_type', Manuscript::class)->get(['e.entry_number', 'm.id as copy', 'm.metadata']);
            foreach ($rows as $r) {
                $key = json_decode((string) $r->metadata, true)['union']['key'] ?? null;
                if ($key !== null && isset($wanted[$key])) {
                    $found[$key] = (int) $r->copy;
                }
                if ($r->entry_number) {
                    $byNumber["{$volume}.{$r->entry_number}"][(int) $r->copy] = true;
                }
            }
        }
        // a copy merged into another: its entry says its number, the kept record's metadata another's
        foreach (array_diff_key($wanted, $found) as $key => $_) {
            if (count($byNumber[$key] ?? []) === 1) {
                $found[$key] = array_key_first($byNumber[$key]);
            }
        }

        return $found;
    }

    /** The cataloger of each copy by its new entry, and the counts of the parts and people (step 14.967). */
    private function catalogers(array $places): void
    {
        $volumes = array_values(array_unique(array_map(fn ($p) => (int) $p[1]->id, $places)));
        FirstHandCatalogers::assign($volumes);
        CatalogVolumePart::recount(DB::table('catalog_volume_parts')->whereIn('catalog_volume_id', $volumes)->pluck('id')->all());
        Cataloger::recount(FirstHandCatalogers::people($volumes));
    }

    private function forget(array $places): void
    {
        Cache::forget('sources:shelf');
        foreach (array_unique(array_map(fn ($p) => (int) $p[1]->source_id, $places)) as $id) {
            SourceController::forgetLinked($id);
        }
    }
}
