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
        $html = $this->get('/sources/masjid-test/3/page/9')->assertOk()->getContent();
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
}
