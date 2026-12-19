<?php

namespace App\Support;

use App\Helpers\TextNormalizer;

/**
 * How sure the catalogue is of a value, and the hedge words that say it (backlog item 18, docs/plans/certainty-policy.md).
 *
 * Three levels: no level (null) is a value the cataloguer gave without doubt; «probable» a strong guess; «doubtful» a
 * real doubt. «certain» is kept only where a reviewer said so on a work_people row and means the same as null. The
 * hedge word is stored beside the level as the cataloguer wrote it (…_hedge_raw).
 *
 * Two things are not a level: a doubt about reading one word of a name («(الحسین؟)») stays in the name, and an
 * estimate («قرن 12», «در عصر مؤلف») is the date's range, not a doubt (the user's decision, 19 Dec 2026).
 */
final class Certainty
{
    public const CERTAIN = 'certain';

    public const PROBABLE = 'probable';

    public const DOUBTFUL = 'doubtful';

    /**
     * The levels and their names.
     *
     * @i18n
     */
    public const LEVELS = [
        self::CERTAIN => 'قطعی',
        self::PROBABLE => 'محتمل',
        self::DOUBTFUL => 'مشکوک',
    ];

    /** The cataloguer's hedge words and the level each says; any other hedge word is probable. */
    public const WORDS = [
        '؟' => self::DOUBTFUL,
        'شاید' => self::DOUBTFUL,
        'ممکن است' => self::DOUBTFUL,
        'یکی از چند انتساب' => self::DOUBTFUL,
        'محتملاً' => self::PROBABLE,
        'احتمالاً' => self::PROBABLE,
        'به احتمال' => self::PROBABLE,
        'به احتمال قوی' => self::PROBABLE,
        'ظاهراً' => self::PROBABLE,
        'گویا' => self::PROBABLE,
        'به نظر می‌رسد' => self::PROBABLE,
        'گمان می‌رود' => self::PROBABLE,
        'منسوب به' => self::PROBABLE,
    ];

    /**
     * The hedge words that may open a date, as a regex alternation, with and without the tanwin
     * («محتملاً», «محتملا»).
     */
    public const DATE_WORDS = 'محتملاً|محتملا|احتمالاً|احتمالا|ظاهراً|ظاهرا|گویا|شاید';

    /**
     * What may follow a hedge word of a date with no space between them: «محتملاًقرن12», «احتمالاً1250» (step 14.756).
     * A word needs its space otherwise («شایدی» is no hedge).
     */
    private const DATE_GLUE = '(?=\s|\)|$|\d|[۰-۹٠-٩]|قرن|سده|ق\s*\d|حدود|اوایل|اوائل|اواسط|اواخر|نیمه|در\s|از\s|عصر|زمان|نزدیک)';

    /** @var array<string, string>|null normalized word => level */
    private static ?array $normalized = null;

    /** The level a hedge word says; null when there is none. */
    public static function of(?string $hedge): ?string
    {
        $hedge = trim((string) $hedge);
        if ($hedge === '') {
            return null;
        }
        if (self::$normalized === null) {
            self::$normalized = [];
            foreach (self::WORDS as $word => $level) {
                self::$normalized[TextNormalizer::normalize($word)] = $level;
            }
        }

        return self::WORDS[$hedge] ?? self::$normalized[TextNormalizer::normalize($hedge)] ?? self::PROBABLE;
    }

    /**
     * The hedge of a date's text: a hedge word at its start, after a space or in a bracket («(احتمالاً)»), else «؟»
     * anywhere in it; null when it has none.
     */
    public static function dateHedge(string $text): ?string
    {
        if (preg_match('/(?:^|\s|\()(' . self::DATE_WORDS . ')' . self::DATE_GLUE . '/u', $text, $m)) {
            return $m[1];
        }

        return str_contains($text, '؟') ? '؟' : null;
    }
}
