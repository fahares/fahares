<?php

namespace App\Support;

use App\Models\Cataloger;
use App\Models\Library;
use App\Models\SourceEntry;
use App\Models\Subject;
use App\Models\User;

/**
 * The edit mode of the public pages (backlog item 67). Phases 1 and 2 edit the registry fields of the record pages
 * through admin.suggestions.direct-edit; phase 3 (step 14.459) adds a few plain columns outside the registry, edited in
 * place through admin.inline.update with the permission of their own panel section, and links to the panel for the
 * texts of the site's pages.
 */
final class EditMode
{
    /**
     * What admin.inline.update writes: target => [model, permission, column => [label, input, rules]].
     * A source entry's text is its digitisation fixed (backlog item 62, kind 1): the panel's text page writes it the same way.
     */
    public const TARGETS = [
        'cataloger' => [Cataloger::class, 'catalogers.edit', [
            'name' => ['نام فهرست‌نگار', 'text', ['required', 'string', 'max:255']],
            'bio' => ['زندگی‌نامه و کارنامه', 'textarea', ['nullable', 'string', 'max:20000']],
            // the rest of the panel's form (step 14.462): years, and the profile kept in metadata
            'birth_year_solar' => ['سال تولد (شمسی)', 'year', ['nullable', 'integer', 'min:1', 'max:2100']],
            'death_year_solar' => ['سال وفات (شمسی)', 'year', ['nullable', 'integer', 'min:1', 'max:2100']],
            'birth_year_hijri' => ['سال تولد (قمری)', 'year', ['nullable', 'integer', 'min:1', 'max:2100']],
            'death_year_hijri' => ['سال وفات (قمری)', 'year', ['nullable', 'integer', 'min:1', 'max:2100']],
            'meta__specialty' => ['تخصص', 'text', ['nullable', 'string', 'max:5000']],
            'meta__birth_place' => ['زادگاه', 'text', ['nullable', 'string', 'max:5000']],
            'meta__death_place' => ['محل درگذشت', 'text', ['nullable', 'string', 'max:5000']],
            'meta__resting_place' => ['آرامگاه', 'text', ['nullable', 'string', 'max:5000']],
            // a list of labelled URLs (step 14.482): its rules are ExternalLinks::rules()
            'links' => ['پیوندها', 'links', []],
        ]],
        'subject' => [Subject::class, 'subjects.edit', [
            'name' => ['نام موضوع', 'text', ['required', 'string', 'max:255']],
            'description' => ['توضیح موضوع', 'textarea', ['nullable', 'string', 'max:20000']],
        ]],
        // a library's short name, its other names and its logo (step 14.476): what the panel's library form edits
        // besides the name, city and description, which the page's own fields edit through the suggestion registry.
        // «lines» is a list kept one item per line; «image» goes through admin.inline.logo, not admin.inline.update.
        'library' => [Library::class, 'libraries.edit', [
            'name' => ['نام کوتاه در فهرست‌ها', 'text', ['required', 'string', 'max:255']],
            'aliases' => ['نام‌های دیگر (هر نام در یک سطر)', 'lines', ['nullable', 'string', 'max:5000']],
            'logo' => ['نشان کتابخانه', 'image', []],
            'logo_on_dark' => ['نشان روشن است و زمینۀ تیره می‌خواهد', 'checkbox', ['nullable', 'boolean']],
            // the website and the portal of digital copies (step 14.482, backlog items 180 and 7)
            'links' => ['پیوندها', 'links', []],
        ]],
        'source_entry' => [SourceEntry::class, 'source_entries.edit', [
            'entry_text' => ['متن مدخل', 'textarea', ['nullable', 'string', 'max:20000']],
            'copy_text' => ['سطر نسخه', 'textarea', ['nullable', 'string', 'max:20000']],
        ]],
    ];

    /** A column named «meta__<key>» is that key of the model's metadata (CatalogerController::TEXT_META). */
    public const META_PREFIX = 'meta__';

    /** A column's value now, a metadata key's included; a list of links stays a list of rows. */
    public static function value(object $model, string $column): string|array
    {
        if ($column === 'links') {
            return array_map(fn ($l) => ['kind' => $l['kind'] ?? 'other', 'label' => (string) ($l['label'] ?? ''), 'url' => (string) ($l['url'] ?? '')], (array) ($model->links ?? []));
        }
        if ($model instanceof Library && $column === 'logo') {
            return (string) $model->logo_url;
        }
        $value = str_starts_with($column, self::META_PREFIX) ? null : ($model->{$column} ?? null);
        if (is_array($value)) {
            return implode("\n", $value);
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return str_starts_with($column, self::META_PREFIX)
            ? (string) (($model->metadata ?? [])[substr($column, strlen(self::META_PREFIX))] ?? '')
            : (string) ($model->{$column} ?? '');
    }

    /** The permissions that each open some part of the edit mode. */
    public const PERMISSIONS = ['suggestions.direct_edit', 'catalogers.edit', 'libraries.edit', 'subjects.edit', 'source_entries.edit', 'home.manage', 'pages.manage', 'posts.manage'];

    /** Whether the user gets the edit mode's switch: any part of it is theirs. */
    public static function allowed(?User $user): bool
    {
        return $user !== null && collect(self::PERMISSIONS)->contains(fn ($p) => $user->can($p));
    }

    /** The target a model class is edited as, or null. */
    public static function targetOf(string $class): ?string
    {
        foreach (self::TARGETS as $key => [$model]) {
            if ($model === $class) {
                return $key;
            }
        }

        return null;
    }

    /**
     * What the in-place editor of a target needs, for the page to put in its ✎ (x-edit.inline): the columns with
     * their labels and values, and where to send them; null when the user may not edit it.
     */
    public static function editor(string $target, object $model, array $columns, ?string $label = null): ?array
    {
        [, $permission, $defs] = self::TARGETS[$target];
        if (! auth()->user()?->can($permission)) {
            return null;
        }
        $inputs = [];
        foreach ($columns as $column) {
            [$columnLabel, $input] = $defs[$column];
            $inputs[] = ['name' => $column, 'label' => $columnLabel, 'input' => $input, 'value' => self::value($model, $column)]
                + ($input === 'links' ? ['kinds' => ExternalLinks::kinds($model)] : []);
        }

        return [
            'key' => $target . '.' . $model->getKey() . '.' . implode('+', $columns),
            'label' => $label ?? $inputs[0]['label'],
            'target' => $target,
            'id' => $model->getKey(),
            'inputs' => $inputs,
        ];
    }
}
