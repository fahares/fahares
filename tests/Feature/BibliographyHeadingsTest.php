<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Sources\CitationForms;
use App\Support\BibliographyLinks;
use App\Support\PageLinks\AuthorLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Step 14.982: a bibliography's entries to the works by the author it prints, and Monzavi's «[ف . دانشگاه ۱۳ : ۳۱۵۰]». */
class BibliographyHeadingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_author_line_is_read_in_each_books_style()
    {
        $line = fn (string $after, string $style = 'arabic', ?string $under = null) => AuthorLine::of($after, $style, $under);
        $this->assertSame(['line' => 'للسيد محمد عباس بن علي اكبر الشوشتري', 'death' => 1306], $line("\nللسيد محمد عباس بن علي اكبر الشوشتري المتوفى سنة 1306."));
        $this->assertSame('لأبي موسى جابر بن حيان الصوفي', $line(' ) في علم تدبير الحجر، لأبي موسى جابر بن حيان الصوفي. طبع')['line']);
        $this->assertSame(1250, $line(" فقه\nتأليف: القاضي محمد بن علي الشوكاني الصنعاني (1250)")['death']);
        // the name after «كتاب» is the other book's author
        $this->assertNull($line(' ) فارسي نقد فيه كتاب چهار آينه للمولى محب على الأصفهاني')['line']);
        $this->assertSame('عبد الحسین آیتی یزدی (آواره)، یزد، ', $line(":\nعبد الحسین آیتی یزدی (آواره)، یزد، 1357 ق، سربی", 'persian')['line']);
        $this->assertSame('رضا قلی خان هدایت در ', $line(' تألیف رضا قلی خان هدایت در 1260 ق', 'persian')['line']);
        $this->assertSame('احمد قاسمی', $line(":\nطهران، 1326 ش", 'under', 'احمد قاسمی')['line']);
        $this->assertNull($line(":\nشهید ثانی، ترجمه، طهران", 'under', 'ساعدی خراسانی')['line']);
    }

    public function test_al_dharias_titles_link_the_works_of_the_author_printed()
    {
        $source = Source::create(['code' => 'dharia', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 50, 'title' => 'الذریعة', 'short_name' => 'الذریعة']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 13, 'facsimile_code' => 'dharia-13']);
        $work = fn (string $title, string $author, ?int $death = null) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
            'author_id' => Person::create(['name' => $author, 'normalized_name' => $author, 'slug' => 'p-' . uniqid(), 'death_year_hijri' => $death])->id]);
        $bell = $work('شرح دعاء الصباح', 'تنکابنی، محمد بن سلیمان');
        $work('سؤال و جواب', 'مجلسی، محمد باقر بن محمد تقی', 1110);
        $tusi = $work('المبسوط', 'طوسی، محمد بن حسن', 460);
        $work('اصول الفقه', 'حلی یمانی، احمد بن سلیمان', 900);
        $texts = [
            '( 928 : شرح دعاء الصباح ) للميرزا محمد بن سليمان التنكابني صاحب القصص.',
            '( 929 : سؤال و جواب ) للمولى محمد تقي المجلسي. اسمه المسئولات.',
            '( 930 : المبسوط ) للشيخ محمد بن الحسن الطوسي المتوفى سنة 460.',
            '( 931 : أصول الفقه ) للشيخ أحمد بن سليمان الحلي اليماني المتوفى سنة 1250.',
        ];
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 254, 'text' => implode("\n\n", $texts)]);
        foreach (['شرح دعاء الصباح', 'سؤال و جواب', 'المبسوط', 'أصول الفقه'] as $n => $title) {
            SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 13, 'item_key' => (string) (928 + $n), 'position' => $n + 1, 'entry_number' => 928 + $n,
                'kind' => 'entry', 'page_start' => 254, 'page_end' => 254, 'title' => $title, 'title_normalized' => $title, 'text' => $texts[$n]]);
        }

        $this->artisan('sources:link-page-refs', ['source' => 'dharia', '--only' => 'headings'])->assertSuccessful();
        $this->assertSame([['شرح دعاء الصباح', $bell->id], ['المبسوط', $tusi->id]],
            DB::table('source_page_links')->where('kind', 'heading')->orderBy('offset')->get()->map(fn ($l) => [$l->span, $l->target_id])->all());
        // the link's title holds «(پیوند ماشینی)», which does not cut the heading
        $html = $this->get('/fa/sources/dharia/13/page/254')->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'book-sheet__mark--work-guess'));
        $this->assertDoesNotMatchRegularExpression('/[\x{E020}-\x{E022}]/u', $html);
    }

    public function test_monzavis_citations_of_the_catalogues_are_read()
    {
        $codes = ['459301b5ba0f' => 10, 'e745d8f70fe2' => 7, 'af2952129bfd' => 54, '37ef5a7d7428' => 13, '0ebf22c6bcd9' => 5, '86c8a806d584' => 30, 'b9897ff5222f' => 20, 'cd2ea8948ede' => 3,
            '390be0eedcbf' => 1, '7006195fe18b' => 1, '2153c3d5f1cc' => 1, '7ac531af190e' => 10, '6eea1e909060' => 3, 'ae0847c98256' => 3, '585773391c0a' => 2, '54ef008d33d5' => 1];
        foreach ($codes as $code => $volumes) {
            $source = Source::create(['code' => "catalogue-{$code}", 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => $code, 'volumes_count' => $volumes]);
            foreach (range(1, $volumes) as $n) {
                SourceVolume::create(['source_id' => $source->id, 'volume_number' => $n, 'page_first' => $code === '86c8a806d584' && $n === 7 ? 529 : 1, 'page_last' => 5000]);
            }
        }
        Source::create(['code' => 'farhangnameha', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 50, 'title' => 'فرهنگنامه‌ها', 'volumes_count' => 1]);
        Source::create(['code' => 'monzavi-nuskhe', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 50, 'title' => 'فهرست نسخه‌های خطی فارسی', 'volumes_count' => 6]);
        ob_start();
        require database_path('data/citation_forms_monzavi_nuskhe_step14_982.php');
        ob_end_clean();
        $this->assertSame(15, SourceCitationForm::count());
        $cite = function (string $text) {
            $cites = array_column(BibliographyLinks::inProse($text, 'monzavi-nuskhe'), 'cite');

            return $cites ? implode(' ', [str_replace('catalogue-', '', $cites[0]['source']), $cites[0]['volume'], $cites[0]['page']]) : null;
        };
        foreach ([
            '8168ـ دانشگاه ۴۱۸۲ : نستعلیق ، ۲۶۴ گ ۱۹ س [ف . دانشگاه ۱۳ : ۳۱۵۰] .' => '459301b5ba0f 13 3150',
            '[ف. دانشگاه ۳ : ۳۰۶]' => 'e745d8f70fe2 3 306',
            '[ف.مجلس۱۰: ۲۳۰]' => 'af2952129bfd 10 230',
            '[ترجمۀ ایرج افشار ، نسخه‌ها ۴ : ۴۵۹]' => '37ef5a7d7428 4 459',
            '[ف . رضوی ۷ : ۴۴۶]' => '86c8a806d584 7 446',
            '[ف. ملی تبریز ۱: ۱۴]' => '6eea1e909060 1 14',
            '[ف. الهیات ۱ : ۳۸]' => '7006195fe18b 1 38',
            '[ف. الهیات ۲ : ۱۵]' => '390be0eedcbf 2 15',
            '[ف. حقوق : ۱۷]' => '2153c3d5f1cc 1 17',
            '[ف. ملك ، فارسی: ۵۸]' => '7ac531af190e 2 58',
            '[ف. ملك، مجموعه‌ها : ۱۲۷]' => '7ac531af190e 5 127',
            '[فیلمها : ۵۸۹]' => 'ae0847c98256 1 589',
            '[ف. بنگال : ۵۸]' => null,
            '8168ـ دانشگاه ۸/۳ : نستعلیق' => null,
        ] as $text => $expected) {
            $this->assertSame($expected, $cite($text), $text);
        }
        CitationForms::forget();
    }
}
