<?php

namespace Tests\Feature;

use App\Models\HomeItem;
use App\Models\Page;
use App\Models\Post;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Step 14.656: the Arabic of the editorial content is written from a data file, and never over Arabic already there. */
class ArabicEditorialCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->file = 'storage/framework/testing/editorial-' . uniqid() . '.json';
        @mkdir(dirname(base_path($this->file)), 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink(base_path($this->file));
        parent::tearDown();
    }

    private function data(array $data): void
    {
        file_put_contents(base_path($this->file), json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    private function seedContent(): array
    {
        $page = Page::updateOrCreate(['slug' => 'about'], ['title' => 'درباره ما', 'body' => 'متن فارسی']);
        $item = HomeItem::create(['section' => 'treasures', 'title' => 'شمسه', 'subtitle' => 'برگ آغاز', 'image_path' => 'home/treasures/a.jpg', 'sort_order' => 1, 'is_active' => true]);
        Storage::disk('public')->put('posts/cover.jpg', 'cover');
        Storage::disk('public')->put('home/slides/s.jpg', 'slide');
        $post = Post::create(['title' => 'خبر', 'body' => 'متن خبر', 'body_format' => 'markdown', 'locale' => 'fa', 'published_at' => now()->subDay(), 'cover_path' => 'posts/cover.jpg']);
        $slide = HomeItem::create(['section' => 'slides', 'title' => 'خبر', 'image_path' => 'home/slides/s.jpg', 'link_url' => 'https://fahares.net/posts/' . $post->id, 'sort_order' => 2, 'is_active' => true]);

        $this->data([
            'settings' => ['home.headline@ar' => 'الموقع الشامل للمخطوطات'],
            'pages' => ['about' => ['title' => 'من نحن', 'body' => 'نص عربي', 'fa_sha1' => sha1('متن فارسی')], 'nowhere' => ['title' => 'x', 'body' => 'y']],
            'home_items' => [['id' => $item->id, 'fa' => 'شمسه', 'title' => 'شمسة', 'subtitle' => 'الورقة الأولى', 'credit' => null]],
            'posts' => [['of' => $post->id, 'fa' => 'خبر', 'title' => 'نبأ', 'byline' => null, 'summary' => 'موجز', 'body' => 'نص النبأ', 'fa_sha1' => sha1('متن خبر')]],
            'slides' => [['of' => $slide->id, 'fa' => 'خبر', 'title' => 'نبأ', 'post' => $post->id]],
        ]);

        return [$page, $item, $post, $slide];
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        [$page, , $post] = $this->seedContent();

        $this->artisan('editorial:arabic', ['--file' => $this->file])
            ->expectsOutputToContain('would write: 7, kept: 0, missing: 1')
            ->assertSuccessful();

        $this->assertSame(0, $page->translations()->count());
        $this->assertNull(SiteSetting::get('home.headline@ar'));
        $this->assertSame(1, Post::count());
        $this->assertSame(2, HomeItem::count());
    }

    public function test_it_writes_the_arabic_and_a_second_run_changes_nothing(): void
    {
        [$page, $item, $post, $slide] = $this->seedContent();

        $this->artisan('editorial:arabic', ['--file' => $this->file, '--write' => true])
            ->expectsOutputToContain('written: 7, kept: 0, missing: 1')
            ->assertSuccessful();

        $this->assertSame('الموقع الشامل للمخطوطات', SiteSetting::text('home.headline', 'ar'));
        $this->assertSame('من نحن', $page->fresh()->tr('title', 'ar'));
        $this->assertSame('نص عربي', $page->fresh()->tr('body', 'ar'));
        $this->assertSame('درباره ما', $page->fresh()->title);
        $this->assertSame('شمسة', $item->fresh()->tr('title', 'ar'));

        $arabic = Post::where('locale', 'ar')->sole();
        $this->assertSame($post->id, $arabic->translation_of_id);
        $this->assertSame('نبأ', $arabic->title);
        $this->assertEquals($post->published_at, $arabic->published_at);
        // a cover of its own, so deleting one post in the panel leaves the other's picture
        $this->assertNotSame($post->cover_path, $arabic->cover_path);
        $this->assertStringStartsWith("posts/{$arabic->id}/cover/", $arabic->cover_path);
        Storage::disk('public')->assertExists([$post->cover_path, $arabic->cover_path]);

        $arabicSlide = HomeItem::where('section', 'slides')->where('locales', 'ar')->sole();
        $this->assertSame('نبأ', $arabicSlide->title);
        $this->assertStringContainsString('/ar/posts/' . $arabic->id, $arabicSlide->link_url);
        $this->assertNotSame($slide->image_path, $arabicSlide->image_path);
        $this->assertSame('fa', $slide->fresh()->locales);
        $this->assertSame('خبر', $post->fresh()->title);

        \Illuminate\Support\Facades\Artisan::call('editorial:arabic', ['--file' => $this->file, '--write' => true]);
        $this->assertStringContainsString('written: 0, kept: 7, missing: 1', \Illuminate\Support\Facades\Artisan::output());
        $this->assertSame(1, Post::where('locale', 'ar')->count());
        $this->assertSame(1, HomeItem::where('locales', 'ar')->count());
    }

    public function test_arabic_written_in_the_panel_is_kept(): void
    {
        [$page] = $this->seedContent();
        $page->setTranslation('title', 'ar', 'عن الموقع');
        SiteSetting::put('home.headline@ar', 'نص المشرف');

        $this->artisan('editorial:arabic', ['--file' => $this->file, '--write' => true])->assertSuccessful();

        $this->assertSame('عن الموقع', $page->fresh()->tr('title', 'ar'));
        $this->assertSame('نص المشرف', SiteSetting::text('home.headline', 'ar'));
        $this->assertSame('نص عربي', $page->fresh()->tr('body', 'ar'));
    }

    public function test_a_persian_text_changed_since_is_reported(): void
    {
        [$page] = $this->seedContent();
        $page->update(['body' => 'متن فارسی تازه']);

        $this->artisan('editorial:arabic', ['--file' => $this->file])
            ->expectsOutputToContain('changed page about: the Persian body')
            ->assertSuccessful();
    }

    public function test_a_listed_phrase_of_the_persian_text_is_corrected_once(): void
    {
        [$page] = $this->seedContent();
        $data = json_decode(file_get_contents($this->file), true);
        $data['pages']['about']['fa_replace'] = [['متن فارسی', 'متن درست']];
        $data['pages']['about']['fa_sha1'] = sha1('متن درست');
        $this->data($data);

        $this->artisan('editorial:arabic', ['--file' => $this->file])->expectsOutputToContain('changed since: 0')->assertSuccessful();
        $this->assertSame('متن فارسی', $page->fresh()->body);

        $this->artisan('editorial:arabic', ['--file' => $this->file, '--write' => true])->assertSuccessful();
        $this->assertSame('متن درست', $page->fresh()->body);

        $this->artisan('editorial:arabic', ['--file' => $this->file, '--write' => true])
            ->expectsOutputToContain('written: 0')
            ->assertSuccessful();
        $this->assertSame('متن درست', $page->fresh()->body);
    }
}
