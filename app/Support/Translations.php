<?php

namespace App\Support;

use App\Models\Translation;

/**
 * The translations of one kind of record in one language, read once a request (step 14.632): the vocabulary tables
 * are small, and a list of four hundred libraries would otherwise ask once for each row.
 */
final class Translations
{
    /** @var array<string, array<int, array<string, string>>> */
    private static array $tables = [];

    /** @return array<int, array<string, string>> id => field => value */
    public static function of(string $class, string $locale): array
    {
        return self::$tables[$class . '|' . $locale] ??= Translation::query()
            ->where('translatable_type', $class)->where('locale', $locale)
            ->get(['translatable_id', 'field', 'value'])
            ->reduce(function (array $table, Translation $t) {
                $table[$t->translatable_id][$t->field] = $t->value;

                return $table;
            }, []);
    }

    public static function forget(): void
    {
        self::$tables = [];
    }
}
