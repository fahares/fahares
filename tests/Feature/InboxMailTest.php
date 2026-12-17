<?php

namespace Tests\Feature;

use App\Messaging\Inbox\InboxFiler;
use App\Messaging\Inbox\InboxLetter;
use App\Messaging\Inbox\Mailbox;
use App\Messaging\Inbox\SenderCheck;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\User;
use App\Notifications\ThreadNotice;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Letters of signed-up users to the site's address, filed as threads on the admins' message pages (step 14.697) */
class InboxMailTest extends TestCase
{
    private const PASS = 'default: False [-3.10 / 11.00]; DMARC_POLICY_ALLOW(-0.50)[example.com,none];
	R_DKIM_ALLOW(-0.20)[example.com:s=sel]; R_SPF_ALLOW(-0.20)[+ip4:209.85.128.0/17]';

    protected function setUp(): void
    {
        parent::setUp();
        config(['notifications.inbox.host' => 'imap.test', 'notifications.inbox.address' => 'info@fahares.net', 'notifications.letter_delay_seconds' => 0]);
    }

    private function user(string $role = 'user', array $extra = []): User
    {
        $user = User::create($extra + ['name' => "کاربر {$role}", 'email' => $role . '-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => $role]);
        $user->forceFill(['email_verified_at' => $extra['email_verified_at'] ?? now()])->save();

        return $user;
    }

    /** A letter as it reaches the mailbox */
    private function letter(string $from, string $body = "سلام، در نسخۀ ۱۲ تاریخ کتابت اشتباه است.\n\nOn Mon, 1 Dec 2026, Fahares <info@fahares.net> wrote:\n> متن پیشین", array $headers = [], ?string $verdict = self::PASS, string $subject = 'دربارۀ نسخۀ ۱۲'): string
    {
        $lines = array_merge([
            'Return-Path: <' . $from . '>',
            'Received: from mail-ed1.google.com by mail.fahares.net with ESMTPS',
        ], $verdict !== null ? ['X-Spamd-Result: ' . $verdict] : [], [
            'From: =?UTF-8?B?' . base64_encode('نام کاربر') . '?= <' . $from . '>',
            'To: info@fahares.net',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: <' . uniqid('m', true) . '@mail.gmail.com>',
            'Date: Wed, 17 Dec 2026 10:00:00 +0000',
            'MIME-Version: 1.0',
        ], $headers);
        if (! array_filter($headers, fn ($h) => stripos($h, 'Content-Type:') === 0)) {
            $lines[] = 'Content-Type: text/plain; charset=UTF-8';
            $lines[] = 'Content-Transfer-Encoding: base64';
            $body = chunk_split(base64_encode($body));
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    /** Runs the command over these letters; returns the uids it removed */
    private function fetch(array $letters): array
    {
        $box = new class($letters) implements Mailbox
        {
            public array $removed = [];

            public function __construct(private array $letters) {}

            public function letters(int $limit): iterable
            {
                foreach (array_slice($this->letters, 0, $limit, true) as $uid => $raw) {
                    yield (string) $uid => $raw;
                }
            }

            public function remove(string $uid): void
            {
                $this->removed[] = $uid;
            }
        };
        $this->app->instance(Mailbox::class, $box);
        $this->artisan('messages:fetch-inbox')->assertSuccessful();

        return $box->removed;
    }

    public function test_a_users_letter_opens_a_thread_the_admins_answer_on_the_panel(): void
    {
        Notification::fake();
        $admin = $this->user('admin');
        $user = $this->user('user', ['name' => 'مریم احمدی']);

        $this->assertSame(['1'], $this->fetch([1 => $this->letter($user->email)]));

        $thread = MessageThread::sole();
        $this->assertSame(MessageThread::KIND_EMAIL, $thread->kind);
        $this->assertSame($user->id, $thread->user_id);
        $this->assertSame('دربارۀ نسخۀ ۱۲', $thread->subject);
        $letter = $thread->messages->sole();
        // The quoted history is cut
        $this->assertSame('سلام، در نسخۀ ۱۲ تاریخ کتابت اشتباه است.', $letter->body);
        $this->assertSame('email', $letter->via);
        $this->assertFalse((bool) $letter->is_staff);
        Notification::assertSentTo($admin, ThreadNotice::class, fn (ThreadNotice $n) => $n->type() === 'message.received');
        Notification::assertNotSentTo($user, ThreadNotice::class);

        $this->actingAs($admin)->get(route('admin.messages.index', ['filter' => 'email']))->assertOk()->assertSee('دربارۀ نسخۀ ۱۲')->assertSee('نامۀ تازه');
        $this->actingAs($admin)->get(route('admin.messages.show', $thread))->assertOk()->assertSee('تاریخ کتابت اشتباه است')->assertSee('info@fahares.net')->assertDontSee($user->email);
        $this->actingAs($user)->get(route('my.messages'))->assertSee('دربارۀ نسخۀ ۱۲');

        // The answer reaches the user like a direct message, with the thread's reply-to address
        $this->actingAs($admin)->post(route('admin.messages.reply', $thread), ['body' => 'سپاس؛ اصلاح شد.'])->assertRedirect();
        Notification::assertSentTo($user, ThreadNotice::class, fn (ThreadNotice $n) => $n->type() === 'admin.message');
        $this->actingAs($user)->get(route('my.messages.show', $thread))->assertOk()->assertSee('سپاس؛ اصلاح شد.')->assertSee('مدیریت فهارس');
    }

    public function test_a_letter_answering_an_open_thread_goes_on_in_it_and_a_letter_read_twice_is_filed_once(): void
    {
        Notification::fake();
        $user = $this->user();
        $first = $this->letter($user->email, 'نامۀ نخست');
        preg_match('~Message-ID: (<[^>]+>)~', $first, $m);
        $this->fetch([1 => $first, 2 => $first]);
        $this->assertSame(1, Message::count());

        $this->fetch([3 => $this->letter($user->email, 'نامۀ دوم', ['In-Reply-To: ' . $m[1], 'References: ' . $m[1]], subject: 'Re: نامۀ نخست')]);
        $thread = MessageThread::sole();
        $this->assertSame(['نامۀ نخست', 'نامۀ دوم'], $thread->messages->pluck('body')->all());

        // Once the thread is closed, an answer opens a new one
        $thread->update(['closed' => true]);
        $this->fetch([4 => $this->letter($user->email, 'نامۀ سوم', ['In-Reply-To: ' . $m[1]])]);
        $this->assertSame(2, MessageThread::count());

        // Another user's letter naming that thread does not join it
        $other = $this->user();
        $thread->update(['closed' => false]);
        $this->fetch([5 => $this->letter($other->email, 'نامۀ دیگری', ['In-Reply-To: ' . $m[1]])]);
        $this->assertSame(3, MessageThread::count());
        $this->assertSame(2, $thread->messages()->count());
    }

    public function test_only_an_authentic_letter_of_a_verified_user_is_filed_and_every_letter_leaves_the_mailbox(): void
    {
        Notification::fake();
        $user = $this->user();
        $unverified = $this->user('user', ['email_verified_at' => null]);
        $unverified->forceFill(['email_verified_at' => null])->save();

        $forged = 'default: True [12.00 / 11.00]; DMARC_POLICY_REJECT(2.00)[example.com : No valid SPF, No valid DKIM,reject]';
        $removed = $this->fetch([
            1 => $this->letter('guest@example.org'),
            2 => $this->letter($unverified->email),
            3 => $this->letter($user->email, verdict: null),
            4 => $this->letter($user->email, verdict: $forged),
            // a forged verdict put into the letter does not outweigh the mail server's own
            5 => $this->letter($user->email, headers: ['X-Spamd-Result: ' . self::PASS], verdict: $forged),
            6 => $this->letter($user->email, headers: ['Auto-Submitted: auto-replied']),
            7 => $this->letter($user->email, verdict: 'default: False [0.00 / 11.00]; DMARC_NA(0.00)[example.com]; R_DKIM_ALLOW(-0.20)[mailer.net:s=k1]'),
        ]);

        $this->assertSame(['1', '2', '3', '4', '5', '6', '7'], $removed);
        $this->assertSame(0, MessageThread::count());
        Notification::assertNothingSent();
    }

    public function test_a_domain_without_dmarc_passes_with_its_own_dkim_signature(): void
    {
        $letter = fn (string $from, string $verdict) => InboxLetter::parse($this->letter($from, verdict: $verdict));
        $this->assertTrue(SenderCheck::passes($letter('a@uni.example.edu', 'DMARC_NA(0.00)[uni.example.edu]; R_DKIM_ALLOW(-0.20)[other.net:s=a,example.edu:s=k1]')));
        $this->assertFalse(SenderCheck::passes($letter('a@uni.example.edu', 'DMARC_NA(0.00)[uni.example.edu]; R_DKIM_ALLOW(-0.20)[other.net:s=a]')));
        $this->assertFalse(SenderCheck::passes($letter('a@uni.example.edu', 'R_DKIM_ALLOW(-0.20)[uni.example.edu:s=a]; DMARC_POLICY_ALLOW(-0.50)[other.net,none]')));
        $this->assertTrue(SenderCheck::passes($letter('a@mail.example.com', 'DMARC_POLICY_ALLOW(-0.50)[example.com,quarantine]')));
    }

    public function test_pictures_and_pdfs_are_kept_and_other_files_named_under_the_letter(): void
    {
        Notification::fake();
        Storage::fake('public');
        $user = $this->user();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $body = implode("\r\n", [
            '--b1',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            quoted_printable_encode('تصویر صفحه پیوست است.'),
            '--b1',
            'Content-Type: image/png; name="page.png"',
            'Content-Disposition: attachment; filename="page.png"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode($png),
            '--b1',
            'Content-Type: application/x-msdownload; name="setup.exe"',
            'Content-Disposition: attachment; filename="setup.exe"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('MZ fake'),
            '--b1--',
            '',
        ]);
        $this->fetch([1 => $this->letter($user->email, $body, ['Content-Type: multipart/mixed; boundary="b1"'])]);

        $letter = Message::sole();
        $this->assertStringStartsWith('تصویر صفحه پیوست است.', $letter->body);
        $this->assertStringContainsString('〔پیوست «setup.exe»', $letter->body);
        $this->assertSame(['page.png'], $letter->attachments->pluck('filename')->all());
        Storage::disk('public')->assertExists($letter->attachments->first()->path);
    }

    public function test_without_a_host_nothing_is_read(): void
    {
        config(['notifications.inbox.host' => null]);
        $this->artisan('messages:fetch-inbox')->expectsOutputToContain('No inbox is set')->assertSuccessful();
        $this->assertSame('mail:' . sha1('x@y'), InboxFiler::token('x@y'));
    }
}
