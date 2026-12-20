<?php

namespace App\Statements;

/**
 * The comparison rule of a property whose value is a name that may have been recognised as an entity: a scribe, an
 * owner, a patron (docs/plans/statement-model.md, section 5.1; step 14.792).
 *
 *   two entities          the same one: Same; two of them: Incompatible
 *   two bare names        as NameForm reads them
 *   a name and an entity  Compatible when the name is one of the entity's names, or a wording of one; else
 *                         Incompatible. Never Same: that the name is this entity is our link, and a link is made by
 *                         identification, not by comparison.
 */
final class EntityOrNameRule
{
    /**
     * @param  list<string>  $namesOfA  the names and other names of a's entity, when it has one
     * @param  list<string>  $namesOfB
     */
    public static function compare(Value $a, Value $b, array $namesOfA = [], array $namesOfB = []): Comparison
    {
        if ($a->entityId && $b->entityId) {
            return $a->entityId === $b->entityId ? Comparison::Same : Comparison::Incompatible;
        }
        if (! $a->entityId && ! $b->entityId) {
            return NameForm::compare((string) $a->text, (string) $b->text);
        }
        [$name, $names] = $a->entityId ? [(string) $b->text, $namesOfA] : [(string) $a->text, $namesOfB];
        // the entity's own wording in its attestation is one of its names too
        $names[] = (string) ($a->entityId ? $a->text : $b->text);

        foreach (array_filter($names) as $known) {
            if (NameForm::compare($name, $known) !== Comparison::Incompatible) {
                return Comparison::Compatible;
            }
        }

        return Comparison::Incompatible;
    }
}
