<?php

namespace App\Support;

/**
 * How the site names and introduces itself (step 14.874): its name, the title beside the name, and the one-sentence
 * introduction. Every page, email and structured-data block reads them from here, so a change is made in this file and
 * in the Arabic of lang/ar.json. What cannot read PHP is changed by hand with them: docker/down/index.html (checked by
 * SiteIdentityTest), the picture public/images/brand/og-image.jpg, public/llms.txt and README.md. The title above the
 * home page's search box and in the emails' header may also be overridden in the panel (SiteSetting).
 */
class SiteIdentity
{
    // @i18n
    public const NAME = 'فهارس';

    // @i18n
    public const TAGLINE = 'پایگاه جامع نسخه‌های خطی';

    // @i18n
    public const INTRODUCTION = 'فهارس، پایگاه جامع نسخه‌های خطی جهان اسلام است: شناسنامۀ آثار، نسخه‌ها، پدیدآوران، کاتبان و کتابخانه‌ها، بر پایۀ فهرست‌های نسخه‌های خطی و کتاب‌شناسی‌ها، با ارجاع هر داده به مأخذ آن.';

    public static function name(): string
    {
        return __(self::NAME);
    }

    public static function tagline(): string
    {
        return __(self::TAGLINE);
    }

    /** The name with the title, for the home page and any page that gives no title of its own. */
    public static function title(): string
    {
        return self::name().' | '.self::tagline();
    }

    public static function introduction(): string
    {
        return __(self::INTRODUCTION);
    }
}
