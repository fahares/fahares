<?php

namespace App\Notifications;

use App\Models\Announcement;
use App\Models\FieldSuggestion;
use App\Models\MessageThread;
use App\Models\User;
use App\Models\Work;
use App\Support\Num;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * One sample of every email the site can send, for the panel's list and preview (step 14.877). The data is made up
 * and nothing is stored: the member has the id 0, so the links of a sample (unsubscribe, verify) act on nobody.
 *
 * A notice whose text is put together where it is sent has the same words here; EmailsTest fails when a type
 * that can be mailed has no sample, or when a heading or a sentence here is no longer in the code that sends it.
 */
class EmailSamples
{
    public const GROUPS = [
        'account' => 'حساب کاربر',
        'member' => 'اعلان‌های اعضا',
        'staff' => 'اعلان‌های داوران و مدیران',
    ];

    /** email => [group, label, notification type (null: no choice of the member's, always sent)] */
    public const EMAILS = [
        'auth.verify' => ['account', 'تأیید نشانی ایمیل پس از ثبت‌نام', null],
        'auth.reset' => ['account', 'بازیابی گذرواژه', null],
        'account.email_changed' => ['account', 'ایمیل حساب تغییر کرد', 'account.security'],
        'account.password_changed' => ['account', 'گذرواژۀ حساب تغییر کرد', 'account.security'],
        'account.new_device' => ['account', 'ورود کاربر پنل از دستگاه تازه', 'account.new_device'],
        'account.scholar' => ['account', 'حساب به‌عنوان پژوهشگر تأیید شد', 'account.role'],
        'account.role' => ['account', 'نقش حساب تغییر کرد', 'account.role'],

        'suggestion.approved' => ['member', 'پیشنهاد تأیید شد', 'suggestion.reviewed'],
        'suggestion.alternative' => ['member', 'پیشنهاد «قول دیگر» شد', 'suggestion.reviewed'],
        'suggestion.rejected' => ['member', 'پیشنهاد پذیرفته نشد', 'suggestion.reviewed'],
        'suggestion.demoted' => ['member', 'قول دیگری به‌جای قول کاربر مختار شد', 'suggestion.reviewed'],
        'suggestion.question' => ['member', 'پرسش داور دربارۀ پیشنهاد', 'suggestion.question'],
        'suggestion.record_merged' => ['member', 'رکورد پیشنهاد در رکورد دیگری ادغام شد', 'suggestion.record_merged'],
        'admin.message' => ['member', 'پیام مستقیم مدیریت', 'admin.message'],
        'site.announcement' => ['member', 'اعلان عمومی سایت', 'site.announcement'],
        'search.export_ready' => ['member', 'خروجی جست‌وجو آماده شد', 'search.export_ready'],
        'desk.follows' => ['member', 'تازه‌های جست‌وجوها و دنبال‌شده‌ها', 'desk.follows'],
        'notes.reviewed' => ['member', 'نتیجۀ داوری یادداشت عمومی', 'notes.reviewed'],
        'corrections.reviewed' => ['member', 'نتیجۀ داوری اصلاح متن منبع', 'corrections.reviewed'],

        'digest' => ['staff', 'خلاصۀ روزانه', null],
        'suggestion.submitted' => ['staff', 'پیشنهاد اصلاحی تازه', 'suggestion.submitted'],
        'suggestion.edited' => ['staff', 'پیشنهاد ویرایش شد', 'suggestion.edited'],
        'suggestion.replied' => ['staff', 'پاسخ پیشنهاددهنده به داور', 'suggestion.replied'],
        'corrections.pending' => ['staff', 'اصلاح تازۀ متن منبع', 'corrections.pending'],
        'notes.pending' => ['staff', 'یادداشت عمومی تازه', 'notes.pending'],
        'review.stale' => ['staff', 'یادآور پیشنهادهای مانده', 'review.stale'],
        'review.unreviewed_data' => ['staff', 'داده‌های خودکار بازبینی‌نشده', 'review.unreviewed_data'],
        'review.conflict' => ['staff', 'تغییر رکوردی که پیشنهاد در انتظار دارد', 'review.conflict'],
        'message.replied' => ['staff', 'پاسخ کاربر به پیام مستقیم', 'message.replied'],
        'message.received' => ['staff', 'نامۀ کاربر به نشانی سایت', 'message.received'],
        'message.reported' => ['staff', 'گزارش یک پیام', 'message.reported'],
        'user.registered' => ['staff', 'ثبت‌نام کاربر تازه', 'user.registered'],
        'user.role_changed' => ['staff', 'تغییر نقش یک کاربر', 'user.role_changed'],
        'permissions.changed' => ['staff', 'تغییر دسترسی نقش‌ها', 'permissions.changed'],
        'system.queue_failed' => ['staff', 'شکست کار صف', 'system.queue_failed'],
        'system.search_failed' => ['staff', 'خطای نمایۀ جست‌وجو', 'system.search_failed'],
        'system.command_finished' => ['staff', 'پایان دستور طولانی', 'system.command_finished'],
        'system.surge' => ['staff', 'هجوم احتمالی ربات‌ها', 'system.surge'],
        'system.mt_backlog' => ['staff', 'ترجمه‌های مانده', 'system.mt_backlog'],
    ];

    /** @return string[] the languages the email is sent in: the staff's are written in Persian */
    public static function locales(string $email): array
    {
        return match (true) {
            EmailTexts::editable($email) => EmailTexts::locales($email),
            self::EMAILS[$email][0] === 'staff' => [config('locales.default')],
            default => array_keys(config('locales.supported')),
        };
    }

    /** The email as it would be sent, in the current language */
    public static function message(string $email): MailMessage
    {
        $member = self::member();

        return self::notification($email)->toMail($member);
    }

    private static function member(): User
    {
        return (new User)->forceFill(['id' => 0, 'name' => __('پژوهشگر نمونه'), 'email' => 'sample@example.org', 'role' => 'user']);
    }

    private static function work(): Work
    {
        return (new Work)->forceFill(['id' => 0, 'primary_title' => 'گلستان', 'manuscripts_count' => 0])->syncOriginal();
    }

    private static function suggestion(array $attributes = []): FieldSuggestion
    {
        $suggestion = (new FieldSuggestion)->forceFill($attributes + [
            'id' => 0, 'kind' => 'field', 'suggestable_type' => Work::class, 'suggestable_id' => 0, 'field_name' => 'composition_date_raw',
            'current_value' => '۶۵۵', 'suggested_value' => '۶۵۶', 'rationale_citation' => 'دیباچۀ کتاب', 'guest_name' => 'پژوهشگر نمونه', 'status' => 'pending',
        ]);

        return $suggestion->setRelation('suggestable', self::work())->setRelation('supersededBy', null);
    }

    private static function thread(): MessageThread
    {
        return (new MessageThread)->forceFill(['id' => 0, 'user_id' => 0, 'subject' => 'سپاس از همکاری شما', 'reply_token' => str_repeat('0', 32)]);
    }

    private static function notification(string $email): object
    {
        $count = fn (int $n) => ['count' => Num::num($n)];

        return match ($email) {
            'auth.verify' => new VerifyEmail,
            'auth.reset' => new ResetPassword('sample'),
            'account.email_changed' => EmailTexts::securityChanged(true),
            'account.password_changed' => EmailTexts::securityChanged(false),
            'account.new_device' => EmailTexts::newDevice(\App\Support\Jalali::format(now(), 'datetime'), '192.0.2.1', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'),
            'account.scholar' => EmailTexts::scholarVerified(),
            'account.role' => new Notice('account.role', __('نقش حساب شما تغییر کرد'),
                [__('نقش حساب شما در فهارس از «:from» به «:to» تغییر کرد.', ['from' => __('کاربر'), 'to' => __('ویراستار')])], route('notifications.settings')),

            'suggestion.approved' => new SuggestionReviewed(self::suggestion(['status' => 'approved', 'standing' => 'adopted', 'credit_name' => 'پژوهشگر نمونه'])),
            'suggestion.alternative' => new SuggestionReviewed(self::suggestion(['status' => 'approved', 'standing' => 'alternative', 'credit_name' => 'پژوهشگر نمونه'])),
            'suggestion.rejected' => new SuggestionReviewed(self::suggestion(['status' => 'rejected', 'public_note' => 'تاریخ دیباچه با این پیشنهاد نمی‌خواند.'])),
            'suggestion.demoted' => new SuggestionReviewed(self::suggestion(['status' => 'approved', 'standing' => 'alternative']), 'demoted'),
            'suggestion.question' => new ThreadNotice(self::thread(), 'suggestion.question', __('پرسش داور دربارۀ پیشنهاد شما'), [
                __('رکورد: :record', ['record' => 'گلستان']), __('پیشنهاد شما: :value', ['value' => '۶۵۶']), __('پرسش داور: :question', ['question' => 'این تاریخ در کدام صفحه آمده است؟']),
                __('پیشنهاد تا پاسخ شما در انتظار می‌ماند؛ اگر تا :days روز پاسخی نرسد، داور بی‌پاسخ درباره‌اش تصمیم می‌گیرد.', ['days' => Num::num((int) config('notifications.question_deadline_days'))]),
            ], route('my.messages.show', 0)),
            'suggestion.record_merged' => new Notice('suggestion.record_merged', __('ادغام رکوردی که پیشنهاد شما دربارۀ آن است'), [
                __(':kind «:removed» در «:kept» ادغام شد.', ['kind' => __('اثر'), 'removed' => 'گلستان سعدی', 'kept' => 'گلستان']),
                trans_choice(':count پیشنهاد شما دربارۀ آن، که هنوز در انتظار داوری است، اکنون به رکورد ماندگار پیوسته است.', 1, $count(1)),
                __('شاید پیشنهادتان با دادۀ رکورد ماندگار دیگر لازم نباشد، یا بخواهید آن را بازنگری کنید.'),
            ], route('my.suggestions'), __('دیدن رکورد ماندگار')),
            'admin.message' => new ThreadNotice(self::thread(), 'admin.message', self::thread()->subject,
                ['متن پیامی که در «پیام به کاربران» می‌نویسید، این‌جا می‌آید.'], route('my.messages.show', 0)),
            'site.announcement' => new AnnouncementNotice((new Announcement)->forceFill(['id' => 0, 'title' => 'عنوان اعلان',
                'body' => 'متنی که در «اعلان‌های سایت» می‌نویسید، این‌جا می‌آید.', 'link_url' => '/'])),
            'search.export_ready' => new Notice('search.export_ready', __('خروجی جست‌وجو آماده است'), [
                trans_choice('خروجی جست‌وجوی «:query» با :count ردیف ساخته شد.', 1250, ['query' => 'گلستان'] + $count(1250)),
                trans_choice('این پیوند تا :count روز کار می‌کند.', 7, $count(7)),
            ], route('home'), __('دانلود فایل')),
            'desk.follows' => new Notice('desk.follows', __('تازه‌های جست‌وجوها و دنبال‌شده‌های شما'), [
                'گلستان: ' . trans_choice(':count نتیجۀ تازه', 3, $count(3)),
            ], route('desk', ['tab' => 'follows']), __('دیدن در میز کار')),
            'notes.reviewed' => new Notice('notes.reviewed', __('یادداشت عمومی شما منتشر شد'), ['یادداشت بر مدخل «گلستان»'], route('desk', ['tab' => 'notes']), __('دیدن در میز کار')),
            'corrections.reviewed' => new Notice('corrections.reviewed', __('پیشنهاد شما برای اصلاح متن منبع در متن اعمال شد'), ['«کلستان» ← «گلستان»'], route('home'), __('دیدن صفحه')),

            'digest' => new DailyDigest(['پیشنهادهای تازه' => ['۳ پیشنهاد در انتظار داوری'], 'کاربران تازه' => ['پژوهشگر نمونه (sample@example.org)']]),
            'suggestion.submitted' => new SuggestionSubmitted(self::suggestion()),
            'suggestion.edited' => new Notice('suggestion.edited', 'پیشنهاد در انتظار داوری ویرایش شد: ' . self::suggestion()->field_label,
                ['پیشنهاد #۰ — گلستان', 'متن تازه: ۶۵۶', 'پیشنهاددهنده: پژوهشگر نمونه'], route('admin.suggestions.index'), 'دیدن نسخۀ تازه'),
            'suggestion.replied' => self::staff('suggestion.replied', 'پاسخ پیشنهاددهنده به پرسش شما', ['پیشنهاد #۰ — گلستان', 'پاسخ: در دیباچه.', 'پیشنهاد به صف داوری برگشت.'], 'مشاهده'),
            'corrections.pending' => self::staff('corrections.pending', 'پیشنهاد تازۀ اصلاح متن منبع', ['«کلستان» ← «گلستان»'], 'داوری'),
            'notes.pending' => self::staff('notes.pending', 'یادداشت عمومی تازه برای داوری', ['یادداشت بر مدخل «گلستان»'], 'داوری'),
            'review.stale' => self::staff('review.stale', 'پیشنهادهای مانده در انتظار داوری', ['۳ پیشنهاد بیش از ۷ روز است که در انتظار داوری است.'], 'میز داوری'),
            'review.unreviewed_data' => self::staff('review.unreviewed_data', 'داده‌های خودکار در انتظار بازبینی', ['پیوند آثار به مدخل منابع: ۱۲۰ در انتظار بازبینی.'], 'بازبینی'),
            'review.conflict' => self::staff('review.conflict', 'تغییر رکوردی که پیشنهاد در انتظار دارد',
                ['مدیر نمونه این رکورد را ویرایش کرد: گلستان', '۱ پیشنهاد دربارۀ آن در انتظار داوری است؛ پیش از داوری، رکورد را دوباره ببینید.'], 'میز داوری'),
            'message.replied' => self::staff('message.replied', 'پاسخ پژوهشگر نمونه به پیام «سپاس از همکاری شما»', ['پاسخ: سپاسگزارم.'], 'مشاهده'),
            'message.received' => self::staff('message.received', 'نامۀ پژوهشگر نمونه به ' . config('notifications.inbox.address') . ': «پرسش»', ['نامه: متن نامه.'], 'مشاهده و پاسخ'),
            'message.reported' => self::staff('message.reported', 'گزارش پیام به دست کاربر', ['پژوهشگر نمونه پیام «سپاس از همکاری شما» را گزارش کرد.'], 'مشاهده'),
            'user.registered' => new Notice('user.registered', 'ثبت‌نام کاربر تازه: پژوهشگر نمونه', ['نام: پژوهشگر نمونه', 'ایمیل: sample@example.org', 'روش ثبت‌نام: فرم ثبت‌نام'], route('admin.users.index'), 'صفحۀ کاربر در پنل'),
            'user.role_changed' => self::staff('user.role_changed', 'تغییر نقش کاربر', ['نقش پژوهشگر نمونه (sample@example.org) از «کاربر» به «ویراستار» تغییر کرد.', 'به دست: مدیر نمونه'], 'صفحۀ کاربر در پنل'),
            'permissions.changed' => new AccessMatrixChanged('مدیر نمونه', ['ویراستار' => ['added' => ['home.manage'], 'removed' => []]]),
            'system.queue_failed' => self::staff('system.queue_failed', 'شکست کار صف', ['کار: SampleJob', 'خطا: Connection refused']),
            'system.search_failed' => self::staff('system.search_failed', 'خطای نمایۀ جست‌وجو', ['جست‌وجو و همگام‌سازی آثار با Meilisearch ممکن است از کار افتاده باشد.']),
            'system.command_finished' => self::staff('system.command_finished', 'پایان دستور: scout:import', ['scout:import', 'مدت: 12 دقیقه', 'بی‌خطا پایان یافت.']),
            'system.surge' => self::staff('system.surge', 'هجوم احتمالی ربات‌ها به سایت', ['شمار درخواست‌ها در ده دقیقۀ گذشته چند برابر معمول بوده است.']),
            'system.mt_backlog' => self::staff('system.mt_backlog', 'ترجمۀ ماشینی عربی: متن‌های مانده', ['امشب فقط 500 متن ترجمه شد؛ 40 متن دیگر برای شب‌های بعد مانده است.']),
        };
    }

    private static function staff(string $type, string $heading, array $lines, ?string $action = null): Notice
    {
        return new Notice($type, $heading, $lines, route('admin.dashboard'), $action);
    }
}
