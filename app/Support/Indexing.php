<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * What search engines may index (backlog item 72, step 14.107). Record pages are indexed under one address each, the
 * canonical one; private, account and form pages say noindex in a header, and public/robots.txt keeps crawlers off
 * the same paths. robots.txt and the header are guidance for crawlers, not protection: that is the middleware's job.
 */
class Indexing
{
    /** Paths with nothing to index: admin, account, sign-in, forms, internal JSON and files (patterns of Request::is). */
    public const PRIVATE_PATHS = [
        'admin', 'admin/*',
        'my', 'my/*', 'settings', 'settings/*', 'account/*', 'notifications', 'notifications/*',
        'login', 'register', 'forgot-password', 'reset-password', 'reset-password/*', 'email/*', 'auth/*',
        'contribute/*', 'notes/*', 'messages/*', 'api/*', 'search/export', 'search/export/*', 'insights/lookup', 'stacks/*',
    ];

    public static function isPrivate(Request $request): bool
    {
        // the same paths under a language prefix (/ar/login) are as private
        return \Illuminate\Support\Str::is(self::PRIVATE_PATHS, Locales::path($request));
    }

    /** Route names of the pages of a work, whose language decides whether a language indexes them */
    private const WORK_ROUTES = ['works.show'];

    /** @var array<string, bool> «language|work id» => is the work written in the language that language indexes */
    private static array $workIn = [];

    /**
     * Is this page of this language one that search engines are asked to index (config locales.*.index, step 14.641)?
     * Every page of a language without that entry is; of another one, its main pages and the works written in its
     * language. A page that says noindex itself (a search, a compared pair) is not asked here.
     */
    public static function inLanguage(string $code, ?Request $request = null): bool
    {
        $rule = Locales::get($code)['index'] ?? null;
        if ($rule === null) {
            return true;
        }
        $route = ($request ?? request())->route();
        $name = Locales::routeName($route);
        if ($name === null) {
            return false;
        }
        if (in_array($name, $rule['routes'] ?? [], true)) {
            return true;
        }
        if (in_array($name, self::WORK_ROUTES, true) && ($rule['work_language'] ?? null)) {
            return self::workIn($code, (int) $route->parameter('id'));
        }

        return false;
    }

    private static function workIn(string $code, int $id): bool
    {
        return self::$workIn["$code|$id"] ??= $id > 0 && \Illuminate\Support\Facades\DB::table('language_work')
            ->join('languages', 'languages.id', '=', 'language_work.language_id')
            ->where('language_work.work_id', $id)
            ->where('languages.name', Locales::get($code)['index']['work_language'])
            ->exists();
    }

    /** Forgets what was read of the works' languages (a long-running process, the tests) */
    public static function forget(): void
    {
        self::$workIn = [];
    }

    /**
     * The hreflang group of this page: language => address, with «x-default» for the language of the bare address, of the public
     * languages that index it. Empty unless at least two do: a page that only one language indexes has no group, and
     * a noindex page is in none.
     *
     * @return array<string, string>
     */
    public static function hreflangs(?Request $request = null): array
    {
        $request ??= request();
        $codes = Locales::publicCodes();
        if (count($codes) < 2 || self::isPrivate($request)) {
            return [];
        }
        $codes = array_values(array_filter($codes, fn ($code) => self::inLanguage($code, $request)));
        $urls = Locales::alternates($codes, $request);
        if (count($urls) < 2 || ! isset($urls[app()->getLocale()])) {
            return [];
        }
        $group = [];
        foreach ($urls as $code => $url) {
            $group[Locales::get($code)['hreflang']] = $url;
        }
        // the language the bare address goes to when the visitor's is not known (step 14.719), if it indexes the page
        $root = $urls[Locales::root()] ?? $urls[config('locales.default')] ?? null;
        if ($root !== null) {
            $group['x-default'] = $root;
        }

        return $group;
    }

    /**
     * The address a page is indexed under: the site's own host and the path, without the query string, so the sorted,
     * paged and filtered copies of a page point at the page itself. A record page reaches this only at its canonical
     * route key, since every other address of it (an old slug, a short link, a merged record) is a 301 to that key.
     */
    public static function canonical(?Request $request = null): string
    {
        $request ??= request();
        $segments = array_map(fn ($s) => rawurlencode(rawurldecode($s)), explode('/', $request->getPathInfo()));

        return rtrim((string) config('app.url'), '/') . implode('/', $segments);
    }
}
