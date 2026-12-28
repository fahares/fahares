<?php

namespace Tests\Feature;

use App\Auth\Permissions;
use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\User;
use App\Models\Work;
use App\Support\Phone;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Suggestions from signed-in users only, the phone number and the Persian name at sign-up (backlog items 74–76). */
class SignedInSuggestionsTest extends TestCase
{
    protected function manuscript(): Manuscript
    {
        $work = Work::create(['primary_title' => 'اثر آزمون ورود', 'clean_title' => 'اثر آزمون ورود', 'slug' => 'test-signin-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);

        return Manuscript::create(['work_id' => $work->id, 'shelfmark' => '۱۲۳', 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
    }

    protected function user(array $attributes = []): User
    {
        $verified = $attributes['verified'] ?? true;
        unset($attributes['verified']);
        $user = User::create($attributes + ['name' => 'پژوهشگر ورود', 'email' => 'signin-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        if ($verified) {
            $user->markEmailAsVerified();
        }

        return $user;
    }

    protected function suggestion(Manuscript $m): array
    {
        return ['type' => 'manuscript', 'id' => $m->id, 'kind' => 'general', 'suggested_value' => 'نکته‌ای دربارۀ این نسخه'];
    }

    public function test_guests_cannot_suggest_but_can_still_send_site_feedback()
    {
        Notification::fake();
        $m = $this->manuscript();

        $this->postJson('/suggestions', $this->suggestion($m))->assertUnauthorized();
        $this->post('/suggestions', $this->suggestion($m))->assertRedirect('/fa/login');
        $this->postJson('/suggestions', ['type' => 'manuscript', 'id' => $m->id, 'kind' => 'note', 'field_name' => 'observation', 'note' => ['text' => 'یادداشت مهمان']])->assertUnauthorized();
        $this->assertSame(0, FieldSuggestion::whereNotNull('suggestable_type')->count());

        // Site feedback stays open to guests, with its honeypot
        $this->postJson('/feedback', ['category' => 'bug', 'message' => 'جستجو کار نمی‌کند'])->assertOk();
        $this->postJson('/feedback', ['category' => 'bug', 'message' => 'هرزنامۀ خودکار', 'website' => 'spam'])->assertStatus(422);
        $this->assertSame(1, FieldSuggestion::where('kind', 'feedback')->count());

        // A guest sees the sign-in dialog, and the desk no longer asks for a guest name or email
        $this->get(route('manuscripts.show', $m))->assertOk()
            ->assertSee('برای ثبت آن یک ایمیل و گذرواژه بگذارید')
            ->assertDontSee('پیشنهادها به نام شما ثبت می‌شوند')
            ->assertDontSee('نتیجۀ داوری را به این ایمیل خبر دهید');
    }

    public function test_field_buttons_render_for_hover_with_the_toggle_hint_and_its_floating_copy()
    {
        // Backlog item 92: every field button is in the page (CSS reveals it on hover), tagged for the return after sign-in
        $this->get(route('manuscripts.show', $this->manuscript()))->assertOk()
            ->assertSee('data-suggest-field="shelfmark"', false)
            ->assertSee('suggest-btn', false)
            ->assertSee('x-data="suggestToggle"', false)
            // Step 14.156: one way in; step 14.603: it opens one window that asks what the reader wants to say, the
            // three-item menu is gone
            ->assertSee('مشارکت در این صفحه')
            ->assertDontSee('data-contribute-menu', false)
            ->assertSee('data-contribute-choices', false)
            ->assertSeeInOrder(['یک مقدار غلط است یا جا افتاده', 'چیزی می‌دانم که در صفحه نیست', 'دربارۀ کل این نسخه', 'در فهارس دو بار آمده است', 'چیز دیگری'])
            ->assertSee('هر جا ✎ می‌بینید')
            ->assertDontSee('نشانگر را روی هر فیلد ببرید');
    }

    /** Step 14.156: ready-made grounds instead of a required free text, and the form before the sign-in */
    public function test_the_form_offers_grounds_and_a_guest_reaches_it_before_signing_in()
    {
        $html = $this->get(route('manuscripts.show', $this->manuscript()))->assertOk()
            ->assertSee('این را از کجا می‌دانید؟')
            ->assertSee('ساخت حساب و ارسال پیشنهاد')
            ->assertDontSee('مستند و منبع (الزامی)')
            ->assertDontSee('ارسال به هیئت علمی')
            ->getContent();

        // The grounds reach the form's script; «نسخه را خودم دیده‌ام» is a copy's ground
        foreach (['غلط تایپی یا املایی است', 'نسخه را خودم دیده‌ام', 'در فهرست یا منبع چاپی چنین آمده', 'دلیل یا منبع دیگر'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        // The dialog has no name field any more
        $this->assertStringNotContainsString('id="name"', $html);
    }

    public function test_a_signed_in_user_suggests_under_their_account()
    {
        Notification::fake();
        $m = $this->manuscript();
        $user = $this->user();

        // Guest fields sent by an old page are ignored
        $this->actingAs($user)->postJson('/suggestions', $this->suggestion($m) + ['guest_name' => 'دیگری', 'guest_email' => 'x@example.com', 'notify_submitter' => 1])->assertOk();
        $s = FieldSuggestion::where('suggestable_id', $m->id)->sole();
        $this->assertSame([$user->id, $user->name, $user->email, false], [$s->user_id, $s->guest_name, $s->guest_email, $s->notify_submitter]);
    }

    public function test_the_name_waits_for_a_verified_email()
    {
        Notification::fake();
        $m = $this->manuscript();
        $user = $this->user(['verified' => false]);

        $this->actingAs($user)->postJson('/suggestions', $this->suggestion($m) + ['credit_name' => 'دکتر ورود'])->assertOk();
        $s = FieldSuggestion::where('suggestable_id', $m->id)->sole();
        $this->assertNull($s->credit_name);
        $this->assertSame('دکتر ورود', $s->held_credit_name);
        $this->get('/fa/my/suggestions')->assertSee('پس از')->assertSee('تأیید ایمیل');

        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get($url)->assertRedirect('/fa/my/suggestions')->assertSessionHas('success', fn ($msg) => str_contains($msg, 'نام شما کنار پیشنهادهایتان منتشر می‌شود'));
        $this->assertSame(['دکتر ورود', null], [$s->fresh()->credit_name, $s->fresh()->held_credit_name]);

        // Verified, a new name is published at once
        $this->post("/my/suggestions/{$s->id}/credit", ['credit_name' => 'نام تازه'])->assertSessionHas('success');
        $this->assertSame('نام تازه', $s->fresh()->credit_name);
    }

    public function test_phone_numbers_are_normalized_to_e164()
    {
        $cases = [
            '09121234567' => '+989121234567',
            '۰۹۱۲ ۱۲۳ ۴۵۶۷' => '+989121234567',
            '٠٩١٢-١٢٣-٤٥٦٧' => '+989121234567',
            '9121234567' => '+989121234567',
            '989121234567' => '+989121234567',
            '+98 912 123 4567' => '+989121234567',
            '+98 0912 123 4567' => '+989121234567',
            '0098 912 123 4567' => '+989121234567',
            '021 6640 1234' => '+982166401234',
            '+44 20 7946 0958' => '+442079460958',
            '0049 30 1234567' => '+49301234567',
        ];
        foreach ($cases as $input => $expected) {
            $this->assertSame($expected, Phone::normalize($input), $input);
        }
        foreach (['', 'abc', '0912', '12345678', '+98 912 123', '+0 123 4567', '+1234567890123456'] as $bad) {
            $this->assertNull(Phone::normalize($bad), $bad);
        }
    }

    public function test_sign_up_takes_an_optional_phone_and_returns_to_the_suggestion_form()
    {
        Notification::fake();
        $intended = '/manuscripts/1?suggest=field.copy_place';

        // The dialog's short form: no repeated password, a JSON answer with the address to follow
        $this->postJson('/register', $this->openedForm() + ['name' => 'علی آزمون', 'email' => 'dialog@example.com', 'password' => 'password123', 'phone' => '۰۹۱۲۱۲۳۴۵۶۷', 'intended' => $intended])
            ->assertOk()->assertJson(['redirect' => url($intended)]);
        $this->assertSame('+989121234567', User::where('email', 'dialog@example.com')->value('phone'));
        $this->assertAuthenticated();

        // The full form still checks the repeated password; a bad phone is refused; another site is never a target
        $this->post('/logout');
        $this->post('/register', $this->openedForm() + ['name' => 'آزمون', 'email' => 'full@example.com', 'password' => 'password123', 'password_confirmation' => 'other-pass', 'phone' => '0912'])
            ->assertSessionHasErrors(['password', 'phone']);
        $this->postJson('/register', $this->openedForm() + ['name' => 'آزمون', 'email' => 'far@example.com', 'password' => 'password123', 'intended' => '//evil.example/x'])
            ->assertOk()->assertJson(['redirect' => route('home')]);
        $this->assertNull(User::where('email', 'far@example.com')->value('phone'));
    }

    /** Step 14.156: the dialog asks for an email and a password only, and the waiting suggestion goes out at once */
    public function test_the_dialog_signs_up_without_a_name_and_hands_back_the_new_token()
    {
        Notification::fake();

        // No name: the account takes the part of the email before «@»; the answer carries the new session's token
        $token = $this->postJson('/register', $this->openedForm() + ['desk' => '1', 'email' => 'nameless@example.com', 'password' => 'password123'])
            ->assertOk()->assertJsonStructure(['redirect', 'csrf', 'name'])->assertJson(['name' => 'nameless'])->json('csrf');
        $this->assertSame(csrf_token(), $token);
        $this->assertSame('nameless', User::where('email', 'nameless@example.com')->value('name'));

        // The name written for the credit becomes the account's name
        $this->post('/logout');
        $this->postJson('/register', $this->openedForm() + ['desk' => '1', 'name' => 'زهرا آزمون', 'email' => 'named@example.com', 'password' => 'password123'])
            ->assertOk()->assertJson(['name' => 'زهرا آزمون']);

        // The full sign-up page still needs a name
        $this->post('/logout');
        $this->post('/register', $this->openedForm() + ['email' => 'full2@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertSessionHasErrors(['name']);
        $this->assertNull(User::where('email', 'full2@example.com')->first());
    }

    public function test_sign_in_pages_remember_where_to_return()
    {
        $this->get('/fa/login?intended=' . urlencode('/works/5?suggest=general'))->assertOk()->assertSessionHas('url.intended', url('/works/5?suggest=general'));
        $user = $this->user();
        $this->post('/login', ['email' => $user->email, 'password' => 'password123'])->assertRedirect(url('/works/5?suggest=general'));
    }

    public function test_the_registration_and_account_pages_ask_for_a_persian_name_and_an_optional_phone()
    {
        $hint = 'لطفاً نام و نام خانوادگی را به فارسی بنویسید';
        $note = 'فقط برای هماهنگی همکاری علمی؛ نمایش داده نمی‌شود.';
        $this->get('/fa/register')->assertOk()->assertSee($hint)->assertSee($note)->assertSee('name="phone"', false);

        $user = $this->user();
        $this->actingAs($user)->get('/fa/settings/profile')->assertOk()->assertSee($hint)->assertSee($note);
        $this->post('/settings/profile', ['name' => 'نام فارسی تازه', 'affiliation' => 'دانشگاه تهران', 'phone' => '+44 20 7946 0958'])->assertSessionHas('success');
        $this->assertSame(['نام فارسی تازه', 'دانشگاه تهران', '+442079460958'], [$user->fresh()->name, $user->fresh()->affiliation, $user->fresh()->phone]);
        $this->post('/settings/profile', ['name' => 'نام فارسی تازه', 'phone' => ''])->assertSessionHas('success');
        $this->assertNull($user->fresh()->phone);
    }

    public function test_the_phone_is_shown_only_in_the_panel_with_its_permission()
    {
        $user = $this->user(['phone' => '+989121234567', 'name' => 'پژوهشگر تلفن‌دار']);
        $m = $this->manuscript();
        FieldSuggestion::create(['suggestable_type' => Manuscript::class, 'suggestable_id' => $m->id, 'kind' => 'general', 'suggested_value' => 'نکته', 'status' => 'approved',
            'reviewed_at' => now(), 'user_id' => $user->id, 'guest_name' => $user->name, 'guest_email' => $user->email, 'credit_name' => $user->name]);

        // Never in a serialized user, nor on public pages
        $this->assertArrayNotHasKey('phone', $user->toArray());
        foreach (['/contributions', "/contributors/{$user->id}", route('manuscripts.show', $m)] as $page) {
            $this->get($page)->assertDontSee('9121234567');
        }

        $admin = $this->user(['role' => 'admin', 'name' => 'مدیر']);
        $this->actingAs($admin)->get("/admin/users/{$user->id}/edit")->assertOk()->assertSee('+989121234567');

        // An editor allowed to manage users still needs users.contact to see the number
        $editor = $this->user(['role' => 'editor', 'name' => 'داور']);
        $grants = Permissions::matrix();
        $grants['editor'][] = 'users.manage';
        Permissions::save($grants);
        $this->actingAs($editor)->get("/admin/users/{$user->id}/edit")->assertOk()->assertDontSee('9121234567');
        $grants['editor'][] = 'users.contact';
        Permissions::save($grants);
        $this->get("/admin/users/{$user->id}/edit")->assertOk()->assertSee('+989121234567');
    }

    public function test_existing_users_with_a_latin_name_are_asked_for_a_persian_one_until_they_change_or_keep_it()
    {
        $bar = 'data-persian-name-bar';
        $latin = $this->user(['name' => 'Ali Rezaei']);
        $this->actingAs($latin)->get('/fa')->assertOk()->assertSee($bar, false)->assertSee('Ali Rezaei');
        $this->get('/fa/settings/profile')->assertOk()->assertDontSee($bar, false);

        // Writing it in Persian ends the request; so does keeping it
        $this->post('/settings/profile', ['name' => 'علی رضایی'])->assertSessionHas('success');
        $this->get('/fa')->assertDontSee($bar, false);

        $abroad = $this->user(['name' => 'John Smith']);
        $this->actingAs($abroad)->post('/settings/profile/keep-name')->assertSessionHas('success');
        $this->assertNotNull($abroad->fresh()->name_kept_at);
        $this->get('/fa')->assertDontSee($bar, false);

        // A Persian name, or a guest, never sees it
        $this->actingAs($this->user(['name' => 'مریم احمدی']))->get('/fa')->assertDontSee($bar, false);
        $this->post('/logout');
        $this->get('/fa')->assertDontSee($bar, false);
    }

    public function test_users_with_a_latin_name_are_asked_once_by_notice_and_email()
    {
        Notification::fake();
        $latin = $this->user(['name' => 'Ali Rezaei']);
        $kept = $this->user(['name' => 'John Smith']);
        $kept->forceFill(['name_kept_at' => now()])->save();
        $persian = $this->user(['name' => 'مریم احمدی']);

        $this->artisan('fahares:ask-persian-names', ['--dry-run' => true])->expectsOutputToContain('Would notify 1 user(s).')->assertSuccessful();
        Notification::assertNothingSent();

        $this->artisan('fahares:ask-persian-names')->expectsOutputToContain('Notifying 1 user(s).')->assertSuccessful();
        // Sent as a direct message from its template, which the user can answer (backlog item 91)
        Notification::assertSentTo($latin, \App\Notifications\ThreadNotice::class, function ($n, $channels) use ($latin) {
            $mail = (string) $n->toMail($latin)->render();

            return $channels === ['database', 'mail'] && str_contains($mail, 'Ali Rezaei') && str_contains($mail, route('profile'))
                && $n->toArray($latin)['title'] === 'لطفاً نام خود را به فارسی بنویسید';
        });
        Notification::assertNotSentTo([$kept, $persian], \App\Notifications\ThreadNotice::class);

        // A user already asked, now or by the one-off notice before item 91, is not asked again
        $this->artisan('fahares:ask-persian-names', ['--dry-run' => true])->expectsOutputToContain('Would notify 0 user(s).');
        \App\Models\MessageThread::query()->delete();
        $latin->notifications()->create(['id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\PersianNameRequest', 'data' => []]);
        $this->artisan('fahares:ask-persian-names', ['--dry-run' => true])->expectsOutputToContain('Would notify 0 user(s).');
    }

    protected function fakeGoogle(string $id, string $email, string $name): void
    {
        config(['services.google.client_id' => 'test-client', 'services.google.client_secret' => 'x']);
        $google = (new \Laravel\Socialite\Two\User)->setRaw(['email_verified' => true])->map(['id' => $id, 'name' => $name, 'email' => $email]);
        $provider = \Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('user')->andReturn($google);
        $factory = \Mockery::mock(\Laravel\Socialite\Contracts\Factory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);
        \Laravel\Socialite\Facades\Socialite::swap($factory);
    }

    public function test_a_first_google_sign_in_with_a_latin_name_offers_to_complete_the_account_once()
    {
        $this->fakeGoogle('g-latin', 'latin@example.com', 'Ali Rezaei');
        session(['url.intended' => url('/works/3?suggest=note')]);
        $this->get('/auth/google/callback')->assertRedirect(route('account.complete'));
        $this->get(route('account.complete'))->assertOk()->assertSee('تکمیل حساب')->assertSee('Ali Rezaei');

        // Saved: the Persian name and the phone, then back where the user was going
        $this->post(route('account.complete.save'), ['name' => 'علی رضایی', 'phone' => '۰۹۱۲۱۲۳۴۵۶۷'])->assertRedirect(url('/works/3?suggest=note'));
        $user = User::where('email', 'latin@example.com')->sole();
        $this->assertSame(['علی رضایی', '+989121234567'], [$user->name, $user->phone]);

        // A later sign-in does not ask again; a Persian Google name or a skip never changes the account
        $this->post('/logout');
        $this->fakeGoogle('g-latin', 'latin@example.com', 'Ali Rezaei');
        $this->get('/auth/google/callback')->assertRedirect(route('home'));

        $this->post('/logout');
        $this->fakeGoogle('g-fa', 'farsi@example.com', 'مریم احمدی');
        $this->get('/auth/google/callback')->assertRedirect(route('home'));

        $this->post('/logout');
        $this->fakeGoogle('g-skip', 'skip@example.com', 'John Smith');
        $this->get('/auth/google/callback')->assertRedirect(route('account.complete'));
        $this->post(route('account.complete.save'), ['skip' => 1, 'name' => ''])->assertRedirect(route('home'));
        $this->assertSame('John Smith', User::where('email', 'skip@example.com')->value('name'));
    }
}
