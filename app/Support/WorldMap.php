<?php

namespace App\Support;

/** The map of the visit stats (step 14.875): SVG paths by country code, made by scripts/dev/world-map */
final class WorldMap
{
    /** Where each step of the colour begins, in views */
    public const STEPS = [1, 10, 50, 200, 1000];

    /** @return array{width: int, height: int, countries: array<string, string>, dots: array<string, array{float, float}>} */
    public static function shapes(): array
    {
        return json_decode((string) file_get_contents(resource_path('data/world-map.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Whether a country has a place on the map */
    public static function has(string $code): bool
    {
        static $known;
        $known ??= (fn ($map) => $map['countries'] + $map['dots'])(self::shapes());

        return $code !== '' && isset($known[$code]);
    }
}
