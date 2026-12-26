<?php

namespace App\Support;

/** The browser and the system a user agent names, for the visit stats (step 14.838); null when it names none known */
final class UserAgents
{
    /** Name => pattern, the more particular first: every Chromium browser also calls itself Chrome and Safari */
    private const BROWSERS = [
        'Edge' => '~Edg(e|A|iOS)?/~',
        'Opera' => '~OPR/|Opera|OPiOS/~',
        'Samsung Internet' => '~SamsungBrowser/~',
        'Yandex' => '~YaBrowser/~',
        'UC Browser' => '~UCBrowser/~',
        'Firefox' => '~Firefox/|FxiOS/~',
        'WebView' => '~; wv\)~',
        'Chrome' => '~Chrome/|CriOS/|Chromium/~',
        'Safari' => '~Version/[\d.]+.*Safari/~',
    ];

    private const SYSTEMS = [
        'Android' => '~Android~',
        'iOS' => '~iPhone|iPad|iPod~',
        'Windows' => '~Windows~',
        'ChromeOS' => '~CrOS~',
        'macOS' => '~Macintosh|Mac OS X~',
        'Linux' => '~Linux|X11~',
    ];

    public static function browser(string $agent): ?string
    {
        return self::first(self::BROWSERS, $agent);
    }

    public static function os(string $agent): ?string
    {
        return self::first(self::SYSTEMS, $agent);
    }

    private static function first(array $patterns, string $agent): ?string
    {
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $agent)) {
                return $name;
            }
        }

        return null;
    }
}
