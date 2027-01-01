<?php

namespace App\Console\Commands;

use App\Models\Cataloger;
use App\Models\CatalogVolume;
use App\Models\CatalogVolumePart;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Sources\FirstHandCatalogers;
use App\Sources\SourceMerger;
use App\Sources\VolumeEditor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ties the copies that Fankha does not cite to their catalogers, by their own entries in the library catalogues (step
 * 14.967, backlog item 217). First the volumes of the data file get the cataloger their title page names; then every
 * library catalogue's entries take the cataloger of their volume or part (FirstHandCatalogers), and the catalogers are
 * counted again. A volume that has a cataloger keeps its own. Safe to run again.
 *
 * --undo takes the file's catalogers off the volumes they were put on (marked by nothing else, so run it only for a
 * file whose volumes had none) and clears the cataloger of every such entry.
 */
class LinkFirstHandCatalogersCommand extends Command
{
    protected $signature = 'catalogs:link-first-hand-catalogers
        {--data= : A JSON list of volumes and their catalogers: source, volume, cataloger (slug)}
        {--dry-run : Report what would change, without saving}
        {--undo : Take the catalogers of the file off their volumes, and off the entries}';

    protected $description = 'Tie the copies Fankha does not cite to the catalogers of the library catalogues that describe them';

    public function handle(VolumeEditor $editor): int
    {
        $rows = ($path = $this->option('data')) ? (is_file($path) ? json_decode(file_get_contents($path), true)['volumes'] ?? null : null) : [];
        if ($rows === null) {
            $this->error('The data file is not there or has no volumes.');

            return self::FAILURE;
        }
        $found = [];
        foreach ($rows as $row) {
            $volume = DB::table('source_volumes as v')->join('sources as s', 's.id', '=', 'v.source_id')->where('s.code', $row['source'])->where('v.volume_number', $row['volume'])->value('v.id');
            $cataloger = Cataloger::where('slug', $row['cataloger'])->value('id');
            if (! $volume || ! $cataloger) {
                $this->error("Not on the site: {$row['source']}/{$row['volume']}, {$row['cataloger']}");

                return self::FAILURE;
            }
            $found[] = [(int) $volume, (int) $cataloger, "{$row['source']}/{$row['volume']}"];
        }

        DB::beginTransaction();
        $people = FirstHandCatalogers::people(array_column($found, 0));
        foreach ($found as [$volume, $cataloger, $name]) {
            $held = DB::table('catalog_volume_cataloger')->where('catalog_volume_id', $volume);
            if ($this->option('undo')) {
                $editor->run(CatalogVolume::findOrFail($volume), fn () => (clone $held)->where('cataloger_id', $cataloger)->delete());
                $this->line("  {$name}: cataloger #{$cataloger} taken off");
            } elseif ((clone $held)->where('role', 'cataloger')->doesntExist()) {
                $editor->run(CatalogVolume::findOrFail($volume), fn () => DB::table('catalog_volume_cataloger')->insert(
                    ['catalog_volume_id' => $volume, 'cataloger_id' => $cataloger, 'role' => 'cataloger', 'created_at' => now(), 'updated_at' => now()]));
                $this->line("  {$name}: cataloger #{$cataloger}");
            }
        }

        // two queries: as one, MariaDB read the entries once for every volume (78 s)
        $ids = DB::table('source_entries')->whereIn('origin', SourceEntry::FIRST_HAND_ORIGINS)->whereNotNull('source_volume_id')->distinct()->pluck('source_volume_id');
        $volumes = DB::table('source_volumes as v')->join('sources as s', 's.id', '=', 'v.source_id')->where('s.kind', Source::KIND_LIBRARY_CATALOGUE)
            ->whereIn('v.id', $ids)->pluck('v.id')->all();
        $people = array_merge($people, FirstHandCatalogers::people($volumes));
        if ($this->option('undo')) {
            SourceEntry::whereIn('origin', SourceEntry::FIRST_HAND_ORIGINS)->whereNull('legacy_type')
                ->where(fn ($q) => $q->whereNotNull('cataloger_id')->orWhereNotNull('catalog_volume_part_id'))->toBase()->update(['cataloger_id' => null, 'catalog_volume_part_id' => null]);
            CatalogVolumePart::recount(DB::table('catalog_volume_parts')->whereIn('catalog_volume_id', $volumes)->pluck('id')->all());
        } else {
            FirstHandCatalogers::assign($volumes);
        }
        $entries = fn () => SourceEntry::firstHandCatalogued()->toBase();
        Cataloger::recount(array_unique(array_merge($people, $entries()->distinct()->pluck('cataloger_id')->all())));
        $this->table(['cataloger', 'copies'], $entries()->join('catalogers as c', 'c.id', '=', 'source_entries.cataloger_id')->groupBy('c.id', 'c.name')
            ->orderByRaw('count(distinct citable_id) desc')->get([DB::raw("concat(c.name, ' #', c.id) as name"), DB::raw('count(distinct citable_id) as n')])->map(fn ($r) => (array) $r)->all());
        $this->info($entries()->distinct()->count('citable_id') . ' copies with a cataloger by their own entry' . ($this->option('dry-run') ? ' (dry run).' : '.'));
        if ($this->option('dry-run')) {
            DB::rollBack();

            return self::SUCCESS;
        }
        DB::commit();
        SourceMerger::forget(DB::table('source_volumes')->whereIn('id', array_merge($volumes, array_column($found, 0)))->distinct()->pluck('source_id')->all());

        return self::SUCCESS;
    }
}
