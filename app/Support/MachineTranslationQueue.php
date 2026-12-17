<?php

namespace App\Support;

use App\Models\MachineTranslation;
use Illuminate\Support\Facades\DB;

/**
 * The texts that wait for a translation (step 14.664, moved out of mt:export in step 14.709 so that mt:translate
 * selects exactly the same ones): a text is pending when it is in the site's own language and has no translation of its
 * present wording; a translation a person wrote is never asked for again, though its text has changed. The same text of
 * several records is one wording, with all their ids. Nothing is written.
 */
final class MachineTranslationQueue
{
    /**
     * @param  string  $typeName  a key of MachineTranslations::TYPES
     * @param  int|null  $limit  keep at most this many wordings (the counts still cover all)
     * @return array{counts: array<string, int>, lines: array<string, array<string, mixed>>}  the lines by hash:
     *                                                                                        {type, field, locale, hash, ids, <context>, text}
     */
    public static function pending(string $typeName, string $field, string $locale, ?int $limit = null): array
    {
        $type = MachineTranslations::TYPES[$typeName];
        $model = $type['model'];
        $table = (new $model)->getTable();

        $counts = ['texts' => 0, 'other_language' => 0, 'translated' => 0, 'edited_stale' => 0, 'to_translate' => 0, 'lines' => 0, 'chars' => 0];
        $lines = [];
        DB::table($table)->whereNotNull($field)->where($field, '!=', '')->select(array_merge(['id', $field], array_keys($type['context'])))
            ->orderBy('id')->chunk(2000, function ($records) use (&$counts, &$lines, $model, $typeName, $field, $locale, $type, $limit) {
                $ids = $records->pluck('id')->all();
                $languages = $typeName === 'work' ? MachineTranslations::workLanguages($ids) : [];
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
                    $line = ['type' => $typeName, 'field' => $field, 'locale' => $locale, 'hash' => $hash, 'ids' => [$record->id]];
                    foreach ($type['context'] as $column => $name) {
                        $line[$name] = $record->{$column};
                    }
                    $line['text'] = trim(str_replace(["\r\n", "\r"], "\n", $record->{$field}));
                    $counts['chars'] += mb_strlen($line['text']);
                    $lines[$hash] = $line;
                }
            });
        $counts['lines'] = count($lines);

        return ['counts' => $counts, 'lines' => $lines];
    }
}
