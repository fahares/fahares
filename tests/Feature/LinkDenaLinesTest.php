<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Support\PageLinks\UnionLines;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * sources:link-page-refs dena --only=holdings (step 14.548): Dena's copy line «(تهران - ملک ش: ۳ / ۵۱۰۹) … [ف: ۸ -
 * ۲۰۷]» links the copy of that library and number (written right to left) that its catalogue page or the entry
 * heading's title confirms.
 */
class LinkDenaLinesTest extends TestCase
{
    public function test_the_lines_are_read_with_their_number_and_catalogue()
    {
        $text = "• آب حیات / کلام / فارسی [7]\n۴. (قم - گلپایگانی ش: ۲ / ۵۸۶۱ - ۲۰۱ / ۲۹) / نستعلیق / قرن ۱۳ / [ف: ۱ - ۳]\n"
            . "۵. (تهران - مجلس ش: ۱ / ۱۱۸) / نستعلیق / [سنا ف: ۱ - ۶۱]\n۶. (ایران - مشهد - رضوی ش: ۲۸) / ۱۲۵۰ / [ف: ۲۵۰]";
        $lines = UnionLines::in($text);
        $this->assertSame(['heading', 'آب حیات'], [$lines[0]['type'], $lines[0]['title']]);
        $this->assertSame([
            ['قم', 'گلپایگانی', '5861/2-29/201', 'ف', 1, 3],
            ['تهران', 'مجلس', '118/1', 'سنا ف', 1, 61],
            ['مشهد', 'رضوی', '28', 'ف', null, 250],
        ], array_map(fn ($l) => [$l['city'], $l['library'], UnionLines::shelfmark($l['shelfmark']), $l['series'], $l['volume'], $l['page']], array_slice($lines, 1)));
        $this->assertSame('(قم - گلپایگانی ش: ۲ / ۵۸۶۱ - ۲۰۱ / ۲۹)', mb_substr($text, $lines[1]['offset'], mb_strlen($lines[1]['span'])));
        $this->assertSame(5861, UnionLines::main('5861/2-29/201'));
    }

    /** Volume 5 was read by OCR: its numbers are unspaced, as printed (step 14.965) */
    public function test_the_unspaced_numbers_of_volume_5_keep_their_order_and_a_library_may_hold_a_bracket()
    {
        $this->assertSame(['40/3', '5191-26/71', '4281/2-22/1', '6175/3-ف', '40/3', '7862/30'], array_map(UnionLines::shelfmark(...),
            ['40/3', '5191-26/71', '4281/2-22/1', '6175/3-ف', '3 / 40', '30 / 7862']));
        $lines = UnionLines::in("۱۱۹۱۰۴. (تهران - مهدوی، اصغر (دکتر) ش: ۴۲۸/۲) / نستعلیق / [نشریه: ۲ - ۱۱۷]\n۱۱۹۱۰۵. (قم - مرعشی ش: ۷۶۵/۴) نسخ / [ف: ۲ - ۳۷۴]\n"
            . '۱۳۹۶۰۴. (تهران - مجلس ش: ۶۰۷/۳۴) / اشکال در رمل / [سنا: ف - ۱ - ۳۹۵]');
        $this->assertSame(['سنا', 1, 395], [$lines[2]['series'], $lines[2]['volume'], $lines[2]['page']]);
        $this->assertSame([['مهدوی، اصغر (دکتر)', '428/2', 117], ['مرعشی', '765/4', 374]],
            array_map(fn ($l) => [$l['library'], $l['shelfmark'], $l['page']], array_slice($lines, 0, 2)));
    }

    public function test_a_copy_line_links_the_copy_its_page_or_title_confirms()
    {
        $source = Source::create(['code' => 'dena', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'دنا', 'short_name' => 'دنا']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3, 'facsimile_code' => 'dena-3']);
        $library = fn (string $city, string $name) => Library::create(['city' => $city, 'name' => $name, 'slug' => 'l-' . uniqid()]);
        [$malek, $majlis, $sena] = [$library('تهران', 'ملک'), $library('تهران', 'مجلس'), $library('تهران', 'مجلس سنا')];
        $work = fn (string $title) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $lib, string $shelfmark, Work $w) => Manuscript::create(['work_id' => $w->id, 'library_id' => $lib->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        $cited = fn (Manuscript $m, int $v, int $page) => SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $m->id, 'source_id' => $source->id,
            'volume_number' => $v, 'page_start' => $page, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION, 'citation_text' => "[ف: {$v}-{$page}]"]);

        $atash = $work('آتشک');
        $other = $work('دیوان راز');
        // number and page
        $byPage = $copy($malek, '5109/3', $other);
        $cited($byPage, 8, 207);
        $copy($malek, '5109/4', $other);
        // number and the heading's title, the page another
        $byTitle = $copy($malek, '4504/7', $atash);
        $cited($byTitle, 7, 999);
        // «مجلس» with «سنا ف» is the Senate's
        $inSena = $copy($sena, '1198', $atash);
        $cited($inSena, 2, 166);
        $copy($majlis, '1198', $other);
        // a number of no copy, and a number of two copies neither page nor title confirms
        $copy($malek, '6000/1', $other);
        $copy($malek, '6000/2', $other);

        // the heading on the page before carries over
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 9, 'text' => "• آتشک / پزشکی / فارسی [5]\nجلال الدین"]);
        $text = "۶۳. (تهران - ملک ش: ۳ / ۵۱۰۹) / نستعلیق / قرن ۱۲ / [ف: ۸ - ۲۰۷]\n۶۴. (تهران - ملک ش: ۷ / ۴۵۰۴ /) نستعلیق / [ف - ۷ - ۴۱۴]\n"
            . "۶۵. (تهران - مجلس ش: ۱۱۹۸) / [سنا ف: ۲ - ۱۶۶]\n۶۶. (تهران - ملک ش: ۹۹۹۹) / [ف: ۱ - ۱]\n۶۷. (تهران - ملک ش: ۶۰۰۰) / [ف: ۱ - ۱]";
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 10, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'dena', '--only' => 'holdings'])->assertSuccessful();
        $links = DB::table('source_page_links')->where('kind', 'holding')->orderBy('offset')->get();
        $this->assertSame([
            ['(تهران - ملک ش: ۳ / ۵۱۰۹)', $byPage->id, 'line:exact+page'],
            ['(تهران - ملک ش: ۷ / ۴۵۰۴ /)', $byTitle->id, 'line:exact+title'],
            ['(تهران - مجلس ش: ۱۱۹۸)', $inSena->id, 'line:exact+page'],
        ], $links->map(fn ($l) => [$l->span, $l->target_id, $l->method])->all());
        foreach ($links as $l) {
            $this->assertSame($l->span, mb_substr($text, $l->offset, mb_strlen($l->span)));
        }

        $html = $this->get('/fa/sources/dena/3/page/10')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="' . route('manuscripts.show', $byPage->id) . '"', $html);
    }

    public function test_a_library_named_otherwise_is_the_sites()
    {
        // step 14.772: Dena's «شورا» is the Majlis library («سنا ف» its Senate's copies), and «روضاتی» the library of either
        // Rawdati, the number and page deciding (UnionLineResolver::ALIASES)
        $source = Source::create(['code' => 'dena', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'دنا', 'short_name' => 'دنا']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 4, 'facsimile_code' => 'dena-4']);
        $library = fn (string $city, string $name) => Library::create(['city' => $city, 'name' => $name, 'slug' => 'l-' . uniqid()]);
        [$majlis, $sena] = [$library('تهران', 'مجلس'), $library('تهران', 'مجلس سنا')];
        [$ahmad, $ali] = [$library('اصفهان', 'روضاتی، سید احمد'), $library('اصفهان', 'روضاتی، سید محمد علی')];
        $work = Work::create(['primary_title' => 'برزخيه', 'clean_title' => 'برزخيه', 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $lib, string $shelfmark) => Manuscript::create(['work_id' => $work->id, 'library_id' => $lib->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        $cited = fn (Manuscript $m, int $v, int $page) => SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $m->id, 'source_id' => $source->id,
            'volume_number' => $v, 'page_start' => $page, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION, 'citation_text' => "[ف: {$v}-{$page}]"]);
        $inMajlis = $copy($majlis, '3067/2');
        $cited($inMajlis, 8, 207);
        $inSena = $copy($sena, '450');
        $cited($inSena, 2, 166);
        $copy($majlis, '450');
        $copy($ahmad, '7');
        $inAli = $copy($ali, '12');
        $cited($inAli, 1, 30);

        $text = "• برزخيه / عرفان / فارسی [3]\n۱. (تهران - شورا ش: ۲ / ۳۰۶۷) / نسخ / [ف: ۸ - ۲۰۷]\n۲. (ته ران - شورا ش: ۴۵۰) / [سنا ف: ۲ - ۱۶۶]\n"
            . '۳. (اصفهان - روضاتی ش: ۱۲) / [ف: ۱ - ۳۰]';
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 5, 'text' => $text]);

        $this->artisan('sources:link-page-refs', ['source' => 'dena', '--only' => 'holdings'])->assertSuccessful();
        $this->assertSame([$inMajlis->id, $inSena->id, $inAli->id], DB::table('source_page_links')->where('kind', 'holding')->orderBy('offset')->pluck('target_id')->all());
    }

    /** Step 14.969: a heading links the work of the copies under it, or the one of its title and author */
    public function test_a_heading_links_its_work()
    {
        $lines = UnionLines::in("• حاشیة القوانین = حاشیة\nقوانین / اصول فقه / عربی [۱]\nیزدی حائری، محمد باقر بن مرتضی (۱۲۳۹ -\n۱۲۹۸ ق)\n"
            . "• رسائل\nابوسهل جرجانی، عیسی بن یحیی (۳۶۱ - ۴۰۱ ق)\n۱۳۴۰۰۴. (تهران - ملک ش: ۳) / نسخ\n• رسائل [۴]\nوابسته به: الف، ب\n");
        $this->assertSame([['حاشیة القوانین = حاشیة قوانین', 'یزدی حائری، محمد باقر بن مرتضی'], ['رسائل', 'ابوسهل جرجانی، عیسی بن یحیی'], ['رسائل', null]],
            array_map(fn ($l) => [$l['title'], $l['author']], array_values(array_filter($lines, fn ($l) => $l['type'] === 'heading'))));

        $source = Source::create(['code' => 'dena', 'kind' => Source::KIND_UNION_CATALOGUE, 'rank' => 90, 'title' => 'دنا', 'short_name' => 'دنا']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 5, 'facsimile_code' => 'dena-5']);
        $malek = Library::create(['city' => 'تهران', 'name' => 'ملک', 'slug' => 'l-' . uniqid()]);
        $author = \App\Models\Person::create(['name' => 'یزدی حائری، محمد باقر بن مرتضی', 'normalized_name' => 'یزدی حائری محمد باقر بن مرتضی', 'slug' => 'p-' . uniqid()]);
        $work = fn (string $title, ?int $by = null) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'author_id' => $by, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (string $shelfmark, Work $w) => Manuscript::create(['work_id' => $w->id, 'library_id' => $malek->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        // two works of one title: the copy tells, on the page after the heading's
        $work('ذریعة النجاة');
        $second = $work('ذریعة النجاة');
        $copy('40/3', $second);
        // no copy on the site, the title and the author
        $work('ذریعة المعاد');
        $named = $work('ذریعة المعاد', $author->id);
        // its copy is of a work of another title
        $copy('77', $work('شرح دیوان علقمة'));
        $one = "نک: چیزی دیگر\n• ذریعة\nالنجاة / فقه / فارسی [۱]";
        $two = "۱۳۱۸۵۳. (تهران - ملک ش: ۴۰/۳) / نسخ / [ف: ۴۵]\n• ذریعة المعاد / فقه / فارسی [۱]\nیزدی حائری، محمد باقر بن مرتضی (۱۲۳۹ - ۱۲۹۸ ق)\n"
            . "۱۳۱۸۵۵. (تهران - ملک ش: ۹۹۹) / نسخ\n• دیوان علقمه / شعر / عربی [۱]\n۱۳۱۸۵۶. (تهران - ملک ش: ۷۷) / نسخ";
        foreach ([1 => $one, 2 => $two] as $page => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => $page, 'text' => $text]);
        }

        $this->artisan('sources:link-page-refs', ['source' => 'dena'])->assertSuccessful();
        $this->artisan('sources:link-page-refs', ['source' => 'dena', '--only' => 'headings'])->assertSuccessful();
        $this->assertSame([["ذریعة\nالنجاة", $second->id, 'heading:copies+title'], ['ذریعة المعاد', $named->id, 'heading:title+author']],
            DB::table('source_page_links')->where('kind', 'heading')->orderBy('id')->get()->map(fn ($l) => [$l->span, $l->target_id, $l->method])->all());
        $this->assertStringContainsString('<a href="' . route('works.show', $second) . '"', $this->get('/fa/sources/dena/5/page/1')->assertOk()->getContent());
        $this->assertStringContainsString('<a href="' . route('works.show', $named) . '"', $this->get('/fa/sources/dena/5/page/2')->assertOk()->getContent());
        // a work merged into another since the run
        $into = $work('ذخیره');
        \App\Models\EntityRedirect::recordRedirect('works', $named->id, $into->id);
        $named->delete();
        $this->assertStringContainsString('<a href="' . route('works.show', $into) . '"', $this->get('/fa/sources/dena/5/page/2')->assertOk()->getContent());
    }

    /** Step 14.972: where the entries are kept, an entry's title links its work, but for one a work is tied to */
    public function test_an_entrys_title_links_its_work()
    {
        $source = Source::create(['code' => 'hadith-mss', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 50, 'title' => 'فهرستگان حدیث', 'short_name' => 'فهرستگان']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 8, 'facsimile_code' => 'hadith-8']);
        $library = Library::create(['city' => 'قم', 'name' => 'مرعشی', 'slug' => 'l-' . uniqid()]);
        $person = fn (string $name) => \App\Models\Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid()])->id;
        $work = fn (string $title, ?int $by = null) => Work::create(['primary_title' => $title, 'clean_title' => $title, 'author_id' => $by, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (string $shelfmark, Work $w) => Manuscript::create(['work_id' => $w->id, 'library_id' => $library->id, 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'sequence_number' => 1]);
        $kashshi = $work('رجال کشی');
        $copy('12', $kashshi);
        // a copy of another man's work of the title
        $copy('13', $work('ذخیرة الحساب', $person('قوشچی، علاءالدین')));
        $named = $work('کشف الیقین', $person('تبریزی، صدرالدین بن محب علی'));
        $tied = $work('زاد المعاد الکبیر');
        $copy('15', $tied);
        $texts = [
            "1. اختیار معرفة الرجال (رجال کشی)\n(عربی)\nاز: مؤلف ناشناخته\nنسخه‌ها:\n1/20571 - قم، مرعشی: 12، نسخ [فهرست مرعشی: 25/1].",
            "2. ذخیرة الحساب\n(فارسی)\nاز: حسین بن عزالدین عشاقی\nنسخه‌ها:\n20572 - قم، مرعشی: 13، نسخ [فهرست مرعشی: 26/1].",
            "3. کشف الیقین\n(فارسی)\nاز: صدر الدین بن محب علی تبریزی (قرن 11 ق)\nشرحی است.",
            "4. زاد المعاد الکبیر\n(فارسی)\nنسخه‌ها:\n20573 - قم، مرعشی: 15، نسخ [فهرست مرعشی: 27/1].",
        ];
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 10, 'text' => implode("\n\n", $texts)]);
        foreach (['اختیار معرفة الرجال رجال کشی', 'ذخیرة الحساب', 'کشف الیقین', 'زاد المعاد الکبیر'] as $n => $title) {
            $items[] = \App\Models\SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 8, 'item_key' => (string) ($n + 1), 'position' => $n + 1,
                'entry_number' => $n + 1, 'kind' => 'entry', 'page_start' => 10, 'page_end' => 10, 'title' => $title, 'title_normalized' => $title, 'text' => $texts[$n]]);
        }
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $tied->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id, 'source_item_id' => $items[3]->id,
            'volume_number' => 8, 'page_start' => 10, 'origin' => SourceEntry::ORIGIN_MATCH]);

        $this->artisan('sources:link-page-refs', ['source' => 'hadith-mss', '--all' => true])->assertSuccessful();
        $this->assertSame(3, DB::table('source_page_links')->where('kind', 'holding')->count());
        $this->assertSame([['اختیار معرفة الرجال (رجال کشی)', $kashshi->id, 'heading:copies+title'], ['کشف الیقین', $named->id, 'heading:title+author']],
            DB::table('source_page_links')->where('kind', 'heading')->orderBy('offset')->get()->map(fn ($l) => [$l->span, $l->target_id, $l->method])->all());
        $html = $this->get('/fa/sources/hadith-mss/8/page/10')->assertOk()->getContent();
        foreach ([$kashshi, $named, $tied] as $w) {
            $this->assertStringContainsString('<a href="' . route('works.show', $w) . '"', $html);
        }
        $this->assertDoesNotMatchRegularExpression('/[\x{E020}-\x{E022}]/u', $html);

        // the entry tied to the work since: one link, not one in the other
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $named->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id, 'source_item_id' => $items[2]->id,
            'volume_number' => 8, 'page_start' => 10, 'origin' => SourceEntry::ORIGIN_MATCH]);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*data-work-link[^>]*>[^<]*<a /u', $this->get('/fa/sources/hadith-mss/8/page/10')->assertOk()->getContent());
    }
}
