<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SiteSetting;
use App\Support\IdentityImages;
use App\Support\SiteIdentity;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * «هویت سایت» in the panel (step 14.879): the title, the introduction, the logo, the picture of a shared link and the
 * contacts. A field left empty, or equal to its default, keeps no row, so the default of the code shows again.
 */
class SiteIdentityController extends Controller
{
    private const TEXTS = ['tagline', 'introduction'];

    private const DIGITS = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];

    /** The number of phone rows of the form */
    public const PHONES = 5;

    public function index()
    {
        $locales = [];
        foreach (config('locales.supported') as $code => $locale) {
            $default = $code === config('locales.default');
            $locales[$code] = ['name' => $locale['name'], 'dir' => $locale['dir']];
            foreach (self::TEXTS as $text) {
                $locales[$code][$text] = [
                    'value' => SiteSetting::find($default ? "site.{$text}" : SiteSetting::localizedKey("site.{$text}", $code))?->value,
                    'default' => __(constant(SiteIdentity::class.'::'.strtoupper($text)), [], $code),
                ];
            }
        }

        return view('admin.identity.index', [
            'locales' => $locales,
            'email' => SiteIdentity::stored('email'),
            'phones' => array_pad(SiteIdentity::phones(), self::PHONES, []),
            // The default picture has the default title drawn on it
            'staleShareImage' => ! SiteIdentity::stored('share_image') && SiteIdentity::stored('tagline'),
        ]);
    }

    public function update(Request $request)
    {
        $request->merge(['phones' => array_map(
            fn ($phone) => ['number' => preg_replace('/[\s\-()]+/', '', strtr((string) ($phone['number'] ?? ''), self::DIGITS))] + (array) $phone,
            array_values((array) $request->input('phones', [])),
        )]);
        $data = $request->validate([
            'texts' => 'nullable|array',
            'texts.*.tagline' => 'nullable|string|max:100',
            'texts.*.introduction' => 'nullable|string|max:400',
            'email' => 'nullable|email|max:100',
            'phones' => 'nullable|array|max:'.self::PHONES,
            'phones.*.number' => ['nullable', 'string', 'regex:/^\+[0-9]{8,15}$/'],
            'phones.*.label' => 'nullable|required_with:phones.*.number|string|max:50',
            'phones.*.eitaa' => ['nullable', 'string', 'regex:/^@?[A-Za-z0-9_.]{3,40}$/'],
            'logo' => 'nullable|image|mimes:png,webp,jpg,jpeg|max:4096|dimensions:min_width=512,min_height=512,max_width=4096,max_height=4096,ratio=1',
            'share_image' => 'nullable|image|mimes:png,webp,jpg,jpeg|max:4096|dimensions:min_width=1200,min_height=630,max_width=4096,max_height=4096',
        ], [
            'texts.*.tagline.max' => 'عنوان حداکثر ۱۰۰ نویسه است.',
            'texts.*.introduction.max' => 'جملۀ معرفی حداکثر ۴۰۰ نویسه است.',
            'email.email' => 'نشانی ایمیل درست نیست.',
            'phones.*.number.regex' => 'شمارۀ تلفن را با + و کد کشور بنویسید، مانند ‎+989120000000.',
            'phones.*.label.required_with' => 'برای هر شمارۀ تلفن یک نام (مانند «ایران») بنویسید.',
            'phones.*.eitaa.regex' => 'نام کاربری ایتا درست نیست.',
            'logo.dimensions' => 'لوگو باید مربع و میان ۵۱۲ تا ۴۰۹۶ پیکسل باشد.',
            'share_image.dimensions' => 'تصویر اشتراک‌گذاری باید دست‌کم ۱۲۰۰ در ۶۳۰ و حداکثر ۴۰۹۶ پیکسل باشد.',
            'logo.max' => 'حجم لوگو حداکثر ۴ مگابایت است.',
            'share_image.max' => 'حجم تصویر اشتراک‌گذاری حداکثر ۴ مگابایت است.',
            '*.image' => 'پرونده باید تصویر PNG، WebP یا JPEG باشد.',
            '*.mimes' => 'پرونده باید تصویر PNG، WebP یا JPEG باشد.',
        ]);

        $values = [];
        foreach (array_keys(config('locales.supported')) as $code) {
            foreach (self::TEXTS as $text) {
                if (! array_key_exists($text, $data['texts'][$code] ?? [])) {
                    continue;
                }
                $key = $code === config('locales.default') ? "site.{$text}" : SiteSetting::localizedKey("site.{$text}", $code);
                $value = trim(preg_replace('/\s+/u', ' ', (string) $data['texts'][$code][$text]));
                $values[$key] = $value === __(constant(SiteIdentity::class.'::'.strtoupper($text)), [], $code) ? '' : $value;
            }
        }
        if (array_key_exists('email', $data)) {
            $values['site.email'] = $data['email'] === config('contact.email') ? '' : (string) $data['email'];
        }
        if ($request->has('phones') && $data['phones']) {
            $phones = collect($data['phones'])->filter(fn ($phone) => filled($phone['number'] ?? null))->map(fn ($phone, $i) => [
                'number' => $phone['number'],
                'label' => trim((string) $phone['label']),
                'whatsapp' => $request->boolean("phones.{$i}.whatsapp"),
                'telegram' => $request->boolean("phones.{$i}.telegram"),
                'eitaa' => filled($phone['eitaa'] ?? null) ? ltrim($phone['eitaa'], '@') : null,
            ])->values()->all();
            $values['site.phones'] = ! $phones || $phones === config('contact.phones') ? '' : json_encode($phones, JSON_UNESCAPED_UNICODE);
        }
        foreach (['logo' => 'storeLogo', 'share_image' => 'storeShareImage'] as $field => $store) {
            if ($request->hasFile($field)) {
                $values["site.{$field}"] = IdentityImages::$store($request->file($field))
                    ?? throw ValidationException::withMessages([$field => 'این تصویر خوانده نشد؛ پروندۀ دیگری بدهید.']);
            } elseif ($request->boolean("reset_{$field}")) {
                $values["site.{$field}"] = '';
            }
        }

        $this->save($request, $values);

        return back()->with('success', 'هویت سایت ذخیره شد.');
    }

    /** @param  array<string, string>  $values  by the setting's key; an empty one removes the row */
    private function save(Request $request, array $values): void
    {
        $old = $new = [];
        foreach ($values as $key => $value) {
            $current = SiteSetting::find($key)?->value;
            if ((string) $current === $value) {
                continue;
            }
            $old[$key] = $current;
            $new[$key] = $value === '' ? null : $value;
            $value === '' ? SiteSetting::remove($key) : SiteSetting::put($key, $value);
        }
        if ($new) {
            AuditLog::create([
                'user_id' => $request->user()->id,
                'auditable_type' => SiteSetting::class,
                'auditable_id' => 0,
                'action' => 'site_identity',
                'old_values' => $old,
                'new_values' => $new,
                'ip_address' => $request->ip(),
            ]);
        }
    }
}
