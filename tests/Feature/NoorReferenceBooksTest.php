<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Support\BibliographyLinks;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Mushar's catalogues of printed books and Sarkis's Mu'jam al-Matbu'at (step 14.18), and the books of lives A'yan
 * al-Shi'a and Rawdat al-Jannat (step 14.20): sources the site has as text only, from Noor (item 86). The fixtures are
 * Sarkis's columns 615-616, the Arabic Mushar's column 30, Rawdat's volume 4 pp. 399-406, Kalam's volume 1 pp. 125-127 and
 * Fuqaha's volume 14 pp. 861-862 as
 * scripts/sources/noor_reference_books.py writes them.
 */
class NoorReferenceBooksTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/noor-reference/';

    public function test_citations_find_their_source_volume_and_column()
    {
        $cite = fn (string $s) => array_map(fn ($c) => [$c['source'], $c['volume'], $c['page']], BibliographyLinks::citations($s));

        $this->assertSame([['mushar-fa', 2, 2558]], $cite('فهرست فارسی مشار 2558/2'));
        $this->assertSame([['mushar-fa', 1, 299]], $cite('مشار، فارسی 299/1 نشانی 3چ'));
        $this->assertSame([['mushar-fa', 2, 2558], ['mushar-ar', 1, 989]], $cite('مشار فارسی 2558/2، مشار عربی 989'));
        // a Persian column without its volume, or with a volume that does not hold it, is of an earlier printing
        $this->assertSame([], $cite('مشار 591'));
        $this->assertSame([], $cite('مشار فارسی 724/2'));
        $this->assertSame([['mushar-ar', 1, 259]], $cite('مشار، عربی، 259 «جوامع الکلم» در 2 مجلد'));
        $this->assertSame([['mushar-ar', 1, 624]], $cite('مشار عربی 624-625'));
        $this->assertSame([['mushar-authors', 5, 726]], $cite('مشار، مؤلفین 5/726')); // his other book (step 14.47)

        $this->assertSame([['sarkis', 1, 615]], $cite('معجم المطبوعات العربية 615/1'));
        $this->assertSame([['sarkis', 1, 1001]], $cite('سرکیس، معجم 1001/1'));
        $this->assertSame([['sarkis', 2, 1611]], $cite('معجم المطبوعات 1611'));
        $this->assertSame([['sarkis', 2, 1536]], $cite('معجم المطبوعات 1536-1537'));
        $this->assertSame([['sarkis', 2, 1897]], $cite('معجم المطبوعات سرکیس ج2ص1897'));
        $this->assertSame([], $cite('معجم المطبوعات العربية في ايران 472'));
        $this->assertSame([], $cite('معجم المطبوعات النجفیة ص 126'));

        // the column books' dashes keep their meaning
        $this->assertSame([['kashf', 1, 93], ['hadiyya', 2, 6]], $cite('کشف الظنون 1-93، هدیة العارفین 2-6'));

        // the Cairo 1928 column images (step 14.787); a column cited with the wrong volume of the run opens its own
        $viewer = fn (string $s) => collect(BibliographyLinks::segments($s))->pluck('viewer')->filter()->map(fn ($v) => [$v['catalog'], $v['volume'], $v['page']])->values()->all();
        $this->assertSame([['sarkis', 1, 615]], $viewer('سرکیس، معجم 615/1'));
        $this->assertSame([['sarkis', 2, 1611]], $viewer('معجم المطبوعات 1611'));
        $this->assertSame([['sarkis', 2, 1500]], $viewer('معجم المطبوعات 1500/1'));
        // the print numbers 1977 after 1974: no image of 1975-76
        $this->assertSame([['sarkis', 2, 1977]], $viewer('معجم المطبوعات 1977/2'));
        $this->assertSame([], $viewer('معجم المطبوعات 1975/2'));
    }

    public function test_the_registry_makes_the_sources_with_their_volumes_and_images_only_where_the_site_has_them()
    {
        $this->artisan('sources:backfill', ['--only' => ['registry']])->assertSuccessful();

        $sources = Source::whereIn('code', ['mushar-fa', 'mushar-ar', 'sarkis'])->get()->keyBy('code');
        $this->assertCount(3, $sources);
        $this->assertSame([Source::KIND_BIBLIOGRAPHY, 'معجم المطبوعات', 'یوسف الیان سرکیس', 'ستون', true],
            [$sources['sarkis']->kind, $sources['sarkis']->short_name, $sources['sarkis']->compiler, $sources['sarkis']->unit, $sources['sarkis']->hasPageImages()]);
        $volumes = $sources['mushar-fa']->volumes()->get()->keyBy('volume_number');
        $this->assertCount(5, $volumes);
        $this->assertSame(['mushar-fa', 2861, 3976], [$volumes[3]->facsimile_code, $volumes[3]->page_first, $volumes[3]->page_last]);
    }

    public function test_code_writes_only_the_named_books_and_leaves_the_panels_words()
    {
        $books = ['dharia-alam', 'fehrestname-iran'];
        $this->artisan('sources:backfill', ['--only' => ['registry'], '--code' => $books])->assertSuccessful();

        $this->assertFalse(Source::where('code', 'sarkis')->exists());
        $index = Source::where('code', 'dharia-alam')->firstOrFail();
        $this->assertSame(['ar', 'علی‌نقی منزوی و فرزندان و نوادگان مؤلف الذریعة', 3], [$index->language, $index->compiler, (int) $index->volumes_count]);
        $this->assertEquals([[1, 916], [917, 1808], [1809, 2692]], $index->volumes()->get()->sortBy('volume_number')->map(fn ($v) => [$v->page_first, $v->page_last])->values()->all());
        $this->assertNotNull($index->description);

        // the description and language are the panel's after the source is made
        Source::where('code', 'dharia-alam')->update(['description' => 'نوشتۀ پنل']);
        $this->artisan('sources:backfill', ['--only' => ['registry'], '--code' => $books])->assertSuccessful();
        $this->assertSame('نوشتۀ پنل', Source::where('code', 'dharia-alam')->value('description'));
        $this->assertSame(2, Source::whereIn('code', $books)->count());

        $this->artisan('sources:backfill', ['--only' => ['registry'], '--code' => ['no-such-book']])->assertFailed();
        $this->artisan('sources:backfill', ['--code' => $books])->assertFailed();
    }

    public function test_the_readers_write_their_marks_with_their_signs()
    {
        // noor_reference_books.py had lost them, and its texts held the bare kinds (step 14.835)
        foreach (['aqabozorg', 'istanbul', 'monzavi', 'reference_books'] as $reader) {
            $this->assertSame(1, preg_match("/^OPEN, SEP, CLOSE = '(.*)', '(.*)', '(.*)'$/mu", file_get_contents(base_path("scripts/sources/noor_{$reader}.py")), $m));
            $signs = array_map(fn ($s) => json_decode('"' . $s . '"'), array_slice($m, 1));
            $this->assertSame(["\u{E020}", "\u{E021}", "\u{E022}"], $signs, $reader);
        }
    }

    public function test_the_marks_written_without_their_signs_are_put_back_in_the_page_texts()
    {
        [$o, $s, $c] = ["\u{E020}", "\u{E021}", "\u{E022}"];
        $pages = [
            // a verse ends with its vowels, before the stop; a hadith's end is not known and its word goes
            "لقوله تعالى: ayah 49:10إِنَّمَا اَلْمُؤْمِنُونَ إِخْوَةٌ و\nhadithقوله ص: المؤمن أخو المؤمن." => "لقوله تعالى: {$o}ayah 49:10{$s}إِنَّمَا اَلْمُؤْمِنُونَ إِخْوَةٌ{$c} و\nقوله ص: المؤمن أخو المؤمن.",
            'والآية ayah 3:18(شَهِدَ اَللّٰهُ أَنَّهُ) مناقشاً سعد الدين' => "والآية {$o}ayah 3:18{$s}(شَهِدَ اَللّٰهُ أَنَّهُ){$c} مناقشاً سعد الدين",
            "\"ayah 41:40اِعْمَلُوا مٰا شِئْتُمْ\" ( 2 ) ayah 1:7غَيْرِ اَلْمَغْضُوبِ، هم" => "\"{$o}ayah 41:40{$s}اِعْمَلُوا مٰا شِئْتُمْ{$c}\" ( 2 ) {$o}ayah 1:7{$s}غَيْرِ اَلْمَغْضُوبِ{$c}، هم",
            "حيث يقول:\nhadith\nفلما تنازعنا" => "حيث يقول:\nفلما تنازعنا",
            "عز و جل:\nhadithayah 76:12وَ جَزٰاهُمْ قال" => "عز و جل:\n{$o}ayah 76:12{$s}وَ جَزٰاهُمْ{$c} قال",
            // a Latin passage ends where the Arabic goes on, without a footnote's number
            'شيعةlatin Chieista قد انضموا' => "شيعة{$o}latin{$s} Chieista{$c} قد انضموا",
            '( 1 ) latin G.Rat ( 2 ) latin H.Sauvaire.' => "( 1 ) {$o}latin{$s} G.Rat{$c} ( 2 ) {$o}latin{$s} H.Sauvaire.{$c}",
            // the word itself, and a text whose marks are whole
            'arabicaetlatine و هو' => 'arabicaetlatine و هو',
            "{$o}hadith{$s}المؤمن{$c} و {$o}ayah 1:7{$s}غَيْرِ{$c}" => "{$o}hadith{$s}المؤمن{$c} و {$o}ayah 1:7{$s}غَيْرِ{$c}",
        ];
        $source = Source::create(['code' => 'ayan', 'kind' => Source::KIND_BIOGRAPHICAL, 'rank' => 30, 'title' => 'أعیان الشیعة']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1]);
        $other = SourceVolume::create(['source_id' => Source::create(['code' => 'storey-x', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 30, 'title' => 'x'])->id, 'volume_number' => 1]);
        foreach (array_keys($pages) as $i => $text) {
            DB::table('source_pages')->insert(['source_volume_id' => $volume->id, 'page' => $i + 1, 'text' => $text]);
        }
        DB::table('source_pages')->insert(['source_volume_id' => $other->id, 'page' => 1, 'text' => 'the hadith latin x']);
        $texts = fn () => DB::table('source_pages')->where('source_volume_id', $volume->id)->orderBy('page')->pluck('text')->all();

        $this->artisan('sources:restore-page-marks', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(array_map('strval', array_keys($pages)), $texts());
        $this->artisan('sources:restore-page-marks')->assertSuccessful()->expectsOutputToContain('7 pages');
        $this->assertSame(array_values($pages), $texts());
        $this->assertSame('the hadith latin x', DB::table('source_pages')->where('source_volume_id', $other->id)->value('text'));
        $this->artisan('sources:restore-page-marks')->assertSuccessful()->expectsOutputToContain('0 pages');
    }

    public function test_sarkis_entries_are_authors_with_their_books_and_a_book_is_linked_to_its_work()
    {
        $volume = $this->volume('sarkis', 'معجم المطبوعات', 1);
        $this->artisan('sources:import-pages', ['volume' => 'sarkis', 'pages' => self::FIXTURES . 'sarkis-v01-c615-616.jsonl', '--volume' => 1])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'sarkis', '--volume' => 1, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'sarkis-v01-c615-616.entries.jsonl'])->assertSuccessful();

        $items = SourceItem::where('source_volume_id', $volume->id)->get()->keyBy('item_key');
        $this->assertSame(['البيروني «أبو الريحان»', SourceItem::KIND_ENTRY], [$items['615#1']->title, $items['615#1']->kind]);
        $this->assertSame(['الآثار الباقية عن القرون الخالية', SourceItem::KIND_SUB_ENTRY, $items['615#1']->id],
            [$items['615#2']->title, $items['615#2']->kind, $items['615#2']->parent_id]);
        $this->assertNull($items['615#2']->viewer());

        $work = $this->work('sarkis', 'الآثار الباقية عن القرون الخالية', 'ابوریحان بیرونی، محمد بن احمد', 1, 615, 'معجم المطبوعات العربية 615/1');
        $this->artisan('sources:link-items', ['volume' => 'sarkis', '--volume' => 1, '--near' => true])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame(['615#2', SourceEntry::ROLE_ENTRY, SourceEntry::STATUS_UNVERIFIED], [$tie->sourceItem->item_key, $tie->role, $tie->status]);

        $this->get(route('works.show', $work))->assertOk()
            ->assertSee('معجم المطبوعات', false)
            ->assertSee($tie->sourceItem->url(), false)
            ->assertDontSee('catalogs/sarkis', false);
        $this->get('/fa/sources/sarkis/1/page/615')->assertOk()->assertSee('الآثار الباقية', false);
    }

    public function test_a_mushar_entry_is_linked_by_its_title()
    {
        $volume = $this->volume('mushar-ar', 'مشار عربی', 1);
        $this->artisan('sources:import-pages', ['volume' => 'mushar-ar', 'pages' => self::FIXTURES . 'mushar-ar-v01-c30.jsonl', '--volume' => 1])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'mushar-ar', '--volume' => 1, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'mushar-ar-v01-c30.entries.jsonl'])->assertSuccessful();
        $this->assertSame(8, SourceItem::where('source_volume_id', $volume->id)->count());

        $work = $this->work('mushar-ar', 'اخبار القضاة', 'وکیع، محمد بن خلف', 1, 30, 'مشار عربی 30');
        $this->artisan('sources:link-items', ['volume' => 'mushar-ar', '--volume' => 1])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame(['30#4', SourceEntry::ROLE_ENTRY], [$tie->sourceItem->item_key, $tie->role]);
    }

    public function test_lives_are_cited_with_their_volume_only()
    {
        $cite = fn (string $s) => array_map(fn ($c) => [$c['source'], $c['volume'], $c['page']], BibliographyLinks::citations($s));

        $this->assertSame([['ayan', 9, 408], ['ayan', 10, 48]], $cite('أعیان الشیعة: 408/9 و 48/10'));
        // a part of the old printing in 56 parts, other books, and Rawdat's one-volume lithograph
        $this->assertSame([], $cite('اعیان الشیعه 223/45'));
        $this->assertSame([], $cite('مستدرکات اعیان الشیعه 12/3'));
        $this->assertSame([['rawdat', 4, 88]], $cite('روضات 88/4'));
        $this->assertSame([], $cite('روضات الجنات 409'));
        $this->assertSame([], $cite('روضات الجنان 12/2'));
    }

    public function test_a_work_is_tied_to_its_authors_life_as_a_mention()
    {
        $volume = $this->volume('rawdat', 'روضات الجنات', 4, Source::KIND_BIOGRAPHICAL);
        $this->artisan('sources:import-pages', ['volume' => 'rawdat', 'pages' => self::FIXTURES . 'rawdat-v04-p400.jsonl', '--volume' => 4])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'rawdat', '--volume' => 4, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'rawdat-v04-p400.entries.jsonl'])->assertSuccessful();
        $life = SourceItem::where('source_volume_id', $volume->id)->sole();
        $this->assertSame([422, 399, 406], [$life->entry_number, $life->page_start, $life->page_end]);
        $this->assertStringStartsWith('النور الجلى', $life->title);

        // the life names the work; a work of another author on the page is not tied
        $named = $this->work('rawdat', 'الاستظهار', 'طباطبائی کربلائی، علی بن محمد علی', 4, 400, 'روضات الجنات 400/4');
        $other = $this->work('rawdat', 'المعجم الكبير', 'طبرانی، سلیمان بن احمد', 4, 400, 'روضات الجنات 400/4');
        $this->artisan('sources:link-items', ['volume' => 'rawdat', '--volume' => 4, '--near' => true])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $named->id)->sole();
        $this->assertSame([$life->id, SourceEntry::ROLE_MENTION, 'author_life_title', 90],
            [$tie->source_item_id, $tie->role, $tie->match_method, $tie->confidence]);
        $this->assertFalse(SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $other->id)->exists());
    }

    public function test_kahhalas_lives_from_the_old_noor_text_tie_a_work_to_its_author()
    {
        // step 14.31: the old program's text marks no heading; a name line before a line of dates opens a life, and a
        // Latin passage it could not read is «[…]»
        $volume = $this->volume('kahhala', 'معجم المؤلفین', 6, Source::KIND_BIOGRAPHICAL);
        $this->artisan('sources:import-pages', ['volume' => 'kahhala', 'pages' => self::FIXTURES . 'kahhala-v06-p100.jsonl', '--volume' => 6])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'kahhala', '--volume' => 6, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'kahhala-v06-p100.entries.jsonl'])->assertSuccessful();
        $items = SourceItem::where('source_volume_id', $volume->id)->get()->keyBy('item_key');
        $this->assertCount(6, $items);
        $this->assertSame('عبد اللّه التازي', $items['100#3']->title);
        $this->assertStringContainsString('ط […]', $items['100#3']->text);
        $this->assertStringNotContainsString('ءء', $items['100#3']->text);

        $work = $this->work('kahhala', 'المناظرة و المعارضة فی رد الرافضة', 'تازی، عبدالله بن فارس', 6, 100, 'معجم المؤلفین 100/6');
        $this->artisan('sources:link-items', ['volume' => 'kahhala', '--volume' => 6])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame(['100#3', SourceEntry::ROLE_MENTION, 'author_life_title'], [$tie->sourceItem->item_key, $tie->role, $tie->match_method]);
    }

    public function test_kalam_turaths_numbered_works_are_told_apart_by_their_author()
    {
        // step 14.35: a work is a numbered heading, «303. اثبات الرجعة»; six works of that title are on the page
        $this->assertSame([['kalam-turath', 1, 126]], array_map(fn ($c) => [$c['source'], $c['volume'], $c['page']],
            BibliographyLinks::citations('معجم التراث الکلامی 126/1')));
        $this->assertSame([['kalam-turath', 1, 79]], array_map(fn ($c) => [$c['source'], $c['volume'], $c['page']],
            BibliographyLinks::citations('معجم التراث الکلامی 1/79')));
        $volume = $this->volume('kalam-turath', 'معجم التراث الکلامی', 1);
        $this->artisan('sources:import-pages', ['volume' => 'kalam-turath', 'pages' => self::FIXTURES . 'kalam-turath-v01-p126.jsonl', '--volume' => 1])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'kalam-turath', '--volume' => 1, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'kalam-turath-v01-p126.entries.jsonl'])->assertSuccessful();
        $this->assertSame(303, SourceItem::where('source_volume_id', $volume->id)->where('item_key', '126#1')->value('entry_number'));

        $work = $this->work('kalam-turath', 'اثبات الرجعة', 'ابن شاذان، فضل بن شاذان نیشابوری', 1, 126, 'معجم التراث الکلامی 126/1');
        $this->artisan('sources:link-items', ['volume' => 'kalam-turath', '--volume' => 1])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame(['126#1', SourceEntry::ROLE_ENTRY, 'title_author'], [$tie->sourceItem->item_key, $tie->role, $tie->match_method]);
    }

    public function test_a_fuqaha_life_headed_by_a_nisba_is_found_by_the_name_at_its_opening()
    {
        // step 14.35: «الكلانتري 1236 - 1304 ه» opens «موسى بن فضل اللّه …»; only a source with text.openings reads it
        $this->assertSame([], BibliographyLinks::citations('طبقات الفقهاء 92'));
        $volume = $this->volume('fuqaha', 'موسوعة طبقات الفقهاء', 14, Source::KIND_BIOGRAPHICAL);
        $this->artisan('sources:import-pages', ['volume' => 'fuqaha', 'pages' => self::FIXTURES . 'fuqaha-v14-p861.jsonl', '--volume' => 14])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'fuqaha', '--volume' => 14, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'fuqaha-v14-p861.entries.jsonl'])->assertSuccessful();
        $life = SourceItem::where('source_volume_id', $volume->id)->sole();
        $this->assertSame(4942, $life->entry_number);

        $work = $this->work('fuqaha', 'تقریرات', 'حسینی، موسی بن فضل الله', 14, 861, 'موسوعة طبقات الفقهاء 861/14');
        $this->artisan('sources:link-items', ['volume' => 'fuqaha', '--volume' => 14])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame([$life->id, SourceEntry::ROLE_MENTION], [$tie->source_item_id, $tie->role]);
        $this->assertStringStartsWith('author_opening', $tie->match_method);

        // without the option the same life is not found: its heading does not name him
        config(['bibliography.sources.fuqaha.text.openings' => false]);
        SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->delete();
        $this->artisan('sources:link-items', ['volume' => 'fuqaha', '--volume' => 14])->assertSuccessful();
        $this->assertFalse(SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->exists());
    }

    public function test_rayhanas_text_from_eshia_ties_a_work_to_its_authors_life()
    {
        // step 14.46: eshia's own headings («<span class="KalamateKhas">») are the entries, on the Khayyam print's pages
        $volume = $this->volume('rayhana', 'ریحانة الادب', 1, Source::KIND_BIOGRAPHICAL);
        $this->artisan('sources:import-pages', ['volume' => 'rayhana', 'pages' => self::FIXTURES . 'rayhana-v01-p100.jsonl', '--volume' => 1])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'rayhana', '--volume' => 1, '--origin' => 'eshia',
            '--entries' => self::FIXTURES . 'rayhana-v01-p100.entries.jsonl'])->assertSuccessful();
        $items = SourceItem::where('source_volume_id', $volume->id)->get()->keyBy('item_key');
        $this->assertSame(['ادیب مصری علی بن نصر', 'ادیبی احمد بن ابراهیم خوارزمی'], [$items['100#1']->title, $items['100#2']->title]);

        $work = $this->work('rayhana', 'دیوان', 'خوارزمی، احمد بن ابراهیم', 1, 100, 'ریحانة الادب 100/1');
        $this->artisan('sources:link-items', ['volume' => 'rayhana', '--volume' => 1])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame(['100#2', SourceEntry::ROLE_MENTION], [$tie->sourceItem->item_key, $tie->role]);
    }

    public function test_mushars_authors_tie_a_work_to_its_authors_entry_and_keep_his_books_under_it()
    {
        // step 14.47: Fankha cites the author's page, «مشار، مؤلفین 37/5», where his printed books follow his life
        $this->assertSame([['source' => 'mushar-authors', 'volume' => 5, 'page' => 37]], BibliographyLinks::citations('مشار، مؤلفین 37/5'));
        $this->assertSame([['source' => 'kahhala', 'volume' => 12, 'page' => 298]], BibliographyLinks::citations('معجم المؤلفین 298/12'));

        $volume = $this->volume('mushar-authors', 'مؤلفین کتب چاپی', 5, Source::KIND_BIOGRAPHICAL);
        $this->artisan('sources:import-pages', ['volume' => 'mushar-authors', 'pages' => self::FIXTURES . 'mushar-authors-v05-p37.jsonl', '--volume' => 5])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'mushar-authors', '--volume' => 5, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'mushar-authors-v05-p37.entries.jsonl'])->assertSuccessful();
        $items = SourceItem::where('source_volume_id', $volume->id)->get()->keyBy('item_key');
        $this->assertSame(SourceItem::KIND_SUB_ENTRY, $items['37#3']->kind);
        $this->assertSame($items['37#2']->id, $items['37#3']->parent_id);

        $work = $this->work('mushar-authors', 'المسائل البغدادیة', 'رشتی، کاظم بن قاسم', 5, 37, 'مشار، مؤلفین 37/5');
        $this->artisan('sources:link-items', ['volume' => 'mushar-authors', '--volume' => 5])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame(['37#2', SourceEntry::ROLE_MENTION], [$tie->sourceItem->item_key, $tie->role]);
    }

    public function test_zirikli_lives_start_at_their_dates_after_the_references_to_other_lives()
    {
        // step 14.48: «السِّمْنَاني- محمد بن أحمد 444 … سَمْنُون بن حَمْزة ...- نحو 290 ه ...- نحو 903 م سمنون بن حمزة …»:
        // the references to lives elsewhere stay out of the life, which is titled with the full name before the colon
        $volume = $this->volume('zirikli', 'الأعلام', 3, Source::KIND_BIOGRAPHICAL);
        $this->artisan('sources:import-pages', ['volume' => 'zirikli', 'pages' => self::FIXTURES . 'zirikli-v03-p140.jsonl', '--volume' => 3])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'zirikli', '--volume' => 3, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'zirikli-v03-p140.entries.jsonl'])->assertSuccessful();
        $items = SourceItem::where('source_volume_id', $volume->id)->get()->keyBy('item_key');
        $this->assertCount(5, $items);
        $this->assertSame('السموأل بن يحيى بن عباس المغربي', $items['140#3']->title);
        $this->assertStringStartsWith('سَمْنُون بن حَمْزة', $items['140#1']->text);

        $work = $this->work('zirikli', 'بذل المجهود فی افحام الیهود', 'مغربی، سموأل بن یحیی', 3, 140, 'الاعلام 140/3');
        $this->artisan('sources:link-items', ['volume' => 'zirikli', '--volume' => 3])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame(['140#3', SourceEntry::ROLE_MENTION], [$tie->sourceItem->item_key, $tie->role]);
    }

    public function test_kashf_al_hujub_and_mu_allafat_al_zaydiyya_entries_are_numbered_and_found_by_title_and_author()
    {
        // step 14.64: «1397 رسالة في الرجعة» and «(672) تتمة شفاء الأوام فقه», the subject left out of the title
        $cite = fn (string $s) => array_map(fn ($c) => [$c['source'], $c['volume'], $c['page']], BibliographyLinks::citations($s));
        $this->assertSame([['kashf-hujub', 1, 263]], $cite('کشف الحجب ص 263'));
        $this->assertSame([['kashf-hujub', 1, 508]], $cite('کشف الحجب و الاستار 508'));
        $this->assertSame([['kashf', 1, 166]], $cite('کشف الظنون 166/1'));
        $this->assertSame([['zaydiyya', 1, 245]], $cite('مؤلفات الزيدية 245/1'));

        $kashf = $this->volume('kashf-hujub', 'کشف الحجب', 1);
        $this->artisan('sources:import-pages', ['volume' => 'kashf-hujub', 'pages' => self::FIXTURES . 'kashf-hujub-v01-p263.jsonl', '--volume' => 1])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'kashf-hujub', '--volume' => 1, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'kashf-hujub-v01-p263.entries.jsonl'])->assertSuccessful();
        $items = SourceItem::where('source_volume_id', $kashf->id)->get()->keyBy('item_key');
        $this->assertSame([7, 1397], [$items->count(), $items['263#6']->entry_number]);
        // six «رسالة في الرجعة» on the page: the author tells them apart
        $work = $this->work('kashf-hujub', 'رسالة فی الرجعة', 'مجلسی، محمد باقر بن محمد تقی', 1, 263, 'کشف الحجب 263');
        $this->artisan('sources:link-items', ['volume' => 'kashf-hujub', '--volume' => 1])->assertSuccessful();
        $this->assertSame('263#6', SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole()->sourceItem->item_key);

        $zaydiyya = $this->volume('zaydiyya', 'مؤلفات الزیدیة', 1);
        $this->artisan('sources:import-pages', ['volume' => 'zaydiyya', 'pages' => self::FIXTURES . 'zaydiyya-v01-p245.jsonl', '--volume' => 1])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'zaydiyya', '--volume' => 1, '--origin' => 'noor',
            '--entries' => self::FIXTURES . 'zaydiyya-v01-p245.entries.jsonl'])->assertSuccessful();
        $items = SourceItem::where('source_volume_id', $zaydiyya->id)->get()->keyBy('item_key');
        $this->assertSame(['تتمة شفاء الأوام', 'تتمة طيب أهل الكسا'], [$items['245#2']->title, $items['245#3']->title]);
        $work = $this->work('zaydiyya', 'تتمة طیب اهل الکسا', 'حنش صنعانی، علی بن قاسم', 1, 245, 'مؤلفات الزيدية 245/1');
        $this->artisan('sources:link-items', ['volume' => 'zaydiyya', '--volume' => 1])->assertSuccessful();
        $this->assertSame('245#3', SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole()->sourceItem->item_key);
    }

    public function test_tazkira_and_mosaffa_titles_leave_out_what_follows_the_name()
    {
        // step 14.68: «آتشکده تألیف حاجی لطف‌علی بیگ آذر … در 1174-1193 ق» is «آتشکده»; Mosaffa's author «عبد اللّه
        // الجزائرى التسترى: (1114) (1173)» is without his dates, and his rijal book in his entry ties a work to it
        $this->assertSame([['source' => 'tazkira', 'volume' => 1, 'page' => 3]], BibliographyLinks::citations('تاریخ تذکره‌های فارسی 3/1'));
        $this->assertSame([['source' => 'mosaffa', 'volume' => 1, 'page' => 246]], BibliographyLinks::citations('مصفی المقال ص 246'));

        foreach (['tazkira' => ['تاریخ تذکره‌های فارسی', 3, Source::KIND_BIBLIOGRAPHY], 'mosaffa' => ['مصفی المقال', 246, Source::KIND_BIOGRAPHICAL]] as $code => [$name, $page, $kind]) {
            $volume = $this->volume($code, $name, 1, $kind);
            $this->artisan('sources:import-pages', ['volume' => $code, 'pages' => self::FIXTURES . "{$code}-v01-p{$page}.jsonl", '--volume' => 1])->assertSuccessful();
            $this->artisan('sources:segment', ['volume' => $code, '--volume' => 1, '--origin' => 'noor',
                '--entries' => self::FIXTURES . "{$code}-v01-p{$page}.entries.jsonl"])->assertSuccessful();
        }
        $this->assertSame('آتشکده', SourceItem::where('item_key', '3#1')->sole()->title);
        $this->assertSame('عبد اللّه الجزائرى التسترى', SourceItem::where('item_key', '246#1')->sole()->title);

        $work = $this->work('mosaffa', 'معترك المقال فی احوال الرجال', 'جزائری، عبدالله بن نورالدین', 1, 246, 'مصفی المقال 246');
        $this->artisan('sources:link-items', ['volume' => 'mosaffa', '--volume' => 1])->assertSuccessful();
        $tie = SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole();
        $this->assertSame(['246#1', SourceEntry::ROLE_MENTION], [$tie->sourceItem->item_key, $tie->role]);
    }

    public function test_the_sources_with_scans_open_the_page_viewer_and_keep_their_text()
    {
        // step 14.86: archive.org's scans of Tabaqat al-Fuqaha, Mu'allafat al-Zaydiyya and Tabaqat A'lam al-Shi'a
        $link = fn (string $s) => collect(BibliographyLinks::segments($s))->first(fn ($seg) => isset($seg['cite']));
        $this->assertSame(['catalog' => 'zaydiyya', 'catalogName' => 'مؤلفات الزیدیة', 'volume' => 1, 'page' => 245], $link('مؤلفات الزيدية 245/1')['viewer']);
        $this->assertSame(['catalog' => 'fuqaha', 'catalogName' => 'موسوعة طبقات الفقهاء', 'volume' => 14, 'page' => 700], $link('موسوعة طبقات الفقهاء 700/14')['viewer']);
        // Kalam heritage (step 14.840): its blank p. 6 of volume 5 is not scanned, and opens the text
        $this->assertSame(['catalog' => 'kalam-turath', 'catalogName' => 'معجم التراث الکلامی', 'volume' => 5, 'page' => 7], $link('معجم التراث الکلامی 7/5')['viewer']);
        $this->assertArrayNotHasKey('viewer', $link('معجم التراث الکلامی 6/5'));
        // the Hadith catalogue (steps 14.860 and 14.865): the images hold the indexes the text lacks
        $this->assertSame(['catalog' => 'hadith-mss', 'catalogName' => 'فهرستگان حدیث', 'volume' => 5, 'page' => 200], $link('فهرستگان حدیث 200/5')['viewer']);
        $this->assertSame(['catalog' => 'hadith-mss', 'catalogName' => 'فهرستگان حدیث', 'volume' => 7, 'page' => 300], $link('فهرستگان حدیث 300/7')['viewer']);
        $this->assertSame(['catalog' => 'hadith-mss', 'catalogName' => 'فهرستگان حدیث', 'volume' => 1, 'page' => 520], $link('فهرستگان حدیث 520/1')['viewer']);
        $this->assertArrayNotHasKey('viewer', $link('فهرستگان حدیث 4/7') ?? []);
        // past the volume's last page, nothing: the scans hold every page that has a text
        $this->assertNull($link('مؤلفات الزيدية 380/3'));
        foreach (['tabaqat', 'fuqaha', 'zaydiyya'] as $code) {
            $this->assertArrayHasKey('text', config("bibliography.sources.{$code}"), "{$code} keeps its page texts");
        }
    }

    public function test_ahl_al_bayts_scan_and_eshia_text_come_to_the_source_made_before_its_pages()
    {
        // step 14.515: sources:import-bibliography-names made the source and its volume without pages (step 14.494); the
        // registry gives the volume the config's folder and pages, and keeps the source's other metadata
        $source = Source::create(['code' => 'ahl-al-bayt', 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => Source::KIND_RANKS[Source::KIND_BIBLIOGRAPHY],
            'title' => 'أهل البیت فی المکتبة العربیة', 'short_name' => 'اهل البیت فی المکتبة العربیة', 'unit' => 'صفحه',
            'metadata' => ['made_by' => 'sources:import-bibliography-names', 'images' => false, 'bibliography_table' => ['edition_known' => true]]]);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'title' => 'أهل البیت فی المکتبة العربیة']);
        $this->artisan('sources:backfill', ['--only' => ['registry']])->assertSuccessful();
        $volume->refresh();
        $source->refresh();
        $this->assertSame(['ahl-al-bayt', 1, 668], [$volume->facsimile_code, $volume->page_first, $volume->page_last]);
        $this->assertSame([true, 'sources:import-bibliography-names', ['edition_known' => true]],
            [$source->hasPageImages(), $source->metadata['made_by'], $source->metadata['bibliography_table']]);
        $this->assertSame(1, SourceVolume::where('source_id', $source->id)->count());

        // eshia's headings «<span class="KalamateKhas2">٦٨٩ ـ مقتل أمير المؤمنين …</span>»: the number apart, the Arabic kept
        $this->artisan('sources:import-pages', ['volume' => 'ahl-al-bayt', 'pages' => self::FIXTURES . 'ahl-al-bayt-v01-p526.jsonl', '--volume' => 1])->assertSuccessful();
        $this->artisan('sources:segment', ['volume' => 'ahl-al-bayt', '--volume' => 1, '--origin' => 'eshia',
            '--entries' => self::FIXTURES . 'ahl-al-bayt-v01-p526.entries.jsonl'])->assertSuccessful();
        $item = SourceItem::where('source_volume_id', $volume->id)->sole();
        $this->assertSame([689, 'مقتل أمير المؤمنين عليّ بن أبي طالب عليه‌السلام'], [$item->entry_number, $item->title]);

        $work = $this->work('ahl-al-bayt', 'مقتل امیرالمؤمنین علی بن ابی طالب', 'ابوالحسن بکری، احمد بن عبدالله', 1, 526,
            'أهل البيت في المكتبة العربية ص 526 رقم 689');
        $this->artisan('sources:link-items', ['volume' => 'ahl-al-bayt', '--volume' => 1])->assertSuccessful();
        $this->assertSame('526#1', SourceEntry::where('origin', SourceEntry::ORIGIN_MATCH)->where('citable_id', $work->id)->sole()->sourceItem->item_key);

        // its page texts print Arabic digits, «هدية العارفين ٢ / ٣٤٧»: they are read as the Persian ones are
        $this->assertSame([['source' => 'hadiyya', 'volume' => 2, 'page' => 347]], BibliographyLinks::citations('هدیة العارفین ٣٤٧/٢'));
        // and its page shows them as links (PrintedPage::prose let only Latin and Persian digits through)
        \App\Models\SourcePage::create(['source_volume_id' => $volume->id, 'page' => 17, 'text' => 'وترجم له الزركلي في الأعلام ٦ / ٢٩٧ وذكر له كتابيه.']);
        $this->withoutVite()->get('/fa/sources/ahl-al-bayt/1/page/17')->assertOk()->assertSee('book-sheet__cite', false)->assertSee('zirikli', false);

        $link = collect(BibliographyLinks::segments('اهل البیت فی المکتبة العربیة 19'))->first(fn ($seg) => isset($seg['cite']));
        $this->assertSame(['catalog' => 'ahl-al-bayt', 'catalogName' => 'اهل البیت فی المکتبة العربیة', 'volume' => 1, 'page' => 19], $link['viewer']);
    }

    private function volume(string $code, string $name, int $number, string $kind = Source::KIND_BIBLIOGRAPHY): SourceVolume
    {
        $source = Source::create(['code' => $code, 'kind' => $kind, 'rank' => Source::KIND_RANKS[$kind], 'title' => $name, 'short_name' => $name,
            'unit' => 'ستون', 'metadata' => ['config' => $code, 'images' => false]]);

        return SourceVolume::create(['source_id' => $source->id, 'volume_number' => $number, 'facsimile_code' => $code, 'page_first' => 1, 'page_last' => 1144]);
    }

    private function work(string $code, string $title, string $author, int $volume, int $page, string $citation): Work
    {
        $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'w-' . uniqid(), 'volume_number' => 1,
            'page_start' => 1, 'author_name' => $author]);
        SourceEntry::create(['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => Source::where('code', $code)->value('id'),
            'volume_number' => $volume, 'page_start' => $page, 'role' => SourceEntry::ROLE_CITATION, 'origin' => SourceEntry::ORIGIN_BIBLIOGRAPHY,
            'status' => SourceEntry::STATUS_VERIFIED, 'citation_text' => $citation]);

        return $work;
    }
}
