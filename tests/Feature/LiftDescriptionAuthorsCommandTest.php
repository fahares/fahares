<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Person;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Step 14.489, backlog item 10: author lines left at the head of a work's description. */
class LiftDescriptionAuthorsCommandTest extends TestCase
{
    public function test_the_author_lines_leave_the_description_for_the_author_or_a_second_author_row()
    {
        config(['scout.driver' => 'collection']);
        $tusi = Person::create(['name' => 'طوسی آزمایشی، محمد بن محمد', 'normalized_name' => 'طوسی آزمایشی، محمد بن محمد', 'slug' => 'tusi-' . uniqid(), 'century_hijri' => 7]);
        $katibi = Person::create(['name' => 'کاتبی آزمایشی، علی بن عمر', 'normalized_name' => 'کاتبی آزمایشی، علی بن عمر', 'slug' => 'katibi-' . uniqid(), 'century_hijri' => 7]);
        $make = fn (array $columns) => Work::create($columns + ['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'lift-' . uniqid(), 'volume_number' => 99, 'page_start' => 1]);

        // a second author line under a linked author
        $letters = $make(['author_id' => $katibi->id, 'author_name' => $katibi->name,
            'description' => "طوسی آزمایشی، محمد بن محمد، 597 - 672 قمری\nṭūsī (1201 - 1274)\n\nدر باب مقول."]);
        // a second author line under an author who is a name only
        $chem = $make(['author_name' => 'پاراسلسوس', 'description' => "کرولیوس، 1560؟ - 1608 میلادی\nkrolīyūs (1560-1608)\nکتابی است در طب."]);
        // the work's own author, already named
        $own = $make(['author_name' => 'خرم', 'description' => "خرم\nxorram\n\nاز شعرایی با تخلص «خرم»."]);
        // a work with no author, the name hedged
        $none = $make(['description' => "؟ابن خباز\nebn-e xabbāz\n\nکتابی است در مقتل."]);
        // one a reviewer corrected
        $reviewed = $make(['author_name' => 'سعید', 'description' => "سعید\nsa‘īd\n\nجنگی است."]);
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $reviewed->id, 'action' => 'verify',
            'old_values' => [], 'new_values' => ['description' => $reviewed->description]]);

        $item = fn (Work $w, string $action, string $to, ?array $person = null) => array_filter(['work_slug' => $w->slug, 'id' => $w->id, 'v2' => 'v99-1',
            'action' => $action, 'description' => ['from' => $w->description, 'to' => $to], 'person' => $person]);
        $file = tempnam(sys_get_temp_dir(), 'lift');
        file_put_contents($file, json_encode(['works' => [
            $item($letters, 'second_author', 'در باب مقول.', ['name' => 'طوسی آزمایشی، محمد بن محمد', 'century' => 7, 'hedge' => null]),
            $item($chem, 'second_author', 'کتابی است در طب.', ['name' => 'کرولیوس', 'century' => null, 'hedge' => null]),
            $item($own, 'trim', 'از شعرایی با تخلص «خرم».'),
            $item($none, 'author', 'کتابی است در مقتل.', ['name' => 'ابن خباز', 'century' => null, 'hedge' => '؟']),
            $item($reviewed, 'trim', 'جنگی است.'),
        ]], JSON_UNESCAPED_UNICODE));

        $this->artisan('works:lift-description-authors', ['--file' => $file])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame($letters->description, $letters->fresh()->description);

        $this->artisan('works:lift-description-authors', ['--file' => $file, '--apply' => true])->assertSuccessful();

        $authors = fn (Work $w) => DB::table('work_people')->where('work_id', $w->id)->where('role', 'author')->orderBy('position')
            ->get(['person_id', 'name', 'certainty'])->map(fn ($r) => [$r->person_id, $r->name, $r->certainty])->all();
        $this->assertSame('در باب مقول.', $letters->fresh()->description);
        $this->assertSame([[$katibi->id, null, null], [$tusi->id, null, null]], $authors($letters));
        $this->assertSame($katibi->id, $letters->fresh()->author_id);
        $this->assertSame([[null, 'پاراسلسوس', null], [null, 'کرولیوس', null]], $authors($chem));
        $this->assertSame(['خرم', 'از شعرایی با تخلص «خرم».'], [$own->fresh()->author_name, $own->fresh()->description]);
        $this->assertSame(['ابن خباز', 'کتابی است در مقتل.'], [$none->fresh()->author_name, $none->fresh()->description]);
        $this->assertSame([[null, 'ابن خباز', 'doubtful']], $authors($none));
        $this->assertSame("سعید\nsa‘īd\n\nجنگی است.", $reviewed->fresh()->description);
        $this->assertSame(1, AuditLog::where('auditable_id', $letters->id)->where('auditable_type', Work::class)->where('action', 'corpus_update')->count());
        $this->followingRedirects()->get("/fa/works/{$letters->id}")->assertOk()->assertSee('طوسی آزمایشی');

        // a second run finds them done
        $this->artisan('works:lift-description-authors', ['--file' => $file])->expectsOutputToContain('already')->assertSuccessful();
        $this->assertCount(2, $authors($letters));
        @unlink($file);
    }
}
