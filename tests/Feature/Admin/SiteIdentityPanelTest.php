<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Seo;
use App\Support\SiteIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** «هویت سایت»: the title, introduction, logo, share image and contacts set in the panel (step 14.879). */
class SiteIdentityPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        SiteSetting::remove('site.tagline');
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $this->actingAs($admin);
    }

    protected function tearDown(): void
    {
        SiteSetting::remove('site.tagline');
        parent::tearDown();
    }

    private function save(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('admin.identity.index'))->put(route('admin.identity.update'), $data);
    }

    public function test_a_new_title_reaches_the_page_the_introduction_and_the_emails(): void
    {
        $this->get(route('admin.identity.index'))->assertOk()->assertSee(SiteIdentity::TAGLINE);
        $this->save(['texts' => ['fa' => ['tagline' => ' عنوان  آزمایشی '], 'ar' => ['tagline' => 'عنوان عربي']]])->assertSessionHasNoErrors();

        $html = $this->get(route('home'))->assertOk()->getContent();
        $this->assertStringContainsString('<title>فهارس | عنوان آزمایشی</title>', $html);
        $this->assertStringContainsString('content="فهارس، عنوان آزمایشی جهان اسلام است:', $html);
        $this->assertStringNotContainsString(SiteIdentity::TAGLINE, $html);
        $this->assertSame('عنوان آزمایشی', Seo::siteSchema()[0]['alternateName']);
        $this->assertStringContainsString('عنوان آزمایشی', $this->get(route('admin.mail.preview'))->getContent());

        app()->setLocale('ar');
        $this->assertSame('عنوان عربي', SiteIdentity::tagline());
        app()->setLocale('fa');

        // the default picture still has the old title on it
        $this->get(route('admin.identity.index'))->assertSee('روی تصویر اشتراک‌گذاری نوشته شده است');
        $this->assertSame('عنوان آزمایشی', AuditLog::where('action', 'site_identity')->sole()->new_values['site.tagline']);
    }

    public function test_an_empty_field_or_the_default_itself_keeps_no_row(): void
    {
        $this->save(['texts' => ['fa' => ['tagline' => 'عنوان دیگر']], 'email' => 'other@example.org']);
        $this->save(['texts' => ['fa' => ['tagline' => SiteIdentity::TAGLINE]], 'email' => '']);

        $this->assertSame(0, SiteSetting::where('key', 'like', 'site.%')->count());
        $this->assertSame(SiteIdentity::TAGLINE, SiteIdentity::tagline());
        $this->assertSame(config('contact.email'), SiteIdentity::email());
    }

    public function test_an_uploaded_logo_is_kept_in_every_size_and_used_everywhere(): void
    {
        $this->save(['logo' => UploadedFile::fake()->image('logo.png', 600, 600)])->assertSessionHasNoErrors();

        $folder = SiteIdentity::stored('logo');
        foreach (SiteIdentity::LOGO_SIZES as $size) {
            $this->assertSame([$size, $size], array_slice(getimagesizefromstring(Storage::disk('public')->get("{$folder}/{$size}.png")), 0, 2));
        }
        $html = $this->get(route('home'))->getContent();
        $this->assertStringContainsString("storage/{$folder}/180.png", $html);
        $this->assertStringContainsString(route('manifest'), $html);
        $this->assertStringNotContainsString('images/brand/shamseh', $html);
        $this->assertStringNotContainsString('favicon.ico', $html);
        $this->assertStringContainsString("storage/{$folder}/512.png", $this->get(route('manifest'))->assertOk()->getContent());
        $this->assertStringContainsString("storage/{$folder}/180.png", $this->get(route('admin.mail.preview'))->getContent());

        // back to the default; the files stay, since sent emails point at them
        $this->save(['reset_logo' => 1]);
        $this->assertStringContainsString('images/brand/shamseh-180.png', $this->get(route('home'))->getContent());
        Storage::disk('public')->assertExists("{$folder}/180.png");
    }

    public function test_a_share_image_is_cut_to_the_shape_of_link_previews(): void
    {
        $this->save(['share_image' => UploadedFile::fake()->image('share.png', 1600, 1600)])->assertSessionHasNoErrors();

        $path = SiteIdentity::stored('share_image');
        $this->assertSame([1200, 630], array_slice(getimagesizefromstring(Storage::disk('public')->get($path)), 0, 2));
        $this->assertStringContainsString("storage/{$path}", $this->get(route('home'))->getContent());
    }

    public function test_pictures_of_the_wrong_shape_or_kind_are_refused(): void
    {
        $this->save(['logo' => UploadedFile::fake()->image('wide.png', 900, 600)])->assertSessionHasErrors('logo');
        $this->save(['logo' => UploadedFile::fake()->image('small.png', 100, 100)])->assertSessionHasErrors('logo');
        $this->save(['logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])->assertSessionHasErrors('logo');
        $this->save(['share_image' => UploadedFile::fake()->image('small.png', 800, 400)])->assertSessionHasErrors('share_image');
        $this->assertFalse(SiteIdentity::hasOwnLogo());
    }

    public function test_the_contacts_are_those_of_the_panel(): void
    {
        $this->save(['email' => 'desk@example.org', 'phones' => [
            ['number' => ''],
            ['number' => '+۹۸ ۹۱۲ ۰۰۰ ۰۰۰۰', 'label' => 'دفتر', 'whatsapp' => 1, 'eitaa' => '@desk'],
        ]])->assertSessionHasNoErrors();

        $this->assertSame([['number' => '+989120000000', 'label' => 'دفتر', 'whatsapp' => true, 'telegram' => false, 'eitaa' => 'desk']], SiteIdentity::phones());
        $this->get(route('contact'))->assertOk()->assertSee('mailto:desk@example.org', false)->assertSee('https://wa.me/989120000000', false)
            ->assertSee('https://eitaa.com/desk', false)->assertDontSee('info@fahares.net')->assertDontSee('https://t.me/+989120000000', false);

        $this->save(['phones' => [['number' => '0912', 'label' => 'x']]])->assertSessionHasErrors('phones.0.number');
        $this->save(['phones' => [['number' => '+989120000000']]])->assertSessionHasErrors('phones.0.label');
        $this->save(['phones' => [['number' => '']]]);
        $this->assertSame(config('contact.phones'), SiteIdentity::phones());
    }

    public function test_only_those_who_manage_the_home_page_reach_it(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get(route('admin.identity.index'))->assertForbidden();
        $this->save(['email' => 'x@example.org'])->assertForbidden();
        auth()->logout();
        $this->get(route('admin.identity.index'))->assertRedirect();
    }
}
