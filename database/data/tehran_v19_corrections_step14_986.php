<?php
// step 14.986, after the import of vol. 19 of the Tehran University catalogue:
//  1. Fankha prints Nāṣiḥ's copy of Sīrat Jalāl al-Dīn (vol. 18, p. 601) under 10396, the number above it on p. 520 of the
//     catalogue, which has it under 10397 (10396 is a lost «Kashf al-asrār»). The older copy takes the printed number and
//     the one the import made is folded into it.
//  2. The entry of 10112/7 ran on through treatise 8 (its number has no point after it) and a list of the stories of
//     treatise 2: each goes to its own. 10112/8 itself takes its entry from catalogs:import-union, run again after this.
// Each change is in the audit log. PREVIEW=1 only reports; run again, it changes nothing.
// Run with «php artisan tinker <this file> < /dev/null».
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Manuscript;
use App\Models\SourceEntry;
use App\Suggestions\MergeComparison;
use App\Suggestions\RecordMerger;

(function () {
    $preview = (bool) getenv('PREVIEW');
    $library = DB::table('libraries')->where('slug', 'thran-danshgah-3')->value('id');
    $source = DB::table('sources')->where('code', 'catalogue-0158c1b6a580')->value('id');
    $copy = fn (string $mark, string $title) => Manuscript::where('library_id', $library)->where('shelfmark_key', $mark)
        ->whereHas('work', fn ($q) => $q->where('primary_title', 'like', $title))->get();
    $ours = fn (Manuscript $m, string $key) => ($m->metadata['union']['key'] ?? null) === $key;

    $old = $copy('10396', '%جلال الدین%');
    $new = $copy('10397', '%جلال الدین%');
    if ($old->count() === 1 && $new->count() === 1 && $ours($new[0], 'v19/10397') && $new[0]->work_id === $old[0]->work_id
        && $old[0]->folios === $new[0]->folios && empty($old[0]->metadata['union'])) {
        [$kept, $gone] = [$old[0], $new[0]];
        echo "copy #{$kept->id}: 10396 → 10397, #{$gone->id} folded into it\n";
        $preview || DB::transaction(function () use ($kept, $gone) {
            $kept->shelfmark = '10397';
            $kept->save();
            AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $kept->id, 'action' => 'update',
                'old_values' => ['shelfmark' => '10396'], 'new_values' => ['shelfmark' => '10397', 'command' => 'tehran_v19_corrections_step14_986']]);
            Claim::create(['subject_type' => Manuscript::class, 'subject_id' => $kept->id, 'field' => 'shelfmark', 'value_text' => '10397',
                'current_text' => '10396', 'raw_text' => '10397', 'method' => Claim::METHOD_RULE, 'certainty' => 80, 'status' => Claim::STATUS_ACCEPTED, 'reviewed_at' => now(),
                'source_entry_id' => SourceEntry::where('citable_type', Manuscript::class)->where('citable_id', $gone->id)->value('id')]);
            // the two describe one copy in the same words: nothing of the new one's is taken but its key (the metadata hold the
            // opening and closing texts too, which «both» would print twice)
            $union = $gone->metadata['union'];
            $result = app(RecordMerger::class)->mergeManuscript($gone, $kept, array_fill_keys(['metadata', 'incipit_text', 'explicit_text', 'scribe_name', 'copy_date_raw'], MergeComparison::KEEP));
            $kept->refresh();
            $kept->metadata = ['union' => $union + ['added' => true]] + ($kept->metadata ?? []);
            $kept->save();
            AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $kept->id, 'action' => 'merge',
                'old_values' => ['source_id' => $gone->id] + $result,
                'new_values' => ['target_id' => $kept->id, 'command' => 'tehran_v19_corrections_step14_986']]);
        });
    } else {
        echo "10396/10397: nothing to do ({$old->count()}, {$new->count()})\n";
    }

    $entry = fn (string $mark) => DB::table('source_entries as e')->join('manuscripts as m', 'm.id', '=', 'e.citable_id')->where('e.citable_type', Manuscript::class)
        ->where('e.source_id', $source)->where('e.volume_number', 19)->where('m.library_id', $library)->where('m.shelfmark_key', $mark)
        ->get(['e.id', 'e.entry_text']);
    [$seven, $two] = [$entry('10112/7'), $entry('10112/2')];
    if ($seven->count() !== 1 || $two->count() !== 1 || ! str_contains($seven[0]->entry_text, "\n۸ [رسالة")) {
        echo "10112: nothing to do\n";

        return;
    }
    [$own, $rest] = explode("\n۸ [رسالة", $seven[0]->entry_text, 2);
    $stories = strstr($rest, "\n۳. حکایات");
    foreach ([[$seven[0], $own], [$two[0], rtrim($two[0]->entry_text) . $stories]] as [$e, $text]) {
        echo "entry #{$e->id}: " . mb_strlen($e->entry_text) . ' → ' . mb_strlen($text) . " characters\n";
        $preview || DB::transaction(function () use ($e, $text) {
            DB::table('source_entries')->where('id', $e->id)->update(['entry_text' => $text, 'updated_at' => now()]);
            AuditLog::create(['user_id' => null, 'auditable_type' => SourceEntry::class, 'auditable_id' => $e->id, 'action' => 'update',
                'old_values' => ['entry_text' => $e->entry_text], 'new_values' => ['entry_text' => $text, 'command' => 'tehran_v19_corrections_step14_986']]);
        });
    }
})();
