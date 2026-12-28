<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 14.857 (backlog item 211): the copies that say both «بی‌کا» and «کاتب = مؤلف» are settled by the class their
 * entry was read into, the scribe words that are no name leave the column, and a copy that changed since the reading
 * or that a reviewer corrected is left alone.
 */
class FixAutographNoScribeCommandTest extends TestCase
{
    private Person $author;

    private function copy(array $columns, bool $linked = true): Manuscript
    {
        $this->author ??= Person::create(['name' => $n = 'مؤلف آزمایشی ' . uniqid(), 'normalized_name' => $n, 'slug' => 'fa-author-' . uniqid()]);
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'fa-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر ' . uniqid(), 'clean_title' => 'اثر', 'slug' => 'fa-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'author_id' => $this->author->id]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1, 'library_id' => $library->id]);
        // the state the importer left, written past the model's hooks
        DB::table('manuscripts')->where('id', $copy->id)->update($columns + ($linked ? ['scribe_id' => $this->author->id] : []));
        DB::table('manuscript_people')->where('manuscript_id', $copy->id)->delete();
        DB::table('manuscript_people')->insert(['manuscript_id' => $copy->id, 'role' => 'scribe', 'position' => 0,
            'person_id' => $linked ? $this->author->id : null, 'name' => $linked ? null : $columns['scribe_name']]);

        return $copy;
    }

    private function run_(array $lines, bool $apply = true): void
    {
        $file = storage_path('framework/testing/fix-autograph-' . uniqid() . '.tsv');
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, "copy\tclass\tphrase\tnote\n" . implode("\n", array_map(fn ($l) => implode("\t", $l), $lines)) . "\n");
        $this->artisan('fahares:fix-autograph-no-scribe', ['file' => [$file]] + ($apply ? ['--apply' => true] : []))->assertSuccessful();
        unlink($file);
    }

    private function state(Manuscript $copy, array $columns): array
    {
        return array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, (array) DB::table('manuscripts')->where('id', $copy->id)->first($columns));
    }

    public function test_each_class_writes_what_the_entry_says(): void
    {
        $both = ['is_bika' => 1, 'is_autograph' => 1];
        $whole = $this->copy($both);
        $hedged = $this->copy($both);
        $part = $this->copy($both);
        $notes = $this->copy($both);
        $from = $this->copy($both);
        $unclear = $this->copy($both);
        $a = $this->author->id;

        $lines = [
            [$whole->id, 'WHOLE', 'به خط مؤلف است', ''], [$hedged->id, 'WHOLE_HEDGED', 'شاید به خط مؤلف', ''],
            [$part->id, 'PART', 'بخشی از نسخه به خط مؤلف', ''], [$notes->id, 'NOTES', 'محشی و مصحح به خط مؤلف', ''],
            [$from->id, 'FROM_AUTOGRAPH', 'از روی نسخۀ مؤلف و مقابله با آن', ''], [$unclear->id, 'UNCLEAR', 'شبیه خط مؤلف', ''],
        ];
        $this->run_($lines, false);
        $this->assertSame(['is_bika' => 1, 'scribe_id' => $a], $this->state($whole, ['is_bika', 'scribe_id']));

        $this->run_($lines);
        $this->assertSame(['is_bika' => 0, 'scribe_id' => $a, 'is_autograph' => 1], $this->state($whole, ['is_bika', 'scribe_id', 'is_autograph']));
        $this->assertSame(['is_bika' => 0, 'scribe_id' => $a, 'autograph_hedge' => 'شاید', 'scribe_hedge_raw' => 'شاید', 'scribe_certainty' => 'doubtful'],
            $this->state($hedged, ['is_bika', 'scribe_id', 'autograph_hedge', 'scribe_hedge_raw', 'scribe_certainty']));
        $this->assertSame('شاید', DB::table('manuscript_people')->where('manuscript_id', $hedged->id)->value('hedge_raw'));
        $this->assertSame(['is_bika' => 0, 'scribe_id' => $a], $this->state($part, ['is_bika', 'scribe_id']));
        $this->assertSame('بخشی از نسخه به خط مؤلف', DB::table('manuscript_people')->where('manuscript_id', $part->id)->value('note'));
        $this->assertSame(['is_bika' => 1, 'scribe_id' => null, 'is_autograph' => 0, 'has_author_marginalia' => 1, 'corrected_by_author' => 1],
            $this->state($notes, ['is_bika', 'scribe_id', 'is_autograph', 'has_author_marginalia', 'corrected_by_author']));
        $this->assertSame(0, DB::table('manuscript_people')->where('manuscript_id', $notes->id)->count());
        $this->assertSame(['is_bika' => 1, 'scribe_id' => null, 'is_autograph' => 0, 'copied_from_author_copy' => 1, 'collated_with_author_copy' => 1],
            $this->state($from, ['is_bika', 'scribe_id', 'is_autograph', 'copied_from_author_copy', 'collated_with_author_copy']));
        $this->assertSame(['is_bika' => 1, 'scribe_id' => $a], $this->state($unclear, ['is_bika', 'scribe_id']));

        $log = AuditLog::query()->where('auditable_type', Manuscript::class)->where('auditable_id', $notes->id)->where('action', 'corpus_update')->sole();
        $this->assertSame($a, $log->old_values['scribe_id']);
        $this->assertSame($a, $log->old_values['removed_scribe_rows'][0]['person_id']);

        // a second run finds nothing to do
        $this->run_($lines);
        $this->assertSame(5, AuditLog::query()->where('action', 'corpus_update')->where('new_values', 'like', '%autograph-no-scribe%')->count());
    }

    public function test_scribe_words_that_are_no_name_leave_the_column(): void
    {
        $auto = $this->copy(['scribe_name' => 'به خط مؤلف'], false);
        $name = $this->copy(['scribe_name' => 'به خط عبدالله رضوی'], false);
        $none = $this->copy(['scribe_name' => 'تا قرن 11'], false);
        $patron = $this->copy(['scribe_name' => 'برای ملا مهدی صحاف'], false);
        $changed = $this->copy(['scribe_name' => 'محمد'], false);
        DB::table('manuscript_people')->where('manuscript_id', $auto->id)->update(['hedge_raw' => 'گویا', 'certainty' => 'probable']);

        $this->run_([
            [$auto->id, 'ROW_AUTOGRAPH', 'به خط مؤلف', 'گویا'], [$name->id, 'ROW_NAME', 'به خط عبدالله رضوی', 'عبدالله رضوی'],
            [$none->id, 'ROW_NOT_A_NAME', 'تا قرن 11', ''], [$patron->id, 'ROW_PATRON', 'برای ملا مهدی صحاف', 'ملا مهدی صحاف'],
            [$changed->id, 'ROW_NOT_A_NAME', 'به رمز است', ''],
        ]);

        $this->assertSame(['scribe_name' => null, 'scribe_id' => $this->author->id, 'is_autograph' => 1, 'autograph_hedge' => 'گویا', 'scribe_hedge_raw' => 'گویا'],
            $this->state($auto, ['scribe_name', 'scribe_id', 'is_autograph', 'autograph_hedge', 'scribe_hedge_raw']));
        $this->assertSame([$this->author->id, null], array_values((array) DB::table('manuscript_people')->where('manuscript_id', $auto->id)->first(['person_id', 'name'])));
        $this->assertSame('عبدالله رضوی', $this->state($name, ['scribe_name'])['scribe_name']);
        $this->assertSame('عبدالله رضوی', DB::table('manuscript_people')->where('manuscript_id', $name->id)->value('name'));
        $this->assertNull($this->state($none, ['scribe_name'])['scribe_name']);
        $this->assertSame(0, DB::table('manuscript_people')->where('manuscript_id', $none->id)->count());
        $this->assertSame(['scribe_name' => null, 'commissioned_by' => 'ملا مهدی صحاف'], $this->state($patron, ['scribe_name', 'commissioned_by']));
        $this->assertSame(['patron', 'ملا مهدی صحاف'], array_values((array) DB::table('manuscript_people')->where('manuscript_id', $patron->id)->first(['role', 'name'])));
        // the column is not what the reading saw: left
        $this->assertSame('محمد', $this->state($changed, ['scribe_name'])['scribe_name']);
    }

    public function test_a_copy_a_reviewer_corrected_is_left_alone(): void
    {
        $copy = $this->copy(['is_bika' => 1, 'is_autograph' => 1]);
        AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'verify',
            'old_values' => ['is_bika' => false], 'new_values' => ['is_bika' => true, 'direct_edit' => true]]);

        $this->run_([[$copy->id, 'WHOLE', 'به خط مؤلف است', '']]);

        $this->assertSame(['is_bika' => 1], $this->state($copy, ['is_bika']));
    }
}
