<?php

namespace App\Routing;

use Illuminate\Routing\Route;
use Illuminate\Support\Str;

/**
 * The copy of a public route under a language prefix (/ar/works/{id} for works.show; App\Support\Locales). It is
 * registered as «ar.works.show», but answers to routeIs('works.show') too, so a template that asks which page this is
 * needs no change.
 */
class LocalizedRoute extends Route
{
    public string $locale;

    public string $baseName;

    public static function from(Route $route, string $locale, string $prefix): static
    {
        $copy = new static($route->methods(), $route->uri(), []);
        // every property, protected ones included: this class is in Route's family
        foreach (get_object_vars($route) as $property => $value) {
            $copy->{$property} = $value;
        }
        $copy->compiled = null;
        $copy->locale = $locale;
        $copy->baseName = (string) $route->getName();
        $copy->setUri(trim($prefix . '/' . trim($route->uri(), '/'), '/'));
        $copy->action['as'] = $prefix . '.' . $copy->baseName;

        return $copy;
    }

    public function named(...$patterns)
    {
        return parent::named(...$patterns) || array_any($patterns, fn ($pattern) => Str::is($pattern, $this->baseName));
    }
}
