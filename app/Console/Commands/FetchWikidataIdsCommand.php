<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The Wikidata items and Library of Congress ids of the VIAF ids the Fihrist copies give (step 14.522, backlog item
 * 184), from the Wikidata query service (P214 VIAF, P244 LC), into a data file that fahares:link-viaf reads. viaf.org
 * itself refuses automated requests (403).
 *
 * The file also says which ids are VIAF ids at all: Fihrist's key of a person is usually «person_<VIAF id>», but not
 * always (Ibn al-Zubayr's «person_85091963» is his LC number n85091963), so an id read only from a key is used when
 * Wikidata knows it as a VIAF id. A VIAF id two Wikidata items hold, or an item with two LC ids, is listed under
 * «ambiguous» and its other ids are not used.
 *
 * With each LC id comes its authorized heading from id.loc.gov («Ghazzālī, 1058-1111»: the label with no language tag),
 * as «lc_label», for the English site (backlog item 184); --skip-lc-labels leaves them out.
 *
 * Run it on any copy of the data that holds the Fihrist copies (the local production copy), then commit the file.
 */
class FetchWikidataIdsCommand extends Command
{
    protected $signature = 'fahares:fetch-wikidata-ids
        {--out=database/data/viaf_wikidata.json : The file to write}
        {--skip-lc-labels : Do not fetch the LC headings from id.loc.gov}';

    protected $description = 'Fetch the Wikidata and LC ids of the Fihrist VIAF ids into a data file (step 14.522)';

    public const ENDPOINT = 'https://query.wikidata.org/sparql';

    public const LC = 'https://id.loc.gov/authorities/names/';

    public function handle(): int
    {
        $ids = [];
        DB::table('manuscripts')->whereRaw("JSON_EXISTS(metadata, '$.fihrist')")
            ->get([DB::raw("JSON_VALUE(metadata, '$.fihrist.author_viaf') as viaf_url"), DB::raw("JSON_VALUE(metadata, '$.fihrist.author_key') as author_key")])
            ->each(function ($row) use (&$ids) {
                foreach (LinkViafCommand::viafIds($row->viaf_url, $row->author_key) as $id) {
                    $ids[$id] = true;
                }
            });
        $ids = array_keys($ids);
        sort($ids);
        $this->line(count($ids) . ' VIAF ids to look up');

        $items = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $values = implode(' ', array_map(fn ($id) => '"' . $id . '"', $chunk));
            $response = Http::asForm()->accept('application/sparql-results+json')->withUserAgent('fahares-authority-ids/1.0')
                ->timeout(120)->post(self::ENDPOINT, ['query' => "SELECT ?item ?viaf ?lc WHERE { VALUES ?viaf { {$values} } ?item wdt:P214 ?viaf . OPTIONAL { ?item wdt:P244 ?lc } }"]);
            if (! $response->successful()) {
                $this->error('Wikidata answered ' . $response->status());

                return self::FAILURE;
            }
            foreach ($response->json('results.bindings', []) as $b) {
                $viaf = (string) $b['viaf']['value'];
                $item = basename((string) $b['item']['value']);
                $items[$viaf][$item] ??= [];
                if (isset($b['lc']['value'])) {
                    $items[$viaf][$item][$b['lc']['value']] = true;
                }
            }
        }

        $found = [];
        $ambiguous = [];
        ksort($items, SORT_STRING);
        foreach ($items as $viaf => $byItem) {
            if (count($byItem) > 1) {
                $ambiguous[$viaf] = 'Wikidata items ' . implode(', ', array_keys($byItem));
                $found[$viaf] = [];

                continue;
            }
            $item = (string) array_key_first($byItem);
            $lcs = array_keys($byItem[$item]);
            if (count($lcs) > 1) {
                $ambiguous[$viaf] = "{$item}: LC ids " . implode(', ', $lcs);
            }
            $found[$viaf] = array_filter(['wikidata' => $item, 'lc' => count($lcs) === 1 ? $lcs[0] : null]);
        }

        if (! $this->option('skip-lc-labels')) {
            $labels = 0;
            foreach ($found as $viaf => $f) {
                if (isset($f['lc']) && ($label = $this->lcLabel($f['lc'])) !== null) {
                    $found[$viaf]['lc_label'] = $label;
                    $labels++;
                }
            }
            $this->line("{$labels} LC headings from id.loc.gov");
        }

        $file = (string) $this->option('out');
        file_put_contents($file, json_encode([
            'step' => '14.522',
            'fetched' => now()->toDateString(),
            'source' => self::ENDPOINT . ' (P214 VIAF, P244 LC)',
            'note' => 'VIAF id => its Wikidata item and LC id. An id missing here is not known to Wikidata as a VIAF id.',
            'looked_up' => count($ids),
            'ids' => (object) $found,
            'ambiguous' => (object) $ambiguous,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        $this->line(sprintf('%d known to Wikidata (%d with an LC id), %d ambiguous; written to %s', count($found),
            count(array_filter($found, fn ($f) => isset($f['lc']))), count($ambiguous), $file));

        return self::SUCCESS;
    }

    /** The authorized heading of an LC name id: the authoritativeLabel with no language tag; null when none. */
    private function lcLabel(string $lc): ?string
    {
        if (! preg_match('/^n[a-z]?\d+$/', $lc)) {
            return null;
        }
        $response = Http::withUserAgent('fahares-authority-ids/1.0')->timeout(60)->retry(2, 1000, throw: false)->get(self::LC . $lc . '.json');
        if (! $response->successful()) {
            $this->warn("LC {$lc}: HTTP " . $response->status());

            return null;
        }
        foreach ((array) $response->json() as $node) {
            if (($node['@id'] ?? null) !== 'http://id.loc.gov/authorities/names/' . $lc) {
                continue;
            }
            foreach ((array) ($node['http://www.loc.gov/mads/rdf/v1#authoritativeLabel'] ?? []) as $label) {
                if (! isset($label['@language']) && trim((string) ($label['@value'] ?? '')) !== '') {
                    return trim((string) $label['@value']);
                }
            }
        }

        return null;
    }
}
