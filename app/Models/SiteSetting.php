<?php

namespace App\Models;

use App\Support\SiteIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Short texts the admin edits without a deploy, such as the home page headline.
 * DEFAULTS is the full list of keys; a key with no row falls back to its default. The keys «site.*» (the title, logo
 * and contacts, step 14.879) are not among them: App\Support\SiteIdentity holds their defaults.
 * All rows are read once a request (Cache::memo), since every page asks for several of them.
 */
class SiteSetting extends Model
{
    public const DEFAULTS = [
        'home.headline' => 'جست‌وجو در آثار و نسخه‌های خطی',
        'home.lede' => 'مجموعه اطلاعات الذریعة، إیضاح المکنون، فهارس کتابخانه‌ها …',
        'home.treasures_title' => 'از گنجینه‌ها',
        'home.catalogers_title' => 'فهرست‌نگاران',
        'home.slide_interval' => '7',
        'mail.salutation' => SiteIdentity::NAME,
        'mail.footer' => 'این ایمیل را سامانۀ فهارس فرستاده است.',
        'mail.show_logo' => '1',
        'telegram.channel' => '@fahares_net',
        'telegram.footer' => '🌐 fahares.net | 📣 @fahares_net',
    ];

    public const LABELS = [
        'home.headline' => 'عنوان بالای کادر جست‌وجو',
        'home.lede' => 'توضیح زیر عنوان فرعی',
        'home.treasures_title' => 'عنوان بخش تصویرهای برگزیده',
        'home.catalogers_title' => 'عنوان بخش فهرست‌نگاران',
        'home.slide_interval' => 'فاصلۀ چرخش اسلایدها (ثانیه)',
        'mail.salutation' => 'امضای پایان ایمیل',
        'mail.footer' => 'متن پانویس ایمیل (پیوند سایت خودکار افزوده می‌شود)',
        'mail.show_logo' => 'نمایش شمسه در سربرگ',
        'telegram.channel' => 'کانال تلگرام سایت',
        'telegram.footer' => 'پانویس پست‌های کانال تلگرام',
    ];

    /** The settings printed on a public page: each may also be written for another language, under «key@language». */
    public const PUBLIC_TEXTS = ['home.headline', 'home.lede', 'home.treasures_title', 'home.catalogers_title'];

    private const CACHE_KEY = 'site_settings';

    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];

    public static function get(string $key): ?string
    {
        $all = Cache::memo()->rememberForever(self::CACHE_KEY, fn () => static::query()->pluck('value', 'key')->all());

        return $all[$key] ?? (self::DEFAULTS[$key] ?? null);
    }

    /**
     * A setting that holds text shown on a public page, in the page's language (step 14.634): on the default
     * language exactly get(); on another, the value written for it under «key@language», if it is not empty,
     * else the default language's. The value for another language has no default of its own.
     */
    public static function text(string $key, ?string $locale = null): ?string
    {
        return self::localized($key, $locale) ?? self::get($key);
    }

    /** The language of what text() gives, for `lang` on a page of another language (App\Support\DataLang). */
    public static function textLanguage(string $key, ?string $locale = null): string
    {
        return self::localized($key, $locale) !== null ? ($locale ?? app()->getLocale()) : config('locales.default');
    }

    /** The value written for a language other than the default, or null. */
    public static function localized(string $key, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        if ($locale === config('locales.default')) {
            return null;
        }
        $value = self::get(self::localizedKey($key, $locale));

        return filled($value) ? $value : null;
    }

    public static function localizedKey(string $key, string $locale): string
    {
        return $key . '@' . $locale;
    }

    /** @return string[] the keys of one group, such as «home» or «mail» */
    public static function keys(string $group): array
    {
        return array_values(array_filter(array_keys(self::DEFAULTS), fn ($k) => str_starts_with($k, "{$group}.")));
    }

    public static function remove(string $key): void
    {
        static::query()->whereKey($key)->delete();
        Cache::memo()->forget(self::CACHE_KEY);
    }

    public static function put(string $key, ?string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::memo()->forget(self::CACHE_KEY);
    }
}
