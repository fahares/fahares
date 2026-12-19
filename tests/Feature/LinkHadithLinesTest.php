<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Support\PageLinks\LibraryLines;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * sources:link-page-refs hadith-mss --only=holdings (step 14.721): the Hadith catalogue's copy line «4/12671. قم،
 * مرعشی: 6665، … [فهرست مرعشی: 231/17]» links the copy of that library and number that its catalogue page or the
 * entry's title confirms, as Dena's lines do.
 */
class LinkHadithLinesTest extends TestCase
{
    public function test_the_lines_are_read_with_their_library_number_and_catalogue_page()
    {
        $text = "نسخه‌ها:\n4/12671. قم، مرعشی: 6665، از آخر افتادگی دارد، نسخ، قرن 11 ق، «2 پ - 24 پ» 23 برگ [فهرست مرعشی: 231/17].\n"
            . "19/38. قم، گلپایگانی: 6206/31/86، بدون تاریخ [فهرست گلپایگانی، جدید: مخطوط].\n"
            . "5/1. مشهد، دانشکدۀ الهیات: 641 د، نسخ [فهرست الهیات: 12/1].\n6/2. کابل، کتابخانۀ عامه: 12، نسخ.";
        $lines = LibraryLines::in($text, ['مرعشی' => 'مرعشی', 'گلپایگانی' => 'گلپایگانی', 'دانشکدۀ الهیات' => 'الهیات']);
        $this->assertSame([
            ['قم', 'مرعشی', '6665', 17, 231],
            ['قم', 'گلپایگانی', '6206/31/86', null, null],
            ['مشهد', 'الهیات', '641 د', 1, 12],
            ['کابل', null, '12', null, null],
        ], array_map(fn ($l) => [$l['city'], $l['library'], $l['shelfmark'], $l['volume'], $l['page']], $lines));
        $this->assertSame('قم، مرعشی: 6665', mb_substr($text, $lines[0]['offset'], mb_strlen($lines[0]['span'])));
    }

    public function test_a_copy_line_links_the_copy_its_page_or_the_entrys_title_confirms()
    {
        $source = Source::create(['code' => 'hadith-mss', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 60, 'title' => 'فهرستگان حدیث', 'short_name' => 'حدیث']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 5, 'facsimile_code' => 'hadith-5']);
        $library = fn (string $city, string $name) => Library::create(['city' => $city, 'name' => $name, 'slug' => 'l-' . uniqid()]);
        [$marashi, $majlis] = [$library('قم', 'مرعشی'), $library('تهران', 'مجلس')];
        $work = fn (string $title) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $lib, string $shelfmark, Work $w) => Manuscript::create(['work_id' => $w->id, 'library_id' => $lib->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);

        $qawl = $work('القول الصراح فی نقد الصحاح');
        $other = $work('دیوان راز');
        // number and catalogue page, the work another
        $byPage = $copy($marashi, '6665', $other);
        SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $byPage->id, 'source_id' => $source->id,
            'volume_number' => 17, 'page_start' => 231, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION, 'citation_text' => '[ف: 17-231]']);
        // the number's main part and the entry's title: a treatise of a collection
        $byTitle = $copy($majlis, '1805/3', $qawl);
        $copy($majlis, '1805/1', $other);
        // a number alone, neither page nor title agreeing: left unlinked
        $copy($majlis, '2326', $other);

        SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 5, 'item_key' => '2245',
            'position' => 1, 'page_start' => 200, 'page_end' => 200, 'title' => 'القول الصراح فی نقد الصحاح',
            'title_normalized' => 'القول الصراح فی نقد الصحاح', 'text' => "2245. القول الصراح فی نقد الصحاح\n(عربی)"]);
        $text = "2245. القول الصراح فی نقد الصحاح\n(عربی)\nنسخه‌ها:\n1/12668. قم، مرعشی: 6665، نستعلیق [فهرست مرعشی: 231/17].\n"
            . "2/12669. تهران، مجلس شورای اسلامی: 1805، نسخ، رسالۀ سوم مجموعه [فهرست مجلس: 377/9].\n"
            . '3/12670. تهران، مجلس شورای اسلامی: 2326، نسخ [فهرست مجلس: 1/1].';
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 200, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'hadith-mss', '--only' => 'holdings'])->assertSuccessful();
        $links = DB::table('source_page_links')->where('kind', 'holding')->orderBy('offset')->get();
        $this->assertSame([
            ['قم، مرعشی: 6665', $byPage->id, 'line:exact+page'],
            ['تهران، مجلس شورای اسلامی: 1805', $byTitle->id, 'line:base+title'],
        ], $links->map(fn ($l) => [$l->span, $l->target_id, $l->method])->all());
        foreach ($links as $l) {
            $this->assertSame($l->span, mb_substr($text, $l->offset, mb_strlen($l->span)));
        }

        $html = $this->get('/fa/sources/hadith-mss/5/page/200')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . route('manuscripts.show', $byTitle->id) . '"', $html);
    }

    public function test_a_library_the_lines_name_otherwise_is_the_sites()
    {
        // step 14.771: «قم، سید احمد زنجانی» is the site's «زنجانی (آیة الله)», and «آران و بیدگل، امامزاده هلال بن محمد» its «محمد
        // هلال» of «آران کاشان» (config page_links.hadith-mss.holdings.libraries)
        $source = Source::create(['code' => 'hadith-mss', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 60, 'title' => 'فهرستگان حدیث', 'short_name' => 'حدیث']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 6, 'facsimile_code' => 'hadith-6']);
        $library = fn (string $city, string $name) => Library::create(['city' => $city, 'name' => $name, 'slug' => 'l-' . uniqid()]);
        $work = Work::create(['primary_title' => 'الوافی', 'clean_title' => 'الوافی', 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $lib, string $shelfmark) => Manuscript::create(['work_id' => $work->id, 'library_id' => $lib->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        $zanjani = $copy($library('قم', 'زنجانی (آیة الله)'), '49');
        $hilal = $copy($library('آران کاشان', 'محمد هلال'), '64');

        SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 6, 'item_key' => '3001',
            'position' => 1, 'page_start' => 280, 'page_end' => 280, 'title' => 'الوافی', 'title_normalized' => 'الوافی', 'text' => "3001. الوافی\n(عربی)"]);
        $text = "3001. الوافی\n(عربی)\nنسخه‌ها:\n1/17170. قم، سید احمد زنجانی: 49، نسخ.\n2/17171. آران و بیدگل، امامزاده هلال بن محمد: 64، نسخ.";
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 280, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'hadith-mss', '--only' => 'holdings'])->assertSuccessful();
        $this->assertSame([$zanjani->id, $hilal->id], DB::table('source_page_links')->where('kind', 'holding')->orderBy('offset')->pluck('target_id')->all());
    }
}
