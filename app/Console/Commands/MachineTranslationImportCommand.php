<?php

namespace App\Console\Commands;

use App\Models\MachineTextTranslation;
use App\Models\MachineTranslation;
use App\Support\MachineTranslations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A language model's translations, read into the site (step 14.664, backlog item 138).
 *
 *   mt:import storage/app/mt/translated.jsonl [--write]
 *
 * One line of JSON for one wording, as scripts/dev/mt-translate writes it: {type, field, locale, hash, ids, value,
 * model, prompt}. Without --write nothing is written: the run says what it would do. A translation is written only
 * for a record whose text still has the wording that was translated (`hash`); a translation a person wrote or read is
 * never replaced; a second run of the same file changes nothing. The records' own texts are only read.
 *
 * A line of the type `manuscript_note` (step 14.666) is the translation of one note text, which many copies share: it
 * is written by the text, into `machine_text_translations` keyed by (`hash`, `locale`); its `ids` are not read. The
 * rules are the same (a row a person wrote or read is kept, the same value is `same`); there is no record whose text
 * could have changed, so `stale` and `gone` stay 0 for these lines.
 */
class MachineTranslationImportCommand extends Command
{
    protected $signature = 'mt:import {file : the JSONL file of translations} {--write}';

    protected $description = 'Read a language model\'s translations of long texts, each checked against the text as it stands';

    public function handle(): int
    {
        $file = $this->argument('file');
        $path = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_file($path)) {
            $this->error("no such file: {$file}");

            return self::FAILURE;
        }
        $write = (bool) $this->option('write');
        $counts = ['lines' => 0, 'bad_line' => 0, 'new' => 0, 'changed' => 0, 'same' => 0, 'kept' => 0, 'stale' => 0, 'gone' => 0];

        $handle = fopen($path, 'r');
        while (($raw = fgets($handle)) !== false) {
            if (trim($raw) === '') {
                continue;
            }
            $counts['lines']++;
            $line = json_decode($raw, true);
            if (is_array($line) && ($line['type'] ?? null) === 'manuscript_note') {
                $this->importText($line, $write, $counts);

                continue;
            }
            $type = is_array($line) ? (MachineTranslations::TYPES[$line['type'] ?? ''] ?? null) : null;
            $value = is_array($line) && is_string($line['value'] ?? null) ? trim($line['value']) : '';
            $locale = $line['locale'] ?? null;
            if (! $type || ! in_array($line['field'] ?? null, $type['fields'], true) || $value === ''
                || ! is_string($locale) || $locale === config('locales.default') || ! config("locales.supported.{$locale}")
                || ! is_string($line['hash'] ?? null) || preg_match('/^[0-9a-f]{40}$/', $line['hash']) !== 1
                || ! is_array($line['ids'] ?? null) || $line['ids'] === []) {
                $counts['bad_line']++;

                continue;
            }
            $field = $line['field'];
            $model = $type['model'];
            $ids = array_values(array_unique(array_map('intval', $line['ids'])));
            $texts = DB::table((new $model)->getTable())->whereIn('id', $ids)->pluck($field, 'id');
            $rows = MachineTranslation::where(['translatable_type' => $model, 'field' => $field, 'locale' => $locale])
                ->whereIn('translatable_id', $ids)->get()->keyBy('translatable_id');
            foreach ($ids as $id) {
                if (! isset($texts[$id]) || blank($texts[$id])) {
                    $counts['gone']++;

                    continue;
                }
                if (MachineTranslations::hash($texts[$id]) !== $line['hash']) {
                    $counts['stale']++;

                    continue;
                }
                $row = $rows[$id] ?? null;
                if ($row && ($row->origin === MachineTranslation::ORIGIN_EDITED || ($row->reviewed_at !== null && $row->source_hash === $line['hash']))) {
                    $counts['kept']++;

                    continue;
                }
                if ($row && $row->source_hash === $line['hash'] && $row->value === $value) {
                    $counts['same']++;

                    continue;
                }
                $counts[$row ? 'changed' : 'new']++;
                if ($write) {
                    MachineTranslation::updateOrCreate(
                        ['translatable_type' => $model, 'translatable_id' => $id, 'field' => $field, 'locale' => $locale],
                        ['value' => $value, 'source_hash' => $line['hash'], 'origin' => MachineTranslation::ORIGIN_MACHINE,
                            'model' => isset($line['model']) ? mb_substr((string) $line['model'], 0, 60) : null,
                            'prompt_version' => isset($line['prompt']) ? mb_substr((string) $line['prompt'], 0, 30) : null,
                            'reviewed_by' => null, 'reviewed_at' => null],
                    );
                }
            }
        }
        fclose($handle);

        $this->table(array_keys($counts), [$counts]);
        $this->line($write ? 'written' : 'dry run: nothing written');

        return self::SUCCESS;
    }

    /** One line of the type `manuscript_note`: a text's translation, by the hash of the text */
    private function importText(array $line, bool $write, array &$counts): void
    {
        $value = is_string($line['value'] ?? null) ? trim($line['value']) : '';
        $locale = $line['locale'] ?? null;
        if (($line['field'] ?? null) !== 'notes' || $value === '' || ! is_string($locale) || $locale === config('locales.default')
            || ! config("locales.supported.{$locale}") || ! is_string($line['hash'] ?? null) || preg_match('/^[0-9a-f]{40}$/', $line['hash']) !== 1) {
            $counts['bad_line']++;

            return;
        }
        $row = MachineTextTranslation::where(['source_hash' => $line['hash'], 'locale' => $locale])->first();
        if ($row && ($row->origin === MachineTextTranslation::ORIGIN_EDITED || $row->reviewed_at !== null)) {
            $counts['kept']++;

            return;
        }
        if ($row && $row->value === $value) {
            $counts['same']++;

            return;
        }
        $counts[$row ? 'changed' : 'new']++;
        if ($write) {
            MachineTextTranslation::updateOrCreate(
                ['source_hash' => $line['hash'], 'locale' => $locale],
                ['value' => $value, 'origin' => MachineTextTranslation::ORIGIN_MACHINE,
                    'model' => isset($line['model']) ? mb_substr((string) $line['model'], 0, 60) : null,
                    'prompt_version' => isset($line['prompt']) ? mb_substr((string) $line['prompt'], 0, 30) : null,
                    'reviewed_by' => null, 'reviewed_at' => null],
            );
        }
    }
}
