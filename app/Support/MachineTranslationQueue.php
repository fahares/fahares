<?php

namespace App\Support;

use App\Models\MachineTextTranslation;
use App\Models\MachineTranslation;
use App\Models\Manuscript;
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

    /** At most this many of a wording's notes are named in its line: enough to find the text again when the answer comes */
    public const NOTE_IDS = 20;

    /**
     * The typed notes of the copies that wait for a translation (step 14.757): a note is pending when it is in the
     * site's own language (its own `lang`, else that of its copy's source) and its text, as it stands, has no
     * translation in machine_text_translations. A note whose Persian is edited is thereby a new text and pending
     * again; the old wording's translation stays for the copies that still have it. The same words on many copies
     * are one line, with the type of the first as `kind`.
     *
     * @return array{counts: array<string, int>, lines: array<string, array<string, mixed>>}  the lines by hash:
     *                                                                                        {type, field, locale, hash, ids, kind, text}
     */
    public static function pendingNotes(string $locale, ?int $limit = null): array
    {
        $own = config('locales.default');
        $counts = ['texts' => 0, 'other_language' => 0, 'translated' => 0, 'edited_stale' => 0, 'to_translate' => 0, 'lines' => 0, 'chars' => 0];
        $lines = [];
        $seen = [];
        $languages = self::copiesOfAnotherLanguage();
        DB::table('manuscript_notes')->where('text', '!=', '')->where(fn ($q) => $q->whereNull('lang')->orWhere('lang', $own))
            ->select(['id', 'manuscript_id', 'type', 'lang', 'text'])
            ->chunkById(2000, function ($notes) use (&$counts, &$lines, &$seen, $locale, $limit, $own, $languages) {
                $hashes = [];
                foreach ($notes as $note) {
                    $hashes[$note->id] = MachineTranslations::hash($note->text);
                }
                $have = MachineTextTranslation::where('locale', $locale)->whereIn('source_hash', array_values(array_unique($hashes)))
                    ->pluck('source_hash')->flip();
                foreach ($notes as $note) {
                    if (trim($note->text) === '') {
                        continue;
                    }
                    $counts['texts']++;
                    if (($note->lang ?: ($languages[$note->manuscript_id] ?? $own)) !== $own) {
                        $counts['other_language']++;

                        continue;
                    }
                    $hash = $hashes[$note->id];
                    if (isset($have[$hash])) {
                        $counts['translated']++;

                        continue;
                    }
                    $counts['to_translate']++;
                    if (isset($lines[$hash])) {
                        if (count($lines[$hash]['ids']) < self::NOTE_IDS) {
                            $lines[$hash]['ids'][] = $note->id;
                        }

                        continue;
                    }
                    $seen[$hash] = true;
                    if ($limit !== null && count($lines) >= $limit) {
                        continue;
                    }
                    $text = trim(str_replace(["\r\n", "\r"], "\n", $note->text));
                    $counts['chars'] += mb_strlen($text);
                    $lines[$hash] = ['type' => MachineTranslations::NOTE_TYPE, 'field' => MachineTranslations::NOTE_FIELD, 'locale' => $locale,
                        'hash' => $hash, 'ids' => [$note->id], 'kind' => $note->type, 'text' => $text];
                }
            });
        $counts['lines'] = count($lines);
        // every wording that waits, those over the limit too: the nightly run keeps only a night's lines in memory
        $counts['wordings'] = count($seen);

        return ['counts' => $counts, 'lines' => $lines];
    }

    /**
     * The copies whose descriptions are not in the site's own language, with that language. Asking the language of
     * every copy that has a note is slow; only a copy with an entry in a source of another language can have one, so
     * those few are asked.
     *
     * @return array<int, string>
     */
    private static function copiesOfAnotherLanguage(): array
    {
        $own = config('locales.default');
        $sources = DB::table('sources')->whereNotNull('language')->where('language', '!=', $own)->pluck('id');
        $found = [];
        if ($sources->isEmpty()) {
            return $found;
        }
        $copies = DB::table('source_entries')->where('citable_type', Manuscript::class)->whereIn('source_id', $sources)->distinct()->pluck('citable_id')->all();
        foreach (MachineTranslations::languages(Manuscript::class, $copies) as $id => $language) {
            if ($language !== $own) {
                $found[$id] = $language;
            }
        }

        return $found;
    }
}
