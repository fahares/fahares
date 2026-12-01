<?php

namespace Tests\Feature;

use App\Models\Acknowledgment;
use App\Models\AuditLog;
use App\Models\Page;
use App\Models\User;
use App\Support\Jalali;
use Tests\TestCase;

/** The «سپاس‌گزاری» page and its list in the panel (step 14.499). */
class ThanksPageTest extends TestCase
{
    private function admin(): User
    {
        return User::create([
            'name' => 'Admin Tester', 'email' => 'test-admin@fahares.net', 'password' => 'password123', 'role' => 'admin',
        ]);
    }

    public function test_the_page_shows_only_visible_names_by_category_and_links_the_contributions_page()
    {
        Acknowledgment::create(['category' => 'sources', 'name' => 'نام نمایان', 'title' => 'کتابدار',
            'description' => 'تصویر چند نسخه را فرستاد.', 'helped_on' => '2026-11-30', 'url' => '/people/5',
            'note' => 'یادداشت پنهان', 'is_visible' => true]);
        Acknowledgment::create(['category' => 'technical', 'name' => 'نام پنهان', 'is_visible' => false]);

        $this->get(route('thanks'))
            ->assertOk()
            ->assertSee('سپاس‌گزاری')
            ->assertSee('منابع و تصویر نسخه‌ها')
            ->assertSee('نام نمایان')
            ->assertSee('کتابدار')
            ->assertSee('تصویر چند نسخه را فرستاد.')
            ->assertSee('آذر ۱۴۰۵')
            ->assertSee('href="/people/5"', false)
            ->assertDontSee('نام پنهان')
            ->assertDontSee('یادداشت پنهان')
            ->assertDontSee('یاری فنی')
            ->assertSee(route('contributions.index'), false)
            ->assertDontSee('ویرایش این صفحه در پنل');

        $this->get(route('about'))->assertSee(route('thanks'), false);
    }

    public function test_admin_adds_edits_orders_and_deletes_and_each_change_is_logged()
    {
        $this->actingAs($this->admin());
        $this->get(route('admin.acknowledgments.index'))->assertOk()->assertSee('افزودن نام');

        $this->post(route('admin.acknowledgments.store'), [
            'category' => 'data', 'name' => 'نخستین', 'helped_on' => '۱۴۰۵/۹/۱۰', 'is_visible' => '1',
        ])->assertRedirect()->assertSessionHas('success');
        $this->post(route('admin.acknowledgments.store'), ['category' => 'data', 'name' => 'دومین']);

        $first = Acknowledgment::where('name', 'نخستین')->firstOrFail();
        $second = Acknowledgment::where('name', 'دومین')->firstOrFail();
        $this->assertSame('2026-12-01', $first->helped_on->toDateString());
        $this->assertTrue($first->is_visible);
        $this->assertFalse($second->is_visible);
        // the newer one is on top
        $this->assertSame(['دومین', 'نخستین'], Acknowledgment::ordered()->pluck('name')->all());

        $this->post(route('admin.acknowledgments.move', $second), ['direction' => 'down']);
        $this->assertSame(['نخستین', 'دومین'], Acknowledgment::ordered()->pluck('name')->all());

        $this->put(route('admin.acknowledgments.update', $first), [
            'category' => 'data', 'name' => 'نخستین ویراسته', 'helped_on' => '1405/9/10', 'is_visible' => '1',
        ])->assertSessionHas('success');
        $log = AuditLog::where('auditable_type', Acknowledgment::class)->where('action', 'update')->latest('id')->firstOrFail();
        $this->assertSame(['name' => 'نخستین'], $log->old_values);

        $this->get(route('thanks'))->assertSee('نخستین ویراسته')->assertSee('ویرایش این صفحه در پنل');

        $this->delete(route('admin.acknowledgments.destroy', $second))->assertSessionHas('success');
        $this->assertNull($second->fresh());
        $this->assertSame(4, AuditLog::where('auditable_type', Acknowledgment::class)->count());
    }

    public function test_a_wrong_date_or_link_is_refused()
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.acknowledgments.store'), ['category' => 'data', 'name' => 'x', 'helped_on' => '1405/13/40'])
            ->assertSessionHasErrors('helped_on');
        $this->post(route('admin.acknowledgments.store'), ['category' => 'data', 'name' => 'x', 'url' => 'javascript:alert(1)'])
            ->assertSessionHasErrors('url');
        $this->post(route('admin.acknowledgments.store'), ['category' => 'nope', 'name' => 'x'])
            ->assertSessionHasErrors('category');
        $this->assertSame(0, Acknowledgment::count());
    }

    public function test_the_intro_is_a_fixed_page_edited_in_the_panel()
    {
        $page = Page::where('slug', 'thanks')->firstOrFail();
        $this->assertSame(route('thanks'), $page->url());

        $this->actingAs($this->admin())->put(route('admin.pages.update', $page), ['title' => 'سپاس', 'body' => 'متن تازۀ آغاز.']);
        $this->get(route('thanks'))->assertSee('متن تازۀ آغاز.');
    }

    public function test_guests_cannot_reach_the_panel_list()
    {
        $item = Acknowledgment::create(['category' => 'data', 'name' => 'x']);

        $this->get(route('admin.acknowledgments.index'))->assertRedirect(route('login'));
        $this->post(route('admin.acknowledgments.store'), ['category' => 'data', 'name' => 'y'])->assertRedirect(route('login'));
        $this->delete(route('admin.acknowledgments.destroy', $item))->assertRedirect(route('login'));
        $this->assertSame(1, Acknowledgment::count());
    }

    public function test_jalali_dates_are_parsed()
    {
        $this->assertSame('2026-12-01', Jalali::parseDate('۱۴۰۵/۰۹/۱۰'));
        $this->assertSame('2026-03-21', Jalali::parseDate('1405-1-1'));
        $this->assertNull(Jalali::parseDate('1405/12/31'));
        $this->assertNull(Jalali::parseDate('دیروز'));
    }
}
