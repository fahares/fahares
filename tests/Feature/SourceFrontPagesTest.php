<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceFrontPage;
use App\Models\SourceVolume;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A volume's front matter (step 14.759): its pages before printed page 1, kept in source_front_pages, shown at
 * /sources/{code}/{volume}/front/{position} and read in the book's order with the printed pages around them.
 */
class SourceFrontPagesTest extends TestCase
{
    private Source $source;

    /** @var array<int, SourceVolume> */
    private array $volumes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = Source::create(['code' => 'golpaygani-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 20,
            'title' => 'فهرست نسخه‌های خطی کتابخانۀ گلپایگانی', 'unit' => 'صفحه']);
        foreach ([1 => [1, 2], 2 => [3, 4]] as $number => $pages) {
            $this->volumes[$number] = SourceVolume::create(['source_id' => $this->source->id, 'volume_number' => $number, 'facsimile_code' => 'golpaygani-test']);
            foreach ($pages as $page) {
                DB::table('source_pages')->insert(['source_volume_id' => $this->volumes[$number]->id, 'page' => $page, 'text' => "متن صفحۀ {$page}"]);
            }
        }
    }

    private function file(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'front-' . uniqid());
        file_put_contents($path, implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows)) . "\n");

        return $path;
    }

    private function import(): void
    {
        $path = $this->file([
            ['volume' => 1, 'position' => 1, 'kind' => 'title', 'printed_page' => null, 'text' => "فهرست نسخه‌های خطّی\nجلد اوّل"],
            ['volume' => 1, 'position' => 2, 'kind' => 'preface', 'printed_page' => null, 'text' => 'نخستین گام در راه دشوار'],
            ['volume' => 1, 'position' => 3, 'kind' => 'introduction', 'printed_page' => 1, 'text' => "بسمه تعالی\nمقدمه :"],
            ['volume' => 2, 'position' => 1, 'kind' => 'title', 'printed_page' => null, 'text' => "فهرست نسخه‌های خطّی\nجلد دوم"],
        ]);
        $this->artisan('sources:import-front-pages', ['source' => 'golpaygani-test', 'file' => $path])
            ->expectsOutputToContain('v1: 3 front pages (title preface introduction:1)')
            ->expectsOutputToContain('4 front pages saved in 2 volumes.')
            ->assertSuccessful();
        unlink($path);
    }

    public function test_the_import_replaces_a_volumes_front_pages_and_refuses_a_bad_file()
    {
        $this->import();
        $this->assertSame(3, SourceFrontPage::where('source_volume_id', $this->volumes[1]->id)->count());
        $this->assertSame(1, SourceFrontPage::where('source_volume_id', $this->volumes[1]->id)->where('position', 3)->value('printed_page'));

        // run again with one page for volume 1: volume 1 has that page alone, volume 2 keeps its own
        $path = $this->file([['volume' => 1, 'position' => 1, 'kind' => 'cip', 'printed_page' => null, 'text' => ' سرشناسه ']]);
        $this->artisan('sources:import-front-pages', ['source' => 'golpaygani-test', 'file' => $path])->assertSuccessful();
        $this->assertSame(['سرشناسه'], SourceFrontPage::where('source_volume_id', $this->volumes[1]->id)->pluck('text')->all());
        $this->assertSame(1, SourceFrontPage::where('source_volume_id', $this->volumes[2]->id)->count());

        // a dry run saves nothing
        $path = $this->file([['volume' => 2, 'position' => 1, 'kind' => 'title', 'printed_page' => null, 'text' => 'دیگر']]);
        $this->artisan('sources:import-front-pages', ['source' => 'golpaygani-test', 'file' => $path, '--dry-run' => true])->assertSuccessful();
        $this->assertNotSame('دیگر', SourceFrontPage::where('source_volume_id', $this->volumes[2]->id)->value('text'));

        // an unknown kind, a volume the source lacks and an unknown source are refused, and nothing changes
        $path = $this->file([['volume' => 2, 'position' => 1, 'kind' => 'colophon', 'printed_page' => null, 'text' => 'x']]);
        $this->artisan('sources:import-front-pages', ['source' => 'golpaygani-test', 'file' => $path])
            ->expectsOutputToContain('kind must be one of')->assertFailed();
        $path = $this->file([['volume' => 9, 'position' => 1, 'kind' => 'title', 'printed_page' => null, 'text' => 'x']]);
        $this->artisan('sources:import-front-pages', ['source' => 'golpaygani-test', 'file' => $path])
            ->expectsOutputToContain('has no volume 9')->assertFailed();
        $this->artisan('sources:import-front-pages', ['source' => 'nothing', 'file' => $path])->assertFailed();
        unlink($path);
        $this->assertSame(2, SourceFrontPage::count());
    }

    public function test_a_front_page_shows_its_text_and_label_and_reads_on_into_the_printed_pages()
    {
        $this->import();

        // volume 1's first front page: nothing before it, the next front page after it
        $this->get('/fa/sources/golpaygani-test/1/front/1')->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false)
            ->assertSee('صفحۀ عنوان', false)
            ->assertSee("فهرست نسخه‌های خطّی\nجلد اوّل", false)
            ->assertSee('پیش‌صفحه‌ها', false)
            ->assertDontSee('rel="prev"', false)
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/1/front/2') . '" class="book-turn" rel="next">پیشگفتار ناشر', false);

        // the introduction's page shows its printed number; after the last front page comes printed page 1
        $this->get('/fa/sources/golpaygani-test/1/front/3')->assertOk()
            ->assertSee('مقدمه، ص ۱', false)
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/1/front/2') . '" class="book-turn" rel="prev"', false)
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/1/page/1') . '" class="book-turn" rel="next">ص ۱', false);

        // printed page 1 turns back to the last front page, and the volume's last page on to volume 2's title page
        $this->get('/fa/sources/golpaygani-test/1/page/1')->assertOk()
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/1/front/3') . '" class="book-turn" rel="prev"><span aria-hidden="true">→</span> مقدمه، ص ۱', false);
        $this->get('/fa/sources/golpaygani-test/1/page/2')->assertOk()
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/2/front/1') . '" class="book-turn" rel="next">ج ۲، صفحۀ عنوان', false);

        // volume 2's title page sits between volume 1's last page and volume 2's first
        $this->get('/fa/sources/golpaygani-test/2/front/1')->assertOk()
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/1/page/2') . '" class="book-turn" rel="prev"><span aria-hidden="true">→</span> ج ۱، ص ۲', false)
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/2/page/3') . '"', false);
        $this->get('/fa/sources/golpaygani-test/2/page/3')->assertOk()
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/2/front/1') . '"', false);

        // the page's leaf, when the source's images are on the site
        $image = storage_path('app/public/catalogs/golpaygani-test/v01/front/f03.webp');
        File::ensureDirectoryExists(dirname($image));
        File::put($image, '');
        try {
            $this->get('/fa/sources/golpaygani-test/1/front/3')->assertSee('storage/catalogs/golpaygani-test/v01/front/f03.webp', false);
            // a front page the site has only the text of
            $this->get('/fa/sources/golpaygani-test/1/front/2')->assertOk()->assertDontSee('/front/f02.webp', false)->assertDontSee('data-page-head', false);
        } finally {
            File::deleteDirectory(storage_path('app/public/catalogs/golpaygani-test'));
        }
        $this->source->update(['metadata' => ['images' => false]]);
        $this->get('/fa/sources/golpaygani-test/1/front/3')->assertDontSee('/front/f03.webp', false)->assertDontSee('data-front-leaf', false);

        // the source's page leads to each volume's front matter
        $this->get('/fa/sources/golpaygani-test')->assertOk()
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/1/front/1') . '"', false)
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/2/front/1') . '"', false);
    }

    public function test_a_missing_front_page_is_not_found_and_a_volume_without_front_matter_reads_as_before()
    {
        $this->import();

        $this->get('/fa/sources/golpaygani-test/1/front/4')->assertNotFound();
        $this->get('/fa/sources/golpaygani-test/3/front/1')->assertNotFound();
        $this->get('/fa/sources/nothing/1/front/1')->assertNotFound();

        // without front matter, volume 2's first page turns back to volume 1's last
        SourceFrontPage::where('source_volume_id', $this->volumes[2]->id)->delete();
        $this->get('/fa/sources/golpaygani-test/2/page/3')->assertOk()
            ->assertSee('href="' . url('/fa/sources/golpaygani-test/1/page/2') . '" class="book-turn" rel="prev"', false);
        $this->get('/fa/sources/golpaygani-test')->assertOk()->assertDontSee('/2/front/', false);
    }
}
