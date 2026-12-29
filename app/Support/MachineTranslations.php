<?php

namespace App\Support;

use App\Models\MachineTextTranslation;
use App\Models\MachineTranslation;
use App\Models\Work;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The translation of a record's long text for a page of another language (step 14.664, backlog item 138,
 * docs/plans/i18n-machine-translation.md). The text itself is never changed: the translation is a layer over it, shown
 * only where the language has `machine_translation` on (config/locales.php), only for a text in the site's own
 * language, and only while it is the translation of the text as it stands (`source_hash`). Otherwise the page shows
 * the text as before, with its language beside the heading (App\Support\DataLang).
 */
final class MachineTranslations
{
    /**
     * What may have a translation: the name used in the files of mt:export and mt:import, the model, the fields, and
     * the columns sent along as context (column => name in the file).
     */
    public const TYPES = [
        'work' => ['model' => Work::class, 'fields' => ['description'], 'context' => ['primary_title' => 'title', 'author_name' => 'author']],
        // a cataloguer's biography (step 14.883): the name goes as the `title`, to show how it is spelled
        'cataloger' => ['model' => \App\Models\Cataloger::class, 'fields' => ['bio'], 'context' => ['name' => 'title']],
    ];

    /**
     * The typed notes of the copies (manuscript_notes.text) in the files and in the nightly run (step 14.757): a
     * translation kept by the text, not by a record (machine_text_translations), so a wording edited later is a new
     * text that waits for its own translation.
     */
    public const NOTE_TYPE = 'manuscript_note';

    public const NOTE_FIELD = 'text';

    /** Whether pages of the language show translations */
    public static function enabled(?string $locale = null): bool
    {
        $locale ??= app()->getLocale();

        return $locale !== config('locales.default') && (bool) config("locales.supported.{$locale}.machine_translation");
    }

    /**
     * The translation to show in place of the record's field on this page, if any.
     *
     * @param  string|null  $language  the language of the text (RecordSources::language()); only a text in the site's
     *                                 own language is translated
     */
    public static function of(Model $record, string $field, ?string $language = null, ?string $locale = null): ?MachineTranslation
    {
        $locale ??= app()->getLocale();
        $text = $record->getAttribute($field);
        if (! self::enabled($locale) || blank($text) || ($language ?? config('locales.default')) !== config('locales.default')) {
            return null;
        }

        return MachineTranslation::where(['translatable_type' => $record::class, 'translatable_id' => $record->getKey(), 'field' => $field,
            'locale' => $locale, 'source_hash' => self::hash($text)])->first();
    }

    /**
     * The translations of texts kept by the text (step 14.666): one query for all the texts of a page.
     *
     * @param  array<int, mixed>  $texts  the Persian texts as they are stored
     * @param  string|null  $language  the language of the texts; only a text in the site's own language is translated
     * @return array<string, MachineTextTranslation>  by the hash of the text (see textOf())
     */
    public static function texts(array $texts, ?string $language = null, ?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        if (! self::enabled($locale) || ($language ?? config('locales.default')) !== config('locales.default')) {
            return [];
        }
        $hashes = [];
        foreach ($texts as $text) {
            if (is_string($text) && trim($text) !== '') {
                $hashes[self::hash($text)] = true;
            }
        }
        if ($hashes === []) {
            return [];
        }

        return MachineTextTranslation::where('locale', $locale)->whereIn('source_hash', array_keys($hashes))->get()->keyBy('source_hash')->all();
    }

    /** The translation of one text out of the map texts() gave */
    public static function textOf(array $map, mixed $text): ?MachineTextTranslation
    {
        return is_string($text) && trim($text) !== '' ? ($map[self::hash($text)] ?? null) : null;
    }

    /** The mark of a wording: line ends and the space around the text do not make another one */
    public static function hash(string $text): string
    {
        return sha1(trim(str_replace(["\r\n", "\r"], "\n", $text)));
    }

    /**
     * The language of the descriptions of works, by the rule of RecordSources::language() for many at once: that of
     * the source of the work's Fankha entry, else of its entry in another catalogue; a work with neither is absent.
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    public static function workLanguages(array $ids): array
    {
        return self::languages(Work::class, $ids);
    }

    /**
     * The same for the records of any model that has source entries (a copy, for its notes: step 14.757)
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    public static function languages(string $model, array $ids): array
    {
        $languages = [];
        if ($ids === []) {
            return $languages;
        }
        // MariaDB turns a list of 1,000 values or more into a subquery and then reads every entry of the type
        foreach (array_chunk($ids, 500) as $some) {
            $rows = DB::table('source_entries as e')->join('sources as s', 's.id', '=', 'e.source_id')
                ->where('e.citable_type', $model)->whereIn('e.citable_id', $some)->whereNotNull('s.language')
                ->where(fn ($q) => $q->where('e.is_primary', true)
                    ->orWhere(fn ($q) => $q->where('e.role', \App\Models\SourceEntry::ROLE_ENTRY)->where('e.origin', \App\Models\SourceEntry::ORIGIN_CATALOGUE)))
                ->orderByDesc('e.is_primary')->orderBy('e.id')->get(['e.citable_id', 's.language']);
            foreach ($rows as $row) {
                $languages[$row->citable_id] ??= $row->language;
            }
        }

        return $languages;
    }
}
