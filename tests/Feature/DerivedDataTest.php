<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\TextExcerpt;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The corpus apply commands keep derived data in step, and fahares:refresh-derived reports what has drifted (item 87). */
class DerivedDataTest extends TestCase
{
    private array $works = [];

    private array $manuscripts = [];

    private string $file;

    private ?string $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $this->file = tempnam(sys_get_temp_dir(), 'derived');
    }

    protected function tearDown(): void
    {
        $works = array_merge($this->works, Work::where('slug', 'like', '%-v99-9101')->pluck('id')->all());
        $copies = array_merge($this->manuscripts, Manuscript::whereIn('work_id', $works)->pluck('id')->all());
        AuditLog::whereIn('auditable_type', [Work::class, Manuscript::class])->whereIn('auditable_id', array_merge($works, $copies))->delete();
        DB::table('source_entries')->whereIn('citable_type', [Work::class, Manuscript::class])->whereIn('citable_id', array_merge($works, $copies))->delete();
        TextExcerpt::where('owner_type', Manuscript::class)->whereIn('owner_id', $copies)->delete();
        TextExcerpt::where('owner_type', Work::class)->whereIn('owner_id', $works)->delete();
        DB::table('work_people')->whereIn('work_id', $works)->delete();
        DB::table('manuscript_people')->where('role', 'scribe')->whereIn('manuscript_id', $copies)->delete();
        DB::table('manuscripts')->whereIn('id', $copies)->delete();
        DB::table('works')->whereIn('id', $works)->delete();
        @unlink($this->file);
        if ($this->dir) {
            File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    private function work(array $columns = []): int
    {
        $id = $this->works[] = \Tests\Support\InsertRecords::work($columns + [
            'primary_title' => 'اثر آزمایشی مشتق', 'clean_title' => 'اثر آزمایشی مشتق',
            'slug' => 'test-derived-' . uniqid(), 'volume_number' => 99, 'page_start' => 1,
        ]);

        return $id;
    }

    private function copy(int $work, array $columns = []): int
    {
        $id = $this->manuscripts[] = \Tests\Support\InsertRecords::copy($columns + [
            'work_id' => $work, 'sequence_number' => 1, 'volume_number' => 99, 'page_start' => 1, 'page_end' => 1,
            'city' => 'تهران', 'library' => 'دانشگاه', 'shelfmark' => 'آز-' . uniqid(), 'raw_text' => 'تهران؛ دانشگاه',
        ]);
        // the derived data reads the text from the copy's entry (step 14.399)
        \App\Sources\SourceEntrySync::syncIds(Manuscript::class, [$id]);

        return $id;
    }

    public function test_a_copy_date_naming_the_authors_time_is_ranged_from_the_authors_death()
    {
        $author = DB::table('people')->insertGetId(['name' => 'مؤلف آزمایشی بازۀ نسبی', 'normalized_name' => 'مولف ازمایشی بازه ی نسبی', 'slug' => 'test-relative-' . uniqid(), 'death_year_hijri' => 1050]);
        try {
            $work = $this->work(['author_id' => $author]);
            // Saved as a model: the hook ranges it
            $copy = Manuscript::find($this->copy($work));
            $copy->update(['copy_date_raw' => 'نزدیک عصر مؤلف']);
            $this->assertSame([1050, 1125, null, 'نزدیک عصر مؤلف'], [$copy->copy_date_from, $copy->copy_date_to, $copy->copy_date_certainty, $copy->copy_date_hedge_raw]);
            // Written with DB::table: refresh-derived finds it and ranges it
            $other = $this->copy($work, ['copy_date_raw' => 'در حیات مؤلف']);
            $this->artisan('fahares:refresh-derived', ['--apply' => true, '--show' => 500])->assertSuccessful();
            $this->assertSame([1000, 1050], [(int) DB::table('manuscripts')->where('id', $other)->value('copy_date_from'), (int) DB::table('manuscripts')->where('id', $other)->value('copy_date_to')]);
        } finally {
            DB::table('works')->whereIn('id', $this->works)->update(['author_id' => null]);
            DB::table('people')->where('id', $author)->delete();
        }
    }

    public function test_a_three_digit_copy_year_far_before_its_work_is_read_again_from_the_works_date()
    {
        $work = $this->work(['composition_date_raw' => '1106ق', 'composition_date_from' => 1106, 'composition_date_to' => 1106]);
        // Saved as a model: the hook reads it again, and the sortable year is no longer the catalogue's
        $copy = Manuscript::find($this->copy($work));
        $copy->update(['copy_date_raw' => 'سال 125؟']);
        $this->assertSame([1125, 1250, 'doubtful', 'بازخوانی 125', null], [$copy->copy_date_from, $copy->copy_date_to, $copy->copy_date_certainty, $copy->copy_date_hedge_raw, $copy->copy_date_hijri_year]);
        // Written with DB::table: refresh-derived finds it; a copy older than the work by less stays as written
        $other = $this->copy($work, ['copy_date_raw' => 'محرم 110', 'copy_date_from' => 110, 'copy_date_to' => 110]);
        $near = $this->copy($work, ['copy_date_raw' => '1090ق', 'copy_date_from' => 1090, 'copy_date_to' => 1090]);
        $this->artisan('fahares:refresh-derived', ['--apply' => true, '--show' => 500])->assertSuccessful();
        $this->assertSame([1110, 1110], [(int) DB::table('manuscripts')->where('id', $other)->value('copy_date_from'), (int) DB::table('manuscripts')->where('id', $other)->value('copy_date_to')]);
        $this->assertSame(1090, (int) DB::table('manuscripts')->where('id', $near)->value('copy_date_from'));
        $this->get(route('manuscripts.show', Manuscript::find($copy->id)))->assertOk()->assertSee('با فرض افتادن یک رقم');
    }

    public function test_a_copy_year_before_200_is_read_again_without_a_works_date_or_left_without_a_range()
    {
        // no date on the work: a year before 200 is read again from 200 (step 14.432)
        $work = $this->work();
        $copy = Manuscript::find($this->copy($work));
        $copy->update(['copy_date_raw' => '101ق']);
        $this->assertSame([1001, 1101, 'بازخوانی 101', null], [$copy->copy_date_from, $copy->copy_date_to, $copy->copy_date_hedge_raw, $copy->copy_date_hijri_year]);
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee('برای تاریخ کتابت بسیار کهن است');
        // years before 200 that no reading fits: no range, and refresh-derived finds one written with DB::table
        $late = $this->work(['composition_date_raw' => '1231ق', 'composition_date_from' => 1231, 'composition_date_to' => 1231]);
        $unread = $this->copy($late, ['copy_date_raw' => 'سه‌شنبه 19 ربیع الاول 142', 'copy_date_from' => 142, 'copy_date_to' => 142, 'copy_date_hijri_year' => 142]);
        $pair = $this->copy($work, ['copy_date_raw' => '91-119', 'copy_date_from' => 119, 'copy_date_to' => 119, 'copy_date_hijri_year' => 119]);
        $this->artisan('fahares:refresh-derived', ['--apply' => true, '--show' => 500])->assertSuccessful();
        foreach ([$unread, $pair] as $id) {
            $row = DB::table('manuscripts')->where('id', $id)->first();
            $this->assertSame([null, null, null, \App\Support\CopyDateRange::UNREAD], [$row->copy_date_from, $row->copy_date_to, $row->copy_date_hijri_year, $row->copy_date_hedge_raw]);
        }
        $this->get(route('manuscripts.show', Manuscript::find($unread)))->assertOk()->assertSee('سال کتابت نامعلوم گرفته شد');
    }

    public function test_the_copies_dated_by_a_christian_century_are_ranged_on_their_own()
    {
        $work = $this->work();
        $dates = fn (int $id) => array_values((array) DB::table('manuscripts')->where('id', $id)->first(['copy_date_raw', 'copy_date_from', 'copy_date_to', 'copy_date_kind']));
        // Written with DB::table, as an import does; the third has a drift of its own
        $one = $this->copy($work, ['copy_date_raw' => 'سدۀ 17م']);
        $list = $this->copy($work, ['copy_date_raw' => 'سدۀ 18 و 19 و 20م']);
        $hijri = $this->copy($work, ['copy_date_raw' => 'قرن 13 محرم']);

        $this->artisan('fahares:fill-copy-date-ranges', ['--christian-centuries' => true])->assertSuccessful();
        $this->assertSame(['سدۀ 17م', null, null, null], $dates($one));

        $this->artisan('fahares:fill-copy-date-ranges', ['--christian-centuries' => true, '--apply' => true, '--index' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertSame(['سدۀ 17م', 1009, 1112, 'between'], $dates($one));
        $this->assertSame(['سدۀ 18 و 19 و 20م', 1112, 1421, 'between'], $dates($list));
        $this->assertSame(['قرن 13 محرم', null, null, null], $dates($hijri));

        // The date filter of the search takes a copy whose whole range lies in the years; no one Hijri century holds it
        $this->assertSame(['copy_from' => 1009, 'copy_to' => 1112, 'copy_century' => null], Manuscript::find($one)->copyBounds());
        $within = fn (int $from, int $to) => Manuscript::whereCopiedWithin(DB::table('manuscripts')->whereIn('id', [$one, $list]), $from, $to)->pluck('id')->all();
        $this->assertSame([$one], $within(1000, 1150));
        $this->assertSame([], $within(1001, 1100));

        // Saved as a model: the hook gives the same
        $copy = Manuscript::find($hijri);
        $copy->update(['copy_date_raw' => 'سدۀ 12م']);
        $this->assertSame([494, 597, null], [$copy->copy_date_from, $copy->copy_date_to, $copy->copy_date_hijri_year]);

        $this->artisan('fahares:fill-copy-date-ranges', ['--works' => true, '--index' => true])->assertExitCode(2);
        $this->artisan('fahares:fill-copy-date-ranges', ['--index' => true])->assertExitCode(2);
    }

    public function test_a_copy_year_with_swapped_digits_is_read_as_another_treatise_of_its_volume_has_it()
    {
        $work = $this->work(['composition_date_raw' => '911ق', 'composition_date_from' => 911, 'composition_date_to' => 911]);
        $other = $this->work();
        // two treatises of one volume: shelfmarks N/1 and N/2 are one collection key
        $volume = (string) random_int(900000, 999999);
        $this->copy($other, ['copy_date_raw' => 'جمعه 17 شوال967ق', 'copy_date_from' => 967, 'copy_date_to' => 967, 'shelfmark' => "{$volume}/1", 'collection_key' => $volume]);
        $copy = $this->copy($work, ['copy_date_raw' => '17 شوال 697ق', 'copy_date_from' => 697, 'copy_date_to' => 697, 'shelfmark' => "{$volume}/2", 'collection_key' => $volume]);
        $alone = $this->copy($work, ['copy_date_raw' => '17 شوال 697ق', 'copy_date_from' => 697, 'copy_date_to' => 697]);
        $this->artisan('fahares:refresh-derived', ['--apply' => true, '--show' => 500])->assertSuccessful();
        $row = DB::table('manuscripts')->where('id', $copy)->first();
        $this->assertSame([967, 967, 'جابه‌جایی 697', $volume], [(int) $row->copy_date_from, (int) $row->copy_date_to, $row->copy_date_hedge_raw, $row->collection_key]);
        $this->assertSame(697, (int) DB::table('manuscripts')->where('id', $alone)->value('copy_date_from'));
        $this->get(route('manuscripts.show', Manuscript::find($copy)))->assertOk()->assertSee('با فرض جابه‌جا شدن رقم‌ها');
    }

    public function test_rebuild_copies_brings_the_date_range_extent_and_excerpt_pointer_in_step()
    {
        $work = $this->work();
        $second = TextExcerpt::create(['owner_type' => Work::class, 'owner_id' => $work, 'kind' => 'incipit', 'n' => 2, 'text' => 'آغاز دوم', 'position' => 2]);
        $id = $this->copy($work, ['raw_text' => 'متن همسایه', 'copy_date_raw' => '900ق', 'copy_date_from' => 900, 'copy_date_to' => 900,
            'folios' => 5, 'extent_raw' => '5گ', 'incipit_text' => 'آغاز همسایه']);
        $raw = "تهران؛ دانشگاه؛ شماره نسخه: 1\nنسخ، 1100ق؛ 12گ (1پ-12پ)، 15 سطر";
        file_put_contents($this->file, json_encode(['records' => [[
            'table' => 'manuscripts', 'id' => $id, 'shelfmark' => DB::table('manuscripts')->where('id', $id)->value('shelfmark'), 'category' => 'rebuild', 'v2' => 'v99-1#1',
            'changes' => [
                'raw_text' => ['from' => 'متن همسایه', 'to' => $raw],
                'copy_date_raw' => ['from' => '900ق', 'to' => '1100ق'],
                'incipit_text' => ['from' => 'آغاز همسایه', 'to' => 'برابر 2'],
            ],
        ]]], JSON_UNESCAPED_UNICODE));

        $this->artisan('fahares:rebuild-copies', ['--file' => $this->file, '--apply' => true])->assertSuccessful();

        $row = DB::table('manuscripts')->where('id', $id)->first();
        $this->assertSame([1100, 1100], [(int) $row->copy_date_from, (int) $row->copy_date_to]);
        $this->assertSame([12, '12گ (1پ-12پ)', '1پ', '12پ'], [(int) $row->folios, $row->extent_raw, $row->range_from, $row->range_to]);
        $pointer = TextExcerpt::where('owner_type', Manuscript::class)->where('owner_id', $id)->sole();
        $this->assertSame([$second->id, 'برابر 2'], [$pointer->same_as_excerpt_id, $pointer->same_as_raw]);
        // The leaf count changed, and is logged as fill-extents logs it
        $this->assertTrue(AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $id)->where('new_values->corpus_fix', 'derived data')->exists());
    }

    public function test_add_corpus_works_gives_new_works_their_dedicatees_and_new_copies_their_extent()
    {
        $columns = ['primary_title' => 'اثر آزمایشی تازه', 'clean_title' => 'اثر آزمایشی تازه', 'alternative_titles' => null,
            'transliteration' => 'asar-e taze', 'author_name' => null, 'composition_date_raw' => '1250ق',
            'composition_place' => null, 'work_form' => null, 'subject_summary' => null, 'language_summary' => null,
            'incipit_text' => null, 'explicit_text' => null, 'description' => null, 'bibliography' => null,
            'print_info' => null, 'dedication' => 'به نام میرزا آزمایشی نامدار', 'related_work' => null, 'commentaries_and_glosses' => null,
            'raw_text' => '● اثر آزمایشی تازه', 'volume_number' => 99, 'page_start' => 1, 'page_end' => 1];
        $make = ['sequence_number' => 1, 'page_start' => 1, 'page_end' => 1, 'city' => 'تهران', 'library' => 'ملی آزمایشی',
            'shelfmark' => '91/1', 'raw_text' => "تهران؛ ملی آزمایشی؛ شماره نسخه: 91/1\nنسخ، بی‌تا؛ 40ص (3-42) [ف: 1-2]",
            'scribe_name' => null, 'has_other_scribes' => 0, 'is_bika' => 1, 'is_bita' => 1, 'is_autograph' => 0,
            'copy_date_raw' => null, 'copy_date_hijri_year' => null, 'copy_place' => null, 'commissioned_by' => null,
            'folios' => null, 'lines' => null, 'dimensions' => null, 'paper' => null, 'binding' => null,
            'incipit_text' => null, 'explicit_text' => null, 'is_corrected' => 0, 'has_marginal_notes' => 0,
            'is_ruled' => 0, 'has_catchwords' => 0, 'is_facsimile' => 0, 'is_collated' => 0, 'is_illuminated' => 0,
            'is_illustrated' => 0, 'has_author_marginalia' => 0, 'metadata' => ['catalog_citation' => '[ف: 1-2]']];
        file_put_contents($this->file, json_encode(['works' => [[
            'v2' => 'v99-1', 'slug_suffix' => '-v99-9101', 'columns' => $columns, 'author' => null, 'roles' => [],
            'subjects' => [], 'languages' => [], 'copies' => [['make' => $make]],
        ]], 'fills' => [], 'work_updates' => []], JSON_UNESCAPED_UNICODE));

        $this->artisan('fahares:add-corpus-works', ['--file' => $this->file, '--apply' => true])->assertSuccessful();

        $work = Work::where('slug', 'like', '%-v99-9101')->sole();
        $this->assertSame([1250, 1250], [$work->composition_date_from, $work->composition_date_to]);
        $row = DB::table('work_people')->where('work_id', $work->id)->sole();
        $this->assertSame(['dedicatee', 'میرزا آزمایشی نامدار'], [$row->role, $row->name ?? DB::table('people')->where('id', $row->person_id)->value('name')]);
        $copy = DB::table('manuscripts')->where('work_id', $work->id)->sole();
        $this->assertSame([null, 40, '3', '42'], [$copy->folios, (int) $copy->pages, $copy->range_from, $copy->range_to]);
    }

    public function test_sync_work_details_gives_a_changed_dedication_its_people()
    {
        $work = $this->work(['slug' => 'test-derived-v99-1', 'dedication' => null]);
        $this->dir = sys_get_temp_dir() . '/derived-' . uniqid();
        File::makeDirectory($this->dir);
        file_put_contents("{$this->dir}/fankha_vol_99.json", json_encode(['works' => [
            ['raw_text' => '● اثر آزمایشی مشتق', 'dedication' => 'به درخواست حاجی آزمایشی فرمایشگر', 'page_start' => 1],
        ]], JSON_UNESCAPED_UNICODE));
        // Only this work of the volume: other tests' works of volume 99 are gone by now
        $this->assertSame([$work], \App\Support\EntryColumns::query('works', ['id'])->where('fe.volume_number', 99)->pluck('works.id')->all());

        $this->artisan('fahares:sync-work-details', ['--source' => $this->dir, '--volume' => 99, '--skip-manuscripts' => true])->assertSuccessful();

        $row = DB::table('work_people')->where('work_id', $work)->sole();
        $this->assertSame(['commissioner', 'حاجی آزمایشی فرمایشگر'], [$row->role, $row->name]);
    }

    public function test_refresh_derived_reports_drift_and_with_apply_mends_it_but_keeps_rows_the_source_no_longer_gives()
    {
        $work = $this->work(['dedication' => 'به نام امیر آزمایشی تازه', 'composition_date_raw' => '1200ق']);
        $stale = $this->copy($work, ['copy_date_raw' => '1100ق', 'copy_date_from' => 900, 'copy_date_to' => 900, 'raw_text' => "تهران؛ دانشگاه\nنسخ؛ 30گ"]);
        $cleared = $this->copy($work, ['copy_date_raw' => null, 'copy_date_from' => 900, 'copy_date_to' => 900]);
        // A pointer whose copy's incipit no longer is one
        $excerpt = TextExcerpt::create(['owner_type' => Work::class, 'owner_id' => $work, 'kind' => 'incipit', 'n' => 2, 'text' => 'آغاز دوم', 'position' => 2]);
        TextExcerpt::create(['owner_type' => Manuscript::class, 'owner_id' => $cleared, 'kind' => 'incipit', 'same_as_excerpt_id' => $excerpt->id, 'same_as_raw' => 'برابر 2']);
        $orphan = DB::table('work_people')->insertGetId(['work_id' => $work, 'role' => 'dedicatee', 'name' => 'امیر پیشین آزمایشی', 'position' => 0]);

        $this->artisan('fahares:refresh-derived', ['--show' => 500])
            ->expectsOutputToContain("#{$stale} «1100ق»: 900–900 → 1100–1100")
            ->expectsOutputToContain("#{$cleared} «»: 900–900 → –")
            ->expectsOutputToContain("#{$stale} «» —گ/—ص → «30گ» 30گ/—ص")
            ->expectsOutputToContain("#{$work} «1200ق»: – → 1200–1200")
            ->expectsOutputToContain("#{$work} dedicatee: امیر آزمایشی تازه")
            ->expectsOutputToContain("work_people #{$orphan} (work #{$work}) dedicatee: امیر پیشین آزمایشی")
            ->expectsOutputToContain("#{$cleared} incipit: «برابر 2» → #{$excerpt->id} ≠ none")
            ->expectsOutputToContain('Dry run: nothing written.')
            ->assertSuccessful();
        $this->assertSame(900, (int) DB::table('manuscripts')->where('id', $stale)->value('copy_date_from'));

        // Small decision files: the real ones (9.6 MB) keep the test process above the exports' memory limit
        file_put_contents($this->file, json_encode(['works' => []]));
        $this->artisan('fahares:refresh-derived', ['--apply' => true, '--show' => 500, '--excerpts' => $this->file, '--deaths' => $this->file])
            ->expectsOutputToContain("work_people #{$orphan} (work #{$work}) dedicatee: امیر پیشین آزمایشی")
            ->assertSuccessful();

        $this->assertSame(1100, (int) DB::table('manuscripts')->where('id', $stale)->value('copy_date_from'));
        $this->assertSame(30, (int) DB::table('manuscripts')->where('id', $stale)->value('folios'));
        $this->assertNull(DB::table('manuscripts')->where('id', $cleared)->value('copy_date_from'));
        $this->assertSame(1200, (int) DB::table('works')->where('id', $work)->value('composition_date_from'));
        $this->assertFalse(TextExcerpt::where('owner_type', Manuscript::class)->where('owner_id', $cleared)->exists());
        $this->assertSame(['امیر آزمایشی تازه', 'امیر پیشین آزمایشی'], DB::table('work_people')->where('work_id', $work)->orderBy('name')->pluck('name')->all());
    }

    public function test_a_copys_bound_volume_follows_its_shelfmark_and_its_treatises_are_listed_by_leaf()
    {
        $this->assertSame('8740', Manuscript::collectionKeyOf('8740/7-58/190'));
        $this->assertSame('1068-طباطبائی', Manuscript::collectionKeyOf('1068/2-طباطبائی'));
        $this->assertNull(Manuscript::collectionKeyOf('4825'));
        // A mark stuck to the part names a collection; a section, a second shelfmark or a margin note does not
        $this->assertSame('622-ط', Manuscript::collectionKeyOf('622/1ط'));
        $this->assertSame('1359-عکسی', Manuscript::collectionKeyOf('1359/9عکسی'));
        $this->assertSame('149-معزی', Manuscript::collectionKeyOf('149/1 معزی'));
        $this->assertSame('444-کر', Manuscript::collectionKeyOf('444/1؛ کر'));
        $this->assertSame('3753-ف', Manuscript::collectionKeyOf('3753/2 ـ ف'));
        $this->assertSame('1051-طباطبائی', Manuscript::collectionKeyOf('1051/2-ط'));
        $this->assertSame(['262', '262', '3008', '1440'], [Manuscript::collectionKeyOf('262/1بخش3'), Manuscript::collectionKeyOf('262/2 بخش 2'),
            Manuscript::collectionKeyOf('3008/18 حاشیه'), Manuscript::collectionKeyOf('1440/1 و 1440/2')]);
        $this->assertSame('1', Manuscript::collectionKey('622/1ط')['part']);
        // A three-part shelfmark with a short first number is bound by its first two numbers; a long first number keeps its volume
        $this->assertSame(['1/2591', '1/534', '4/120', '2267'], [Manuscript::collectionKeyOf('1/2591/104'), Manuscript::collectionKeyOf('1/534/9'),
            Manuscript::collectionKeyOf('4/120/1-5957'), Manuscript::collectionKeyOf('2267/6/10')]);
        $this->assertSame('104', Manuscript::collectionKey('1/2591/104')['part']);
        // ...in Ehya as in Marashi: «عکسی» names the photocopy series, whose other treatises have the key from their citation (item 174)
        $this->assertSame('1004-عکسی', Manuscript::collectionKeyOf('1004/7 عکسی', "قم؛ مرکز احیاء؛ شماره نسخه: 1004/7 عکسی\nنسخه اصل: همان نسخه بالا"));
        $this->assertSame('1390-عکسی', Manuscript::collectionKeyOf('1390/1عکسی', '1. قم؛ مرعشی؛ شماره نسخه: 1390/1عکسی'));
        // A Majlis copy described only from the Senate library's catalogue has the Senate's numbering
        $this->assertSame('791-سنا', Manuscript::collectionKeyOf('791/1', "تهران؛ مجلس؛ شماره نسخه: 791/1\n38ص (1-38) [سنا: ف: 2-61]"));
        $this->assertSame('149-سنا', Manuscript::collectionKeyOf('149/30', 'تهران؛ مجلس؛ شماره نسخه: 149/30 [سنا - ف: 1-75]'));
        $this->assertSame('791', Manuscript::collectionKeyOf('791/1', 'تهران؛ مجلس؛ شماره نسخه: 791/1 [ف: 3-6]'));

        // Saved as a model: the hook keys it, and a corrected shelfmark moves it
        $work = $this->work();
        $model = Manuscript::find($this->copy($work));
        $model->update(['shelfmark' => '9101/2']);
        $this->assertSame('9101', $model->collection_key);
        $model->update(['shelfmark' => '9102/2']);
        $this->assertSame('9102', $model->fresh()->collection_key);

        // Written with DB::table: the fillers key them; part 2 has no range and keeps its place, 3 and 4 swap by leaf
        $lib = 'کتابخانۀ آزمایشی مجموعه ' . uniqid();
        $part = fn (string $shelfmark, ?array $range = null, array $columns = []) => $this->copy($this->work(['primary_title' => "رسالۀ {$shelfmark}"]), $columns + [
            'library' => $lib, 'shelfmark' => $shelfmark, 'shelfmark_key' => $shelfmark, 'folios' => $range ? $range[3] - $range[2] + 1 : null,
            'range_from' => $range[0] ?? null, 'range_to' => $range[1] ?? null, 'range_from_number' => $range[2] ?? null, 'range_to_number' => $range[3] ?? null]);
        $one = $part('9101/1', ['1پ', '33ر', 1, 33]);
        $two = $part('9101/2');
        $three = $part('9101/3', ['55ر', '60پ', 55, 60]);
        $four = $part('9101/4', ['34پ', '43ر', 34, 43]);
        $other = $part('9101/5-طباطبائی', ['1', '9', 1, 9]);
        $senate = $part('9101/6', ['70', '80', 70, 80], ['raw_text' => 'تهران؛ مجلس؛ شماره نسخه: 9101/6 [سنا: ف: 2-61]']);
        \Tests\Support\InsertRecords::updateCopy($three, ['raw_text' => "تهران؛ مجلس؛ شماره نسخه: 9101/3\nنستعلیق، بی‌کا؛ در هامش؛ 6گ (55ر-60پ)"]);
        \App\Sources\SourceEntrySync::syncIds(Manuscript::class, [$three]);

        // Not keyed yet (the time between a deploy and the filler): the volume is found by the shelfmark's number
        $this->assertSame([$one, $two, $four, $three], Manuscript::find($four)->collectionSiblings()->pluck('id')->all());
        $this->artisan('fahares:fill-collection-keys')->expectsOutputToContain("#{$four} «9101/4»: — → 9101")->expectsOutputToContain('Dry run: nothing written.')->assertSuccessful();
        $this->assertNull(DB::table('manuscripts')->where('id', $four)->value('collection_key'));
        $this->artisan('fahares:fill-collection-keys', ['--apply' => true])->assertSuccessful();
        $this->assertSame('9101-طباطبائی', DB::table('manuscripts')->where('id', $other)->value('collection_key'));
        $this->assertSame('9101-سنا', DB::table('manuscripts')->where('id', $senate)->value('collection_key'));

        $this->assertSame([$one, $two, $four, $three], Manuscript::find($four)->collectionSiblings()->pluck('id')->all());
        $this->get(route('manuscripts.show', Manuscript::find($four)))->assertOk()
            ->assertSee('برگ‌های ۳۴پ تا ۴۳ر، همراه با این رساله‌ها (به ترتیب برگ)', false)
            ->assertSeeInOrder(['رسالۀ 9101/1', 'رسالۀ 9101/2', 'رسالۀ 9101/4', 'رسالۀ 9101/3'])
            ->assertSee('(در حاشیه)')
            ->assertDontSee('رسالۀ 9101/5-طباطبائی')
            ->assertDontSee('رسالۀ 9101/6');
        $this->assertTrue(Manuscript::find($three)->inMargin());
        $this->assertFalse(Manuscript::find($one)->inMargin());
        $this->assertFalse((new Manuscript(['raw_text' => 'خط: نستعلیق؛ ابیاتی در هامش نوشته شده؛ 3گ']))->inMargin());

        // A shelfmark a corpus command rewrote: refresh-derived reports it and moves the key; one a reviewer set is kept
        DB::table('manuscripts')->where('id', $two)->update(['shelfmark' => '9103/2']);
        DB::table('manuscripts')->where('id', $three)->update(['collection_key' => '9101-دستی']);
        AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $three, 'action' => 'verify', 'old_values' => [], 'new_values' => ['collection_key' => '9101-دستی', 'direct_edit' => true]]);
        file_put_contents($this->file, json_encode(['works' => []]));
        $this->artisan('fahares:refresh-derived', ['--show' => 500])->expectsOutputToContain("#{$two} «9103/2»: 9101 → 9103")->assertSuccessful();
        $this->artisan('fahares:refresh-derived', ['--apply' => true, '--show' => 500, '--excerpts' => $this->file, '--deaths' => $this->file])->assertSuccessful();
        $this->assertSame(['9103', '9101-دستی'], [DB::table('manuscripts')->where('id', $two)->value('collection_key'), DB::table('manuscripts')->where('id', $three)->value('collection_key')]);
    }

    public function test_treatises_with_plain_shelfmarks_are_linked_where_their_leaves_show_one_volume()
    {
        $this->assertSame(['ض 21509', 'ض 21509', '163 طباطبائی', '163 طباطبائی', '4824', '791-سنا'], [Manuscript::plainVolumeKeyOf('ض 21509'), Manuscript::plainVolumeKeyOf('ض21509'),
            Manuscript::plainVolumeKeyOf('163-طباطبائی'), Manuscript::plainVolumeKeyOf('163 طباطبائی'), Manuscript::plainVolumeKeyOf('۴۸۲۴'),
            Manuscript::plainVolumeKeyOf('791', 'تهران؛ مجلس؛ شماره نسخه: 791 [سنا: ف: 2-61]')]);
        $this->assertSame([null, null, null], [Manuscript::plainVolumeKeyOf('4824/3'), Manuscript::plainVolumeKeyOf('بدون شماره'), Manuscript::plainVolumeKeyOf('39و40د')]);

        $lib = 'کتابخانۀ آزمایشی شمارۀ ساده ' . uniqid();
        $copy = fn (string $shelfmark, ?array $range = null, string $size = '13×20', ?int $work = null) => $this->copy($work ?? $this->work(['primary_title' => "رسالۀ {$shelfmark} " . uniqid()]), [
            'library' => $lib, 'shelfmark' => $shelfmark, 'shelfmark_key' => $shelfmark, 'raw_text' => "تهران؛ آزمایشی؛ شماره نسخه: {$shelfmark}\nخط: نستعلیق، اندازه: {$size}سم",
            'range_from' => isset($range) ? "{$range[0]}پ" : null, 'range_to' => isset($range) ? "{$range[1]}ر" : null,
            'range_from_number' => $range[0] ?? null, 'range_to_number' => $range[1] ?? null]);
        $key = fn (int $id) => DB::table('manuscripts')->where('id', $id)->value('collection_key');

        // One number shared: ranges that go on make one volume, with its copy that has no range; spacing does not split it
        $a1 = $copy('7101', [11, 20]);
        $a2 = $copy('7101', [1, 10]);
        $a3 = $copy('7101');
        $a4 = $copy('ض7101', [30, 40]);
        $a5 = $copy('ض 7101', [41, 50]);
        // ...but not leaves that show two volumes (pages of another size, two spans that both begin the volume and cross),
        // one copy described twice, or nothing that shows a volume
        $b1 = $copy('7102', [1, 50]);
        $b2 = $copy('7102', [10, 20], '17×25');
        $b3 = $copy('7106', [1, 30]);
        $b4 = $copy('7106', [2, 40]);
        $twice = $this->work();
        $c1 = $copy('7103', [5, 9], work: $twice);
        $c2 = $copy('7103', work: $twice);
        // Overlapping leaves of one size are one volume: a text inside another's span (step 14.90)
        $e1 = $copy('7107', [1, 50]);
        $e2 = $copy('7107', [10, 20]);
        // One work twice: two copies merge-catalogue-twins keeps apart, or the volume's own entry beside its part
        $apart = $this->work();
        $f1 = $copy('7108', [5, 9], work: $apart);
        $f2 = $copy('7108', work: $apart);
        DB::table('manuscripts')->where('id', $f1)->update(['folios' => 5]);
        DB::table('manuscripts')->where('id', $f2)->update(['folios' => 40]);
        $whole = $this->work();
        $copy('7109/1', [3, 9], work: $whole);
        $f3 = $copy('7109', work: $whole);
        // ...but a copy of another century beside a part of its work is another book under that number
        $other = $this->work();
        $part = $copy('7110/1', [3, 9], work: $other);
        $g1 = $copy('7110', work: $other);
        DB::table('manuscripts')->where('id', $part)->update(['copy_date_from' => 1229, 'copy_date_to' => 1229]);
        DB::table('manuscripts')->where('id', $g1)->update(['copy_date_from' => 1001, 'copy_date_to' => 1100]);
        $d1 = $copy('7104');
        $d2 = $copy('7104');
        // A run of numbers of one size whose leaves go on; a copy of that size with no range inside it joins, one of another size does not
        $r1 = $copy('7201', [19, 22], '10×21');
        $r2 = $copy('7202', null, '10×21');
        $r3 = $copy('7204', [94, 115], '10×21');
        $r4 = $copy('7203', null, '17×22');
        $r5 = $copy('7207', [173, 244], '10×21');
        // Two volumes' numbers interleaved: unsure, so not linked
        $u1 = $copy('7301', [1, 34], '12×18');
        $u2 = $copy('7302', [35, 46], '12×18');
        $u3 = $copy('7303', [33, 60], '12×18');
        // ...while the next volume, starting again at its first leaf, leaves the run before it alone
        $v1 = $copy('7401', [1, 10], '14×21');
        $v2 = $copy('7402', [11, 20], '14×21');
        $v3 = $copy('7404', [1, 30], '14×21');
        // Two «n/m» parts are one volume already: their own overlap (a margin text) or one work in two parts does not
        // keep the plain copy out (step 14.85), nor does its own overlap with a part on pages of one size (step 14.90)
        $copy('7501/1', [1, 30]);
        $copy('7501/2', [10, 20]);
        $k1 = $copy('7501', [31, 40]);
        $parts = $this->work();
        $copy('7502/1', work: $parts);
        $copy('7502/2', work: $parts);
        $k2 = $copy('7502', [5, 9]);
        $copy('7503/1', [1, 30]);
        $k3 = $copy('7503', [20, 40]);

        $this->artisan('fahares:link-plain-volumes')->expectsOutputToContain('Dry run: nothing written.')->assertSuccessful();
        $this->assertNull($key($a1));
        $this->artisan('fahares:link-plain-volumes', ['--apply' => true])->assertSuccessful();
        $this->assertSame(['7101', '7101', '7101', 'ض 7101', 'ض 7101'], array_map($key, [$a1, $a2, $a3, $a4, $a5]));
        $this->assertSame([null, null, null, null, null, null, null, null], array_map($key, [$b1, $b2, $b3, $b4, $c1, $c2, $d1, $d2]));
        $this->assertSame(['7107', '7107', '7108', '7108', '7109', null], array_map($key, [$e1, $e2, $f1, $f2, $f3, $g1]));
        $this->assertSame(['7201–7207', '7201–7207', '7201–7207', null, '7201–7207'], array_map($key, [$r1, $r2, $r3, $r4, $r5]));
        $this->assertSame([null, null, null], array_map($key, [$u1, $u2, $u3]));
        $this->assertSame(['7401–7402', '7401–7402', null], array_map($key, [$v1, $v2, $v3]));
        $this->assertSame(['7501', '7502', '7503'], array_map($key, [$k1, $k2, $k3]));
        // A second run finds nothing to change (a numeric key is compared as the string it is stored as)
        $ours = [$a1, $a2, $a3, $a4, $a5, $r1, $r2, $r3, $r5, $v1, $v2];
        DB::enableQueryLog();
        $this->artisan('fahares:link-plain-volumes', ['--apply' => true])->assertSuccessful();
        $rewritten = collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'update `manuscripts`') && array_intersect($q['bindings'], $ours));
        DB::disableQueryLog();
        $this->assertCount(0, $rewritten);

        // Listed in leaf order (the copy with no range last) and in number order, with a word on how they were found
        $this->assertSame([$a2, $a1, $a3], Manuscript::find($a1)->collectionSiblings()->pluck('id')->all());
        $this->assertSame([$r1, $r2, $r3, $r5], Manuscript::find($r5)->collectionSiblings()->pluck('id')->all());
        $this->get(route('manuscripts.show', Manuscript::find($r5)))->assertOk()
            ->assertSee('مجموعۀ شمارۀ <span dir="ltr">۷۲۰۱–۷۲۰۷</span>', false)
            ->assertSee('کتابخانه به هر رسالۀ این مجلد شماره‌ای جداگانه داده است');
        $this->get(route('manuscripts.show', Manuscript::find($a1)))->assertOk()->assertSee('فهرست شمارۀ بخش رساله‌ها را نیاورده است');

        // The fillers and the save hook keep a linked key while it fits the shelfmark, and drop it when it no longer does
        $this->artisan('fahares:fill-collection-keys', ['--apply' => true])->assertSuccessful();
        $this->assertSame(['7101', '7201–7207'], [$key($a1), $key($r3)]);
        Manuscript::find($r3)->update(['raw_text' => "تهران؛ آزمایشی؛ شماره نسخه: 7204\nخط: نسخ، اندازه: 10×21سم"]);
        $this->assertSame('7201–7207', $key($r3));
        Manuscript::find($a3)->update(['shelfmark' => '7105']);
        $this->assertNull($key($a3));
        Manuscript::find($r2)->update(['shelfmark' => '7208']);
        $this->assertNull($key($r2));

        // A run whose volume no longer passes loses its keys on the next run
        \Tests\Support\InsertRecords::updateCopy($r3, ['raw_text' => "تهران؛ آزمایشی؛ شماره نسخه: 7204\nخط: نسخ، اندازه: 17×22سم"]);
        \App\Sources\SourceEntrySync::syncIds(Manuscript::class, [$r3]);
        $this->artisan('fahares:link-plain-volumes', ['--apply' => true])->assertSuccessful();
        $this->assertSame([null, null, null], [$key($r1), $key($r3), $key($r5)]);
    }
}
