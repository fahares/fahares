<?php

namespace Tests\Feature;

use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Sources\CitationForms;
use App\Sources\LinkCoverage;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Stage 0 of docs/plans/page-text-linking-all-sources.md (step 14.508): sources:link-coverage. */
class LinkCoverageTest extends TestCase
{
    public function test_it_counts_the_citations_read_and_the_names_no_form_reads()
    {
        $source = Source::create(['code' => 'masjid-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => 'فهرست مسجد اعظم']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 3, 'facsimile_code' => 'masjid-test']);
        $marashi = Source::create(['code' => 'catalogue-marashi', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مرعشی', 'volumes_count' => 38]);
        SourceCitationForm::create(['cited_source_id' => $marashi->id, 'citing_source_id' => $source->id, 'context' => 'page_text',
            'names' => ['مرعشی'], 'options' => ['volumes' => 38, 'pairs_after_name' => true, 'volume_first' => true]]);
        CitationForms::forget();
        // Marashi 4-342 holds an entry, so the copy of the citing work can be linked; 5-37 holds none
        $work = Work::create(['primary_title' => 'صیغ العقود', 'clean_title' => 'صیغ العقود', 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $copy = Manuscript::create(['work_id' => $work->id, 'shelfmark' => '17', 'volume_number' => 1, 'page_start' => 1]);
        SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $marashi->id, 'volume_number' => 4,
            'page_start' => 342, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION, 'status' => SourceEntry::STATUS_UNVERIFIED]);
        DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => 8, 'text' => implode("\n", [
            '2 - صیغ العقود «246 - 248» (فقه - عربی)',
            '[مرعشی 4-342، مرعشی 5-37، ملی تهران 1-161، ـ ملی تهران 9-183].',
            'به جلد 2 ص 410 رجوع شود.',
        ])]);

        $result = app(LinkCoverage::class)->measure($source, 0);

        $s = $result['summary'];
        $this->assertSame([1, 2, 2, 1], [$s['pages'], $s['cites'], $s['plain'], $s['plain_with_entries']]);
        $this->assertSame(['total' => 2, 'read' => 2], array_intersect_key($result['names']['مرعشی'], ['total' => 0, 'read' => 0]));
        // the name after a dash written as a tatweel is the same name
        $this->assertSame(['total' => 2, 'read' => 0], array_intersect_key($result['names']['ملی تهران'], ['total' => 0, 'read' => 0]));
        $this->assertSame(1, $result['names']['جلد']['total']);
        $this->assertSame(3, $s['unread_pairs']);

        $this->artisan('sources:link-coverage', ['source' => ['masjid-test'], '--sample' => 1])->assertSuccessful()
            ->expectsOutputToContain('masjid-test: 1 pages; 2 citations read');
        $this->assertStringContainsString("ملی تهران\t2\t0\t2", file_get_contents(storage_path('app/coverage/masjid-test.tsv')));
        $this->artisan('sources:link-coverage', ['source' => ['no-such']])->assertFailed();
    }

    public function test_the_fit_of_a_citation_form_is_the_order_whose_page_holds_a_copy_of_the_citing_work()
    {
        // step 14.509: Golpaygani writes Marashi page/volume, «مرعشی۱۰۲/۱»
        $citing = Source::create(['code' => 'golpaygani-test', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 50, 'title' => 'فهرست گلپایگانی']);
        $marashi = Source::create(['code' => 'catalogue-marashi', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'title' => 'فهرست مرعشی', 'volumes_count' => 38]);
        $copy = function (Work $work, Source $source, array $at, ?string $text = null) {
            $m = Manuscript::create(['work_id' => $work->id, 'shelfmark' => (string) random_int(1, 99999), 'volume_number' => 1, 'page_start' => 1]);

            return SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $m->id, 'source_id' => $source->id, 'volume_number' => $at[0],
                'page_start' => $at[1], 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_MATCH, 'status' => SourceEntry::STATUS_VERIFIED,
                'entry_text' => $text]);
        };
        $work = fn (string $t) => Work::create(['primary_title' => $t, 'clean_title' => $t, 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        [$a, $b, $c] = [$work('الف'), $work('ب'), $work('ج')];
        // two cite page/volume and land on a copy of their work; one fits no order
        $copy($a, $citing, [1, 5], "الف (فقه- عربی)\nنسخه‌ها: مرعشی۱۰۲/۱؛ فهرست مرعشی ۳۰/۴");
        $copy($a, $marashi, [1, 102]);
        $copy($a, $marashi, [4, 30]);
        $copy($b, $citing, [1, 6], "ب\nمرعشی ۷/۲");
        $copy($c, $citing, [1, 7], "ج\nمرعشی ۹/۹");
        $copy($c, $marashi, [9, 9]);
        $copy($b, $marashi, [5, 5]);

        $r = app(\App\Sources\FormFit::class)->measure($citing, $marashi, ['مرعشی', 'فهرست مرعشی']);
        $this->assertSame([4, 0, 2, 1, 1], [$r['citations'], $r['volume_first'], $r['page_first'], $r['both'], $r['neither']]);
        $this->artisan('sources:fit-citation-form', ['citing' => 'golpaygani-test', 'cited' => 'catalogue-marashi', '--name' => ['مرعشی']])
            // «مرعشی» alone reads «فهرست مرعشی ۳۰/۴» too
            ->assertSuccessful()->expectsOutputToContain('4 citations; volume first 0, page first 2');
    }
}
