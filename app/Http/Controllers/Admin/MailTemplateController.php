<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The frame every email of the site shares: the subtitle under the logo, the logo itself, the closing
 * salutation and the footer. The body of each email stays in its notification.
 */
class MailTemplateController extends Controller
{
    /** The settings that are text, and so have a value for each language */
    private const TEXTS = ['mail.subtitle', 'mail.salutation', 'mail.footer'];

    public function index()
    {
        $settings = collect(SiteSetting::keys('mail'))->mapWithKeys(fn ($key) => [$key => [
            'label' => SiteSetting::LABELS[$key],
            'value' => SiteSetting::get($key),
            'default' => SiteSetting::DEFAULTS[$key],
        ]]);

        // The texts of the frame in the other languages (step 14.646): empty means the Persian one is used
        $others = collect(config('locales.supported'))->except(config('locales.default'))->map(fn ($language, $code) => [
            'name' => $language['name'] ?? $code,
            'values' => collect(self::TEXTS)->mapWithKeys(fn ($key) => [$key => SiteSetting::find(SiteSetting::localizedKey($key, $code))?->value]),
        ]);

        return view('admin.mail.index', compact('settings', 'others'));
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'mail__subtitle' => 'nullable|string|max:200',
            'mail__salutation' => 'nullable|string|max:200',
            'mail__footer' => 'nullable|string|max:500',
            'locales' => 'nullable|array',
            'locales.*.mail__subtitle' => 'nullable|string|max:200',
            'locales.*.mail__salutation' => 'nullable|string|max:200',
            'locales.*.mail__footer' => 'nullable|string|max:500',
        ]);
        $validated['mail__show_logo'] = $request->boolean('mail__show_logo') ? null : '0';

        $old = [];
        $new = [];
        foreach (SiteSetting::keys('mail') as $key) {
            $value = trim((string) ($validated[str_replace('.', '__', $key)] ?? ''));
            $value = $value === '' ? null : $value;
            $current = SiteSetting::find($key)?->value;
            if ($current !== $value) {
                $old[$key] = $current;
                $new[$key] = $value;
                SiteSetting::put($key, $value);
            }
        }

        foreach (array_keys(config('locales.supported')) as $code) {
            foreach ($code === config('locales.default') ? [] : self::TEXTS as $text) {
                $key = SiteSetting::localizedKey($text, $code);
                $value = trim((string) ($validated['locales'][$code][str_replace('.', '__', $text)] ?? ''));
                $value = $value === '' ? null : $value;
                $current = SiteSetting::find($key)?->value;
                if ($current !== $value) {
                    $old[$key] = $current;
                    $new[$key] = $value;
                    SiteSetting::put($key, $value);
                }
            }
        }

        if ($new) {
            AuditLog::create([
                'user_id' => auth()->id(),
                'auditable_type' => SiteSetting::class,
                'auditable_id' => 0,
                'action' => 'mail_template',
                'old_values' => $old,
                'new_values' => $new,
                'ip_address' => $request->ip(),
            ]);
        }

        return back()->with('success', 'قالب ایمیل‌ها ذخیره شد.');
    }

    /** A sample email in the saved frame, for the page's preview */
    public function preview(Request $request)
    {
        $locale = array_key_exists((string) $request->query('locale'), config('locales.supported')) ? $request->query('locale') : config('locales.default');

        return \App\Support\Locales::in($locale, fn () => (new MailMessage)
            ->greeting('نمونۀ ایمیل فهارس')
            ->line('این یک ایمیل نمونه است تا سربرگ، امضا و پانویس ایمیل‌های سایت را پیش از فرستادن ببینید.')
            ->line('متن هر ایمیل از اعلان مربوط به آن می‌آید و این‌جا فقط قاب مشترک ایمیل‌ها تنظیم می‌شود.')
            ->action('رفتن به فهارس', url('/'))
            ->salutation(SiteSetting::text('mail.salutation'))
            ->render());
    }
}
