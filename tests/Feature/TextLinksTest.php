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

    public function test_a_piece_is_linked_to_a_page_of_another_source(): void
    {
        // step 14.693: the source the text is in, and another of two volumes, whose volume 2 has pages 118–121
        $here = Source::create(['code' => 'tlp-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'فهرستوارۀ متن پیوند', 'unit' => 'صفحه', 'volumes_count' => 1, 'metadata' => ['images' => false]]);
        $hereVolume = SourceVolume::create(['source_id' => $here->id, 'volume_number' => 1]);
        DB::table('source_pages')->insert(['source_volume_id' => $hereVolume->id, 'page' => 9, 'text' => 'و انظر ما ذکره صاحب الذریعة فی الجزء الثانی']);
        $other = Source::create(['code' => 'tlq-' . random_int(1000, 9999), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20,
            'title' => 'منبع صفحۀ مقصد', 'unit' => 'صفحه', 'volumes_count' => 2, 'metadata' => ['images' => false]]);
        $first = SourceVolume::create(['source_id' => $other->id, 'volume_number' => 1]);
        DB::table('source_pages')->insert(['source_volume_id' => $first->id, 'page' => 3, 'text' => 'آغاز جلد نخست']);
        $second = SourceVolume::create(['source_id' => $other->id, 'volume_number' => 2]);
        foreach ([118, 119, 120, 121] as $p) {
            DB::table('source_pages')->insert(['source_volume_id' => $second->id, 'page' => $p, 'text' => 'متن صفحۀ ' . $p . ' از جلد دوم']);
        }
        $body = [
            'link' => ['type' => 'source-page', 'id' => $hereVolume->id, 'page' => 9],
            'anchor' => ['quote' => 'صاحب الذریعة فی الجزء الثانی', 'prefix' => 'ذکره', 'suffix' => ''],
            'target' => ['type' => 'page', 'id' => $second->id, 'page' => 120], 'credit_name' => 'خوانندۀ صفحه',
        ];
        $reader = $this->user();
        $this->actingAs($reader);

        // the picker's volumes, by id or by code, each with its pages
        $volumes = $this->getJson(route('text-links.volumes', ['code' => $other->code]))->assertOk()->json();
        $this->assertSame($other->id, $volumes['source']['id']);
        $this->assertSame([[1, 3, 3], [2, 118, 121]], array_map(fn ($v) => [$v['number'], $v['first'], $v['last']], $volumes['volumes']));
        $this->getJson(route('text-links.volumes', ['source' => $other->id]))->assertOk()->assertJsonCount(2, 'volumes');

        // a page the volume does not have, or no page, is refused
        $this->postJson(route('text-links.store'), ['target' => ['type' => 'page', 'id' => $second->id, 'page' => 500]] + $body)->assertStatus(422);
        $this->postJson(route('text-links.store'), ['target' => ['type' => 'page', 'id' => $second->id]] + $body)->assertStatus(422);
        $this->assertSame(0, TextLink::where('user_id', $reader->id)->count());

        $link = $this->postJson(route('text-links.store'), $body)->assertOk()->assertJson(['status' => 'pending'])->json();
        $pageUrl = route('source-pages.show', [$other->code, 2, 120]);
        $this->assertSame('منبع صفحۀ مقصد، ج ۲، ص ۱۲۰', $link['target']['label']);
        $this->assertSame($pageUrl, $link['target']['url']);
        $this->assertSame(120, TextLink::find($link['link'])->target_page);
        // another page of the same volume is another link
        $this->postJson(route('text-links.store'), ['target' => ['type' => 'page', 'id' => $second->id, 'page' => 121]] + $body)->assertOk();
        $this->assertSame(2, TextLink::where('user_id', $reader->id)->count());

        // the panel shows the page, and publishing it marks it in the text and lists it on the page linked to
        $this->actingAs($this->user('admin'))->get(route('admin.text-links.index'))->assertOk()
            ->assertSee('منبع صفحۀ مقصد، ج ۲، ص ۱۲۰')->assertSee($pageUrl, false);
        $this->post(route('admin.text-links.review', $link['link']), ['decision' => 'publish'])->assertRedirect();
        auth()->logout();
        $this->get(route('source-pages.show', [$here->code, 1, 9]))->assertOk()->assertSee('منبع صفحۀ مقصد، ج ۲، ص ۱۲۰');
        $this->get($pageUrl)->assertOk()->assertSee('data-reader-links', false)->assertSee('خوانندۀ صفحه')->assertSee('صاحب الذریعة فی الجزء الثانی');
        $this->get(route('source-pages.show', [$other->code, 2, 121]))->assertOk()->assertDontSee('data-reader-links', false);

        // in a source of one volume the volume is not named
        $this->assertSame('فهرستوارۀ متن پیوند، ص ۹', TextLink::pageRow($hereVolume, 9)['label']);
    }
}
