<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\User;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * A record's external links (step 14.482, backlog items 180 and 7): a library's website and portal of digital copies,
 * a cataloger's website; edited in place and in the panel, shown on the pages, taken back from the audit log.
 */
class ExternalLinksTest extends TestCase
{
    use DatabaseTransactions;

    private function library(array $attributes = []): Library
    {
        return Library::create($attributes + ['name' => 'پیوندی' . uniqid(), 'full_name' => 'کتابخانۀ آزمایشی پیوندها', 'city' => 'شهر آزمایشی', 'slug' => 'lib-links-' . uniqid()]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
    }

    public function test_library_links_are_edited_in_place_shown_and_taken_back()
    {
        $library = $this->library(['links' => [['kind' => 'website', 'label' => null, 'url' => 'https://old.example.org/']]]);
        $this->actingAs($this->user('user'))->get(route('libraries.show', $library))->assertOk()
            ->assertSee('href="https://old.example.org/"', false)->assertSee('وبگاه کتابخانه')
            ->assertDontSee('data-inline-key="library.' . $library->id . '.links"', false);
        $this->actingAs($this->user('editor'))->get(route('libraries.show', $library))->assertOk()
            ->assertSee('data-inline-key="library.' . $library->id . '.links"', false);

        // trimmed, an empty row and a repeated URL dropped, an empty label kept as none
        $res = $this->postJson(route('admin.inline.update'), ['target' => 'library', 'id' => $library->id, 'values' => ['links' => [
            ['kind' => 'website', 'label' => '  ', 'url' => ' https://lib.example.org/ '],
            ['kind' => 'portal', 'label' => 'کتابخانۀ دیجیتال', 'url' => 'https://dl.example.org/mss'],
            ['kind' => 'other', 'label' => '', 'url' => ''],
            ['kind' => 'website', 'label' => 'دوباره', 'url' => 'https://lib.example.org/'],
        ]]])->assertOk();
        $this->assertSame([
            ['kind' => 'website', 'label' => null, 'url' => 'https://lib.example.org/'],
            ['kind' => 'portal', 'label' => 'کتابخانۀ دیجیتال', 'url' => 'https://dl.example.org/mss'],
        ], $library->fresh()->links);
        $this->assertSame('https://dl.example.org/mss', $res->json('values.links.1.url'));

        // the portal reaches the copies' pages
        $work = Work::create(['primary_title' => 'اثر آزمایشی پیوند', 'clean_title' => 'اثر آزمایشی پیوند', 'slug' => 'work-links-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $library->id, 'library' => $library->name, 'city' => $library->city, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1]);
        $this->get(route('manuscripts.show', $copy))->assertOk()
            ->assertSee('data-library-portal', false)->assertSee('href="https://dl.example.org/mss"', false)
            ->assertDontSee('href="https://lib.example.org/"', false);

        // a bad URL, a stranger kind
        $this->postJson(route('admin.inline.update'), ['target' => 'library', 'id' => $library->id, 'values' => ['links' => [['kind' => 'website', 'label' => '', 'url' => 'javascript:alert(1)']]]])
            ->assertStatus(422)->assertJsonValidationErrors('values.links.0.url');
        $this->postJson(route('admin.inline.update'), ['target' => 'library', 'id' => $library->id, 'values' => ['links' => [['kind' => 'nope', 'label' => '', 'url' => 'https://x.example.org/']]]])
            ->assertStatus(422);

        // emptied, then taken back twice
        $emptied = $this->postJson(route('admin.inline.update'), ['target' => 'library', 'id' => $library->id, 'values' => ['links' => [['kind' => 'website', 'label' => '', 'url' => '']]]])
            ->assertOk()->json('log_id');
        $this->assertNull($library->fresh()->links);
        $this->postJson(route('admin.suggestions.direct-edit.undo', $emptied))->assertOk();
        $this->assertCount(2, $library->fresh()->links);
        $this->postJson(route('admin.suggestions.direct-edit.undo', $res->json('log_id')))->assertOk();
        $this->assertSame([['kind' => 'website', 'label' => null, 'url' => 'https://old.example.org/']], $library->fresh()->links);
    }

    public function test_a_stranger_may_not_edit_links()
    {
        $library = $this->library();
        $this->actingAs($this->user('user'))
            ->postJson(route('admin.inline.update'), ['target' => 'library', 'id' => $library->id, 'values' => ['links' => [['kind' => 'website', 'url' => 'https://x.example.org/']]]])
            ->assertForbidden();
        $this->assertNull($library->fresh()->links);
    }

    public function test_cataloger_links_in_place_and_in_the_panel()
    {
        $cataloger = Cataloger::create(['name' => 'فهرست‌نگار پیوندها', 'slug' => 'links-' . uniqid()]);
        $editor = $this->user('editor');
        $this->actingAs($editor)->get(route('catalogers.show', $cataloger))->assertOk()
            ->assertSee('data-inline-key="cataloger.' . $cataloger->id . '.links"', false)->assertSee('پیوندی ثبت نشده');

        // a library's kind is not a cataloger's
        $this->postJson(route('admin.inline.update'), ['target' => 'cataloger', 'id' => $cataloger->id, 'values' => ['links' => [['kind' => 'portal', 'url' => 'https://x.example.org/']]]])
            ->assertStatus(422);
        $this->postJson(route('admin.inline.update'), ['target' => 'cataloger', 'id' => $cataloger->id, 'values' => ['links' => [['kind' => 'website', 'label' => '', 'url' => 'https://me.example.org/']]]])
            ->assertOk();
        $this->get(route('catalogers.show', $cataloger))->assertSee('href="https://me.example.org/"', false)->assertSee('وبگاه شخصی');

        // the panel's form: rows as sent, and a form without the field leaves the links as they are
        $admin = $this->user('admin');
        $this->actingAs($admin)->get(route('admin.catalogers.edit', $cataloger))->assertOk()->assertSee('data-admin-links', false)->assertSee('me.example.org');
        $this->put(route('admin.catalogers.update', $cataloger), ['name' => $cataloger->name, 'links_sent' => '1', 'links' => [
            ['kind' => 'website', 'label' => 'وبگاه', 'url' => 'https://me.example.org/new'],
            ['kind' => 'other', 'label' => '', 'url' => ''],
        ]])->assertRedirect(route('admin.catalogers.index'));
        $this->assertSame([['kind' => 'website', 'label' => 'وبگاه', 'url' => 'https://me.example.org/new']], $cataloger->fresh()->links);
        $this->put(route('admin.catalogers.update', $cataloger), ['name' => $cataloger->name])->assertRedirect();
        $this->assertCount(1, $cataloger->fresh()->links);
        $this->put(route('admin.catalogers.update', $cataloger), ['name' => $cataloger->name, 'links_sent' => '1', 'links' => [['kind' => 'website', 'url' => 'ftp://x']]])
            ->assertSessionHasErrors('links.0.url');
    }

    public function test_library_links_in_the_panel_and_rolled_back_from_the_audit_log()
    {
        $library = $this->library();
        $admin = $this->user('admin');
        $fields = ['name' => $library->name, 'full_name' => $library->full_name, 'city' => $library->city, 'country' => 'ایران'];
        $this->actingAs($admin)->get(route('admin.libraries.edit', $library))->assertOk()->assertSee('data-admin-links', false);
        $this->put(route('admin.libraries.update', $library), $fields + ['links_sent' => '1', 'links' => [
            ['kind' => 'portal', 'label' => '', 'url' => 'https://dl.example.org/'],
        ]])->assertRedirect(route('admin.libraries.index'));
        $this->assertSame([['kind' => 'portal', 'label' => null, 'url' => 'https://dl.example.org/']], $library->fresh()->links);

        $log = AuditLog::where('auditable_type', Library::class)->where('auditable_id', $library->id)->latest('id')->first();
        $this->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertNull($library->fresh()->links);
    }

    public function test_source_links_in_the_panel_and_on_its_page()
    {
        // an online catalogue's website (step 14.644)
        $source = Source::create(['code' => 'links-' . uniqid(), 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'فهرست برخط آزمایشی']);
        $this->get(route('sources.show', $source->code))->assertOk()->assertDontSee('data-external-link=', false);

        $admin = $this->user('admin');
        $this->actingAs($admin)->get(route('admin.sources.show', $source))->assertOk()->assertSee('data-admin-links', false);
        $this->put(route('admin.sources.update', $source), ['title' => $source->title, 'kind' => $source->kind, 'rank' => 90, 'links_sent' => '1', 'links' => [
            ['kind' => 'website', 'label' => '', 'url' => ' https://catalogue.example.org '],
            ['kind' => 'other', 'label' => '', 'url' => ''],
        ]])->assertRedirect();
        $this->assertSame([['kind' => 'website', 'label' => null, 'url' => 'https://catalogue.example.org']], $source->fresh()->links);
        $this->get(route('sources.show', $source->code))->assertOk()
            ->assertSee('href="https://catalogue.example.org"', false)->assertSee('وبگاه منبع');

        // a form without the field leaves the links; a bad URL is refused
        $this->put(route('admin.sources.update', $source), ['title' => 'فهرست برخط دیگر', 'kind' => $source->kind, 'rank' => 90])->assertRedirect();
        $this->assertCount(1, $source->fresh()->links);
        $this->put(route('admin.sources.update', $source), ['title' => $source->title, 'kind' => $source->kind, 'rank' => 90, 'links_sent' => '1',
            'links' => [['kind' => 'website', 'label' => '', 'url' => 'javascript:alert(1)']]])->assertSessionHasErrors('links.0.url');
    }

    public function test_the_catalogers_encyclopedia_links_move_from_the_metadata()
    {
        $two = Cataloger::create(['name' => 'فهرست‌نگار دانشنامه', 'slug' => 'links-' . uniqid(), 'links' => [['kind' => 'website', 'label' => null, 'url' => 'https://me.example.org/']],
            'metadata' => ['specialty' => 'نسخه‌شناسی', 'external_links' => ['wikinoor' => 'https://wikinoor.ir/x', 'wikishia' => 'https://fa.wikishia.net/view/x']]]);
        $empty = Cataloger::create(['name' => 'فهرست‌نگار بی‌پیوند', 'slug' => 'links-' . uniqid(), 'metadata' => ['external_links' => []]]);

        // a dry run writes nothing
        $this->artisan('catalogers:move-external-links')->assertSuccessful();
        $this->assertArrayHasKey('external_links', $two->fresh()->metadata);

        $this->artisan('catalogers:move-external-links', ['--apply' => true])->assertSuccessful();
        $two->refresh();
        $this->assertSame(['specialty' => 'نسخه‌شناسی'], $two->metadata);
        $this->assertSame([
            ['kind' => 'website', 'label' => null, 'url' => 'https://me.example.org/'],
            ['kind' => 'other', 'label' => 'ویکی‌نور', 'url' => 'https://wikinoor.ir/x'],
            ['kind' => 'other', 'label' => 'ویکی‌شیعه', 'url' => 'https://fa.wikishia.net/view/x'],
        ], $two->links);
        $this->assertNull($empty->fresh()->metadata);
        $this->assertNull($empty->fresh()->links);
        $this->get(route('catalogers.show', $two))->assertSee('ویکی‌شیعه')->assertSee('href="https://wikinoor.ir/x"', false);

        // a second run finds nothing; the audit log takes a cataloger back
        $count = AuditLog::count();
        $this->artisan('catalogers:move-external-links', ['--apply' => true])->assertSuccessful();
        $this->assertSame($count, AuditLog::count());
        $log = AuditLog::where('auditable_type', Cataloger::class)->where('auditable_id', $two->id)->latest('id')->first();
        $this->actingAs($this->user('admin'))->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertSame('https://wikinoor.ir/x', $two->fresh()->metadata['external_links']['wikinoor']);
        $this->assertCount(1, $two->fresh()->links);
    }
}
