<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Work;
use App\Suggestions\MergeComparison;
use App\Suggestions\SuggestionRegistry;
use App\Support\ExternalLinks;
use Tests\TestCase;

/** works:add-links and the «چاپ‌های برخط» section of a work's page (step 14.834, backlog item 212). */
class AddWorkLinksCommandTest extends TestCase
{
    private function work(string $title, array $more = []): Work
    {
        return Work::create($more + ['primary_title' => $title, 'clean_title' => $title, 'slug' => 'awl-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
    }

    private function link(string $url, string $label = 'چاپ آزمون', string $kind = 'edition'): array
    {
        return ['kind' => $kind, 'label' => $label, 'url' => $url];
    }

    public function test_it_adds_what_is_missing_once_and_the_page_shows_it(): void
    {
        $title = 'موطأ آزمون ' . uniqid();
        $bySlug = $this->work($title, ['links' => [$this->link('https://a.example.org/1')]]);
        $byTitle = $this->work($title . ' دو', ['author_name' => 'مالک آزمون']);
        $this->work($title . ' سه', ['author_name' => 'آزمون']);
        $this->work($title . ' سه', ['author_name' => 'آزمون']);
        $reviewed = $this->work($title . ' چهار');
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $reviewed->id, 'action' => 'verify',
            'old_values' => ['links' => [$this->link('https://bad.example.org/')]], 'new_values' => ['links' => null, 'direct_edit' => true]]);
        $file = storage_path('framework/testing/awl-' . uniqid() . '.json');
        @mkdir(dirname($file), 0777, true);
        $row = fn (?string $slug, string $title, string $author, array $links) => compact('slug', 'title', 'author', 'links');
        file_put_contents($file, json_encode(['step' => '0', 'works' => [
            $row($bySlug->slug, $title, '', [$this->link('https://a.example.org/1'), $this->link('https://www.b.example.org/2', 'The Muwatta 1989', 'translation')]),
            $row(null, $title . ' دو', 'مالک آزمون', [$this->link('https://c.example.org/3', 'الموطأ، 1403 هـ')]),
            $row(null, $title . ' سه', 'آزمون', [$this->link('https://d.example.org/')]),
            $row($reviewed->slug, $title . ' چهار', '', [$this->link('https://bad.example.org/')]),
        ]]));

        $this->artisan('works:add-links', ['file' => $file, '--dry-run' => true])->expectsOutputToContain('2 links added to 2 works, 0 works unchanged, 2 left (dry run).')->assertSuccessful();
        $this->assertNull($byTitle->refresh()->links);
        $this->artisan('works:add-links', ['file' => $file])->expectsOutputToContain('2 links added to 2 works')->assertSuccessful();
        $this->assertSame(['https://a.example.org/1', 'https://www.b.example.org/2'], array_column($bySlug->refresh()->links, 'url'));
        $this->assertNull($reviewed->refresh()->links);
        $this->artisan('works:add-links', ['file' => $file])->expectsOutputToContain('0 links added to 0 works, 2 works unchanged, 2 left.')->assertSuccessful();
        @unlink($file);

        $this->get(route('works.show', $bySlug))->assertOk()->assertSee('data-online-editions', false)
            ->assertSee('href="https://www.b.example.org/2"', false)->assertSee('The Muwatta 1989')->assertSee('b.example.org');
        $this->get(route('works.show', $byTitle))->assertOk()->assertSee('الموطأ، ۱۴۰۳ هـ');
        $this->get(route('works.show', $reviewed))->assertOk()->assertDontSee('data-online-editions', false);
    }

    public function test_a_merge_keeps_the_links_of_both(): void
    {
        $kept = $this->work('اثر ماندنی', ['links' => [$this->link('https://a.example.org/1')]]);
        $removed = $this->work('اثر رفتنی', ['links' => [$this->link('https://b.example.org/2')]]);
        $row = collect(MergeComparison::rows($removed, $kept))->firstWhere('key', 'links');
        $this->assertSame(MergeComparison::BOTH, $row['default']);
        MergeComparison::apply($removed, $kept);
        $this->assertSame(['https://a.example.org/1', 'https://b.example.org/2'], array_column($kept->links, 'url'));
    }

    public function test_the_sites_file_holds_links_the_site_would_take(): void
    {
        $data = json_decode(file_get_contents(database_path('data/early_work_editions.json')), true);
        $this->assertCount(94, $data['works']);
        foreach ($data['works'] as $work) {
            $this->assertTrue($work['slug'] !== null || $work['author'] !== '', $work['title']);
            $this->assertFalse(validator(['links' => $work['links']], ExternalLinks::rules(Work::class, 'links'))->fails(), $work['title']);
        }
        $this->assertArrayHasKey('links', SuggestionRegistry::fields(Work::class));
    }
}
