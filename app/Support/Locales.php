<?php

namespace App\Support;

use App\Routing\LocalizedRoute;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/**
 * The languages of the public site (config/locales.php, backlog item 138). Every language with a prefix has a copy
 * of each public route under it, made here from the routes of routes/web.php, so a route added there is in every
 * language at once. Since step 14.719 the default language has a prefix too (/fa), and the routes of routes/web.php
 * themselves are only the old addresses, which move on to it.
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

    /**
     * The language of the bare home address for a visitor whose language is not known, and the «x-default» of the
     * hreflang groups (config locales.root, step 14.719): the default language while that one is not public.
     */
    public static function root(): string
    {
        $code = (string) config('locales.root');

        return in_array($code, self::publicCodes(), true) ? $code : config('locales.default');
    }

    /**
     * Is this the address a page had before the default language got a prefix (/works/12, now /fa/works/12)? Such a
     * GET moves on to the prefixed one (SetLocale); a form posted to it is still answered, in the default language.
     */
    public static function isBare(?Route $route): bool
    {
        return $route !== null && self::prefix(config('locales.default')) !== null && self::localizable($route);
    }

    public static function isPublic(?string $code = null): bool
    {
        return (self::get($code)['status'] ?? 'off') === 'public';
    }

    /** @return string[] the codes of the languages open to everyone */
    public static function publicCodes(): array
    {
        return array_keys(array_filter(self::active(), fn ($l) => ($l['status'] ?? 'off') === 'public'));
    }

    /**
     * @return string[] the languages this visitor may open, for the language switch: the public ones, and a beta one
     *                  for staff and those who came with the preview key (as SetLocale lets them in)
     */
    public static function visible(?Request $request = null): array
    {
        $request ??= request();
        $preview = $request->user()?->canAccessAdmin() || ($request->hasSession() && $request->session()->get('locale_preview'));

        return array_keys(array_filter(self::active(), fn ($l) => ($l['status'] ?? 'off') === 'public' || $preview));
    }

    /** Has the page of this request a copy in every language? Not the panel, a file, a short link or an error page. */
    public static function hasCopies(?Request $request = null): bool
    {
        $route = ($request ?? request())->route();
        $name = self::routeName($route);
        if ($name === null) {
            return false;
        }
        foreach (self::active() as $locale) {
            if (($locale['prefix'] ?? null) !== null) {
                return app('router')->getRoutes()->getByName($locale['prefix'] . '.' . $name) !== null;
            }
        }

        return false;
    }

    /**
     * The address of this request's page in another language: the same path under that language's prefix, on the
     * site's own host and without the query string (as Indexing::canonical), or with it for a language switch.
     */
    public static function url(string $code, ?Request $request = null, bool $query = false): string
    {
        $request ??= request();
        $path = trim(self::path($request), '/');
        $prefix = self::prefix($code);
        $segments = array_map(fn ($s) => rawurlencode($s), array_filter([$prefix, ...explode('/', $path)], fn ($s) => $s !== null && $s !== ''));
        $url = rtrim((string) config('app.url'), '/') . '/' . implode('/', $segments);
        $string = $query ? (string) $request->getQueryString() : '';

        return ($segments ? $url : rtrim($url, '/')) . ($string !== '' ? '?' . $string : '');
    }

    /**
     * @return array<string, string> language => the address of this page in it, for the languages in $codes. A page
     *         that names its own versions (a post, each language of which is a row of its own: «localeAlternates»,
     *         shared by its controller) has only those.
     */
    public static function alternates(array $codes, ?Request $request = null, bool $query = false): array
    {
        $request ??= request();
        if (! self::hasCopies($request)) {
            return [];
        }
        $own = view()->shared('localeAlternates');
        $urls = [];
        foreach ($codes as $code) {
            if (is_array($own)) {
                if (isset($own[$code])) {
                    $urls[$code] = $own[$code];
                }
            } else {
                $urls[$code] = self::url($code, $request, $query);
            }
        }

        return $urls;
    }

    /** The language of a route: that of its prefix, or the default */
    public static function ofRoute(?Route $route): string
    {
        return $route instanceof LocalizedRoute ? $route->locale : config('locales.default');
    }

    /** A route's name without its language: «works.show» for «ar.works.show» */
    /**
     * Sets the language of a page no route matched, which ran no middleware, from its prefix (/ar/…): an error page's
     * own sentences are read before its frame (step 14.747).
     */
    public static function ofUnmatchedAddress(Request $request): void
    {
        if ($request->route() !== null || ($prefix = $request->segment(1)) === null) {
            return;
        }
        foreach (self::publicCodes() as $code) {
            if (self::prefix($code) === $prefix) {
                app()->setLocale($code);
            }
        }
    }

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

    /**
     * The address of a path of the site in the page's language (/my/desk/notes is /fa/my/desk/notes), for an address a
     * script adds an id to and so cannot take from route().
     */
    public static function to(string $path): string
    {
        $prefix = self::prefix();

        return url(($prefix !== null ? '/' . $prefix : '') . '/' . ltrim($path, '/'));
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

    /** Runs $do with the application in another language (texts and the addresses route() makes), then goes back. */
    public static function in(string $code, callable $do): mixed
    {
        $was = app()->getLocale();
        app()->setLocale($code);
        try {
            return $do();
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
