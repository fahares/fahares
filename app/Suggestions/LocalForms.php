<?php

namespace App\Suggestions;

use App\Models\Library;
use App\Models\MachineTextTranslation;
use App\Models\MachineTranslation;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use App\Models\Person;
use App\Models\Work;
use App\Support\MachineTranslations;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The names that have a form of their own in each language (backlog item 138, step 14.657,
 * docs/plans/i18n-suggestions.md): a person's name and other names, a library's full name, a subject's name (step 14.689), a cataloguer's name (step 14.701). Neither form is the
 * original of the other. On a page of a language the suggestion form shows that language's form, the suggestion is
 * about it, and approving it writes that form alone: the other language's form changes only when a reviewer says so.
 *
 * The default language's form is the record's own column, which SuggestionRegistry and SuggestionApplier read and
 * write as before; this class is the same for the other languages.
 */
final class LocalForms
{
    /** The copy's two old lists of notes, whose items the Arabic page shows translated one by one (step 14.683) */
    private const NOTE_LISTS = ['editorial_notes', 'residual_notes'];

    /** Whether the field is such a name and $locale is a language whose form is kept apart. */
    public static function applies(Model $record, array $field, ?string $locale): bool
    {
        if ($locale === null || $locale === config('locales.default')) {
            return false;
        }

        return match (true) {
            // a person's names have an Arabic form only (people.name_ar, aliases_ar)
            $record instanceof Person => $locale === 'ar' && (in_array($field['name'], ['name', 'aliases'], true) || (isset($field['alias']) && $field['alias'] !== 'new')),
            $record instanceof Library => $field['name'] === 'full_name',
            // a subject's name is shown in the page's language (HasTranslations); its form there is a translation (step 14.689)
            $record instanceof \App\Models\Subject => $field['name'] === 'name',
            // a cataloguer's name has an Arabic writing (catalogers.name_ar, step 14.696), like a person's
            $record instanceof \App\Models\Cataloger => $locale === 'ar' && $field['name'] === 'name',
            // a long text whose page of that language shows a translation of it as it stands (step 14.669)
            default => self::isTranslation($record, $field) && self::translation($record, $field, $locale) !== null,
        };
    }

    /**
     * Whether the field is a text that may have a translation (step 14.669): a work's description and a copy's typed
     * note. Whether a page shows one is applies().
     */
    public static function isTranslation(Model $record, array $field): bool
    {
        return ($record instanceof Work && $field['name'] === 'description')
            || ($record instanceof Manuscript && isset($field['note_id']) && ! isset($field['new_note_type']) && ! isset($field['note_type_of']))
            || self::isNoteList($record, $field);
    }

    /** Whether the field is one of a copy's two old lists of notes (step 14.683) */
    public static function isNoteList(Model $record, array $field): bool
    {
        return $record instanceof Manuscript && in_array($field['name'] ?? null, self::NOTE_LISTS, true) && ($field['input'] ?? null) === 'list';
    }

    /** The notes of such a list as stored, one by one: what a translation is keyed to */
    private static function noteListItems(Manuscript $record, array $field): array
    {
        $items = $field['name'] === 'residual_notes' ? $record->residualNoteParts() : $record->editorial_notes_list;

        return array_values(array_filter($items, fn ($item) => is_string($item) && trim($item) !== ''));
    }

    /** The translation of each note of the list the page of $locale shows, in the list's order (null where it has none) */
    private static function noteListTranslations(Manuscript $record, array $field, string $locale): array
    {
        $items = self::noteListItems($record, $field);
        $map = MachineTranslations::texts($items, $record->sources()->language(), $locale);

        return array_map(fn ($item) => MachineTranslations::textOf($map, $item), $items);
    }

    /** A note as one line of the form: its own line breaks become spaces, so the lines of the form count the notes */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s*\R\s*/u', ' ', $text));
    }

    /** The text of a translatable field as it stands, and the language it is written in */
    private static function translatedText(Model $record, array $field): array
    {
        if ($record instanceof Manuscript) {
            $note = ManuscriptNote::find($field['note_id']);
            if (! $note || (int) $note->manuscript_id !== (int) $record->getKey()) {
                return [null, null];
            }

            return [$note->text, $note->lang ?: $record->sources()->language()];
        }

        return [$record->getAttribute($field['name']), $record->sources()->language()];
    }

    /** The translation the page of $locale shows in place of the text, if any */
    public static function translation(Model $record, array $field, string $locale): ?Model
    {
        if (! self::isTranslation($record, $field)) {
            return null;
        }
        if (self::isNoteList($record, $field)) {
            // the first of its notes that has one: whether the list has any
            return collect(self::noteListTranslations($record, $field, $locale))->filter()->first();
        }
        [$text, $language] = self::translatedText($record, $field);
        if (! MachineTranslations::enabled($locale) || blank($text) || ($language ?: config('locales.default')) !== config('locales.default')) {
            return null;
        }
        if ($record instanceof Manuscript) {
            return MachineTextTranslation::where(['locale' => $locale, 'source_hash' => MachineTranslations::hash($text)])->first();
        }

        return MachineTranslations::of($record, $field['name'], $language, $locale);
    }

    /** The form of that language as its page shows it. */
    public static function current(Model $record, array $field, string $locale): ?string
    {
        if (self::isNoteList($record, $field)) {
            // the notes one to a line, as the page shows them: the translation, else the note itself
            $rows = self::noteListTranslations($record, $field, $locale);
            $lines = [];
            foreach (self::noteListItems($record, $field) as $i => $item) {
                $lines[] = self::oneLine($rows[$i] && filled($rows[$i]->value) ? (string) $rows[$i]->value : $item);
            }

            return $lines ? implode("\n", $lines) : null;
        }
        if (self::isTranslation($record, $field)) {
            $row = self::translation($record, $field, $locale);

            return $row && filled($row->value) ? (string) $row->value : null;
        }
        if ($record instanceof Person && isset($field['alias'])) {
            $item = SuggestionRegistry::aliasItem($record, $field);

            return $item ? $record->trAlias($item['name'], $locale) : null;
        }
        // the whole list of the other names, one to a line, in the order of the record's own
        if ($record instanceof Person && $field['name'] === 'aliases') {
            return implode("\n", array_map(fn ($alias) => $record->trAlias((string) $alias, $locale), (array) ($record->aliases ?? []))) ?: null;
        }
        $value = $record->tr($field['name'], $locale);

        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * Writes that language's form and leaves the other one as it is. A form a person wrote or approved is «manual»:
     * no draft replaces it.
     *
     * @return array{old: array, new: array} for the audit log; AuditLogController::rollbackVerify puts `old` back
     */
    public static function write(Model $record, array $field, string $locale, ?string $value, ?int $userId = null): array
    {
        $value = trim((string) $value);

        if (self::isTranslation($record, $field)) {
            return self::writeTranslation($record, $field, $locale, $value, $userId);
        }

        if ($record instanceof Person && isset($field['alias'])) {
            $item = SuggestionRegistry::aliasItem($record, $field);
            if (! $item) {
                throw new InvalidArgumentException('این نام دیگر اکنون در رکورد نیست؛ شاید پیش‌تر ویرایش یا حذف شده است.');
            }
            $old = ['aliases_ar' => $record->aliases_ar];
            $map = (array) ($record->aliases_ar ?? []);
            // emptied: the name has no form of its own in that language, and is shown as it is written
            $manual = array_values(array_diff((array) ($record->aliases_ar_manual ?? []), [$item['name']]));
            if ($value === '') {
                unset($map[$item['name']]);
            } else {
                $map[$item['name']] = $value;
                $manual[] = $item['name'];
            }
            $old += ['aliases_ar_manual' => $record->aliases_ar_manual];
            $record->aliases_ar = $map ?: null;
            $record->aliases_ar_manual = $manual ?: null;
            $record->save();

            return ['old' => $old, 'new' => ['aliases_ar' => $record->aliases_ar, 'aliases_ar_manual' => $record->aliases_ar_manual]];
        }

        if ($record instanceof Person && $field['name'] === 'aliases') {
            $names = array_values((array) ($record->aliases ?? []));
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $value)), fn ($line) => $line !== ''));
            // which names a person has is the same in every language: here only their writing in this one changes
            if (count($lines) !== count($names)) {
                throw new InvalidArgumentException('در صفحۀ این زبان فقط نگارش نام‌ها اصلاح می‌شود: شمار سطرها باید با شمار نام‌های دیگر رکورد یکی باشد. افزودن یا برداشتن نام با فیلد خودش است.');
            }
            $old = ['aliases_ar' => $record->aliases_ar, 'aliases_ar_manual' => $record->aliases_ar_manual];
            $before = (array) ($record->aliases_ar ?? []);
            $map = [];
            $manual = (array) ($record->aliases_ar_manual ?? []);
            foreach ($names as $i => $name) {
                if ($lines[$i] !== $name) {
                    $map[$name] = $lines[$i];
                }
                // a line that was rewritten is a person's from now on
                if (($before[$name] ?? $name) !== $lines[$i]) {
                    $manual[] = $name;
                }
            }
            $record->aliases_ar = $map ?: null;
            $record->aliases_ar_manual = array_values(array_unique(array_intersect($manual, array_keys($map)))) ?: null;
            $record->save();

            return ['old' => $old, 'new' => ['aliases_ar' => $record->aliases_ar, 'aliases_ar_manual' => $record->aliases_ar_manual]];
        }

        if ($record instanceof Person) {
            if ($value === '') {
                throw new InvalidArgumentException('این فیلد نمی‌تواند خالی بماند.');
            }
            $old = ['name_ar' => $record->name_ar, 'name_ar_source' => $record->name_ar_source];
            $record->name_ar = $value;
            $record->name_ar_source = Person::NAME_MANUAL;
            $record->save();

            return ['old' => $old, 'new' => ['name_ar' => $value, 'name_ar_source' => Person::NAME_MANUAL]];
        }

        if ($record instanceof \App\Models\Cataloger) {
            if ($value === '') {
                throw new InvalidArgumentException('این فیلد نمی‌تواند خالی بماند.');
            }
            $old = ['name_ar' => $record->name_ar, 'name_ar_source' => $record->name_ar_source];
            $record->name_ar = $value;
            $record->name_ar_source = 'manual';
            $record->save();

            return ['old' => $old, 'new' => ['name_ar' => $value, 'name_ar_source' => 'manual']];
        }

        $name = $field['name'];
        $before = ['field' => $name, 'locale' => $locale, 'value' => $record->written($name, $locale)];
        $record->setTranslation($name, $locale, $value, $userId);

        return ['old' => ['translation' => $before], 'new' => ['translation' => ['value' => $value === '' ? null : $value] + $before]];
    }

    /**
     * Writes the translation of a text as a person's from now on (step 14.669), keyed to the text as it stands now:
     * «both» changes the text first and calls this after it.
     */
    private static function writeTranslation(Model $record, array $field, string $locale, string $value, ?int $userId): array
    {
        if (self::isNoteList($record, $field)) {
            return self::writeNoteList($record, $field, $locale, $value, $userId);
        }
        if ($value === '') {
            throw new InvalidArgumentException('این فیلد نمی‌تواند خالی بماند.');
        }
        [$text] = self::translatedText($record instanceof Manuscript ? $record : $record->fresh() ?? $record, $field);
        if (blank($text)) {
            throw new InvalidArgumentException('متنی که ترجمه به آن بسته شود در رکورد نیست.');
        }
        $hash = MachineTranslations::hash($text);
        if ($record instanceof Manuscript) {
            $table = 'machine_text_translations';
            $key = ['source_hash' => $hash, 'locale' => $locale];
            $model = MachineTextTranslation::class;
        } else {
            $table = 'machine_translations';
            $key = ['translatable_type' => $record::class, 'translatable_id' => $record->getKey(), 'field' => $field['name'], 'locale' => $locale];
            $model = MachineTranslation::class;
        }
        $row = $model::where($key)->first();
        $before = ['table' => $table, 'key' => $key, 'row' => $row ? $row->getAttributes() : null];
        $row = $model::updateOrCreate($key, ['value' => $value, 'source_hash' => $hash, 'origin' => $model::ORIGIN_EDITED,
            'reviewed_by' => $userId, 'reviewed_at' => now()]);

        return ['old' => ['machine_translation' => $before], 'new' => ['machine_translation' => ['table' => $table, 'key' => $key, 'row' => $row->fresh()->getAttributes()]]];
    }

    /**
     * Writes the translations of a list of notes (step 14.683): the lines are the notes in the list's order, and only a
     * line that differs from what the page shows becomes a person's translation of its note.
     */
    private static function writeNoteList(Model $record, array $field, string $locale, string $value, ?int $userId): array
    {
        $record = $record->fresh() ?? $record;
        $items = self::noteListItems($record, $field);
        $lines = array_map('trim', preg_split('/\R/u', $value));
        if (count($lines) !== count($items)) {
            throw new InvalidArgumentException('در صفحۀ این زبان فقط ترجمۀ یادداشت‌ها اصلاح می‌شود: شمار سطرها باید با شمار یادداشت‌های رکورد یکی باشد.');
        }
        if (in_array('', $lines, true)) {
            throw new InvalidArgumentException('این فیلد نمی‌تواند خالی بماند.');
        }
        $shown = explode("\n", (string) self::current($record, $field, $locale));
        $old = [];
        $new = [];
        foreach ($items as $i => $item) {
            if ($lines[$i] === ($shown[$i] ?? null)) {
                continue;
            }
            $key = ['source_hash' => MachineTranslations::hash($item), 'locale' => $locale];
            $row = MachineTextTranslation::where($key)->first();
            $old[] = ['key' => $key, 'row' => $row ? $row->getAttributes() : null];
            $row = MachineTextTranslation::updateOrCreate($key, ['value' => $lines[$i], 'origin' => MachineTextTranslation::ORIGIN_EDITED,
                'reviewed_by' => $userId, 'reviewed_at' => now()]);
            $new[] = ['key' => $key, 'row' => $row->fresh()->getAttributes()];
        }
        $table = 'machine_text_translations';

        return ['old' => ['machine_translation' => ['table' => $table, 'rows' => $old]], 'new' => ['machine_translation' => ['table' => $table, 'rows' => $new]]];
    }

    /**
     * Puts back what writeTranslation() changed: the row as it was, or none (AuditLogController::rollbackVerify). A
     * log holds one row (`key`, `row`) or, for a list of notes, `rows`, each of them such a pair.
     */
    public static function restoreTranslation(array $before): void
    {
        $model = $before['table'] === 'machine_text_translations' ? MachineTextTranslation::class : MachineTranslation::class;
        $rows = $before['rows'] ?? [['key' => $before['key'], 'row' => $before['row'] ?? null]];
        // the last written is put back first, so a note listed twice ends as it was
        foreach (array_reverse($rows) as $one) {
            // the row as it stood may have been keyed to another wording; the key says which row it was
            $model::where($one['key'])->delete();
            if (! empty($one['row'])) {
                $model::unguarded(fn () => $model::create($one['row']));
            }
        }
    }

    /** Whether the field is a name with a form in each language, whatever the language of the page. */
    public static function isName(Model $record, array $field): bool
    {
        return match (true) {
            $record instanceof Person => in_array($field['name'], ['name', 'aliases'], true) || isset($field['alias']),
            $record instanceof Library => $field['name'] === 'full_name',
            $record instanceof \App\Models\Subject => $field['name'] === 'name',
            $record instanceof \App\Models\Cataloger => $field['name'] === 'name',
            default => false,
        };
    }

    /**
     * The other language of a suggestion about such a name: the default one for a suggestion of another language, and
     * for one of the default language the language whose form is kept apart (Arabic, while it is on).
     */
    public static function otherLocale(Model $record, array $field, ?string $locale): ?string
    {
        $default = config('locales.default');
        $translation = self::isTranslation($record, $field);
        if (! $translation && ! self::isName($record, $field)) {
            return null;
        }
        if ($locale !== null && $locale !== $default) {
            // a text's suggestion of another language is about a translation only while its page shows one
            return $translation && ! self::applies($record, $field, $locale) ? null : $default;
        }
        // a text has an Arabic form only where its Arabic page shows a translation of it
        if ($translation) {
            return self::applies($record, $field, 'ar') ? 'ar' : null;
        }

        return isset(\App\Support\Locales::active()['ar']) ? 'ar' : null;
    }

    /** A name's form in any language, the default one too. */
    public static function form(Model $record, array $field, string $locale): ?string
    {
        if (($field['alias'] ?? null) === 'new') {
            return null;
        }

        return $locale === config('locales.default') ? SuggestionRegistry::currentValue($record, $field) : self::current($record, $field, $locale);
    }

    /** Where a form came from, for the reviewer: a person, the rules, a language model or the vocabulary's draft. */
    public static function origin(Model $record, array $field, string $locale): ?string
    {
        if ($locale === config('locales.default')) {
            return null;
        }
        if (self::isTranslation($record, $field)) {
            if (self::isNoteList($record, $field)) {
                $rows = array_filter(self::noteListTranslations($record, $field, $locale));

                return ! $rows ? 'ندارد' : (collect($rows)->every(fn ($row) => $row->isReviewed()) ? 'ترجمۀ بازبینی‌شده' : 'ترجمۀ ماشینی');
            }
            $row = self::translation($record, $field, $locale);

            return $row ? ($row->isReviewed() ? 'ترجمۀ بازبینی‌شده' : 'ترجمۀ ماشینی') : 'ندارد';
        }
        if ($record instanceof Person) {
            if ($field['name'] === 'name') {
                return [Person::NAME_MANUAL => 'نوشتۀ دستی', Person::NAME_RULE => 'پیش‌نویس قاعده', Person::NAME_MODEL => 'پیش‌نویس مدل زبانی'][$record->name_ar_source] ?? 'ندارد';
            }
            $item = isset($field['alias']) ? SuggestionRegistry::aliasItem($record, $field) : null;

            return $item ? (in_array($item['name'], (array) ($record->aliases_ar_manual ?? []), true) ? 'نوشتۀ دستی'
                : (isset(((array) $record->aliases_ar)[$item['name']]) ? 'پیش‌نویس' : 'ندارد')) : null;
        }

        if ($record instanceof \App\Models\Cataloger) {
            return filled($record->name_ar) ? 'نوشتۀ دستی' : 'ندارد';
        }

        return $record->written($field['name'], $locale) !== null ? 'نوشتۀ پنل' : (\App\Support\Vocab::has($record->{$field['name']}, $locale) ? 'پیش‌نویس واژگان' : 'ندارد');
    }

    /** How alike the two forms are (0 to 100): a suggestion that keeps the likeness is most likely about the writing alone. */
    public static function likeness(?string $persian, ?string $arabic): ?float
    {
        return filled($persian) && filled($arabic) ? \App\Support\ArabicNames\Check::likeness((string) $persian, (string) $arabic) : null;
    }

    /**
     * Applies an approved suggestion about such a name (step 14.658): the form of the suggestion's own language, and
     * the other language's too when the reviewer chose «both» and wrote it. Null when the suggestion is of the default
     * language and the reviewer's form made no choice: the caller applies it as before, the Arabic draft following.
     *
     * @param  array  $input  the reviewer's form: `forms` (own|both), `other_value`, and what SuggestionApplier takes
     * @return array{old: array, new: array, resolution: array}|null
     */
    public static function approve(SuggestionApplier $applier, Model $record, array $field, ?string $locale, ?string $value, array $input, ?int $userId = null): ?array
    {
        $default = config('locales.default');
        $own = $locale ?: $default;
        $other = self::otherLocale($record, $field, $own);
        if ($other === null) {
            return null;
        }
        $choice = $input['forms'] ?? null;
        $otherValue = trim(str_replace(["\r\n", "\r"], "\n", (string) ($input['other_value'] ?? '')));
        $adding = ($field['alias'] ?? null) === 'new';
        // a name added on a page of another language is kept under its Persian writing: the reviewer gives both
        $both = $choice === 'both' || ($adding && $own !== $default);
        if ($own === $default && $choice === null) {
            return null;
        }
        if ($both && $otherValue === '') {
            throw new InvalidArgumentException($adding
                ? 'نامی که در صفحۀ زبان دیگر افزوده می‌شود با نگارش فارسی‌اش نگه داشته می‌شود: صورت فارسی آن را هم بنویسید.'
                : 'برای تغییر هر دو صورت، مقدار نهایی صورت دیگر را هم بنویسید.');
        }

        $values = [$own => $value] + ($both ? [$other => $otherValue] : []);
        // both forms as they were, for the history of each language's page
        $beforeForms = [$own => self::form($record, $field, $own), $other => self::form($record, $field, $other)];
        $result = ['old' => [], 'new' => [], 'resolution' => []];
        $after = $field;
        if (array_key_exists($default, $values)) {
            // the Persian form is the record's own column; its Arabic draft does not follow, the reviewer has decided
            if ($record instanceof Person) {
                $record->keepsArabicName = true;
            }
            $result = $applier->apply($record, $field, ['applied_value' => $values[$default]] + $input);
            // another name is a field named by its Persian writing: the one it has now
            if (isset($result['resolution']['field_name']) && $record instanceof Person) {
                $after = ['name' => $result['resolution']['field_name']] + (SuggestionRegistry::aliasField($result['resolution']['field_name'], (string) $values[$default]) ?? $field);
            }
        }
        foreach (array_diff_key($values, [$default => 0]) as $language => $text) {
            // a text's translation is written after the text changed, when the old one is no longer shown
            if (! self::isTranslation($record, $after) && ! self::applies($record, $after, $language)) {
                continue;
            }
            $written = self::write($record, $after, $language, $text, $userId);
            // what was there first is what a rollback puts back
            $result['old'] += $written['old'];
            $result['new'] = $written['new'] + $result['new'];
        }

        $result['resolution'] = ['forms' => array_keys($values), 'applied_forms' => $values, 'before_forms' => $beforeForms] + $result['resolution'];

        return $result;
    }

    /** A person's Arabic names before a change, so the audit log holds what a save's own follow-up rewrote. */
    public static function snapshot(Model $record): array
    {
        return $record instanceof Person ? $record->only(['name_ar', 'name_ar_source', 'aliases_ar', 'aliases_ar_manual']) : [];
    }

    /** The result with the Arabic names the change touched beside its own columns. */
    public static function withSnapshot(array $result, Model $record, array $before): array
    {
        foreach ($before as $column => $value) {
            $now = $record->getAttribute($column);
            if ($now !== $value && ! array_key_exists($column, $result['old'] ?? [])) {
                $result['old'][$column] = $value;
                $result['new'][$column] = $now;
            }
        }

        return $result;
    }
}
