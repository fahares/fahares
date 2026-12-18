<?php

namespace Tests\Feature;

use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.698: the author lines the pages link are indexed (sources:index-author-lines), and the person's page lists
 * them among his mentions by source, a few of each source with a link to all; the source's page does not draw the
 * index again.
 */
class AuthorLineMentionsTest extends TestCase
{
    public function test_a_catalogues_author_lines_are_indexed_and_listed_on_the_persons_page_by_source()
    {
        $source = Source::create(['code' => 'masjid-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => 'فهرست مسجد اعظم', 'short_name' => 'مسجد اعظم']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3, 'facsimile_code' => 'masjid-test']);
        $yazdi = Person::create(['name' => 'یزدی، محمد کاظم بن عبدالعظیم', 'normalized_name' => 'یزدی، محمد کاظم بن عبدالعظیم', 'slug' => 'p-' . uniqid(), 'is_author' => true]);
        // six of his works on the page, each with its «از:» line
        $lines = [];
        foreach (range(1, 6) as $n) {
            $title = "رسالة {$n} فی الفقه";
            $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
                'author_id' => $yazdi->id, 'author_name' => $yazdi->name]);
            $copy = Manuscript::create(['work_id' => $work->id, 'shelfmark' => (string) (140 + $n), 'volume_number' => 1, 'page_start' => 1]);
            $text = "{$n} - {$title} «1 - 10» (فقه - عربی)\nاز: سید محمد کاظم طباطبائی یزدی (1337 ق).";
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'volume_number' => 3, 'page_start' => 9, 'text_page' => 9, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => 'catalogue',
                'status' => SourceEntry::STATUS_VERIFIED, 'entry_text' => $text]);
            $lines[] = $text;
        }
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 9, 'text' => implode("\n", $lines)]);

        $this->artisan('sources:index-author-lines', ['source' => ['masjid-test']])->assertSuccessful();
        $this->artisan('sources:index-author-lines', ['source' => ['masjid-test']])->assertSuccessful();

        $rows = DB::table('source_page_links')->where('kind', 'author-line')->get();
        $this->assertCount(6, $rows);
        $this->assertSame([[$page, Person::class, $yazdi->id, 'سید محمد کاظم طباطبائی یزدی']], $rows->map(fn ($r) => [$r->source_page_id, $r->target_type, $r->target_id, $r->span])->unique()->values()->all());
        foreach ($rows as $r) {
            $this->assertSame($r->span, mb_substr(implode("\n", $lines), $r->offset, mb_strlen($r->span)));
        }

        // the page marks each line once: the index is not drawn again
        $html = $this->get('/fa/sources/masjid-test/3/page/9')->assertOk()->getContent();
        $this->assertSame(6, substr_count($html, 'data-record-link="person"'));

        // the person's page: five of the source's six, and a link to all of them
        $html = $this->get(route('people.show', $yazdi))->assertOk()->getContent();
        $this->assertSame(5, substr_count($html, 'سید محمد کاظم طباطبائی یزدی</mark>'));
        $this->assertStringContainsString('data-mentions-more', $html);
        $this->assertStringContainsString('همۀ ۶ یادکرد در مسجد اعظم', $html);
        $all = $this->get(route('people.show', $yazdi) . '?mentions_source=masjid-test')->assertOk()->getContent();
        $this->assertSame(6, substr_count($all, 'سید محمد کاظم طباطبائی یزدی</mark>'));
        $this->assertStringContainsString('data-mentions-back', $all);
    }

    public function test_a_copys_scribe_is_linked_to_his_person_and_the_copy_keeps_its_line()
    {
        $source = Source::create(['code' => 'masjid-scribe', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => 'فهرست مسجد اعظم', 'short_name' => 'مسجد اعظم']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 2, 'facsimile_code' => 'masjid-scribe']);
        $scribe = Person::create(['name' => 'ابراهیم بن اسماعیل', 'normalized_name' => 'ابراهیم بن اسماعیل', 'slug' => 'p-' . uniqid()]);
        $other = Person::create(['name' => 'ابوالحسن بن نورالله موسوی', 'normalized_name' => 'ابوالحسن بن نورالله موسوی', 'slug' => 'p-' . uniqid()]);
        $texts = [];
        foreach ([[$scribe, 'ابراهیم بن اسماعیل', 'ش 1903، 199 برگ، 18×25، نسخ ابراهیم بن اسماعیل در 1032'],
            [$other, 'ابوالحسن بن نورالله موسوی', "ش 1904، 20 برگ\nخط: نسخ، کا: ابوالحسن بن نور الله موسوی، تا: 1269ق"]] as $n => [$person, $name, $copyText]) {
            $title = 'رسالة فی الطهارة ' . ($n + 1);
            $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
            $copy = Manuscript::create(['work_id' => $work->id, 'shelfmark' => (string) (1903 + $n), 'volume_number' => 1, 'page_start' => 1]);
            $copy->forceFill(['scribe_id' => $person->id, 'scribe_name' => $name])->save();
            $entry = ($n + 1) . " - {$title} (فقه - عربی)";
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'volume_number' => 2, 'page_start' => 5, 'text_page' => 5, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => 'catalogue',
                'status' => SourceEntry::STATUS_VERIFIED, 'entry_text' => $entry, 'copy_text' => $copyText]);
            $texts[] = $entry . "\n" . $copyText;
        }
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 5, 'text' => implode("\n\n", $texts)]);

        $html = $this->get('/fa/sources/masjid-scribe/2/page/5')->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, route('people.show', $scribe) . '"') + substr_count($html, route('people.show', $other) . '"'));
        // the copy's line, cut around the name, keeps its link on both sides
        $copyUrl = route('manuscripts.show', Manuscript::where('shelfmark', '1903')->first());
        $this->assertSame(2, substr_count($html, 'href="' . $copyUrl . '"'));

        $this->artisan('sources:index-author-lines', ['source' => ['masjid-scribe']])->assertSuccessful();
        $rows = DB::table('source_page_links')->where('kind', 'scribe-line')->orderBy('offset')->get();
        $this->assertSame([[$page, $scribe->id, 'ابراهیم بن اسماعیل'], [$page, $other->id, 'ابوالحسن بن نور الله موسوی']],
            $rows->map(fn ($r) => [$r->source_page_id, $r->target_id, $r->span])->all());
        $this->assertStringContainsString('ابراهیم بن اسماعیل</mark>', $this->get(route('people.show', $scribe))->assertOk()->getContent());
    }

    public function test_an_author_named_in_his_works_heading_is_linked_and_so_is_az_hamu()
    {
        $source = Source::create(['code' => 'malek-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => 'فهرست ملک', 'short_name' => 'ملک']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 5, 'facsimile_code' => 'malek-test']);
        $ahsai = Person::create(['name' => 'احسائی، احمد بن زین الدین', 'normalized_name' => 'احسائی احمد بن زین الدین', 'slug' => 'p-' . uniqid()]);
        $other = Person::create(['name' => 'رشتی، کاظم بن قاسم', 'normalized_name' => 'رشتی کاظم بن قاسم', 'slug' => 'p-' . uniqid()]);
        $headings = [[$ahsai, '۱ ـ اسرار التجوید (عربی) : احمدبن زین‌الدین احسائی ، در شش فصل .'],
            [$ahsai, '۲ ـ مخارج الحروف (عربی) : از همو .'],
            // «همو» of the heading before, but the record names another author: left unlinked
            [$other, '۳ ـ رسالة فی الحروف (عربی) : از همو .'],
            [$other, '۴ ـ شرح الخطبة از ملا عبدالله بن محمد ، به عربی .']];
        $lines = ['۵۹۵ نسخ محمد بن محمد نصیر در سدۀ ۱۳ ، ۱۹۹ برگ .'];
        foreach ($headings as $n => [$person, $heading]) {
            $title = 'رسالة ' . ($n + 1);
            $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1, 'author_id' => $person->id]);
            $copy = Manuscript::create(['work_id' => $work->id, 'shelfmark' => (string) (595 + $n), 'volume_number' => 1, 'page_start' => 1]);
            SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'volume_number' => 5, 'page_start' => 9, 'text_page' => 9, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => 'catalogue',
                'status' => SourceEntry::STATUS_VERIFIED, 'entry_text' => $heading . "\nآغاز : بسمله", 'copy_text' => $lines[0]]);
            $lines[] = $heading . "\nآغاز : بسمله";
        }
        $page = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => 9, 'text' => implode("\n", $lines)]);

        $html = $this->get('/fa/sources/malek-test/5/page/9')->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'href="' . route('people.show', $ahsai) . '"'));
        $this->assertStringNotContainsString(route('people.show', $other) . '"', $html);
        // the heading keeps its work's link on both sides of the name
        $work = preg_quote('href="' . route('works.show', Work::where('primary_title', 'رسالة 1')->first()) . '"', '/');
        $this->assertMatchesRegularExpression('/' . $work . '[^>]*>[^<]*اسرار التجوید/u', $html);
        $this->assertMatchesRegularExpression('/' . $work . '[^>]*>\\s*، در شش فصل/u', $html);

        $this->artisan('sources:index-author-lines', ['source' => ['malek-test']])->assertSuccessful();
        $this->assertSame([[$page, $ahsai->id, 'احمدبن زین‌الدین احسائی'], [$page, $ahsai->id, 'همو']],
            DB::table('source_page_links')->where('kind', 'author-line')->orderBy('offset')->get()->map(fn ($r) => [$r->source_page_id, $r->target_id, $r->span])->all());
    }
}
