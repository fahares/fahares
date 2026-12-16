<?php

namespace Tests\Feature;

use App\Models\Cataloger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** A person with no picture shows a plain bust, not the initial of the name (step 14.680). */
class NoPictureTest extends TestCase
{
    use RefreshDatabase;

    public function test_avatar_of_a_user_without_picture_is_the_bust_not_the_initial()
    {
        $user = User::factory()->create(['name' => 'ظریف آزمون']);

        $html = Blade::render('<x-ui.avatar :user="$u" size="lg" />', ['u' => $user]);

        $this->assertStringContainsString('data-no-picture', $html);
        $this->assertStringNotContainsString('ظ', $html);
    }

    public function test_avatar_with_a_credit_name_and_without_a_user_is_the_bust()
    {
        $html = Blade::render('<x-ui.avatar :user="null" name="ظریف آزمون" />');

        $this->assertStringContainsString('data-no-picture', $html);
        $this->assertStringNotContainsString('ظ', $html);
    }

    public function test_staff_keeps_its_seal()
    {
        $html = Blade::render('<x-ui.avatar :user="null" kind="staff" />');

        $this->assertStringNotContainsString('data-no-picture', $html);
        $this->assertStringContainsString('text-gold', $html);
    }

    public function test_cataloger_page_without_picture_shows_the_bust_in_the_arch()
    {
        $cataloger = Cataloger::create(['name' => 'ظریف فهرست‌نگار', 'slug' => 'no-pic-' . uniqid()]);

        $this->get(route('catalogers.show', $cataloger))
            ->assertOk()
            ->assertSee('data-no-picture', false)
            ->assertDontSee('text-8xl', false);
    }
}
