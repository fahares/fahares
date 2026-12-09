<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Sources\RecordEntries;
use App\Sources\SourceEntrySync;
use App\Suggestions\ProtectedColumns;
use App\Support\DerivedData;
use App\Support\HijriYear;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Rebuilds copies whose content on the site came from a neighbouring copy (item 87, step 13.70): the record's
 * identity (work, sequence, city, library, shelfmark, pages) is right, but its raw text, date, scribe, size and
 * citation are another copy's, or whose shelfmark was misread (step 13.87), or whose place and shelfmark were lost
 * where a page tag split its heading («علم الاكتاف», vol 22, step 14.30). The decision file, written by the corpus script `fankha_v2_rebuild_export.py`,
 * gives every content column from parser v2 with the value the site had. A copy is rebuilt only when its shelfmark
 * is unchanged, every listed column still holds that value and no reviewed correction protects any of them; then
 * what was made from the old content follows: its Fankha entry and cited page, the legacy catalogue reference,
 * its catalogue volume and cataloger (cleared for catalogs:link-volumes to relink) and a scribe link that named
 * the other copy's scribe, and what is derived from the content (DerivedData::syncCopies: date range, extent, excerpt
 * pointers, search documents). Run fahares:rebuild-scripts afterwards for the scripts. Without --apply it only reports.
 */
class RebuildCopiesCommand extends Command
{
    protected $signature = 'fahares:rebuild-copies
                            {--file= : Decision file (database/data/fankha_rebuild_copies_20261030.json)}
                            {--apply : Write the changes; without it the command only reports what it would do}';

    protected $description = 'Rebuild the content of copies that carry a neighbouring copy\'s text, from parser v2';

    private const COLUMNS = ['raw_text', 'scribe_name', 'has_other_scribes', 'is_bika', 'is_bita', 'is_autograph',
        'copy_date_raw', 'copy_date_hijri_year', 'copy_date_note', 'copy_place', 'commissioned_by', 'folios', 'lines', 'dimensions',
        'paper', 'binding', 'incipit_text', 'explicit_text', 'is_corrected', 'has_marginal_notes', 'is_ruled',
        'has_catchwords', 'is_facsimile', 'is_collated', 'is_illuminated', 'is_illustrated', 'has_author_marginalia',
        'copied_from_author_copy', 'collated_with_author_copy', 'corrected_by_author', 'metadata', 'shelfmark', 'sequence_number', 'city', 'library', 'library_id'];

    /** The extent columns besides folios, which CopyExtent leaves alone when a copy's text has no extent. */
    private const EXTENT = ['pages', 'extent_raw', 'range_from', 'range_to', 'range_from_number', 'range_to_number'];

    public function handle(): int
    {
        $path = $this->option('file') ?: database_path('data/fankha_rebuild_copies_20261030.json');
        $plan = File::exists($path) ? json_decode(File::get($path), true) : null;
        if (! $plan || ! isset($plan['records'])) {
            $this->error("Decision file missing or invalid: {$path}");
            return 1;
        }
        $apply = (bool) $this->option('apply');
        $guard = ProtectedColumns::for(Manuscript::class);
        // the text, the row and the source are the copy's Fankha entry's (step 14.399, backlog item 170)
        $rows = \App\Support\EntryColumns::query('manuscripts', ['id', 'catalog_id', 'shelfmark_key', 'catalog_volume_id', 'cataloger_id', 'scribe_id', 'script_names', 'script_style', 'catalog_citation', ...self::EXTENT, ...self::COLUMNS])
            ->whereIn('manuscripts.id', array_column($plan['records'], 'id'))->get()->keyBy('id');
        $counts = [];
        $problems = [];
        $writes = [];

        foreach ($plan['records'] as $rec) {
            $outcome = $this->check($rec, $rows[$rec['id']] ?? null, $guard);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            if ($outcome === 'write') {
                $writes[] = $rec;
            } elseif ($outcome !== 'already') {
                $problems[] = "#{$rec['id']} ({$rec['v2']}): {$outcome}";
            }
        }

        $this->table(['outcome', 'copies'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
        foreach ($problems as $line) {
            $this->warn($line);
        }
        $this->info(($apply ? 'Rebuilding ' : 'Would rebuild ') . count($writes) . ' copies.');
        if (! $apply || ! $writes) {
            return 0;
        }

        $note = basename($path);
        $renames = $this->scribeRenames($writes, $rows);
        DB::transaction(function () use ($writes, $rows, $note, $renames) {
            foreach ($writes as $rec) {
                $row = $rows[$rec['id']];
                $new = [];
                $old = [];
                foreach ($rec['changes'] as $field => $change) {
                    $new[$field] = $field === 'metadata' ? json_encode($change['to'], JSON_UNESCAPED_UNICODE) : $change['to'];
                    $old[$field] = $row->$field;
                }
                $citation = $rec['changes']['metadata']['to']['catalog_citation'] ?? null;
                $citationChanged = isset($rec['changes']['metadata'])
                    && ($rec['changes']['metadata']['from']['catalog_citation'] ?? null) !== $citation;
                // the citation goes to the copy's citation entry, the rest of the metadata to its row (step 14.413)
                $lifted = isset($new['metadata']) ? RecordEntries::liftCitation(['metadata' => $new['metadata']]) : [];
                array_key_exists('metadata', $lifted) && $new['metadata'] = $lifted['metadata'];
                $extra = [];
                if ($citationChanged) {
                    // the catalogue volume came from the other copy's citation: catalogs:link-volumes relinks it
                    $extra = ['catalog_volume_id' => null, 'cataloger_id' => null];
                }
                // fahares:rebuild-scripts leaves a copy with no «خط:» line alone, so its scripts would stay the other copy's
                if (isset($new['raw_text']) && ! preg_match(RebuildScriptsCommand::LINE, (string) $new['raw_text'])) {
                    $extra += ['script_names' => null, 'script_style' => null];
                    DB::table('manuscript_script')->where('manuscript_id', $rec['id'])->delete();
                }
                // a text with no extent (such as «همان نسخه بالا», step 14.110) keeps none of the other copy's: DerivedData
                // leaves the extent alone where the text gives none
                if (isset($new['raw_text']) && \App\Support\CopyExtent::fromText((string) $new['raw_text'])['raw'] === null) {
                    $extra += array_fill_keys(self::EXTENT, null);
                }
                // a cut date text keeps its sortable year in step, as the model's saving hook would (step 14.165)
                if (array_key_exists('copy_date_raw', $new) && ! array_key_exists('copy_date_hijri_year', $new)) {
                    $extra['copy_date_hijri_year'] = HijriYear::parse($new['copy_date_raw']);
                }
                if (array_key_exists('scribe_name', $new) && ! isset($renames[$row->scribe_id])) {
                    $extra['scribe_id'] = null;
                    DB::table('manuscript_people')->where('manuscript_id', $rec['id'])->where('role', ManuscriptPerson::SCRIBE)->delete();
                }
                // a misread shelfmark (the printed page has another digit) moves its sort key with it
                if (array_key_exists('shelfmark', $new)) {
                    $extra['shelfmark_key'] = $new['shelfmark'] === null ? null : mb_substr($new['shelfmark'], 0, 100);
                }
                // the text, the row and the catalogue volume are held by the copy's entries, not its columns (step 14.407)
                $held = ['raw_text' => 'text', 'sequence_number' => 'entry_number'];
                DB::table('manuscripts')->where('id', $rec['id'])->update(array_diff_key($new + $extra, $held, ['catalog_volume_id' => 1, 'cataloger_id' => 1]) + ['updated_at' => now()]);
                $entry = [];
                foreach ($held as $column => $key) {
                    array_key_exists($column, $new) && $entry[$key] = $new[$column];
                }
                $entry && RecordEntries::fankha((new Manuscript)->forceFill(['id' => $rec['id']]), $entry);
                $citationChanged && RecordEntries::take((new Manuscript)->forceFill(['id' => $rec['id']]), ['catalog_citation' => $citation], false);
                array_key_exists('catalog_volume_id', $extra) && SourceEntrySync::setCatalogue([$rec['id']], ['catalog_volume_id' => null, 'cataloger_id' => null]);
                AuditLog::create([
                    'user_id' => null,
                    'auditable_type' => Manuscript::class,
                    'auditable_id' => $rec['id'],
                    'action' => 'corpus_update',
                    'old_values' => $old + array_intersect_key((array) $row, $extra) + ($citationChanged ? ['catalog_citation' => $row->catalog_citation] : []),
                    'new_values' => $new + $extra + ($citationChanged ? ['catalog_citation' => $citation] : []) + ['corpus_fix' => $note, 'category' => 'rebuild', 'v2' => $rec['v2']],
                ]);
            }
        });
        // the scribe whose name the copies only spell out better keeps them, under the corrected name (step 14.224)
        foreach ($renames as $personId => $name) {
            $person = \App\Models\Person::find($personId);
            AuditLog::create(['user_id' => null, 'auditable_type' => \App\Models\Person::class, 'auditable_id' => $personId, 'action' => 'corpus_update',
                'old_values' => ['name' => $person->name], 'new_values' => ['name' => $name, 'corpus_fix' => $note]]);
            $person->update(['name' => $name]);
            $person->recountContributions();
            $person->searchable();
        }
        if ($renames) {
            $this->info(count($renames) . ' scribes renamed.');
        }
        // a copy given its library (step 14.30) counts there, and no longer where it was
        $libraries = collect($writes)->filter(fn ($r) => isset($r['changes']['library_id']))
            ->flatMap(fn ($r) => [$r['changes']['library_id']['from'], $r['changes']['library_id']['to']])->filter()->unique();
        foreach ($libraries as $id) {
            DB::table('libraries')->where('id', $id)->update(['manuscripts_count' => DB::table('manuscripts')->where('library_id', $id)->count()]);
        }
        $ids = array_column($writes, 'id');
        $relinked = SourceEntrySync::relinkVolumes($ids);
        SourceEntrySync::syncIds(Manuscript::class, $ids);
        // DB::table runs no model hook: the date range, extent, excerpt pointers and search documents follow here
        DerivedData::syncCopies($ids, $this);
        $this->info("Done ({$relinked} copies relinked to a catalogue volume). Now run catalogs:link-volumes and fahares:rebuild-scripts.");

        return 0;
    }

    /**
     * The people to rename instead of unlinking (step 14.224): a record with `"scribe": "rename"` says its new
     * scribe_name is the same scribe's name read right («محمد [اسماعیل] سبزواری» for «محمد», a date cut off the name).
     * The person keeps the copies when it carries the old name, every copy it wrote is in this file with the same new
     * name, and no other person has that name; otherwise the copy is unlinked as before.
     *
     * @return array<int, string> person id => new name
     */
    private function scribeRenames(array $writes, $rows): array
    {
        $byPerson = [];
        foreach ($writes as $rec) {
            $pid = $rows[$rec['id']]->scribe_id ?? null;
            if ($pid && ($rec['scribe'] ?? null) === 'rename' && isset($rec['changes']['scribe_name']['to'])) {
                $byPerson[$pid][$rec['id']] = $rec['changes']['scribe_name'];
            }
        }
        $renames = [];
        foreach ($byPerson as $pid => $changes) {
            $names = array_unique(array_column($changes, 'to'));
            $person = DB::table('people')->where('id', $pid)->first(['name']);
            $copies = DB::table('manuscripts')->where('scribe_id', $pid)->pluck('id')->all();
            if (count($names) !== 1 || ! $person || array_diff($copies, array_keys($changes))
                || array_filter($changes, fn ($c) => $c['from'] !== $person->name)
                || DB::table('works')->where('author_id', $pid)->exists()
                || DB::table('people')->where('id', '!=', $pid)->where('normalized_name', mb_substr(\App\Helpers\TextNormalizer::normalize(reset($names)), 0, 600))->exists()) {
                continue;
            }
            $renames[$pid] = reset($names);
        }

        return $renames;
    }

    private function check(array $rec, ?object $row, ProtectedColumns $guard): string
    {
        if (! $row) {
            return 'copy gone (merged or deleted)';
        }
        // a copy made in the panel (item 149) has no text of Fankha to be rebuilt from
        if ($row->catalog_id === null) {
            return 'not a copy of Fankha (made in the panel)';
        }
        // a shelfmark this file corrects is the record's own on a second run
        if ($row->shelfmark !== $rec['shelfmark'] && $row->shelfmark !== ($rec['changes']['shelfmark']['to'] ?? null)) {
            return 'shelfmark differs';
        }
        $already = true;
        foreach ($rec['changes'] as $field => $change) {
            if (! in_array($field, self::COLUMNS, true)) {
                return "field {$field} not allowed";
            }
            $current = $field === 'metadata' ? json_decode($row->metadata ?? 'null', true) : $row->$field;
            // the export's metadata holds the catalogue citation, which the copy's citation entry holds now (step 14.413)
            if ($field === 'metadata' && (array_key_exists('catalog_citation', (array) $change['to']) || array_key_exists('catalog_citation', (array) $change['from']))) {
                $current = array_diff_key((array) $current, ['catalog_citation' => 1]) + ['catalog_citation' => $row->catalog_citation];
            }
            // ...and its incipits and explicits, which the copy's rows hold now (step 14.544); the lists the file writes
            // become the rows again (DerivedData::syncCopies, CopyExcerpts::follow)
            if ($field === 'metadata') {
                $current = $this->withExcerpts((array) $current, (int) $row->id, (array) $change['from'] + (array) $change['to']);
            }
            if ($this->same($current, $change['to'])) {
                continue;
            }
            $already = false;
            if (! $this->same($current, $change['from'])) {
                return "{$field} changed on the site since the export";
            }
        }
        if ($already) {
            return 'already';
        }
        $fields = array_fill_keys(array_keys($rec['changes']), true);
        if (array_diff_key($fields, $guard->strip($rec['id'], $fields))) {
            return 'protected by a reviewed correction';
        }

        return 'write';
    }

    /** The metadata with the copy's incipits and explicits as lists, for those the export's metadata names. */
    private function withExcerpts(array $current, int $id, array $named): array
    {
        $copy = null;
        foreach (\App\Support\CopyExcerpts::META as $kind => $key) {
            if (array_key_exists($key, $named)) {
                $copy ??= Manuscript::with('excerpts')->find($id);
                $current[$key] = array_map(fn ($item) => ['label' => $item['label'], 'text' => $item['text']],
                    \App\Suggestions\SuggestionRegistry::quoteList($copy, \App\Support\CopyExcerpts::COLUMNS[$kind]));
            }
        }

        return $current;
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (is_array($a) || is_array($b)) {
            return $a == $b;
        }
        if ($a === null || $b === null) {
            return $a === $b || ((string) $a === '' && (string) $b === '');
        }

        return (string) $a === (string) $b;
    }
}
