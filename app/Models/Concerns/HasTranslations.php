<?php

namespace App\Models\Concerns;

use App\Models\Translation;
use App\Support\Translations;
use App\Support\Vocab;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A record whose names are shown in the page's language (step 14.632, backlog item 138). `$model->tr('name')` gives,
 * in this order: the translation written in the panel (the `translations` table), the draft of the vocabulary file
 * by the Persian value (App\Support\Vocab), and the value itself. On a Persian page it is the value itself, with no
 * query. The model lists the fields in `public const TRANSLATABLE = ['name']`.
 */
trait HasTranslations
{
    public function translations(): MorphMany
    {
        return $this->morphMany(Translation::class, 'translatable');
    }

    public function tr(string $field, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        $value = $this->getAttribute($field);
        if ($locale === config('locales.default')) {
            return $value;
        }

        return $this->written($field, $locale) ?? Vocab::term($value, $locale);
    }

    /** The language of what tr() gives, for `lang` on a page of another language (App\Support\DataLang). */
    public function trLanguage(string $field, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        if ($locale === config('locales.default')) {
            return $locale;
        }

        return $this->written($field, $locale) !== null || Vocab::has($this->getAttribute($field), $locale) ? $locale : config('locales.default');
    }

    /** The translation written in the panel, if any. */
    public function written(string $field, string $locale): ?string
    {
        return Translations::of(static::class, $locale)[$this->getKey()][$field] ?? null;
    }

    /** Writes or, with an empty value, removes the translation of a field. */
    public function setTranslation(string $field, string $locale, ?string $value, ?int $userId = null): void
    {
        $value = trim((string) $value);
        $key = ['translatable_type' => static::class, 'translatable_id' => $this->getKey(), 'field' => $field, 'locale' => $locale];
        if ($value === '') {
            Translation::where($key)->get()->each->delete();

            return;
        }
        Translation::updateOrCreate($key, ['value' => $value, 'updated_by' => $userId]);
    }
}
