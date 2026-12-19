<?php

namespace App\Support;

use App\Models\MachineTextTranslation;
use App\Models\MachineTranslation;
use Illuminate\Support\Facades\DB;

/**
 * Stores one translation line (step 14.664, moved out of mt:import in step 14.709 so that mt:translate stores exactly
 * as the import does). A line is {type, field, locale, hash, ids, value, model, prompt}; the type `manuscript_note`
 * (step 14.666; its field `notes` for the old lists, `text` for a typed note, step 14.757) is the translation of a text
 * kept by its hash, whose `ids` are not read.
 *
 * A translation is written only for a record whose text still has the wording that was translated (`hash`); a row a
 * person wrote or read is never replaced; the same value again changes nothing. The records' own texts are only read.
 */
final class MachineTranslationWriter
{
    public const COUNTS = ['bad_line' => 0, 'new' => 0, 'changed' => 0, 'same' => 0, 'kept' => 0, 'stale' => 0, 'gone' => 0];

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, int>  what became of the line, by the keys of COUNTS (a line of many records counts each)
     */
    public static function write(array $line, bool $write): array
    {
        $counts = self::COUNTS;
        if (($line['type'] ?? null) === MachineTranslations::NOTE_TYPE) {
            self::writeText($line, $write, $counts);

            return $counts;
        }
        $type = MachineTranslations::TYPES[$line['type'] ?? ''] ?? null;
        $value = is_string($line['value'] ?? null) ? trim($line['value']) : '';
        $locale = $line['locale'] ?? null;
        if (! $type || ! in_array($line['field'] ?? null, $type['fields'], true) || $value === ''
            || ! is_string($locale) || $locale === config('locales.default') || ! config("locales.supported.{$locale}")
            || ! is_string($line['hash'] ?? null) || preg_match('/^[0-9a-f]{40}$/', $line['hash']) !== 1
            || ! is_array($line['ids'] ?? null) || $line['ids'] === []) {
            $counts['bad_line']++;

            return $counts;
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

        return $counts;
    }

    /** One line of the type `manuscript_note`: a text's translation, by the hash of the text */
    private static function writeText(array $line, bool $write, array &$counts): void
    {
        $value = is_string($line['value'] ?? null) ? trim($line['value']) : '';
        $locale = $line['locale'] ?? null;
        if (! in_array($line['field'] ?? null, ['notes', MachineTranslations::NOTE_FIELD], true) || $value === '' || ! is_string($locale) || $locale === config('locales.default')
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
