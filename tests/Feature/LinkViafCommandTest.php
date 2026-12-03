<?php

namespace Tests\Feature;

use App\Console\Commands\LinkViafCommand as Link;
use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Services\PersonMerger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * fahares:link-viaf (step 14.522, backlog item 184): the authors of the Fihrist copies get the VIAF id Fihrist gives,
 * when the author is one person and certain; the rest go to review. The person's page links to VIAF.
 */
class LinkViafCommandTest extends TestCase
{
    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::create(['name' => 'King\'s College', 'city' => 'کمبریج', 'slug' => 'test-viaf-' . uniqid()]);
    }

    /** A person whose transliteration is «testī» unless given: the heading of the test copies names it. */
    private function person(string $name, array $attributes = []): Person
    {
        return Person::create($attributes + ['name' => $name, 'normalized_name' => TextNormalizer::normalize($name), 'slug' => 'test-viaf-' . uniqid(),
            'transliteration' => 'testī, mohammad ebn-e ‘alī']);
    }

    private function work(?Person $author, string $title = 'اثر آزمایشی'): Work
    {
        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'test-viaf-' . uniqid(), 'volume_number' => 1,
            'page_start' => 1, 'author_id' => $author?->id, 'author_name' => $author?->name]);
    }

    /** A copy imported from Fihrist, with the author's VIAF address and Fihrist's key of the person as given. */
    private function copy(Work $work, ?string $viaf, ?string $key = null, string $heading = 'Testī, Muḥammad ibn ʿAlī, d. 1500'): Manuscript
    {
        return Manuscript::create(['work_id' => $work->id, 'library_id' => $this->library->id, 'shelfmark' => 'Pote ' . uniqid(),
            'metadata' => ['fihrist' => array_filter(['record' => 'manuscript_' . uniqid(), 'author' => $heading,
                'author_viaf' => $viaf ? "http://viaf.org/viaf/{$viaf}/" : null, 'author_key' => $key])]]);
    }

    public function test_viaf_ids_are_read_from_the_address_and_the_key(): void
    {
        $this->assertSame(['57523601'], Link::viafIds('http://viaf.org/viaf/57523601/', null));
        $this->assertSame(['57523601'], Link::viafIds('http://viaf.org/viaf/57523601/', 'person_57523601'));
        $this->assertSame(['81958605', '85091963'], Link::viafIds('http://viaf.org/viaf/81958605/', 'person_85091963'));
        $this->assertSame(['155145541808496601063'], Link::viafIds(null, 'person_155145541808496601063'));
        $this->assertSame([], Link::viafIds(null, 'person_f5738'));
        $this->assertSame([], Link::viafIds('https://example.org/x', null));
    }

    public function test_fihrists_heading_is_compared_with_the_persons_transliteration(): void
    {
        // Fihrist writes the marks apart (a and a combining macron)
        $this->assertTrue(Link::namesAgree(\Normalizer::normalize('Zamakhsharī, Maḥmūd ibn ʿUmar, 1075-1144', \Normalizer::FORM_D), ['zamaxšarī, mahmūd ebn-e ‘omar']));
        $this->assertTrue(Link::namesAgree('Ghazzālī, 1058-1111', ['qazzālī, mohammad ebn-e mohammad']));
        $this->assertTrue(Link::namesAgree('Ṭūsī, Naṣīr al-dīn Muḥammad ibn Muḥammad, 1201-1274', ['nasīr-od-dīn-e tūsī, mohammad ebn-e mohammad']));
        $this->assertTrue(Link::namesAgree('Dāmād, Muḥammad Bāqir ibn Muḥammad, -1631?', ['mīrdāmād, mohammad bāqer ebn-e mohammad']));
        $this->assertTrue(Link::namesAgree('Dārā Shikūh, Prince, son of Shahjahan, Emperor of India, 1615-1659', ['dārāšokūh-e bāberī, šāhzāde-ye hend']));
        $this->assertTrue(Link::namesAgree('Ījī, ʿAḍud al-dīn ʿAbd al-Raḥmān ibn Aḥmad, d. 1355 ?', ['‘aẓod-od-dīn-e ījī, ‘abd-or-raḥmān e-bn-e aḥmad']));
        $this->assertTrue(Link::namesAgree('Saʿdī Shīrāzī (d. 1291)', ['sa‘dī, mosleh ebn-e ‘abd-ol-lāh']));
        // ...or another name's transliteration
        $this->assertTrue(Link::namesAgree('Bīdil, ʿAbd al-Qādir', ['dehlavī, ‘abd-ol-qāder', 'bīdel']));
        // the author of the text a commentary explains, not the commentator
        $this->assertFalse(Link::namesAgree('Jighmīnī, Maḥmūd ibn Muḥammad, d. -1221?', ['qāzī-zāde rūmī, mūsā ebn-e maḥmūd']));
        $this->assertFalse(Link::namesAgree('Maḥbūbī, ʿUbayd Allāh ibn Masʿūd, d. 1346 or 7', ['taftāzānī, mas‘ūd ebn-e ‘omar']));
        $this->assertFalse(Link::namesAgree('Ibn Sīnā, 980-1037', ['ebn-e nafīs, ‘alī ebn-e ab-el-hazm']));
        $this->assertNull(Link::namesAgree('Ṭūsī, Naṣīr al-dīn', ['']));
    }

    public function test_a_certain_author_gets_the_id_and_a_dry_run_writes_nothing(): void
    {
        $gurdizi = $this->person('گردیزی، یوسف بن محمد');
        $this->copy($this->work($gurdizi), '57523601');
        $this->copy($this->work($gurdizi, 'اثر دوم'), null, 'person_57523601');
        // a copy of Fihrist with no VIAF id, and a work of no author
        $this->copy($this->work($this->person('بی‌شناسه')), null, 'person_f5738');
        $this->copy($this->work(null), '149871335');

        $this->artisan('fahares:link-viaf --dry-run --decisions= --wikidata=')->expectsOutputToContain('Dry run: nothing written')->assertSuccessful();
        $this->assertNull($gurdizi->fresh()->authority_ids);

        $this->artisan('fahares:link-viaf --decisions= --wikidata=')->expectsOutputToContain('1 people given a VIAF id')->assertSuccessful();
        $this->assertSame(['viaf' => '57523601'], $gurdizi->fresh()->authority_ids);
        $log = AuditLog::where('auditable_type', Person::class)->where('auditable_id', $gurdizi->id)->where('action', 'update')->sole();
        $this->assertSame(['authority_ids' => null], $log->old_values);
        $this->assertSame(Link::STEP, $log->new_values['corpus_fix']);

        // again: nothing changes
        $this->artisan('fahares:link-viaf --decisions= --wikidata=')->expectsOutputToContain('0 people given a VIAF id')->assertSuccessful();
        $this->assertSame(1, AuditLog::where('auditable_type', Person::class)->where('auditable_id', $gurdizi->id)->count());
    }

    public function test_uncertain_authors_and_conflicts_are_left_for_review(): void
    {
        // a doubtful author, and a work of two authors
        $doubtful = $this->person('مؤلف مشکوک');
        $work = $this->work($doubtful);
        DB::table('work_people')->where('work_id', $work->id)->update(['certainty' => 'doubtful']);
        $this->copy($work, '111');
        $first = $this->person('مؤلف نخست');
        $shared = $this->work($first);
        $shared->update(['has_other_authors' => true]);
        $this->copy($shared, '222');
        // two ids for one person
        $twice = $this->person('دو شناسه');
        $this->copy($this->work($twice), '333');
        $this->copy($this->work($twice, 'اثر دیگر'), '334');
        // one id for two people
        $a = $this->person('همنام الف');
        $b = $this->person('همنام ب');
        $this->copy($this->work($a), '444');
        $this->copy($this->work($b), '444');
        // a copy whose address and key differ: the address wins (the key is an LC number); a key alone that Wikidata
        // does not know (no file here) is not taken as a VIAF id
        $mixed = $this->person('نشانی و کلید');
        $this->copy($this->work($mixed), '81958605', 'person_85091963');
        $keyOnly = $this->person('تنها کلید');
        $this->copy($this->work($keyOnly), null, 'person_19150940100226602830');
        // an id another person has already, and a person who has another id
        $this->person('دارندۀ شناسه', ['authority_ids' => ['viaf' => '555']]);
        $late = $this->person('تازه');
        $this->copy($this->work($late), '555');
        $other = $this->person('شناسۀ دیگر', ['authority_ids' => ['viaf' => '999', 'wikidata' => 'Q1']]);
        $this->copy($this->work($other), '666');
        // Fihrist names the author of the text explained; and a person with no transliteration
        $commentator = $this->person('قاضی زاده رومی، موسی بن محمود', ['transliteration' => 'qāzī-zāde rūmī, mūsā ebn-e maḥmūd']);
        $this->copy($this->work($commentator), '777', null, 'Jighmīnī, Maḥmūd ibn Muḥammad, d. -1221?');
        $bare = $this->person('بی‌آوانگاری', ['transliteration' => null]);
        $this->copy($this->work($bare), '888');

        $review = sys_get_temp_dir() . '/viaf_review_' . uniqid() . '.tsv';
        $this->artisan("fahares:link-viaf --decisions= --wikidata= --review={$review}")->expectsOutputToContain('1 people given a VIAF id')->assertSuccessful();

        $this->assertSame(['viaf' => '81958605'], $mixed->fresh()->authority_ids);
        foreach ([$doubtful, $first, $twice, $a, $b, $keyOnly, $late, $commentator, $bare] as $person) {
            $this->assertNull($person->fresh()->authority_ids, $person->name);
        }
        $this->assertSame(['viaf' => '999', 'wikidata' => 'Q1'], $other->fresh()->authority_ids);

        $rows = array_map(fn ($l) => explode("\t", $l), array_slice(array_filter(explode("\n", file_get_contents($review))), 1));
        @unlink($review);
        $reasons = collect($rows)->mapToGroups(fn ($r) => [$r[0] => (int) $r[1]])->map->sort()->map->values()->all();
        $this->assertSame([$twice->id], $reasons[Link::TWO_FOR_PERSON]->all());
        $this->assertSame([$a->id, $b->id], $reasons[Link::SHARED]->all());
        $this->assertSame([$keyOnly->id], $reasons[Link::KEY_UNCONFIRMED]->all());
        $this->assertSame([$late->id], $reasons[Link::TAKEN]->all());
        $this->assertSame([$other->id], $reasons[Link::HAS_OTHER]->all());
        $this->assertSame([$commentator->id], $reasons[Link::NAME_DIFFERS]->all());
        $this->assertSame([$bare->id], $reasons[Link::NO_NAME]->all());
        $this->assertCount(8, $rows);
    }

    public function test_a_reviewers_decisions_settle_the_name_check(): void
    {
        $shufurwa = $this->person('شفروه، عبدالمؤمن بن هبة الله', ['transliteration' => 'šaqarve, ‘abd-ol-mo’men ebn-e hebat-ol-lāh']);
        $this->copy($this->work($shufurwa), '81975768', null, 'Iṣfahānī, ʿAbd al-Muʼmin ibn Hibat Allāh, d. 1203 or 4');
        $commentator = $this->person('قاضی زاده رومی، موسی بن محمود', ['transliteration' => 'qāzī-zāde rūmī, mūsā ebn-e maḥmūd']);
        $this->copy($this->work($commentator), '777', null, 'Jighmīnī, Maḥmūd ibn Muḥammad, d. -1221?');
        $other = $this->person('دیگری', ['transliteration' => 'dīgarī']);
        $this->copy($this->work($other), '888', null, 'Ibn Sīnā, 980-1037');

        $file = sys_get_temp_dir() . '/viaf_decisions_' . uniqid() . '.json';
        file_put_contents($file, json_encode(['decisions' => [
            ['person_id' => $shufurwa->id, 'name' => $shufurwa->name, 'viaf' => '81975768', 'decision' => Link::ACCEPT, 'why' => 'same person'],
            ['person_id' => $commentator->id, 'name' => $commentator->name, 'viaf' => '777', 'decision' => Link::REJECT, 'why' => 'commentary'],
            // a decision made on another database: the name is not the person's
            ['person_id' => $other->id, 'name' => 'نام دیگر', 'viaf' => '888', 'decision' => Link::ACCEPT, 'why' => '-'],
        ]], JSON_UNESCAPED_UNICODE));
        $review = sys_get_temp_dir() . '/viaf_review_' . uniqid() . '.tsv';

        $this->artisan("fahares:link-viaf --wikidata= --decisions={$file} --review={$review}")
            ->expectsOutputToContain('ignored: the person is «دیگری»')
            ->expectsOutputToContain('1 people given a VIAF id')->assertSuccessful();

        $this->assertSame(['viaf' => '81975768'], $shufurwa->fresh()->authority_ids);
        $this->assertNull($commentator->fresh()->authority_ids);
        $this->assertNull($other->fresh()->authority_ids);
        $rows = array_slice(array_filter(explode("\n", file_get_contents($review))), 1);
        @unlink($file);
        @unlink($review);
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith(Link::NAME_DIFFERS . "\t" . $other->id, $rows[0]);
    }

    public function test_the_wikidata_file_confirms_keys_and_brings_wikidata_and_lc_ids(): void
    {
        $zubayr = $this->person('ابن زبیر، احمد بن ابراهیم');
        $this->copy($this->work($zubayr), '81958605', 'person_85091963');
        $known = $this->person('کلید شناخته');
        $this->copy($this->work($known), null, 'person_118045836');
        $other = $this->person('ویکی‌داده دیگر', ['authority_ids' => ['wikidata' => 'Q1']]);
        $this->copy($this->work($other), '222');
        // a person who has the VIAF id already gets the others on a later run
        $earlier = $this->person('پیشین', ['authority_ids' => ['viaf' => '333']]);
        $this->copy($this->work($earlier), '333');

        $file = sys_get_temp_dir() . '/viaf_wikidata_' . uniqid() . '.json';
        file_put_contents($file, json_encode(['ids' => [
            '81958605' => ['wikidata' => 'Q3147471', 'lc' => 'n85091963', 'lc_label' => 'Ibn al-Zubayr, Aḥmad ibn Ibrāhīm, 1230-1308'],
            '118045836' => ['wikidata' => 'Q5'],
            // the person has another Wikidata item: the LC id and its heading still come
            '222' => ['wikidata' => 'Q2', 'lc' => 'n2', 'lc_label' => 'Two'],
            '333' => ['wikidata' => 'Q3', 'lc' => 'n3'],
        ]]));
        $review = sys_get_temp_dir() . '/viaf_review_' . uniqid() . '.tsv';
        $this->artisan("fahares:link-viaf --decisions= --wikidata={$file} --review={$review}")
            ->expectsOutputToContain('3 people given a VIAF id; 4 people changed')->assertSuccessful();

        $this->assertSame(['viaf' => '81958605', 'wikidata' => 'Q3147471', 'lc' => 'n85091963', 'lc_label' => 'Ibn al-Zubayr, Aḥmad ibn Ibrāhīm, 1230-1308'], $zubayr->fresh()->authority_ids);
        $this->assertSame(['viaf' => '118045836', 'wikidata' => 'Q5'], $known->fresh()->authority_ids);
        $this->assertSame(['wikidata' => 'Q1', 'viaf' => '222', 'lc' => 'n2', 'lc_label' => 'Two'], $other->fresh()->authority_ids);
        $this->assertSame(['viaf' => '333', 'wikidata' => 'Q3', 'lc' => 'n3'], $earlier->fresh()->authority_ids);
        $rows = array_slice(array_filter(explode("\n", file_get_contents($review))), 1);
        @unlink($file);
        @unlink($review);
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith(Link::OTHER_ID . "\t" . $other->id, $rows[0]);

        // the page links to all three
        $this->get(route('people.show', $zubayr))->assertOk()
            ->assertSee('href="https://www.wikidata.org/wiki/Q3147471"', false)
            ->assertSee('href="https://id.loc.gov/authorities/names/n85091963.html"', false)
            ->assertSee('title="Ibn al-Zubayr, Aḥmad ibn Ibrāhīm, 1230-1308"', false);
    }

    public function test_the_fetch_command_writes_the_wikidata_file(): void
    {
        $this->copy($this->work(null), '81958605', 'person_85091963');
        $this->copy($this->work(null), '7716905');
        $this->copy($this->work(null), '444');
        Http::fake([\App\Console\Commands\FetchWikidataIdsCommand::ENDPOINT => Http::response(['results' => ['bindings' => [
            ['viaf' => ['value' => '81958605'], 'item' => ['value' => 'http://www.wikidata.org/entity/Q3147471'], 'lc' => ['value' => 'n85091963']],
            ['viaf' => ['value' => '7716905'], 'item' => ['value' => 'http://www.wikidata.org/entity/Q2669359'], 'lc' => ['value' => 'nr93027510']],
            ['viaf' => ['value' => '7716905'], 'item' => ['value' => 'http://www.wikidata.org/entity/Q2669359'], 'lc' => ['value' => 'n78082879']],
            ['viaf' => ['value' => '444'], 'item' => ['value' => 'http://www.wikidata.org/entity/Q1'], 'lc' => null],
            ['viaf' => ['value' => '444'], 'item' => ['value' => 'http://www.wikidata.org/entity/Q2']],
        ]]]),
            // the LC heading is the label with no language tag
            \App\Console\Commands\FetchWikidataIdsCommand::LC . 'n85091963.json' => Http::response([
                ['@id' => '_:b1', 'http://www.loc.gov/mads/rdf/v1#authoritativeLabel' => [['@value' => 'Not this one']]],
                ['@id' => 'http://id.loc.gov/authorities/names/n85091963', 'http://www.loc.gov/mads/rdf/v1#authoritativeLabel' => [
                    ['@language' => 'und-arab', '@value' => 'ابن الزبير'], ['@value' => 'Ibn al-Zubayr, Aḥmad ibn Ibrāhīm, 1230-1308']]],
            ]),
        ]);
        $file = sys_get_temp_dir() . '/viaf_wikidata_' . uniqid() . '.json';

        $this->artisan("fahares:fetch-wikidata-ids --out={$file}")->expectsOutputToContain('3 known to Wikidata (1 with an LC id), 2 ambiguous')->assertSuccessful();

        $data = json_decode(file_get_contents($file), true);
        @unlink($file);
        $this->assertSame(['wikidata' => 'Q3147471', 'lc' => 'n85091963', 'lc_label' => 'Ibn al-Zubayr, Aḥmad ibn Ibrāhīm, 1230-1308'], $data['ids']['81958605']);
        // two LC ids: the item stays, the LC id goes; two items: neither
        $this->assertSame(['wikidata' => 'Q2669359'], $data['ids']['7716905']);
        $this->assertSame([], $data['ids']['444']);
        $this->assertArrayNotHasKey('85091963', $data['ids']);
        Http::assertSent(fn ($request) => isset($request['query']) && str_contains($request['query'], '"85091963"') && str_contains($request['query'], '"81958605"'));
    }

    public function test_a_key_is_confirmed_by_another_copys_address_or_a_reviewers_accept(): void
    {
        // the same id in another copy's VIAF address
        $fayz = $this->person('فیض کاشانی');
        $this->copy($this->work($fayz), '90060282');
        $this->copy($this->work($fayz, 'اثر دوم'), null, 'person_90060282');
        // a key a reviewer saw on viaf.org
        $kashfi = $this->person('کشفی، جعفر بن ابی اسحاق');
        $this->copy($this->work($kashfi), null, 'person_314816930');
        $other = $this->person('ناشناخته');
        $this->copy($this->work($other), null, 'person_22020399');
        $moved = $this->person('ابونصر همدانی');
        $this->copy($this->work($moved), null, 'person_12169967');

        $file = sys_get_temp_dir() . '/viaf_decisions_' . uniqid() . '.json';
        file_put_contents($file, json_encode(['decisions' => [
            ['person_id' => $kashfi->id, 'name' => $kashfi->name, 'viaf' => '314816930', 'decision' => Link::ACCEPT, 'why' => 'seen on viaf.org'],
            // viaf.org redirects the key's id to a newer cluster: that one is written
            ['person_id' => $moved->id, 'name' => $moved->name, 'viaf' => '12169967', 'decision' => Link::ACCEPT, 'why' => 'redirect', 'use' => '1248146997279018891528'],
        ]], JSON_UNESCAPED_UNICODE));
        $review = sys_get_temp_dir() . '/viaf_review_' . uniqid() . '.tsv';
        $this->artisan("fahares:link-viaf --wikidata= --decisions={$file} --review={$review}")
            ->expectsOutputToContain('3 people given a VIAF id')->assertSuccessful();

        $this->assertSame(['viaf' => '1248146997279018891528'], $moved->fresh()->authority_ids);
        $this->assertSame(['viaf' => '90060282'], $fayz->fresh()->authority_ids);
        $this->assertSame(['viaf' => '314816930'], $kashfi->fresh()->authority_ids);
        $this->assertNull($other->fresh()->authority_ids);
        $rows = array_slice(array_filter(explode("\n", file_get_contents($review))), 1);
        @unlink($file);
        @unlink($review);
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith(Link::KEY_UNCONFIRMED . "\t" . $other->id, $rows[0]);
    }

    public function test_the_person_page_links_to_viaf(): void
    {
        $person = $this->person('گردیزی، یوسف', ['authority_ids' => ['viaf' => '57523601']]);
        $this->assertSame('https://viaf.org/viaf/57523601/', $person->authorityLinks()[0]['url']);

        $this->get(route('people.show', $person))->assertOk()
            ->assertSee('href="https://viaf.org/viaf/57523601/"', false)
            ->assertSee('شناسۀ VIAF');

        $none = $this->person('بی‌شناسه');
        $this->get(route('people.show', $none))->assertOk()->assertDontSee('viaf.org');
    }

    public function test_a_merge_keeps_the_ids_of_both(): void
    {
        $kept = $this->person('ماندنی', ['authority_ids' => ['wikidata' => 'Q5']]);
        $removed = $this->person('رفتنی', ['authority_ids' => ['viaf' => '57523601', 'wikidata' => 'Q6']]);

        $log = app(PersonMerger::class)->merge($removed, $kept);

        $this->assertSame(['wikidata' => 'Q5', 'viaf' => '57523601'], $kept->fresh()->authority_ids);
        $this->assertSame(['viaf' => '57523601'], $log->new_values['added_authority_ids']);

        // the LC heading goes with its own LC id only
        $lc = $this->person('ال‌سی', ['authority_ids' => ['lc' => 'n1']]);
        $other = $this->person('ال‌سی دیگر', ['authority_ids' => ['lc' => 'n2', 'lc_label' => 'Two']]);
        app(PersonMerger::class)->merge($other, $lc);
        $this->assertSame(['lc' => 'n1'], $lc->fresh()->authority_ids);
    }
}
