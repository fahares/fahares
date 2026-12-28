<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Step 14.858: a script that fills the sign-up form at once, or fills the field people do not see, gets no account */
class RegisterBotGuardTest extends TestCase
{
    private function form(array $change = []): array
    {
        return $change + $this->openedForm() + ['name' => 'Test', 'email' => 'bot-guard@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123'];
    }

    public function test_a_bots_sign_up_is_refused(): void
    {
        Notification::fake();
        $bots = [
            'honeypot' => ['website' => 'http://spam.example'],
            'too fast' => ['started' => encrypt(now()->timestamp)],
            'no time' => ['started' => null],
            'forged time' => ['started' => (string) now()->subMinute()->timestamp],
            'time as a list' => ['started' => ['x']],
        ];
        foreach ($bots as $case => $change) {
            $this->post('/register', $this->form($change))->assertSessionHasErrors('form');
            $this->postJson('/register', $this->form($change + ['desk' => '1']))->assertStatus(422)->assertJsonValidationErrors('form');
            $this->assertGuest();
            $this->assertFalse(User::where('email', 'bot-guard@example.com')->exists(), $case);
        }
        Notification::assertNothingSent();
    }

    public function test_a_person_signs_up_with_the_fields_the_page_gave(): void
    {
        Notification::fake();
        $html = $this->get('/fa/register')->assertOk()->assertSee('name="website"', false)->getContent();
        $this->assertSame(1, preg_match('/name="started" value="([^"]+)"/', $html, $m));

        // Too soon: the page says so and keeps its first time, so the next press a few seconds later is accepted
        $this->from('/fa/register')->post('/register', $this->form(['started' => $m[1]]))->assertRedirect('/fa/register');
        $this->get('/fa/register')->assertSee('ارسال پذیرفته نشد. چند لحظه بعد دوباره بفرستید.')->assertSee($m[1], false);

        $this->travel(5)->seconds();
        $this->post('/register', $this->form(['started' => $m[1]]))->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }
}
