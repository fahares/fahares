<?php

namespace Tests\Feature;

use App\Console\Commands\SplitQuranTranslationsCommand as Split;
use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Language;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Suggestions\RecordMerger;
use App\Suggestions\RecordRelations;
use App\Suggestions\RecordRemover;
use App\Suggestions\RecordSplitter;
use Tests\TestCase;

/**
 * works:split-quran-translations (step 14.461, backlog item 130) and the copy's relation with another work it may be
 * of, «احتمالاً نسخه‌ای است از» (manuscript_work_relations, step 14.460).
 */
class SplitQuranTranslationsTest extends TestCase
{
    private Work $source;

    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => TextNormalizer::normalize($name), 'slug' => 'test-qt-' . uniqid()]);
    }

    private function work(string $title, ?Person $author = null, array $attributes = []): Work
    {
        return Work::create($attributes + ['primary_title' => $title, 'clean_title' => $title, 'slug' => 'test-qt-' . uniqid(),
            'author_id' => $author?->id, 'author_name' => $author?->name, 'volume_number' => 8, 'page_start' => 1]);
    }

    private function copy(Work $work, string $library, string $shelfmark): Manuscript
    {
        return Manuscript::create(['work_id' => $work->id, 'library' => $library, 'shelfmark' => $shelfmark, 'volume_number' => 25, 'page_start' => 15,
            'raw_text' => "{$library}؛ شماره نسخه: {$shelfmark}"]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['فارسی', 'عربی', 'اردو'] as $i => $name) {
            Language::firstOrCreate(['name' => $name], ['slug' => 'test-qt-lang-' . $i]);
        }
        $this->source = $this->work(Split::SOURCE_TITLE, null, ['volume_number' => 25, 'page_start' => 15]);
        $this->source->languages()->sync(Language::whereIn('name', ['فارسی', 'عربی'])->pluck('id'));
        foreach (Split::SPLITS as $plan) {
            foreach ($plan['copies'] as [$library, $shelfmark]) {
                $this->copy($this->source, $library, $shelfmark);
            }
        }
        foreach (Split::MOVES as [[$library, $shelfmark]]) {
            $this->copy($this->source, $library, $shelfmark);
        }
        $this->copy($this->source, 'طبسی', '44');
        $this->copy($this->source, 'ملی', '9999');

        $this->person('مازندرانی، محمد هادی بن محمد صالح');
        $this->work('فتح الرحمان بترجمة القرآن', $this->person('شاه ولی الله، احمد بن عبدالرحیم'));
        $this->work('القرآن الکریم');
        $tajalli = $this->work('تفسیر سلیمانی', $this->person('تجلی شیرازی، علیرضا بن حسین'));
        $this->copy($tajalli, 'مجلس', '15489/2');
        $this->copy($this->work('قرآن کریم (ترجمه و تفسیر)'), 'مهدوی', '602');
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->artisan('works:split-quran-translations')->expectsOutputToContain('Dry run: nothing written')->assertSuccessful();

        $this->assertSame(15, Manuscript::where('work_id', $this->source->id)->count());
        $this->assertSame(Split::SOURCE_TITLE, $this->source->fresh()->primary_title);
        $this->assertSame(0, AuditLog::count());
        $this->assertSame(0, Person::where('name', 'همدانی، علی اصغر')->count());
    }

    public function test_it_splits_moves_merges_relates_and_retitles_and_runs_again(): void
    {
        $this->artisan('works:split-quran-translations --apply')->assertSuccessful();

        $source = $this->source->fresh();
        $this->assertSame(Split::REMAINDER_TITLE, $source->primary_title);
        $this->assertContains(['title' => Split::SOURCE_TITLE], $source->alternative_titles);
        // what stays: Tabasi 44 and the copy no plan names
        $this->assertEqualsCanonicalizing(['44', '9999'], Manuscript::where('work_id', $source->id)->pluck('shelfmark')->all());
        $this->assertSame(2, $source->manuscripts_count);

        $mazandarani = Work::where('author_id', Person::where('name', 'مازندرانی، محمد هادی بن محمد صالح')->value('id'))->sole();
        $this->assertSame('قرآن کریم (مترجم)', $mazandarani->primary_title);
        $this->assertSame(['2769'], $mazandarani->manuscripts()->pluck('shelfmark')->all());
        $this->assertEqualsCanonicalizing(['فارسی', 'عربی'], $mazandarani->languages()->pluck('name')->all());

        $hamadani = Person::where('name', 'همدانی، علی اصغر')->sole();
        $this->assertSame(['12174'], Work::where('author_id', $hamadani->id)->sole()->manuscripts()->pluck('shelfmark')->all());
        $this->assertTrue((bool) $hamadani->fresh()->is_author);

        $urdu = Work::where('primary_title', 'قرآن کریم (مترجم به اردو)')->sole();
        $this->assertNull($urdu->author_id);
        $this->assertSame(4, $urdu->manuscripts()->count());
        $this->assertEqualsCanonicalizing(['عربی', 'اردو'], $urdu->languages()->pluck('name')->all());

        $this->assertSame(['3378'], Work::where('primary_title', 'فتح الرحمان بترجمة القرآن')->sole()->manuscripts()->pluck('shelfmark')->all());
        $this->assertEqualsCanonicalizing(['10950', '12'], Work::where('primary_title', 'القرآن الکریم')->sole()->manuscripts()->pluck('shelfmark')->all());
        // the Mahdavi copy's work folded into «تفسیر سلیمانی», behind a redirect
        $tajalli = Work::where('primary_title', 'تفسیر سلیمانی')->sole();
        $this->assertEqualsCanonicalizing(['15489/2', '602', '6026', '5570'], $tajalli->manuscripts()->pluck('shelfmark')->all());
        $this->assertSame(0, Work::where('primary_title', 'قرآن کریم (ترجمه و تفسیر)')->count());

        // Tabasi 44 points at Mazandarani's translation, on both pages
        $tabasi = Manuscript::where('shelfmark', '44')->sole();
        $this->assertSame([$mazandarani->id], RecordRelations::for($tabasi)->get('احتمالاً نسخه‌ای است از')->map(fn ($i) => $i['record']->id)->all());
        $this->assertSame([$tabasi->id], RecordRelations::for($mazandarani)->get('نسخه‌هایی که احتمالاً از این اثرند')->map(fn ($i) => $i['record']->id)->all());
        $this->get(route('manuscripts.show', $tabasi))->assertOk()->assertSee('احتمالاً نسخه‌ای است از')->assertSee('رابطه با نسخه‌ها و آثار دیگر');
        $this->get(route('works.show', $mazandarani))->assertOk()->assertSee('نسخه‌هایی که احتمالاً از این اثرند')->assertSee('دانسته نیست آیا ترجمه حاضر');

        // a second run finds every piece done
        $logs = AuditLog::count();
        $this->artisan('works:split-quran-translations --apply')->expectsOutputToContain('already 16')->assertSuccessful();
        $this->assertSame($logs, AuditLog::count());
        $this->assertSame(1, Work::where('primary_title', 'قرآن کریم (مترجم به اردو)')->count());
    }

    public function test_a_split_comes_undone_and_a_later_run_makes_it_again(): void
    {
        $this->artisan('works:split-quran-translations --apply')->assertSuccessful();
        $log = AuditLog::where('action', 'split')->get()->first(fn ($l) => $l->new_values['split_group'] === 'urdu');

        app(RecordSplitter::class)->undo(Work::class, $log->auditable_id, $log->old_values);
        $log->delete();
        $this->assertSame(6, Manuscript::where('work_id', $this->source->id)->count());

        $this->artisan('works:split-quran-translations --apply')->expectsOutputToContain('split 1')->assertSuccessful();
        $this->assertSame(4, Work::where('primary_title', 'قرآن کریم (مترجم به اردو)')->sole()->manuscripts()->count());
    }

    public function test_the_relation_follows_a_merged_copy_and_comes_back_with_a_removed_one(): void
    {
        $work = $this->work('اثر دیگر');
        $copy = Manuscript::where('shelfmark', '44')->sole();
        RecordRelations::addCross($copy, $work, 'possibly_of', 'یادداشت');
        $this->assertNull(RecordRelations::addCross($copy, $work, 'possibly_of', null), 'a second time adds nothing');

        // merged into another copy: the row goes with it, and back on undo
        $kept = Manuscript::where('shelfmark', '9999')->sole();
        $merger = app(RecordMerger::class);
        $old = $merger->mergeManuscript($copy, $kept);
        $this->assertSame([$kept->id], RecordRelations::for($work)->first()->map(fn ($i) => $i['record']->id)->all());
        $merger->undoManuscriptMerge($kept->fresh(), $old);
        $this->assertSame([$copy->id], RecordRelations::for($work)->first()->map(fn ($i) => $i['record']->id)->all());

        // removed: the row comes back with the copy
        $remover = app(RecordRemover::class);
        $removed = $remover->remove(Manuscript::find($copy->id));
        $this->assertSame(0, \DB::table('manuscript_work_relations')->count());
        $remover->undo(Manuscript::class, $removed);
        $this->assertSame(1, \DB::table('manuscript_work_relations')->where(['manuscript_id' => $copy->id, 'work_id' => $work->id])->count());

        // moved to that work: its own copy, no longer «possibly» one
        $merger->moveManuscript(Manuscript::find($copy->id), $work);
        $this->assertTrue(RecordRelations::for($work)->isEmpty());
    }
}
