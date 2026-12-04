<?php

/*
 * Step 14.531: seven works the Royal Asiatic Society's import (step 14.526) made new are works the site already had,
 * under another spelling of the title that the rules did not join: «الندا» for «الندى», «آفتابنما» for «آفتاب نما»,
 * «السعادت» for «السعادات», «رقیمی» for «راقم», a missing space or «و» joined to its word. The author is the same in
 * each. Each new work is folded into the site's (RecordMerger::mergeWork, as a reviewer's merge: its copies move, its
 * spelling becomes an alternative title and its address redirects). A pair is left alone unless the new work still has
 * that title and only the RAS copies. What each merge changed is printed as JSON, kept beside the run's record, from
 * which RecordMerger::undoWorkMerge puts it back.
 *
 *   php artisan tinker database/data/fihrist_ras_twins_step14_531.php < /dev/null
 */

$twins = [
    // new work (step 14.526) => the site's work
    'قطر-الندا-وبل-الصدا-72469' => 'qatr-un-nada-wa-ball-ussada-v25-829',  // RAS Arabic 38/3, Ibn Hishām
    'مرآت-آفتابنما-72435' => 'merat-e-aftab-nama-v28-1689',  // Codrington-Reade 58, Shāhnavāz Khān
    'حسینیشاهی-72445' => 'hoseyn-sahi-v13-58',  // Codrington-Reade 73, Imām al-Dīn Ḥusaynī
    'عماد-السعادت-72515' => 'emad-os-saadat-v22-2568',  // RAS Ellis Persian 17 and RAS Persian 91, Ghulām ʿAlī Naqavī
    'الطریقة-المحمدیة-والسیرة-الاحمدیة-72532' => 'at-tariqat-ul-muammadiyya-wa-s-sirat-ul-amadiyya-v22-460',  // RAS Hansman Arabic 9, Birgili
    'تذکرۀ-مقیمخانی-72550' => 'tazkere-ye-moqim-xani-v7-1849',  // RAS Persian 160, Muḥammad Yūsuf Munshī
    'تاریخ-رقیمی-72552' => 'tarix-e-raqem-v6-1557',  // RAS Persian 162, Mīr Sharaf al-Dīn Rāqim
];

$ras = \App\Models\Library::where('slug', 'uk-london-royal-asiatic-society')->value('id');
foreach ($twins as $from => $to) {
    $source = \App\Models\Work::where('slug', $from)->first();
    $target = \App\Models\Work::where('slug', $to)->first();
    if (! $source || ! $target) {
        echo $source ? "stopped: no work {$to}\n" : "unchanged: no work {$from} (merged before?)\n";
        continue;
    }
    $others = $source->manuscripts()->where('library_id', '!=', $ras)->count();
    if ($others) {
        echo "stopped: {$from} has {$others} copies of other libraries\n";
        continue;
    }
    $id = $source->id;
    $old = \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Suggestions\RecordMerger::class)->mergeWork($source, $target));
    echo "merged: {$from} (#{$id}) → {$to} (#{$target->id}), "
        . count($old['moved_manuscript_ids']) . " copies\n";
    echo json_encode(['from' => $from, 'to' => $to, 'old' => $old], JSON_UNESCAPED_UNICODE), "\n";
}
