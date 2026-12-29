<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\HomeItem;
use App\Models\Page;
use App\Models\Post;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Step 14.634 (backlog item 138): editorial content in each language. Posts and announcements have a row for each
 * language; pages, home items and the home page's texts are one row with their texts for other languages beside them.
 * Arabic is a beta language in the tests (phpunit.xml); the tests that need it open to everyone say so.
 */
class EditorialLocalesTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.posts_public' => true]);
        Storage::fake('public');
        $this->admin = User::create(['name' => 'Admin Tester', 'email' => 'test-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
    }

    private function open(): void
    {
        config(['locales.supported.ar.status' => 'public']);
    }

    private function makePost(string $title, string $locale, array $more = []): Post
    {
        return Post::create($more + ['title' => $title, 'body' => 'متن ' . $title, 'locale' => $locale, 'published_at' => now()->subDay()]);
    }

    private function notice(string $title, ?string $locale, array $more = []): Announcement
    {
        return Announcement::create($more + [
            'title' => $title, 'body' => 'متن', 'style' => 'card', 'audience' => 'all', 'days' => 14, 'is_active' => true,
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(14), 'locale' => $locale,
        ]);
    }

    // ---- posts ----------------------------------------------------------------------------------------------------

    public function test_the_posts_index_lists_the_posts_of_its_own_language(): void
    {
        $this->open();
        $this->makePost('یادداشت فارسی نمونه', 'fa');
        $this->makePost('تدوينة عربية نموذجية', 'ar');

        $this->get('/fa/posts')->assertOk()->assertSee('یادداشت فارسی نمونه')->assertDontSee('تدوينة عربية نموذجية');
        $this->get('/ar/posts')->assertOk()->assertSee('تدوينة عربية نموذجية')->assertDontSee('یادداشت فارسی نمونه');
    }

    public function test_a_post_of_the_other_language_redirects_to_its_own_address_or_is_missing_when_that_language_is_closed(): void
    {
        $arabic = $this->makePost('تدوينة عربية', 'ar');
        $persian = $this->makePost('یادداشت فارسی', 'fa');

        // Arabic is not public: a visitor finds nothing there
        $this->get('/fa/posts/' . $arabic->id)->assertNotFound();

        $this->open();
        $this->get('/fa/posts/' . $arabic->id)->assertStatus(301)->assertRedirect(route('ar.posts.show', $arabic));
        $this->get('/ar/posts/' . $persian->id)->assertStatus(301)->assertRedirect(Locales::route('fa', 'posts.show', $persian));
        $this->get('/ar/posts/' . rawurlencode($arabic->getRouteKey()))->assertOk()->assertSee('تدوينة عربية');
    }

    public function test_linked_versions_are_each_others_alternates_and_an_unlinked_post_points_to_the_list(): void
    {
        $this->open();
        $persian = $this->makePost('یادداشت دونسخه‌ای', 'fa');
        $arabic = $this->makePost('تدوينة ثنائية', 'ar', ['translation_of_id' => $persian->id]);
        $alone = $this->makePost('یادداشت تنها', 'fa');

        $this->assertSame($arabic->id, $persian->translationIn('ar')->id);
        $this->assertSame($persian->id, $arabic->translationIn('fa')->id);
        $this->assertSame($persian->id, $persian->translationIn('fa')->id);
        $this->assertNull($alone->translationIn('ar'));

        $this->get('/fa/posts/' . rawurlencode($persian->getRouteKey()))->assertOk();
        $alternates = app('view')->shared('localeAlternates');
        $this->assertSame(route('ar.posts.show', $arabic), $alternates['ar']);
        $this->assertSame(route('posts.show', $persian), $alternates['fa']);

        $this->get('/ar/posts/' . rawurlencode($arabic->getRouteKey()))->assertOk();
        $this->assertSame(Locales::route('fa', 'posts.show', $persian), app('view')->shared('localeAlternates')['fa']);

        // No version in Arabic: the switch goes to that language's list, not to a page that would redirect back
        $this->get('/fa/posts/' . rawurlencode($alone->getRouteKey()))->assertOk();
        $this->assertSame(Locales::route('ar', 'posts.index'), app('view')->shared('localeAlternates')['ar']);
    }

    public function test_the_sitemap_names_only_the_default_languages_posts(): void
    {
        $this->open();
        $persian = $this->makePost('یادداشت نقشه', 'fa');
        $arabic = $this->makePost('تدوينة الخريطة', 'ar');

        $xml = $this->get(route('sitemap.chunk', ['type' => 'static', 'page' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('/posts/' . $persian->id, $xml);
        $this->assertStringNotContainsString('/posts/' . $arabic->id, $xml);
    }

    // ---- announcements --------------------------------------------------------------------------------------------

    public function test_a_notice_is_shown_in_its_language_and_one_without_a_language_in_all(): void
    {
        $this->notice('اعلان فارسی', 'fa');
        $this->notice('إعلان عربي', 'ar');
        $this->notice('اعلان همگانی', null);

        $titles = fn (string $locale) => collect(Announcement::forLocale($locale)->pluck('title'))->sort()->values()->all();
        $this->assertSame(['اعلان فارسی', 'اعلان همگانی'], $titles('fa'));
        $this->assertSame(['إعلان عربي', 'اعلان همگانی'], $titles('ar'));

        $queue = fn () => collect(Announcement::queueFor(null))->pluck('title')->sort()->values()->all();
        $this->assertSame(['اعلان فارسی', 'اعلان همگانی'], $queue());
        app()->setLocale('ar');
        $this->assertSame(['إعلان عربي', 'اعلان همگانی'], $queue());
    }

    public function test_a_notice_of_another_language_is_not_posted_to_the_telegram_channel(): void
    {
        config(['notifications.telegram.bot_token' => 'TEST-TOKEN']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);
        $form = ['title' => 'إعلان عربي', 'style' => 'card', 'audience' => 'all', 'days' => 5, 'telegram' => 1, 'is_active' => 1];
        $sent = fn () => Http::recorded(fn ($request) => str_ends_with($request->url(), '/botTEST-TOKEN/sendMessage'))->count();

        $this->actingAs($this->admin)->post(route('admin.announcements.store'), $form + ['locale' => 'ar'])->assertRedirect();
        $arabic = Announcement::firstOrFail();
        $this->assertSame('ar', $arabic->locale);
        $this->assertFalse($arabic->telegram);
        $this->assertSame(0, $sent());

        // Even a notice flagged for Telegram is stopped where the sending is decided
        $arabic->forceFill(['telegram' => true])->save();
        $this->assertSame('none', \App\Support\AnnouncementTelegram::sync($arabic->fresh()));
        $this->assertSame(0, $sent());

        // A notice for every language, and a Persian one, still go
        $this->post(route('admin.announcements.store'), ['title' => 'اعلان همگانی', 'locale' => ''] + $form)->assertRedirect();
        $this->post(route('admin.announcements.store'), ['title' => 'اعلان فارسی', 'locale' => 'fa'] + $form)->assertRedirect();
        $this->assertSame(2, $sent());
        $this->assertNull(Announcement::where('title', 'اعلان همگانی')->firstOrFail()->locale);

        // «Only Telegram» cannot be a notice of another language
        $this->post(route('admin.announcements.store'), ['title' => 'فقط تلگرام', 'locale' => 'ar', 'telegram_only' => 1] + $form)->assertSessionHasErrors('locale');
    }

    public function test_the_notice_form_saves_its_language_and_link_and_checks_them(): void
    {
        $persian = $this->notice('اعلان فارسی', 'fa');
        $form = ['title' => 'إعلان عربي', 'style' => 'card', 'audience' => 'all', 'days' => 5];

        $this->actingAs($this->admin)->get(route('admin.announcements.create'))->assertOk()->assertSee('همۀ زبان‌ها')->assertSee('برگردان نوشتۀ');
        $this->post(route('admin.announcements.store'), $form + ['locale' => 'ar', 'translation_of_id' => $persian->id])->assertSessionHasNoErrors();
        $arabic = Announcement::where('title', 'إعلان عربي')->firstOrFail();
        $this->assertSame('ar', $arabic->locale);
        $this->assertSame($persian->id, $arabic->translation_of_id);

        // same language, itself, and a notice for every language cannot be linked
        $this->put(route('admin.announcements.update', $arabic), $form + ['locale' => 'fa', 'translation_of_id' => $persian->id])->assertSessionHasErrors('translation_of_id');
        $this->put(route('admin.announcements.update', $arabic), $form + ['locale' => 'ar', 'translation_of_id' => $arabic->id])->assertSessionHasErrors('translation_of_id');
        $this->put(route('admin.announcements.update', $arabic), $form + ['locale' => '', 'translation_of_id' => $persian->id])->assertSessionHasErrors('translation_of_id');
        $this->get(route('admin.announcements.index'))->assertOk()->assertSee('العربية');
    }

    // ---- the post form --------------------------------------------------------------------------------------------

    public function test_the_post_form_saves_its_language_and_link_and_checks_them(): void
    {
        $persian = $this->makePost('یادداشت اصلی', 'fa');

        $this->actingAs($this->admin)->get(route('admin.posts.create'))->assertOk()->assertSee('برگردان نوشتۀ');
        $this->post(route('admin.posts.store'), ['title' => 'تدوينة مترجمة', 'locale' => 'ar', 'translation_of_id' => $persian->id, 'is_published' => 1])
            ->assertSessionHasNoErrors();
        $arabic = Post::where('title', 'تدوينة مترجمة')->firstOrFail();
        $this->assertSame('ar', $arabic->locale);
        $this->assertSame($persian->id, $arabic->translation_of_id);

        $this->put(route('admin.posts.update', $arabic), ['title' => 'تدوينة مترجمة', 'locale' => 'fa', 'translation_of_id' => $persian->id])->assertSessionHasErrors('translation_of_id');
        $this->put(route('admin.posts.update', $arabic), ['title' => 'تدوينة مترجمة', 'locale' => 'ar', 'translation_of_id' => $arabic->id])->assertSessionHasErrors('translation_of_id');
        $this->put(route('admin.posts.update', $arabic), ['title' => 'تدوينة مترجمة', 'locale' => 'xx'])->assertSessionHasErrors('locale');
        $this->put(route('admin.posts.update', $arabic), ['title' => 'تدوينة مترجمة', 'locale' => 'ar', 'translation_of_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($arabic->fresh()->translation_of_id);

        // a post saved without the new fields keeps its language
        $this->put(route('admin.posts.update', $arabic), ['title' => 'تدوينة مترجمة'])->assertSessionHasNoErrors();
        $this->assertSame('ar', $arabic->fresh()->locale);
        $this->get(route('admin.posts.index'))->assertOk()->assertSee('العربية');
    }

    // ---- pages ----------------------------------------------------------------------------------------------------

    private function about(): Page
    {
        return Page::updateOrCreate(['slug' => 'about'], ['title' => 'درباره ما', 'body' => "متن فارسی دربارۀ فهارس."]);
    }

    public function test_a_page_shows_its_arabic_text_or_the_persian_one_marked_with_its_language(): void
    {
        $this->open();
        $page = $this->about();

        // no translation: the Persian text, in its own language
        $html = $this->get('/ar/about')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="post-body" lang="fa">', $html);
        $this->assertStringContainsString('متن فارسی دربارۀ فهارس.', $html);
        $this->assertStringContainsString('lang="fa">درباره ما</h1>', $html);

        $page->setTranslation('title', 'ar', 'عن فهارس');
        $page->setTranslation('body', 'ar', 'نص عربي عن فهارس.');
        $html = $this->get('/ar/about')->assertOk()->getContent();
        $this->assertStringContainsString('نص عربي عن فهارس.', $html);
        $this->assertStringContainsString('عن فهارس', $html);
        $this->assertStringNotContainsString('متن فارسی دربارۀ فهارس.', $html);
        $this->assertStringContainsString('<div class="post-body">', $html);

        // the Persian page is what it was
        $html = $this->get('/fa/about')->assertOk()->getContent();
        $this->assertStringContainsString('<div class="post-body">', $html);
        $this->assertStringContainsString('متن فارسی دربارۀ فهارس.', $html);
        $this->assertStringNotContainsString('نص عربي', $html);
    }

    public function test_the_page_form_saves_the_translations_and_an_empty_one_removes_it(): void
    {
        $page = $this->about();

        $this->actingAs($this->admin)->get(route('admin.pages.edit', $page))->assertOk()->assertSee('ترجمه: العربية', false);
        $this->put(route('admin.pages.update', $page), ['title' => 'درباره ما', 'body' => 'متن', 'translations' => ['ar' => ['title' => 'عن فهارس', 'body' => 'نص']]])
            ->assertSessionHasNoErrors();
        $this->assertSame('عن فهارس', $page->written('title', 'ar'));
        $this->assertSame('نص', $page->written('body', 'ar'));

        $this->put(route('admin.pages.update', $page), ['title' => 'درباره ما', 'body' => 'متن', 'translations' => ['ar' => ['title' => 'عن فهارس', 'body' => '']]]);
        $this->assertSame('عن فهارس', $page->written('title', 'ar'));
        $this->assertNull($page->written('body', 'ar'));

        // a language that is not one of the site's is ignored
        $this->put(route('admin.pages.update', $page), ['title' => 'درباره ما', 'translations' => ['xx' => ['title' => 'x']]]);
        $this->assertSame(0, \App\Models\Translation::where('locale', 'xx')->count());
    }

    // ---- home items and the home page's texts ---------------------------------------------------------------------

    private function item(string $title, ?string $locales, string $section = 'slides'): HomeItem
    {
        return HomeItem::create(['section' => $section, 'title' => $title, 'image_path' => 'home/x.jpg', 'is_active' => true, 'show_caption' => true, 'locales' => $locales]);
    }

    public function test_a_home_item_is_shown_in_the_languages_it_lists(): void
    {
        $this->open();
        $this->item('شیء همگانی', null);
        $this->item('شیء فارسی', 'fa');
        $this->item('شیء دوزبانه', 'fa,ar');
        $this->item('شیء عربی', 'ar');

        $titles = fn (string $locale) => HomeItem::forLocale($locale)->orderBy('id')->pluck('title')->all();
        $this->assertSame(['شیء همگانی', 'شیء فارسی', 'شیء دوزبانه'], $titles('fa'));
        $this->assertSame(['شیء همگانی', 'شیء دوزبانه', 'شیء عربی'], $titles('ar'));

        $this->get('/fa')->assertOk()->assertSee('شیء فارسی')->assertDontSee('شیء عربی');
        $this->get('/ar')->assertOk()->assertSee('شیء عربی')->assertDontSee('شیء فارسی');
    }

    public function test_a_home_item_text_is_translated_or_marked_persian(): void
    {
        $this->open();
        $item = $this->item('عنوان فارسی', null);
        $item->update(['subtitle' => 'توضیح فارسی']);

        $html = $this->get('/ar')->assertOk()->getContent();
        $this->assertStringContainsString('lang="fa">عنوان فارسی</span>', $html);

        $item->setTranslation('title', 'ar', 'عنوان عربي');
        $html = $this->get('/ar')->assertOk()->getContent();
        $this->assertStringContainsString('>عنوان عربي</span>', $html);
        $this->assertStringContainsString('lang="fa">توضیح فارسی</span>', $html);
    }

    public function test_the_home_item_form_saves_translations_and_languages(): void
    {
        $item = $this->item('عنوان', null);

        $this->actingAs($this->admin)->get(route('admin.home.index'))->assertOk()->assertSee('ترجمه: العربية', false)->assertSee('نمایش در:');
        $this->put(route('admin.home.items.update', $item), ['title' => 'عنوان', 'show_in' => ['fa'], 'is_active' => 1,
            'translations' => ['ar' => ['title' => 'عنوان عربي', 'subtitle' => 'وصف', 'credit' => '']]])->assertSessionHasNoErrors();
        $item->refresh();
        $this->assertSame('fa', $item->locales);
        $this->assertSame('عنوان عربي', $item->written('title', 'ar'));
        $this->assertSame('وصف', $item->written('subtitle', 'ar'));
        $this->assertNull($item->written('credit', 'ar'));

        // every language checked, or none, is «every language»
        $this->put(route('admin.home.items.update', $item), ['title' => 'عنوان', 'show_in' => ['fa', 'ar'], 'is_active' => 1]);
        $this->assertNull($item->fresh()->locales);
        $this->put(route('admin.home.items.update', $item), ['title' => 'عنوان', 'show_in' => ['ar'], 'is_active' => 1]);
        $this->assertSame('ar', $item->fresh()->locales);
        $this->put(route('admin.home.items.update', $item), ['title' => 'عنوان', 'is_active' => 1]);
        $this->assertNull($item->fresh()->locales);
    }

    public function test_a_setting_text_is_the_languages_own_or_the_default(): void
    {
        $this->assertSame(SiteSetting::DEFAULTS['home.headline'], SiteSetting::text('home.headline'));
        $this->assertSame(SiteSetting::DEFAULTS['home.headline'], SiteSetting::text('home.headline', 'ar'));
        $this->assertSame('fa', SiteSetting::textLanguage('home.headline', 'ar'));
        $this->assertNull(SiteSetting::get('home.headline@ar'));

        SiteSetting::put('home.headline@ar', 'قاعدة المخطوطات');
        $this->assertSame('قاعدة المخطوطات', SiteSetting::text('home.headline', 'ar'));
        $this->assertSame('ar', SiteSetting::textLanguage('home.headline', 'ar'));
        $this->assertSame(SiteSetting::DEFAULTS['home.headline'], SiteSetting::text('home.headline', 'fa'));
        $this->assertSame('fa', SiteSetting::textLanguage('home.headline', 'fa'));

        SiteSetting::put('home.headline@ar', '');
        $this->assertSame(SiteSetting::DEFAULTS['home.headline'], SiteSetting::text('home.headline', 'ar'));
    }

    public function test_the_home_texts_form_saves_the_texts_of_other_languages(): void
    {
        $this->open();
        $this->actingAs($this->admin)->get(route('admin.home.index'))->assertOk()->assertSee('localized[ar][home__headline]', false);
        $this->put(route('admin.home.settings'), ['localized' => ['ar' => ['home__headline' => 'قاعدة المخطوطات', 'home__lede' => '']]])->assertSessionHasNoErrors();
        $this->assertSame('قاعدة المخطوطات', SiteSetting::get('home.headline@ar'));
        $this->assertNull(SiteSetting::get('home.lede@ar'));

        $html = $this->get('/ar')->assertOk()->getContent();
        $this->assertStringContainsString('قاعدة المخطوطات', $html);
        // the lede has no Arabic: the Persian one, marked
        $this->assertStringContainsString('lang="fa">' . e(SiteSetting::DEFAULTS['home.lede']), $html);
        $this->assertStringNotContainsString(e(SiteSetting::DEFAULTS['home.headline']), $html);

        // an empty value removes it again
        $this->put(route('admin.home.settings'), ['localized' => ['ar' => ['home__headline' => '']]]);
        $this->assertNull(SiteSetting::get('home.headline@ar'));
        $this->assertSame(SiteSetting::DEFAULTS['home.headline'], SiteSetting::text('home.headline', 'ar'));
    }
}
