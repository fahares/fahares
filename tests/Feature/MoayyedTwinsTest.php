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

        $this->artisan('fahares:merge-moayyed-twins', ['--revert' => $backup])->expectsOutputToContain('Reverted 2 merges, 1 relations, 1 library merge, 0 person merges, 0 relinks and 0 queued.')->assertSuccessful();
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

    /** The second round (step 14.708): one scribe under two person records, and a copy's scribe moved to its own record */
    public function test_scribe_records_are_merged_and_a_scribe_is_moved_and_a_run_reverts()
    {
        $u = uniqid();
        $razavi = Library::create(['name' => 'رضوی ' . $u, 'city' => 'مشهد', 'slug' => 'razavi-' . $u]);
        $work = Work::create(['primary_title' => 'مختار القراء', 'clean_title' => 'مختار القراء', 'slug' => 'twin-w-' . $u, 'volume_number' => 1, 'page_start' => 1]);
        $person = fn (string $name) => Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'p-' . uniqid(), 'is_scribe' => true]);
        $removed = $person('ظاهر بیک بدخشی');
        $kept = $person('طاهر بیگ بدخشی');
        $author = $person('قزوینی، محمد مهدی');
        $scribe = $person('محمد مهدی بن کربلائی خلیل قزوینی');
        $copy = Manuscript::create(['work_id' => $work->id, 'library_id' => $razavi->id, 'library' => $razavi->name, 'city' => 'مشهد', 'shelfmark' => '36440',
            'volume_number' => 1, 'page_start' => 1, 'scribe_id' => $author->id, 'scribe_name' => 'قزوینی، محمد مهدی']);
        $other = Manuscript::create(['work_id' => $work->id, 'library_id' => $razavi->id, 'library' => $razavi->name, 'city' => 'مشهد', 'shelfmark' => '36441',
            'volume_number' => 1, 'page_start' => 1, 'scribe_id' => $removed->id, 'scribe_name' => 'ظاهر بیک بدخشی']);

        $data = tempnam(sys_get_temp_dir(), 'moayyed');
        file_put_contents($data, json_encode(['fix' => 'step 14.708 merge-moayyed-twins',
            'people' => [['removed' => $removed->slug, 'kept' => $kept->slug]],
            'relinks' => [['copy' => ['library' => $razavi->slug, 'shelfmark' => '36440', 'work' => $work->slug], 'from' => $author->slug, 'to' => $scribe->slug]],
        ]));
        $backup = storage_path('app/test-merge-moayyed-twins-' . $u . '.json');

        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $data, '--apply' => true, '--backup' => $backup])->expectsOutputToContain('Backup:')->assertSuccessful();
        $this->assertNull(Person::find($removed->id));
        $this->assertSame($kept->id, (int) $other->fresh()->scribe_id);
        $this->assertContains('ظاهر بیک بدخشی', (array) $kept->fresh()->aliases);
        $this->assertSame($scribe->id, (int) $copy->fresh()->scribe_id);
        $this->assertSame(1, AuditLog::where('auditable_type', Person::class)->where('action', 'merge')->where('new_values->corpus_fix', 'step 14.708 merge-moayyed-twins')->count());

        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $data, '--apply' => true])->expectsOutputToContain('done before: person')
            ->expectsOutputToContain('Nothing to change.')->assertSuccessful();

        $this->artisan('fahares:merge-moayyed-twins', ['--revert' => $backup])->expectsOutputToContain('1 person merges, 1 relinks')->assertSuccessful();
        $this->assertSame('ظاهر بیک بدخشی', Person::find($removed->id)?->name);
        $this->assertSame($removed->id, (int) $other->fresh()->scribe_id);
        $this->assertSame($author->id, (int) $copy->fresh()->scribe_id);
        @unlink($backup);
        @unlink($data);
    }

    /** The third round (step 14.713): an unsettled pair waits on the suggestions desk; approved, it keeps the place */
    public function test_an_unsettled_pair_is_queued_and_its_approval_keeps_the_former_place_and_the_undo_takes_it_away()
    {
        $u = uniqid();
        $moayyed = Library::create(['name' => 'مؤید ' . $u, 'city' => 'مشهد', 'slug' => 'moayyed-' . $u]);
        $razavi = Library::create(['name' => 'رضوی ' . $u, 'city' => 'مشهد', 'slug' => 'razavi-' . $u]);
        $work = Work::create(['primary_title' => 'میزان الحساب', 'clean_title' => 'میزان الحساب', 'slug' => 'twin-w-' . $u, 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $l, string $shelfmark) => Manuscript::create(['work_id' => $work->id, 'library_id' => $l->id, 'library' => $l->name, 'city' => 'مشهد',
            'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'folios' => 37]);
        $removed = $copy($moayyed, '1102');
        $kept = $copy($razavi, '36101');
        $key = fn (Library $l, string $s) => ['library' => $l->slug, 'shelfmark' => $s, 'work' => $work->slug];
        $data = tempnam(sys_get_temp_dir(), 'moayyed');
        file_put_contents($data, json_encode(['fix' => 'step 14.713 merge-moayyed-twins', 'note' => 'یک نسخه در دو فهرست', 'credit' => 'سنجش دو فهرست',
            'queue' => [['removed' => $key($moayyed, '1102'), 'kept' => $key($razavi, '36101'), 'question' => 'همان نسخۀ رضوی 36101 است؟ برگ ۳۷ برابر.']]]));
        $backup = storage_path('app/test-merge-moayyed-twins-' . $u . '.json');

        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $data, '--apply' => true, '--backup' => $backup])->expectsOutputToContain('Backup:')->assertSuccessful();
        $s = FieldSuggestion::where('suggestable_id', $removed->id)->where('field_name', 'duplicate')->sole();
        $this->assertSame(['pending', $kept->id, true], [$s->status, $s->payload['target_id'], $s->payload['keep_place']]);
        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $data, '--apply' => true])->expectsOutputToContain('done before: 1102')->assertSuccessful();

        $admin = \App\Models\User::create(['name' => 'مدیر', 'email' => uniqid('twin-admin-') . '@example.test', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->post("/admin/suggestions/{$s->id}/approve", ['keep' => 'target'])->assertSessionHasNoErrors();
        $this->assertNull(Manuscript::find($removed->id));
        $former = $kept->fresh()->metadata['former_locations'][0];
        $this->assertSame([$moayyed->id, '1102', 37, 'یک نسخه در دو فهرست'], [$former['library_id'], $former['shelfmark'], $former['folios'], $former['note']]);

        $log = AuditLog::activeForSuggestion($s->id);
        $this->actingAs($admin)->post("/admin/audit-logs/{$log->id}/rollback")->assertSessionHas('success');
        $this->assertNotNull(Manuscript::find($removed->id));
        $this->assertArrayNotHasKey('former_locations', (array) $kept->fresh()->metadata);

        // the revert takes away a suggestion still waiting, and leaves one a reviewer decided
        $this->assertSame('pending', $s->fresh()->status);
        $this->artisan('fahares:merge-moayyed-twins', ['--revert' => $backup])->expectsOutputToContain('and 1 queued.')->assertSuccessful();
        $this->assertNull(FieldSuggestion::find($s->id));
        @unlink($backup);
        @unlink($data);
    }

    /** A merge found wrong is undone with what the command added to it; a field waits for a reviewer; the revert merges again */
    public function test_a_wrong_merge_is_undone_and_a_date_is_put_to_a_reviewer_and_the_revert_merges_again()
    {
        $u = uniqid();
        $moayyed = Library::create(['name' => 'مؤید ' . $u, 'city' => 'مشهد', 'slug' => 'moayyed-' . $u]);
        $razavi = Library::create(['name' => 'رضوی ' . $u, 'city' => 'مشهد', 'slug' => 'razavi-' . $u]);
        $work = Work::create(['primary_title' => 'مفتاح الکرامة', 'clean_title' => 'مفتاح الکرامة', 'slug' => 'twin-w-' . $u, 'volume_number' => 1, 'page_start' => 1]);
        $copy = fn (Library $l, string $shelfmark, array $extra = []) => Manuscript::create(['work_id' => $work->id, 'library_id' => $l->id, 'library' => $l->name,
            'city' => 'مشهد', 'shelfmark' => $shelfmark, 'volume_number' => 1, 'page_start' => 1, 'folios' => 273] + $extra);
        $removed = $copy($moayyed, '129');
        $kept = $copy($razavi, '21148', ['copy_date_raw' => 'جمعه آخر صفر 1233ق']);
        $other = $copy($razavi, '38028', ['copy_date_raw' => 'دوشنبه 11 صفر1300ق']);
        $key = fn (Library $l, string $s) => ['library' => $l->slug, 'shelfmark' => $s, 'work' => $work->slug];
        $write = function (array $data) {
            $file = tempnam(sys_get_temp_dir(), 'moayyed');
            file_put_contents($file, json_encode($data));

            return $file;
        };
        $first = $write(['merges' => [['removed' => $key($moayyed, '129'), 'kept' => $key($razavi, '21148')]]]);
        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $first, '--apply' => true, '--backup' => storage_path('app/test-mmt-a-' . $u . '.json')])->assertSuccessful();
        $this->assertNull(Manuscript::find($removed->id));

        $second = $write(['fix' => 'step 14.713 merge-moayyed-twins',
            'unmerge' => [['kept' => $key($razavi, '21148'), 'removed_id' => $removed->id, 'fix' => 'step 14.695 merge-moayyed-twins']],
            'fields' => [['copy' => $key($razavi, '38028'), 'field' => 'copy_date_raw', 'value' => 'دوشنبه 11 صفر، قرن 13', 'citation' => 'مؤید: 1-127', 'why' => 'سدۀ سیزدهم']]]);
        $backup = storage_path('app/test-mmt-b-' . $u . '.json');
        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $second, '--apply' => true, '--backup' => $backup])->expectsOutputToContain('unmerge #' . $removed->id)->assertSuccessful();
        $this->assertSame('129', Manuscript::find($removed->id)?->shelfmark);
        $this->assertArrayNotHasKey('former_locations', (array) $kept->fresh()->metadata);
        $this->assertNull(EntityRedirect::where('entity_type', 'manuscripts')->where('source_id', $removed->id)->first());
        $date = FieldSuggestion::where('suggestable_id', $other->id)->where('field_name', 'copy_date_raw')->sole();
        $this->assertSame(['pending', 'دوشنبه 11 صفر1300ق', 'دوشنبه 11 صفر، قرن 13', 'سدۀ سیزدهم'], [$date->status, $date->current_value, $date->suggested_value, $date->admin_notes]);
        $this->artisan('fahares:merge-moayyed-twins', ['--data' => $second, '--apply' => true])->expectsOutputToContain('done before: unmerge')->assertSuccessful();

        $this->artisan('fahares:merge-moayyed-twins', ['--revert' => $backup])->expectsOutputToContain('Merged again 1.')->assertSuccessful();
        $this->assertNull(Manuscript::find($removed->id));
        $this->assertSame('129', $kept->fresh()->metadata['former_locations'][0]['shelfmark']);
        $this->assertNull(FieldSuggestion::find($date->id));
        foreach ([$first, $second, $backup, storage_path('app/test-mmt-a-' . $u . '.json')] as $f) {
            @unlink($f);
        }
    }
}
