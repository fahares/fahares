<?php

namespace App\Support;

/**
 * The groups of the referring domains on «آمار بازدید» (step 14.471). A referrer is kept as its domain only
 * (PageViews::referrerOf); an Android app that opens a link sends its package name instead (android-app://com.whatsapp/),
 * which is named here for people to read.
 */
final class Referrers
{
    public const GROUPS = [
        'google' => 'جست‌وجوی Google',
        'engines' => 'جست‌وجوگرهای دیگر',
        'messaging' => 'ایمیل و پیام‌رسان',
        'sites' => 'سایت‌های دیگر',
        'direct' => 'مستقیم (بی ارجاع‌دهنده)',
    ];

    /** Google's search pages and its search app; other Google hosts (Gmail, Docs, Translate) are not a search */
    private const GOOGLE_SEARCH = '~^((www\.|scholar\.)?google\.[a-z]{2,3}(\.[a-z]{2})?|com\.google\.android\.googlequicksearchbox)$~';

    /** Search engines besides Google */
    private const SEARCH_ENGINES = '~(^|\.)(bing|yandex|duckduckgo|yahoo|ecosia|baidu|qwant|startpage|brave)\.[a-z.]+$~';

    /** Sign-in pages that send the reader back to the site: a step inside it, not a way in */
    private const SIGN_IN = ['accounts.google.com', 'accounts.youtube.com'];

    /** Mail and messengers, as web hosts and Android packages, with the name shown for them */
    private const MESSAGING = [
        'mail.google.com' => 'Gmail',
        'com.google.android.gm' => 'Gmail (برنامه)',
        'outlook.live.com' => 'Outlook',
        'outlook.office.com' => 'Outlook',
        'outlook.office365.com' => 'Outlook',
        'com.microsoft.office.outlook' => 'Outlook (برنامه)',
        'mail.yahoo.com' => 'Yahoo Mail',
        'com.yahoo.mobile.client.android.mail' => 'Yahoo Mail (برنامه)',
        'mail.yandex.ru' => 'Yandex Mail',
        'org.telegram.messenger' => 'تلگرام (برنامه)',
        'org.telegram.messenger.web' => 'تلگرام (برنامه)',
        'org.thunderdog.challegram' => 'Telegram X (برنامه)',
        'web.telegram.org' => 'تلگرام وب',
        't.me' => 'تلگرام (t.me)',
        'telegram.me' => 'تلگرام (t.me)',
        'com.whatsapp' => 'واتس‌اپ (برنامه)',
        'com.whatsapp.w4b' => 'واتس‌اپ (برنامه)',
        'web.whatsapp.com' => 'واتس‌اپ وب',
        'ir.eitaa.messenger' => 'ایتا (برنامه)',
        'web.eitaa.com' => 'ایتا وب',
        'eitaa.com' => 'ایتا',
        'ir.nasim' => 'بله (برنامه)',
        'web.bale.ai' => 'بله وب',
        'ble.ir' => 'بله',
        'mobi.mmdt.ottplus' => 'سروش (برنامه)',
        'web.splus.ir' => 'سروش وب',
        'ir.rubika.messenger' => 'روبیکا (برنامه)',
        'web.rubika.ir' => 'روبیکا وب',
        'app.rubika.ir' => 'روبیکا',
        'ir.gap.messenger' => 'گپ (برنامه)',
        'web.igap.net' => 'آی‌گپ وب',
        'net.igap' => 'آی‌گپ (برنامه)',
        'l.splus.ir' => 'سروش',
    ];

    /** Unofficial Telegram apps and other mail hosts, by pattern; [pattern, name] */
    private const MESSAGING_PATTERNS = [
        ['~^(org\.telegram\.|the\.best\.gram$|com\.xplus\.messenger$|org\.vidogram\.)~', 'تلگرام (برنامۀ غیررسمی)'],
        ['~^mail\.yahoo\.~', 'Yahoo Mail'],
    ];

    /** The site's own domain, sent by a click that came from another of its hosts (www.fahares.net) */
    private const SITE_HOSTS = ['fahares.net'];

    /** Other Android apps by their package */
    private const APPS = [
        'com.google.android.googlequicksearchbox' => 'برنامۀ Google',
        'com.android.chrome' => 'Chrome (برنامه)',
        'com.instagram.android' => 'اینستاگرام (برنامه)',
        'com.twitter.android' => 'X (برنامه)',
        'com.linkedin.android' => 'LinkedIn (برنامه)',
        'com.facebook.katana' => 'Facebook (برنامه)',
        'com.reddit.frontpage' => 'Reddit (برنامه)',
        'com.google.android.youtube' => 'YouTube (برنامه)',
        'com.slack' => 'Slack (برنامه)',
        'com.discord' => 'Discord (برنامه)',
    ];

    /** The group of a referring domain, «sign_in» for a return from signing in, «self» for the site */
    public static function group(string $host): string
    {
        return match (true) {
            $host === PageViews::SELF, in_array($host, self::SITE_HOSTS, true) => 'self',
            $host === '' => 'direct',
            in_array($host, self::SIGN_IN, true) => 'sign_in',
            self::messenger($host) !== null => 'messaging',
            (bool) preg_match(self::GOOGLE_SEARCH, $host) => 'google',
            (bool) preg_match(self::SEARCH_ENGINES, $host) => 'engines',
            default => 'sites',
        };
    }

    /** The name shown for a domain: an app's or a messenger's name, else the domain itself */
    public static function label(string $host): string
    {
        return self::messenger($host) ?? self::APPS[$host] ?? $host;
    }

    /** The name of a mail host or messenger, null when the domain is neither */
    private static function messenger(string $host): ?string
    {
        if (isset(self::MESSAGING[$host])) {
            return self::MESSAGING[$host];
        }
        foreach (self::MESSAGING_PATTERNS as [$pattern, $name]) {
            if (preg_match($pattern, $host)) {
                return $name;
            }
        }

        return null;
    }
}
