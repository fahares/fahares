<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EntityRedirect;
use App\Models\FieldSuggestion;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A Sheikh Ali Heydar copy that the Razavi gift catalogue describes again goes into the Razavi record (step 14.695) */
class MoayyedTwinsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_libraries_and_the_copies_are_merged_from_the_data_file_and_a_run_reverts()
    {
        $u = uniqid();
        $moayyed = Library::create(['name' => 'مؤید ' . $u, 'city' => 'مشهد', 'slug' => 'moayyed-' . $u]);
        $repeat = Library::create(['name' => 'مؤید (مکتبة) ' . $u, 'city' => 'مشهد', 'slug' => 'moayyed-repeat-' . $u]);
        $razavi = Library::create(['name' => 'رضوی ' . $u, 'city' => 'مشهد', 'slug' => 'razavi-' . $u]);
        $work = Work::create(['primary_title' => 'علل الشرایع', 'clean_title' => 'علل الشرایع', 'slug' => 'twin-w-' . $u, 'volume_number' => 1, 'page_start' => 1]);
        $other = Work::create(['primary_title' => 'المواهب العلية', 'clean_title' => 'المواهب العلية', 'slug' => 'twin-o-' . $u, 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $l, Work $w, string $shelfmark, string $citation, array $extra = []) => tap(Manuscript::create(['work_id' => $w->id, 'library_id' => $l->id,
            'library' => $l->name, 'city' => 'مشهد', 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1] + $extra), function (Manuscript $m) use ($citation) {
                SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $m->id, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_FANKHA_CITATION,
                    'status' => SourceEntry::STATUS_UNVERIFIED, 'citation_text' => $citation, 'legacy_type' => 'fankha_citation']);
            });
        $scribe = fn (Manuscript $m, string $name) => DB::table('manuscript_people')->insert(['manuscript_id' => $m->id, 'role' => ManuscriptPerson::SCRIBE, 'position' => 1,
            'person_id' => Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid()])->id, 'name' => $name]);

        $kept = $copy($razavi, $work, '37894', '[اهدائی رهبر: 8 - 80]', ['folios' => 218, 'copy_date_raw' => '15 رمضان 1007ق']);
        $removed = $copy($moayyed, $work, '379', '[مؤید: 1 - 315]', ['folios' => 218, 'copy_date_raw' => '15 رمضان 1070ق', 'paper' => 'ترمه']);
        $scribe($kept, 'محمد زمان بن علی شهمیرزادی');
        $scribe($removed, 'محمد زمان بن استاد علی شهمیرزادی');
        // a copy of the repeated library record is found under the kept one after the library merge
        $vol1 = $copy($razavi, $other, '37297', '[اهدائی رهبر: 1 - 277]', ['folios' => 394]);
        $vol2 = $copy($razavi, $other, '37097', '[اهدائی رهبر: 1 - 277]', ['folios' => 394]);
        $fromRepeat = $copy($repeat, $other, '1217', '[مؤید: 3 - 186]', ['folios' => 394]);

        $key = fn (Library $l, string $s, Work $w) => ['library' => $l->slug, 'shelfmark' => $s, 'work' => $w->slug];
        $data = tempnam(sys_get_temp_dir(), 'moayyed');
        file_put_contents($data, json_encode([
            'library_merge' => ['removed' => $repeat->slug, 'kept' => $moayyed->slug],
            'merges' => [
                ['removed' => $key($moayyed, '379', $work), 'kept' => $key($razavi, '37894', $work), 'take_date' => 'چاپ ١٠٧٠ دارد'],
                ['removed' => $key($repeat, '1217', $other), 'kept' => $key($razavi, '37297', $other)],
            ],
            'relations' => [['type' => 'same_set', 'from' => $key($razavi, '37297', $other), 'to' => $key($razavi, '37097', $other), 'note' => 'یک دوره']],
        ]));
        $backup = storage_path('app/test-merge-moayyed-twins-' . $u . '.json');

        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $data])->expectsOutputToContain('Dry run: nothing changed.')->assertSuccessful();
        $this->assertNotNull(Library::find($repeat->id));

        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $data, '--apply' => true, '--backup' => $backup])->expectsOutputToContain('Backup:')->assertSuccessful();
        $this->assertNull(Library::find($repeat->id));
        $this->assertNull(Manuscript::find($removed->id));
        $this->assertNull(Manuscript::find($fromRepeat->id));
        $this->assertSame($kept->id, EntityRedirect::where('entity_type', 'manuscripts')->where('source_id', $removed->id)->value('target_id'));

        $merged = $kept->fresh();
        // the Mo'ayyed date is taken, the Razavi one stays as a reading with the evidence
        $this->assertSame(['15 رمضان 1070ق', 1070, 'ترمه'], [$merged->copy_date_raw, (int) $merged->copy_date_from, $merged->paper]);
        $date = FieldSuggestion::where('suggestable_id', $kept->id)->where('field_name', 'copy_date_raw')->sole();
        $this->assertSame('15 رمضان 1007ق', $date->suggested_value);
        $this->assertStringContainsString('چاپ ١٠٧٠', $date->public_note);
        // one scribe, not the same one twice under two person records
        $this->assertSame(1, DB::table('manuscript_people')->where('manuscript_id', $kept->id)->where('role', ManuscriptPerson::SCRIBE)->count());
        $former = $merged->metadata['former_locations'][0];
        $this->assertSame([$moayyed->id, '379', 218, 'مؤید: 1 - 315'], [$former['library_id'], $former['shelfmark'], $former['folios'], $former['catalog']]);
        $this->assertSame($moayyed->id, (int) $vol1->fresh()->metadata['former_locations'][0]['library_id']);
        $this->assertDatabaseHas('manuscript_relations', ['manuscript_id' => $vol1->id, 'related_manuscript_id' => $vol2->id, 'type' => 'same_set']);
        $this->assertSame(2, AuditLog::where('action', 'merge')->where('new_values->corpus_fix', 'step 14.695 merge-moayyed-twins')->where('auditable_type', Manuscript::class)->count());

        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $data, '--apply' => true])->expectsOutputToContain('done before: 379 → 37894')
            ->expectsOutputToContain('Nothing to change.')->assertSuccessful();

        $this->artisan('fahares:merge-moayyed-twins', ['--revert' => $backup])->expectsOutputToContain('Reverted 2 merges, 1 relations and 1 library merge.')->assertSuccessful();
        $this->assertSame('379', Manuscript::find($removed->id)?->shelfmark);
        $this->assertSame($repeat->id, (int) Manuscript::find($fromRepeat->id)?->library_id);
        $back = $kept->fresh();
        $this->assertSame('15 رمضان 1007ق', $back->copy_date_raw);
        $this->assertArrayNotHasKey('former_locations', (array) $back->metadata);
        $this->assertSame(0, FieldSuggestion::where('suggestable_id', $kept->id)->where('field_name', 'copy_date_raw')->count());
        $this->assertDatabaseMissing('manuscript_relations', ['manuscript_id' => $vol1->id, 'type' => 'same_set']);
        @unlink($backup);
        @unlink($data);
    }
}
