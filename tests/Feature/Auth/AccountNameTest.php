<?php

namespace Tests\Feature\Auth;

use App\Models\Project;
use App\Models\User;
use App\Support\AccountName;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Step 14.861: an account with an unconfirmed email cannot put its own link in the site's mails or text on a public page */
class AccountNameTest extends TestCase
{
    private function user(string $name, bool $verified = false): User
    {
        $user = User::create(['name' => $name, 'email' => 'an-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'user']);
        if ($verified) {
            $user->markEmailAsVerified();
        }

        return $user;
    }

    public function test_a_name_with_a_web_address_is_refused(): void
    {
        Notification::fake();
        foreach (['برنده شدید https://evil.example/x', '[اینجا](//evil.example)', 'www.evil.example', 'Visit evil.com', 'جایزه evil.ru/x'] as $name) {
            $form = $this->openedForm() + ['name' => $name, 'email' => 'an-new@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'];
            $this->post('/register', $form)->assertSessionHasErrors('name');
            $this->postJson('/register', ['desk' => '1'] + $form)->assertStatus(422)->assertJsonValidationErrors('name');
        }
        $this->assertFalse(User::where('email', 'an-new@example.com')->exists());
        Notification::assertNothingSent();

        $user = $this->user('علی رضایی');
        $this->actingAs($user)->post('/settings/profile', ['name' => 'علی evil.com'])->assertSessionHasErrors('name');
        $this->post('/account/complete', ['name' => 'علی evil.com'])->assertSessionHasErrors('name');
        $this->assertSame('علی رضایی', $user->fresh()->name);
    }

    public function test_ordinary_names_are_accepted(): void
    {
        foreach (['دکتر علی رضایی', 'میم، الف', 'Dr.Smith', 'Md.Karim', 'J. R. Meyer', "O'Neil-Grant", 'م.ر. حسینی', 'فارق يلماز', 'A.Company'] as $name) {
            $this->assertFalse(AccountName::hasAddress($name), $name);
            $this->assertSame($name, AccountName::forMail($name));
        }
    }

    public function test_the_mails_print_a_stored_name_as_plain_text(): void
    {
        $names = ['جایزه [اینجا](https://evil.example/x)', '<a href="https://evil.example/x">جایزه</a>', '![x](//evil.example/x)', "جایزه [اینجا][1]\n\n[1]: //evil.example/x"];
        foreach ($names as $name) {
            $user = $this->user($name);
            foreach ([new VerifyEmail, new ResetPassword('token')] as $notice) {
                $html = (string) $notice->toMail($user)->render();
                $this->assertDoesNotMatchRegularExpression('~(?:href|src)="[^"]*evil~', $html, $name);
            }
        }
        $this->assertStringContainsString('علی رضایی گرامی', (string) (new VerifyEmail)->toMail($this->user('علی رضایی'))->render());
    }

    public function test_a_public_list_needs_a_verified_email(): void
    {
        $user = $this->user('پژوهشگر تازه');
        $project = Project::create(['user_id' => $user->id, 'title' => 'فهرست تبلیغی']);
        $this->actingAs($user)->get(route('desk.projects.show', $project))->assertOk()->assertSee('برای انتشار فهرست، نخست ایمیل خود را تأیید کنید.');
        $this->patchJson(route('desk.projects.share', $project), ['public' => true])->assertForbidden()->assertJsonStructure(['message']);
        $this->assertNull($project->fresh()->published_at);
        $this->patchJson(route('desk.projects.share', $project), ['link' => true])->assertOk();

        $user->markEmailAsVerified();
        $this->get(route('desk.projects.show', $project))->assertDontSee('برای انتشار فهرست، نخست ایمیل خود را تأیید کنید.');
        $this->patchJson(route('desk.projects.share', $project), ['public' => true])->assertOk();
        $this->assertNotNull($project->fresh()->published_at);
    }
}
