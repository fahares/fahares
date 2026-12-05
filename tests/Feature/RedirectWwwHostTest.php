<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Step 14.538: www.fahares.net redirects for good to the same address on fahares.net. */
class RedirectWwwHostTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://fahares.net']);
        Route::get('/__test-www', fn () => 'page');
        Route::post('/__test-www', fn () => 'posted');
    }

    public function test_a_www_page_moves_to_the_same_address_on_the_site_host(): void
    {
        $this->get('https://www.fahares.net/__test-www?sort=date&q=%D8%B4%D8%B1%D8%AD')
            ->assertStatus(301)
            ->assertRedirect('https://fahares.net/__test-www?sort=date&q=%D8%B4%D8%B1%D8%AD');
        $this->get('http://WWW.fahares.net/')->assertStatus(301)->assertRedirect('https://fahares.net/');
    }

    public function test_a_form_sent_to_www_keeps_its_method(): void
    {
        $this->post('https://www.fahares.net/__test-www')
            ->assertStatus(308)
            ->assertRedirect('https://fahares.net/__test-www');
    }

    public function test_the_site_host_and_other_hosts_are_served(): void
    {
        $this->get('https://fahares.net/__test-www')->assertOk()->assertSee('page');
        $this->get('http://localhost/__test-www')->assertOk();
        $this->get('https://www2.fahares.net/__test-www')->assertOk();
    }
}
