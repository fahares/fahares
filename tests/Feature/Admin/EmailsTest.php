<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\SiteSetting;
use App\Models\User;
use App\Notifications\EmailSamples;
use App\Notifications\EmailTest;
use App\Notifications\EmailTexts;
use App\Support\Locales;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Step 14.877: every email of the site in the panel, with a preview, a test sending and the editable texts. */
class EmailsTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('site_settings');
        $this->admin = User::factory()->create(['name' => 'مدیر آزمون', 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        Cache::forget('site_settings');
        parent::tearDown();
    }

    private function put_(string $email, array $data, string $route = 'update')
    {
        return $this->actingAs($this->admin)->put(route("admin.mail.emails.{$route}", $email), $data);
    }

    public function test_every_type_that_can_be_mailed_has_a_sample(): void
    {
        $types = array_keys(array_filter(config('notifications.types'), fn ($t) => array_key_exists('mail', $t['channels'])));

        $this->assertSame([], array_values(array_diff($types, array_column(EmailSamples::EMAILS, 2))));
        $this->assertSame([], array_diff(array_filter(array_column(EmailSamples::EMAILS, 2)), $types));
        $this->assertSame([], array_diff(array_keys(EmailTexts::EMAILS), array_keys(EmailSamples::EMAILS)));
    }

    public function test_every_sample_is_drawn_in_each_of_its_languages(): void
    {
        $users = User::count();
        foreach (EmailSamples::EMAILS as $email => [, $label]) {
            foreach (EmailSamples::locales($email) as $locale) {
                $html = $this->actingAs($this->admin)->get(route('admin.mail.emails.preview', ['email' => $email, 'locale' => $locale]))->assertOk()->getContent();
                $this->assertStringContainsString('lang="' . $locale . '"', $html, $email);
                $this->assertDoesNotMatchRegularExpression('/\{[^{}\n]*[\x{0600}-\x{06FF}][^{}\n]*\}/u', strip_tags($html), "{$email}: an unfilled token");
                $this->assertStringNotContainsString('رکورد حذف‌شده', $html, $email);
            }
            $this->actingAs($this->admin)->get(route('admin.mail.emails.show', $email))->assertOk()->assertSee($label);
        }
        $this->assertSame($users, User::count());
        $this->actingAs($this->admin)->get(route('admin.mail.emails.index'))->assertOk()->assertSee('ویرایش‌پذیر');
    }

    /** The words of a notice are written where it is sent; a sample that no longer has the same words misleads. */
    public function test_the_samples_say_what_the_code_sends(): void
    {
        $code = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if (str_ends_with((string) $file, '.php') && basename((string) $file) !== 'EmailSamples.php') {
                $code .= file_get_contents((string) $file);
            }
        }
        $samples = file_get_contents(app_path('Notifications/EmailSamples.php'));
        preg_match_all("/(?:__|trans_choice)\('([^']+)'/u", $samples, $sentences);
        preg_match_all("/self::staff\('[a-z_.]+', '([^']+)'/u", $samples, $headings);
        // made-up data, and headings with a name or a command in them
        $own = ['پژوهشگر نمونه', 'پاسخ پژوهشگر نمونه به پیام «سپاس از همکاری شما»', 'نامۀ پژوهشگر نمونه به ', 'پایان دستور: scout:import'];
        foreach (array_diff([...$sentences[1], ...$headings[1]], $own, ['کاربر', 'ویراستار', 'اثر']) as $text) {
            $this->assertStringContainsString($text, $code, "«{$text}» is in no email any more: correct EmailSamples");
        }
    }

    public function test_an_edited_text_is_what_the_email_says(): void
    {
        $texts = ['subject' => 'گذرواژۀ تازه', 'heading' => 'سلام', 'body' => "{نام} عزیز\r\n\r\nبند دوم", 'action' => 'ادامه', 'after' => ''];
        $this->put_('auth.reset', $texts)->assertSessionHasNoErrors()->assertRedirect();

        $mail = (new ResetPassword('tok'))->toMail($this->admin);
        $this->assertSame('گذرواژۀ تازه | فهارس', $mail->subject);
        $this->assertSame('سلام', $mail->greeting);
        $this->assertSame(['مدیر آزمون عزیز', 'بند دوم'], $mail->introLines);
        $this->assertSame('ادامه', $mail->actionText);
        $this->assertStringContainsString('tok', $mail->actionUrl);
        $this->assertStringContainsString('۶۰ دقیقه', $mail->outroLines[0]);
        $this->assertSame(1, AuditLog::where('action', 'mail_template')->where('user_id', $this->admin->id)->count());

        // the other language keeps its own text
        $this->assertNotSame('سلام', Locales::in('ar', fn () => (new ResetPassword('tok'))->toMail($this->admin)->greeting));

        $this->put_('auth.reset', ['reset' => 1])->assertRedirect();
        $this->assertSame('بازیابی گذرواژه', (new ResetPassword('tok'))->toMail($this->admin)->greeting);
        $this->assertFalse(SiteSetting::where('key', 'like', 'mailtext.%')->exists());
    }

    public function test_a_text_equal_to_the_default_is_not_kept(): void
    {
        $this->put_('auth.reset', EmailTexts::defaults('auth.reset'))->assertSessionHasNoErrors();

        $this->assertFalse(SiteSetting::where('key', 'like', 'mailtext.%')->exists());
    }

    public function test_a_lost_or_unknown_token_is_refused(): void
    {
        $this->put_('account.password_changed', ['body' => 'گذرواژه عوض شد.'])->assertSessionHasErrors('body');
        $this->put_('auth.reset', ['body' => '{ناشناخته} سلام'])->assertSessionHasErrors('body');
        $this->assertFalse(SiteSetting::where('key', 'like', 'mailtext.%')->exists());
    }

    public function test_a_security_notice_carries_the_edited_text(): void
    {
        $this->put_('account.password_changed', ['heading' => 'عنوان تازه', 'body' => 'در {تاریخ} عوض شد.'])->assertSessionHasNoErrors();
        Notification::fake();
        $member = User::factory()->create();
        $member->update(['password' => 'another-password-1']);

        Notification::assertSentTo($member, \App\Notifications\Notice::class, fn ($n) => $n->noticeType === 'account.security'
            && $n->heading === 'عنوان تازه' && str_starts_with($n->lines[0], 'در ') && ! str_contains($n->lines[0], '{'));
    }

    public function test_the_draft_is_shown_without_being_saved(): void
    {
        $this->put_('auth.verify', ['heading' => 'پیش‌نویس <b>', 'body' => 'متن'], 'preview')->assertOk()->assertSee('پیش‌نویس')->assertDontSee('پیش‌نویس <b>', false);
        $this->assertFalse(SiteSetting::where('key', 'like', 'mailtext.%')->exists());
        $this->assertSame('تأیید نشانی ایمیل', EmailTexts::texts('auth.verify')['heading']);
    }

    public function test_the_test_email_goes_to_the_signed_in_user_alone(): void
    {
        $sent = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($e) use (&$sent) {
            $sent[] = $e->message;
        });
        $this->actingAs($this->admin)->post(route('admin.mail.emails.test', 'admin.message'))->assertRedirect()->assertSessionHas('success');

        $this->assertCount(1, $sent);
        $this->assertSame([$this->admin->email], array_map(fn ($a) => $a->getAddress(), $sent[0]->getTo()));
        $this->assertSame([], $sent[0]->getReplyTo());
        $this->assertStringStartsWith('[آزمایشی] ', $sent[0]->getSubject());
    }

    public function test_only_the_permission_opens_it_and_other_texts_stay_in_the_code(): void
    {
        $this->put_('suggestion.approved', ['heading' => 'x'])->assertNotFound();
        $this->actingAs($this->admin)->get('/admin/mail-template/emails/none')->assertNotFound();

        $member = User::factory()->create(['role' => 'user']);
        $this->assertContains($this->actingAs($member)->get(route('admin.mail.emails.index'))->status(), [302, 403, 404]);
        Notification::fake();
        $this->actingAs($member)->post(route('admin.mail.emails.test', 'digest'));
        Notification::assertNotSentTo($member, EmailTest::class);
    }
}
