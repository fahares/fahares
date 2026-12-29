<?php

namespace App\Support;

use App\Models\SiteSetting;

/**
 * How the site names and introduces itself: its name, the title beside the name, the one-sentence introduction (step
 * 14.874), its logo, the picture of a shared link, and the ways to reach it (step 14.879). Every page, email and
 * structured-data block reads them from here.
 *
 * All but the name are set in the panel («هویت سایت», SiteIdentityController) and kept in site_settings under
 * «site.*», a text of another language under «site.tagline@ar»; the constants, lang/ar.json, config/contact.php and
 * public/images/brand are the defaults of what the panel leaves empty. What cannot read a setting does not follow the
 * panel: docker/down/index.html, errors/plain (it must work without the database), public/llms.txt and README.md.
 */
class SiteIdentity
{
    // @i18n
    public const NAME = 'فهارس';

    // @i18n
    public const TAGLINE = 'پایگاه جامع نسخه‌های خطی';

    // @i18n
    public const INTRODUCTION = 'فهارس، پایگاه جامع نسخه‌های خطی جهان اسلام است: شناسنامۀ آثار، نسخه‌ها، پدیدآوران، کاتبان و کتابخانه‌ها، بر پایۀ فهرست‌های نسخه‌های خطی و کتاب‌شناسی‌ها، با ارجاع هر داده به مأخذ آن.';

    /** The sizes an uploaded logo is kept in; each has its public/images/brand/shamseh-<size>.png too. */
    public const LOGO_SIZES = [32, 64, 180, 192, 256, 512];

    public static function name(): string
    {
        return __(self::NAME);
    }

    public static function tagline(): string
    {
        return self::written('tagline') ?? __(self::TAGLINE);
    }

    /** The name with the title, for the home page and any page that gives no title of its own. */
    public static function title(): string
    {
        return self::name().' | '.self::tagline();
    }

    /** The introduction written in the panel, or the default one with the title of now in it. */
    public static function introduction(): string
    {
        return self::written('introduction') ?? str_replace(__(self::TAGLINE), self::tagline(), __(self::INTRODUCTION));
    }

    public static function email(): string
    {
        return self::stored('email') ?? (string) config('contact.email');
    }

    /** @return array<int, array{number: string, label: string, whatsapp: bool, telegram: bool, eitaa: ?string}> */
    public static function phones(): array
    {
        $stored = json_decode((string) self::stored('phones'), true);

        return is_array($stored) && $stored ? $stored : config('contact.phones', []);
    }

    /** The address of the logo as a square PNG of one of LOGO_SIZES. */
    public static function logo(int $size): string
    {
        $folder = self::stored('logo');

        return $folder ? asset("storage/{$folder}/{$size}.png") : VersionedAsset::url("images/brand/shamseh-{$size}.png");
    }

    public static function hasOwnLogo(): bool
    {
        return self::stored('logo') !== null;
    }

    /** The picture messengers and social networks show for a link to the site, 1200×630. */
    public static function shareImage(): string
    {
        $path = self::stored('share_image');

        return $path ? asset("storage/{$path}") : VersionedAsset::url('images/brand/og-image.jpg');
    }

    /** What the panel holds for one of «site.*», or null when it is left to the default. */
    public static function stored(string $key): ?string
    {
        $value = SiteSetting::get("site.{$key}");

        return filled($value) ? $value : null;
    }

    /** The text written in the panel for the page's language; another language's never falls to the Persian one. */
    private static function written(string $key): ?string
    {
        return app()->getLocale() === config('locales.default') ? self::stored($key) : SiteSetting::localized("site.{$key}");
    }
}
