<?php

namespace App\Console\Commands;

use App\Support\MachineTranslationQueue;
use App\Support\MachineTranslations;
use Illuminate\Console\Command;

/**
 * The texts a language model is to translate (step 14.664, backlog item 138, docs/plans/i18n-machine-translation.md).
 *
 *   mt:export work description ar --file=storage/app/mt/export.jsonl [--limit=200]
 *   mt:export manuscript_note text ar --file=…      the typed notes of the copies, {…, kind, text} (step 14.757)
 *
 * One line of JSON for one wording: {type, field, locale, hash, ids, title, author, text}. A text is in the file when
 * it is in the site's own language and has no translation of its present wording; the same text of several records is
 * one line with all their ids. A translation a person wrote is never asked for again, though its text has changed:
 * the run counts those. The selection is App\Support\MachineTranslationQueue, which mt:translate shares. Nothing is written but the file. scripts/dev/mt-translate reads it, and mt:import its answer.
 */
class MachineTranslationExportCommand extends Command
{
    protected $signature = 'mt:export {type=work} {field=description} {locale=ar} {--file= : the JSONL file to write} {--limit= : at most this many wordings}';

    protected $description = 'Write the texts that have no translation of their present wording to a file for a language model';

    public function handle(): int
    {
        $type = MachineTranslations::TYPES[$this->argument('type')] ?? null;
        $field = $this->argument('field');
        $locale = $this->argument('locale');
        $notes = $this->argument('type') === MachineTranslations::NOTE_TYPE && $field === MachineTranslations::NOTE_FIELD;
        if (! $notes && (! $type || ! in_array($field, $type['fields'], true))) {
            return $this->refuse('unknown type or field');
        }
        if ($locale === config('locales.default') || ! config("locales.supported.{$locale}")) {
            return $this->refuse('not a language to translate into');
        }
        $file = $this->option('file') ?: null;
        if (! $file) {
            return $this->refuse('--file');
        }
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $found = $notes ? MachineTranslationQueue::pendingNotes($locale, $limit) : MachineTranslationQueue::pending($this->argument('type'), $field, $locale, $limit);
        $counts = $found['counts'];
        $lines = $found['lines'];

        $path = str_starts_with($file, '/') ? $file : base_path($file);
        @mkdir(dirname($path), 0775, true);
        $handle = fopen($path, 'w');
        foreach ($lines as $line) {
            fwrite($handle, json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        }
        fclose($handle);

        $this->table(array_keys($counts), [$counts]);
        $this->line("written: {$file}");

        return self::SUCCESS;
    }

    private function refuse(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}
