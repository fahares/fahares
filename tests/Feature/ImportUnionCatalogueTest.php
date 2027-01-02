<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Subject;
use App\Models\User;
use App\Models\Work;
use App\Support\SourceVisibility;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** catalogs:import-union (step 14.895): the works and copies of «معجم المخطوطات العراقیة», made, made again and taken back. */
class ImportUnionCatalogueTest extends TestCase
{
    private string $dir;

    private string $code;

    private Work $known;

    private Work $guessed;

    private Library $old;

    private Manuscript $twin;

    private Person $author;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $u = uniqid();
        $this->code = 'iuc-' . $u;
        $this->known = Work::create(['primary_title' => 'اللمعة', 'clean_title' => 'اللمعة', 'slug' => "iuc-known-$u", 'manuscripts_count' => 1]);
        $this->guessed = Work::create(['primary_title' => 'رسالة', 'clean_title' => 'رسالة', 'slug' => "iuc-guess-$u"]);
        $this->author = Person::create(['name' => 'خادمی، محمد', 'normalized_name' => 'خادمی، محمد', 'slug' => "iuc-author-$u"]);
        $this->old = Library::create(['slug' => "iuc-old-$u", 'name' => 'دیر', 'city' => 'موصل', 'country' => 'عراق']);
        $this->twin = Manuscript::create(['work_id' => $this->known->id, 'library_id' => $this->old->id, 'library' => 'دیر', 'city' => 'موصل', 'shelfmark' => '7',
            'metadata' => ['vhmml' => ['record' => 1]]]);
        $this->dir = storage_path("framework/testing/iuc-$u");
        File::ensureDirectoryExists($this->dir);
        File::put("$this->dir/source.json", json_encode(['code' => $this->code, 'title' => 'معجم آزمون', 'short_name' => 'معجم', 'compiler' => 'درایتی', 'publisher' => 'ناشر',
            'publication_place' => 'تهران', 'publication_year' => '1396', 'language' => 'ar', 'country' => 'عراق', 'volumes' => [['number' => 1, 'page_last' => 787], ['number' => 2, 'page_last' => 886]]]));
        File::put("$this->dir/libraries.json", json_encode([['slug' => $this->old->slug, 'name' => 'نام دیگر', 'city' => 'موصل'], ['slug' => "iuc-new-$u", 'name' => 'المدرسة الرضوانیة', 'city' => 'موصل']]));
        $copy = fn (string $key, string $mark, array $more = []) => ['key' => $key, 'lib' => "iuc-new-$u", 'mark' => $mark, 'page' => 9, 'n' => (int) substr($key, 2), 'text' => "الموصل؛ $mark"] + $more;
        $this->volume(2, [
            ['key' => '2:0', 'page' => 9, 'decision' => 'link', 'slug' => $this->known->slug, 'entry' => 'اللمعة / فقه - عربی', 'copies' => [
                ['lib' => $this->old->slug] + $copy('2.1', '7'), $copy('2.2', '12/3', ['volume' => '', 'date' => '1163ق']), $copy('2.3', '12/4', ['volume' => ''])]],
            ['key' => '2:1', 'page' => 9, 'decision' => 'guess', 'slug' => $this->guessed->slug, 'entry' => 'رسالة', 'copies' => [$copy('2.4', '41/2')]],
            ['key' => '2:2', 'page' => 9, 'decision' => 'new', 'title' => 'ترتیل القرآن', 'alt' => ['آداب القرائة'], 'author' => 'الخادمی، محمد بن مصطفی', 'author_slug' => $this->author->slug,
                'subject' => 'علوم قرآن', 'language' => 'عربی', 'entry' => 'ترتیل القرآن / علوم القرآن - عربی', 'copies' => [
                    $copy('2.5', '18/24/9', ['volume' => '18/24', 'script' => 'نسخ', 'scribe' => 'محمود', 'folios' => 14, 'range' => '109-152', 'lines' => 17, 'size' => '15×20سم', 'facsimile' => true, 'original' => 'نسخة دار الکتب',
                        'other_marks' => [["iuc-new-$u", '59'], [$this->old->slug, '399']],
                        'notes' => [['defect', 'ناقصة الآخر'], ['ownership', 'السید محمد']]]),
                    $copy('2.6', '18/24/10', ['volume' => '18/24', 'facsimile' => true, 'mother' => '2.7']), $copy('2.7', '18/24/10', ['volume' => '18/24', 'autograph' => true, 'autograph_hedge' => 'ظاهراً'])]],
            ['key' => '2:3', 'page' => 10, 'decision' => 'new', 'title' => 'بی‌نسخه', 'copies' => []],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function volume(int $volume, array $works): void
    {
        file_put_contents(sprintf('%s/%02d.jsonl.gz', $this->dir, $volume), gzencode(implode("\n", array_map(fn ($w) => json_encode($w, JSON_UNESCAPED_UNICODE), $works)) . "\n"));
    }

    private function run_(array $options = []): string
    {
        $code = Artisan::call('catalogs:import-union', ['dir' => $this->dir] + $options);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);

        return $output;
    }

    private function copy(string $key): ?Manuscript
    {
        return Manuscript::where('metadata->union->key', $key)->where('metadata->union->source', $this->code)->first();
    }

    private function totals(): array
    {
        return array_map(fn ($t) => DB::table($t)->count(), ['w' => 'works', 'm' => 'manuscripts', 'l' => 'libraries', 's' => 'sources', 'v' => 'source_volumes', 'e' => 'source_entries', 'n' => 'manuscript_notes', 'c' => 'collections', 'wp' => 'work_people']);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $before = $this->totals();
        $this->assertStringContainsString('1 works made, 2 matched (1 guesses), 0 unchanged; 7 copies made', $this->run_(['--dry-run' => true]));
        $this->assertSame($before, $this->totals());
    }

    public function test_it_makes_the_source_works_and_copies(): void
    {
        $this->run_();
        $source = Source::where('code', $this->code)->first();
        $this->assertSame([Source::KIND_UNION_CATALOGUE, SourceVisibility::FALLBACK, 'ar'], [$source->kind, $source->visibility, $source->language]);
        $this->assertSame(2, DB::table('source_volumes')->where('source_id', $source->id)->count());

        $new = $this->copy('2.5');
        $work = $new->work;
        $this->assertSame(['ترتیل القرآن', 'الخادمی، محمد بن مصطفی', $this->author->id, 3], [$work->primary_title, $work->author_name, $work->author_id, $work->manuscripts_count]);
        $this->assertStringEndsWith('-' . $work->id, $work->slug);
        $this->assertSame(['نسخ', 'محمود', 14, '109', '152', 17, '15×20سم', true, 'المدرسة الرضوانیة'],
            [$new->script_names, $new->scribe_name, $new->folios, $new->range_from, $new->range_to, $new->lines, $new->dimensions, (bool) $new->is_facsimile, $new->library]);
        $this->assertSame(['defect', 'ownership', 'other'], ManuscriptNote::where('manuscript_id', $new->id)->orderBy('position')->pluck('type')->all());
        $entry = SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $new->id)->sole();
        $this->assertSame([2, 9, 5, 'catalogue', 'verified'], [$entry->volume_number, $entry->page_start, $entry->entry_number, $entry->origin, $entry->status]);
        $this->assertSame(['نسخة دار الکتب', '59'], [$new->original_note, $new->metadata['other_shelfmarks'][0]['shelfmark']]);
        $this->assertStringContainsString('دیر، 399', ManuscriptNote::where('manuscript_id', $new->id)->where('type', 'other')->value('text'));
        $this->assertTrue($this->copy('2.6')->facsimileChain()['mother']->is($this->copy('2.7')));
        // nothing of it is Fankha's: a record made with no source named would be given an entry there
        $this->assertSame([$source->id], SourceEntry::where('citable_type', Work::class)->where('citable_id', $work->id)->pluck('source_id')->all());
        $this->assertSame('دستخط مؤلف (ظاهراً)', $this->copy('2.7')->autograph_label);
        // one library's one number on two copies is two copies
        $this->assertNotSame($this->copy('2.6')->id, $this->copy('2.7')->id);

        // a known work keeps its own title and takes the copies
        $this->assertSame(3, $this->known->fresh()->manuscripts_count);
        $this->assertSame(1163, $this->copy('2.2')->copy_date_hijri_year);
        // the copy an online catalogue made is not made twice
        $this->assertSame(1, Manuscript::where('library_id', $this->old->id)->count());
        $this->assertSame(['record' => 1], $this->twin->fresh()->metadata['vhmml']);
        $this->assertTrue($this->copy('2.1')->is($this->twin));
        $this->assertSame('دیر', $this->old->fresh()->name);
    }

    public function test_a_parent_subject_keeps_counting_its_childrens_works(): void
    {
        $parent = Subject::firstOrCreate(['name' => 'علوم قرآن'], ['slug' => 'iuc-parent-' . uniqid()]);
        $child = Subject::create(['name' => 'iuc-' . uniqid(), 'slug' => 'iuc-child-' . uniqid(), 'parent_id' => $parent->id]);
        DB::table('subject_work')->insert(['subject_id' => $child->id, 'work_id' => $this->known->id]);
        $before = DB::table('subject_work')->whereIn('subject_id', DB::table('subjects')->where('parent_id', $parent->id)->pluck('id')->push($parent->id))->distinct()->count('work_id');
        $this->run_();
        $this->assertSame($before + 1, (int) $parent->fresh()->works_count);
        $this->run_(['--undo' => true]);
        $this->assertSame($before, (int) $parent->fresh()->works_count);
    }

    public function test_a_guessed_work_waits_for_a_reviewer(): void
    {
        $this->run_();
        foreach ([[Work::class, $this->guessed->id], [Manuscript::class, $this->copy('2.4')->id]] as [$class, $id]) {
            $entry = SourceEntry::where('citable_type', $class)->where('citable_id', $id)->where('source_id', Source::where('code', $this->code)->value('id'))->sole();
            $this->assertSame(['match', 'unverified'], [$entry->origin, $entry->status]);
        }
    }

    public function test_a_cabinet_number_is_no_volume(): void
    {
        $this->run_();
        $a = $this->copy('2.2');
        $this->assertSame('', $a->collection_key);
        $this->assertNull($a->fresh()->collection_id);
        $this->assertCount(0, $a->collectionSiblings());
        $b = $this->copy('2.5');
        $this->assertSame('18/24', $b->collection_key);
        $this->assertCount(3, $b->collectionSiblings());
        // the commands that derive the key again, and an editor's save, leave both
        $this->assertSame('', Manuscript::resolvedCollectionKey('12/3', null, ''));
        $this->assertSame('18/24', Manuscript::resolvedCollectionKey('18/24/9', null, '18/24'));
        $this->assertSame('41', Manuscript::resolvedCollectionKey('41/2', null, null));
        $this->assertSame('41', $this->copy('2.4')->collection_key);
    }

    public function test_a_second_run_changes_nothing_and_a_run_cut_short_goes_on(): void
    {
        $this->run_(['--limit' => 2]);
        $this->assertNull($this->copy('2.5'));
        $this->run_();
        $after = $this->totals();
        $this->assertStringContainsString('0 works made, 0 matched (0 guesses), 3 unchanged; 0 copies made, 0 added to older copies, 7 unchanged', $this->run_());
        $this->assertSame($after, $this->totals());
    }

    public function test_the_counts_of_a_run_that_broke_off_are_put_right(): void
    {
        $this->run_();
        $library = $this->copy('2.5')->libraryRecord;
        $count = $library->manuscripts_count;
        $library->update(['manuscripts_count' => 0]);
        $this->assertStringContainsString('counted and indexed: 3 works, 7 copies', $this->run_(['--reindex' => true]));
        $this->assertSame([6, 6], [$count, $library->fresh()->manuscripts_count]);
    }

    public function test_undo_takes_back_all_it_made_and_nothing_else(): void
    {
        $before = $this->totals();
        $this->run_();
        $this->run_(['--undo' => true]);
        $this->assertSame($before, $this->totals());
        $this->assertSame(['vhmml' => ['record' => 1]], $this->twin->fresh()->metadata);
        $this->assertSame(1, $this->known->fresh()->manuscripts_count);
        $this->assertSame(0, (int) $this->author->fresh()->works_count);
        $this->assertNull(Library::where('name', 'المدرسة الرضوانیة')->where('slug', 'like', 'iuc-new-%')->first());
    }

    public function test_after_an_undo_that_broke_off_no_work_is_made_twice(): void
    {
        $this->run_();
        $before = $this->totals();
        // the copies of the works it made are gone, the works still there
        $made = AuditLog::where('auditable_type', Work::class)->where('action', 'create')->get()->filter(fn ($l) => ($l->new_values['union'] ?? null) === $this->code)->pluck('auditable_id');
        $copies = Manuscript::whereIn('work_id', $made)->get();
        $this->assertNotEmpty($copies);
        foreach ($copies as $copy) {
            SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $copy->id)->delete();
            app(\App\Suggestions\RecordRemover::class)->remove($copy);
        }
        $this->assertStringContainsString('0 works made', $this->run_());
        $this->assertSame($before, $this->totals());
    }

    public function test_undo_takes_what_it_removes_out_of_the_search_index(): void
    {
        $engine = new class extends \Laravel\Scout\Engines\NullEngine
        {
            public array $held = [];

            public function update($models)
            {
                foreach ($models as $model) {
                    $this->held[$model::class . $model->getKey()] = true;
                }
            }

            public function delete($models)
            {
                foreach ($models as $model) {
                    unset($this->held[$model::class . $model->getKey()]);
                }
            }
        };
        app(\Laravel\Scout\EngineManager::class)->extend('iuc-spy', fn () => $engine);
        config(['scout.driver' => 'iuc-spy']);
        $this->run_();
        $ids = array_map(fn ($c) => $c . DB::table((new $c)->getTable())->max('id'), [Work::class, Manuscript::class]);
        $this->assertSame([], array_diff($ids, array_keys($engine->held)));
        $this->run_(['--undo' => true]);
        foreach (array_keys($engine->held) as $key) {
            [$class, $id] = preg_split('/(?<=\D)(?=\d+$)/', $key);
            $this->assertTrue($class::whereKey($id)->exists(), "$key is gone and still in the index");
        }
    }

    public function test_undo_keeps_a_copy_someone_has_worked_on(): void
    {
        $this->run_();
        $copy = $this->copy('2.5');
        AuditLog::create(['user_id' => User::factory()->create()->id, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'update', 'old_values' => [], 'new_values' => ['folios' => 15]]);
        $this->assertStringContainsString('1 copies and 1 works kept', $this->run_(['--undo' => true]));
        $this->assertNotNull($copy->fresh());
        $this->assertNotNull(Source::where('code', $this->code)->first());
    }

    public function test_a_work_the_site_lacks_stops_the_run(): void
    {
        $this->volume(1, [['key' => '1:0', 'page' => 1, 'decision' => 'link', 'slug' => 'iuc-no-such', 'copies' => []]]);
        $before = $this->totals();
        $this->assertSame(1, Artisan::call('catalogs:import-union', ['dir' => $this->dir]));
        $this->assertSame($before, $this->totals());
    }

    public function test_the_pages_open(): void
    {
        $this->run_();
        $copy = $this->copy('2.5');
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee('معجم')->assertSee('المدرسة الرضوانیة');
        $this->get(route('works.show', $copy->work))->assertOk()->assertSee('ترتیل القرآن');
    }

    /** A library's own large catalogue (step 14.915): the source is there before and after, and the copies alone take entries. */
    public function test_a_library_catalogue_already_on_the_site(): void
    {
        $spec = json_decode(File::get("$this->dir/source.json"), true) + ['existing' => true];
        File::put("$this->dir/source.json", json_encode($spec));
        $this->assertSame(1, Artisan::call('catalogs:import-union', ['dir' => $this->dir]), 'the source must be there');
        $source = Source::create(['code' => $this->code, 'title' => 'فهرس آزمون', 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'library_id' => $this->old->id, 'volumes_count' => 2]);
        foreach ([1, 2] as $n) {
            DB::table('source_volumes')->insert(['source_id' => $source->id, 'volume_number' => $n, 'title' => "ج $n", 'created_at' => now(), 'updated_at' => now()]);
        }
        $cataloger = \App\Models\Cataloger::create(['name' => 'فهرست‌نگار آزمون', 'slug' => 'iuc-c-' . uniqid()]);
        $first = DB::table('source_volumes')->where('source_id', $source->id)->where('volume_number', 1)->value('id');
        DB::table('catalog_volumes')->insertOrIgnore(['id' => $first, 'title' => 'ج 1', 'volume_number' => 1]);
        DB::table('catalog_volume_cataloger')->insert(['catalog_volume_id' => $first, 'cataloger_id' => $cataloger->id, 'role' => 'cataloger']);
        $copy = fn (int $n, string $mark, array $more = []) => ['key' => (string) $n, 'lib' => $this->old->slug, 'mark' => $mark, 'page' => 9, 'n' => $n, 'entry' => "$n ـ عنوان", 'text' => 'أوله: الحمد لله'] + $more;
        $new = ['key' => '30', 'page' => 9, 'decision' => 'new', 'title' => 'اثر تازه', 'author' => 'مؤلف'];
        $this->volume(1, [
            ['key' => '10', 'page' => 9, 'decision' => 'link', 'slug' => $this->known->slug, 'copies' => [$copy(10, '900', ['twin' => '7']), $copy(11, '901/2', ['other_marks' => [[$this->old->slug, '12 منطق']]])]],
            ['key' => '20', 'page' => 9, 'decision' => 'guess', 'slug' => $this->guessed->slug, 'copies' => [$copy(20, '902')]],
            $new + ['copies' => [$copy(30, '903')]],
        ]);
        $this->volume(2, [$new + ['copies' => [$copy(40, '904')]]]);
        $before = $this->totals();

        $this->assertStringContainsString('volume 2: 0 works made, 1 matched', $this->run_(['--dry-run' => true]));
        $this->run_();
        $this->assertSame($this->twin->id, $this->copy('10')->id, 'the copy held under another number');
        $this->assertSame('7', $this->twin->fresh()->shelfmark);
        $this->assertSame('12 منطق', $this->copy('11')->metadata['other_shelfmarks'][0]['shelfmark']);
        $this->assertSame($this->copy('30')->work_id, $this->copy('40')->work_id, 'one new work for the two volumes');
        $this->assertSame(2, $this->copy('30')->work->manuscripts_count);
        $this->assertSame(0, SourceEntry::where('source_id', $source->id)->where('citable_type', Work::class)->count());
        $entry = SourceEntry::where('source_id', $source->id)->where('citable_id', $this->copy('20')->id)->first();
        $this->assertSame([SourceEntry::STATUS_UNVERIFIED, '20 ـ عنوان', 'أوله: الحمد لله'], [$entry->status, $entry->entry_text, $entry->copy_text]);

        $this->assertSame([$cataloger->id, null], [$entry->cataloger_id, SourceEntry::where('source_id', $source->id)->where('citable_id', $this->copy('40')->id)->value('cataloger_id')],
            'the cataloguer of the volume, where it has one');

        $done = $this->totals();
        $this->assertStringContainsString('0 copies made', $this->run_());
        $this->assertSame($done, $this->totals());
        $this->assertStringContainsString('counted', $this->run_(['--reindex' => true]));

        $this->run_(['--undo' => true]);
        $this->assertSame($before, $this->totals());
        $this->assertNotNull(Source::where('code', $this->code)->first());
        $this->assertSame(['vhmml' => ['record' => 1]], $this->twin->fresh()->metadata);
    }
}
