<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** A printed page the site has as an image only has an address, and goes on the desk from it or the viewer (step 14.849). */
class ImagePageTest extends TestCase
{
    use DatabaseTransactions;

    private string $code;

    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->code = 'image-page-' . uniqid();
        $this->source = Source::create(['code' => $this->code, 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست آزمایشی برگه', 'unit' => 'صفحه', 'volumes_count' => 2]);
    }

    protected function tearDown(): void
    {
        foreach (['', '-p2'] as $part) {
            File::deleteDirectory(storage_path("app/public/catalogs/{$this->code}{$part}"));
            foreach (['page-images:v2', 'page-volume', 'page-text'] as $key) {
                Cache::forget("{$key}:{$this->code}{$part}:1");
            }
        }
        parent::tearDown();
    }

    private function volume(array $pages, string $part = '', ?string $title = null): SourceVolume
    {
        $dir = storage_path("app/public/catalogs/{$this->code}{$part}/v01");
        File::ensureDirectoryExists($dir);
        foreach ($pages as $page) {
            File::put($dir . '/p' . str_pad($page, 4, '0', STR_PAD_LEFT) . '.webp', '');
        }

        return SourceVolume::create(['source_id' => $this->source->id, 'volume_number' => 1, 'facsimile_code' => $this->code . $part, 'title' => $title]);
    }

    private function user(): User
    {
        return User::create(['name' => 'کاربر برگه', 'email' => 'leaf-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => 'researcher']);
    }

    private function url(int $page): string
    {
        return route('source-pages.show', [$this->code, 1, $page]);
    }

    public function test_a_page_without_text_shows_its_image_and_turns_over_the_pages_without_one(): void
    {
        $this->volume([4, 5, 9]);
        $this->get($this->url(5))->assertOk()->assertSee('data-image-page', false)->assertSee("catalogs/{$this->code}/v01/p0005.webp", false)
            ->assertSee('noindex, nofollow', false)->assertSee('href="' . $this->url(4) . '"', false)->assertSee('href="' . $this->url(9) . '"', false)
            ->assertSee('data-bookmark', false)->assertDontSee('data-text-notes', false);
        // a page with no image, and a source whose images are not shown
        $this->get($this->url(6))->assertNotFound();
        $this->source->update(['metadata' => ['images' => false]]);
        $this->get($this->url(5))->assertNotFound();
    }

    public function test_the_text_takes_the_address_when_it_comes(): void
    {
        $volume = $this->volume([5, 6]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 5, 'text' => 'متن آزمایشی صفحه']);
        $this->get($this->url(5))->assertOk()->assertSee('data-printed-page', false)->assertDontSee('data-image-page', false);
        $this->get($this->url(6))->assertOk()->assertSee('data-image-page', false);
    }

    public function test_the_viewer_marks_a_page_and_the_desk_leads_to_it(): void
    {
        $volume = $this->volume([5, 6, 7]);
        $this->getJson("/api/page-images/{$this->code}/1")->assertOk()
            ->assertJson(['id' => $volume->id, 'page' => str_replace('/page/5', '/page/{page}', $this->url(5))]);
        $this->getJson(route('desk.bookmarks.volume', $volume->id))->assertUnauthorized();

        $user = $this->user();
        $this->actingAs($user);
        $this->assertSame('{"pages":{}}', $this->getJson(route('desk.bookmarks.volume', $volume->id))->assertOk()->getContent());
        $id = $this->postJson(route('desk.bookmarks.store'), ['type' => 'source-page', 'id' => $volume->id, 'page' => 6])->assertOk()->json('id');
        $this->getJson(route('desk.bookmarks.volume', $volume->id))->assertExactJson(['pages' => ['6' => $id]]);
        $this->get(route('desk', ['tab' => 'bookmarks']))->assertOk()->assertSee($this->url(6), false);
        $this->get($this->url(6))->assertOk()->assertSee('نشان‌شده</span>', false);

        // another reader does not see it
        $this->actingAs($this->user());
        $this->assertSame('{"pages":{}}', $this->getJson(route('desk.bookmarks.volume', $volume->id))->getContent());
    }

    public function test_the_next_pages_go_to_the_reading_queue(): void
    {
        $volume = $this->volume([5, 6, 9]);
        $this->actingAs($this->user())->postJson(route('desk.reading.following'), ['id' => $volume->id, 'page' => 5, 'count' => 10])
            ->assertOk()->assertJson(['added' => 2]);
    }

    public function test_the_parts_of_a_volume_have_an_address_each(): void
    {
        $first = $this->volume([5], '', 'جلد ۱/۱');
        $second = $this->volume([5, 8], '-p2', 'جلد ۱/۲');
        $url = Bookmark::describe($second->load('source'), 5)['url'];
        $this->assertSame($this->url(5) . '?v=' . $second->id, $url);
        $this->get($url)->assertOk()->assertSee("catalogs/{$this->code}-p2/v01/p0005.webp", false)->assertSee($this->url(8) . '?v=' . $second->id, false);
        // without the part: the first that has the page
        $this->get($this->url(5))->assertOk()->assertSee("catalogs/{$this->code}/v01/p0005.webp", false);
        $this->get($this->url(8))->assertOk()->assertSee("catalogs/{$this->code}-p2/v01/p0008.webp", false);
        $this->getJson("/api/page-images/{$this->code}-p2/1")->assertJson(['id' => $second->id, 'page' => str_replace('/page/5', '/page/{page}', $this->url(5)) . '?v=' . $second->id]);
        $this->assertNotSame($first->id, $second->id);
    }
}
