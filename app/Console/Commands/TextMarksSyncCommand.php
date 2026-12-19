<?php

namespace App\Console\Commands;

use App\Models\FieldSuggestion;
use App\Models\SourceEntry;
use App\Suggestions\TextMarks;
use Illuminate\Console\Command;

/**
 * Fahares' marks on the sources' text for the corrections adopted before step 14.762 (backlog item 205 part D): each
 * adopted suggestion of TextMarks::FIELDS synced as an approval now syncs it. Without --write it lists, for each
 * entry of each record, what it would mark (corrected, added, or nothing). It writes only `text_marks`.
 *
 *   text-marks:sync [--write] [--suggestion=ID]
 */
class TextMarksSyncCommand extends Command
{
    protected $signature = 'text-marks:sync {--write} {--suggestion=}';

    protected $description = 'Mark the sources\' text with the adopted corrections of dates, scribes and authors (step 14.762)';

    public function handle(): int
    {
        $fields = array_merge(...array_values(TextMarks::FIELDS));
        $suggestions = FieldSuggestion::where('status', 'approved')->where('standing', 'adopted')->where('kind', 'field')
            ->whereIn('field_name', $fields)
            ->when($this->option('suggestion'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')->get()->filter(fn ($s) => TextMarks::marks($s));
        $counts = ['corrected' => 0, 'added' => 0, 'none' => 0, 'no text' => 0];
        foreach ($suggestions as $s) {
            if ($this->option('write')) {
                $this->line("suggestion {$s->id} ({$s->field_name}): " . TextMarks::sync($s) . ' marks');

                continue;
            }
            $old = trim((string) $s->current_value);
            $new = trim((string) ($s->applied_value ?? $s->suggested_value));
            foreach (SourceEntry::where('citable_type', $s->suggestable_type)->where('citable_id', $s->suggestable_id)
                ->where('status', '!=', SourceEntry::STATUS_REJECTED)->orderBy('id')->get() as $entry) {
                $text = TextMarks::textOf($entry);
                $mark = trim($text) === '' ? null : TextMarks::decide($s->field_name, $old, $new, $text);
                $kind = trim($text) === '' ? 'no text' : ($mark['kind'] ?? 'none');
                $counts[$kind]++;
                $this->line("suggestion {$s->id} {$s->field_name} «{$old}» → «{$new}» · entry {$entry->id} (source {$entry->source_id}): {$kind}"
                    . ($mark ? ' «' . mb_substr($mark['quote'], 0, 60) . '»' : ''));
            }
        }
        $this->info(sprintf('suggestions: %d%s', $suggestions->count(),
            $this->option('write') ? '' : sprintf('; entries: %d corrected, %d added, %d nothing, %d without text (dry run: --write to make them)', $counts['corrected'], $counts['added'], $counts['none'], $counts['no text'])));

        return self::SUCCESS;
    }
}
