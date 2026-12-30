<?php

namespace App\Statements\Checks;

/** The checks of each property, by the property's key in the registry. */
final class Checks
{
    /** @var array<string, list<class-string<Check>>> */
    public const FOR = [
        'scribe' => [AbsentAndNamed::class, BareNameBesidePerson::class, ScribeOutsideCopyDate::class, ScribeCopiesFarApart::class,
            AutographNotByAuthor::class],
    ];

    /** @return list<Check> */
    public static function of(string $property): array
    {
        return array_map(fn (string $class) => new $class(), self::FOR[$property] ?? []);
    }
}
