<?php

namespace App\Support;

use App\Routing\LocalizedRoute;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/**
 * The languages of the public site (config/locales.php, backlog item 138). The default language keeps the addresses
 * the site always had; every other language has a copy of each public route under its prefix, made here from the
 * routes of routes/web.php, so a route added there is in every language at once.
 */
class Locales
{
    /** @return array<string, array> the languages that have addresses now: status beta or public */
    public static function active(): array
    {
        return array_filter(config('locales.supported', []), fn ($l) => ($l['status'] ?? 'off') !== 'off');
    }

    public static function get(?string $code = null): array
    {
        $all = config('locales.supported', []);

        return $all[$code ?? app()->getLocale()] ?? $all[config('locales.default')];
    }

    /** The address prefix of a language (the current one if none is named); null for the default language */
    public static function prefix(?string $code = null): ?string
    {
        return self::get($code)['prefix'] ?? null;
    }

    public static function isPublic(?string $code = null): bool
    {
        return (self::get($code)['status'] ?? 'off') === 'public';
    }

    /** The language of a route: that of its prefix, or the default */
    public static function ofRoute(?Route $route): string
    {
        return $route instanceof LocalizedRoute ? $route->locale : config('locales.default');
    }

    /** A route's name without its language: «works.show» for «ar.works.show» */
    public static function routeName(?Route $route): ?string
    {
        return $route instanceof LocalizedRoute ? $route->baseName : $route?->getName();
    }

    /** The request's path without its language prefix: «works/12» for «ar/works/12» */
    public static function path(Request $request): string
    {
        $path = $request->decodedPath();
        foreach (self::active() as $locale) {
            $prefix = $locale['prefix'] ?? null;
            if ($prefix !== null && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
                return ltrim(substr($path, strlen($prefix)), '/') ?: '/';
            }
        }

        return $path;
    }

    /** The address of a named route in another language, e.g. for a language switch, hreflang or a sitemap */
    public static function route(string $code, string $name, mixed $parameters = [], bool $absolute = true): string
    {
        $was = app()->getLocale();
        app()->setLocale($code);
        try {
            return route($name, $parameters, $absolute);
        } finally {
            app()->setLocale($was);
        }
    }

    /** Adds, for every active language with a prefix, a copy of each public route. Called once the routes are loaded. */
    public static function localizeRoutes(Router $router): void
    {
        $routes = $router->getRoutes();
        $public = array_filter($routes->getRoutes(), fn (Route $route) => self::localizable($route));
        foreach (self::active() as $code => $locale) {
            if (($locale['prefix'] ?? null) === null) {
                continue;
            }
            foreach ($public as $route) {
                $routes->add(LocalizedRoute::from($route, $code, $locale['prefix']));
            }
        }
    }

    private static function localizable(Route $route): bool
    {
        return $route->getName() !== null
            && ! $route instanceof LocalizedRoute
            && in_array('web', $route->middleware(), true)
            && ! in_array('signed', $route->middleware(), true)
            && ! Str::is(config('locales.unlocalized', []), $route->uri());
    }
}
