<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Step 14.715: the error pages are the site's own, not Laravel's plain «404 | Not Found».
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unknown_address_shows_the_designed_404(): void
    {
        $this->get('/no-such-page-' . uniqid())
            ->assertNotFound()
            ->assertSee('این صفحه پیدا نشد')
            ->assertSee('name="q"', false)
            ->assertSee('noindex', false)
            ->assertDontSee('Not Found');
    }

    public function test_a_missing_record_shows_the_designed_404(): void
    {
        $this->get('/fa/manuscripts/999999999')
            ->assertNotFound()
            ->assertSee('این صفحه پیدا نشد');
    }

    public function test_a_server_error_page_stands_alone(): void
    {
        $html = view('errors.500', ['exception' => new HttpException(500)])->render();

        $this->assertStringContainsString('خطایی در سایت رخ داد', $html);
        $this->assertStringNotContainsString('/build/', $html);
    }
}
