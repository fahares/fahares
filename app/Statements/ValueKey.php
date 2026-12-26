<?php

namespace App\Statements;

use App\Helpers\TextNormalizer;

/**
 * The normal form of a value and its qualifiers (docs/plans/statement-model.md, section 5.3): attestations with one
 * key stand behind one statement, and the same value cannot become two statements. The key is deliberately strict:
 * it folds only spelling (letters, marks, spaces), never meaning. What may be one fact but is written differently is
 * `Comparison::Compatible`, and stays two statements.
 */
final class ValueKey
{
    /** The key of «the source says there is none». */
    public const ABSENT = 'absent';

    /** The key of «and others, not named». */
    public const OTHERS = 'others';

    /** A key is stored in 190 characters; a longer one keeps its start and ends in a hash of the whole. */
    private const LIMIT = 190;

    /**
     * Qualifiers that say where a value stands (`order`) or by what word the source pointed at it (`named_as`: «کاتب =
     * مؤلف»), not what it is: they are not part of the claim, and they stay on the attestation.
     */
    public const NOT_IN_KEY = ['order', 'named_as'];

    /**
     * @param  array<string, string|int|null>  $qualifiers  by qualifier name, each already in its normal form
     */
    public static function of(Value $value, array $qualifiers = []): string
    {
        $key = match ($value->type) {
            ValueType::Entity => 'e:' . $value->entityId,
            ValueType::EntityOrName => $value->isOthers() ? self::OTHERS : ($value->entityId ? 'e:' . $value->entityId : 'n:' . NameForm::key((string) $value->text)),
            ValueType::ShortText, ValueType::LongText => 't:' . self::text((string) $value->text),
            ValueType::Term => 'w:' . self::text((string) $value->term),
            ValueType::Number => '#:' . self::number($value->number),
            ValueType::DateSpan => 'd:' . implode(',', [$value->date?->from, $value->date?->to, $value->date?->startTo,
                $value->date?->endFrom, $value->date?->kind]),
            ValueType::Flag => 'flag',
            ValueType::Structured => 'j:' . sha1(json_encode(self::sorted($value->json ?? []), JSON_UNESCAPED_UNICODE)),
        };

        $qualifiers = array_filter(array_diff_key($qualifiers, array_flip(self::NOT_IN_KEY)), fn ($v) => $v !== null && $v !== '');
        ksort($qualifiers);
        foreach ($qualifiers as $name => $qualifier) {
            $key .= "|{$name}=" . self::text((string) $qualifier);
        }

        return mb_strlen($key) <= self::LIMIT ? $key : mb_substr($key, 0, self::LIMIT - 41) . ':' . sha1($key);
    }

    private static function text(string $text): string
    {
        return TextNormalizer::normalize($text);
    }

    private static function number(int|float|string|null $number): string
    {
        $number = (string) $number;

        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    private static function sorted(array $json): array
    {
        if (! array_is_list($json)) {
            ksort($json);
        }

        return array_map(fn ($v) => is_array($v) ? self::sorted($v) : $v, $json);
    }
}
