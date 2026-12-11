<?php

namespace App\Support\ArabicNames;

use App\Helpers\TextNormalizer;

/**
 * Whether an Arabic draft from a language model can be the Arabic of a Persian name (step 14.642): a model may skip a
 * line, answer for the row beside it, or leave a Persian letter. A draft that fails is not written; a person reads it.
 */
final class Check
{
    public const LIKENESS = 70.0;

    /** The reason the draft is refused, or null when it passes. */
    public static function refusal(string $persian, string $arabic): ?string
    {
        $arabic = trim($arabic);
        if ($arabic === '') {
            return 'empty';
        }
        if (preg_match('/[پچژگکی]/u', $arabic)) {
            return 'persian letter';
        }
        if (preg_match('/[^\p{Arabic}\s،\-]|[0-9۰-۹٠-٩]/u', $arabic)) {
            return 'not a name';
        }
        if (preg_match('/(^|\s)(در|از|براي|يا|كه|نيز|به)(\s|$)/u', $arabic)) {
            return 'persian word'; // a Persian sentence in Arabic letters is not an Arabic name
        }
        if (mb_substr_count($persian, '،') < mb_substr_count($arabic, '،')) {
            return 'commas';
        }
        $likeness = self::likeness($persian, $arabic);

        return $likeness < self::LIKENESS ? 'unlike (' . round($likeness) . ')' : null;
    }

    public static function likeness(string $persian, string $arabic): float
    {
        // A note in the Persian name («(فرزند مؤلف)», «برای …», a date) is rightly dropped from the Arabic one
        $bare = preg_replace(['/\([^)]*\)|\[[^\]]*\]|«[^»]*»/u', '/\s(برای|جهت|ساکن|تا حدود|از توابع|از محال)\s.*$/u', '/[0-9۰-۹٠-٩؟?]+\S*/u'], ' ', $persian);
        $best = 0.0;
        foreach (array_unique([$persian, $bare]) as $form) {
            similar_text(self::skeleton($form), self::skeleton($arabic), $percent);
            $best = max($best, $percent);
        }

        return $best;
    }

    /** The letters both spellings share: no article, no spaces, the Persian letters as their Arabic stand-ins. */
    public static function skeleton(string $name): string
    {
        $words = preg_split('/[\s،\-]+/u', TextNormalizer::normalize($name), -1, PREG_SPLIT_NO_EMPTY);
        $out = '';
        foreach ($words as $word) {
            if (in_array($word, ['پسر', 'فرزند', 'ولد', 'ابن', 'بن'], true)) {
                $word = 'بن';
            }
            $word = strtr($word, ['پ' => 'ب', 'چ' => 'ج', 'ژ' => 'ج', 'گ' => 'ک', 'غ' => 'ک', 'ج' => 'ک', 'ش' => 'ک', 'ء' => '', 'ت' => 'ه']);
            $word = preg_replace('/^ال(?=.{2})/u', '', $word);
            $out .= preg_replace('/[اویه]/u', '', $word);
        }

        return $out;
    }
}
