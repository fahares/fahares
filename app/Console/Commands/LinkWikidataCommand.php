<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Person;
use App\Suggestions\ProtectedColumns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives people the Wikidata item a data file names (step 14.830, backlog item 212): a person's slug and an item on each
 * line, judged by hand before. It only adds: a person who has another item, an item another person has, and a person
 * whose authority ids a reviewer corrected are listed and left alone. Safe to run again.
 */
class LinkWikidataCommand extends Command
{
    protected $signature = 'people:link-wikidata
        {file=database/data/early_authors_wikidata.tsv : Slug, Wikidata item, and names for the reader, tab-separated}
        {--dry-run : Report what would be written, without saving}';

    protected $description = 'Give people the Wikidata items of a data file';

    public const STEP = '14.830';

    public function handle(): int
    {
        $path = $this->argument('file');
        $path = is_file($path) ? $path : base_path($path);
        if (! is_file($path)) {
            $this->error("Data file not found: {$path}");

            return self::FAILURE;
        }
        $items = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
            if (trim($line) === '' || str_starts_with($line, '#')) {
                continue;
            }
            [$slug, $item] = explode("\t", $line) + [1 => ''];
            if (! preg_match('/^Q\d+$/', $item)) {
                $this->error("Not a Wikidata item: {$line}");

                return self::FAILURE;
            }
            $items[$slug] = $item;
        }

        $people = Person::whereIn('slug', array_keys($items))->get()->keyBy('slug');
        $holders = Person::whereNotNull('authority_ids')->get(['id', 'authority_ids'])
            ->filter(fn ($p) => ! empty($p->authority_ids['wikidata']))->mapWithKeys(fn ($p) => [$p->authority_ids['wikidata'] => $p->id]);
        $protected = ProtectedColumns::for(Person::class, $people->pluck('id')->all());
        $added = $unchanged = $left = 0;
        foreach ($items as $slug => $item) {
            $person = $people->get($slug);
            $has = $person?->authority_ids['wikidata'] ?? null;
            if ($has === $item) {
                $unchanged++;

                continue;
            }
            $why = match (true) {
                ! $person => 'not on the site',
                (bool) $has => "has {$has}",
                isset($holders[$item]) => "item of #{$holders[$item]}",
                ! $protected->strip($person->id, ['authority_ids' => true]) => 'corrected by a reviewer',
                default => null,
            };
            if ($why) {
                $left++;
                $this->warn("left: {$slug} {$item}: {$why}");

                continue;
            }
            $added++;
            $holders[$item] = $person->id;
            if ($this->option('dry-run')) {
                continue;
            }
            DB::transaction(function () use ($person, $item) {
                $old = $person->authority_ids;
                $person->authority_ids = ['wikidata' => $item] + (array) ($old ?? []);
                // only the ids change: no hook of the names or dates, nothing for the search index
                $person->saveQuietly();
                AuditLog::create(['user_id' => null, 'auditable_type' => Person::class, 'auditable_id' => $person->id, 'action' => 'update',
                    'old_values' => ['authority_ids' => $old], 'new_values' => ['authority_ids' => $person->authority_ids, 'corpus_fix' => self::STEP]]);
            });
        }
        $this->info(sprintf('%d people given their Wikidata item, %d unchanged, %d left%s.', $added, $unchanged, $left,
            $this->option('dry-run') ? ' (dry run)' : ''));

        return self::SUCCESS;
    }
}
