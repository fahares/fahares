<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Sources\Extractors\Extractors;
use App\Sources\TextRefresh;
use Illuminate\Console\Command;

/**
 * Takes again, at the address they now have, the texts marked as taken at an earlier one (step 13.6): the entries a
 * reviewer moved before the review could take the new text, or without taking it. Only sources with an extractor
 * and page texts are read; a text written by hand is never touched. Each change is an «update» in the audit log,
 * so it rolls back like any other.
 *
 * With --changed --source, the texts a source's reader took itself and now reads otherwise at the same place (step
 * 14.864): after a reader is corrected, sources:take-texts leaves the texts it took before. The entries named with
 * --entry are read near their page too: a copy whose shelfmark was corrected holds the text of the one whose number it
 * had (step 14.894).
 */
class RetextSourceEntriesCommand extends Command
{
    protected $signature = 'sources:retext
        {--entry=* : Only these entries}
        {--changed : The texts of --source that its reader now gives otherwise}
        {--source= : The source of --changed, by id or code}
        {--volume=* : With --changed, only the texts of these volumes}
        {--dry-run : Report what would change without saving}';

    protected $description = 'Take the printed text again at the corrected address of the entries whose text came from an earlier one';

    public function handle(): int
    {
        if ($this->option('changed')) {
            return $this->changed();
        }
        $entries = SourceEntry::with(['source', 'sourceVolume', 'citable'])->where('text_status', '!=', SourceEntry::TEXT_EDITED)
            ->whereNotNull('text_page')
            ->where(fn ($q) => $q->where('text_status', SourceEntry::TEXT_STALE)->orWhereColumn('text_page', '!=', 'page_start'))
            ->when($this->option('entry'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->orderBy('id')->get();
        $stats = ['marked' => $entries->count(), 'unreadable source' => 0, 'not found' => 0, 'taken' => 0];

        foreach ($entries as $entry) {
            if (! Extractors::canRead($entry)) {
                $stats['unreadable source']++;

                continue;
            }
            $found = TextRefresh::find($entry);
            if (! $found) {
                $stats['not found']++;
                $this->warn("#{$entry->id} {$entry->cardLabel($entry->citable)}: not found at its address");

                continue;
            }
            $stats['taken']++;
            $this->line("#{$entry->id} {$entry->cardLabel($entry->citable)}: entry {$found['entry_number']}, p. {$found['page_start']}");
            if ($this->option('dry-run')) {
                continue;
            }
            $old = TextRefresh::apply($entry);
            AuditLog::create([
                'user_id' => null,
                'auditable_type' => SourceEntry::class,
                'auditable_id' => $entry->id,
                'action' => 'update',
                'old_values' => array_diff_key($old, ['id' => 0]),
                'new_values' => $entry->fresh()->only(TextRefresh::COLUMNS) + ['command' => 'sources:retext'],
            ]);
        }

        $this->table(['', 'count'], collect($stats)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->option('dry-run') && $this->warn('Dry run: nothing is saved.');

        return self::SUCCESS;
    }

    private function changed(): int
    {
        $source = Source::where('id', $this->option('source'))->orWhere('code', $this->option('source'))->first();
        if (! $source) {
            $this->error('--changed needs --source, by id or code');

            return self::FAILURE;
        }
        $stats = ['texts' => 0, 'not found' => 0, 'the same' => 0, 'changed' => 0];
        $ids = SourceEntry::where('source_id', $source->id)->where('citable_type', Manuscript::class)
            ->where('text_status', SourceEntry::TEXT_AUTO)->whereColumn('text_page', 'page_start')
            ->when($this->option('entry'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->when($this->option('volume'), fn ($q, $volumes) => $q->whereIn('volume_number', $volumes))
            ->orderBy('volume_number')->orderBy('id')->pluck('id');
        foreach ($ids->chunk(1000) as $batch) {
            foreach (SourceEntry::with(['sourceVolume', 'citable.work'])->whereIn('id', $batch->all())->orderBy('volume_number')->orderBy('id')->get() as $entry) {
                $entry->setRelation('source', $source);
                if (! Extractors::canRead($entry)) {
                    continue;
                }
                $stats['texts']++;
                // only at its own page: a text is never exchanged for one a few pages on
                $found = Extractors::extract($entry, (int) $entry->page_start);
                // an entry named by --entry, whose copy's shelfmark was corrected, may stand a page on
                $found ??= $this->option('entry') ? TextRefresh::find($entry) : null;
                if (! $found) {
                    $stats['not found']++;
                    $this->warn("#{$entry->id} v{$entry->volume_number} p{$entry->page_start} {$entry->citable?->shelfmark}: not found at its page");

                    continue;
                }
                if ($found['entry_text'] === $entry->entry_text && (string) $found['copy_text'] === (string) $entry->copy_text) {
                    $stats['the same']++;

                    continue;
                }
                $stats['changed']++;
                $this->line("#{$entry->id} v{$entry->volume_number} p{$entry->page_start} {$entry->citable?->shelfmark}: " . mb_substr(strtr((string) $found['entry_text'], "\n", ' '), 0, 90));
                if ($this->option('dry-run')) {
                    continue;
                }
                $old = TextRefresh::apply($entry, null, null, $found);
                AuditLog::create([
                    'user_id' => null,
                    'auditable_type' => SourceEntry::class,
                    'auditable_id' => $entry->id,
                    'action' => 'update',
                    'old_values' => array_diff_key($old, ['id' => 0]),
                    'new_values' => $entry->fresh()->only(TextRefresh::COLUMNS) + ['command' => 'sources:retext'],
                ]);
            }
        }
        Extractors::forget();
        $this->table(['', 'count'], collect($stats)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->option('dry-run') && $this->warn('Dry run: nothing is saved.');

        return self::SUCCESS;
    }
}
