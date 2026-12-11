<?php

namespace App\Console\Commands;

use App\Models\MachineTranslation;
use App\Support\MachineTranslations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The texts a language model is to translate (step 14.664, backlog item 138, docs/plans/i18n-machine-translation.md).
 *
 *   mt:export work description ar --file=storage/app/mt/export.jsonl [--limit=200]
 *
 * One line of JSON for one wording: {type, field, locale, hash, ids, title, author, text}. A text is in the file when
 * it is in the site's own language and has no translation of its present wording; the same text of several records is
 * one line with all their ids. A translation a person wrote is never asked for again, though its text has changed:
 * the run counts those. Nothing is written but the file. scripts/dev/mt-translate reads it, and mt:import its answer.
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
        if (! $type || ! in_array($field, $type['fields'], true)) {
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
        $model = $type['model'];
        $table = (new $model)->getTable();

        $counts = ['texts' => 0, 'other_language' => 0, 'translated' => 0, 'edited_stale' => 0, 'to_translate' => 0, 'lines' => 0, 'chars' => 0];
        $lines = [];
        DB::table($table)->whereNotNull($field)->where($field, '!=', '')->select(array_merge(['id', $field], array_keys($type['context'])))
            ->orderBy('id')->chunk(2000, function ($records) use (&$counts, &$lines, $model, $field, $locale, $type, $limit) {
                $ids = $records->pluck('id')->all();
                $languages = $this->argument('type') === 'work' ? MachineTranslations::workLanguages($ids) : [];
                $existing = MachineTranslation::where(['translatable_type' => $model, 'field' => $field, 'locale' => $locale])
                    ->whereIn('translatable_id', $ids)->get(['translatable_id', 'source_hash', 'origin'])->keyBy('translatable_id');
                foreach ($records as $record) {
                    $counts['texts']++;
                    if (($languages[$record->id] ?? config('locales.default')) !== config('locales.default')) {
                        $counts['other_language']++;

                        continue;
                    }
                    $hash = MachineTranslations::hash($record->{$field});
                    $row = $existing[$record->id] ?? null;
                    if ($row && $row->source_hash === $hash) {
                        $counts['translated']++;

                        continue;
                    }
                    if ($row && $row->origin === MachineTranslation::ORIGIN_EDITED) {
                        $counts['edited_stale']++;

                        continue;
                    }
                    $counts['to_translate']++;
                    if (isset($lines[$hash])) {
                        $lines[$hash]['ids'][] = $record->id;

                        continue;
                    }
                    if ($limit !== null && count($lines) >= $limit) {
                        continue;
                    }
                    $line = ['type' => $this->argument('type'), 'field' => $field, 'locale' => $locale, 'hash' => $hash, 'ids' => [$record->id]];
                    foreach ($type['context'] as $column => $name) {
                        $line[$name] = $record->{$column};
                    }
                    $line['text'] = trim(str_replace(["\r\n", "\r"], "\n", $record->{$field}));
                    $counts['chars'] += mb_strlen($line['text']);
                    $lines[$hash] = $line;
                }
            });
        $counts['lines'] = count($lines);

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
