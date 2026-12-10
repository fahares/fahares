<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\TextLink;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A reader's link from a piece of a source's text to a record of the site, and its review (step 14.591, backlog item 119). */
class TextLinksTest extends TestCase
{
    use DatabaseTransactions;

    private function user(string $role = 'researcher'): User
    {
        $user = User::create(['name' => 'پیونددهنده', 'email' => 'tl-' . uniqid() . '@example.com', 'password' => 'password123', 'role' => $role]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    public function test_a_readers_link_is_reviewed_then_marked_in_the_text_and_listed_on_the_record(): void
    {
        $source = Source::create(['code' => 'tlk-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ پیوند خواننده', 'unit' => 'صفحه', 'volumes_count' => 3, 'metadata' => ['images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 77, 'text' => 'تألیف الشیخ جعفر کاشف الغطاء النجفی المتوفی سنة ۱۲۲۸']);
        $person = Person::create(['name' => 'جعفر کاشف الغطاء آزمایشی', 'normalized_name' => 'جعفر کاشف الغطا ازمایشی', 'slug' => 'tlk-' . uniqid()]);
        $pageUrl = route('source-pages.show', [$source->code, 3, 77]);
        $body = [
            'link' => ['type' => 'source-page', 'id' => $volume->id, 'page' => 77],
            'anchor' => ['quote' => 'الشیخ جعفر کاشف الغطاء', 'prefix' => 'تالیف', 'suffix' => 'النجفی'],
            'target' => ['type' => 'person', 'id' => $person->id], 'credit_name' => 'ج. خواننده',
        ];

        // a guest may not; a reader may, and waits for review
        $this->postJson(route('text-links.store'), $body)->assertUnauthorized();
        $reader = $this->user();
        $this->actingAs($reader);
        $link = $this->postJson(route('text-links.store'), $body)->assertOk()->assertJson(['status' => 'pending', 'mine' => true])->json();
        $this->assertSame($person->name, $link['target']['label']);
        $this->postJson(route('text-links.store'), $body)->assertOk()->assertJson(['link' => $link['link']]);
        $this->assertSame(1, TextLink::where('user_id', $reader->id)->count());
        $this->postJson(route('text-links.store'), ['target' => ['type' => 'work', 'id' => 999999999]] + $body)->assertStatus(422);
        $this->get($pageUrl)->assertSee('data-text-link-button', false);

        auth()->logout();
        $this->get(route('people.show', $person))->assertOk()->assertDontSee('data-reader-links', false);

        // reviewed and published
        $reviewer = $this->user('admin');
        $this->actingAs($reviewer)->get(route('admin.text-links.index'))->assertOk()->assertSee('الشیخ جعفر کاشف الغطاء')->assertSee($person->name);
        $this->post(route('admin.text-links.review', $link['link']), ['decision' => 'publish'])->assertRedirect();
        $this->assertSame(1, $reader->notifications()->count());

        auth()->logout();
        $this->get(route('people.show', $person))->assertOk()->assertSee('data-reader-links', false)->assertSee('ج. خواننده')->assertSee('الشیخ جعفر کاشف الغطاء');
        $this->get(route('sources.show', $source->code))->assertOk();

        // another reader cannot delete it; its maker can
        $this->actingAs($this->user())->deleteJson(route('text-links.destroy', $link['link']))->assertNotFound();
        $this->actingAs($reader)->deleteJson(route('text-links.destroy', $link['link']))->assertOk();
        $this->assertNull(TextLink::find($link['link']));
    }

    public function test_one_who_may_publish_links_at_once_and_a_lost_piece_is_marked(): void
    {
        $source = Source::create(['code' => 'tlk-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ پیوند ویراستار', 'unit' => 'صفحه', 'volumes_count' => 1, 'metadata' => ['images' => false]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 5, 'text' => 'نسخه‌ای در کتابخانۀ آستان قدس']);
        $this->actingAs($this->user('admin'));
        $link = $this->postJson(route('text-links.store'), [
            'link' => ['type' => 'source-page', 'id' => $volume->id, 'page' => 5], 'anchor' => ['quote' => 'کتابخانۀ آستان قدس'],
            'target' => ['type' => 'source', 'id' => $source->id],
        ])->assertOk()->assertJson(['status' => 'published'])->json();

        DB::table('source_pages')->where('source_volume_id', $volume->id)->update(['text' => 'متنی دیگر']);
        $this->artisan('desk:check-anchors')->assertSuccessful();
        $this->assertTrue(TextLink::find($link['link'])->lost);
    }
}
