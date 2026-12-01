<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Cataloger;
use App\Support\ExternalLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A cataloger's encyclopedia links, kept since the import in metadata.external_links ({wikinoor|wikishia|wikipedia: url})
 * and shown nowhere, into the `links` column of step 14.482 (backlog item 180), as «پیوند دیگر» labelled with the
 * encyclopedia's name. The key leaves the metadata, an empty list included. Each cataloger changed gets an «update» entry
 * of the audit log with the old and new metadata and links, so the audit log takes it back.
 */
class MoveCatalogerExternalLinksCommand extends Command
{
    protected $signature = 'catalogers:move-external-links {--apply : write; without it, only report}';

    protected $description = 'Move catalogers\' metadata.external_links into their links column (step 14.482)';

    /** The keys met in the data, and their labels; any other key keeps its own name as the label */
    public const LABELS = ['wikinoor' => 'ویکی‌نور', 'wikishia' => 'ویکی‌شیعه', 'wikipedia' => 'ویکی‌پدیا'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $catalogers = Cataloger::query()->whereNotNull('metadata')->orderBy('id')->get()
            ->filter(fn (Cataloger $c) => is_array($c->metadata) && array_key_exists('external_links', $c->metadata));

        $moved = 0;
        $emptied = 0;
        $urls = 0;
        DB::transaction(function () use ($catalogers, $apply, &$moved, &$emptied, &$urls) {
            foreach ($catalogers as $cataloger) {
                $new = [];
                foreach ((array) $cataloger->metadata['external_links'] as $key => $url) {
                    if (! is_string($url) || ! preg_match('~^https?://~i', $url)) {
                        $this->warn("#{$cataloger->id}: skipped {$key} => " . json_encode($url, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        continue;
                    }
                    $new[] = ['kind' => 'other', 'label' => self::LABELS[$key] ?? (is_string($key) ? $key : null), 'url' => $url];
                }
                $metadata = $cataloger->metadata;
                unset($metadata['external_links']);
                $links = ExternalLinks::normalize(array_merge((array) ($cataloger->links ?? []), $new));
                $new ? $moved++ : $emptied++;
                $urls += count($new);
                $this->line(sprintf('#%d %s: %d link(s)%s', $cataloger->id, $cataloger->name, count($new), $new ? ' — ' . implode(', ', array_column($new, 'label')) : ''));
                if (! $apply) {
                    continue;
                }

                $old = ['metadata' => $cataloger->metadata, 'links' => $cataloger->links];
                $cataloger->forceFill(['metadata' => $metadata ?: null, 'links' => $links])->save();
                AuditLog::create([
                    'user_id' => null,
                    'auditable_type' => Cataloger::class,
                    'auditable_id' => $cataloger->id,
                    'action' => 'update',
                    'old_values' => $old,
                    'new_values' => ['metadata' => $cataloger->metadata, 'links' => $cataloger->links, 'step' => '14.482'],
                    'ip_address' => null,
                ]);
            }
        });

        $this->info(sprintf('%s: %d cataloger(s) with links (%d URLs), %d with an empty list; %d in all.',
            $apply ? 'moved' : 'would move', $moved, $urls, $emptied, $moved + $emptied));

        return self::SUCCESS;
    }
}
