<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** fahares:merge-azhar-duplicates: the works the Azhar import entered twice go into one, and come back. */
class AzharDuplicatesTest extends TestCase
{
    private Library $library;

    private string $data;

    private string $backup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::create(['name' => 'مکتبة الأزهر', 'city' => 'قاهره', 'slug' => 'azhar-dups-' . uniqid()]);
        $this->data = storage_path('framework/testing/azhar-dups-' . uniqid() . '.json');
        $this->backup = $this->data . 'l';
        @mkdir(dirname($this->data), 0775, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->data);
        @unlink($this->backup);
        parent::tearDown();
    }

    private function work(string $title, string $shelfmark): Work
    {
        $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'azhar-dups-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        Manuscript::create(['work_id' => $work->id, 'library_id' => $this->library->id, 'library' => $this->library->name, 'city' => 'قاهره',
            'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1]);

        return $work;
    }

    private function pair(Work $keep, Work $remove, array $more = []): array
    {
        return ['keep' => $keep->id, 'remove' => $remove->id, 'keep_title' => $keep->primary_title, 'remove_title' => $remove->primary_title] + $more;
    }

    private function merge(array $pairs, array $options = []): void
    {
        file_put_contents($this->data, json_encode(['merges' => $pairs]));
        $this->artisan('fahares:merge-azhar-duplicates', ['--data' => $this->data, '--backup' => $this->backup] + $options)->assertSuccessful();
    }

    public function test_two_duplicates_go_into_one_work_and_come_back()
    {
        $keep = $this->work('مسائل نحویة', '10');
        $one = $this->work('مسائل بأجوبتها', '11');
        $two = $this->work('أسئلة في النحو', '12');
        $pairs = [$this->pair($keep, $one), $this->pair($keep, $two)];

        $this->merge($pairs);
        $this->assertNotNull($one->fresh(), 'a dry run changes nothing');

        $this->merge($pairs, ['--apply' => true]);
        $this->assertNull($one->fresh());
        $this->assertNull($two->fresh());
        $this->assertSame(3, $keep->manuscripts()->count());
        $this->assertSame(['مسائل بأجوبتها', 'أسئلة في النحو'], array_column($keep->fresh()->alternative_titles, 'title'));
        $this->assertSame($keep->id, (int) DB::table('entity_redirects')->where(['entity_type' => 'works', 'source_id' => $one->id])->value('target_id'));

        $first = $this->backup . '1';
        rename($this->backup, $first);
        $this->merge($pairs, ['--apply' => true]);
        $this->assertSame(2, AuditLog::where('auditable_type', Work::class)->where('auditable_id', $keep->id)->where('action', 'merge')->count(), 'a second run finds nothing to do');

        $this->artisan('fahares:merge-azhar-duplicates', ['--revert' => $first])->assertSuccessful();
        unlink($first);
        $this->assertSame('مسائل بأجوبتها', $one->fresh()->primary_title);
        $this->assertSame([1, 1, 1], [$keep->manuscripts()->count(), $one->manuscripts()->count(), $two->manuscripts()->count()]);
        $this->assertEmpty($keep->fresh()->alternative_titles);
        $this->assertFalse(DB::table('entity_redirects')->where('entity_type', 'works')->whereIn('source_id', [$one->id, $two->id])->exists());
    }

    public function test_the_author_link_moves_and_a_spelling_makes_no_reading()
    {
        $person = Person::create(['name' => 'سیوطی، عبدالرحمن', 'normalized_name' => 'سیوطی، عبدالرحمن', 'slug' => 'azhar-dups-' . uniqid()]);
        $keep = $this->work('الغرر', '30');
        $keep->update(['author_name' => 'السیوطی', 'transliteration' => null]);
        DB::table('work_people')->insert(['work_id' => $keep->id, 'person_id' => null, 'name' => 'السیوطی', 'role' => 'author', 'position' => 0]);
        $before = DB::table('work_people')->where('work_id', $keep->id)->get();
        $one = $this->work('غرر الفوائد', '31');
        $one->update(['author_id' => $person->id, 'author_name' => 'السیوطی، جلال الدین، ت. 911 هـ', 'transliteration' => 'ghurar']);
        $other = $this->work('الغرر الأخری', '32');
        $other->update(['author_name' => 'ابن الجوزی']);

        $this->merge([$this->pair($keep, $one), $this->pair($keep, $other, ['author_differs' => true])], ['--apply' => true]);
        $kept = $keep->fresh();
        $this->assertSame([$person->id, 'السیوطی', null], [$kept->author_id, $kept->author_name, $kept->transliteration]);
        $this->assertSame(1, $person->fresh()->works_count);
        $readings = fn () => FieldSuggestion::where('suggestable_type', Work::class)->where('suggestable_id', $keep->id)->pluck('suggested_value')->all();
        $this->assertSame(['ابن الجوزی'], $readings());

        $this->artisan('fahares:merge-azhar-duplicates', ['--revert' => $this->backup])->assertSuccessful();
        $this->assertNull($keep->fresh()->author_id);
        $this->assertSame('السیوطی', $keep->fresh()->author_name);
        $this->assertEquals($before, DB::table('work_people')->where('work_id', $keep->id)->get());
        $this->assertSame($person->id, $one->fresh()->author_id);
        $this->assertSame([], $readings());
    }

    public function test_what_was_not_judged_is_left_alone()
    {
        $keep = $this->work('الألفیة', '20');
        $renamed = $this->work('ألفیة ابن مالک', '21');
        $folding = $this->work('الخلاصة', '20');
        $older = $this->work('خلاصة الألفیة', '22');
        $corrected = $this->work('ألفیة النحو', '23');
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $corrected->id, 'action' => 'verify',
            'old_values' => ['composition_place' => null], 'new_values' => ['composition_place' => 'دمشق', 'suggestion_id' => 1]]);
        $pairs = [['remove_title' => 'عنوان دیگر'] + $this->pair($keep, $renamed), $this->pair($keep, $folding),
            $this->pair($keep, $older, ['older' => true]), $this->pair($keep, $corrected)];

        $this->merge($pairs, ['--apply' => true]);
        foreach ([$renamed, $folding, $older, $corrected] as $work) {
            $this->assertNotNull($work->fresh(), $work->primary_title);
        }

        $this->merge($pairs, ['--apply' => true, '--older' => true]);
        $this->assertNull($older->fresh());
        $this->assertNotNull($renamed->fresh());
    }

    public function test_a_copy_judged_to_be_entered_twice_folds_and_comes_back()
    {
        $keep = $this->work('شرح عبارة وردت في الدر المختار', '40');
        $remove = $this->work('عبارة وردت في الدر المختار', '40');
        $copy = $remove->manuscripts()->first();
        $copy->update(['metadata' => ['union' => ['source' => 'mujam-iraq', 'key' => '2.2']]]);
        $keep->manuscripts()->first()->update(['metadata' => ['union' => ['source' => 'mujam-iraq', 'key' => '1.1']]]);

        $this->merge([$this->pair($keep, $remove, ['folds' => 1])], ['--apply' => true]);
        $this->assertNull($remove->fresh());
        $this->assertNull($copy->fresh());
        $this->assertSame(['1.1'], $keep->manuscripts()->get()->pluck('metadata.union.key')->all());

        $this->artisan('fahares:merge-azhar-duplicates', ['--revert' => $this->backup])->assertSuccessful();
        $this->assertSame($remove->id, $copy->fresh()->work_id);
        $this->assertSame('2.2', $copy->fresh()->metadata['union']['key']);
        $this->assertSame(1, $keep->manuscripts()->count());
    }

    public function test_a_kept_work_merged_before_is_followed_and_a_misplaced_copy_moves()
    {
        $final = $this->work('حدود النحو', '40');
        $keep = $this->work('الحدود', '41');
        $this->merge([$this->pair($final, $keep)], ['--apply' => true]);
        unlink($this->backup);

        $twin = $this->work('حدود نحویة', '42');
        $text = $this->work('الهدایة', '43');
        $copy = $text->manuscripts()->first();
        $move = fn (Work $from, string $shelfmark) => ['library' => $this->library->slug, 'shelfmark' => $shelfmark, 'from' => $from->id, 'from_title' => $from->primary_title,
            'to' => $keep->id, 'to_title' => $keep->primary_title];
        file_put_contents($this->data, json_encode(['fix' => 'step 14.933', 'merges' => [$this->pair($keep, $twin)],
            // the second is under another work than the one judged
            'moves' => [$move($text, '43'), ['from' => $twin->id, 'from_title' => $twin->primary_title] + $move($text, '40')]]));
        $run = fn (array $options) => $this->artisan('fahares:merge-azhar-duplicates', ['--data' => $this->data, '--backup' => $this->backup] + $options)->assertSuccessful();

        $run([]);
        $this->assertSame($text->id, $copy->fresh()->work_id, 'a dry run moves nothing');
        $run(['--apply' => true]);
        $this->assertNull($twin->fresh());
        $this->assertSame($final->id, $copy->fresh()->work_id);
        $this->assertSame(4, $final->manuscripts()->count());
        $this->assertSame([4, 0], [$final->fresh()->manuscripts_count, $text->fresh()->manuscripts_count]);
        $this->assertSame('step 14.933', AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $copy->id)->where('action', 'verify')->first()->new_values['corpus_fix']);

        $this->artisan('fahares:merge-azhar-duplicates', ['--revert' => $this->backup])->assertSuccessful();
        $this->assertSame($text->id, $copy->fresh()->work_id);
        $this->assertSame([1, 1], [$twin->manuscripts()->count(), $text->fresh()->manuscripts_count]);
    }

    public function test_the_index_gets_the_new_count_of_copies()
    {
        $keep = $this->work('شرح المنار', '40');
        $twin = $this->work('شرح منار الأنوار', '41');
        $engine = new class extends \Laravel\Scout\Engines\NullEngine
        {
            public array $counts = [];

            public function update($models)
            {
                foreach ($models as $model) {
                    if ($model instanceof Work) {
                        $this->counts[$model->id] = $model->manuscripts_count;
                    }
                }
            }
        };
        app(\Laravel\Scout\EngineManager::class)->extend('azd-spy', fn () => $engine);
        config(['scout.driver' => 'azd-spy']);

        $this->merge([$this->pair($keep, $twin)], ['--apply' => true]);
        $this->assertSame(2, $engine->counts[$keep->id]);

        $this->artisan('fahares:merge-azhar-duplicates', ['--revert' => $this->backup])->assertSuccessful();
        $this->assertSame([1, 1], [$engine->counts[$keep->id], $engine->counts[$twin->id]]);
    }

    public function test_the_princeton_list_is_whole()
    {
        $data = json_decode(file_get_contents(database_path('data/princeton_duplicate_works.json')), true);
        $removed = array_column($data['merges'], 'remove');
        $this->assertSame(count($removed), count(array_unique($removed)));
        $this->assertSame([], array_intersect($removed, array_column($data['merges'], 'keep')), 'no kept work is removed too');
        foreach (array_merge($data['merges'], $data['uncertain']) as $pair) {
            $this->assertNotSame('', $pair['keep_title'] . $pair['remove_title']);
        }
    }
}
