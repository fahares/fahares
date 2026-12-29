<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SiteSetting;
use App\Notifications\EmailSamples;
use App\Notifications\EmailTest;
use App\Notifications\EmailTexts;
use App\Notifications\NotificationPreferences;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Validation\ValidationException;

/**
 * The frame every email of the site shares: the subtitle under the logo, the logo itself, the closing
 * salutation and the footer. The body of each email stays in its
 * notification; emails() lists them all with a preview, and those of EmailTexts may be rewritten.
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
            $this->audit($request, $old, $new);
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
            ->line('این‌جا فقط قاب مشترک ایمیل‌ها تنظیم می‌شود؛ متن هر ایمیل را در «همۀ ایمیل‌ها» ببینید.')
            ->action('رفتن به فهارس', url('/'))
            ->salutation(SiteSetting::text('mail.salutation'))
            ->render());
    }

    /** Every email the site sends, with what may be done with each (step 14.877) */
    public function emails()
    {
        $emails = collect(EmailSamples::EMAILS)->map(function ($row, $email) {
            [$group, $label, $type] = $row;
            $editable = EmailTexts::editable($email);

            return [
                'group' => $group,
                'label' => $label,
                'editable' => $editable,
                'edited' => $editable && collect(EmailTexts::locales($email))->contains(fn ($l) => Locales::in($l, fn () => EmailTexts::written($email)) !== []),
                // null: always sent; true or false: what a member who has chosen nothing gets
                'default' => $type === null || NotificationPreferences::locked($type) ? null : (bool) config('notifications.types')[$type]['channels']['mail'],
            ];
        })->groupBy('group', preserveKeys: true);

        return view('admin.mail.emails', compact('emails'));
    }

    public function email(Request $request, string $email)
    {
        [$locale, $locales] = $this->language($request, $email);
        $texts = Locales::in($locale, fn () => EmailTexts::editable($email) ? ['now' => EmailTexts::texts($email), 'default' => EmailTexts::defaults($email), 'written' => EmailTexts::written($email)] : null);

        return view('admin.mail.email', ['email' => $email, 'label' => EmailSamples::EMAILS[$email][1], 'locale' => $locale, 'locales' => $locales, 'texts' => $texts]);
    }

    public function updateEmail(Request $request, string $email)
    {
        abort_unless(EmailTexts::editable($email), 404);
        [$locale] = $this->language($request, $email);
        $written = $request->boolean('reset') ? [] : $this->written($request, $email, $locale);

        $old = [];
        $new = [];
        foreach (EmailTexts::fields($email) as $field) {
            $key = EmailTexts::settingKey($email, $field, $locale);
            $current = SiteSetting::get($key);
            $value = $written[$field] ?? null;
            if ($current !== $value) {
                $old[$key] = $current;
                $new[$key] = $value;
                $value === null ? SiteSetting::remove($key) : SiteSetting::put($key, $value);
            }
        }
        if ($new) {
            $this->audit($request, $old, $new);
        }

        return redirect()->route('admin.mail.emails.show', ['email' => $email, 'locale' => $locale])
            ->with('success', $request->boolean('reset') ? 'متن پیش‌فرض برگشت.' : 'متن ایمیل ذخیره شد.');
    }

    /** The sample email; a PUT carries the texts of the form, which are shown without being saved */
    public function previewEmail(Request $request, string $email)
    {
        [$locale] = $this->language($request, $email);
        $render = fn () => (string) EmailSamples::message($email)->render();
        if ($request->isMethod('put') && EmailTexts::editable($email)) {
            $texts = array_map(fn ($value) => is_string($value) ? $value : '', $request->only(EmailTexts::fields($email)));

            return Locales::in($locale, fn () => EmailTexts::withDraft($email, $texts, $render));
        }

        return Locales::in($locale, $render);
    }

    /** Sends the sample, with the saved texts, to the signed-in user's own address and to no other */
    public function testEmail(Request $request, string $email)
    {
        [$locale] = $this->language($request, $email);
        $user = $request->user();
        try {
            $message = Locales::in($locale, fn () => EmailSamples::message($email));
            $message->subject('[آزمایشی] ' . $message->subject);
            $message->replyTo = [];
            $user->notifyNow((new EmailTest($message))->locale($locale));
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'ایمیل آزمایشی فرستاده نشد. خطا در لاگ سرور ثبت شد.');
        }

        return back()->with('success', "ایمیل آزمایشی به {$user->email} فرستاده شد.");
    }

    /** @return array{0: string, 1: string[]} the language asked for, and those the email has */
    private function language(Request $request, string $email): array
    {
        abort_unless(isset(EmailSamples::EMAILS[$email]), 404);
        $locales = EmailSamples::locales($email);
        $asked = $request->input('locale');

        return [in_array($asked, $locales, true) ? $asked : $locales[0], $locales];
    }

    /** @return array<string, string> the fields that differ from the code's text, checked */
    private function written(Request $request, string $email, string $locale): array
    {
        $rules = [];
        foreach (EmailTexts::fields($email) as $field) {
            $rules[$field] = ['nullable', 'string', 'max:' . EmailTexts::MAX[$field]];
        }
        $texts = array_map(fn ($text) => trim(preg_replace('/\R/u', "\n", (string) $text)), $request->validate($rules, [], EmailTexts::FIELD_LABELS));

        return Locales::in($locale, function () use ($email, $texts) {
            if ($problems = EmailTexts::problems($email, $texts)) {
                throw ValidationException::withMessages(['body' => $problems]);
            }
            $defaults = EmailTexts::defaults($email);

            return array_filter($texts, fn ($text, $field) => $text !== '' && $text !== $defaults[$field], ARRAY_FILTER_USE_BOTH);
        });
    }

    private function audit(Request $request, array $old, array $new): void
    {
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
}
