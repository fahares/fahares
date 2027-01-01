<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Sources\Bibliography\ItemMatcher;
use App\Support\PageLinks\NumberedLines;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Monzavi's «فهرست نسخه‌های خطی فارسی» (step 14.962): its copy lines, «21296ـ تهران ، ملی ۲۹۰/۸ ف : … [ف. ملی۱: ۲۸۴]», read by
 * NumberedLines and linked to the site's copies, and the other names its headings give a work.
 */
class MonzaviNuskheTest extends TestCase
{
    public function test_the_lines_are_read_with_their_library_number_and_catalogue_page()
    {
        $text = "دیوان آصفی قهستانی\nخواجه‌آصفی، درگذشتۀ ۹۲۰ .\nبنگرید : ذریعه ۹: ۸ .\n"
            . "21296ـ تهران ، ملی ۲۹۰/۸ ف : نستعلیق حسین، ۹۷۹ (ص۵۴۷ـ ۶۱۰)، زرین[ف. ملی۱: ۲۸۴] .\n"
            . "21297ـ ملك ۵۹۷۱: نستعلیق خوش سدۀ۱۰ ، ۷۸گ ۱۴س[رؤیت].\n"
            . "18051 ـ تهران، دانشسرایعالی، قریب ۸۹/۲: نستعلیق [نسخه‌ها ۵: ۶۳۹] .\n"
            . "17647 [؟] ـ رضوی ۳۴۸/۲ ادبیات (۴۵۸۹) : نستعلیق [ف. رضوی ۷: ۳۶۳].\n"
            . "1478ـ رضوی ۴۹ ریاضی : نستعلیق ۱۰۳۴ [ ف. رضوی ۳ :۳۱۶] .\n"
            . "1580ـ الهیات ۲۴۵/۴د : نستعلیق [ف. الهیات ۱:۲۶۵] .\n"
            . "1234- آصفیه ۳۱۲: نوشتۀ ۱۲۶۲ق [ف. آصفیه ۱ : ۸۰۶] .\n"
            . '1482ـ بانکیپور...: نوشتۀ ۱۰۹۷ ق .';
        $lines = NumberedLines::in($text, NumberedLines::keyed(['تهران، ملی' => ['تهران', 'ملی', 'dash'], 'ملک' => ['تهران', 'ملک'],
            'تهران، دانشسرایعالی، قریب' => ['تهران', 'قریب'], 'رضوی' => ['مشهد', 'رضوی', 'general'], 'الهیات' => ['تهران', 'الهیات']]));
        $this->assertSame([
            ['ملی', '290/8-ف', 1, 284],
            ['ملک', '5971', null, null],
            ['قریب', '89/2', null, null],
            ['رضوی', '4589/2', 7, 363],
            ['رضوی', '', 3, 316],
            ['الهیات', '245/4د', 1, 265],
            [null, '312', 1, 806],
        ], array_map(fn ($l) => [$l['library'], $l['shelfmark'], $l['volume'], $l['page']], $lines));
        foreach ($lines as $l) {
            $this->assertSame($l['span'], mb_substr($text, $l['offset'], mb_strlen($l['span'])));
        }
    }

    public function test_a_line_links_the_copy_its_page_or_a_name_of_the_work_confirms()
    {
        $source = Source::create(['code' => 'monzavi-nuskhe', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 60, 'title' => 'فهرست نسخه‌های خطی فارسی', 'short_name' => 'منزوی']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => 'monzavi-nuskhe']);
        $library = fn (string $city, string $name) => Library::create(['city' => $city, 'name' => $name, 'slug' => 'l-' . uniqid()]);
        [$majlis, $malek, $razavi] = [$library('تهران', 'مجلس'), $library('تهران', 'ملک'), $library('مشهد', 'رضوی')];
        $work = fn (string $title) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $lib, string $shelfmark, Work $w) => Manuscript::create(['work_id' => $w->id, 'library_id' => $lib->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        $cite = fn (Manuscript $m, int $v, int $p) => SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $m->id, 'source_id' => $source->id,
            'volume_number' => $v, 'page_start' => $p, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION, 'citation_text' => "[ف: {$v}-{$p}]"]);

        [$fatiha, $rules, $other] = [$work('تفسیر سوره فاتحه'), $work('قواعد القرآن'), $work('دیوان راز')];
        $cite($byPage = $copy($majlis, '1174', $other), 3, 639);
        $byName = $copy($malek, '5418/1', $fatiha);
        $squashed = $copy($malek, '700', $rules);
        $copy($malek, '900', $other); // a number alone: left unlinked
        // Razavi's copies known by their section: the catalogue page and the title; two lines at one copy are left
        $cite($section = $copy($razavi, '1460', $fatiha), 4, 408);
        $cite($copy($razavi, '1559', $rules), 4, 500);

        $entries = ["سلوك‌الملوك = تفسیر سورۀ فاتحه\nاز شاه نعمت‌الله ولی .\n1 ـ مجلس ۱۱۷۴ : نستعلیق [ف . مجلس ۳: ۶۳۹]\n2ـ ملك ۵۴۱۸/۱ : نسخ [رؤیت] .\n3ـ ملك ۹۰۰: نسخ .\n4ـ رضوی ۲۶۳ تفسیر: نسخ [ف. رضوی ۴ : ۴۰۸] .",
            "قواعدالقرآن\nناشناخته .\n5ـ ملك ۷۰۰: نسخ .\n6ـ رضوی ۱۸۳ تفسیر: نسخ [ف. رضوی ۴ : ۵۰۰] .\n7ـ رضوی ۲۸۲ تفسیر: نسخ [ف. رضوی ۴ : ۵۰۰] ."];
        foreach ($entries as $i => $t) {
            $title = trim(explode('=', strtok($t, "\n"))[0]);
            SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 1, 'item_key' => '52#' . ($i + 1),
                'position' => $i + 1, 'page_start' => 52, 'page_end' => 52, 'title' => $title, 'title_normalized' => $title, 'text' => $t]);
        }
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 52, 'text' => implode("\n", $entries)]);

        $this->artisan('sources:link-page-refs', ['source' => 'monzavi-nuskhe', '--only' => 'holdings'])->assertSuccessful();
        $this->assertSame([
            ['مجلس ۱۱۷۴', $byPage->id, 'line:exact+page'],
            ['ملك ۵۴۱۸/۱', $byName->id, 'line:exact+title'],
            ['رضوی ۲۶۳', $section->id, 'line:page+title'],
            ['ملك ۷۰۰', $squashed->id, 'line:exact+squashed'],
        ], DB::table('source_page_links')->where('kind', 'holding')->orderBy('offset')->get()->map(fn ($l) => [$l->span, $l->target_id, $l->method])->all());
    }

    public function test_a_work_is_found_by_another_name_of_the_heading()
    {
        $items = [
            ['id' => 1, 'entry_number' => null, 'title' => 'سفینة النجات', 'text' => "سفینة النجات\nاز همو ."],
            ['id' => 2, 'entry_number' => null, 'title' => 'شرح آیۀ نور', 'text' => "شرح آیۀ نور = لوایح\nاز شاه نعمت‌الله ولی ."],
            ['id' => 3, 'entry_number' => null, 'title' => 'توبه', 'text' => "توبه = رساله در...\nناشناخته ."],
        ];
        $this->assertSame([2, 'entry'], array_slice(array_values((new ItemMatcher)->match(['لوایح'], 'نعمة الله ولی', null, $items)), 0, 2));
        // «رساله در...» is no name
        $this->assertNull((new ItemMatcher)->match(['رساله در حساب'], null, null, [$items[2]]));
    }
}
