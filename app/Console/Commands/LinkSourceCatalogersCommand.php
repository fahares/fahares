<?php

namespace App\Console\Commands;

use App\Models\Cataloger;
use App\Models\Source;
use Illuminate\Console\Command;

/**
 * Ties the bibliographies and books of lives to the catalogers who wrote them (step 14.478, backlog item 41), so a
 * cataloger's page lists them beside their library catalogues and the source's page links its maker. A library's
 * catalogue is not here: it reaches its catalogers through its volumes. A source is named by its code and a cataloger
 * by their slug, the same on every copy of the database; a pair whose source or cataloger is missing is reported and
 * left. Running it again adds only what is missing.
 */
class LinkSourceCatalogersCommand extends Command
{
    /** source code => the slugs of the catalogers who wrote it */
    public const LINKS = [
        'dharia' => ['علامه-آقابزرگ-طهرانی'],
        'tabaqat' => ['علامه-آقابزرگ-طهرانی'],
        'mosaffa' => ['علامه-آقابزرگ-طهرانی'],
        'monzavi' => ['احمد-منزوی'],
        'monzavi-nuskhe' => ['احمد-منزوی'],
        'hadith-mss' => ['علی-صدرائی-خوئی'],
        'zaydiyya' => ['سید-احمد-حسینی-اشکوری'],
        'tazkira' => ['احمد-گلچین-معانی'],
    ];

    protected $signature = 'sources:link-catalogers {--dry-run : Report without saving}';

    protected $description = 'Tie bibliographies and books of lives to the catalogers who wrote them';

    public function handle(): int
    {
        $added = $missing = 0;
        foreach (self::LINKS as $code => $slugs) {
            $source = Source::where('code', $code)->first();
            foreach ($slugs as $slug) {
                $cataloger = Cataloger::where('slug', $slug)->first();
                if (! $source || ! $cataloger) {
                    $this->warn("missing: {$code} → {$slug}" . (! $source ? ' (no source)' : ' (no cataloger)'));
                    $missing++;

                    continue;
                }
                if ($source->catalogers()->whereKey($cataloger->id)->exists()) {
                    continue;
                }
                $this->line("{$code} → {$cataloger->name}");
                if (! $this->option('dry-run')) {
                    $source->catalogers()->attach($cataloger->id, ['role' => 'author']);
                }
                $added++;
            }
        }
        $this->info(($this->option('dry-run') ? 'would add ' : 'added ') . "{$added}; missing {$missing}");

        return self::SUCCESS;
    }
}
