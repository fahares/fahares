<?php

namespace App\Statements;

/**
 * The shapes a property's value can take (docs/plans/statement-model.md, section 5.3). The type says which of the
 * value columns of an attestation or a statement hold the value.
 */
enum ValueType: string
{
    /** Another entity: the work of a copy, a library. */
    case Entity = 'entity';

    /** A name that is always there, and the entity it was recognised as, when it was: a scribe. */
    case EntityOrName = 'entity_or_name';

    case ShortText = 'short_text';

    /** A row of `texts` (phase 1b): an incipit, a note. */
    case LongText = 'long_text';

    case Number = 'number';

    /** A date in the shape of App\Support\DateSpan. */
    case DateSpan = 'date_span';

    /** One word of a closed list: a script, a language. */
    case Term = 'term';

    /** No value: the stance of the attestation says it all («corrected», «the author's hand»). */
    case Flag = 'flag';

    /** A value with parts: the two sides of a page. */
    case Structured = 'structured';

    /** @return list<string> the value columns this type uses */
    public function columns(): array
    {
        return match ($this) {
            self::Entity => ['value_entity_id'],
            self::EntityOrName => ['value_entity_id', 'value_text'],
            self::ShortText => ['value_text'],
            self::LongText => ['value_text_id'],
            self::Number => ['value_number'],
            self::DateSpan => ['value_from', 'value_to', 'value_start_to', 'value_end_from', 'value_kind'],
            self::Term => ['value_term'],
            self::Flag => [],
            self::Structured => ['value_json'],
        };
    }
}
