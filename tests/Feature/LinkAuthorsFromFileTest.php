<?php

namespace Tests\Feature;

use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use App\Suggestions\HeldIndexEngine;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\EngineManager;
use Tests\TestCase;

/** works:link-authors-from-file (step 14.943): the authors of the Iraqi mu'jam's works, from a judged file. */
class LinkAuthorsFromFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/link_authors_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    private function person(string $name, array $attributes = []): Person
    {
        return Person::create($attributes + ['name' => $name, 'normalized_name' => TextNormalizer::normalize($name), 'slug' => 'test-laf-' . uniqid()]);
    }

    private function work(string $title, ?string $author, array $attributes = []): Work
    {
        return Work::create($attributes + ['primary_title' => $title, 'clean_title' => $title, 'slug' => 'test-laf-' . uniqid(), 'author_name' => $author]);
    }

    private function link(array $data, string $options = '')
    {
        file_put_contents($this->dir . '/data.json', json_encode(['fix' => 'step 14.943 test'] + $data));

        return $this->artisan("works:link-authors-from-file --data={$this->dir}/data.json --backup={$this->dir}/backup.jsonl {$options}");
    }

    private function newMan(array $works): array
    {
        return ['name' => 'آزمونی، جرجیس بن آزمون', 'name_ar' => 'الآزموني، جرجيس بن آزمون', 'aliases' => ['جرجیس آزمونی'], 'life' => '1160 - 1235 قمری',
            'birth' => 1160, 'death' => 1235, 'century' => 13, 'works' => $works];
    }

    public function test_it_ties_works_makes_the_new_person_and_undoes_both(): void
    {
        $known = $this->person('آزموده، ابراهیم بن علی', ['death_year_hijri' => 900]);
        $a = $this->work('رسالۀ یکم آزمون', 'الآزموده، إبراهیم بن علی');
        $row = DB::table('work_people')->insertGetId(['work_id' => $a->id, 'name' => 'الآزموده، إبراهیم بن علی', 'role' => 'author', 'position' => 0]);
        $b = $this->work('رسالۀ دوم آزمون', 'الآزمونی، جرجیس بن آزمون');
        $c = $this->work('رسالۀ سوم آزمون', 'الآزمونی، جرجیس');
        $data = ['links' => [['person_id' => $known->id, 'person_name' => $known->name, 'works' => [[$a->id, $a->author_name]]]],
            'people' => [$this->newMan([[$b->id, $b->author_name], [$c->id, $c->author_name, 'منسوب به']])]];

        $this->link($data)->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertNull($a->fresh()->author_id);
        $this->assertFalse(Person::where('name', 'آزمونی، جرجیس بن آزمون')->exists());

        $this->link($data, '--apply')->assertSuccessful();
        $new = Person::where('name', 'آزمونی، جرجیس بن آزمون')->sole();
        $this->assertSame([$known->id, $new->id, $new->id], [$a->fresh()->author_id, $b->fresh()->author_id, $c->fresh()->author_id]);
        $this->assertSame('الآزمونی، جرجیس', $c->fresh()->author_name, 'the catalogue\'s own wording stays');
        $this->assertSame([1235, 1160, 13, '1160 - 1235 قمری', 2, true, 'الآزموني، جرجيس بن آزمون', ['جرجیس آزمونی']],
            [$new->death_year_hijri, $new->birth_year_hijri, $new->century_hijri, $new->life_dates_raw, $new->works_count, $new->is_author, $new->name_ar, $new->aliases]);
        $this->assertSame([1235, 1235], [$new->death_from, $new->death_to]);
        $this->assertSame(1, $known->fresh()->works_count);
        $this->assertSame([[null, null], ['doubtful', 'منسوب به']], array_map(fn ($w) => array_values((array) DB::table('work_people')
            ->where(['work_id' => $w->id, 'person_id' => $new->id])->first(['certainty', 'hedge_raw'])), [$b, $c]));
        $this->assertFalse(DB::table('work_people')->where('id', $row)->exists(), 'the bare name gives way to the person');

        copy($this->dir . '/backup.jsonl', $this->dir . '/first.jsonl');
        $logs = AuditLog::count();
        $this->link($data, '--apply')->assertSuccessful();
        $this->assertSame([$logs, 1], [AuditLog::count(), Person::where('name', $new->name)->count()], 'a second run changes nothing');

        $this->artisan("works:link-authors-from-file --revert={$this->dir}/first.jsonl")->assertSuccessful();
        $this->assertSame([null, null, null], [$a->fresh()->author_id, $b->fresh()->author_id, $c->fresh()->author_id]);
        $this->assertSame('الآزموده، إبراهیم بن علی', $a->fresh()->author_name);
        $this->assertTrue(DB::table('work_people')->where('id', $row)->whereNull('person_id')->exists());
        $this->assertNull(Person::find($new->id));
        $this->assertSame(0, $known->fresh()->works_count);
        $this->assertSame(0, AuditLog::where('new_values', 'like', '%step 14.943 test%')->count());
    }

    public function test_a_reviewed_a_changed_and_a_taken_work_are_left_alone(): void
    {
        $known = $this->person('آزموده، ابراهیم بن علی');
        $other = $this->person('دیگری، حسن بن آزمون');
        $reviewed = $this->work('رسالۀ بازبینی‌شده', 'الآزموده');
        AuditLog::create(['user_id' => User::factory()->create()->id, 'auditable_type' => Work::class, 'auditable_id' => $reviewed->id, 'action' => 'verify',
            'old_values' => ['author_id' => $known->id], 'new_values' => ['author_id' => null, 'suggestion_id' => 5]]);
        $changed = $this->work('رسالۀ دیگرگون', 'نامی دیگر');
        $taken = $this->work('رسالۀ گرفته', 'الآزموده', ['author_id' => $other->id]);
        $renamed = $this->work('رسالۀ شخص دیگرنام', 'الآزموده');

        $this->link(['links' => [['person_id' => $known->id, 'person_name' => $known->name, 'works' => [[$reviewed->id, 'الآزموده'], [$changed->id, 'الآزموده'], [$taken->id, 'الآزموده']]],
            ['person_id' => $other->id, 'person_name' => 'نام پیشین', 'works' => [[$renamed->id, 'الآزموده']]]]], '--apply')
            ->expectsOutputToContain('reviewed author kept')->assertSuccessful();

        $this->assertSame([null, null, $other->id, null], array_map(fn ($w) => $w->fresh()->author_id, [$reviewed, $changed, $taken, $renamed]));
    }

    public function test_a_merged_work_is_followed_and_a_namesake_of_the_same_life_is_not_made_again(): void
    {
        $known = $this->person('آزموده، ابراهیم بن علی');
        $kept = $this->work('رسالۀ ماندنی', 'الآزموده');
        DB::table('entity_redirects')->insert(['entity_type' => 'works', 'source_id' => 99999901, 'target_id' => $kept->id]);
        $this->person('آزمونی، جرجیس بن آزمون', ['death_year_hijri' => 1236]);
        $b = $this->work('رسالۀ دوم آزمون', 'الآزمونی');

        $this->link(['links' => [['person_id' => $known->id, 'person_name' => $known->name, 'works' => [[99999901, 'الآزموده']]]],
            'people' => [$this->newMan([[$b->id, 'الآزمونی']])]], '--apply')
            ->expectsOutputToContain('is on the site')->assertSuccessful();

        $this->assertSame($known->id, $kept->fresh()->author_id);
        $this->assertNull($b->fresh()->author_id);
        $this->assertSame(1, Person::where('name', 'آزمونی، جرجیس بن آزمون')->count());
    }

    public function test_the_index_gets_the_final_state_of_each_record_once(): void
    {
        $sent = [];
        app(EngineManager::class)->extend('laf-spy', function () use (&$sent) {
            return new class($sent) extends \Laravel\Scout\Engines\NullEngine
            {
                public function __construct(private array &$sent) {}

                public function update($models)
                {
                    foreach ($models as $m) {
                        $this->sent[] = [class_basename($m), $m->id, $m instanceof Person ? $m->toSearchableArray()['works_count'] : $m->author_id];
                    }
                }
            };
        });
        $known = $this->person('آزموده، ابراهیم بن علی');
        $works = array_map(fn ($i) => $this->work("رسالۀ {$i} آزمون", 'الآزموده'), [1, 2, 3]);
        config(['scout.driver' => 'laf-spy']);

        $this->link(['links' => [['person_id' => $known->id, 'person_name' => $known->name, 'works' => array_map(fn ($w) => [$w->id, 'الآزموده'], $works)]]], '--apply')->assertSuccessful();

        $this->assertSame([['Person', $known->id, 3]], array_values(array_filter($sent, fn ($s) => $s[0] === 'Person')));
        $this->assertCount(3, array_filter($sent, fn ($s) => $s[0] === 'Work' && $s[2] === $known->id));
        $this->assertNotInstanceOf(HeldIndexEngine::class, app(EngineManager::class)->engine());
    }

    public function test_the_data_file_names_every_work_once_and_dates_every_new_person(): void
    {
        $data = json_decode(file_get_contents(base_path('database/data/iraq_work_authors.json')), true, flags: JSON_THROW_ON_ERROR);
        $works = collect([...$data['links'], ...$data['people']])->flatMap(fn ($r) => $r['works']);
        $this->assertSame($works->count(), $works->pluck(0)->unique()->count());
        $this->assertSame([], $works->filter(fn ($w) => $w[0] < 95522 || $w[0] > 114152 || trim($w[1]) === '')->values()->all());
        $this->assertSame([], collect($data['people'])->filter(fn ($p) => trim($p['name']) === '' || trim($p['life']) === '' || empty($p['century'])
            || (isset($p['birth'], $p['death']) && $p['birth'] >= $p['death']) || preg_match('/[كيىة\d]/u', $p['name']))->pluck('name')->all());
        $this->assertSame([], collect($data['people'])->map(fn ($p) => $p['name'] . '|' . $p['life'])->duplicates()->values()->all());
        $this->assertSame([], collect($data['links'])->pluck('person_id')->duplicates()->values()->all());
    }
}
