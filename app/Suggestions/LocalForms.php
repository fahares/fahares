<?php

namespace App\Suggestions;

use App\Models\Library;
use App\Models\Person;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The names that have a form of their own in each language (backlog item 138, step 14.657,
 * docs/plans/i18n-suggestions.md): a person's name and other names, a library's full name. Neither form is the
 * original of the other. On a page of a language the suggestion form shows that language's form, the suggestion is
 * about it, and approving it writes that form alone: the other language's form changes only when a reviewer says so.
 *
 * The default language's form is the record's own column, which SuggestionRegistry and SuggestionApplier read and
 * write as before; this class is the same for the other languages.
 */
final class LocalForms
{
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
            default => false,
        };
    }

    /** The form of that language as its page shows it. */
    public static function current(Model $record, array $field, string $locale): ?string
    {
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

        $name = $field['name'];
        $before = ['field' => $name, 'locale' => $locale, 'value' => $record->written($name, $locale)];
        $record->setTranslation($name, $locale, $value, $userId);

        return ['old' => ['translation' => $before], 'new' => ['translation' => ['value' => $value === '' ? null : $value] + $before]];
    }

    /** Whether the field is a name with a form in each language, whatever the language of the page. */
    public static function isName(Model $record, array $field): bool
    {
        return match (true) {
            $record instanceof Person => in_array($field['name'], ['name', 'aliases'], true) || isset($field['alias']),
            $record instanceof Library => $field['name'] === 'full_name',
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
        if (! self::isName($record, $field)) {
            return null;
        }
        if ($locale !== null && $locale !== $default) {
            return $default;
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
        if ($record instanceof Person) {
            if ($field['name'] === 'name') {
                return [Person::NAME_MANUAL => 'نوشتۀ دستی', Person::NAME_RULE => 'پیش‌نویس قاعده', Person::NAME_MODEL => 'پیش‌نویس مدل زبانی'][$record->name_ar_source] ?? 'ندارد';
            }
            $item = isset($field['alias']) ? SuggestionRegistry::aliasItem($record, $field) : null;

            return $item ? (in_array($item['name'], (array) ($record->aliases_ar_manual ?? []), true) ? 'نوشتۀ دستی'
                : (isset(((array) $record->aliases_ar)[$item['name']]) ? 'پیش‌نویس' : 'ندارد')) : null;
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
            if (! self::applies($record, $after, $language)) {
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
