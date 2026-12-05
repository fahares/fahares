<?php

/*
 * Step 14.536: before SOAS, the works the earlier Fihrist imports made new (steps 14.498 to 14.531) were set against the
 * site's works by their titles and alternative titles with the spelling folded, the author agreeing. Eight are works the
 * site had: each is folded into the site's (RecordMerger::mergeWork, as a reviewer's merge: the copy moves, the title
 * becomes an alternative title, the address redirects). And Wadham's Minasian 92, Ghazālī's Iḥyāʾ itself, went under
 * «المختص», the abridgement at King's, because Fihrist gives both one key (work_2998): it moves to the site's Iḥyāʾ
 * (RecordMerger::moveManuscript); «المختص» keeps King's Pote 23.
 * A pair is left alone unless the new work is still there with the expected copies. What each change did is printed as
 * JSON, kept beside the run's record, from which RecordMerger::undoWorkMerge puts a merge back.
 *
 *   php artisan tinker database/data/fihrist_twins_step14_536.php < /dev/null
 */

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Work;
use App\Suggestions\RecordMerger;
use Illuminate\Support\Facades\DB;

$twins = [
    // new work => [the site's work, its copies (library slug, shelfmark)]
    'الکافیة-لابن-حاجب-72470' => ['al-kafiya-fi-n-naw-v25-1491', [['uk-london-royal-asiatic-society', 'RAS Arabic 39']]],
    'تحفة-السلطانیة-72635' => ['tohfe-ye-soltaniye-v7-718', [['uk-london-royal-asiatic-society', 'RAS Persian 348(3)']]],
    'تیمورنامه-72607' => ['teymur-name-v9-1199', [['uk-london-royal-asiatic-society', 'RAS Persian 305']]],
    'تیمورنامه-72608' => ['teymur-name-v9-1199', [['uk-london-royal-asiatic-society', 'RAS Persian 305A']]],
    'جفر-72344' => ['jafr-v10-460', [['uk-oxford-wadham-college', 'Minasian 424/3']]],
    // Kalīm's Pādshāhnāmah, also called Shāhjahānnāmah
    'شاه-جهان-نامه-72168' => ['padesah-name-v6-754', [['uk-cambridge-kings-college', 'Pote 253']]],
    // Quṭb al-Dīn Shīrāzī's commentary on the Qānūn, al-Tuḥfah al-Saʿdiyyah
    'التحفة-السعدیة-72153' => ['s-ul-qanun-v20-485', [['uk-cambridge-kings-college', 'Pote 228']]],
    // Thaʿālibī's Fiqh al-lughah wa-sirr al-ʿarabiyyah, on the site under its other title
    'فقه-اللغة-وسر-العربیة-72492' => ['sirr-ul-adab-fi-majari-kalam-il-arab-v18-3', [['uk-london-royal-asiatic-society', 'RAS Arabic 60']]],
    // Niẓāmī's Sharafnāmah, the first part of his Iskandarnāmah
    'اسکندرنامۀ-بری-یا-شرفنامه-72593' => ['eskandar-name-v3-1090', [['uk-london-royal-asiatic-society', 'RAS Persian 249'], ['uk-london-royal-asiatic-society', 'RAS Persian 250']]],
];

$merger = app(RecordMerger::class);
$copyOf = fn (array $c) => Manuscript::where('library_id', Library::where('slug', $c[0])->value('id'))->where('shelfmark', $c[1])->first();

foreach ($twins as $from => [$to, $copies]) {
    $source = Work::where('slug', $from)->first();
    $target = Work::where('slug', $to)->first();
    if (! $source || ! $target) {
        echo $source ? "stopped: no work {$to}\n" : "unchanged: no work {$from} (merged before?)\n";
        continue;
    }
    $have = $source->manuscripts()->pluck('id')->sort()->values()->all();
    $want = collect($copies)->map(fn ($c) => $copyOf($c)?->id)->sort()->values()->all();
    if ($have !== $want) {
        echo "stopped: {$from} has copies " . json_encode($have) . ', not ' . json_encode($want) . "\n";
        continue;
    }
    $id = $source->id;
    $old = DB::transaction(fn () => $merger->mergeWork($source, $target));
    echo "merged: {$from} (#{$id}) → {$to} (#{$target->id}), " . count($old['moved_manuscript_ids']) . " copies\n";
    echo json_encode(['from' => $from, 'to' => $to, 'old' => $old], JSON_UNESCAPED_UNICODE), "\n";
}

// Wadham's Iḥyāʾ, from «المختص» to the site's Iḥyāʾ
$copy = $copyOf(['uk-oxford-wadham-college', 'Minasian 92']);
$ihya = Work::where('slug', 'ihya-u-ulum-id-din-v2-801')->firstOrFail();
if (! $copy) {
    echo "stopped: no Minasian 92\n";
} elseif ($copy->work_id === $ihya->id) {
    echo "unchanged: Minasian 92 is under #{$ihya->id}\n";
} elseif ($copy->work?->slug !== 'المختص-72056') {
    echo "stopped: Minasian 92 is under {$copy->work?->slug}\n";
} else {
    $old = DB::transaction(fn () => $merger->moveManuscript($copy, $ihya));
    echo "moved: Minasian 92 (#{$copy->id}) → ihya-u-ulum-id-din-v2-801 (#{$ihya->id})\n";
    echo json_encode(['moved' => $copy->id, 'old' => $old], JSON_UNESCAPED_UNICODE), "\n";
}
