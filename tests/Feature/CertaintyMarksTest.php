<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Support\Certainty;
use App\Support\Seo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The certainty of scribes and places, and the marks of doubt on public pages (backlog item 18, step 14.766). */
class CertaintyMarksTest extends TestCase
{
    use DatabaseTransactions;

    private Work $work;

    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $this->work = Work::create(['primary_title' => 'اثر آزمایشی قطعیت', 'clean_title' => 'اثر آزمایشی قطعیت', 'slug' => 'certainty-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $this->library = Library::create(['name' => 'کتابخانۀ آزمایشی قطعیت', 'city' => 'تهران', 'slug' => 'certainty-lib-' . uniqid()]);
    }

    private function copy(array $columns = []): Manuscript
    {
        return Manuscript::create($columns + ['work_id' => $this->work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $this->library->id, 'library' => $this->library->name, 'city' => 'تهران', 'shelfmark' => 'ق' . uniqid()]);
    }

    private function person(string $name, array $columns = []): Person
    {
        return Person::create($columns + ['name' => $name, 'normalized_name' => $name, 'slug' => 'certainty-' . md5($name . uniqid())]);
    }

    public function test_the_hedge_of_a_name_a_place_and_a_note()
    {
        $this->assertSame(['محمد بن شیخ علی', 'محتملاً'], Certainty::splitName('محتملاً محمد بن شیخ علی'));
        $this->assertSame(['فلان', 'به احتمال قوی'], Certainty::splitName('به احتمال قوی فلان'));
        // a doubt about reading the name stays in it; a word alone is no name
        $this->assertSame(['ابن احمد (الحسین؟) سمکانی', null], Certainty::splitName('ابن احمد (الحسین؟) سمکانی'));
        $this->assertSame(['نجاری (؟)', null], Certainty::splitName('نجاری (؟)'));
        $this->assertSame(['گویا', null], Certainty::splitName('گویا'));

        $this->assertSame('؟', Certainty::placeHedge('هرر، اتیوپی (؟)'));
        $this->assertSame('احتمالا', Certainty::placeHedge('تهران (احتمالا)'));
        $this->assertSame('محتملاً', Certainty::placeHedge('محتملاً اصفهان'));
        $this->assertNull(Certainty::placeHedge('اصفهان'));

        $this->assertSame('گویا', Certainty::onlyHedge('گویا'));
        $this->assertSame('احتمالاً', Certainty::onlyHedge('(احتمالاً)'));
        $this->assertNull(Certainty::onlyHedge('گویا خوانساری'));
    }

    public function test_saving_moves_the_hedge_word_to_the_certainty_columns()
    {
        $copy = $this->copy(['scribe_name' => 'محتملاً محمد سعید آزمایشی', 'copy_place' => 'ترکیه (؟)']);
        $this->assertSame(['محمد سعید آزمایشی', 'محتملاً', 'probable'], [$copy->scribe_name, $copy->scribe_hedge_raw, $copy->scribe_certainty]);
        $this->assertSame(['ترکیه (؟)', '؟', 'doubtful'], [$copy->copy_place, $copy->copy_place_hedge_raw, $copy->copy_place_certainty]);

        $row = ManuscriptPerson::create(['manuscript_id' => $copy->id, 'role' => 'scribe', 'name' => 'علی آزمایشی', 'note' => 'گویا', 'position' => 1]);
        $this->assertSame(['علی آزمایشی', null, 'گویا', 'probable'], [$row->name, $row->note, $row->hedge_raw, $row->certainty]);
    }

    public function test_the_command_splits_what_was_saved_before()
    {
        $scribe = $this->person('محمد سعید آزمایشی قطعیت');
        $copy = $this->copy();
        DB::table('manuscripts')->where('id', $copy->id)->update(['scribe_name' => 'محتملاً محمد سعید آزمایشی قطعیت', 'scribe_id' => $scribe->id, 'copy_place' => 'شاید تهران']);
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'person_id' => $scribe->id, 'role' => 'scribe', 'position' => 0]);
        $other = DB::table('manuscript_people')->insertGetId(['manuscript_id' => $copy->id, 'role' => 'scribe', 'name' => 'کاتب دوم آزمایشی', 'note' => 'احتمالاً', 'position' => 1]);

        $this->artisan('fahares:split-scribe-hedges', ['--apply' => true])->assertSuccessful();

        $copy = $copy->fresh();
        $this->assertSame(['محمد سعید آزمایشی قطعیت', 'محتملاً', 'probable'], [$copy->scribe_name, $copy->scribe_hedge_raw, $copy->scribe_certainty]);
        $this->assertSame(['شاید تهران', 'doubtful'], [$copy->copy_place, $copy->copy_place_certainty]);
        $this->assertSame('probable', DB::table('manuscript_people')->where('manuscript_id', $copy->id)->where('person_id', $scribe->id)->value('certainty'));
        $this->assertSame(['احتمالاً', null], array_values((array) DB::table('manuscript_people')->where('id', $other)->first(['hedge_raw', 'note'])));
        $this->assertTrue(\App\Models\AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $copy->id)->where('action', 'corpus_update')->exists());

        // the person's page lists the copy with the doubt
        $this->get(route('people.show', $scribe))->assertOk()->assertSee('کاتب بودن او با تردید')->assertSee('data-certainty="probable"', false);
    }

    public function test_a_doubtful_author_is_marked_on_his_page_and_not_declared_to_search_engines()
    {
        $author = $this->person('مؤلف مشکوک آزمایشی', ['life_dates_raw' => '- 1050؟', 'death_year_hijri' => 1050, 'death_year_gregorian' => 1640]);
        $this->work->update(['author_id' => $author->id, 'author_name' => $author->name]);
        WorkPerson::create(['work_id' => $this->work->id, 'person_id' => $author->id, 'role' => WorkPerson::AUTHOR, 'certainty' => 'doubtful', 'hedge_raw' => '؟', 'position' => 0]);

        $this->assertSame(['doubtful', '؟'], [$author->death_certainty, $author->death_hedge_raw]);
        $this->get(route('people.show', $author))->assertOk()->assertSee('انتساب با تردید')->assertSee('data-certainty="doubtful"', false);
        $this->assertSame('د. ۱۰۵۰؟ ق', $author->fresh()->life_span);

        $this->assertArrayNotHasKey('author', Seo::workSchema($this->work->fresh()));
        $this->assertArrayNotHasKey('deathDate', Seo::personSchema($author->fresh()));
        $copy = $this->copy(['scribe_name' => 'گویا کاتب آزمایشی']);
        $this->assertArrayNotHasKey('creator', Seo::manuscriptSchema($copy->fresh()));

        // a certain one is declared as before
        DB::table('work_people')->where('work_id', $this->work->id)->update(['certainty' => null, 'hedge_raw' => null]);
        $this->assertArrayHasKey('author', Seo::workSchema($this->work->fresh()));
    }

    public function test_the_mark_reads_the_page_language()
    {
        $this->assertSame('', Certainty::mark(null));
        $this->assertSame('', Certainty::mark('certain'));
        $this->assertStringContainsString('(محتملاً)', Certainty::mark('probable', 'محتملاً'));
        $this->assertStringContainsString('(؟)', Certainty::mark('doubtful'));
        app()->setLocale('ar');
        $this->assertStringContainsString('(على الاحتمال)', $mark = Certainty::mark('probable', 'گویا'));
        $this->assertStringContainsString('(گویا)', $mark);
        $this->assertStringContainsString('(مشكوك فيه)', Certainty::mark('doubtful', '؟'));
        app()->setLocale(config('locales.default'));
    }
}
