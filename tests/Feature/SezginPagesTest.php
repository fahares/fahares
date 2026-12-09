<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Sezgin's Tarikh al-turath al-'arabi (step 14.527): Fankha's German GAS pages open the Arabic edition's page images. */
class SezginPagesTest extends TestCase
{
    public function test_the_registry_gives_the_volumes_in_hand_their_images()
    {
        Artisan::call('sources:backfill', ['--only' => ['registry']]);

        $source = Source::where('code', 'sezgin')->sole();
        $this->assertTrue($source->hasPageImages());
        $volumes = $source->volumes()->get()->keyBy('volume_number');
        $this->assertSame(['sezgin', 1, 601], [$volumes[4]->facsimile_code, $volumes[4]->page_first, $volumes[4]->page_last]);
        $this->assertSame(['sezgin', 1, 844], [$volumes[3]->facsimile_code, $volumes[3]->page_first, $volumes[3]->page_last], 'vol. 3 (medicine), step 14.549');
        $this->assertNull($volumes[7]->facsimile_code);
    }

    public function test_a_work_cited_by_its_german_page_opens_the_arabic_page_it_is_on()
    {
        Artisan::call('sources:backfill', ['--only' => ['registry']]);
        $source = Source::where('code', 'sezgin')->sole();
        $volume = fn (int $n) => $source->volumes()->where('volume_number', $n)->sole();
        $work = Work::create(['primary_title' => 'کتاب المیزان', 'clean_title' => 'کتاب المیزان', 'slug' => 'sezgin-' . uniqid()]);
        $entry = fn (int $n, int $page) => SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id,
            'source_id' => $source->id, 'source_volume_id' => $volume($n)->id, 'volume_number' => $n, 'page_start' => $page,
            'citation_text' => "سزگین {$page}/{$n}", 'origin' => SourceEntry::ORIGIN_MANUAL]);

        $mizan = $entry(4, 246)->viewer();
        $this->assertSame(['sezgin', 4, 344], [$mizan['catalog'], $mizan['volume'], $mizan['page']]);
        $this->assertStringEndsWith('/catalogs/sezgin/v04/p0344.webp', $entry(4, 246)->thumbUrl());
        // German I 540 is in the third of vol. 1's parts, each paged from 1
        $tabari = $entry(1, 540)->viewer();
        $this->assertSame(['sezgin-p3', 1, 291], [$tabari['catalog'], $tabari['volume'], $tabari['page']]);
        // a work on neither page (Zaydi fiqh cited as vol. 2, poetry) opens nothing
        $this->assertNull($entry(2, 289)->viewer());
    }

    public function test_the_work_page_shows_a_page_of_a_later_part_and_no_address_field_for_it()
    {
        Artisan::call('sources:backfill', ['--only' => ['registry']]);
        $source = Source::where('code', 'sezgin')->sole();
        $work = Work::create(['primary_title' => 'الامامة', 'clean_title' => 'الامامة', 'slug' => 'sezgin-' . uniqid()]);
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $source->id,
            'source_volume_id' => $source->volumes()->where('volume_number', 1)->sole()->id, 'volume_number' => 1, 'page_start' => 540,
            'citation_text' => 'سزگین 540/1', 'role' => SourceEntry::ROLE_CITATION, 'origin' => SourceEntry::ORIGIN_BIBLIOGRAPHY]);

        // sezgin-p3 is no source's folder of its own: the suggestion form's address field for the page was looked up by it
        // the card is headed by the cited page, with the Arabic page beside it
        $this->get(route('works.show', $work))->assertOk()->assertSee('catalogs/sezgin-p3/v01/p0291.webp', false)
            ->assertSee('ج ۱، ص ۵۴۰ (جزء ۳، ص ۲۹۱ چاپ عربی)')->assertDontSee('bibliography_page_sezgin', false);
    }

    public function test_the_viewers_citation_of_a_page_of_a_later_part_names_the_part()
    {
        Artisan::call('sources:backfill', ['--only' => ['registry']]);

        // sezgin-p3 is part 3 of the volume whose code is sezgin; part 1 of a volume in parts is named too
        $this->get(route('cite.show', ['catalog' => 'sezgin-p3', 'volume' => 1, 'page' => 291]))->assertOk()
            ->assertSee('ج ۱، جزء ۳، ص ۲۹۱');
        $this->get(route('cite.show', ['catalog' => 'sezgin', 'volume' => 1, 'page' => 454]))->assertOk()
            ->assertSee('ج ۱، جزء ۱، ص ۴۵۴');
        $this->get(route('cite.show', ['catalog' => 'sezgin', 'volume' => 4, 'page' => 344]))->assertOk()
            ->assertSee('ج ۴، ص ۳۴۴')->assertDontSee('جزء');
        $this->get(route('cite.show', ['catalog' => 'nowhere-p3', 'volume' => 1, 'page' => 1]))->assertNotFound();
    }
}
