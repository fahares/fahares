<?php

namespace App\Statements;

use App\Support\DateSpan;

/**
 * The value of an attestation or a statement, as its typed columns (docs/plans/statement-model.md, section 5.3).
 * A value is only what was said: the link from a name to a person is not part of what the source wrote, so a name
 * read from a source has no entity until someone or something recognises it.
 */
final class Value
{
    private function __construct(
        public readonly ValueType $type,
        public readonly ?int $entityId = null,
        public readonly ?string $text = null,
        public readonly ?string $term = null,
        public readonly int|float|string|null $number = null,
        public readonly ?DateSpan $date = null,
        public readonly ?array $json = null,
        public readonly ?string $lang = null,
    ) {
    }

    public static function entity(int $entityId): self
    {
        return new self(ValueType::Entity, entityId: $entityId);
    }

    /** A name as written, and the entity it was recognised as, if it was. */
    public static function name(string $name, ?int $entityId = null, ?string $lang = null): self
    {
        return new self(ValueType::EntityOrName, entityId: $entityId, text: self::clean($name), lang: $lang);
    }

    /** «And others»: scribes the source says there are and does not name (the user's decision, 5 Dey 1405). */
    public const OTHERS = 'others';

    /** The unnamed others beside the names of a property whose value is a name. */
    public static function others(): self
    {
        return new self(ValueType::EntityOrName, term: self::OTHERS);
    }

    public function isOthers(): bool
    {
        return $this->type === ValueType::EntityOrName && $this->term === self::OTHERS;
    }

    public static function text(string $text, ?string $lang = null): self
    {
        return new self(ValueType::ShortText, text: self::clean($text), lang: $lang);
    }

    public static function term(string $term): self
    {
        return new self(ValueType::Term, term: trim($term));
    }

    public static function number(int|float|string $number): self
    {
        return new self(ValueType::Number, number: $number);
    }

    public static function date(DateSpan $date): self
    {
        return new self(ValueType::DateSpan, date: $date);
    }

    public static function flag(): self
    {
        return new self(ValueType::Flag);
    }

    public static function structured(array $json): self
    {
        return new self(ValueType::Structured, json: $json);
    }

    /**
     * The value as the value columns of an attestation or a statement; every column is there, so a row that changes
     * its value leaves nothing of the old one behind.
     *
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        return [
            'value_entity_id' => $this->entityId,
            'value_text' => $this->text,
            'value_term' => $this->term,
            'value_number' => $this->number,
            'value_from' => $this->date?->from,
            'value_to' => $this->date?->to,
            'value_start_to' => $this->date?->startTo,
            'value_end_from' => $this->date?->endFrom,
            'value_kind' => $this->date?->kind,
            'value_json' => $this->json,
            'value_lang' => $this->lang,
        ];
    }

    /** The same value, recognised as this entity (or as none). */
    public function withEntity(?int $entityId): self
    {
        return new self($this->type, $entityId, $this->text, $this->term, $this->number, $this->date, $this->json, $this->lang);
    }

    private static function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
