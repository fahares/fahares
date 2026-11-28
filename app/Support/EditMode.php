<?php

namespace App\Support;

use App\Models\Cataloger;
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
        ]],
        'subject' => [Subject::class, 'subjects.edit', [
            'name' => ['نام موضوع', 'text', ['required', 'string', 'max:255']],
        ]],
        'source_entry' => [SourceEntry::class, 'source_entries.edit', [
            'entry_text' => ['متن مدخل', 'textarea', ['nullable', 'string', 'max:20000']],
            'copy_text' => ['سطر نسخه', 'textarea', ['nullable', 'string', 'max:20000']],
        ]],
    ];

    /** The permissions that each open some part of the edit mode. */
    public const PERMISSIONS = ['suggestions.direct_edit', 'catalogers.edit', 'subjects.edit', 'source_entries.edit', 'home.manage', 'pages.manage', 'posts.manage'];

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
            $inputs[] = ['name' => $column, 'label' => $columnLabel, 'input' => $input, 'value' => (string) ($model->{$column} ?? '')];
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
