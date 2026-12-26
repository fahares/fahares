<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Work;
use App\Suggestions\ProtectedColumns;
use App\Support\ExternalLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Adds to works the online editions and translations a data file names (step 14.834, backlog item 212). The first file
 * is made from the Early Islamic Works dataset by ../fahares-sources/islamicworks/tools/site_editions.py. A work is
 * found by its slug, or, when the file has none (its slug carries an id that differs between copies of the site), by
 * its title and author, and only when one work has both.
 *
 * It only adds an address the work does not have; a work whose links a reviewer decided is left alone. Safe to run again.
 */
class AddWorkLinksCommand extends Command
{
    protected $signature = 'works:add-links
        {file=database/data/early_work_editions.json : The works and their links}
        {--dry-run : Report what would be written, without saving}';

    protected $description = 'Add online editions and translations to works from a data file';

    public function handle(): int
    {
        $path = $this->argument('file');
        $path = is_file($path) ? $path : base_path($path);
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data['works'] ?? null)) {
            $this->error("Data file not found or not JSON: {$path}");

            return self::FAILURE;
        }
        $added = $works = $unchanged = $left = 0;
        foreach ($data['works'] as $row) {
            $found = Work::query()->when($row['slug'], fn ($q, $slug) => $q->where('slug', $slug),
                fn ($q) => $q->where('primary_title', $row['title'])->where('author_name', $row['author']))->limit(2)->get();
            $work = $found->count() === 1 ? $found->first() : null;
            $links = array_values((array) ($work?->links ?? []));
            $new = array_values(array_filter($row['links'], fn ($l) => ! in_array($l['url'], array_column($links, 'url'), true)));
            $why = match (true) {
                ! $work => $found->isEmpty() ? 'not on the site' : 'more than one such work',
                $new === [] => null,
                count($links) + count($new) > ExternalLinks::MAX => 'too many links',
                ! ProtectedColumns::for(Work::class, [$work->id])->strip($work->id, ['links' => true]) => 'decided by a reviewer',
                default => null,
            };
            if ($why) {
                $left++;
                $this->warn("left: {$row['title']} ({$row['author']}): {$why}");

                continue;
            }
            if ($new === []) {
                $unchanged++;

                continue;
            }
            $works++;
            $added += count($new);
            if ($this->option('dry-run')) {
                continue;
            }
            DB::transaction(function () use ($work, $links, $new, $data) {
                $old = $work->links;
                $work->links = ExternalLinks::normalize([...$links, ...$new]);
                // nothing derived or searched reads the links
                $work->saveQuietly();
                AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'update',
                    'old_values' => ['links' => $old], 'new_values' => ['links' => $work->links, 'corpus_fix' => 'step ' . $data['step'] . ' add-work-links']]);
            });
        }
        $this->info(sprintf('%d links added to %d works, %d works unchanged, %d left%s.', $added, $works, $unchanged, $left,
            $this->option('dry-run') ? ' (dry run)' : ''));

        return self::SUCCESS;
    }
}
