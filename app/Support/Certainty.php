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

    /**
     * The same levels as a suggestion offers them (backlog item 18, step 14.773): «certain» is said as «without doubt»,
     * since the site never calls a value certain in its public pages (the user's decision on question 4)
     *
     * @i18n
     */
    public const CHOICES = [
        self::CERTAIN => 'بی‌تردید',
        self::PROBABLE => 'محتمل',
        self::DOUBTFUL => 'مشکوک',
    ];

    /** A suggestion field for the level of a value: one of CHOICES, stored as its key; emptied, the level is none */
    public static function field(): array
    {
        return ['input' => 'choice', 'options' => array_values(self::CHOICES), 'codes' => self::CHOICES, 'certainty' => true];
    }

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

    /** Is the level one of doubt (probable or doubtful), not given plainly or marked certain by a reviewer? */
    public static function isHedged(?string $level): bool
    {
        return $level === self::PROBABLE || $level === self::DOUBTFUL;
    }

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

    /**
     * The hedge words that may open a name (a scribe, a patron) or a place, as a regex alternation; the longer first.
     */
    public const NAME_WORDS = 'به احتمال قوی|به احتمال|منسوب به|محتملاً|محتملا|احتمالاً|احتمالا|ظاهراً|ظاهرا|گویا|شاید';

    /**
     * A name and the hedge word that opens it: «محتملاً محمد بن شیخ علی» is [«محمد بن شیخ علی», «محتملاً»] (step
     * 14.766). Only a word at the start, followed by a space and more text, is a hedge: a «؟» in or after a name is
     * most often a doubt about reading it («(الحسین؟)», «نجاری (؟)») and stays in the name.
     *
     * @return array{0: ?string, 1: ?string} the name without the word, and the word; the name as it is and null when it has none
     */
    public static function splitName(?string $name): array
    {
        if ($name !== null && preg_match('/^\s*(' . self::NAME_WORDS . ')\s+(\S.*)$/us', $name, $m)) {
            return [trim($m[2]), $m[1]];
        }

        return [$name, null];
    }

    /**
     * The hedge of a place of copying, which keeps its text (step 14.766): a word at its start («احتمالاً اصفهان»), a
     * hedge in brackets at its end («ترکیه (؟)», «تهران (احتمالا)»), or a «؟» that ends it; null when it has none.
     */
    public static function placeHedge(?string $place): ?string
    {
        $place = trim((string) $place);
        if ($place === '') {
            return null;
        }
        if (preg_match('/^(' . self::NAME_WORDS . ')\s/u', $place, $m)) {
            return $m[1];
        }
        if (preg_match('/\(\s*(' . self::NAME_WORDS . '|؟)\s*\)$/u', $place, $m)) {
            return $m[1];
        }

        return preg_match('/\s؟$/u', $place) ? '؟' : null;
    }

    /** The hedge word a note is and nothing else («گویا», «احتمالاً»), else null: such a note is the row's hedge (step 14.766). */
    public static function onlyHedge(?string $note): ?string
    {
        $note = preg_replace('/^[\s()،.]+|[\s()،.]+$/u', '', (string) $note);
        if ($note === '') {
            return null;
        }

        return preg_match('/^(?:' . self::NAME_WORDS . '|؟)$/u', $note) ? $note : null;
    }

    /**
     * The mark of a doubtful value on a public page (<x-certainty>, step 14.766): on a Persian page the cataloguer's
     * own word in brackets, on a page of another language the level's name, with the word in the title; an empty string
     * for a value given without doubt, since the site never calls its data «certain» (the user's decision, step 14.750).
     */
    public static function mark(?string $level, ?string $hedge = null, ?string $title = null, string $class = ''): string
    {
        $level = $level ?: ($hedge !== null && trim($hedge) !== '' ? self::of($hedge) : null);
        if ($level === null || $level === self::CERTAIN) {
            return '';
        }
        $persian = app()->getLocale() === config('locales.default');
        $hedge = trim((string) $hedge);
        $text = match (true) {
            $persian && $hedge !== '' => $hedge,
            $level === self::DOUBTFUL => $persian ? '؟' : __('مشکوک'),
            default => __('محتملاً'),
        };
        $tip = ($title ?? __('به تردید فهرست‌نگار')) . (! $persian && $hedge !== '' ? ' (' . $hedge . ')' : '');

        return '<span class="' . e(trim('font-normal text-muted text-[0.9em] ' . $class)) . '" title="' . e($tip) . '" data-certainty="' . e($level) . '">(' . e($text) . ')</span>';
    }
}
