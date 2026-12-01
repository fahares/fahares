<?php
// Step 14.491 (backlog item 28): compound-name leftovers and three mixed scribe records, as the user decided on
// 10 Azar 1405. Run with `php artisan tinker <file> < /dev/null`; set DRY=1 in the environment to roll back.

use App\Models\AuditLog;
use App\Models\EntityRedirect;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\PersonReview;
use App\Services\PersonMerger;
use App\Suggestions\RecordSplitter;
use Illuminate\Support\Facades\DB;

$dry = (bool) getenv('DRY');
$reason = 'step 14.491, backlog item 28';
$out = [];

$need = function (bool $ok, string $what) {
    if (! $ok) {
        throw new RuntimeException("precondition failed: {$what}");
    }
};
$person = function (int $id, string $name) use ($need): Person {
    $p = Person::find($id);
    $need($p !== null && $p->name === $name, "person #{$id} «{$name}» (found «" . ($p?->name ?? '-') . '»)');

    return $p;
};
$scribesOf = fn (int $personId) => DB::table('manuscript_people')->where('role', 'scribe')->where('person_id', $personId)
    ->pluck('manuscript_id')->sort()->values()->all();
$audit = fn (Person $p, string $action, array $old, array $new) => AuditLog::create([
    'user_id' => null, 'auditable_type' => Person::class, 'auditable_id' => $p->id, 'action' => $action,
    'old_values' => $old, 'new_values' => $new + ['reason' => $reason], 'ip_address' => null,
]);
$review = fn (string $key, string $type) => PersonReview::where('type', $type)->where('key', $key)->first();
$decide = function (?PersonReview $r, string $status, ?array $decision, string $note) {
    if ($r) {
        $r->update(['status' => $status, 'decision' => $decision, 'note' => $note, 'decided_at' => now()]);
    }
};
$split = function (Person $from, string $name, array $manuscripts) use ($audit) {
    $result = app(RecordSplitter::class)->splitPerson($from, ['name' => $name], ['manuscripts' => $manuscripts]);
    $audit($from, 'split', $result, ['created_id' => $result['created_id']]);

    return $result['created_id'];
};
// a copy moved from one existing person to another (RecordSplitter only splits off a new person)
$move = function (int $manuscriptId, int $fromId, Person $to) use ($audit, $need) {
    $rows = DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', $manuscriptId);
    $need((clone $rows)->where('person_id', $fromId)->count() === 1, "copy #{$manuscriptId} has scribe #{$fromId}");
    (clone $rows)->where('person_id', $fromId)->update(['person_id' => $to->id]);
    Manuscript::whereKey($manuscriptId)->where('scribe_id', $fromId)->update(['scribe_id' => $to->id]);
    $audit($to, 'move_copy', ['manuscript_id' => $manuscriptId, 'person_id' => $fromId], ['person_id' => $to->id]);
};

// The rows this run may change, printed before any write (BACKUP=1) for the record of the run
if (getenv('BACKUP')) {
    $peopleIds = [57148, 58788, 5796, 61421, 49282, 56225, 5238, 3097, 7829];
    $copyIds = DB::table('manuscript_people')->whereIn('person_id', $peopleIds)->pluck('manuscript_id')
        ->merge([59319, 245242])->unique()->values()->all();
    echo 'BACKUP ', json_encode([
        'people' => DB::table('people')->whereIn('id', $peopleIds)->get(),
        'manuscript_people' => DB::table('manuscript_people')->whereIn('manuscript_id', $copyIds)
            ->orWhereIn('person_id', $peopleIds)->get(),
        'manuscripts' => DB::table('manuscripts')->whereIn('id', $copyIds)->get(['id', 'scribe_id', 'scribe_name', 'has_other_scribes']),
        'work_people' => DB::table('work_people')->whereIn('person_id', $peopleIds)->get(),
        'person_reviews' => DB::table('person_reviews')->where(fn ($q) => $q->whereIn('key', ['person:5796', 'person:5238', 'person:3097',
            'حسینبنمنصورسبزواری', 'judged:5796,61421'])->orWhere('person_ids', 'like', '%61421%')->orWhere('person_ids', 'like', '%49282%'))->get(),
    ], JSON_UNESCAPED_UNICODE), "\n";
}

DB::beginTransaction();
try {
    // 1. Renames: «و انشانی», «و ندامی» are the nisbas «وانشانی», «وندامی» cut by the print
    foreach ([57148 => ['اصیل بن عبدالباقی و انشانی', 'اصیل بن عبدالباقی وانشانی'],
              58788 => ['حسین بن حاجی شاه قباد و ندامی', 'حسین بن حاجی شاه قباد وندامی']] as $id => [$old, $new]) {
        $p = $person($id, $old);
        $p->update(['name' => $new, 'wrong_names' => array_values(array_unique(array_merge((array) $p->wrong_names, [$old])))]);
        $audit($p, 'rename', ['name' => $old], ['name' => $new]);
        $out[] = "renamed #{$id} → {$new}";
    }
    // 46373, 50542, 51611 stay one person each (a long name, two ciphered names): nothing to change here.

    // 2. Ḥusayn b. Manṣūr Sabzawārī: two namesake records into #5796
    $husayn = $person(5796, 'حسین بن منصور سبزواری');
    foreach ([61421 => 'سبزواری، حسین بن منصور', 49282 => 'محمد حسین بن منصور سبزواری'] as $id => $name) {
        $src = $person($id, $name);
        app(PersonMerger::class)->merge($src, $husayn, null, null, ['reason' => $reason], keepPrintedNames: true);
        $out[] = "merged #{$id} into #5796";
    }
    foreach (PersonReview::where('type', 'duplicate')->where('status', 'open')->whereIn('key', ['حسینبنمنصورسبزواری', 'judged:5796,61421'])->get() as $r) {
        $decide($r, 'merged', ['merge_ids' => [61421], 'target_id' => 5796], $reason);
    }
    // the copy dated 1319 (Razavi 1909) is not his: a record of its own
    $need($scribesOf(5796) !== [] && in_array(30853, $scribesOf(5796)), 'copy #30853 on #5796');
    $late = $split($husayn, 'حسین بن منصور سبزواری', [30853]);
    $out[] = "split copy #30853 (1319) from #5796 → #{$late}";

    // 56225 «علی اکبر و حسین بن منصور سبزواری»: «علی اکبر» as text, then #5796
    $compound = $person(56225, 'علی اکبر و حسین بن منصور سبزواری');
    $need($scribesOf(56225) === [245242], '#56225 has only copy #245242');
    $rows = DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', 245242);
    $need((clone $rows)->count() === 1, 'copy #245242 has one scribe row');
    (clone $rows)->update(['person_id' => $husayn->id, 'position' => 1]);
    DB::table('manuscript_people')->insert(['manuscript_id' => 245242, 'person_id' => null, 'name' => 'علی اکبر',
        'role' => 'scribe', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
    Manuscript::whereKey(245242)->update(['scribe_id' => null, 'has_other_scribes' => true]);
    $audit($compound, 'split_compound', ['name' => $compound->name, 'manuscript_id' => 245242],
        ['parts' => [['name' => 'علی اکبر', 'text' => true], ['person_id' => 5796]]]);
    EntityRedirect::recordRedirect('people', 56225, 5796);
    $compound->delete();
    $out[] = 'split #56225 → «علی اکبر» (text) + #5796; deleted #56225';
    $husayn->refresh()->recountContributions();
    $decide($review('person:5796', 'mixed'), 'split', ['created_id' => $late, 'manuscript_ids' => [30853]], $reason);

    // 3. #5238 «محمد بن محمد مؤمن»: 1025 and 1051 stay; 1119–1124 and 1215 are two others
    $mumin = $person(5238, 'محمد بن محمد مؤمن');
    $need($scribesOf(5238) === [27360, 124178, 241334, 308529, 322775, 325900], '#5238 copies');
    $b = $split($mumin, 'محمد بن محمد مؤمن', [325900, 27360, 241334]);
    $c = $split($mumin, 'محمد بن محمد مؤمن', [322775]);
    $decide($review('person:5238', 'mixed'), 'split', ['created_ids' => [$b, $c], 'manuscript_ids' => [[325900, 27360, 241334], [322775]]], $reason);
    $out[] = "split #5238 → #{$b} (1119–1124), #{$c} (1215)";

    // 4. #3097 «سید محمد طباطبائی»: the copies of the constitutionalist to #7829; 1128 and 1235 are two others
    $tab = $person(3097, 'سید محمد طباطبائی');
    $sangalaji = $person(7829, 'طباطبائی سنگلجی، محمد بن صادق');
    $need($scribesOf(3097) === [19110, 187097, 235995, 267270, 275368], '#3097 copies');
    $move(267270, 3097, $sangalaji);
    $text = DB::table('manuscript_people')->where('role', 'scribe')->where('manuscript_id', 59319)->where('position', 0);
    $need((clone $text)->whereNull('person_id')->where('name', 'سید محمد طباطبائی')->count() === 1, 'copy #59319 first scribe as text');
    (clone $text)->update(['person_id' => $sangalaji->id, 'name' => null]);
    Manuscript::whereKey(59319)->update(['scribe_id' => $sangalaji->id, 'has_other_scribes' => true]);
    $audit($sangalaji, 'link_copy', ['manuscript_id' => 59319, 'name' => 'سید محمد طباطبائی'], ['person_id' => $sangalaji->id]);
    $sangalaji->update(['is_scribe' => true]);
    $sangalaji->refresh()->recountContributions();
    $tab->refresh()->recountContributions();
    $d = $split($tab, 'سید محمد طباطبائی', [235995]);
    $e = $split($tab, 'سید محمد طباطبائی', [275368]);
    $decide($review('person:3097', 'mixed'), 'split', ['created_ids' => [$d, $e], 'manuscript_ids' => [[235995], [275368]],
        'moved_to' => [7829 => [267270, 59319]]], $reason);
    $out[] = "#3097: copies #267270, #59319 → #7829; split #{$d} (1128), #{$e} (1235)";

    foreach ([5796, $late, 5238, $b, $c, 3097, 7829, $d, $e, 57148, 58788] as $id) {
        $p = Person::find($id);
        $p->recountContributions();
        $out[] = sprintf('  #%d %s: %d copies %s', $id, $p->name, $p->refresh()->manuscripts_count,
            implode(',', $scribesOf($id)));
    }
    Manuscript::whereIn('id', [245242, 59319, 267270])->searchable();

    $dry ? DB::rollBack() : DB::commit();
    $out[] = $dry ? 'DRY: rolled back' : 'committed';
} catch (Throwable $ex) {
    DB::rollBack();
    $out[] = 'FAILED, rolled back: ' . $ex->getMessage();
}
echo implode("\n", $out), "\n";
