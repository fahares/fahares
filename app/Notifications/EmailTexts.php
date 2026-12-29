<?php

namespace App\Notifications;

use App\Models\SiteSetting;
use App\Models\User;
use App\Support\AccountName;
use App\Support\LocalDate;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The emails whose text is nearly fixed, and so may be rewritten in the panel (admin/mail-template/emails, step
 * 14.877). What is written there is a SiteSetting «mailtext.<email>.<field>» (with «@ar» for another language); a
 * field with none keeps the text of defaults(). A {token} in a text is filled when the email is made.
 *
 * An email of the kind «notice» is also the member's notice on the site, so one text serves both.
 */
class EmailTexts
{
    /** kind mail: subject, title, body, button, closing. kind notice: its title is the subject, and nothing follows the button. */
    public const FIELDS = [
        'mail' => ['subject', 'heading', 'body', 'action', 'after'],
        'notice' => ['heading', 'body', 'action'],
    ];

    public const FIELD_LABELS = [
        'subject' => 'موضوع ایمیل',
        'heading' => 'عنوان',
        'body' => 'متن',
        'action' => 'برچسب دکمه',
        'after' => 'متن زیر دکمه',
    ];

    public const MAX = ['subject' => 150, 'heading' => 150, 'body' => 3000, 'action' => 60, 'after' => 3000];

    /** tokens: name => what it stands for; required: the ones the text may not lose; persian: sent in Persian to everyone */
    public const EMAILS = [
        'auth.verify' => ['kind' => 'mail', 'tokens' => ['{نام}' => 'نام کاربر'], 'required' => []],
        'auth.reset' => ['kind' => 'mail', 'tokens' => ['{نام}' => 'نام کاربر'], 'required' => []],
        'account.email_changed' => ['kind' => 'notice', 'tokens' => ['{تاریخ}' => 'تاریخ تغییر'], 'required' => ['{تاریخ}']],
        'account.password_changed' => ['kind' => 'notice', 'tokens' => ['{تاریخ}' => 'تاریخ تغییر'], 'required' => ['{تاریخ}']],
        'account.new_device' => ['kind' => 'notice', 'persian' => true,
            'tokens' => ['{زمان}' => 'زمان ورود', '{نشانی_IP}' => 'نشانی IP', '{مرورگر}' => 'مرورگر'],
            'required' => ['{زمان}', '{نشانی_IP}', '{مرورگر}']],
        'account.scholar' => ['kind' => 'notice', 'tokens' => [], 'required' => []],
    ];

    /** Texts not saved yet, for the preview: [email => [field => text]] */
    private static array $drafts = [];

    public static function editable(string $email): bool
    {
        return isset(self::EMAILS[$email]);
    }

    /** @return string[] */
    public static function fields(string $email): array
    {
        return self::FIELDS[self::EMAILS[$email]['kind']];
    }

    /** @return string[] the languages the email is written in */
    public static function locales(string $email): array
    {
        return ! empty(self::EMAILS[$email]['persian']) ? [config('locales.default')] : array_keys(config('locales.supported'));
    }

    /** @return array<string, string> the text of the code, in the current language */
    public static function defaults(string $email): array
    {
        return match ($email) {
            'auth.verify' => [
                'subject' => __('تأیید ایمیل'),
                'heading' => __('تأیید نشانی ایمیل'),
                'body' => __(':name گرامی، برای تأیید این نشانی ایمیل در فهارس روی دکمۀ زیر بزنید.', ['name' => '{نام}'])
                    . "\n" . __('پس از تأیید، پیشنهادهایی که پیش‌تر بدون ورود و با همین ایمیل فرستاده‌اید به حساب شما وصل می‌شوند.'),
                'action' => __('تأیید ایمیل'),
                'after' => __('این پیوند تا ۶۰ دقیقه معتبر است. اگر در فهارس حساب نساخته‌اید، این ایمیل را نادیده بگیرید.'),
            ],
            'auth.reset' => [
                'subject' => __('بازیابی گذرواژه'),
                'heading' => __('بازیابی گذرواژه'),
                'body' => __(':name گرامی، درخواست بازیابی گذرواژۀ حساب شما در فهارس ثبت شد.', ['name' => '{نام}']),
                'action' => __('تعیین گذرواژۀ تازه'),
                'after' => __('این پیوند تا ۶۰ دقیقه معتبر است. اگر شما این درخواست را نداده‌اید، این ایمیل را نادیده بگیرید؛ گذرواژۀ شما تغییر نمی‌کند.'),
            ],
            'account.email_changed' => [
                'heading' => __('تغییر ایمیل حساب'),
                'body' => __('ایمیل حساب شما در فهارس در :date تغییر کرد.', ['date' => '{تاریخ}'])
                    . "\n" . __('اگر این کار را شما نکرده‌اید، بی‌درنگ گذرواژه را بازیابی کنید و به ما خبر دهید.'),
                'action' => __('بازیابی گذرواژه'),
            ],
            'account.password_changed' => [
                'heading' => __('تغییر گذرواژۀ حساب'),
                'body' => __('گذرواژۀ حساب شما در فهارس در :date تغییر کرد.', ['date' => '{تاریخ}'])
                    . "\n" . __('اگر این کار را شما نکرده‌اید، بی‌درنگ گذرواژه را بازیابی کنید و به ما خبر دهید.'),
                'action' => __('بازیابی گذرواژه'),
            ],
            'account.new_device' => [
                'heading' => 'ورود به حساب شما از دستگاه تازه',
                'body' => "زمان: {زمان}\nنشانی IP: {نشانی_IP}\nمرورگر: {مرورگر}\nاگر این ورود از شما نبوده است، بی‌درنگ گذرواژه را عوض کنید.",
                'action' => 'تغییر گذرواژه',
            ],
            'account.scholar' => [
                'heading' => __('حساب شما تأیید شد'),
                'body' => __('حساب شما در فهارس به‌عنوان «پژوهشگر تأییدشده» تأیید شد.'),
                'action' => __('مشاهده'),
            ],
        };
    }

    /** @return array<string, string> the texts in use, in the current language, tokens still in them */
    public static function texts(string $email): array
    {
        return array_replace(self::defaults($email), self::$drafts[$email] ?? self::written($email));
    }

    /** @return array<string, string> the fields rewritten in the panel, in the current language */
    public static function written(string $email): array
    {
        $written = [];
        foreach (self::fields($email) as $field) {
            $written[$field] = SiteSetting::get(self::settingKey($email, $field));
        }

        return array_filter($written, 'filled');
    }

    public static function settingKey(string $email, string $field, ?string $locale = null): string
    {
        $key = "mailtext.{$email}.{$field}";
        $locale = ! empty(self::EMAILS[$email]['persian']) ? config('locales.default') : ($locale ?? app()->getLocale());

        return $locale === config('locales.default') ? $key : SiteSetting::localizedKey($key, $locale);
    }

    /** Runs $do with texts that are not saved, for the preview of a form. */
    public static function withDraft(string $email, array $texts, callable $do): mixed
    {
        self::$drafts[$email] = array_filter($texts, 'filled');
        try {
            return $do();
        } finally {
            unset(self::$drafts[$email]);
        }
    }

    /** @return string[] what is wrong with a text written for the email: a token it lost, or one that does not exist */
    public static function problems(string $email, array $texts): array
    {
        $texts = array_replace(self::defaults($email), array_filter($texts, 'filled'));
        $problems = [];
        foreach (self::EMAILS[$email]['required'] as $token) {
            if (! str_contains($texts['body'], $token)) {
                $problems[] = "نشانۀ {$token} باید در متن بماند.";
            }
        }
        preg_match_all('/\{[^{}\n]*\}/u', implode("\n", $texts), $m);
        foreach (array_diff(array_unique($m[0]), array_keys(self::EMAILS[$email]['tokens'])) as $unknown) {
            $problems[] = "نشانۀ {$unknown} در این ایمیل شناخته نیست و همان‌گونه چاپ می‌شود.";
        }

        return $problems;
    }

    public static function verify(object $notifiable, string $url): MailMessage
    {
        return self::mail('auth.verify', ['{نام}' => AccountName::forMail($notifiable->name)], $url);
    }

    public static function reset(object $notifiable, string $url): MailMessage
    {
        return self::mail('auth.reset', ['{نام}' => AccountName::forMail($notifiable->name)], $url);
    }

    /** Told in the member's language: call it inside User::inLanguage. */
    public static function securityChanged(bool $email): Notice
    {
        return self::notice($email ? 'account.email_changed' : 'account.password_changed', 'account.security',
            ['{تاریخ}' => LocalDate::format(now())], route('password.request'));
    }

    public static function newDevice(string $time, ?string $ip, string $browser): Notice
    {
        return self::notice('account.new_device', 'account.new_device',
            ['{زمان}' => $time, '{نشانی_IP}' => (string) $ip, '{مرورگر}' => $browser], route('password.request'));
    }

    public static function scholarVerified(): Notice
    {
        return self::notice('account.scholar', 'account.role', [], route('my.suggestions'));
    }

    private static function mail(string $email, array $values, string $url): MailMessage
    {
        $texts = self::filled($email, $values);
        $mail = (new MailMessage)->subject($texts['subject'] . ' | ' . __('فهارس'))->greeting($texts['heading']);
        foreach (self::lines($texts['body']) as $line) {
            $mail->line($line);
        }
        $mail->action($texts['action'], $url);
        foreach (self::lines($texts['after']) as $line) {
            $mail->line($line);
        }

        return $mail->salutation(SiteSetting::text('mail.salutation'));
    }

    private static function notice(string $email, string $type, array $values, string $url): Notice
    {
        $texts = self::filled($email, $values);

        return new Notice($type, $texts['heading'], self::lines($texts['body']), $url, $texts['action']);
    }

    private static function filled(string $email, array $values): array
    {
        return array_map(fn ($text) => strtr($text, $values), self::texts($email));
    }

    /** @return string[] each line of the text is a paragraph of the email */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $text)), fn ($line) => $line !== ''));
    }
}
