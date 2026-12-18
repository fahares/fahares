<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Which language a visitor is likely to want (docs/plans/i18n-arabic.md, section 4.3; step 14.641). The address
 * always rules: a page under /ar is Arabic whatever the browser says. Then comes what the visitor chose (the «locale»
 * cookie, set by the language switch and by the suggestion bar, kept a year), then a guess: the first of the site's
 * languages the browser asks for (Accept-Language), and only if it names none, the country. A guess moves no one off a
 * page they asked for: it sends a visitor on from the home page alone, and elsewhere it shows a bar that offers the
 * other language. Crawlers are never guessed for: they send no Accept-Language and see the page of the address.
 */
final class LocaleGuess
{
    /** Set in the browser, so it is not one of the encrypted cookies (bootstrap/app.php) */
    public const COOKIE = 'locale';

    /** The language the visitor chose, if it is still open to everyone */
    public static function chosen(Request $request): ?string
    {
        $code = $request->cookies->get(self::COOKIE);

        return is_string($code) && in_array($code, Locales::publicCodes(), true) ? $code : null;
    }

    /** The first of the site's public languages among the browser's, by its weights; null when it names none */
    public static function browser(Request $request): ?string
    {
        $public = Locales::publicCodes();
        foreach ($request->getLanguages() as $language) {
            $code = strtolower(substr($language, 0, 2));
            if (in_array($code, $public, true)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * The language of the visitor's country, known only while Cloudflare proxies the site (its CF-IPCountry header,
     * taken when CloudflareClientIp found the request to come from Cloudflare). It only ever shows the bar.
     */
    public static function country(Request $request): ?string
    {
        $country = strtoupper((string) $request->headers->get('CF-IPCountry'));
        if ($country === '' || ! $request->attributes->get('via_cloudflare')) {
            return null;
        }
        foreach (Locales::publicCodes() as $code) {
            if (in_array($country, Locales::get($code)['countries'] ?? [], true)) {
                return $code;
            }
        }

        return null;
    }

    /** A page a person opened in a browser, of a site with more than one public language */
    private static function applies(Request $request): bool
    {
        return $request->isMethod('GET')
            && count(Locales::publicCodes()) > 1
            && ! $request->ajax() && ! $request->expectsJson()
            && trim((string) $request->headers->get('Accept-Language')) !== ''
            && Visitors::isPerson($request)
            && Locales::hasCopies($request);
    }

    /**
     * The language the bare home address (fahares.net/) goes to, when the default language has a prefix of its own
     * (step 14.719): the one the visitor chose, or the first their browser asks for, or else the site's root
     * language. A crawler, which names no language, always gets the root one.
     */
    public static function root(Request $request): string
    {
        $person = trim((string) $request->headers->get('Accept-Language')) !== '' && Visitors::isPerson($request);

        return ($person ? self::chosen($request) ?? self::browser($request) : null) ?? Locales::root();
    }

    /**
     * Where the home page of the default language sends a visitor who came from outside the site: the home page of
     * the language they chose, or else of the one their browser asks for. Null for everyone else.
     */
    public static function redirect(Request $request): ?string
    {
        $page = Locales::ofRoute($request->route());
        // with a prefix of its own the default language's home page is an address like any other: the bare one guesses
        if (Locales::prefix(config('locales.default')) !== null) {
            return null;
        }
        if ($page !== config('locales.default') || Locales::routeName($request->route()) !== 'home' || ! self::applies($request)) {
            return null;
        }
        // a click inside the site (the logo on an Arabic page, the language switch) is a choice of this page
        $from = parse_url((string) $request->headers->get('referer'), PHP_URL_HOST);
        if (is_string($from) && strcasecmp($from, $request->getHost()) === 0) {
            return null;
        }
        $wanted = self::chosen($request) ?? self::browser($request);

        return $wanted !== null && $wanted !== $page ? Locales::route($wanted, 'home') : null;
    }

    /** The language the bar offers on this page: none once the visitor chose, or when the guess is the page's own */
    public static function suggestion(Request $request): ?string
    {
        if (! self::applies($request) || $request->cookies->has(self::COOKIE)) {
            return null;
        }
        $wanted = self::browser($request) ?? self::country($request);

        return $wanted !== null && $wanted !== app()->getLocale() ? $wanted : null;
    }
}
