<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Source;
use App\Models\SourceVolume;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Backlog item 113: al-Dhari'a's library and subject tags linked to a library or a subject (step 13.145) listed on its
 * page, a page at a time, as a person's mentions are listed on his.
 */
class RecordMentionsPagesTest extends TestCase
{
    /** $count pages of al-Dhari'a, each naming the record once; the last link rejected by an editor */
    private function mentions(string $type, int $id, int $count): void
    {
        $source = Source::create(['code' => 'dharia', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20, 'title' => 'الذریعة', 'short_name' => 'الذریعة']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3, 'facsimile_code' => 'dharia-3']);
        for ($page = 1; $page <= $count + 1; $page++) {
            $pageId = DB::table('source_pages')->insertGetId(['source_volume_id' => $volume->id, 'page' => $page,
                'text' => "( كتاب {$page} ) منه نسخة في \u{E020}OB\u{E021}الخزانة\u{E022} بخط المؤلف."]);
            DB::table('source_page_links')->insert(['source_page_id' => $pageId, 'ordinal' => 0, 'kind' => 'OB', 'text' => 'الخزانة',
                'target_type' => $type, 'target_id' => $id, 'method' => 'form', 'rejected_at' => $page > $count ? now() : null]);
        }
    }

    public function test_a_librarys_page_lists_its_mentions_in_al_dharia_a_page_at_a_time()
    {
        $library = Library::create(['city' => 'مشهد', 'name' => 'رضوی', 'slug' => 'l-' . uniqid()]);
        $this->mentions(Library::class, $library->id, 25);

        $html = $this->followingRedirects()->get(route('libraries.show', $library))->assertOk()
            ->assertSee('یادکرد در الذریعة')->assertSee('id="mentions"', false)->getContent();
        $this->assertStringContainsString('۲۵', $html);
        $this->assertSame(20, substr_count($html, '/sources/dharia/3/page/'));
        $this->assertStringContainsString('/sources/dharia/3/page/20#m0', $html);
        $this->assertStringNotContainsString('/sources/dharia/3/page/21#m0', $html);
        $this->assertStringContainsString('mentions=2#mentions', $html);

        // the second page: the five left, not the rejected one
        $html = $this->followingRedirects()->get(route('libraries.show', $library) . '?mentions=2')->assertOk()->getContent();
        $this->assertSame(5, substr_count($html, '/sources/dharia/3/page/'));
        $this->assertStringContainsString('/sources/dharia/3/page/25#m0', $html);
        $this->assertStringNotContainsString('/sources/dharia/3/page/26#m0', $html);
        // a page past the last shows the last
        $html = $this->followingRedirects()->get(route('libraries.show', $library) . '?mentions=9')->assertOk()->getContent();
        $this->assertStringContainsString('/sources/dharia/3/page/25#m0', $html);
    }

    public function test_a_subjects_page_lists_its_mentions_and_a_record_without_any_has_no_section()
    {
        $subject = Subject::create(['name' => 'فقه', 'slug' => 's-' . uniqid()]);
        $this->mentions(Subject::class, $subject->id, 3);
        $this->followingRedirects()->get(route('subjects.show', $subject))->assertOk()
            ->assertSee('یادکرد در الذریعة')->assertSee('/sources/dharia/3/page/3#m0', false);

        $other = Subject::create(['name' => 'کلام', 'slug' => 's-' . uniqid()]);
        $this->followingRedirects()->get(route('subjects.show', $other))->assertOk()->assertDontSee('یادکرد در الذریعة');
    }
}
