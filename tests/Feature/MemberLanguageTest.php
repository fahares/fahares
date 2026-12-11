<?php

namespace Tests\Feature;

use App\Jobs\SendAnnouncementNotice;
use App\Models\Announcement;
use App\Models\SiteSetting;
use App\Models\User;
use App\Notifications\AnnouncementNotice;
use App\Notifications\Notice;
use App\Support\AnnouncementTelegram;
use App\Support\LocaleGuess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Step 14.646: a member has a language (users.locale), and what the site sends them goes out in it: mails, notices,
 * the addresses in them, and a notice written for one language. Each language has its own Telegram channel.
 */
class MemberLanguageTest extends TestCase
{
    private function member(?string $locale, string $role = 'user'): User
    {
        return User::create(['name' => 'عضو آزمایشی', 'email' => 'lang-' . uniqid() . '@fahares.net', 'password' => 'password123',
            'role' => $role, 'locale' => $locale]);
    }

    private function open(): void
    {
        config(['locales.supported.ar.status' => 'public']);
    }

    public function test_a_members_language_is_theirs_only_while_it_is_open_to_them()
    {
        // Arabic is a beta language in the tests: a member stays with the default one, staff may have it
        $this->assertSame('fa', $this->member('ar')->preferredLocale());
        $this->assertSame('ar', $this->member('ar', 'admin')->preferredLocale());
        $this->assertSame('fa', $this->member(null, 'admin')->preferredLocale());

        $this->open();
        $this->assertSame('ar', $this->member('ar')->preferredLocale());
        $this->assertSame('fa', $this->member('fa')->preferredLocale());
        $this->assertSame('fa', $this->member('xx')->preferredLocale());

        config(['locales.supported.ar.status' => 'off']);
        $this->assertSame('fa', $this->member('ar', 'admin')->preferredLocale());
    }

    public function test_the_language_follows_the_choice_of_the_language_switch()
    {
        $this->open();
        $user = $this->member(null);
        $stamp = $user->fresh()->updated_at;

        $this->actingAs($user)->get('/')->assertOk();
        $this->assertNull($user->fresh()->locale);

        $this->actingAs($user)->withUnencryptedCookie(LocaleGuess::COOKIE, 'ar')->get('/about')->assertOk();
        $this->assertSame('ar', $user->fresh()->locale);
        $this->assertEquals($stamp, $user->fresh()->updated_at);

        // A language that is not public is not a choice
        $this->actingAs($user)->withUnencryptedCookie(LocaleGuess::COOKIE, 'xx')->get('/about')->assertOk();
        $this->assertSame('ar', $user->fresh()->locale);
    }

    public function test_a_new_member_gets_the_language_of_the_page_they_registered_on()
    {
        $this->open();
        $form = ['name' => 'عضو تازه', 'password' => 'password123', 'password_confirmation' => 'password123'];
        $this->post('/ar/register', $form + ['email' => 'lang-ar-new@fahares.net']);
        $this->assertSame('ar', User::where('email', 'lang-ar-new@fahares.net')->firstOrFail()->locale);

        auth()->logout();
        $this->post('/register', $form + ['email' => 'lang-fa-new@fahares.net']);
        $this->assertSame('fa', User::where('email', 'lang-fa-new@fahares.net')->firstOrFail()->locale);
    }

    public function test_a_notice_is_rendered_in_the_members_language_with_that_languages_addresses()
    {
        $this->open();
        $arabic = $this->member('ar');
        $persian = $this->member('fa');
        $notice = new AnnouncementNotice(Announcement::create(['title' => 'عنوان', 'body' => 'متن', 'style' => 'card', 'audience' => 'all', 'days' => 5]));
        $notice->id = 'test';

        $mail = fn (User $user) => \App\Support\Locales::in($user->preferredLocale(), fn () => $notice->toMail($user));
        $this->assertSame('الانتقال إلى فهارس', $mail($arabic)->actionText);
        $this->assertStringContainsString('/ar', $mail($arabic)->actionUrl);
        $this->assertSame('رفتن به فهارس', $mail($persian)->actionText);
        $this->assertStringNotContainsString('/ar', $mail($persian)->actionUrl);

        // The framework itself picks the language of a member when it sends
        $arabic->notify(new Notice('admin.message', 'پیام', ['سطر'], url('/')));
        $stored = $arabic->notifications()->latest()->first();
        $this->assertSame('پیام', $stored->data['title']);

        // The mails of the account are in the member's language too
        Notification::fake();
        $arabic->sendPasswordResetNotification('token');
        Notification::assertSentTo($arabic, \Illuminate\Auth\Notifications\ResetPassword::class, function ($sent) use ($arabic) {
            $this->assertNull($sent->locale);
            $text = \App\Support\Locales::in($arabic->preferredLocale(), fn () => (string) $sent->toMail($arabic)->render());
            $this->assertStringContainsString('استعادة كلمة مرور', $text);
            $this->assertStringContainsString('lang="ar"', $text);
            $this->assertStringContainsString('/ar/', $sent->toMail($arabic)->actionUrl === '' ? '' : \App\Support\Locales::in('ar', fn () => $sent->toMail($arabic)->actionUrl));

            return true;
        });

        // What the caller puts together is built in the member's language
        $built = $arabic->inLanguage(fn () => [app()->getLocale(), route('home')]);
        $this->assertSame('ar', $built[0]);
        $this->assertStringEndsWith('/ar', $built[1]);
        $this->assertSame('fa', app()->getLocale());
    }

    public function test_a_notice_written_for_one_language_goes_to_the_members_of_that_language()
    {
        $this->open();
        $arabic = $this->member('ar');
        $persian = $this->member('fa');
        $notice = fn (?string $locale) => Announcement::create(['title' => 'اعلان ' . ($locale ?? 'همه'), 'locale' => $locale, 'style' => 'card',
            'audience' => 'all', 'days' => 5, 'is_active' => true, 'on_site' => true, 'starts_at' => now()->subMinute(), 'telegram' => false]);

        Notification::fake();
        (new SendAnnouncementNotice($notice('ar')->id))->handle();
        Notification::assertSentTo($arabic, AnnouncementNotice::class);
        Notification::assertNotSentTo($persian, AnnouncementNotice::class);

        Notification::fake();
        (new SendAnnouncementNotice($notice('fa')->id))->handle();
        Notification::assertSentTo($persian, AnnouncementNotice::class);
        Notification::assertNotSentTo($arabic, AnnouncementNotice::class);

        Notification::fake();
        (new SendAnnouncementNotice($notice(null)->id))->handle();
        Notification::assertSentTo([$arabic, $persian], AnnouncementNotice::class);

        // The first run of an Arabic notice is now sent on, not held back
        $this->assertTrue(SendAnnouncementNotice::forFirstRun($notice('ar')));
    }

    public function test_each_language_has_its_own_telegram_channel()
    {
        config(['notifications.telegram.bot_token' => 'TEST-TOKEN']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 91]])]);
        SiteSetting::put('telegram.channel', '@test_fa');
        SiteSetting::put('telegram.footer', 'پانویس فارسی');
        $notice = fn (?string $locale) => Announcement::create(['title' => 'إعلان', 'locale' => $locale, 'style' => 'card', 'audience' => 'all',
            'days' => 5, 'is_active' => true, 'on_site' => true, 'starts_at' => now()->subMinute(), 'telegram' => true, 'link_url' => '/libraries']);

        // No Arabic channel: an Arabic notice is not posted, and never to the Persian channel
        $this->assertNull(AnnouncementTelegram::channel('ar'));
        $this->assertSame('none', AnnouncementTelegram::sync($notice('ar')));
        Http::assertNothingSent();

        SiteSetting::put(SiteSetting::localizedKey('telegram.channel', 'ar'), 'test_ar');
        SiteSetting::put(SiteSetting::localizedKey('telegram.footer', 'ar'), 'تذييل عربي');
        $this->assertSame('@test_ar', AnnouncementTelegram::channel('ar'));
        $this->assertSame('https://t.me/test_ar', AnnouncementTelegram::channelUrl('ar'));
        $arabic = $notice('ar');
        $this->assertSame('sent', AnnouncementTelegram::sync($arabic));
        Http::assertSent(fn ($request) => $request['chat_id'] === '@test_ar'
            && str_contains($request['text'], 'تذييل عربي') && ! str_contains($request['text'], 'پانویس فارسی')
            && str_contains($request['text'], __(AnnouncementTelegram::DEFAULT_LINK_LABEL, [], 'ar')));
        $this->assertSame('https://t.me/test_ar/91', AnnouncementTelegram::postUrl($arabic->fresh()));

        // A notice for every language, and a Persian one, go to the default channel
        $this->assertSame('sent', AnnouncementTelegram::sync($notice(null)));
        Http::assertSent(fn ($request) => $request['chat_id'] === '@test_fa' && str_contains($request['text'], 'پانویس فارسی'));
    }

    public function test_the_panel_keeps_a_channel_for_each_language()
    {
        $admin = $this->member(null, 'admin');
        $this->actingAs($admin)->put(route('admin.announcements.telegram.settings'), ['channel' => 'test_fa', 'channels' => ['ar' => 'no channel']])
            ->assertSessionHasErrors('channels.ar');
        $this->put(route('admin.announcements.telegram.settings'), ['channel' => 'test_fa', 'footer' => '', 'channels' => ['ar' => '@test_ar'], 'footers' => ['ar' => 'تذييل']])
            ->assertSessionHas('success');
        $this->assertSame('@test_ar', AnnouncementTelegram::channel('ar'));
        $this->get(route('admin.announcements.index'))->assertOk()->assertSee('channels[ar]', false);

        // «Only Telegram» in a language that has a channel is allowed now; emptied, it is refused again
        $form = ['title' => 'فقط تلگرام', 'locale' => 'ar', 'telegram_only' => 1, 'style' => 'card', 'audience' => 'all', 'days' => 5];
        $this->post(route('admin.announcements.store'), $form)->assertSessionHasNoErrors();
        $this->assertTrue(Announcement::where('title', 'فقط تلگرام')->firstOrFail()->telegram);
        $this->put(route('admin.announcements.telegram.settings'), ['channel' => 'test_fa', 'channels' => ['ar' => '']]);
        $this->post(route('admin.announcements.store'), ['title' => 'دومی'] + $form)->assertSessionHasErrors('locale');
    }

    public function test_the_mail_frame_has_a_text_for_each_language()
    {
        $admin = $this->member(null, 'admin');
        $this->actingAs($admin)->put(route('admin.mail.update'), ['mail__show_logo' => 1, 'locales' => ['ar' => ['mail__salutation' => 'توقيع عربي']]])
            ->assertSessionHas('success');
        $this->assertSame('توقيع عربي', SiteSetting::text('mail.salutation', 'ar'));
        $this->assertSame(SiteSetting::DEFAULTS['mail.salutation'], SiteSetting::text('mail.salutation', 'fa'));
        // An empty one falls back to the Persian text
        $this->assertSame(SiteSetting::get('mail.footer'), SiteSetting::text('mail.footer', 'ar'));

        $this->get(route('admin.mail.index'))->assertOk()->assertSee('locales[ar][mail__salutation]', false);
        $this->get(route('admin.mail.preview', ['locale' => 'ar']))->assertOk()->assertSee('توقيع عربي');
        $this->get(route('admin.mail.preview'))->assertOk()->assertDontSee('توقيع عربي');
    }
}
