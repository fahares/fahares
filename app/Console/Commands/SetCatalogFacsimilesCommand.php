<?php

namespace App\Console\Commands;

use App\Models\Cataloger;
use App\Models\CatalogVolume;
use App\Models\Library;
use App\Models\Source;
use App\Models\SourceVolume;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Gives library catalogue volumes their page images (step 14.122): database/data/catalog_facsimiles.json names, for
 * each scanned volume, the folder of its images (facsimile_code and volume number, under
 * storage/app/public/catalogs) and its printed page range. Unlike catalogs:sync-editions, the scan is of the printing
 * Fankha cites, so the code goes on the cited volume itself and every reference to it opens its page at once.
 *
 * A volume is found by library slug, volume number and, when the library has several rows of that number (parts of a
 * volume, «جلد ۲/۲۴»), its exact title, never by local id. A volume the site has no row for yet (printed after Fankha,
 * or a part Fankha never cites) is created from «create» and joins the library's catalogue through the volume sync.
 * A volume of no single library («library_slug» null) is found by its exact title among the volumes with no library.
 * A volume created here may name its cataloguers («catalogers»: slug, role, and the name of one the site has no record
 * of yet, who is then made; step 14.806); a volume that has cataloguers already keeps them as they are.
 * A volume whose catalogue was not a source yet makes that source, and «source» says what else it is: a code of its
 * own, which does not hang on the library's id as the made one does (so its cover can be in the same release), its
 * language, short name and the like (step 14.806).
 * A volume of no single library may be created too, when «source» names its code (step 14.905): it joins the source of
 * that code when the site has one (the Mosul Awqaf catalogue, of which Fankha cites seven volumes out of nine).
 * «source» may also name the compiler of a book whose makers did not catalogue the copies themselves, and a rank below
 * that of the libraries' own catalogues (step 14.992: the union of the registers of the libraries of Najaf), and the
 * kind of a book that is no library's catalogue (step 14.996: a bibliography of the manuscripts on one subject).
 * Safe to run again: unchanged rows are reported and left alone.
 */
class SetCatalogFacsimilesCommand extends Command
{
    protected $signature = 'catalogs:set-facsimiles
        {--dry-run : Report the changes without saving them}
        {--data= : Path to the data file (default database/data/catalog_facsimiles.json)}';

    protected $description = 'Set the page images (facsimile code and page range) of scanned library catalogue volumes';

    private const COLUMNS = ['facsimile_code', 'page_first', 'page_last', 'pages_count', 'edition_label', 'publication_year', 'publisher'];

    private const SOURCE_COLUMNS = ['code', 'short_name', 'language', 'publisher', 'publication_place', 'edition_label', 'description', 'compiler', 'rank', 'kind'];

    public function handle(): int
    {
        $path = $this->option('data') ?: database_path('data/catalog_facsimiles.json');
        if (! File::exists($path)) {
            $this->error("Data file not found: {$path}");

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $specs = json_decode(File::get($path), true)['volumes'] ?? [];

        // a volume with page texts and no page images has no folder (step 14.909)
        $folders = collect($specs)->filter(fn ($s) => filled($s['facsimile_code'] ?? null))->map(fn ($s) => $s['facsimile_code'] . '/' . $s['volume_number']);
        if ($folders->duplicates()->isNotEmpty()) {
            $this->error('Two volumes share an image folder: ' . $folders->duplicates()->implode(', '));

            return self::FAILURE;
        }

        $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0];
        foreach ($specs as $spec) {
            $library = ($spec['library_slug'] ?? null) === null ? null : Library::where('slug', $spec['library_slug'])->first();
            if (! $library && ! $this->libraryless($spec)) {
                $this->error(($spec['library_slug'] ?? null) === null
                    ? "A volume with no library needs its exact title, or «create» with a source code: v{$spec['volume_number']}"
                    : "Library not found: {$spec['library_slug']}");

                return self::FAILURE;
            }
            $volume = $this->find($library, $spec);
            if ($volume === false) {
                return self::FAILURE;
            }

            $values = collect($spec)->only(self::COLUMNS)->all();
            if (! $volume) {
                $volume = new CatalogVolume(['library_id' => $library?->id, 'volume_number' => $spec['volume_number']] + $spec['create']);
            }
            $volume->fill($values);
            $volume->metadata = array_merge((array) $volume->metadata, $spec['metadata'] ?? []);

            $state = ! $volume->exists ? 'create' : ($volume->isDirty() ? 'update' : 'unchanged');
            $counts[$state]++;
            $this->line("{$state}: " . ($spec['facsimile_code'] ?? 'no images') . "/v{$spec['volume_number']} → " . ($volume->exists ? "#{$volume->id} " : '') . $volume->title);
            if (! $dry && $state !== 'unchanged') {
                $volume->save();
            }
            $this->catalogers($volume, $spec['catalogers'] ?? [], $dry);
            if ($state === 'create' && isset($spec['source']) && ! $dry) {
                $this->source($volume, $spec['source']);
            }
        }
        $this->info(sprintf('%d created, %d updated, %d unchanged%s.', $counts['create'], $counts['update'], $counts['unchanged'],
            $dry ? ' (dry run)' : ''));

        return self::SUCCESS;
    }

    /**
     * The cataloguers of a volume that has none yet (step 14.806); those of any other volume are left alone.
     *
     * @param  array<int, array{slug: string, name?: string, name_ar?: string, role?: string}>  $specs
     */
    private function catalogers(CatalogVolume $volume, array $specs, bool $dry): void
    {
        if (! $specs || ($volume->exists && $volume->catalogers()->exists())) {
            return;
        }
        $ids = [];
        foreach ($specs as $spec) {
            $cataloger = Cataloger::where('slug', $spec['slug'])->first();
            if (! $cataloger && ! isset($spec['name'])) {
                $this->warn("  no cataloguer {$spec['slug']}");

                continue;
            }
            $this->line('  ' . ($cataloger ? 'cataloguer: ' : 'new cataloguer: ') . ($cataloger->name ?? $spec['name']));
            if ($dry) {
                continue;
            }
            $cataloger ??= Cataloger::create(['slug' => $spec['slug'], 'name' => $spec['name']]
                + (isset($spec['name_ar']) ? ['name_ar' => $spec['name_ar'], 'name_ar_source' => 'manual'] : []));
            $volume->catalogers()->syncWithoutDetaching([$cataloger->id => ['role' => $spec['role'] ?? 'cataloger']]);
            $ids[] = $cataloger->id;
        }
        $ids && Cataloger::recount($ids);
    }

    /** What the data says of the source a created volume made; a source that had volumes before is left alone. */
    private function source(CatalogVolume $volume, array $spec): void
    {
        $row = SourceVolume::findOrFail($volume->id);
        $source = $row->source;
        $known = Source::where('code', $spec['code'])->first();
        if ($known && $known->id !== $source->id) {
            // the volume's title or library gave it a source of its own beside the one it belongs to
            if ($source->volumes()->count() === 1 && str_starts_with($source->code, 'catalogue-') && ! $source->entries()->exists()) {
                $row->update(['source_id' => $known->id]);
                $source->delete();
                $known->update(['volumes_count' => $known->volumes()->count()]);
                $this->line("  joins source: {$known->code}");
            }

            return;
        }
        if ($source->volumes()->count() === 1 && $source->code !== $spec['code']) {
            $source->update(collect($spec)->only(self::SOURCE_COLUMNS)->all());
            $this->line("  source: {$source->code}");
        }
    }

    /**
     * A spec for a volume that belongs to no single library (step 14.178: the University of Tehran's «نشریه» daftars,
     * whose copies are in many libraries, have library_id null): «library_slug» null, found by its exact title among
     * the volumes with no library. Such a volume is created only for a source named by its code (step 14.905).
     */
    private function libraryless(array $spec): bool
    {
        return array_key_exists('library_slug', $spec) && $spec['library_slug'] === null
            && (isset($spec['create']) ? filled($spec['create']['title'] ?? null) && filled($spec['source']['code'] ?? null) : filled($spec['title'] ?? null));
    }

    /** The volume of the spec: null when it must be created, false (after an error) when the spec is ambiguous. */
    private function find(?Library $library, array $spec): CatalogVolume|null|false
    {
        $inLibrary = fn ($q) => $library ? $q->where('library_id', $library->id) : $q->whereNull('library_id');
        $title = $spec['title'] ?? $spec['create']['title'] ?? null;
        // a volume made by an earlier run is known by its image folder, or by its exact title when it was made
        // without images (step 14.909; for a library's volume, which may be one that is not printed, step 14.971); the
        // images of a volume of no library may come with a later run
        $made = filled($spec['facsimile_code'] ?? null) ? CatalogVolume::where($inLibrary)->where('facsimile_code', $spec['facsimile_code'])
            ->where('volume_number', $spec['volume_number'])->first() : null;
        if (! $made && isset($spec['create']) && (! $library || blank($spec['facsimile_code'] ?? null))) {
            $made = CatalogVolume::where($inLibrary)->whereNull('facsimile_code')->whereNull('edition_of_id')
                ->where('volume_number', $spec['volume_number'])->where('title', $title)->first();
        }
        if ($made) {
            return $made;
        }
        $rows = CatalogVolume::where($inLibrary)->whereNull('edition_of_id')
            ->where('volume_number', $spec['volume_number'])
            ->when($title !== null, fn ($q) => $q->where('title', $title))->get();
        if ($rows->count() === 1 && ! isset($spec['create'])) {
            return $rows[0];
        }
        if ($rows->isEmpty() && isset($spec['create'])) {
            return null;
        }
        $this->error(sprintf('%s v%s: expected %s, found %d rows (%s)', $spec['library_slug'] ?? 'no library', $spec['volume_number'],
            isset($spec['create']) ? 'no row to create' : 'one row', $rows->count(), $rows->pluck('title')->implode(' | ')));

        return false;
    }
}
