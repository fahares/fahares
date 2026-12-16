<?php

namespace Tests\Feature;

use App\Console\Commands\LinkNamedAuthorsCommand as Link;
use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * works:link-named-authors (step 14.470, backlog item 179): works whose author is only a name are tied to a person,
 * one made from the entry's dates where the site has none; the people a work's entry names for it (--file).
 */
class LinkNamedAuthorsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir() . '/item179_test_' . uniqid() . '.json';
        file_put_contents($this->file, json_encode(['works' => []]));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function person(string $name, array $attributes = []): Person
    {
        return Person::create($attributes + ['name' => $name, 'normalized_name' => TextNormalizer::normalize($name), 'slug' => 'test-lna-' . uniqid()]);
    }

    private function work(string $title, ?string $author, string $line = ''): Work
    {
        return Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'test-lna-' . uniqid(), 'volume_number' => 1, 'page_start' => 1,
            'author_name' => $author, 'raw_text' => "● {$title} / نحو / عربی tamrīn  {$line}  شرحی است"]);
    }

    private function run179(bool $apply = true)
    {
        return $this->artisan('works:link-named-authors' . ($apply ? ' --apply' : '') . " --file={$this->file}");
    }

    public function test_it_ties_a_full_name_to_its_one_person_and_sends_the_rest_to_review(): void
    {
        $bahrani = $this->person('بحرانی، علی بن عبدالله', ['life_dates_raw' => '- 1319 قمری', 'death_year_hijri' => 1319]);
        $tied = $this->work('شرح آزمایشی', 'بحرانی، علی بن عبدالله', 'بحرانی، علی بن عبدالله، - 1319 قمری');
        $later = $this->person('طوسی، حسن بن علی', ['life_dates_raw' => '- 460 قمری', 'death_year_hijri' => 460]);
        $other = $this->work('رسالۀ آزمایشی دیگر', 'طوسی، حسن بن علی', 'طوسی، حسن بن علی، - 1200 قمری');
        $this->person('محمد باقر');
        $given = $this->work('تحفۀ آزمایشی', 'محمد باقر');
        $this->person('عبدالله');
        $this->person('عبدالله');
        $twins = $this->work('رسالۀ همنام', 'عبدالله');

        $this->run179(false)->expectsOutputToContain('Dry run: nothing written')->assertSuccessful();
        $this->assertNull($tied->fresh()->author_id);

        $review = sys_get_temp_dir() . '/item179_review_' . uniqid() . '.tsv';
        $this->artisan("works:link-named-authors --apply --file={$this->file} --review={$review}")->assertSuccessful();

        $this->assertSame($bahrani->id, $tied->fresh()->author_id);
        $this->assertSame(1, DB::table('work_people')->where(['work_id' => $tied->id, 'person_id' => $bahrani->id, 'role' => 'author'])->count());
        $this->assertTrue((bool) $bahrani->fresh()->is_author);
        foreach ([$other, $given, $twins] as $work) {
            $this->assertNull($work->fresh()->author_id);
        }
        $lines = file_get_contents($review);
        unlink($review);
        $this->assertStringContainsString("dates differ\tطوسی، حسن بن علی", $lines);
        $this->assertStringContainsString("given name only\tمحمد باقر", $lines);
        $this->assertStringContainsString("namesakes\tعبدالله", $lines);

        // undone from the audit log, the work has no author again
        $log = AuditLog::where('auditable_id', $tied->id)->where('auditable_type', Work::class)->where('action', 'verify')->sole();
        $admin = User::create(['name' => 'Admin', 'email' => 'lna-admin@fahares.net', 'password' => 'password123', 'role' => 'admin']);
        $admin->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($admin)->post(route('admin.audit-logs.rollback', $log))->assertRedirect();
        $this->assertNull($tied->fresh()->author_id);
        $this->assertSame(0, DB::table('work_people')->where(['work_id' => $tied->id, 'person_id' => $bahrani->id])->count());
    }

    public function test_it_makes_the_person_the_entry_dates_and_ties_every_spelling_of_the_name(): void
    {
        $line = "ازهری، خالد بن عبدالله، 838 - 905 قمری\nazharī, xāled ebn-e ‘abd-ol-lāh (1435 - 1500)";
        $one = $this->work('تمرین الطلاب', 'ازهری، خالد بن عبدالله', $line);
        $two = $this->work('موصل الطلاب', 'ازهری، خالد بن عبدالله', $line);
        $three = $this->work('رسالۀ درچه‌ای', 'درچه‌ای، باقر', 'درچه‌ای، باقر، ق 14 قمری');
        $four = $this->work('رسالۀ درچه ای', 'درچه ای، باقر', 'درچه ای، باقر، ق 14 قمری');
        $gregorian = $this->work('رمان آزمایشی', 'ورن، ژول', 'ورن، ژول، 1828 - 1905 قمری');
        $bare = $this->work('دیوان آزمایشی', 'شاعر، نامعلوم');

        $this->run179()->assertSuccessful();

        $azhari = Person::where('name', 'ازهری، خالد بن عبدالله')->sole();
        $this->assertSame([838, 905, 'azharī, xāled ebn-e ‘abd-ol-lāh', '838 - 905 قمری'], [$azhari->birth_year_hijri, $azhari->death_year_hijri, $azhari->transliteration, $azhari->life_dates_raw]);
        $this->assertSame([$azhari->id, $azhari->id], [$one->fresh()->author_id, $two->fresh()->author_id]);
        $this->assertSame(2, $azhari->fresh()->works_count);
        $this->assertSame(Link::STEP, AuditLog::where('auditable_type', Person::class)->where('auditable_id', $azhari->id)->where('action', 'create')->sole()->new_values['corpus_fix']);
        $this->assertNotNull($three->fresh()->author_id);
        $this->assertSame($three->fresh()->author_id, $four->fresh()->author_id);
        $this->assertSame(14, (int) Person::find($three->fresh()->author_id)->century_hijri);
        $this->assertNull($gregorian->fresh()->author_id);
        $this->assertNull($bare->fresh()->author_id);
        $this->assertSame(0, Person::where('name', 'ورن، ژول')->count());

        $logs = AuditLog::count();
        $this->run179()->expectsOutputToContain('name only 1')->assertSuccessful();
        $this->assertSame($logs, AuditLog::count());
    }

    public function test_the_entry_people_of_the_file_become_author_translator_or_doubtful_authors(): void
    {
        $estarabadi = $this->person('استرآبادی، محمد مهدی بن محمد نصیر', ['life_dates_raw' => '1100 - 1180 ؟ قمری', 'death_year_hijri' => 1180]);
        $ghaffari = $this->person('غفاری، رضا');
        $dorre = $this->work('دره نادره', null);
        $napoleon = $this->work('تاریخ ناپلئون', null);
        $hidaya = $this->work('الهداية فی النحو', null);
        file_put_contents($this->file, json_encode(['works' => [
            ['work_id' => $dorre->id, 'title' => 'دره نادره', 'role' => 'author', 'people' => [['name' => 'استرآبادی، محمد مهدی بن محمد نصیر', 'dates' => '1100 - 1180 ؟ قمری']]],
            ['work_id' => $napoleon->id, 'title' => 'تاریخ ناپلئون', 'role' => 'translator', 'people' => [['name' => 'غفاری ، رضا', 'dates' => 'ق 13 قمری']]],
            ['work_id' => $hidaya->id, 'title' => 'الهداية فی النحو', 'role' => 'doubtful_authors', 'people' => [
                ['name' => 'زبیری، زبیر بن احمد', 'dates' => '- 317 قمری'], ['name' => 'غزنوی، عبدالجلیل بن فیروز', 'dates' => '']]],
            ['work_id' => 999999, 'title' => 'اثری که نیست', 'role' => 'author', 'people' => [['name' => 'کسی، کس', 'dates' => '- 500 قمری']]],
        ]], JSON_UNESCAPED_UNICODE));

        $this->run179()->expectsOutputToContain('file: missing')->assertSuccessful();

        $this->assertSame($estarabadi->id, $dorre->fresh()->author_id);
        $this->assertSame(1, DB::table('work_people')->where(['work_id' => $napoleon->id, 'person_id' => $ghaffari->id, 'role' => 'translator'])->count());
        $rows = DB::table('work_people')->where('work_id', $hidaya->id)->where('role', 'author')->orderBy('position')->get();
        $this->assertNull($hidaya->fresh()->author_id);
        $this->assertSame(['doubtful', 'doubtful'], $rows->pluck('certainty')->all());
        $this->assertSame('یکی از چند انتساب', $rows->first()->hedge_raw);
        $this->assertSame(317, (int) Person::find($rows->first()->person_id)->death_year_hijri);
        $this->assertSame([null, 'غزنوی، عبدالجلیل بن فیروز'], [$rows->last()->person_id, $rows->last()->name]);
        $this->get(route('works.show', $hidaya))->assertOk()->assertSee('یکی از چند انتساب');

        $logs = AuditLog::count();
        $this->run179()->expectsOutputToContain('file: already 4')->assertSuccessful();
        $this->assertSame($logs, AuditLog::count());
    }

    public function test_the_reviewed_cases_fix_a_person_tie_works_and_make_people(): void
    {
        $razi = $this->person('رازی، محمد بن علی', ['life_dates_raw' => 'ق 14 قمری', 'death_year_gregorian' => 1931]);
        $answer = $this->work('جواب سؤال', 'رازی، محمد بن علی', 'رازی، محمد بن علی، ق8 قمری');
        $galen = $this->person('جالینوس');
        $sina = $this->work('الصناعة الصغيرة', 'جالینوس');
        $taken = $this->work('اثر دارای پدیدآور', 'جالینوس');
        $taken->update(['author_name' => 'دیگری']);
        $verne = $this->work('سیاحت تحت البحر', 'ورن، ژول', 'ورن، ژول، 1828 - 1905 قمری');
        file_put_contents($this->file, json_encode([
            'person_fixes' => [['person_id' => $razi->id, 'person_name' => 'رازی، محمد بن علی', 'life_dates_raw' => ['ق 14 قمری', 'ق8 قمری'], 'death_year_gregorian' => null]],
            'links' => [['name' => 'رازی، محمد بن علی', 'work_ids' => [$answer->id], 'person_id' => $razi->id, 'person_name' => 'رازی، محمد بن علی'],
                ['name' => 'جالینوس', 'work_ids' => [$sina->id, $taken->id], 'person_id' => $galen->id, 'person_name' => 'جالینوس']],
            'new' => [['name' => 'ورن، ژول', 'work_ids' => [$verne->id], 'life_dates_raw' => '1828 - 1905 میلادی', 'death_year_gregorian' => 1905, 'century_hijri' => 14]],
        ], JSON_UNESCAPED_UNICODE));

        $this->run179(false)->assertSuccessful();
        $this->assertSame('ق 14 قمری', $razi->fresh()->life_dates_raw);

        $this->run179()->assertSuccessful();

        $razi->refresh();
        $this->assertSame(['ق8 قمری', 8, null], [$razi->life_dates_raw, (int) $razi->century_hijri, $razi->death_year_gregorian]);
        $this->assertSame($razi->id, $answer->fresh()->author_id);
        $this->assertSame($galen->id, $sina->fresh()->author_id);
        $this->assertNull($taken->fresh()->author_id, 'a work whose author name changed since the review is left');
        $jules = Person::where('name', 'ورن، ژول')->sole();
        $this->assertSame([14, 1905, $jules->id], [(int) $jules->century_hijri, (int) $jules->death_year_gregorian, $verne->fresh()->author_id]);

        $logs = AuditLog::count();
        $this->run179()->expectsOutputToContain('reviewed: already 1')->assertSuccessful();
        $this->assertSame($logs, AuditLog::count());
    }

    public function test_a_work_whose_author_a_reviewer_set_or_cleared_is_left_alone(): void
    {
        // step 14.679: the run of 28 Nov 2026 gave work 26711 back the author step 14.341 had cleared
        $kalhor = $this->person('کلهر، محمد رضا بن محمد رحیم', ['life_dates_raw' => '1245 - 1310 قمری', 'death_year_hijri' => 1310]);
        $cleared = $this->work('خوشنویسی', null);
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $cleared->id, 'action' => 'verify',
            'old_values' => ['author_id' => $kalhor->id, 'author_name' => $kalhor->name], 'new_values' => ['author_id' => null, 'author_name' => null, 'direct_edit' => true]]);
        $named = $this->work('سیاه‌مشق آزمایشی', 'کلهر، محمد رضا بن محمد رحیم', 'کلهر، محمد رضا بن محمد رحیم، 1245 - 1310 قمری');
        AuditLog::create(['user_id' => User::factory()->create()->id, 'auditable_type' => Work::class, 'auditable_id' => $named->id, 'action' => 'verify',
            'old_values' => ['author_name' => null], 'new_values' => ['author_name' => 'کلهر، محمد رضا بن محمد رحیم', 'suggestion_id' => 1]]);
        $open = $this->work('قطعۀ آزمایشی', 'کلهر، محمد رضا بن محمد رحیم', 'کلهر، محمد رضا بن محمد رحیم، 1245 - 1310 قمری');
        file_put_contents($this->file, json_encode(['works' => [
            ['work_id' => $cleared->id, 'title' => 'خوشنویسی', 'role' => 'author', 'people' => [['name' => 'کلهر، محمد رضا بن محمد رحیم', 'dates' => '1245-1310 قمری']]],
        ]], JSON_UNESCAPED_UNICODE));

        $this->run179()->expectsOutputToContain('reviewed author kept 2')->assertSuccessful();

        $this->assertNull($cleared->fresh()->author_id);
        $this->assertNull($cleared->fresh()->author_name);
        $this->assertNull($named->fresh()->author_id);
        $this->assertSame($kalhor->id, $open->fresh()->author_id);
    }
}
