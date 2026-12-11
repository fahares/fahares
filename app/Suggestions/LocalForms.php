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
            if ($value === '') {
                unset($map[$item['name']]);
            } else {
                $map[$item['name']] = $value;
            }
            $record->aliases_ar = $map ?: null;
            $record->save();

            return ['old' => $old, 'new' => ['aliases_ar' => $record->aliases_ar]];
        }

        if ($record instanceof Person && $field['name'] === 'aliases') {
            $names = array_values((array) ($record->aliases ?? []));
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $value)), fn ($line) => $line !== ''));
            // which names a person has is the same in every language: here only their writing in this one changes
            if (count($lines) !== count($names)) {
                throw new InvalidArgumentException('در صفحۀ این زبان فقط نگارش نام‌ها اصلاح می‌شود: شمار سطرها باید با شمار نام‌های دیگر رکورد یکی باشد. افزودن یا برداشتن نام با فیلد خودش است.');
            }
            $old = ['aliases_ar' => $record->aliases_ar];
            $map = [];
            foreach ($names as $i => $name) {
                if ($lines[$i] !== $name) {
                    $map[$name] = $lines[$i];
                }
            }
            $record->aliases_ar = $map ?: null;
            $record->save();

            return ['old' => $old, 'new' => ['aliases_ar' => $record->aliases_ar]];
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
}
