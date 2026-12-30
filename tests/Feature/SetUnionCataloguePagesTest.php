<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** catalogs:set-union-pages (step 14.917): the page images, page ranges and printed texts of a union catalogue. */
class SetUnionCataloguePagesTest extends TestCase
{
    private string $dir;

    private string $code;

    private Work $known;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $u = uniqid();
        $this->code = "sup-$u";
        $this->dir = storage_path("framework/testing/sup-$u");
        File::ensureDirectoryExists("$this->dir/pages");
        $this->known = Work::create(['primary_title' => 'اللمعة', 'clean_title' => 'اللمعة', 'slug' => "sup-known-$u"]);
        $library = Library::create(['slug' => "sup-lib-$u", 'name' => 'المدرسة الرضوانیة', 'city' => 'موصل', 'country' => 'عراق']);
        File::put("$this->dir/source.json", json_encode(['code' => $this->code, 'title' => 'معجم آزمون', 'short_name' => 'معجم', 'compiler' => 'درایتی', 'publisher' => 'ناشر',
            'publication_place' => 'تهران', 'publication_year' => '1396', 'language' => 'ar', 'country' => 'عراق', 'volumes' => [['number' => 1, 'page_last' => 20]]]));
        File::put("$this->dir/libraries.json", json_encode([['slug' => $library->slug, 'name' => $library->name, 'city' => 'موصل']]));
        $copy = fn (string $key, string $mark) => ['key' => $key, 'lib' => $library->slug, 'mark' => $mark, 'page' => 9, 'n' => (int) substr($key, 2), 'text' => "الموصل؛ ؛ رقم المخطوط: : $mark"];
        $this->write("$this->dir/01.jsonl.gz", [
            ['key' => '1:0', 'page' => 9, 'decision' => 'link', 'slug' => $this->known->slug, 'entry' => 'اللمعة / فقه - عربی', 'copies' => [$copy('1.1', '7'), $copy('1.2', '8')]],
            ['key' => '1:1', 'page' => 10, 'decision' => 'new', 'title' => 'ترتیل', 'entry' => 'ترتیل / تجوید - عربی', 'copies' => [$copy('1.3', '9')]],
        ]);
        $this->assertSame(0, Artisan::call('catalogs:import-union', ['dir' => $this->dir]), Artisan::output());

        File::put("$this->dir/pages/volumes.json", json_encode(['code' => $this->code, 'facsimile_code' => $this->code, 'volumes' => [
            ['number' => 1, 'page_first' => 1, 'page_last' => 22], ['number' => 2, 'page_first' => 1, 'page_last' => 30]]]));
        $this->write("$this->dir/pages/01.jsonl.gz", [
            ['work' => '1:0', 'slug' => $this->known->slug, 'was' => 9, 'page' => 9, 'page_end' => null, 'text' => '● اللمعة / فقه - عربي'],
            ['work' => '1:0', 'slug' => $this->known->slug, 'was' => 9, 'page' => 9, 'page_end' => null, 'text' => '● شرح اللمعة / فقه - عربي'],
            ['copy' => '1.1', 'page' => 9, 'page_end' => 10, 'text' => "1. الموصل؛ المدرسة الرضوانية؛ رقم المخطوط: 7\nكا: مجهول"],
            ['copy' => '1.2', 'page' => 9, 'page_end' => null, 'text' => '2. الموصل؛ المدرسة الرضوانية؛ رقم المخطوط: 8'],
            ['work' => '1:1', 'was' => 10, 'page' => 11, 'page_end' => null, 'text' => '● ترتيل / تجويد - عربي'],
            ['copy' => '1.99', 'page' => 9, 'page_end' => null, 'text' => '99. لا شيء'],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function write(string $file, array $rows): void
    {
        file_put_contents($file, gzencode(implode("\n", array_map(fn ($w) => json_encode($w, JSON_UNESCAPED_UNICODE), $rows)) . "\n"));
    }

    private function run_(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('catalogs:set-union-pages', ['dir' => "$this->dir/pages"] + $options));

        return Artisan::output();
    }

    private function copyEntry(string $key): SourceEntry
    {
        $id = Manuscript::where('metadata->union->key', $key)->where('metadata->union->source', $this->code)->value('id');

        return SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $id)->sole();
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $before = [DB::table('source_volumes')->count(), $this->copyEntry('1.1')->getAttributes(), Source::where('code', $this->code)->first()->getAttributes()];
        $output = $this->run_(['--dry-run' => true]);
        $this->assertStringContainsString('1 created, 1 updated, 0 unchanged', $output);
        $this->assertStringContainsString('4 changed, 0 unchanged, 0 by hand, 1 not found, 1 repeated', $output);
        $this->assertSame($before, [DB::table('source_volumes')->count(), $this->copyEntry('1.1')->getAttributes(), Source::where('code', $this->code)->first()->getAttributes()]);
    }

    public function test_it_sets_the_volumes_and_texts_and_leaves_what_was_written_by_hand(): void
    {
        $this->copyEntry('1.2')->update(['text_status' => SourceEntry::TEXT_EDITED, 'copy_text' => 'نوشتۀ دستی']);
        $this->run_();

        $source = Source::where('code', $this->code)->first();
        $this->assertTrue($source->hasPageImages());
        $this->assertSame(2, (int) $source->volumes_count);
        $this->assertSame([[1, $this->code, 1, 22], [2, $this->code, 1, 30]], DB::table('source_volumes')->where('source_id', $source->id)->orderBy('volume_number')
            ->get()->map(fn ($v) => [(int) $v->volume_number, $v->facsimile_code, (int) $v->page_first, (int) $v->page_last])->all());

        $entry = $this->copyEntry('1.1');
        $this->assertSame(["1. الموصل؛ المدرسة الرضوانية؛ رقم المخطوط: 7\nكا: مجهول", 9, 10], [$entry->copy_text, $entry->page_start, $entry->page_end]);
        $this->assertSame('نوشتۀ دستی', $this->copyEntry('1.2')->copy_text);
        $this->assertSame('● اللمعة / فقه - عربي', SourceEntry::where('source_id', $source->id)->where('citable_type', Work::class)->where('citable_id', $this->known->id)->value('entry_text'));
        $made = SourceEntry::where('source_id', $source->id)->where('citable_type', Work::class)->where('citable_id', '!=', $this->known->id)->sole();
        $this->assertSame(['● ترتيل / تجويد - عربي', 11], [$made->entry_text, $made->page_start]);

        // the second run has nothing to do, though the work's entry has moved to another page
        $again = $this->run_();
        $this->assertStringContainsString('0 created, 0 updated, 2 unchanged', $again);
        $this->assertStringContainsString('0 changed, 3 unchanged, 1 by hand, 1 not found, 1 repeated', $again);
    }
}
